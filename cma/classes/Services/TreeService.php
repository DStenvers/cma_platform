<?php

namespace Cma\Services;

use App\Library\Application;
use App\Library\Cookie;
use App\Library\Database;
use App\Library\Server;
use App\Library\SQL;
use Cma\FormDefinition;
use Cma\JsonFormLoader;
use Cma\ListMode;
use Cma\SecurityHelper;

/**
 * Tree Service
 *
 * Handles tree/hierarchical list display for forms.
 * Extracted from ListService for better maintainability.
 */
class TreeService extends BaseFormService
{
    /**
     * Get tree HTML for list panel (matches list.php GetTree() output exactly)
     *
     * @param int $formId Form ID
     * @param int|null $activeId Currently active record ID
     * @param array $options Options: search, filters
     * @return array ['success' => bool, 'html' => string, 'count' => int]
     */
    public static function getTreeHtml(int $formId, ?int $activeId = null, array $options = []): array
    {
        $startTime = microtime(true);
        $timing = [];
        PerformanceLogger::startTimer('getTreeHtml');

        try {
            // Use consolidated helper - checks access and loads form in one call
            $formResult = self::requireForm($formId);
            if (isset($formResult['error'])) {
                return $formResult;
            }
            $formDef = $formResult['formDef'];
            $arrRep = $formResult['arrRep'];
            $rights = $formResult['accessLevel'];

            // OPTIMIZATION: Use FormDefinition getters instead of redundant SQL query
            $formName = $formDef->getFormName() ?? '';
            $idField = $formDef->getFormIdField() ?? 'ID';
            $listSql = $formDef->getNameQuery() ?? '';
            $group1Field = $formDef->getGroup1Field() ?? '';
            $group2Field = $formDef->getGroup2Field() ?? '';
            $group3Field = $formDef->getGroup3Field() ?? '';
            $detailField = $formDef->getDetailField() ?? '';
            $blnSecurityByUser = $formDef->getSecurityByUser();
            $filterFieldName = $formDef->getFilterFieldName() ?? '';
            $activeField = $formDef->getActiveField();
            $connectionString = $formDef->getConnectionString();

            // Check for NameQuery
            if (empty($listSql)) {
                return self::error('Geen lijst query (NameQuery) beschikbaar voor formulier ' . $formId);
            }

            // Check user-level security
            $blnCheckUser = false;
            if ($blnSecurityByUser) {
                $blnCheckUser = $rights == SecurityHelper::ACCESS_CHANGE_OWN_DATA;
            }

            // Open data connection
            $conn = Database::getConnection($connectionString);

            // Get search/filter options
            $search = $options['search'] ?? '';
            $filters = $options['filters'] ?? [];

            // Determine if filtering is required
            $filterMode = ListMode::FILTER_NONE;
            $filterValue = '';

            // Check if form has forced filtering via FilterFieldName
            if ($filterFieldName !== '' && $filterFieldName !== null && $filterFieldName !== '0' && $search === '') {
                $filterValue = $filters[$filterFieldName] ?? '';
                if ($filterValue === '') {
                    $filterMode = ListMode::FILTER_REPOSITORY_FORCED;
                }
            }

            // If filtering is required but not provided, return empty with filter info
            if ($filterMode === ListMode::FILTER_REPOSITORY_FORCED && $search === '' && $filterValue === '') {
                $displayFormName = str_replace('_', ' ', $formName);
                $filterCaption = $formDef->getFilterCaption() ?? '';

                if ($filterMode === ListMode::FILTER_REPOSITORY_FORCED && $filterCaption !== '') {
                    $cleanCaption = preg_replace('/^selecteer\s+de\s+/i', '', $filterCaption);
                    $cleanCaption = ucfirst($cleanCaption);
                    $message = 'Selecteer een ' . lcfirst($cleanCaption);
                } elseif ($filterMode === ListMode::FILTER_REPOSITORY_FORCED && $filterFieldName !== '') {
                    $message = 'Selecteer ' . $filterFieldName;
                } else {
                    $message = 'Teveel gegevens om allemaal te tonen, gebruik zoeken om gegevens te filteren';
                }

                return [
                    'success' => true,
                    'html' => '<div id="simpletree"><div class="titel">' . $displayFormName . '</div><div class="filter-required">' . htmlspecialchars($message) . '</div></div>',
                    'count' => 0,
                    'filterMode' => $filterMode,
                    'filterFieldName' => $filterFieldName,
                    'requiresFilter' => true,
                ];
            }

            // Apply search filter if provided
            if ($search !== '') {
                if ($detailField !== '') {
                    $listSql = SQL::addWhere($listSql, "[$detailField] LIKE " . SQL::postString('%' . $search . '%'));
                }
            }

            // Apply field-specific filters from search panel
            if (!empty($filters)) {
                $listSql = ListServiceHelper::applySearchFilters($listSql, $filters, $arrRep);
            }

            // Apply TOP limit: use form-specific limit or default (800 records max)
            $formLimit = $formDef->getListLimit() ?? 800;
            $listSql = SQL::addTop($listSql, $formLimit, $conn);

            $timing['prepare'] = round((microtime(true) - $startTime) * 1000, 1);
            $queryStart = microtime(true);

            $rs = Database::openRS($listSql, $conn);
            if ($rs === null) {
                return ListServiceHelper::queryError($listSql);
            }

            $timing['query'] = round((microtime(true) - $queryStart) * 1000, 1);
            $timing['conn_status'] = Database::getLastConnectionStatus();
            $renderStart = microtime(true);

            // Generate tree HTML using array and implode for performance
            $htmlParts = [];
            $count = 0;
            $bSimpleTree = ($group1Field === '');
            $formClass = strtolower(str_replace(' ', '_', $formName ?? ''));
            $displayFormName = str_replace('_', ' ', $formName);

            if ($rs->EOF) {
                $htmlParts[] = '<div id="simpletree"><div class=titel>' . $displayFormName . '</div><div class="no-data">Geen gegevens om weer te geven</div></div>';
            } else {
                if ($bSimpleTree) {
                    $htmlParts[] = '<div id="simpletree"><div class=titel>' . $displayFormName . '</div>';
                }

                // For grouped trees, collect flat items then assemble into tree
                $flatItems = [];

                $prevLevel1 = '';
                $prevLevel2 = '';
                $prevLevel3 = '';

                // Cache lowercase field names before loop
                $idFieldLower = strtolower($idField ?? '');
                $detailFieldLower = (!empty($detailField)) ? strtolower($detailField) : '';
                $group1FieldLower = (!empty($group1Field)) ? strtolower($group1Field) : '';
                $group2FieldLower = (!empty($group2Field)) ? strtolower($group2Field) : '';
                $group3FieldLower = (!empty($group3Field)) ? strtolower($group3Field) : '';
                $activeFieldLower = (!empty($activeField)) ? strtolower($activeField) : '';

                while (!$rs->EOF) {
                    $row = $rs->fields;
                    $rowLower = array_change_key_case((array)$row, CASE_LOWER);
                    $rowLower = \App\Library\Str::toUtf8($rowLower);

                    $recordId = $rowLower[$idFieldLower] ?? '';
                    $detail = ($detailFieldLower !== '') ? ($rowLower[$detailFieldLower] ?? '') : '';
                    $group1 = ($group1FieldLower !== '') ? ($rowLower[$group1FieldLower] ?? '') : '';
                    $group2 = ($group2FieldLower !== '') ? ($rowLower[$group2FieldLower] ?? '') : '';
                    $group3 = ($group3FieldLower !== '') ? ($rowLower[$group3FieldLower] ?? '') : '';

                    $activeValue = ($activeFieldLower !== '') ? ($rowLower[$activeFieldLower] ?? null) : null;
                    $statusClass = '';
                    if ($activeValue !== null) {
                        $statusClass = ($activeValue == 1 || $activeValue === '1' || $activeValue === true) ? 'green' : 'red';
                    }

                    $blnShowIt = true;
                    if ($blnCheckUser) {
                        $blnShowIt = ($rowLower['userid'] ?? '') == SecurityHelper::getCurrentUserId();
                    }

                    if ($blnShowIt) {
                        $display = '';
                        if ($detailField === '') {
                            foreach ($row as $key => $value) {
                                if (!is_int($key) && strtolower($key) !== $idFieldLower) {
                                    $display .= ',' . $value;
                                }
                            }
                            $display = \App\Library\Date::fixValue(str_replace("\r", ' ', substr($display, 1)));
                        } else {
                            if ($detail !== null && $detail !== '') {
                                $detailStr = is_string($detail) ? $detail : (string)$detail;
                                $display = \App\Library\Date::fixValue(str_replace("\r", ' ', $detailStr));
                            }
                        }

                        // Cap the node label so long memo/detail values (e.g. the
                        // monitoring Notificatie field, which is no longer truncated
                        // in SQL) don't blow out the tree. No-op for short labels.
                        if ($display !== '') {
                            $display = \App\Library\Str::truncate($display, 100, '…');
                        }

                        if ($bSimpleTree) {
                            $activeClass = ($activeId !== null && $activeId == $recordId) ? ' active' : '';
                            $statusAttr = ($statusClass !== '') ? ' ' . $statusClass : '';
                            $htmlParts[] = '<a href="javascript:void(0)" class="' . $formClass . $activeClass . $statusAttr . '" target="R" data-id="' . htmlspecialchars($recordId) . '">' . htmlspecialchars($display) . '</a>';
                        } else {
                            // Collect flat item with group keys for later tree assembly
                            $item = [
                                'label' => $display,
                                'id' => $recordId,
                                'g1' => $group1,
                                'g2' => $group2,
                                'g3' => $group3,
                            ];
                            if ($statusClass !== '') {
                                $item['active'] = ($statusClass === 'green') ? 1 : 0;
                            }
                            $flatItems[] = $item;
                        }

                        $count++;
                    }

                    $rs->MoveNext();
                }

                if ($bSimpleTree) {
                    $htmlParts[] = '</div>';
                }
            }

            $html = implode('', $htmlParts);

            $timing['render'] = round((microtime(true) - $renderStart) * 1000, 1);
            $timing['total'] = round((microtime(true) - $startTime) * 1000, 1);
            $timing['rows'] = $count;

            PerformanceLogger::endTimer('getTreeHtml', [
                'formId' => $formId,
                'count' => $count,
                'hasGrouping' => !empty($group1Field),
            ]);

            $result = [
                'success' => true,
                'html' => $html,
                'count' => $count,
                'hasGrouping' => !empty($group1Field),
                'sql' => $listSql,
                '_timing' => $timing,
            ];

            // For grouped trees, assemble JSON tree from flat items
            if (!$bSimpleTree && !empty($flatItems)) {
                $treeData = self::buildTreeFromFlat($flatItems, $group1Field, $group2Field, $group3Field);
                if (!empty($treeData)) {
                    $result['treeData'] = $treeData;
                    $result['treeTitle'] = $displayFormName;
                    $result['html'] = '';
                }
                // Sanity: if tree building failed but we have items, log and keep html empty
                // so the client knows something went wrong
                if (empty($treeData) && $count > 0) {
                    error_log("TreeService: buildTreeFromFlat returned empty for {$count} items (formId={$formId}, group1={$group1Field})");
                }
            }

            return $result;
        } catch (\Exception $e) {
            PerformanceLogger::endTimer('getTreeHtml', ['error' => $e->getMessage()]);
            return self::error($e->getMessage());
        }
    }

