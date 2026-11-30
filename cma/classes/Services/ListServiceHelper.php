<?php

declare(strict_types=1);

namespace Cma\Services;

use App\Library\Application;
use App\Library\Arr;
use App\Library\Database;
use App\Library\SQL;
use Cma\FormControlHelper;
use Cma\FormDefinition;
use Cma\SecurityHelper;

/**
 * List Service Helper
 *
 * Contains shared helper methods used by TreeService, TableService,
 * SubformService, and JsonFormService.
 */
class ListServiceHelper
{
    /**
     * Get list SQL for a form
     */
    public static function getListSql(int $formId, FormDefinition $formDef, array $options): ?string
    {
        // Get list SQL from JSON definition first
        $listSql = $formDef->getListQuery();
        if ($listSql !== '' && $listSql !== null) {
            return $listSql;
        }

        // Build default list SQL as fallback
        $tableName = $formDef->getSqlTableName();
        $idField = $formDef->getFormIdField();

        if ($tableName === '' || $idField === '') {
            return null;
        }

        // Build efficient SELECT with only needed columns
        $columns = [$idField];
        $listColumns = $formDef->getListColumns();
        foreach ($listColumns as $col) {
            $fieldName = $col['field'] ?? '';
            if ($fieldName !== '' && !in_array($fieldName, $columns)) {
                $columns[] = $fieldName;
            }
        }

        // Fallback to SELECT * if no columns found
        if (count($columns) <= 1) {
            return "SELECT * FROM $tableName";
        }

        $columnList = implode(', ', array_map(fn($c) => "[$c]", $columns));
        return "SELECT $columnList FROM $tableName";
    }

    /**
     * Apply search filter to SQL using quickSearchFields from form definition
     */
    public static function applySearchFilter(string $sql, string $search, FormDefinition $formDef): string
    {
        $quickFields = $formDef->getQuickFields();
        if (empty($quickFields)) {
            return $sql;
        }

        $searchEscaped = SQL::postString('%' . $search . '%');
        $fields = array_filter(array_map('trim', explode(',', $quickFields)));
        if (empty($fields)) {
            return $sql;
        }

        $conditions = [];
        foreach ($fields as $fieldName) {
            $conditions[] = "[$fieldName] LIKE $searchEscaped";
        }

        return SQL::addWhere($sql, '(' . implode(' OR ', $conditions) . ')');
    }

