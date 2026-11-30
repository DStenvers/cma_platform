<?php

declare(strict_types=1);

namespace Cma\Services;

use App\Library\Arr;
use App\Library\Cache;
use App\Library\Cookie;
use App\Library\Database;
use App\Library\SQL;
use App\Library\Str;
use Cma\CmaRepository;
use Cma\FormDefinition;
use Cma\FormRenderer;
use Cma\SecurityHelper;
use Cma\Services\PerformanceLogger;

/**
 * Record Service
 *
 * Handles CRUD operations for form records.
 * Extracted from FormDataProvider for better maintainability.
 */
class RecordService extends BaseFormService
{
    /**
     * PERFORMANCE FIX: Class constant for excluded control types
     * Avoids recreating array on each loop iteration in buildFieldList()
     */
    private const EXCLUDED_CONTROL_TYPES = [
        FormRenderer::TYPE_GROUPSEPARATOR,
        FormRenderer::TYPE_CHECKLIST,
        FormRenderer::TYPE_SORTLIST,
        FormRenderer::TYPE_HTMLSTRIP,
        FormRenderer::TYPE_THUMBNAIL,
    ];

    /**
     * PERFORMANCE FIX: Known date formats from database
     * Used by fastParseDateTime() to avoid slow strtotime() calls
     */
    private const DATE_FORMATS = [
        'Y-m-d H:i:s.u',  // SQL Server with microseconds
        'Y-m-d H:i:s',    // Standard SQL datetime
        'Y-m-d',          // ISO date only
        'd-m-Y H:i:s',    // European with time
        'd-m-Y',          // European date only
        'd/m/Y H:i:s',    // European with slashes
        'd/m/Y',          // European date only with slashes
    ];

    // ==================== Helper Methods ====================

    /**
     * Format ID for SQL query (handles GUID vs integer)
     */
    public function formatIdForSql($id): string
    {
        if (is_numeric($id)) {
            return (string)$id;
        }
        // GUIDs contain dashes and/or braces - need special formatting for Access
        if (str_contains((string)$id, '-') || str_contains((string)$id, '{')) {
            return SQL::postGuid((string)$id);
        }
        return SQL::postString((string)$id);
    }

    /**
     * PERFORMANCE FIX: Cache for field index lookups to avoid O(n) search on every call
     * @var array<string, array<string, int>>
     */
    protected array $fieldIndexCache = [];