    /**
     * Get tree HTML for JSON form
     *
     * @param string $formName JSON form name
     * @param string|int|null $activeId Active record ID (can be GUID or integer)
     * @param array $options Options
     * @return array ['success' => bool, 'html' => string, 'count' => int]
     */
    public static function getJsonFormTreeHtml(string $formName, string|int|null $activeId = null, array $options = []): array
    {
        try {
            // Load JSON form definition
            $formDef = JsonFormLoader::load($formName);
            if ($formDef === null) {
                return self::error("Formulier '$formName' niet gevonden");
            }

            [$jsonData, $tableName, $idField, $database, $listQuery, $listColumns, $title, $groupFields, $detailField] = self::readTreeDefinition($formDef, $formName);

            // Check access rights using sourceFormId if available
            $sourceFormId = $jsonData['sourceFormId'] ?? null;
            if ($sourceFormId) {
                $accessError = self::checkFormAccess($sourceFormId);
                if ($accessError !== null) {
                    return $accessError;
                }
            } elseif (!SecurityHelper::isAdmin()) {
                return self::error('Geen toegang tot dit formulier');
            }

            // Check if this is a JSON config form
            if ($database === 'json') {
                return self::getJsonConfigTreeHtml($formName, $activeId, $options, $jsonData);
            }

            if (empty($tableName) && empty($listQuery)) {
                return self::error('Formulier heeft geen tabel gedefinieerd');
            }

            // Check if filtering is required
            // Note: filterIdName is for passing filter TO subforms, not requiring filter on THIS form
            $filterFieldName = $jsonData['filter']['field'] ?? '';
            $filterDescription = $jsonData['filter']['description'] ?? '';
            $search = $options['search'] ?? '';
            $filters = $options['filters'] ?? [];

            // The forced filter is only demanded for a plain list: a quick search or
            // extended-search criteria ("In alle records zoeken") look past it.
            if ($filterFieldName !== '' && $search === '' && !ListServiceHelper::hasOtherFilters($filters, $filterFieldName)) {
                $filterValue = $filters[$filterFieldName] ?? '';
                if ($filterValue === '') {
                    $displayFormName = $jsonData['title'] ?? ucfirst(str_replace('_', ' ', $formName));
                    $message = $filterDescription !== '' ? $filterDescription : 'Selecteer een ' . lcfirst(str_replace('fk', '', $filterFieldName));

                    return [
                        'success' => true,
                        'html' => '<div id="simpletree"><div class="titel">' . Server::htmlEncode($displayFormName) . '</div><div class="filter-required">' . Server::htmlEncode($message) . '</div></div>',
                        'count' => 0,
                        'filterMode' => ListMode::FILTER_REPOSITORY_FORCED,
                        'filterFieldName' => $filterFieldName,
                        'requiresFilter' => true,
                    ];
                }
            }

            // Open database connection
            $conn = ListServiceHelper::getJsonFormConnection($database);
            if ($conn === null) {
                return self::error('Database connectie mislukt');
            }

            [$recurseField, $sql, $limit, $bDistinct] = self::buildTreeSql($jsonData, $listQuery, $listColumns, $idField, $detailField, $groupFields, $tableName, $search, $filters, $formName, $options, $conn);
            // Execute query
            $rs = Database::openRS($sql, $conn);
            if ($rs === null) {
                return self::error('Query uitvoering mislukt: ' . ListServiceHelper::verklaarQueryFout(
                    Database::getLastError(), $sql, $tableName, $conn));
            }
            $truncated = false;

            // Determine display field. A detailField that the query does not return
            // is a definition error: say so (old list.asp listed the available
            // columns) instead of silently showing another column.
            $displayFieldName = $detailField ?: '';
            if ($displayFieldName !== '' && !$rs->EOF) {
                $available = array_keys(array_filter(\App\Library\Str::toUtf8($rs->fetchAssoc()), fn($k) => !is_int($k), ARRAY_FILTER_USE_KEY));
                if (!in_array(strtolower($displayFieldName), array_map('strtolower', $available), true)) {
                    return self::error("detailField '$displayFieldName' komt niet voor in de lijstquery van formulier '$formName'. Beschikbare kolommen: " . implode(', ', $available));
                }
            }
            if (empty($displayFieldName) && !empty($listColumns)) {
                $excludeFields = array_map('strtolower', array_filter(array_merge([$idField], $groupFields ?? [])));
                foreach ($listColumns as $col) {
                    $field = $col['field'] ?? '';
                    if ($field && !in_array(strtolower($field), $excludeFields, true)) {
                        $displayFieldName = $field;
                        break;
                    }
                }
            }

            [$imageField, $buildTreeImgSrc, $buildTreeThumbSrc] = self::readTreeImageSettings($jsonData);

            [$htmlParts, $bSimpleTree, $flatItems, $count, $group1Field, $group2Field, $group3Field, $truncated] = self::collectTreeNodes($formName, $groupFields, $recurseField, $title, $rs, $limit, $truncated, $bDistinct, $idField, $displayFieldName, $detailField, $imageField, $buildTreeImgSrc, $buildTreeThumbSrc, $activeId);

            $html = self::finishTreeHtml($bSimpleTree, $count, $htmlParts, $truncated, $limit);
            $hasFullAccess = SecurityHelper::canWriteAtLevel(SecurityHelper::currentUserFormRights(0, $formName), !empty($jsonData['securityByUser']));

            $result = [
                'success' => true,
                'html' => $html,
                'count' => $count,
                'displayMode' => ListMode::DISPLAY_TREE,
                'hasGrouping' => !empty($group1Field),
                'permissions' => [
                    'canAdd' => ($jsonData['allowAdd'] ?? true) && $hasFullAccess,
                    'canEdit' => ($jsonData['allowEdit'] ?? true) && $hasFullAccess,
                    'canCopy' => ($jsonData['allowCopy'] ?? ($jsonData['allowAdd'] ?? true)) && $hasFullAccess,
                    'canDelete' => ($jsonData['allowDelete'] ?? true) && $hasFullAccess,
                ],
            ];

            $result = self::addTreeData($bSimpleTree, $flatItems, $recurseField, $group1Field, $group2Field, $group3Field, $result, $title, $truncated, $limit, $count, $formName);

            return $result;

        } catch (\Exception $e) {
            return self::error($e->getMessage());
        }
    }