    /**
     * Apply field-specific search filters to SQL query
     *
     * @param string $sql Original SQL query
     * @param array $filters Field filters from search panel
     * @param array|\ArrayAccess $arrRep Form definition array
     * @return string Modified SQL query with WHERE clauses
     */
    public static function applySearchFilters(string $sql, array $filters, array|\ArrayAccess $arrRep): string
    {
        if (empty($filters)) {
            return $sql;
        }

        // Build field lookup map once - O(n) instead of O(n*m)
        $fieldLookup = [];
        $fieldNames = $arrRep[\Q_FIELDNAME] ?? [];
        $baseFieldNames = $arrRep[\Q_BASEFIELDNAME] ?? [];
        $controlTypes = $arrRep[\Q_CONTROLTYPEID] ?? [];

        foreach ($fieldNames as $i => $name) {
            $nameLower = strtolower((string)($name ?? ''));
            $baseNameLower = strtolower((string)($baseFieldNames[$i] ?? ''));
            if ($nameLower !== '') {
                $fieldLookup[$nameLower] = $i;
            }
            if ($baseNameLower !== '' && !isset($fieldLookup[$baseNameLower])) {
                $fieldLookup[$baseNameLower] = $i;
            }
        }

        foreach ($filters as $columnName => $value) {
            if ($value === '' || $value === null || $columnName === '') {
                continue;
            }

            // O(1) lookup for control type
            $controlType = 0;
            $fieldIndex = null;
            $columnNameLower = strtolower((string)$columnName);
            if (isset($fieldLookup[$columnNameLower])) {
                $fieldIndex = $fieldLookup[$columnNameLower];
                $controlType = (int)($controlTypes[$fieldIndex] ?? 0);
            } else {
                // Skip filters for columns not defined in the form fields
                continue;
            }

            // Range filter (date or number)
            if (Arr::isArray($value) && (isset($value['from']) || isset($value['to']))) {
                $from = $value['from'] ?? '';
                $to = $value['to'] ?? '';

                // Handle date range filters first (try to parse as date)
                if ($from !== '') {
                    $fromDate = self::parseSearchDate($from);
                    $fromNum = SQL::normalizeDecimal($from);
                    if ($fromDate) {
                        $sql = SQL::addWhere($sql, "[$columnName] >= " . SQL::postDateTime($fromDate));
                    } elseif (is_numeric($fromNum)) {
                        $sql = SQL::addWhere($sql, "[$columnName] >= " . floatval($fromNum));
                    }
                }
                if ($to !== '') {
                    $toDate = self::parseSearchDate($to);
                    $toNum = SQL::normalizeDecimal($to);
                    if ($toDate) {
                        $sql = SQL::addWhere($sql, "[$columnName] <= " . SQL::postDateTime($toDate));
                    } elseif (is_numeric($toNum)) {
                        $sql = SQL::addWhere($sql, "[$columnName] <= " . floatval($toNum));
                    }
                }
            }
            // Boolean filter
            elseif ($controlType === FormControlHelper::TYPE_CHECKBOX) {
                $boolVal = ($value === '1' || $value === 1 || $value === true) ? 1 : 0;
                $sql = SQL::addWhere($sql, "[$columnName] = $boolVal");
            }
            // Combobox/select filter - use exact match
            elseif (in_array($controlType, [
                FormControlHelper::TYPE_COMBOBOX,
                FormControlHelper::TYPE_USERLIST,
                FormControlHelper::TYPE_XMLSTORE
            ])) {
                if (is_numeric($value)) {
                    $sql = SQL::addWhere($sql, "[$columnName] = " . (int)$value);
                } else {
                    $sql = SQL::addWhere($sql, "[$columnName] = " . SQL::postString($value));
                }
            }
            // Text filter - use LIKE
            else {
                if (Arr::isArray($value)) {
                    continue;
                }
                $sql = SQL::addWhere($sql, "[$columnName] LIKE " . SQL::postString('%' . $value . '%'));
            }
        }

        return $sql;
    }