    /**
     * Save checklist values
     *
     * Checklists store many-to-many relationships in a linking table.
     * The form submits:
     * - chklst_{controlId}: comma-separated IDs of selected items
     * - chklstall_{controlId}: comma-separated IDs of all available items
     */
    protected function saveChecklistValues(array|\ArrayAccess $arrRep, $recordId, array $data, $conn): void
    {
        $rowCount = count($arrRep[\Q_FIELDNAME] ?? []);

        for ($i = 0; $i < $rowCount; $i++) {
            $controlType = (int)($arrRep[\Q_CONTROLTYPEID][$i] ?? 0);
            if ($controlType !== FormRenderer::TYPE_CHECKLIST) {
                continue;
            }

            // JSON forms identify fields by name, so Q_CONTROLID is '' (JsonFormLoader
            // sets it from $field['id'] ?? ''). The renderer falls back to the field
            // name when building the chklst_ POST field (FormRenderer::renderChecklist),
            // so resolve the SAME fallback here — otherwise $data['chklst_'] never
            // matches what the client posted and the selection is silently dropped.
            $controlId = $arrRep[\Q_CONTROLID][$i] ?? '';
            if ($controlId === '') {
                $controlId = $arrRep[\Q_FIELDNAME][$i] ?? '';
            }
            $sourceTable = $arrRep[\Q_SOURCETABLE][$i] ?? '';
            $idField = $arrRep[\Q_CTRLIDFIELD][$i] ?? ''; // Field linking to main record
            $foreignIdField = $arrRep[\Q_FOREIGNIDFIELD][$i] ?? ''; // Field linking to related record
            $databaseId = $arrRep[\Q_DATABASEID][$i] ?? '';

            if ($sourceTable === '' || $idField === '' || $foreignIdField === '' || $controlId === '') {
                continue;
            }

            // Get the target connection (may be different database)
            $targetConn = $conn;
            if ($databaseId !== '') {
                $connString = \CMA_connect_GetStringByID($databaseId);
                if ($connString) {
                    $targetConn = Database::getConnection($connString);
                }
            }

            // Get form data
            $selectedIdsRaw = $data['chklst_' . $controlId] ?? '';
            $allIdsRaw = $data['chklstall_' . $controlId] ?? '';

            // Parse comma-separated values, filter to integers only for safety
            $selectedIds = array_filter(
                array_map('intval', explode(',', $selectedIdsRaw)),
                fn($v) => $v > 0
            );
            $allIds = array_filter(
                array_map('intval', explode(',', $allIdsRaw)),
                fn($v) => $v > 0
            );

            // PERFORMANCE FIX: Batch operations instead of N+1 queries
            // Step 1: Delete items that are no longer selected (batch delete)
            if (empty($selectedIds)) {
                // The checklist was emptied (all deselected). Clear ALL of this
                // record's rows for the relation, independent of $allIds — the
                // client may not send the full option list, so the delta-delete
                // below would leave the old rows in place ("remove all shapes/
                // colors was not saved, empty value ignored").
                try {
                    $stmt = $targetConn->prepare(sprintf(
                        "DELETE FROM %s WHERE %s = ?",
                        SQL::identifier($sourceTable),
                        SQL::identifier($idField)
                    ));
                    $stmt->execute([$recordId]);
                } catch (\Exception $e) {
                    Logger::error("CheckList clear-all error", ['error' => $e->getMessage()]);
                }
            } elseif (!empty($allIds)) {
                $idsToDelete = array_diff($allIds, $selectedIds);
                if (!empty($idsToDelete)) {
                    $placeholders = implode(',', array_fill(0, count($idsToDelete), '?'));
                    $deleteSql = sprintf(
                        "DELETE FROM %s WHERE %s = ? AND %s IN (%s)",
                        SQL::identifier($sourceTable),
                        SQL::identifier($idField),
                        SQL::identifier($foreignIdField),
                        $placeholders
                    );

                    try {
                        $stmt = $targetConn->prepare($deleteSql);
                        $params = array_merge([$recordId], array_values($idsToDelete));
                        $stmt->execute($params);
                    } catch (\Exception $e) {
                        Logger::error("CheckList delete error", ['error' => $e->getMessage()]);
                    }
                }
            }

            // Step 2: Get existing relationships in one query (batch read)
            $existingIds = [];
            if (!empty($selectedIds)) {
                $placeholders = implode(',', array_fill(0, count($selectedIds), '?'));
                $existsSql = sprintf(
                    "SELECT %s FROM %s WHERE %s = ? AND %s IN (%s)",
                    SQL::identifier($foreignIdField),
                    SQL::identifier($sourceTable),
                    SQL::identifier($idField),
                    SQL::identifier($foreignIdField),
                    $placeholders
                );

                try {
                    $stmt = $targetConn->prepare($existsSql);
                    $params = array_merge([$recordId], $selectedIds);
                    $stmt->execute($params);
                    while ($row = $stmt->fetch(\PDO::FETCH_NUM)) {
                        $existingIds[] = (int)$row[0];
                    }
                } catch (\Exception $e) {
                    Logger::error("CheckList exists check error", ['error' => $e->getMessage()]);
                }
            }

            // Step 3: Insert only new items (batch insert)
            $newIds = array_diff($selectedIds, $existingIds);
            if (!empty($newIds)) {
                // Build batch INSERT with multiple VALUES
                $valuesSql = implode(',', array_fill(0, count($newIds), '(?, ?)'));
                $insertSql = sprintf(
                    "INSERT INTO %s (%s, %s) VALUES %s",
                    SQL::identifier($sourceTable),
                    SQL::identifier($idField),
                    SQL::identifier($foreignIdField),
                    $valuesSql
                );

                try {
                    $stmt = $targetConn->prepare($insertSql);
                    $params = [];
                    foreach ($newIds as $foreignId) {
                        $params[] = $recordId;
                        $params[] = $foreignId;
                    }
                    $stmt->execute($params);
                } catch (\Exception $e) {
                    Logger::error("CheckList batch insert error", ['error' => $e->getMessage()]);
                }
            }
        }
    }