    /**
     * De definitie van de boom uitlezen: tabel, id-veld, database, listQuery, kolommen, titel, groepsvelden en detailveld.
     */
    private static function readTreeDefinition($formDef, $formName): array
    {
        $jsonData = $formDef['_json'] ?? [];
        $tableName = $jsonData['table'] ?? '';
        $idField = $jsonData['idField'] ?? 'ID';
        $database = $jsonData['database'] ?? '';
        $listQuery = $jsonData['listQuery'] ?? '';
        $listColumns = $jsonData['listColumns'] ?? [];
        $title = $jsonData['title'] ?? $formName;
        $groupFields = $jsonData['groupFields'] ?? [];
        $detailField = $jsonData['detailField'] ?? '';
        return [$jsonData, $tableName, $idField, $database, $listQuery, $listColumns, $title, $groupFields, $detailField];
    }

    /**
     * De SQL van de boom opbouwen: de query, zoeken, filters, eigen-gegevensfilter en de limiet.
     */
    private static function buildTreeSql($jsonData, $listQuery, $listColumns, $idField, $detailField, $groupFields, $tableName, $search, $filters, $formName, $options, $conn): array
    {
        // Build query
        // Self-referencing tree (old list.asp recurseTree): recurseField is the
        // column holding the parent record's id; records with an empty parent
        // are the roots, a record with children becomes a clickable folder.
        $recurseField = trim((string)($jsonData['recurseField'] ?? ''));

        if (!empty($listQuery)) {
            $sql = $listQuery;
        } else {
            $columns = self::buildJsonColumnList($listColumns, $idField, $detailField, $recurseField !== '' ? array_merge($groupFields, [$recurseField]) : $groupFields);
            $sql = "SELECT $columns FROM [$tableName]";
        }

        // Apply search filter (same fields and " en "-logic as the table view)
        if ($search !== '') {
            $fieldsByName = [];
            foreach ($jsonData['fields'] ?? [] as $fieldDef) {
                if (!empty($fieldDef['name'])) {
                    $fieldsByName[strtolower($fieldDef['name'])] = $fieldDef;
                }
            }
            foreach (ListServiceHelper::quickSearchTerms($search) as $term) {
                $searchConditions = ListServiceHelper::quickSearchConditions($term, $jsonData, $listColumns, $fieldsByName, $tableName, $idField);
                if (!empty($searchConditions)) {
                    $sql = SQL::addWhere($sql, '(' . implode(' OR ', $searchConditions) . ')');
                }
            }
        }

        // Apply field-specific filters
        if (!empty($filters)) {
            $rawFormDef = JsonFormLoader::loadRaw($formName);
            if ($rawFormDef) {
                $sql = ListServiceHelper::applyJsonFormFilters($sql, $filters, $rawFormDef);
            }
        }
        $sql = ListServiceHelper::applyOwnDataFilter($sql, $jsonData, $formName);

        // Row limit, as the table mode and the classic list have: the form's own
        // listLimit, else the request's, else the list_limit setting. Fetched one row
        // beyond the limit to know whether it was hit; the tree then ends with a
        // note instead of silently rendering every row of a large table.
        $limit = (int)($jsonData['listLimit'] ?? $options['limit'] ?? ListMode::listLimit());
        // A DISTINCT query is NOT limited with SELECT DISTINCT TOP n: with a join and an ORDER BY
        // Access then returns the joined rows undistincted (measured: deelnemers, 1001 rows of which
        // 409 distinct ids; the tree showed every name 3-5 times while the table view was fine).
        // The limit is applied while reading instead, after dropping rows identical to an earlier one,
        // which is what DISTINCT is meant to do.
        $bDistinct = self::isDistinctQuery($sql);
        if ($limit > 0 && !$bDistinct) {
            $sql = SQL::addTop($sql, $limit + 1, $conn);
        }
        return [$recurseField, $sql, $limit, $bDistinct];
    }