    /**
     * Apply field-specific filters for JSON forms
     *
     * @param string $sql Original SQL query
     * @param array $filters Field filters
     * @param array $rawFormDef Raw JSON form definition
     * @return string Modified SQL query with WHERE clauses
     */
    public static function applyJsonFormFilters(string $sql, array $filters, array $rawFormDef): string
    {
        if (empty($filters)) {
            return $sql;
        }

        // Build field type lookup from JSON definition
        $fieldTypes = [];
        foreach ($rawFormDef['fields'] ?? [] as $field) {
            $name = $field['name'] ?? '';
            if ($name !== '') {
                $fieldTypes[strtolower($name)] = $field['type'] ?? 'textbox';
            }
        }

        foreach ($filters as $columnName => $value) {
            if ($value === '' || $value === null || $columnName === '') {
                continue;
            }

            $fieldType = $fieldTypes[strtolower((string) $columnName)] ?? null;

            // Skip filters for columns not defined in the form fields
            // This prevents SQL errors when a filter references a column that doesn't exist in the table
            // (e.g. filterIdName "fkOpleiding" applied to tblOpleidingen where fkOpleiding is not a column)
            if ($fieldType === null) {
                continue;
            }

            // Range filter
            if (Arr::isArray($value) && (isset($value['from']) || isset($value['to']))) {
                $from = $value['from'] ?? '';
                $to = $value['to'] ?? '';

                $isDateField = in_array($fieldType, ['date', 'datetime', 'time']);

                if ($isDateField) {
                    if ($from !== '') {
                        $fromDate = self::parseSearchDate($from);
                        if ($fromDate) {
                            $sql = SQL::addWhere($sql, "[$columnName] >= " . SQL::postDateTime($fromDate));
                        }
                    }
                    if ($to !== '') {
                        $toDate = self::parseSearchDate($to);
                        if ($toDate) {
                            $sql = SQL::addWhere($sql, "[$columnName] <= " . SQL::postDateTime($toDate . ' 23:59:59'));
                        }
                    }
                } else {
                    $fromNum = SQL::normalizeDecimal($from);
                    $toNum = SQL::normalizeDecimal($to);
                    if ($from !== '' && is_numeric($fromNum)) {
                        $sql = SQL::addWhere($sql, "[$columnName] >= " . floatval($fromNum));
                    }
                    if ($to !== '' && is_numeric($toNum)) {
                        $sql = SQL::addWhere($sql, "[$columnName] <= " . floatval($toNum));
                    }
                }
            }
            // Boolean filter
            elseif ($fieldType === 'checkbox') {
                // "= True"/"= False": Access stores Yes/No as -1/0, so "= 1" never matched
                // a checked box there. SQL::processSQL rewrites True/False per dialect
                // (Access -> -1/0, SQL Server -> 1/0, SQLite handles the literal itself).
                $isTrue = ($value === '1' || $value === 1 || $value === true || $value === 'true' || $value === -1 || $value === '-1');
                $sql = SQL::addWhere($sql, "[$columnName] = " . ($isTrue ? 'True' : 'False'));
            }
            // Combobox/select filter
            elseif (in_array($fieldType, ['combobox', 'userlist', 'select'])) {
                if (is_numeric($value)) {
                    $sql = SQL::addWhere($sql, "[$columnName] = " . (int)$value);
                } else {
                    $sql = SQL::addWhere($sql, "[$columnName] = " . SQL::postString($value));
                }
            }
            // Text filter
            else {
                if (Arr::isArray($value)) {
                    continue;
                }
                $sql = SQL::addWhere($sql, "[$columnName] LIKE " . SQL::postString('%' . $value . '%'));
            }
        }

        return $sql;
    }

    /**
     * Are there search-panel criteria besides the (forced) toolbar filter field?
     */
    public static function hasOtherFilters(array $filters, string $filterFieldName): bool
    {
        foreach ($filters as $name => $value) {
            if (strcasecmp((string)$name, $filterFieldName) === 0) continue;
            if (is_array($value)) {
                if (array_filter($value, fn($v) => $v !== '' && $v !== null) !== []) return true;
            } elseif ($value !== '' && $value !== null) {
                return true;
            }
        }
        return false;
    }

    /**
     * Split a quick-search entry on " en " / " and ": every part must match.
     */
    public static function quickSearchTerms(string $search): array
    {
        $terms = preg_split('/\s+(?:en|and)\s+/i', $search) ?: [$search];
        $terms = array_values(array_filter(array_map('trim', $terms), fn($t) => $t !== ''));
        return count($terms) > 0 ? $terms : [$search];
    }