    /**
     * Save sortlist values
     *
     * Sortlists update the SortOrder field in the linking table.
     * The form submits:
     * - srtlst_{controlId}_info: comma-separated IDs in sort order
     */
    protected function saveSortlistValues(array|\ArrayAccess $arrRep, $recordId, array $data, $conn): void
    {
        $rowCount = count($arrRep[\Q_FIELDNAME] ?? []);

        for ($i = 0; $i < $rowCount; $i++) {
            $controlType = (int)($arrRep[\Q_CONTROLTYPEID][$i] ?? 0);
            if ($controlType !== FormRenderer::TYPE_SORTLIST) {
                continue;
            }

            $controlId = $arrRep[\Q_CONTROLID][$i] ?? '';
            $sourceTable = $arrRep[\Q_SOURCETABLE][$i] ?? '';
            $idField = $arrRep[\Q_CTRLIDFIELD][$i] ?? ''; // The ID field of the sortable items

            if ($sourceTable === '' || $idField === '' || $controlId === '') {
                continue;
            }

            // Get the sorted order from form data
            $sortOrderRaw = $data['srtlst_' . $controlId . '_info'] ?? '';
            $sortedIds = array_filter(
                array_map('intval', explode(',', $sortOrderRaw)),
                fn($v) => $v > 0
            );

            if (empty($sortedIds)) {
                continue;
            }

            // PERFORMANCE FIX: Batch UPDATE using CASE statement instead of N queries
            // Build: UPDATE table SET SortOrder = CASE id WHEN 1 THEN 0 WHEN 2 THEN 1 ... END WHERE id IN (1,2,...)
            $caseParts = [];
            $idPlaceholders = [];
            $params = [];

            foreach ($sortedIds as $position => $itemId) {
                $caseParts[] = "WHEN ? THEN ?";
                $params[] = $itemId;
                $params[] = $position;
                $idPlaceholders[] = '?';
            }

            // Add the IDs again for the WHERE IN clause
            foreach ($sortedIds as $itemId) {
                $params[] = $itemId;
            }

            $updateSql = sprintf(
                "UPDATE %s SET SortOrder = CASE %s %s END WHERE %s IN (%s)",
                SQL::identifier($sourceTable),
                SQL::identifier($idField),
                implode(' ', $caseParts),
                SQL::identifier($idField),
                implode(',', $idPlaceholders)
            );

            try {
                $stmt = $conn->prepare($updateSql);
                $stmt->execute($params);
            } catch (\Exception $e) {
                Logger::error("SortList batch save error", ['error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Save values for custom renderer fields
     *
     * Handles special fields like user_groups, form_notifications, etc.
     * These fields store data in separate tables, not the main record table.
     */
    public function saveCustomRendererValues(FormDefinition $formDef, $recordId, array $data): void
    {
        // Check if this is the users form - always save user_groups (even if empty)
        // When no checkboxes are selected, the field won't be in POST, so use empty array
        if ($formDef->getFormName() === 'users') {
            // Check if form has the user_groups field (custom renderer)
            $hasUserGroupsField = false;
            $jsonData = $formDef->getJsonData();
            $fields = $jsonData['fields'] ?? [];
            foreach ($fields as $field) {
                if (($field['name'] ?? '') === 'user_groups' && ($field['renderer'] ?? '') === 'security_groups') {
                    $hasUserGroupsField = true;
                    break;
                }
            }
            if ($hasUserGroupsField) {
                $groupIds = $data['user_groups'] ?? [];
                $this->saveUserGroups($recordId, $groupIds);
            }
        }

        // Check if this is the groups form - save group menu/form rights and group members
        if ($formDef->getFormName() === 'groups') {
            $this->saveGroupRights($recordId, $data);

            // Check if form has the group_members field (custom renderer)
            $hasGroupMembersField = false;
            $jsonData = $formDef->getJsonData();
            $fields = $jsonData['fields'] ?? [];
            foreach ($fields as $field) {
                if (($field['name'] ?? '') === 'group_members' && ($field['renderer'] ?? '') === 'group_members') {
                    $hasGroupMembersField = true;
                    break;
                }
            }
            if ($hasGroupMembersField) {
                $userIds = $data['group_members'] ?? [];
                $this->saveGroupMembers($recordId, $userIds);
            }
        }

        // Save form notifications for users form
        if ($formDef->getFormName() === 'users') {
            $hasFormNotifications = false;
            $hasDataNotifications = false;
            $jsonData = $formDef->getJsonData();
            $fields = $jsonData['fields'] ?? [];
            foreach ($fields as $field) {
                if (($field['renderer'] ?? '') === 'form_notifications') {
                    $hasFormNotifications = true;
                }
                if (($field['renderer'] ?? '') === 'data_notifications') {
                    $hasDataNotifications = true;
                }
            }
            if ($hasFormNotifications) {
                $this->saveFormNotifications($recordId, $data['form_notifications'] ?? []);
            }
            if ($hasDataNotifications) {
                $this->saveDataNotifications($recordId, $data['data_notifications'] ?? []);
            }
        }
    }

    /**
     * Save user group memberships
     *
     * Updates tblGroupMembers for the given user.
     * Replaces all existing memberships with the new selection.
     *
     * @param int|string $userId User ID
     * @param array $groupIds Array of group IDs the user should belong to
     */
    protected function saveUserGroups($userId, $groupIds): void
    {
        if (!$userId) {
            return;
        }

        // Ensure groupIds is an array
        if (!Arr::isArray($groupIds)) {
            $groupIds = [];
        }

        // Filter to valid integer IDs
        $groupIds = array_filter(
            array_map('intval', $groupIds),
            fn($v) => $v > 0
        );

        try {
            // Get users database connection
            $usersConn = Database::getConnection('users');
            if (!$usersConn) {
                Logger::error("saveUserGroups: Failed to get users database connection");
                return;
            }

            $userId = (int)$userId;

            // Delete all existing memberships for this user
            $deleteSql = "DELETE FROM tblGroupMembers WHERE fkUser = ?";
            $stmt = $usersConn->prepare($deleteSql);
            $stmt->execute([$userId]);

            // Insert new memberships
            if (!empty($groupIds)) {
                $insertSql = "INSERT INTO tblGroupMembers (fkUser, fkGroup) VALUES (?, ?)";
                $stmt = $usersConn->prepare($insertSql);

                foreach ($groupIds as $groupId) {
                    $stmt->execute([$userId, $groupId]);
                }
            }

            Logger::info("saveUserGroups: Saved group memberships", ['userId' => $userId, 'count' => count($groupIds)]);
        } catch (\Exception $e) {
            Logger::error("saveUserGroups: Error", ['error' => $e->getMessage()]);
        }
    }

    /**
     * Save group members
     *
     * Updates tblGroupMembers for the given group.
     * Replaces all existing members with the new selection.
     *
     * @param int|string $groupId Group ID
     * @param array $userIds Array of user IDs that should belong to this group
     */
    protected function saveGroupMembers($groupId, $userIds): void
    {
        // Membership of group 0 "Iedereen" is implicit for every user (SecurityHelper merges
        // its rights for everyone), so it has no member list to save.
        if ($groupId === null || $groupId === '' || $groupId === false || (int)$groupId === 0) {
            return;
        }

        // Ensure userIds is an array
        if (!Arr::isArray($userIds)) {
            $userIds = [];
        }

        // Filter to valid integer IDs
        $userIds = array_filter(
            array_map('intval', $userIds),
            fn($v) => $v > 0
        );

        try {
            // Get users database connection
            $usersConn = Database::getConnection('users');
            if (!$usersConn) {
                Logger::error("saveGroupMembers: Failed to get users database connection");
                return;
            }

            $groupId = (int)$groupId;

            // Delete all existing members for this group
            $deleteSql = "DELETE FROM tblGroupMembers WHERE fkGroup = ?";
            $stmt = $usersConn->prepare($deleteSql);
            $stmt->execute([$groupId]);

            // Insert new members
            if (!empty($userIds)) {
                $insertSql = "INSERT INTO tblGroupMembers (fkUser, fkGroup) VALUES (?, ?)";
                $stmt = $usersConn->prepare($insertSql);

                foreach ($userIds as $userId) {
                    $stmt->execute([$userId, $groupId]);
                }
            }

            Logger::info("saveGroupMembers: Saved group members", ['groupId' => $groupId, 'count' => count($userIds)]);
        } catch (\Exception $e) {
            Logger::error("saveGroupMembers: Error", ['error' => $e->getMessage()]);
        }
    }

    /**
     * Save group access rights to menus and forms
     *
     * Parses POST data for group_menu_rights and group_report_rights fields
     * and saves them to tblGroupRights.
     *
     * Field name format:
     * - group_menu_rights_menu_{menuId} = access level (0, 10, 30)
     * - group_menu_rights_form_{formId} = access level (0, 10, 30)
     * - group_menu_rights_menu_{menuId}_btn1..5 = button checkbox (1 if checked)
     * - group_report_rights_report_{reportId} = access level (0, 10, 30)
     *
     * @param int|string $groupId Group ID
     * @param array $data POST data array
     */
    protected function saveGroupRights($groupId, array $data): void
    {
        // Group 0 "Iedereen" is a real group with editable rights; only a missing id is a no-op.
        if ($groupId === null || $groupId === '' || $groupId === false) {
            Logger::debug("saveGroupRights: No groupId provided");
            return;
        }

        // Debug: Log all keys that match group_menu_rights pattern
        $rightsKeys = array_filter(array_keys($data), fn($k) => strpos($k, 'group_menu_rights') === 0 || strpos($k, 'group_report_rights') === 0);
        Logger::info("saveGroupRights: Called for group $groupId, found " . count($rightsKeys) . " rights keys");
        if (count($rightsKeys) > 0) {
            Logger::info("saveGroupRights: First 10 rights keys", ['keys' => array_slice($rightsKeys, 0, 10)]);
            // Log first 3 key-value pairs for debugging
            $samples = [];
            foreach (array_slice($rightsKeys, 0, 3) as $k) {
                $samples[$k] = $data[$k] ?? '(not set)';
            }
            Logger::info("saveGroupRights: Sample values", $samples);
        } else {
            // Log ALL keys to see what's in the data array
            Logger::info("saveGroupRights: No rights keys found. All data keys", ['allKeys' => array_slice(array_keys($data), 0, 20)]);
        }

        try {
            $usersConn = Database::getConnection('users');
            if (!$usersConn) {
                Logger::error("saveGroupRights: Failed to get users database connection");
                return;
            }

            $groupId = (int)$groupId;
            $rights = [];

            // Parse group_menu_rights fields from POST data
            foreach ($data as $key => $value) {
                // Match patterns like: group_menu_rights_menu_123 or group_menu_rights_form_456
                if (preg_match('/^group_menu_rights_(menu|form)_(\d+)$/', $key, $matches)) {
                    $type = $matches[1];
                    $objectId = (int)$matches[2];
                    $typeId = ($type === 'menu') ? 10 : 30; // 10 = menu, 30 = form
                    $accessLevel = (int)$value;

                    $rightKey = $typeId . '_' . $objectId;
                    if (!isset($rights[$rightKey])) {
                        $rights[$rightKey] = [
                            'typeId' => $typeId,
                            'objectId' => $objectId,
                            'accessLevel' => 0,
                            'buttons' => [false, false, false, false, false]
                        ];
                    }
                    $rights[$rightKey]['accessLevel'] = $accessLevel;
                }
                // Match button patterns: group_menu_rights_menu_123_btn1
                elseif (preg_match('/^group_menu_rights_(menu|form)_(\d+)_btn(\d)$/', $key, $matches)) {
                    $type = $matches[1];
                    $objectId = (int)$matches[2];
                    $buttonIdx = (int)$matches[3] - 1; // Convert 1-5 to 0-4
                    $typeId = ($type === 'menu') ? 10 : 30;

                    $rightKey = $typeId . '_' . $objectId;
                    if (!isset($rights[$rightKey])) {
                        $rights[$rightKey] = [
                            'typeId' => $typeId,
                            'objectId' => $objectId,
                            'accessLevel' => 0,
                            'buttons' => [false, false, false, false, false]
                        ];
                    }
                    if ($buttonIdx >= 0 && $buttonIdx < 5) {
                        // Accept '1', 'True', 'true', or 'on' as checked value
                        $rights[$rightKey]['buttons'][$buttonIdx] = ($value == '1' || strtolower($value) === 'true' || $value === 'on');
                    }
                }
                // Match report rights: group_report_rights_report_123
                // Report rights are checkboxes, so value is "1" or "True" when checked
                elseif (preg_match('/^group_report_rights_report_(\d+)$/', $key, $matches)) {
                    $objectId = (int)$matches[1];
                    // Checkbox value: "1", "True", "true", "on" = has access (level 10)
                    $isChecked = ($value == '1' || strtolower($value) === 'true' || $value === 'on');
                    $accessLevel = $isChecked ? 10 : 0; // 10 = read access for reports
                    $typeId = 20; // 20 = report

                    $rightKey = $typeId . '_' . $objectId;
                    $rights[$rightKey] = [
                        'typeId' => $typeId,
                        'objectId' => $objectId,
                        'accessLevel' => $accessLevel,
                        'buttons' => [false, false, false, false, false]
                    ];
                }
            }

            // Debug: Log parsed rights
            Logger::info("saveGroupRights: Parsed " . count($rights) . " unique rights from data");
            if (count($rights) > 0) {
                $sample = array_slice($rights, 0, 2, true);
                Logger::info("saveGroupRights: Sample parsed rights", ['sample' => $sample]);
            }

            // Delete existing rights for this group (menu and form types)
            $deleteSql = "DELETE FROM tblGroupRights WHERE fkGroup = ? AND secObjectType IN (10, 20, 30)";
            $stmt = $usersConn->prepare($deleteSql);
            $stmt->execute([$groupId]);

            // Insert new rights (only for non-zero access levels or with buttons)
            $insertSql = "INSERT INTO tblGroupRights (fkGroup, secObjectType, secObjectID, secAccessType, " .
                "secButton1, secButton2, secButton3, secButton4, secButton5) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt = $usersConn->prepare($insertSql);

            $savedCount = 0;
            foreach ($rights as $right) {
                // Only save if access level > 0 or any button is enabled
                $hasButtons = in_array(true, $right['buttons'], true);
                if ($right['accessLevel'] > 0 || $hasButtons) {
                    $stmt->execute([
                        $groupId,
                        $right['typeId'],
                        $right['objectId'],
                        $right['accessLevel'],
                        $right['buttons'][0] ? 1 : 0,
                        $right['buttons'][1] ? 1 : 0,
                        $right['buttons'][2] ? 1 : 0,
                        $right['buttons'][3] ? 1 : 0,
                        $right['buttons'][4] ? 1 : 0
                    ]);
                    $savedCount++;
                }
            }

            Logger::info("saveGroupRights: Saved rights", ['groupId' => $groupId, 'count' => $savedCount]);
        } catch (\Exception $e) {
            Logger::error("saveGroupRights: Error", ['error' => $e->getMessage()]);
        }
    }

    /**
     * Save form notification subscriptions for a user
     *
     * Updates tblNotifications: which forms this user receives email notifications for.
     * Uses delete-then-insert pattern (same as saveUserGroups).
     */
    protected function saveFormNotifications($userId, $formIds): void
    {
        if (!$userId) return;

        if (!Arr::isArray($formIds)) {
            $formIds = [];
        }

        $formIds = array_filter(
            array_map('intval', $formIds),
            fn($v) => $v > 0
        );

        try {
            $usersConn = Database::getConnection('users');
            if (!$usersConn) {
                Logger::error("saveFormNotifications: Failed to get users database connection");
                return;
            }

            $userId = (int)$userId;

            // Delete existing subscriptions
            $stmt = $usersConn->prepare("DELETE FROM tblNotifications WHERE fkUserID = ?");
            $stmt->execute([$userId]);

            // Insert new subscriptions
            if (!empty($formIds)) {
                $stmt = $usersConn->prepare("INSERT INTO tblNotifications (fkUserID, fkFormID) VALUES (?, ?)");
                foreach ($formIds as $formId) {
                    $stmt->execute([$userId, $formId]);
                }
            }

            Logger::info("saveFormNotifications: Saved", ['userId' => $userId, 'count' => count($formIds)]);
        } catch (\Exception $e) {
            Logger::error("saveFormNotifications: Error", ['error' => $e->getMessage()]);
        }
    }

    /**
     * Save data notification settings for a user
     *
     * Updates tblUserDataNotifications: data source expiry alerts.
     * Each entry has fkStore, notAantalDagen, notParameter, notBeschrijving.
     */
    protected function saveDataNotifications($userId, $notifications): void
    {
        if (!$userId) return;

        if (!Arr::isArray($notifications)) {
            $notifications = [];
        }

        try {
            $usersConn = Database::getConnection('users');
            if (!$usersConn) {
                Logger::error("saveDataNotifications: Failed to get users database connection");
                return;
            }

            $userId = (int)$userId;

            // Delete existing notifications
            $stmt = $usersConn->prepare("DELETE FROM tblUserDataNotifications WHERE fkUser = ?");
            $stmt->execute([$userId]);

            // Insert new notifications (each item has storeId, days, parameter, description)
            if (!empty($notifications)) {
                $stmt = $usersConn->prepare(
                    "INSERT INTO tblUserDataNotifications (fkUser, fkStore, notAantalDagen, notParameter, notBeschrijving) VALUES (?, ?, ?, ?, ?)"
                );
                foreach ($notifications as $notif) {
                    if (!empty($notif['storeId'])) {
                        $stmt->execute([
                            $userId,
                            (int)$notif['storeId'],
                            (int)($notif['days'] ?? 0),
                            $notif['parameter'] ?? '',
                            $notif['description'] ?? ''
                        ]);
                    }
                }
            }

            Logger::info("saveDataNotifications: Saved", ['userId' => $userId, 'count' => count($notifications)]);
        } catch (\Exception $e) {
            Logger::error("saveDataNotifications: Error", ['error' => $e->getMessage()]);
        }
    }

}