    /**
     * Het afbeeldingsveld van de boom en de functies die er een bron (en een thumbnail) van maken.
     */
    private static function readTreeImageSettings($jsonData): array
    {
        // Identify an image column (e.g. a product photo) to show as a small
        // thumbnail before the leaf label in the tree. Only renders when the
        // query actually selected the column (a value is present per row).
        $imageField = '';
        $imagePath = '';
        foreach ($jsonData['fields'] ?? [] as $imgF) {
            if (($imgF['type'] ?? '') === 'image' && !empty($imgF['name'])) {
                $imageField = $imgF['name'];
                $imagePath = $imgF['path'] ?? '';
                break;
            }
        }
        $imageBase = trim((string)$imagePath, '/');
        // Full-size URL for a stored image value: external CDN as-is, but skip
        // cloudfront (expired inkoop/auction links that 404 and flood the JS
        // error log); otherwise base-path + encoded filename.
        $buildTreeImgSrc = function ($file) use ($imageBase) {
            $file = trim((string)$file);
            if ($file === '') return '';
            if (preg_match('#^(https?:)?//#i', $file)) {
                return stripos($file, 'cloudfront.net') !== false ? '' : $file;
            }
            return '/' . ($imageBase !== '' ? $imageBase . '/' : '') . rawurlencode($file);
        };
        // Thumbnail src: the smallest responsive WebP for a local image (the
        // tree only shows a tiny thumb — the original is often multi-MB),
        // falling back to the full image (or SVG/external).
        $buildTreeThumbSrc = function ($file) use ($imageBase, $buildTreeImgSrc) {
            $file = trim((string)$file);
            if ($file === '' || preg_match('#^(https?:)?//#i', $file)) {
                return $buildTreeImgSrc($file);
            }
            return \App\Library\ResponsiveImage::smallestWebpThumb($imageBase, $file) ?? $buildTreeImgSrc($file);
        };
        return [$imageField, $buildTreeImgSrc, $buildTreeThumbSrc];
    }