    /**
     * OR-conditions for one quick-search term.
     *
     * quickSearchFields wins when defined. Otherwise the visible list columns are
     * searched (text: LIKE, numeric: exact) PLUS every text-like field of the form
     * itself (textbox, memo, email, url, file, label, directory) — the old list.asp
     * searched all of those, not only the listed columns, so a search on a memo or
     * an unlisted text column finds the record. The record id always matches on
     * a numeric term.
     *
     * Combobox fields are searched on the text the user SEES, not on the stored
     * foreign key: each one adds `[fk] IN (SELECT id FROM ... WHERE display LIKE)`
     * (see comboSearchCondition). That holds for every combobox of the form when
     * quickSearchFields is empty, and for each combobox named in quickSearchFields.
     */
    public static function quickSearchConditions(string $term, array $jsonData, array $listColumns, array $fieldsByName, string $tableName, string $idField): array
    {
        $searchConditions = [];
        $searchEscaped = SQL::postString('%' . $term . '%');

        // In a joined listQuery the form's own columns are qualified with its table.
        $listQuery = (string)($jsonData['listQuery'] ?? '');
        $qualify = $tableName !== '' && stripos($listQuery, ' JOIN ') !== false;
        $formDatabase = strtolower((string)($jsonData['database'] ?? ''));

        $quickSearchFields = $jsonData['quickSearchFields'] ?? '';
        if ($quickSearchFields !== '') {
            $fieldDefs = [];
            foreach ($jsonData['fields'] ?? [] as $fieldDef) {
                if (!empty($fieldDef['name'])) $fieldDefs[strtolower($fieldDef['name'])] = $fieldDef;
            }
            $fields = array_filter(array_map('trim', explode(',', $quickSearchFields)));
            foreach ($fields as $fieldName) {
                $fieldDef = $fieldDefs[strtolower($fieldName)] ?? $fieldsByName[strtolower($fieldName)] ?? null;
                if ($fieldDef !== null && in_array($fieldDef['type'] ?? '', self::COMBO_SEARCH_TYPES, true)) {
                    $column = $qualify ? "[$tableName].[$fieldName]" : "[$fieldName]";
                    $comboCond = self::comboSearchCondition($fieldDef, $column, $term, $formDatabase);
                    if ($comboCond !== null) {
                        $searchConditions[] = $comboCond;
                    }
                    continue;
                }
                $searchConditions[] = "[$fieldName] LIKE $searchEscaped";
            }
        } else {
            $skipTypes = ['checkbox', 'radiogroup', 'combobox', 'select', 'userlist'];
            $numericTypes = ['number', 'integer', 'decimal', 'currency', 'money'];
            $searchNumber = SQL::normalizeDecimal($term);
            $covered = [];
            if (!empty($listColumns)) {
                foreach ($listColumns as $col) {
                    $fieldName = $col['field'] ?? '';
                    if (!$fieldName) continue;

                    $fieldDef = $fieldsByName[strtolower($fieldName)] ?? null;
                    $fieldType = $fieldDef['type'] ?? 'textbox';
                    if (in_array($fieldType, $skipTypes)) continue;
                    $covered[strtolower($fieldName)] = true;

                    if (in_array($fieldType, $numericTypes)) {
                        if (is_numeric($searchNumber)) {
                            $searchConditions[] = "[$fieldName] = " . floatval($searchNumber);
                        }
                        continue;
                    }

                    // CAST-to-text LIKE isn't portable across Access/SQL Server/SQLite
                    $searchConditions[] = "[$fieldName] LIKE $searchEscaped";
                }
            }

            // Text-like fields of the form that are not list columns. In a joined
            // listQuery the column is qualified with the form's table (old behaviour).
            $textTypes = ['textbox', 'memo', 'email', 'url', 'file', 'label', 'directory', 'htmlstrip', 'image'];
            foreach ($jsonData['fields'] ?? [] as $fieldDef) {
                $fieldName = $fieldDef['name'] ?? '';
                $lower = strtolower($fieldName);
                if ($fieldName === '' || isset($covered[$lower]) || $lower === strtolower($idField)) continue;
                if (!in_array($fieldDef['type'] ?? '', $textTypes, true)) continue;
                if (str_starts_with($fieldName, '_') || strpos($fieldName, '[') !== false) continue;
                if (!empty($fieldDef['sql']) || !empty($fieldDef['source'])) continue; // computed, not a column
                $covered[$lower] = true;
                $column = $qualify ? "[$tableName].[$fieldName]" : "[$fieldName]";
                $searchConditions[] = "$column LIKE $searchEscaped";
            }

            // Comboboxes: match on the displayed text of the referenced record.
            foreach ($jsonData['fields'] ?? [] as $fieldDef) {
                $fieldName = $fieldDef['name'] ?? '';
                $lower = strtolower($fieldName);
                if ($fieldName === '' || isset($covered[$lower]) || $lower === strtolower($idField)) continue;
                if (!in_array($fieldDef['type'] ?? '', self::COMBO_SEARCH_TYPES, true)) continue;
                if (str_starts_with($fieldName, '_') || strpos($fieldName, '[') !== false) continue;
                $covered[$lower] = true;
                $column = $qualify ? "[$tableName].[$fieldName]" : "[$fieldName]";
                $comboCond = self::comboSearchCondition($fieldDef, $column, $term, $formDatabase);
                if ($comboCond !== null) {
                    $searchConditions[] = $comboCond;
                }
            }
        }

        // Always allow searching by record ID (numeric exact match)
        $searchId = SQL::normalizeDecimal($term);
        if (is_numeric($searchId)) {
            $idCol = $tableName !== '' ? "[$tableName].[$idField]" : "[$idField]";
            $idCond = "$idCol = " . (int)$searchId;
            if (!in_array($idCond, $searchConditions, true)) {
                $searchConditions[] = $idCond;
            }
        }

        return $searchConditions;
    }