    /**
     * De rijen doorlopen en er de HTML (platte boom) of de groepen (gegroepeerde boom) van opbouwen.
     */
    private static function collectTreeNodes($formName, $groupFields, $recurseField, $title, $rs, $limit, $truncated, $bDistinct, $idField, $displayFieldName, $detailField, $imageField, $buildTreeImgSrc, $buildTreeThumbSrc, $activeId): array
    {
        // Build tree
        $formClass = strtolower(str_replace(' ', '_', $formName ?? ''));
        $htmlParts = [];
        $bSimpleTree = empty($groupFields) && $recurseField === '';

        if ($bSimpleTree) {
            $htmlParts[] = '<div id="simpletree"><div class="titel">' . Server::htmlEncode($title) . '</div>';
        }

        // For grouped trees, collect flat items then assemble into tree
        $flatItems = [];

        $count = 0;
        $prevLevel1 = '';
        $prevLevel2 = '';
        $prevLevel3 = '';
        $group1Field = $groupFields[0] ?? '';
        $group2Field = $groupFields[1] ?? '';
        $group3Field = $groupFields[2] ?? '';

        $fieldMapBuilt = false;
        $fieldMap = [];
        $seenRows = [];   // rows already seen, for a DISTINCT query (see $bDistinct)

        while (!$rs->EOF) {
            if ($limit > 0 && $count >= $limit) {
                $truncated = true;
                break;
            }
            $fields = \App\Library\Str::toUtf8($rs->fetchAssoc());

            if ($bDistinct) {
                $rowKey = self::distinctRowKey($fields);
                if (isset($seenRows[$rowKey])) {
                    $rs->MoveNext();   // the loop advances at its end; skipping must too, or it never ends
                    continue;
                }
                $seenRows[$rowKey] = true;
            }

            if (!$fieldMapBuilt) {
                foreach ($fields as $key => $value) {
                    if (!is_int($key)) {
                        $fieldMap[strtolower($key)] = $key;
                    }
                }
                $fieldMapBuilt = true;
            }

            $getField = function($fieldName) use ($fields, $fieldMap) {
                if (!$fieldName) return '';
                if (isset($fields[$fieldName])) return $fields[$fieldName];
                $lower = strtolower($fieldName);
                if (isset($fieldMap[$lower]) && isset($fields[$fieldMap[$lower]])) {
                    return $fields[$fieldMap[$lower]];
                }
                return '';
            };

            $recordId = $getField($idField) ?: ($fields[$idField] ?? '');

            $display = '';
            if ($displayFieldName) {
                $display = $getField($displayFieldName);
            }
            if ($display === '' && $detailField) {
                $display = $getField($detailField);
            }
            if ($display === '') {
                foreach ($fields as $key => $value) {
                    if (!is_int($key) && strtolower($key) !== strtolower($idField)) {
                        $display = $value;
                        break;
                    }
                }
            }

            $group1 = $group1Field ? $getField($group1Field) : '';
            $group2 = $group2Field ? $getField($group2Field) : '';
            $group3 = $group3Field ? $getField($group3Field) : '';

            // Same clean-up the old list gave item labels: line breaks to spaces,
            // ISO dates to dd-mm-yyyy and Access' English month abbreviations
            // (oct, may) to Dutch (folders already had this)
            $display = \App\Library\Date::fixMonthNames(\App\Library\Date::fixValue(str_replace(["\r\n", "\r", "\n"], ' ', (string)$display)));
            $rawImg = $imageField ? (string)$getField($imageField) : '';
            $imageSrc = $buildTreeImgSrc($rawImg);       // full-size (data-full)
            $imageThumb = $buildTreeThumbSrc($rawImg);   // smallest WebP (src)

            if ($bSimpleTree) {
                $activeClass = ($activeId !== null && $recordId == $activeId) ? ' active' : '';
                $hasThumb = $imageSrc !== '';
                $thumb = $hasThumb
                    ? '<img class="cma-list-thumb cma-tree-thumb" src="' . htmlspecialchars($imageThumb) . '" data-full="' . htmlspecialchars($imageSrc) . '" alt="" loading="lazy">'
                    : '';
                $htmlParts[] = '<a href="javascript:void(0)" class="' . $formClass . $activeClass . ($hasThumb ? ' has-thumb' : '') . '" target="R" data-id="' . htmlspecialchars($recordId) . '">' . $thumb . htmlspecialchars($display) . '</a>';
            } else {
                // Collect flat item with group keys for later tree assembly
                $flatItems[] = [
                    'label' => $display,
                    'id' => $recordId,
                    'g1' => $group1,
                    'g2' => $group2,
                    'g3' => $group3,
                    'image' => $imageThumb,
                    'parent' => $recurseField !== '' ? (string)$getField($recurseField) : '',
                ];
            }

            $count++;
            $rs->MoveNext();
        }
        return [$htmlParts, $bSimpleTree, $flatItems, $count, $group1Field, $group2Field, $group3Field, $truncated];
    }

    /**
     * De HTML van een platte boom afsluiten (met de melding als de limiet is bereikt).
     */
    private static function finishTreeHtml($bSimpleTree, $count, $htmlParts, $truncated, $limit)
    {
        if ($bSimpleTree) {
            if ($count === 0) {
                $htmlParts[] = '<div class="no-data">Geen gegevens gevonden</div>';
            }
            if ($truncated) {
                $htmlParts[] = '<div class="no-data tree-truncated">Alleen de eerste ' . $limit . ' records worden getoond; gebruik het zoekveld om verder te kijken.</div>';
            }
            $htmlParts[] = '</div>';
        }

        $html = implode('', $htmlParts);
        return $html;
    }

    /**
     * De boomdata (mappen en bladeren) voor de gegroepeerde of recursieve boom aan het resultaat toevoegen.
     */
    private static function addTreeData($bSimpleTree, $flatItems, $recurseField, $group1Field, $group2Field, $group3Field, $result, $title, $truncated, $limit, $count, $formName)
    {
        // For grouped trees, assemble JSON tree from flat items
        if (!$bSimpleTree && !empty($flatItems)) {
            $treeData = $recurseField !== ''
                ? self::buildRecursiveTree($flatItems)
                : self::buildTreeFromFlat($flatItems, $group1Field, $group2Field, $group3Field);
            if (!empty($treeData)) {
                $result['treeData'] = $treeData;
                $result['treeTitle'] = $title;
                $result['html'] = $truncated
                    ? '<div class="no-data tree-truncated">Alleen de eerste ' . $limit . ' records worden getoond; gebruik het zoekveld om verder te kijken.</div>'
                    : '';
            }
            if (empty($treeData) && $count > 0) {
                error_log("TreeService: buildTreeFromFlat returned empty for {$count} items (form={$formName}, group1={$group1Field})");
            }
        }
        return $result;
    }

    /**
     * Does this query ask for DISTINCT rows? (DISTINCTROW is a different Access keyword and does not count.)
     */
    public static function isDistinctQuery(string $sql): bool
    {
        return (bool)preg_match('/^\s*SELECT\s+DISTINCT\b/i', $sql);
    }