    /** Field types whose stored value is a key into another table (searched on its display text). */
    private const COMBO_SEARCH_TYPES = ['combobox', 'select'];

    /**
     * Quick-search condition for one combobox: the record matches when the text the
     * combo DISPLAYS for its value contains the term.
     *
     *   [fkDocent] IN (SELECT [ID] FROM [tblDocenten] WHERE [VolledigeNaam] LIKE '%jan%')
     *
     * The plain source table is used when displayField is a real column of it (not
     * an alias in the field's sql): that is the cheapest query and does not depend on
     * the combo's own WHERE, which only limits what can be CHOSEN. When displayField
     * is an alias of an expression (`[VolledigeNaam] & ' (' & [code] & ')' AS Descr`)
     * the field's sql becomes a derived table, without its ORDER BY (Access rejects an
     * ORDER BY in a subquery) and without a trailing ';'.
     *
     * Returns null when the combo cannot be searched safely, so it never breaks the
     * list query: no idField/displayField, a combo in another database than the form,
     * sql with record parameters (`[fkOpleiding]`, filled from the open record — Access
     * would ask for a parameter value and the whole list fails), or sql with GROUP BY
     * (SQL::addClause splits the outer query on the first GROUP BY it sees).
     */
    public static function comboSearchCondition(array $fieldDef, string $column, string $term, string $formDatabase = ''): ?string
    {
        $idField = self::plainColumnName((string)($fieldDef['idField'] ?? ''));
        $displayField = self::plainColumnName((string)($fieldDef['displayField'] ?? ''));
        if ($idField === '' || $displayField === '') {
            return null;
        }
        $fieldDatabase = strtolower((string)($fieldDef['database'] ?? ''));
        if ($fieldDatabase !== '' && $fieldDatabase !== $formDatabase) {
            return null;
        }

        $like = SQL::postString('%' . $term . '%');
        $sourceTable = trim((string)($fieldDef['sourceTable'] ?? ''), " []");
        $sql = trim(preg_replace('/\s+ORDER\s+BY\s+.+$/is', '', trim((string)($fieldDef['sql'] ?? ''))) ?? '');
        $sql = trim(rtrim($sql, "; \t\r\n"));
        $isAlias = $sql !== '' && preg_match('/\bAS\s+\[?' . preg_quote($displayField, '/') . '\]?(?![\w])/i', $sql);

        if ($sourceTable !== '' && preg_match('/^\w+$/', $sourceTable) && !$isAlias) {
            return "$column IN (SELECT [$idField] FROM [$sourceTable] WHERE [$displayField] LIKE $like)";
        }
        if ($sql === '' || !preg_match('/^SELECT\s/i', $sql) || preg_match('/\bGROUP\s+BY\b/i', $sql)) {
            return null;
        }
        // Same parameter heuristic as OptionsService::buildComboSql.
        if (preg_match('/\[(?:id|fk[a-z0-9_]*|prod[a-z0-9_]*|parent[a-z0-9_]*|opleiding[a-z0-9_]*)\]/i', $sql)
            || ($sourceTable !== '' && preg_match('/WHERE\s+.*\[[a-z_][a-z0-9_]*\]/is', $sql))) {
            return null;
        }
        return "$column IN (SELECT [$idField] FROM ($sql) AS cma_qs WHERE [$displayField] LIKE $like)";
    }