    /**
     * The identity of a fetched row, to drop rows identical to an earlier one: the values of the
     * named columns (the numeric duplicates of an associative fetch are ignored).
     */
    public static function distinctRowKey(array $fields): string
    {
        $named = array_filter($fields, static fn($key) => !is_int($key), ARRAY_FILTER_USE_KEY);
        return md5(json_encode($named, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * Nest flat items on their 'parent' key (recurseField). A record with children
     * is a folder that is also clickable (it has an id); roots are the records
     * whose parent is empty or unknown, so an orphan still shows up.
     */
    public static function buildRecursiveTree(array $flatItems): array
    {
        $byParent = [];
        $ids = [];
        foreach ($flatItems as $fi) {
            $ids[(string)$fi['id']] = true;
        }
        foreach ($flatItems as $fi) {
            $parent = trim((string)($fi['parent'] ?? ''));
            if ($parent === '' || $parent === '0' || !isset($ids[$parent]) || $parent === (string)$fi['id']) {
                $parent = '';
            }
            $byParent[$parent][] = $fi;
        }
        $build = function (string $parent, array $seen) use (&$build, &$byParent): array {
            $nodes = [];
            foreach ($byParent[$parent] ?? [] as $fi) {
                $id = (string)$fi['id'];
                if (isset($seen[$id])) {
                    continue; // cycle guard
                }
                $children = isset($byParent[$id]) ? $build($id, $seen + [$id => true]) : [];
                $node = [
                    'type' => $children ? 'folder' : 'item',
                    'label' => (string)$fi['label'],
                    'id' => $id,
                    'href' => 'javascript:void(0)',
                ];
                if (!empty($fi['image'])) {
                    $node['image'] = $fi['image'];
                }
                if ($children) {
                    $node['children'] = $children;
                }
                $nodes[] = $node;
            }
            return $nodes;
        };
        return $build('', []);
    }

    /**
     * Build explicit column list from JSON form listColumns definition
     */
    /**
     * Build a nested tree structure from flat items with group keys.
     * Each item has g1/g2/g3 keys for up to 3 levels of grouping.
     * Returns array suitable for cma-tree JSON data attribute.
     */
    private static function buildTreeFromFlat(array $flatItems, string $group1Field, string $group2Field, string $group3Field): array
    {
        $tree = [];
        $folders1 = [];
        $folders2 = [];
        $folders3 = [];

        foreach ($flatItems as $fi) {
            $node = [
                'type' => 'item',
                'label' => $fi['label'],
                'id' => $fi['id'],
                'href' => 'javascript:void(0)',
                'target' => 'R',
            ];
            if (isset($fi['active'])) {
                $node['active'] = $fi['active'];
            }
            if (!empty($fi['image'])) {
                $node['image'] = $fi['image'];
            }

            // Cast to string — group values can be 0, false, null from database
            $g1 = (string)($fi['g1'] ?? '');
            $g2 = (string)($fi['g2'] ?? '');
            $g3 = (string)($fi['g3'] ?? '');

            if ($group1Field === '' || $g1 === '') {
                // No grouping or empty group — add to root (possibly in [leeg] folder)
                if ($group1Field !== '') {
                    if (!isset($folders1['[leeg]'])) {
                        $folders1['[leeg]'] = count($tree);
                        $tree[] = ['type' => 'folder', 'label' => '[leeg]', 'children' => []];
                    }
                    $tree[$folders1['[leeg]']]['children'][] = $node;
                } else {
                    $tree[] = $node;
                }
                continue;
            }

            // Level 1 folder
            if (!isset($folders1[$g1])) {
                $folders1[$g1] = count($tree);
                $tree[] = ['type' => 'folder', 'label' => \App\Library\Date::fixValue($g1), 'children' => []];
            }
            $f1Idx = $folders1[$g1];

            if ($group2Field === '' || $g2 === '') {
                $tree[$f1Idx]['children'][] = $node;
                continue;
            }

            // Level 2 folder
            $g2Key = $g1 . '|' . $g2;
            if (!isset($folders2[$g2Key])) {
                $folders2[$g2Key] = count($tree[$f1Idx]['children']);
                $tree[$f1Idx]['children'][] = ['type' => 'folder', 'label' => \App\Library\Date::fixValue($g2), 'children' => []];
            }
            $f2Idx = $folders2[$g2Key];

            if ($group3Field === '' || $g3 === '') {
                $tree[$f1Idx]['children'][$f2Idx]['children'][] = $node;
                continue;
            }

            // Level 3 folder
            $g3Key = $g2Key . '|' . $g3;
            if (!isset($folders3[$g3Key])) {
                $folders3[$g3Key] = count($tree[$f1Idx]['children'][$f2Idx]['children']);
                $tree[$f1Idx]['children'][$f2Idx]['children'][] = ['type' => 'folder', 'label' => \App\Library\Date::fixValue($g3), 'children' => []];
            }
            $f3Idx = $folders3[$g3Key];
            $tree[$f1Idx]['children'][$f2Idx]['children'][$f3Idx]['children'][] = $node;
        }

        return $tree;
    }

    private static function buildJsonColumnList(array $listColumns, string $idField, string $detailField = '', array $groupFields = []): string
    {
        $columns = [];
        $addedFields = [];

        $columns[] = "[$idField]";
        $addedFields[strtolower($idField)] = true;

        if ($detailField !== '' && !isset($addedFields[strtolower($detailField)])) {
            $columns[] = "[$detailField]";
            $addedFields[strtolower($detailField)] = true;
        }

        foreach ($groupFields as $groupField) {
            if ($groupField !== '' && !isset($addedFields[strtolower($groupField)])) {
                $columns[] = "[$groupField]";
                $addedFields[strtolower($groupField)] = true;
            }
        }

        foreach ($listColumns as $col) {
            $fieldName = $col['field'] ?? '';
            if ($fieldName && !isset($addedFields[strtolower($fieldName)])) {
                $columns[] = "[$fieldName]";
                $addedFields[strtolower($fieldName)] = true;
            }
        }

        if (count($columns) <= 1) {
            return '*';
        }

        return implode(', ', $columns);
    }

    /**
     * Get tree HTML for JSON config form (data stored in JSON files)
     */
    private static function getJsonConfigTreeHtml(string $formName, ?int $activeId, array $options, array $jsonData): array
    {
        // Pass filters from options to ConfigFormService
        $filters = $options['filters'] ?? [];
        $result = ConfigFormService::getListData($formName, $filters);
        if (!$result['success']) {
            return $result;
        }

        $items = $result['data'] ?? [];
        $title = $jsonData['title'] ?? $formName;
        $idField = $jsonData['idField'] ?? 'id';
        $listColumns = $jsonData['listColumns'] ?? [];

        $displayField = '';
        if (!empty($listColumns)) {
            foreach ($listColumns as $col) {
                $field = $col['field'] ?? '';
                if ($field && strtolower($field) !== strtolower($idField)) {
                    $displayField = $field;
                    break;
                }
            }
        }

        $search = strtolower($options['search'] ?? '');
        if ($search !== '') {
            $items = array_filter($items, function($item) use ($search, $idField) {
                // Search in parent form fields
                foreach ($item as $key => $value) {
                    if ($key === '_subforms') continue;
                    if (strtolower($key) !== strtolower($idField) && is_string($value)) {
                        if (stripos($value, $search) !== false) {
                            return true;
                        }
                    }
                }
                // Also match if any subform name/title matches
                foreach ($item['_subforms'] ?? [] as $sub) {
                    if (stripos($sub['form'] ?? '', $search) !== false ||
                        stripos($sub['title'] ?? '', $search) !== false) {
                        return true;
                    }
                }
                return false;
            });
        }

        $formClass = strtolower(str_replace(' ', '_', $formName));
        $html = '<div id="simpletree"><div class="titel">' . Server::htmlEncode($title) . '</div>';

        $count = 0;
        foreach ($items as $item) {
            $recordId = $item[$idField] ?? $item['id'] ?? '';
            $display = '';
            if ($displayField && isset($item[$displayField])) {
                $display = $item[$displayField];
            } else {
                foreach ($item as $key => $value) {
                    if (strtolower($key) !== strtolower($idField) && strtolower($key) !== 'id' && is_scalar($value)) {
                        $display = $value;
                        break;
                    }
                }
            }

            $display = Server::htmlEncode((string)$display);
            $activeClass = ($activeId !== null && $recordId == $activeId) ? ' active' : '';

            // Check if item has subforms (parent form with children)
            $subforms = $item['_subforms'] ?? [];
            if (!empty($subforms)) {
                // Render as collapsible folder with subforms
                $html .= '<details class="tree-folder" open>';
                $html .= '<summary>';
                $html .= '<a href="javascript:void(0)" class="' . $formClass . $activeClass . '" target="R" data-id="' . htmlspecialchars($recordId) . '">' . $display . '</a>';
                $html .= '</summary>';
                $html .= '<div class="tree-folder-children">';
                foreach ($subforms as $sub) {
                    $subId = $sub['form'] ?? '';
                    $subDisplay = Server::htmlEncode($sub['title'] ?? $subId);
                    $subActiveClass = ($activeId !== null && $subId == $activeId) ? ' active' : '';
                    $html .= '<a href="javascript:void(0)" class="' . $formClass . ' tree-subform' . $subActiveClass . '" target="R" data-id="' . htmlspecialchars($subId) . '">' . $subDisplay . '</a>';
                    $count++;
                }
                $html .= '</div></details>';
            } else {
                $html .= '<a href="javascript:void(0)" class="' . $formClass . $activeClass . '" target="R" data-id="' . htmlspecialchars($recordId) . '">' . $display . '</a>';
            }
            $count++;
        }

        if ($count === 0) {
            $html .= '<div class="no-data">Geen gegevens gevonden</div>';
        }

        $html .= '</div>';
        $hasFullAccess = SecurityHelper::isAdmin();

        // Build field definitions for field chooser (same logic as JsonFormService table view)
        $fieldDefs = [];
        $skipTypes = ['groupseparator', 'label', 'hidden', 'password', 'image', 'file', 'checklist', 'sortlist', 'checklisttree', 'checklistinline', 'custom', 'tip', 'ignorefield'];
        $idField = $jsonData['idField'] ?? 'id';
        foreach ($jsonData['fields'] ?? [] as $field) {
            $fieldName = $field['name'] ?? '';
            $fieldType = $field['type'] ?? 'textbox';
            if (empty($fieldName)) continue;
            if (in_array($fieldType, $skipTypes)) continue;
            if (strtolower($fieldName) === strtolower($idField)) continue;
            if (str_starts_with($fieldName, '_')) continue;

            $fieldDefs[] = [
                'name' => $fieldName,
                'caption' => $field['caption'] ?? $fieldName,
                'type' => $fieldType,
            ];
        }

        return [
            'success' => true,
            'html' => $html,
            'count' => $count,
            'displayMode' => ListMode::DISPLAY_TREE,
            'fields' => $fieldDefs,
            'permissions' => [
                'canAdd' => ($jsonData['allowAdd'] ?? true) && $hasFullAccess,
                'canEdit' => ($jsonData['allowEdit'] ?? true) && $hasFullAccess,
                'canCopy' => ($jsonData['allowCopy'] ?? ($jsonData['allowAdd'] ?? true)) && $hasFullAccess,
                'canDelete' => ($jsonData['allowDelete'] ?? true) && $hasFullAccess,
            ],
        ];
    }
}