    /** "[tblDocenten].[VolledigeNaam]" / "tblDocenten.VolledigeNaam" -> "VolledigeNaam"; '' when not a plain name. */
    private static function plainColumnName(string $name): string
    {
        $parts = explode('.', $name);
        $last = trim((string)end($parts), " []");
        return preg_match('/^\w+$/', $last) ? $last : '';
    }

    /**
     * Restrict a list to the current user's own records when the form uses
     * securityByUser and the user only has "Alleen eigen records" (level 20).
     * Like the old list.asp, the row's `userid` column (alias it in listQuery if
     * needed) is compared with the current CMA user id. Full/read rights see all.
     */
    public static function applyOwnDataFilter(string $sql, array $jsonData, string $formName): string
    {
        if (empty($jsonData['securityByUser'])) {
            return $sql;
        }
        $userId = (int)((SecurityHelper::getCurrentUserData()['ID'] ?? SecurityHelper::getCurrentUserId()) ?: 0);
        if (SecurityHelper::checkFormRightsByName($userId, $formName) !== SecurityHelper::ACCESS_CHANGE_OWN_DATA) {
            return $sql;
        }
        return SQL::addWhere($sql, '[userid] = ' . $userId);
    }

    /**
     * Parse search date from various formats to yyyy-mm-dd
     * Accepts: dd-mm-yyyy, yyyy-mm-dd (ISO format from lib-datepicker)
     */
    public static function parseSearchDate(string $dateStr): ?string
    {
        // Try ISO format first (yyyy-mm-dd) - this is what lib-datepicker uses
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $dateStr, $matches)) {
            $year = (int)$matches[1];
            $month = (int)$matches[2];
            $day = (int)$matches[3];

            if (checkdate($month, $day, $year)) {
                return sprintf('%04d-%02d-%02d', $year, $month, $day);
            }
        }

        // Try Dutch format (dd-mm-yyyy)
        if (preg_match('/^(\d{1,2})-(\d{1,2})-(\d{4})$/', $dateStr, $matches)) {
            $day = (int)$matches[1];
            $month = (int)$matches[2];
            $year = (int)$matches[3];

            if (checkdate($month, $day, $year)) {
                return sprintf('%04d-%02d-%02d', $year, $month, $day);
            }
        }
        return null;
    }

    /**
     * Convert control type ID to field type name
     */
    public static function getFieldTypeName(int $controlType): string
    {
        switch ($controlType) {
            case FormControlHelper::TYPE_CHECKBOX:
                return 'checkbox';
            case FormControlHelper::TYPE_COMBOBOX:
            case FormControlHelper::TYPE_USERLIST:
                return 'combobox';
            case FormControlHelper::TYPE_MEMO:
                return 'memo';
            case FormControlHelper::TYPE_EMAIL:
                return 'email';
            case FormControlHelper::TYPE_URL:
                return 'url';
            default:
                return 'textbox';
        }
    }

    /**
     * Get database connection for JSON form
     */
    public static function getJsonFormConnection(string $database)
    {
        switch (strtolower($database)) {
            case 'users':
                return Database::getConnection('users');
            case 'rep':
            case 'repository':
                return Database::getRepConnection();
            case 'json':
                return null;
            case 'data':
            case '':
                return Database::getConnection('data');
        }

        if (is_numeric($database)) {
            $connString = \Cma\CmaRepository::getConnectionStringById((int)$database);
            return \Cma\CmaRepository::resolveConnectionString($connString);
        }

        return Database::getConnection($database);
    }

    /**
     * Parse a comma-separated list of subform indices ("0,2,3"). Index 0 is the
     * first subform and therefore a valid entry; blanks and non-numeric or negative
     * pieces are dropped, duplicates collapse.
     *
     * @return int[]
     */
    public static function parseIndexList(string $param): array
    {
        $indices = [];
        foreach (explode(',', $param) as $piece) {
            $piece = trim($piece);
            if ($piece !== '' && ctype_digit($piece)) {
                $indices[(int)$piece] = (int)$piece;
            }
        }
        return array_values($indices);
    }

    /**
     * Convert a database value to boolean. Access returns a Yes/No field as -1/0
     * (number or string, depending on the driver), and a list query may return a
     * text expression instead: "Ja"/"Yes"/"True"/"-1"/"1"/true are true,
     * "Nee"/"No"/"False"/"0"/0/false/null/'' are false. Every boolean list cell
     * (JsonFormService, SubformService, TableService) uses this one table.
     */
    public static function toBool($value): bool
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return false;
        }
        if ($value === true || $value === 1 || $value === -1) {
            return true;
        }
        if (is_string($value)) {
            $lower = strtolower(trim($value));
            return $lower === 'true' || $lower === 'yes' || $lower === 'ja' || $lower === '-1' || $lower === '1';
        }
        return (bool)$value;
    }

    /**
     * Create query error response with SQL included on local/test environments
     */
    public static function queryError(string $sql): array
    {
        $message = 'Query mislukt: ' . Database::getLastError();

        if (Application::get('local', '') || Application::get('test', '')) {
            $message .= ' | SQL: ' . $sql;
        }

        return ['success' => false, 'error' => $message];
    }

    /**
     * Build column list SQL for JSON forms
     */
    public static function buildJsonColumnList(array $listColumns, string $idField, string $detailField = '', array $groupFields = []): string
    {
        $columns = [$idField];

        // Add group fields
        foreach ($groupFields as $gf) {
            if (!empty($gf) && !in_array($gf, $columns)) {
                $columns[] = $gf;
            }
        }

        // Add detail field
        if ($detailField !== '' && !in_array($detailField, $columns)) {
            $columns[] = $detailField;
        }

        // Add list columns
        foreach ($listColumns as $col) {
            $colName = Arr::isArray($col) ? ($col['name'] ?? $col['field'] ?? '') : $col;
            if (!empty($colName) && !in_array($colName, $columns)) {
                $columns[] = $colName;
            }
        }

        // Wrap column names in brackets
        return implode(', ', array_map(fn($c) => "[$c]", $columns));
    }

    /**
     * Convert control type to field type string
     */
    public static function controlTypeToFieldType(int $controlType): string
    {
        switch ($controlType) {
            case FormControlHelper::TYPE_CHECKBOX:
                return 'boolean';
            case FormControlHelper::TYPE_COMBOBOX:
            case FormControlHelper::TYPE_USERLIST:
                return 'select';
            case FormControlHelper::TYPE_MEMO:
                return 'textarea';
            default:
                return 'text';
        }
    }

    /**
     * Get control type name for debugging
     */
    public static function getControlTypeName(int $controlType): string
    {
        $names = [
            FormControlHelper::TYPE_TEXTBOX => 'textbox',
            FormControlHelper::TYPE_CHECKBOX => 'checkbox',
            FormControlHelper::TYPE_COMBOBOX => 'combobox',
            FormControlHelper::TYPE_USERLIST => 'userlist',
            FormControlHelper::TYPE_MEMO => 'memo',
            FormControlHelper::TYPE_EMAIL => 'email',
            FormControlHelper::TYPE_URL => 'url',
            FormControlHelper::TYPE_GROUPSEPARATOR => 'separator',
            FormControlHelper::TYPE_LABEL => 'label',
        ];

        return $names[$controlType] ?? 'unknown(' . $controlType . ')';
    }

    /**
     * Maak een mislukte lijstquery leesbaar.
     *
     * Access meldt een onbekende kolomnaam niet als onbekende kolom. Het ziet er
     * een parameter in en zegt "Er zijn te weinig parameters. Het verwachte
     * aantal is: 3" — een getal, zonder één naam erbij. Wie dat leest weet dat er
     * drie namen fout zijn, maar niet wélke, en gaat de query met de hand naast
     * de tabel leggen. Dat is precies het werk dat de code zelf kan doen: de
     * kolommen uit de SELECT vergelijken met de kolommen die de tabel heeft.
     *
     * Levert de oorspronkelijke melding plus, als het lukt, de namen die niet
     * bestaan. Lukt het opzoeken niet, dan blijft de oorspronkelijke melding
     * staan — een diagnose die zelf omvalt helpt niemand.
     *
     * @param string $melding  wat de driver zei
     * @param string $sql      de query die faalde
     * @param string $tabel    tabel waar de kolommen vandaan moeten komen
     * @param mixed  $conn     verbinding waarop de query liep
     */
    public static function verklaarQueryFout(string $melding, string $sql, string $tabel, $conn): string
    {
        $uitleg = $melding . "\n" . $sql;

        // Alleen de Access-parameterfout is op deze manier te duiden.
        if (stripos($melding, 'te weinig parameters') === false
            && stripos($melding, 'Too few parameters') === false) {
            return $uitleg;
        }
        if ($tabel === '') {
            return $uitleg;
        }

        try {
            $bestaand = [];
            foreach (\Cma\SchemaHelper::getColumns($conn, $tabel, true) as $kolom) {
                $naam = (string)($kolom['name'] ?? '');
                if ($naam !== '') {
                    $bestaand[] = $naam;
                }
            }
            $diagnose = self::benoemOntbrekendeKolommen($sql, $tabel, $bestaand);
            return $diagnose === null ? $uitleg : $diagnose . "\n" . $melding . "\n" . $sql;
        } catch (\Throwable $e) {
            return $uitleg;
        }
    }

    /**
     * Welke kolommen uit de SELECT komen niet voor in de tabel.
     *
     * Los van de database gehouden, zodat het te testen is: de vergelijking is
     * waar de fout in kan sluipen, niet het ophalen van de kolomlijst.
     *
     * @param string   $sql        de query die faalde
     * @param string   $tabel      tabelnaam, voor in de melding
     * @param string[] $bestaand   kolommen die de tabel wél heeft
     * @return string|null de diagnose, of null als er niets te melden valt
     */
    public static function benoemOntbrekendeKolommen(string $sql, string $tabel, array $bestaand): ?string
    {
        if ($bestaand === []) {
            return null;
        }
        $bekend = [];
        foreach ($bestaand as $naam) {
            $bekend[strtolower((string)$naam)] = true;
        }

        // Alleen de namen tussen blokhaken in de SELECT: zo schrijft de
        // querybouwer ze, en zo blijven functies en literals buiten schot.
        if (!preg_match('/\bSELECT\b(.*?)\bFROM\b/is', $sql, $m)) {
            return null;
        }
        preg_match_all('/\[([^\]]+)\]/', $m[1], $treffers);

        $ontbreekt = [];
        foreach ($treffers[1] as $naam) {
            if (!isset($bekend[strtolower($naam)]) && !in_array($naam, $ontbreekt, true)) {
                $ontbreekt[] = $naam;
            }
        }
        if ($ontbreekt === []) {
            return null;
        }

        return 'Kolommen bestaan niet in [' . $tabel . ']: ' . implode(', ', $ontbreekt)
            . '. Staan ze wel als veld in de formulierdefinitie, haal ze daar weg of'
            . ' hernoem ze naar de kolomnaam in de tabel.';
    }
}
