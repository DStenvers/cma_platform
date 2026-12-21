<?php

namespace Cma\Services;

use App\Library\Arr;
use App\Library\Database;
use App\Library\Server;
use App\Library\SQL;
use Cma\CmaRepository;
use Cma\JsonFormLoader;
use Cma\ListMode;
use Cma\SchemaHelper;
use Cma\SecurityHelper;
use Cma\SqlParser;

/**
 * JSON Form Service
 *
 * Handles JSON-based form display and operations (database: "data", "users", etc).
 * For JSON config forms (database: "json"), delegates to ConfigFormService.
 */
class JsonFormService extends BaseFormService
{
    /**
     * Get tree HTML for JSON form
     *
     * @param string $formName JSON form name
     * @param string|int|null $activeId Active record ID (can be GUID or integer)
     * @param array $options Options
     * @return array ['success' => bool, 'html' => string, 'count' => int]
     */
    /**
     * Human caption for a raw field name when the definition has none.
     * Converted databases are full of abbreviated column names (descr) that
     * mean nothing to end users; map the common ones instead of showing the
     * bare name. Extend the map as more abbreviations surface.
     */

    /**
     * A column header from a field caption. A caption is written for the
     * form's label column, where a <br> puts a long name on two lines; a table
     * header has no room for that, so the header is what stands before the
     * first line break, without markup.
     */
    public function columnTitle(?string $caption, string $fallback): string
    {
        if ($caption === null || trim($caption) === '') {
            return $fallback;
        }
        $first = preg_split('/<br\s*\/?>/i', $caption, 2)[0];
        $first = trim(strip_tags($first));
        return $first !== '' ? $first : trim(strip_tags($caption));
    }

    public function fieldNameCaption(string $fieldName): string
    {
        static $known = [
            'descr' => 'Omschrijving',
        ];
        return $known[strtolower($fieldName)] ?? $fieldName;
    }

    /**
     * Get table HTML for JSON form
     *
     * @param string $formName JSON form name
     * @param string|int|null $activeId Active record ID (can be GUID or integer)
     * @param array $options Options
     * @return array ['success' => bool, 'html' => string, 'count' => int, 'fields' => array]
     */
    public function getTableHtml(string $formName, string|int|null $activeId = null, array $options = []): array
    {
        try {
            // Load JSON form definition (raw for fields, converted for _json)
            $formDef = JsonFormLoader::load($formName);
            if ($formDef === null) {
                return $this->error("Formulier '$formName' niet gevonden");
            }

            [$rawFormDef, $jsonData, $tableName, $idField, $database, $listQuery, $listColumns, $fieldsByName] = $this->readListDefinition($formName, $formDef);

            [$listColumns, $columnsFromListQuery] = $this->selectListColumns($options, $formName, $listColumns, $fieldsByName, $idField, $jsonData, $listQuery);

            // Check access rights using sourceFormId if available
            $sourceFormId = $jsonData['sourceFormId'] ?? null;
            if ($sourceFormId) {
                // Use consolidated helper for access check
                $accessError = $this->checkFormAccess($sourceFormId);
                if ($accessError !== null) {
                    return $accessError;
                }
            } elseif (SecurityHelper::currentUserFormRights(0, $formName) < SecurityHelper::ACCESS_READ) {
                // Forms without sourceFormId (config/system forms) follow the
                // user's menu/group rights on the form name; admins resolve to
                // FULL_BEHEER, users without any rights are still denied
                return $this->error('Geen toegang tot dit formulier');
            }

            // Check if this is a JSON config form
            if ($database === 'json') {
                return $this->getJsonConfigTableHtml($formName, $activeId, $options, $jsonData, $rawFormDef);
            }

            if (empty($tableName) && empty($listQuery)) {
                return $this->error('Formulier heeft geen tabel gedefinieerd');
            }

            // Check if filtering is required (e.g., must select opleiding first)
            // Note: filterIdName is for passing filter values TO subforms, not requiring filter on THIS form
            // Only use filter.field for explicit filter requirement
            $filterFieldName = $jsonData['filter']['field'] ?? '';
            $filterDescription = $jsonData['filter']['description'] ?? '';
            $search = $options['search'] ?? '';
            $filters = $options['filters'] ?? [];

            // The forced filter is only demanded for a plain list: a quick search or
            // extended-search criteria ("In alle records zoeken") look past it.
            if ($filterFieldName !== '' && $search === '' && !ListServiceHelper::hasOtherFilters($filters, $filterFieldName)) {
                $filterValue = $filters[$filterFieldName] ?? '';
                if ($filterValue === '') {
                    // Filter required but not provided - show message instead of loading all records
                    $displayFormName = $jsonData['title'] ?? ucfirst(str_replace('_', ' ', $formName));

                    // Build message from filter description
                    if ($filterDescription !== '') {
                        $message = $filterDescription;
                    } else {
                        $message = 'Selecteer een ' . lcfirst(str_replace('fk', '', $filterFieldName));
                    }

                    return [
                        'success' => true,
                        'html' => '<div class="filter-required-table">' . Server::htmlEncode($message) . '</div>',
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
                return $this->error('Database connectie mislukt');
            }

            // Pagination settings for infinite scroll
            $pageSize = (int)($options['limit'] ?? \App\Library\Settings::get('list_scroll_batch'));
            $lastId = $options['lastId'] ?? null;
            $isLoadMore = $lastId !== null;

            // Build SQL: prefer table-based query, fall back to listQuery
            // The definition's own listQuery still counts when a table is set: its WHERE
            // restricts what the form shows (the classic NameQuery always did) and its
            // ORDER BY is the form's natural order — both used to be dropped here.
            $definitionWhere = '';
            $definitionOrderBy = '';
            if (!empty($listQuery)) {
                if (preg_match('/\s+ORDER\s+BY\s+(.+)$/is', $listQuery, $om)) {
                    $definitionOrderBy = trim($om[1]);
                    // An ORDER BY over another (joined) table cannot be carried to the
                    // single-table SELECT below ("Te weinig parameters"): keep it only
                    // when every table prefix in it is the form's own table.
                    if (preg_match_all('/\[?([A-Za-z_][A-Za-z0-9_]*)\]?\s*\.\s*\[?[A-Za-z_]/', $definitionOrderBy, $pm)) {
                        foreach ($pm[1] as $prefix) {
                            if (strcasecmp($prefix, (string)$tableName) !== 0) {
                                $definitionOrderBy = '';
                                break;
                            }
                        }
                    }
                }
                $withoutOrder = preg_replace('/\s+ORDER\s+BY\s+.+$/is', '', $listQuery);
                if (preg_match('/\sWHERE\s+(.+?)(?:\s+GROUP\s+BY\s.*|\s+HAVING\s.*)?$/is', $withoutOrder, $wm)) {
                    $definitionWhere = trim($wm[1]);
                }
            }
            if (!empty($tableName) && empty($columnsFromListQuery)) {
                $columns = ListServiceHelper::buildJsonColumnList($listColumns, $idField);
                $sql = "SELECT $columns FROM [$tableName]";
                if ($definitionWhere !== '' && stripos($listQuery, ' JOIN ') === false && stripos($definitionWhere, '[' . $tableName . '].') === false) {
                    // Only a WHERE on the table itself can be carried over; a join
                    // condition would reference tables this SELECT does not have.
                    $sql = SQL::addWhere($sql, '(' . $definitionWhere . ')');
                }
            } elseif (!empty($listQuery)) {
                // Strip existing ORDER BY - we add our own for pagination
                $sql = preg_replace('/\s+ORDER\s+BY\s+.+$/is', '', $listQuery);
            } else {
                return $this->error('Formulier heeft geen tabel of listQuery');
            }

            // Apply search filter. Terms joined with " en " / " and " must all match
            // (each term is its own OR-group, AND-ed together), as lib_sql's
            // complicatedWhere did for the old list.
            $search = $options['search'] ?? '';
            if ($search !== '') {
                foreach (ListServiceHelper::quickSearchTerms($search) as $term) {
                    $searchConditions = ListServiceHelper::quickSearchConditions($term, $jsonData, $listColumns, $fieldsByName, $tableName, $idField);
                    if (!empty($searchConditions)) {
                        $sql = SQL::addWhere($sql, '(' . implode(' OR ', $searchConditions) . ')');
                    }
                }
            }

            // Apply field-specific filters from search panel
            $filters = $options['filters'] ?? [];
            if (!empty($filters) && $rawFormDef) {
                $sql = ListServiceHelper::applyJsonFormFilters($sql, $filters, $rawFormDef);
            }
            $sql = ListServiceHelper::applyOwnDataFilter($sql, $jsonData, $formName);

            // Get order direction from form definition (default ASC)
            $orderDir = strtoupper($jsonData['orderDirection'] ?? 'ASC');
            if ($orderDir !== 'DESC') $orderDir = 'ASC';

            // FIX: Qualify idField with table name when query has JOIN to avoid ambiguous column error.
            // NOTE: qualification stays gated on the ' JOIN ' keyword — broadening
            // it (e.g. to comma-joins) would rewrite the keyset/ORDER BY of forms
            // that already work, and a bare-table name breaks when the FROM table
            // is aliased (SQL Server: "multi-part identifier could not be bound").
            $hasJoin = stripos($sql, ' JOIN ') !== false;
            $effectiveTable = $tableName;
            if (!$effectiveTable && $hasJoin && preg_match('/\bFROM\s+\[?(\w+)\]?/i', $sql, $m)) {
                $effectiveTable = $m[1];
            }
            $qualifiedIdField = ($hasJoin && $effectiveTable) ? "[$effectiveTable].[$idField]" : "[$idField]";

            // A custom listQuery (no tableName) can emit duplicate ids via ANY
            // one-to-many shape — an explicit JOIN, a comma/implicit join
            // (FROM a, b WHERE ...), a UNION ALL, or a one-to-many view — not
            // only when the ' JOIN ' keyword is present. Whether the count needs
            // deduping keys off "came from a listQuery", NOT the keyword.
            $customQuery = empty($tableName) || !empty($columnsFromListQuery);

            // Apply keyset pagination for infinite scroll
            if ($lastId !== null) {
                $hasWhere = stripos($sql, 'WHERE') !== false;
                $lastIdEscaped = is_numeric($lastId) ? (int)$lastId : SQL::postString($lastId);
                // For DESC order, we need ID < lastId; for ASC, ID > lastId
                $comparison = $orderDir === 'DESC' ? '<' : '>';
                $paginationCondition = "$qualifiedIdField $comparison $lastIdEscaped";
                $sql .= $hasWhere ? " AND $paginationCondition" : " WHERE $paginationCondition";
            }

            $totalCount = $this->countListRows($isLoadMore, $customQuery, $sql, $qualifiedIdField, $conn);

            $sql = $this->orderAndLimitListSql($definitionOrderBy, $isLoadMore, $totalCount, $pageSize, $idField, $sql, $qualifiedIdField, $orderDir, $conn);

            // Execute query
            $rs = Database::openRS($sql, $conn);
            if ($rs === null) {
                return $this->error('Query uitvoering mislukt: ' . ListServiceHelper::verklaarQueryFout(
                    Database::getLastError(), $sql, (string)$tableName, $conn));
            }

            $html = $this->renderListHeader($jsonData, $formName, $isLoadMore, $listColumns);

            [$comboColumns, $fkValues, $radioColumns, $radioLookup, $rows, $lastRowId, $hasMore] = $this->collectListRows($listColumns, $fieldsByName, $rawFormDef, $rs, $pageSize, $idField);

            [$comboOptions, $fkLookup] = $this->loadListOptions($fkValues, $rawFormDef, $comboColumns, $conn, $radioLookup);

            // Data rows (second pass with resolved FK values)
            // Only output tbody wrapper on initial load (not loadMore)
            if (!$isLoadMore) {
                $html .= '<tbody>';
            }
            [$count, $html] = $this->renderListRows($formName, $jsonData, $rows, $idField, $activeId, $html, $listColumns, $comboColumns, $fkLookup, $radioColumns, $radioLookup);

            $html = $this->closeListTable($isLoadMore, $html, $count, $search);

            $fieldDefs = $this->buildInlineEditFieldDefs($jsonData, $fieldsByName, $idField);

            // Schrijfrechten zoals de rijen hierboven (renderListRows) ze tonen: dezelfde vraag, dus knoppen en rijen zeggen hetzelfde. Hier
            // stond een $rights die nergens gezet werd, waardoor alleen een beheerder knoppen kreeg.
            $hasFullAccess = SecurityHelper::canWriteAtLevel(SecurityHelper::currentUserFormRights(0, $formName), !empty($jsonData['securityByUser']));

            // Build base response
            $groupFields = $jsonData['groupFields'] ?? [];
            $response = [
                'success' => true,
                'html' => $html,
                'count' => $count,
                'displayMode' => ListMode::DISPLAY_TABLE,
                'hasGrouping' => !empty($groupFields),
                // Pagination data for infinite scroll
                'hasMore' => $hasMore,
                'lastId' => $lastRowId,
                'pageSize' => $pageSize,
                'totalCount' => $totalCount,
            ];

            // For loadMore requests, we only need the HTML and pagination info
            if ($isLoadMore) {
                return $response;
            }

            // Full response for initial load includes all metadata
            $response['fields'] = $fieldDefs;
            $response['permissions'] = [
                'canAdd' => ($jsonData['allowAdd'] ?? true) && $hasFullAccess,
                'canEdit' => ($jsonData['allowEdit'] ?? true) && $hasFullAccess,
                'canCopy' => ($jsonData['allowCopy'] ?? ($jsonData['allowAdd'] ?? true)) && $hasFullAccess,
                'canDelete' => ($jsonData['allowDelete'] ?? true) && $hasFullAccess,
            ];
            $response = $this->addRelatedFormsToResponse($response, $comboOptions, $hasFullAccess, $rawFormDef, $sourceFormId);

            return $response;

        } catch (\Exception $e) {
            return $this->error($e->getMessage());
        }
    }

    /**
     * De definitie van de lijst uitlezen: tabel, id-veld, database, listQuery, kolommen en de velden op naam.
     */
    private function readListDefinition($formName, $formDef): array
    {
        // Also load raw JSON for field definitions (inline editing needs this)
        $rawFormDef = JsonFormLoader::loadRaw($formName);

        $jsonData = $formDef['_json'] ?? [];
        $tableName = $jsonData['table'] ?? '';
        $idField = $jsonData['idField'] ?? 'ID';
        $database = $jsonData['database'] ?? '';
        $listQuery = rtrim((string) ($jsonData['listQuery'] ?? ''), " \t\r\n;");   // een afsluitende ";" (Access) gaf na de ORDER BY "Characters found after end of SQL statement" (kbt_templates)
        $listColumns = $jsonData['listColumns'] ?? [];

        // Build field lookup for type detection from legacy format (has Q_SCHEMA_DATATYPE computed)
        $fieldsByName = [];
        $fieldCount = count($formDef[Q_FIELDNAME] ?? []);
        for ($i = 0; $i < $fieldCount; $i++) {
            $fieldName = $formDef[Q_FIELDNAME][$i] ?? '';
            if ($fieldName) {
                $fieldsByName[strtolower($fieldName)] = [
                    'name' => $fieldName,
                    'type' => $this->controlTypeToFieldType((int)($formDef[Q_CONTROLTYPEID][$i] ?? 0)),
                    'caption' => $formDef[Q_CAPTION][$i] ?? $this->fieldNameCaption($fieldName),
                    'dataType' => $formDef[Q_SCHEMA_DATATYPE][$i] ?? '',
                    'dateFormat' => $formDef[Q_SCHEMA_DATE_PREC][$i] ?? '',
                    'numericPrecision' => $formDef[Q_SCHEMA_NUM_PREC][$i] ?? '',
                    'required' => (bool)($formDef[Q_ISREQUIRED][$i] ?? false),
                    'readonly' => (bool)($formDef[Q_FLDREADONLY][$i] ?? false),
                    'maxLength' => (int)($formDef[Q_SCHEMA_CHAR_MAXL][$i] ?? 255),
                    'controlType' => (int)($formDef[Q_CONTROLTYPEID][$i] ?? 0),
                ];
            }
        }

        // Also populate fieldsByName from JSON fields (for JSON-only forms or fields not in legacy format)
        foreach ($jsonData['fields'] ?? [] as $field) {
            $fieldName = $field['name'] ?? '';
            if ($fieldName && !isset($fieldsByName[strtolower($fieldName)])) {
                $fieldsByName[strtolower($fieldName)] = [
                    'name' => $fieldName,
                    'type' => $field['type'] ?? 'textbox',
                    'caption' => $field['caption'] ?? $this->fieldNameCaption($fieldName),
                    'dataType' => $field['dataType'] ?? '',
                    'dateFormat' => $field['dateFormat'] ?? '',
                ];
            }
        }
        return [$rawFormDef, $jsonData, $tableName, $idField, $database, $listQuery, $listColumns, $fieldsByName];
    }

    /**
     * Bepalen welke kolommen de lijst toont: de gekozen kolommen, de listColumns van de definitie of de kolommen uit de listQuery.
     */
    private function selectListColumns($options, $formName, $listColumns, $fieldsByName, $idField, $jsonData, $listQuery): array
    {
        $columnsFromListQuery = null;
        // Table view ALWAYS uses fields array (same as detail screen)
        // listQuery is only for tree view
        // Check for user-selected columns (from field chooser)
        $selectedColumns = $options['columns'] ?? null;
        if ($selectedColumns === null) {
            $selectedColumns = TableService::forSite($this->context)->getColumnPreferences($formName);
        }

        if (empty($listColumns)) {
            if (!empty($selectedColumns)) {
                // User has selected specific columns - use those
                // But only if they still exist in the current form definition
                $memoSkipTypes = ['memo', 'htmlstrip'];
                foreach ($selectedColumns as $colName) {
                    $lcName = strtolower($colName);
                    $field = $fieldsByName[$lcName] ?? null;

                    // Skip columns that no longer exist in form definition
                    // This handles removed fields (like isBeheer after migration)
                    if ($field === null) {
                        // The ID field is often an implicit autonumber not declared
                        // in "fields"; still allow it as a column (it is always
                        // SELECTed) so users can show/sort on it.
                        if ($lcName === strtolower($idField)) {
                            $listColumns[] = [
                                'field' => $colName,
                                'title' => $colName,
                                'type' => 'number',
                            ];
                        }
                        continue;
                    }

                    // Skip memo fields - can't be queried alongside other columns in Access ODBC
                    $fieldType = $field['type'] ?? 'textbox';
                    if (in_array($fieldType, $memoSkipTypes)) {
                        continue;
                    }

                    $colType = $this->detectColumnType($field);

                    $listColumns[] = [
                        'field' => $colName,
                        'title' => $this->columnTitle($field['caption'] ?? null, ucfirst($colName)),
                        'type' => $colType,
                    ];
                }
            }

            // If no valid columns from preferences (or all were invalid), build from fields array
            if (empty($listColumns) && !empty($jsonData['fields'])) {
                $listColumns = $this->defaultListColumns($jsonData, $idField,
                    (int)($options['maxColumns'] ?? \App\Library\Settings::get('list_default_columns')));
            }

            // Fallback: derive columns from listQuery when the fields yield no
            // column (empty, or labels only). Those columns may be aliases
            // (email_primair AS login_email), so the query must then be the
            // listQuery itself and not a SELECT of those names on the table:
            // Access reports an unknown name as a missing parameter.
            if (empty($listColumns) && !empty($listQuery)) {
                $columnsFromListQuery = true;
                $tables = SqlParser::extractTables($listQuery) ?? [];
                $parsedFields = SqlParser::extractFields($listQuery, $tables) ?? [];
                foreach ($parsedFields as $pf) {
                    $colName = $pf['alias'] ?? $pf['field'] ?? '';
                    if (empty($colName)) continue;
                    if (strtolower($colName) === strtolower($idField)) continue;
                    $listColumns[] = [
                        'field' => $colName,
                        'title' => ucfirst(str_replace('_', ' ', $colName)),
                        'type' => 'text',
                    ];
                }
            }
        }
        return [$listColumns, $columnsFromListQuery];
    }

    /**
     * Het totaal aantal rijen tellen (alleen bij de eerste keer laden).
     */
    private function countListRows($isLoadMore, $customQuery, $sql, $qualifiedIdField, $conn)
    {
        // Get total count for initial load (before adding ORDER BY and TOP)
        $totalCount = null;
        if (!$isLoadMore) {
            // A one-to-many query inflates the row count (several physical
            // rows per record) while the table shows — and both server and
            // client dedupe to — one row per id. A plain COUNT(*) then
            // overcounts: the counter freezes at e.g. "records 1-1500 van
            // 1827" (1827 joined rows vs 1500 distinct records shown) and the
            // "(laden...)" suffix never clears, because the loaded-distinct
            // count can never reach the inflated total. So count DISTINCT ids
            // for any query that MIGHT repeat them.
            //
            // Crucially this must NOT be gated on the ' JOIN ' keyword: a
            // comma/implicit join (FROM a, b), a UNION or a one-to-many view
            // all repeat ids with no JOIN token — that narrow gate is exactly
            // why this bug kept coming back. Default to the safe deduped count
            // for every custom listQuery and only downgrade to a plain (and
            // cheaper) COUNT(*) when the query is CERTAINLY single-source, so
            // large single-table log lists don't pay for a needless DISTINCT
            // scan. Bias matters: a false "multi" merely costs one scan, a
            // false "single" resurrects the stall — so when in doubt, DISTINCT.
            $useDistinctCount = false;
            if ($customQuery) {
                // Isolate the FROM clause so commas inside a WHERE IN(...) list
                // don't read as a comma-join.
                $fromClause = preg_match('/\bFROM\b(.*?)(?:\bWHERE\b|\bGROUP\s+BY\b|\bHAVING\b|\bORDER\s+BY\b|\bUNION\b|$)/is', $sql, $fm) ? $fm[1] : '';
                $certainSingleSource = $fromClause !== ''
                    && strpos($fromClause, ',') === false          // no comma-join
                    && stripos($sql, ' JOIN ') === false           // no explicit join
                    && stripos($sql, ' UNION ') === false;         // no union
                $useDistinctCount = !$certainSingleSource;
            }

            if ($useDistinctCount) {
                // Access has no COUNT(DISTINCT), so wrap a SELECT DISTINCT in a subquery.
                $innerSql = preg_replace('/^SELECT\s+.+?\s+FROM/is', 'SELECT DISTINCT ' . $qualifiedIdField . ' FROM', $sql);
                $countSql = 'SELECT COUNT(*) FROM (' . $innerSql . ') AS cma_cnt';
            } else {
                $countSql = preg_replace('/^SELECT\s+.+?\s+FROM/is', 'SELECT COUNT(*) FROM', $sql);
            }
            $countRs = Database::openRS($countSql, $conn);
            if ($countRs && !$countRs->EOF) {
                $countRow = $countRs->fetchAssoc();
                $totalCount = (int)(reset($countRow) ?: 0);
            }
        }
        return $totalCount;
    }

    /**
     * De volgorde en de TOP-begrenzing aan de SQL toevoegen.
     */
    private function orderAndLimitListSql($definitionOrderBy, $isLoadMore, $totalCount, $pageSize, $idField, $sql, $qualifiedIdField, $orderDir, $conn)
    {
        // Add ORDER BY for consistent pagination. The keyset paging below works on the
        // id, so the definition's own ORDER BY can only lead when everything fits in
        // one batch (no paging) — then the list appears in its natural order, e.g.
        // groups by name; larger lists keep the id order the paging depends on.
        $useDefinitionOrder = $definitionOrderBy !== ''
            && !$isLoadMore
            && $totalCount > 0 && $totalCount <= $pageSize
            && stripos($definitionOrderBy, $idField) === false;
        if ($useDefinitionOrder) {
            $sql .= ' ORDER BY ' . $definitionOrderBy . ", $qualifiedIdField $orderDir";
        } else {
            $sql .= " ORDER BY $qualifiedIdField $orderDir";
        }

        // Apply TOP limit - fetch one extra to detect if there are more rows
        $sql = SQL::addTop($sql, $pageSize + 1, $conn);
        return $sql;
    }

    /**
     * De tabelkop van de lijst (alleen bij de eerste keer laden).
     */
    private function renderListHeader($jsonData, $formName, $isLoadMore, $listColumns)
    {
        // Build table HTML
        $displayName = $jsonData['title'] ?? str_replace('_', ' ', $formName);
        $html = '';

        // Only output table wrapper and header on initial load (not loadMore)
        if (!$isLoadMore) {
            $html = '<lib-table><table class="listtable inline-editable filtering sorttable" id="listTable" data-json-form="' . htmlspecialchars($formName) . '" data-name="' . htmlspecialchars($displayName) . '">';

            // Header row
            $html .= '<thead><tr class="listheader">';
            foreach ($listColumns as $col) {
                $title = $col['title'] ?? $this->fieldNameCaption($col['field'] ?? '');
                $width = $col['width'] ?? '';
                $colType = $col['type'] ?? 'text';
                $fieldName = $col['field'] ?? '';
                $style = $width ? ' style="width:' . $width . '"' : '';
                $html .= '<th data-field="' . htmlspecialchars($fieldName) . '" data-type="' . htmlspecialchars($colType) . '"' . $style . '>' . htmlspecialchars($title) . '</th>';
            }
            $html .= '</tr></thead>';
        }
        return $html;
    }

    /**
     * De rijen uit de recordset halen en bijhouden welke kolommen keuzelijsten of radiogroepen zijn.
     */
    private function collectListRows($listColumns, $fieldsByName, $rawFormDef, $rs, $pageSize, $idField): array
    {
        // Identify combo columns and collect FK values (first pass)
        $comboColumns = [];
        $fkValues = [];
        // Identify radiogroup columns and build lookup from options
        $radioColumns = [];
        $radioLookup = [];
        foreach ($listColumns as $col) {
            $fieldName = $col['field'] ?? '';
            $fieldLower = strtolower($fieldName);
            $fieldInfo = $fieldsByName[$fieldLower] ?? null;
            if ($fieldInfo && in_array($fieldInfo['type'] ?? '', ['combobox', 'userlist'])) {
                $comboColumns[$fieldName] = true;
                $fkValues[$fieldName] = [];
            }
            // Check for radiogroup/radio fields (both use static options)
            $fieldType = $fieldInfo['type'] ?? '';
            if ($fieldInfo && ($fieldType === 'radiogroup' || $fieldType === 'radio')) {
                $radioColumns[$fieldName] = true;
                // Build lookup from options in raw form definition
                if ($rawFormDef) {
                    foreach ($rawFormDef['fields'] ?? [] as $f) {
                        if (strtolower($f['name'] ?? '') === $fieldLower) {
                            $radioLookup[$fieldName] = [];
                            foreach ($f['options'] ?? [] as $opt) {
                                $optValue = (string)($opt['value'] ?? '');
                                $optText = $opt['text'] ?? $opt['label'] ?? $optValue;
                                $radioLookup[$fieldName][$optValue] = $optText;
                            }
                            break;
                        }
                    }
                }
            }
        }

        // First pass: collect rows (limited by pageSize) and FK values
        $rows = [];
        $fkValuesSet = [];
        $rowCount = 0;
        $lastRowId = null;
        foreach ($comboColumns as $col => $flag) {
            $fkValuesSet[$col] = [];
        }

        while (!$rs->EOF) {
            $rowCount++;

            // If we fetched the extra row (pageSize + 1), we have more data - stop here
            if ($rowCount > $pageSize) {
                break;
            }

            $fields = \App\Library\Str::toUtf8($rs->fetchAssoc());
            $rows[] = $fields;

            // Track last row ID for pagination
            $lastRowId = $fields[$idField] ?? $fields[strtolower($idField)] ?? null;

            // Collect FK values
            foreach ($comboColumns as $col => $flag) {
                $value = trim((string)($fields[$col] ?? $fields[strtolower($col)] ?? $fields[strtoupper($col)] ?? ''));
                if ($value !== '' && !isset($fkValuesSet[$col][$value])) {
                    $fkValuesSet[$col][$value] = true;
                    $fkValues[$col][] = $value;
                }
            }
            $rs->MoveNext();
        }

        // Detect if there are more rows (we fetched pageSize + 1)
        $hasMore = $rowCount > $pageSize;
        return [$comboColumns, $fkValues, $radioColumns, $radioLookup, $rows, $lastRowId, $hasMore];
    }

    /**
     * De weergaveteksten van keuzelijsten en radiogroepen opzoeken (comboOptions en fkLookup).
     */
    private function loadListOptions($fkValues, $rawFormDef, $comboColumns, $conn, $radioLookup): array
    {
        // Load combo options for FK fields using JSON field definitions
        $comboOptions = [];
        $fkLookup = [];
        if (!empty($fkValues) && $rawFormDef) {
            // Get field definitions from raw JSON
            $rawFields = $rawFormDef['fields'] ?? [];
            $rawFieldsByName = [];
            foreach ($rawFields as $f) {
                $name = $f['name'] ?? '';
                if ($name) {
                    $rawFieldsByName[strtolower($name)] = $f;
                }
            }

            // Query each combo field's options
            foreach ($comboColumns as $fieldName => $flag) {
                $fieldLower = strtolower($fieldName);
                $fieldDef = $rawFieldsByName[$fieldLower] ?? null;
                if (!$fieldDef) continue;

                // Check for optionsSource.type = "jsonConfig" first
                $optionsSource = $fieldDef['optionsSource'] ?? null;
                if ($optionsSource && ($optionsSource['type'] ?? '') === 'jsonConfig') {
                    $configFile = $optionsSource['configFile'] ?? '';
                    $configArrayKey = $optionsSource['configArrayKey'] ?? '';
                    $valueField = $optionsSource['valueField'] ?? 'id';
                    $labelField = $optionsSource['labelField'] ?? 'name';

                    if ($configFile && $configArrayKey) {
                        $options = ConfigFormService::getOptionsFromConfig($configFile, $configArrayKey, $valueField, $labelField);
                        if (!empty($options)) {
                            $comboOptions[$fieldName] = $options;
                        }
                    }
                    continue;
                }

                // Always extract id/display field names from definition (used for result processing)
                $fkIdField = $fieldDef['idField'] ?? 'ID';
                $displayField = $fieldDef['displayField'] ?? $fkIdField;

                // Support both 'sql' and 'dataSource' properties (dataSource is used in form definitions)
                $optSql = $fieldDef['sql'] ?? $fieldDef['dataSource'] ?? '';
                if (empty($optSql)) {
                    // Build SQL from sourceTable, idField, displayField
                    $sourceTable = $fieldDef['sourceTable'] ?? '';
                    if ($sourceTable) {
                        $optSql = "SELECT [$fkIdField], [$displayField] FROM [$sourceTable] ORDER BY [$displayField]";
                    }
                }

                if (empty($optSql)) continue;

                // Check APCu cache first (5-minute TTL)
                $apcuKey = 'combo_opts_' . md5($optSql);
                if (function_exists('apcu_fetch')) {
                    $cached = apcu_fetch($apcuKey);
                    if ($cached !== false) {
                        $comboOptions[$fieldName] = $cached;
                        continue;
                    }
                }

                try {
                    $optRs = Database::openRS($optSql, $conn);
                    if ($optRs) {
                        $comboOptions[$fieldName] = [];
                        while (!$optRs->EOF) {
                            $row = \App\Library\Str::toUtf8($optRs->fetchAssoc());

                            // Use case-insensitive field access (database may return different case)
                            $optId = $this->getFieldCaseInsensitive($row, $fkIdField);
                            $optText = $this->getFieldCaseInsensitive($row, $displayField);

                            // Show placeholder if text is null (can happen with NULL values in database)
                            if ($optText === null || $optText === '') {
                                $optText = '[Geen omschrijving beschikbaar]';
                            }
                            $optId = (string)$optId;
                            if ($optId !== '') {
                                $comboOptions[$fieldName][] = [
                                    'id' => $optId,
                                    'text' => trim($optText),
                                ];
                            }
                            $optRs->MoveNext();
                        }

                        // Store in APCu cache (5-minute TTL)
                        if (function_exists('apcu_store')) {
                            apcu_store($apcuKey, $comboOptions[$fieldName], 300);
                        }
                    }
                } catch (\Exception $e) {
                    \App\Library\ErrorHandler::report($e, 'Keuzelijst niet gevuld (' . $fieldName . ')');
                }
            }

            // Build lookup maps
            foreach ($comboOptions as $fieldName => $comboOpts) {
                $fkLookup[$fieldName] = [];
                if (Arr::isArray($comboOpts)) {
                    foreach ($comboOpts as $opt) {
                        $id = (string)($opt['id'] ?? $opt['value'] ?? '');
                        $text = $opt['text'] ?? $opt['label'] ?? $id;
                        if ($id !== '') {
                            $fkLookup[$fieldName][$id] = $text;
                        }
                    }
                }
            }
        }

        // Add radiogroup options to comboOptions for inline editing
        // Radio options are static (defined in form definition), not from database
        foreach ($radioLookup as $fieldName => $options) {
            $comboOptions[$fieldName] = [];
            foreach ($options as $value => $text) {
                $comboOptions[$fieldName][] = [
                    'id' => $value,
                    'text' => $text,
                ];
            }
        }
        return [$comboOptions, $fkLookup];
    }

    /**
     * De rijen van de lijst als HTML.
     */
    private function renderListRows($formName, $jsonData, $rows, $idField, $activeId, $html, $listColumns, $comboColumns, $fkLookup, $radioColumns, $radioLookup): array
    {
        $count = 0;
        // Dedupe by id within this batch: a one-to-many JOIN emits several rows
        // per record, but the table is a one-row-per-record view. Skipping the
        // repeats here keeps the rendered HTML and $count aligned with the
        // distinct-id totalCount, so the record counter settles instead of
        // freezing a few rows short. (The client dedupes across batches too;
        // the keyset cursor $lastRowId is set in the collect pass and is not
        // affected by skipping a render here.)
        $renderedIds = [];
        // Check if form is editable (for inline switch toggles)
        $hasFullAccess = SecurityHelper::canWriteAtLevel(SecurityHelper::currentUserFormRights(0, $formName), !empty($jsonData['securityByUser']));
        foreach ($rows as $fields) {
            $recordId = $fields[$idField] ?? $fields[strtolower($idField)] ?? $fields[strtoupper($idField)] ?? '';
            if ($recordId !== '' && isset($renderedIds[$recordId])) {
                continue; // duplicate joined row for a record already rendered
            }
            if ($recordId !== '') {
                $renderedIds[$recordId] = true;
            }
            $isActive = ($activeId !== null && $recordId == $activeId);
            $rowClass = 'listrow' . ($isActive ? ' active' : '');

            $html .= '<tr class="' . $rowClass . '" data-id="' . htmlspecialchars($recordId) . '">';

            // Menu trigger goes inside the first data cell
            $menuTrigger = '<span class="row-menu-trigger" data-id="' . htmlspecialchars($recordId) . '">&#8942;</span>';
            $isFirstCol = true;

            foreach ($listColumns as $col) {
                $fieldName = $col['field'] ?? '';
                // Get value with case-insensitive fallback (database may return different case)
                $value = $fields[$fieldName] ?? $fields[strtolower($fieldName)] ?? $fields[strtoupper($fieldName)] ?? '';
                $colType = $col['type'] ?? 'text';
                $detectedType = $colType;
                $prefix = $isFirstCol ? $menuTrigger : '';
                $isFirstCol = false;

                // Format value based on type
                if ($colType === 'boolean') {
                    $boolVal = ListServiceHelper::toBool($value);
                    if ($hasFullAccess) {
                        // Render as clickable toggle switch using lib-switch web component
                        $switchHtml = '<lib-switch data-field="' . htmlspecialchars($fieldName) . '"' .
                            ($boolVal ? ' checked' : '') . '></lib-switch>';
                        $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="boolean" data-value="' . ($boolVal ? '1' : '0') . '">' . $prefix . $switchHtml . '</td>';
                    } else {
                        // Alleen lezen: een vinkje voor ja en een kruisje voor nee. data-filter houdt de waarde Ja/Nee voor het filter en het sorteren.
                        $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="boolean" data-value="' . ($boolVal ? '1' : '0') . '" data-filter="' . ($boolVal ? 'Ja' : 'Nee') . '">'
                            . $prefix . '<span class="lib-bool ' . ($boolVal ? 'lib-bool--ja' : 'lib-bool--nee') . '" title="' . ($boolVal ? 'Ja' : 'Nee') . '">' . ($boolVal ? '✓' : '✗') . '</span></td>';
                    }
                } elseif ($colType === 'image') {
                    $html .= $this->renderImageCell($fieldName, $value, $col, $prefix);
                } elseif (isset($comboColumns[$fieldName])) {
                    // Combobox/FK field: use pre-loaded lookup
                    $fkValue = trim((string)$value);
                    $detectedType = 'combobox';
                    if ($fkValue !== '') {
                        $displayValue = $fkLookup[$fieldName][$fkValue] ?? $fkValue;
                        $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="combobox" data-fk-value="' . htmlspecialchars($fkValue) . '">' . $prefix . htmlspecialchars($displayValue) . '</td>';
                    } else {
                        $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="combobox">' . $prefix . '</td>';
                    }
                } elseif (isset($radioColumns[$fieldName])) {
                    // Radiogroup field: use lookup from options
                    $radioValue = trim((string)$value);
                    $displayValue = $radioLookup[$fieldName][$radioValue] ?? $radioValue;
                    $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="radiogroup">' . $prefix . htmlspecialchars($displayValue) . '</td>';
                } elseif ($colType === 'lookup' && isset($col['lookup'])) {
                    // Use inline lookup table to translate value
                    $lookup = $col['lookup'];
                    $lookupKey = (string)$value;
                    $value = $lookup[$lookupKey] ?? $value;
                    $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="' . htmlspecialchars($detectedType) . '">' . $prefix . htmlspecialchars((string)$value) . '</td>';
                } elseif ($colType === 'date' || $colType === 'datetime') {
                    // Een datum zoals de instelling "Datums in tabellen" het wil (Date::tabelWaarde)
                    $value = \App\Library\Date::tabelWaarde($value);
                    $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="' . htmlspecialchars($detectedType) . '">' . $prefix . htmlspecialchars((string)$value) . '</td>';
                } elseif ($colType === 'number') {
                    // Strip trailing-zero decimals (12.5000 -> 12.5, 12.0000 -> 12)
                    $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="number">' . $prefix . htmlspecialchars($this->formatNumber($value)) . '</td>';
                } elseif (is_string($value) && (str_starts_with($value, '<sort:') || str_starts_with($value, '<html>'))) {
                    // Cell prefixes from the old class_table.inc:
                    //   <sort:key>text  -> data-sort="key", shows "text" (custom sort key)
                    //   <html>markup    -> raw HTML in the cell (the query built it)
                    $sortAttr = '';
                    $cell = $value;
                    if (str_starts_with($cell, '<sort:')) {
                        $end = strpos($cell, '>');
                        if ($end !== false) {
                            $sortAttr = ' data-sort="' . htmlspecialchars(substr($cell, 6, $end - 6)) . '"';
                            $cell = substr($cell, $end + 1);
                        }
                    }
                    if (str_starts_with($cell, '<html>')) {
                        $cell = substr($cell, 6);
                    } else {
                        $cell = htmlspecialchars($cell);
                    }
                    $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="' . htmlspecialchars($detectedType) . '"' . $sortAttr . '>' . $prefix . $cell . '</td>';
                } else {
                    // Try to detect and format dates in other fields
                    $origValue = $value;
                    $value = \App\Library\Date::fixValue($value);
                    // If value was reformatted, it's a date
                    if ($value !== $origValue && $value !== '' && preg_match('/^\d{2}-\d{2}-\d{4}/', $value)) {
                        $detectedType = 'date';
                        $value = \App\Library\Date::tabelWaarde($origValue);
                    }
                    $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="' . htmlspecialchars($detectedType) . '">' . $prefix . htmlspecialchars((string)$value) . '</td>';
                }
            }

            $html .= '</tr>';
            $count++;
        }
        return [$count, $html];
    }

    /**
     * De tabel afsluiten en bij geen resultaat de melding tonen (alleen bij de eerste keer laden).
     */
    private function closeListTable($isLoadMore, $html, $count, $search)
    {
        // Close table structure only on initial load (not loadMore)
        if (!$isLoadMore) {
            $html .= '</tbody></table></lib-table>';
            if ($count === 0) {
                $suffix = $search !== '' ? ', gezocht naar: ' . htmlspecialchars((string)$search) : '';
                $html .= '<div class="no-data">Geen gegevens gevonden' . $suffix . '</div>';
            }
        }
        return $html;
    }

    /**
     * De veldbeschrijvingen voor inline bewerken.
     */
    private function buildInlineEditFieldDefs($jsonData, $fieldsByName, $idField)
    {
        // Build field definitions for inline editing from $fieldsByName (already built from legacy format)
        $fieldDefs = [];
        $skipTypes = ['groupseparator', 'label', 'hidden', 'password', 'image', 'video', 'file', 'checklist', 'sortlist', 'checklisttree', 'checklistinline', 'custom', 'tip', 'ignorefield'];

        // Build lookup for newOnly from JSON fields (not in legacy format)
        $newOnlyFields = [];
        foreach ($jsonData['fields'] ?? [] as $jf) {
            if (!empty($jf['newOnly'])) {
                $newOnlyFields[strtolower($jf['name'] ?? '')] = true;
            }
        }

        foreach ($fieldsByName as $field) {
            $fieldName = $field['name'] ?? '';
            $fieldType = $field['type'] ?? 'textbox';

            if (empty($fieldName)) continue;
            if (in_array($fieldType, $skipTypes)) continue;
            if (strtolower($fieldName) === strtolower($idField)) continue;

            // Determine inline edit type - field type is primary source, dataType is fallback
            $dataType = 'text';
            if ($fieldType === 'checkbox') {
                $dataType = 'boolean';
            } elseif ($fieldType === 'combobox' || $fieldType === 'userlist') {
                $dataType = 'combobox';
            } elseif ($fieldType === 'radiogroup' || $fieldType === 'radio') {
                $dataType = 'radiogroup';
            } elseif ($fieldType === 'time') {
                // Time must be checked BEFORE date (time fields have dataType='date' but should use timepicker)
                $dataType = 'time';
            } elseif ($fieldType === 'date' || !empty($field['dateFormat']) || in_array(strtolower($field['dataType'] ?? ''), ['date', 'datetime', 'smalldatetime', 'datetime2'])) {
                $dataType = 'date';
            } elseif ($fieldType === 'memo') {
                $dataType = 'memo';
            } elseif (in_array(strtolower($field['dataType'] ?? ''), ['int', 'integer', 'bigint', 'smallint', 'tinyint', 'decimal', 'numeric', 'float', 'real', 'money'])) {
                $dataType = 'number';
            } elseif (!empty($field['numericPrecision'])) {
                $dataType = 'number';
            }

            $fieldDefs[] = [
                'name' => $fieldName,
                'caption' => $field['caption'] ?? $this->fieldNameCaption($fieldName),
                'type' => $dataType,
                'controlType' => $fieldType,
                'required' => $field['required'] ?? false,
                'readonly' => JsonFormLoader::isReadonly($field),
                'newOnly' => isset($newOnlyFields[strtolower($fieldName)]),
                'maxLength' => $field['maxLength'] ?? 255,
            ];
        }
        return $fieldDefs;
    }

    /**
     * Formulieren waaraan een gerelateerd record toegevoegd kan worden, in het antwoord opnemen.
     */
    private function addRelatedFormsToResponse($response, $comboOptions, $hasFullAccess, $rawFormDef, $sourceFormId)
    {
        $response['comboOptions'] = $comboOptions; // For inline editing with Select2

        // Build addRelatedForms mapping: fieldName => formName for combobox plus buttons
        $addRelatedForms = [];
        if ($hasFullAccess && !empty($rawFormDef)) {
            $rawFields = $rawFormDef['fields'] ?? [];
            $currentFormName = isset($rawFormDef['name']) ? (string) $rawFormDef['name'] : null;
            foreach ($rawFields as $field) {
                $fieldName = $field['name'] ?? '';
                $fieldType = $field['type'] ?? '';
                $sourceTable = (string) ($field['sourceTable'] ?? '');
                if ($fieldName && $sourceTable !== '' && in_array($fieldType, ['combobox', 'userlist'])) {
                    $addFormName = CmaRepository::getAddFormForSourceTable($sourceTable, $currentFormName);
                    if ($addFormName !== null) {
                        $addRelatedForms[$fieldName] = $addFormName;
                    }
                }
            }
        }
        if (!empty($addRelatedForms)) {
            $response['addRelatedForms'] = $addRelatedForms;
        }
        return $response;
    }

    /**
     * Get single row HTML for JSON form (for inline editing updates)
     *
     * @param string $formName JSON form name
     * @param string $recordId Record ID
     * @param int $displayMode Display mode (1=tree, 2=table)
     * @return array ['success' => bool, 'html' => string]
     */
    /**
     * The default columns of the table view: the first $maxCols fields in the
     * order of the detail form, minus the types that make no sense as a column
     * and the required filter field (every row would show the same value).
     * LIST_DEFAULT_COLUMNS (Systeeminstellingen) sets $maxCols: a table of every
     * field is unreadable, and the first few are the ones people look for. A
     * saved column choice or listColumns in the definition is not capped.
     */
    public function defaultListColumns(array $jsonData, string $idField, int $maxCols): array
    {
        $listColumns = [];
        $skipTypes = ['groupseparator', 'label', 'checklist', 'sortlist', 'image', 'video', 'file', 'thumbnail', 'directory', 'memo', 'xmlstore', 'custom', 'password', 'ignorefield'];
        // Check both filterIdName (legacy) and filter.field (new format)
        $filterIdName = strtolower($jsonData['filterIdName'] ?? '');
        if ($filterIdName === '' && isset($jsonData['filter']['field'])) {
            $filterIdName = strtolower($jsonData['filter']['field']);
        }
        foreach ($jsonData['fields'] ?? [] as $field) {
            if (count($listColumns) >= $maxCols) break;
            $fieldType = $field['type'] ?? 'textbox';
            $fieldName = $field['name'] ?? '';
            if (empty($fieldName) || strpos($fieldName, '_group') === 0) continue;
            // Normally-skipped types (image, etc.) can opt back in with showInTableView
            if (in_array($fieldType, $skipTypes) && empty($field['showInTableView'])) continue;
            if (strtolower($fieldName) === strtolower($idField)) continue;
            if (!empty($field['skipInTableView'])) continue;
            if ($filterIdName !== '' && strtolower($fieldName) === $filterIdName) continue;

            $listColumns[] = [
                'field' => $fieldName,
                'title' => $this->columnTitle($field['caption'] ?? null, $fieldName),
                'type' => $this->detectColumnType($field),
                'path' => $field['path'] ?? '',
            ];
        }
        return $listColumns;
    }

    public function getRowHtml(string $formName, string $recordId, int $displayMode = 2, array $columns = []): array
    {
        try {
            $formDef = JsonFormLoader::load($formName);
            if ($formDef === null) {
                return $this->error("Formulier '$formName' niet gevonden");
            }

            $jsonData = $formDef['_json'] ?? [];
            $tableName = $jsonData['table'] ?? '';
            $idField = $jsonData['idField'] ?? 'ID';
            $database = $jsonData['database'] ?? '';
            $listColumns = $jsonData['listColumns'] ?? [];

            // For JSON config forms (database: "json"), use ConfigFormService
            if (strtolower($database) === 'json') {
                return $this->getJsonConfigRowHtml($formName, $recordId, $displayMode, $jsonData, $formDef);
            }

            $fieldsByName = $this->buildRowFieldsByName($formDef, $jsonData);

            [$listColumns, $columnsFromListQuery] = $this->selectRowColumns($columns, $listColumns, $fieldsByName, $formName, $jsonData, $idField);

            // Get database connection and fetch the record
            $conn = ListServiceHelper::getJsonFormConnection($database);
            if ($conn === null) {
                return $this->error('Database connectie mislukt');
            }

            // Handle both numeric and GUID IDs - use string quoting for non-numeric IDs
            $idValue = is_numeric($recordId) ? SQL::postNumber($recordId) : SQL::postString($recordId, $conn);
            if (!empty($columnsFromListQuery)) {
                $inner = preg_replace('/\s+ORDER\s+BY\s+.+$/is', '', $listQuery);
                $sql = "SELECT * FROM (" . $inner . ") AS cma_row WHERE [$idField] = " . $idValue;
            } else {
                $sql = "SELECT " . $this->memoLastSelectList($conn, $tableName) . " FROM [$tableName] WHERE [$idField] = " . $idValue;
            }
            $rs = Database::openRS($sql, $conn);
            if (!$rs || $rs->EOF) {
                return $this->error('Record niet gevonden');
            }

            [$fieldsLower, $debugFieldKeys] = $this->lowercaseRowFields($rs);

            [$comboColumns, $fkLookup, $radioColumns, $radioLookup] = $this->loadRowLookups($formName, $listColumns, $fieldsByName, $jsonData, $conn);

            // Render the row
            $hasFullAccess = SecurityHelper::canWriteAtLevel(SecurityHelper::currentUserFormRights(0, $formName), !empty($jsonData['securityByUser']));
            $html = $this->renderRowCells($recordId, $listColumns, $fieldsLower, $hasFullAccess, $comboColumns, $fkLookup, $radioColumns, $radioLookup);

            $displayText = $this->findRowDisplayText($jsonData, $fieldsLower, $listColumns);

            [$emptyTdCount, $totalTdCount] = $this->countEmptyCells($html);

            return [
                'success' => true,
                'html' => $html,
                'displayText' => $displayText,
                'rowHtml' => $html, // Alias for compatibility
                '_debug' => [
                    'form' => $formName,
                    'recordId' => $recordId,
                    'requestedColumns' => $columns,
                    'matchedListColumns' => count($listColumns),
                    'dbFieldNames' => $debugFieldKeys ?? [],
                    'totalTds' => $totalTdCount,
                    'emptyTds' => $emptyTdCount,
                ],
            ];

        } catch (\Exception $e) {
            return $this->error($e->getMessage());
        }
    }

    /**
     * De velden van de definitie op naam (kleine letters), uit de legacy-lijst en de JSON-velden.
     */
    private function buildRowFieldsByName($formDef, $jsonData)
    {
        // Build field lookup for type detection
        $fieldsByName = [];
        $fieldCount = count($formDef[Q_FIELDNAME] ?? []);
        for ($i = 0; $i < $fieldCount; $i++) {
            $fieldName = $formDef[Q_FIELDNAME][$i] ?? '';
            if ($fieldName) {
                $fieldsByName[strtolower($fieldName)] = [
                    'name' => $fieldName,
                    'type' => $this->controlTypeToFieldType((int)($formDef[Q_CONTROLTYPEID][$i] ?? 0)),
                    'caption' => $formDef[Q_CAPTION][$i] ?? $this->fieldNameCaption($fieldName),
                    'dataType' => $formDef[Q_SCHEMA_DATATYPE][$i] ?? '',
                ];
            }
        }

        // Also populate from JSON fields (for fields not in legacy format)
        foreach ($jsonData['fields'] ?? [] as $field) {
            $fieldName = $field['name'] ?? '';
            if (!$fieldName) continue;
            $lcFieldName = strtolower($fieldName);
            if (!isset($fieldsByName[$lcFieldName])) {
                $fieldsByName[$lcFieldName] = [
                    'name' => $fieldName,
                    'type' => $field['type'] ?? 'textbox',
                    'caption' => $field['caption'] ?? $this->fieldNameCaption($fieldName),
                    'dataType' => $field['dataType'] ?? '',
                ];
            }
            // Backfill the image base path from the JSON definition (the legacy
            // lookup above doesn't carry it) so image cells can build their src.
            if (!empty($field['path']) && empty($fieldsByName[$lcFieldName]['path'])) {
                $fieldsByName[$lcFieldName]['path'] = $field['path'];
            }
        }
        return $fieldsByName;
    }

    /**
     * Bepalen welke kolommen de rij toont: de gevraagde kolommen, de listColumns van de definitie of de kolommen uit de listQuery.
     */
    private function selectRowColumns($columns, $listColumns, $fieldsByName, $formName, $jsonData, $idField): array
    {
        $columnsFromListQuery = null;
        // If caller passed explicit columns, use those (e.g. from inline edit refresh)
        if (!empty($columns)) {
            $listColumns = [];
            foreach ($columns as $colName) {
                $lcName = strtolower($colName);
                $field = $fieldsByName[$lcName] ?? null;
                if ($field === null) {
                    continue;
                }

                $colType = $this->detectColumnType($field);
                $listColumns[] = [
                    'field' => $colName,
                    'title' => $this->columnTitle($field['caption'] ?? null, ucfirst($colName)),
                    'type' => $colType,
                    'path' => $field['path'] ?? '',
                ];
            }
        }

        // Get column preferences if no explicit columns and no listColumns from definition
        if (empty($listColumns)) {
            $selectedColumns = TableService::forSite($this->context)->getColumnPreferences($formName);
            if (!empty($selectedColumns)) {
                $memoSkipTypes = ['memo', 'htmlstrip'];
                foreach ($selectedColumns as $colName) {
                    $lcName = strtolower($colName);
                    $field = $fieldsByName[$lcName] ?? null;
                    if ($field === null) continue;

                    // Skip memo fields - can't be queried alongside other columns in Access ODBC
                    $fieldType = $field['type'] ?? 'textbox';
                    if (in_array($fieldType, $memoSkipTypes)) continue;

                    $colType = $this->detectColumnType($field);
                    $listColumns[] = [
                        'field' => $colName,
                        'title' => $this->columnTitle($field['caption'] ?? null, ucfirst($colName)),
                        'type' => $colType,
                        'path' => $field['path'] ?? '',
                    ];
                }
            }

            // Build from fields if no columns defined
            if (empty($listColumns) && !empty($jsonData['fields'])) {
                $skipTypes = ['groupseparator', 'label', 'checklist', 'sortlist', 'image', 'video', 'file', 'thumbnail', 'directory', 'memo', 'xmlstore', 'custom', 'password', 'ignorefield'];
                // Skip the filter field in default columns
                // Check both filterIdName (legacy) and filter.field (new format)
                $filterIdName = strtolower($jsonData['filterIdName'] ?? '');
                if ($filterIdName === '' && isset($jsonData['filter']['field'])) {
                    $filterIdName = strtolower($jsonData['filter']['field']);
                }
                $colCount = 0;
                foreach ($jsonData['fields'] as $field) {
                    $fieldType = $field['type'] ?? 'textbox';
                    $fieldName = $field['name'] ?? '';
                    if (empty($fieldName) || strpos($fieldName, '_group') === 0) continue;
                    // Normally-skipped types (image, etc.) can opt back in with showInTableView
                    if (in_array($fieldType, $skipTypes) && empty($field['showInTableView'])) continue;
                    if (strtolower($fieldName) === strtolower($idField)) continue;
                    // Respect skipInTableView property from form definition
                    if (!empty($field['skipInTableView'])) continue;
                    // Skip filter field - not useful in table view when filtering is required
                    if ($filterIdName !== '' && strtolower($fieldName) === $filterIdName) continue;

                    $colType = $this->detectColumnType($field);
                    $listColumns[] = [
                        'field' => $fieldName,
                        'title' => $this->columnTitle($field['caption'] ?? null, ucfirst($fieldName)),
                        'type' => $colType,
                        'path' => $field['path'] ?? '',
                    ];
                    $colCount++;
                }
            }

            // Fallback: derive columns from listQuery (see getTableHtml). The
            // row is then read through that query too, so aliases resolve.
            if (empty($listColumns) && !empty($listQuery)) {
                $columnsFromListQuery = true;
                $tables = SqlParser::extractTables($listQuery) ?? [];
                $parsedFields = SqlParser::extractFields($listQuery, $tables) ?? [];
                foreach ($parsedFields as $pf) {
                    $colName = $pf['alias'] ?? $pf['field'] ?? '';
                    if (empty($colName)) continue;
                    if (strtolower($colName) === strtolower($idField)) continue;
                    $listColumns[] = [
                        'field' => $colName,
                        'title' => ucfirst(str_replace('_', ' ', $colName)),
                        'type' => 'text',
                    ];
                }
            }
        }
        return [$listColumns, $columnsFromListQuery];
    }

    /**
     * De velden van de opgehaalde rij met kleine letters als sleutel (en de sleutels voor de debuglog).
     */
    private function lowercaseRowFields($rs): array
    {
        $fields = $rs->fields;

        // Build case-insensitive field lookup (DB returns PascalCase like Titel, Code
        // but column names from TH data-field may be lowercase like titel, code)
        $fieldsLower = [];
        $debugFieldKeys = [];
        foreach ($fields as $key => $val) {
            if (!is_numeric($key)) {
                $fieldsLower[strtolower($key)] = $val;
                $debugFieldKeys[] = $key;
            }
        }
        return [$fieldsLower, $debugFieldKeys];
    }

    /**
     * De weergaveteksten van keuzelijsten en radiogroepen voor deze rij opzoeken.
     */
    private function loadRowLookups($formName, $listColumns, $fieldsByName, $jsonData, $conn): array
    {
        // Build FK lookup for combobox fields
        $comboColumns = [];
        $fkLookup = [];
        // Build radiogroup lookup
        $radioColumns = [];
        $radioLookup = [];

        // Load raw form definition for radiogroup options
        $rawFormDef = JsonFormLoader::loadRaw($formName);

        foreach ($listColumns as $col) {
            $fieldName = $col['field'] ?? '';
            $fieldLower = strtolower($fieldName);
            $fieldInfo = $fieldsByName[$fieldLower] ?? null;

            if (($col['type'] ?? '') === 'combobox') {
                $comboColumns[$fieldName] = true;
            }

            // Check for radiogroup/radio fields
            $fieldType = $fieldInfo['type'] ?? '';
            if ($fieldInfo && ($fieldType === 'radiogroup' || $fieldType === 'radio')) {
                $radioColumns[$fieldName] = true;
                // Build lookup from options in raw form definition
                if ($rawFormDef) {
                    foreach ($rawFormDef['fields'] ?? [] as $f) {
                        if (strtolower($f['name'] ?? '') === $fieldLower) {
                            $radioLookup[$fieldName] = [];
                            foreach ($f['options'] ?? [] as $opt) {
                                $optValue = (string)($opt['value'] ?? '');
                                $optText = $opt['text'] ?? $opt['label'] ?? $optValue;
                                $radioLookup[$fieldName][$optValue] = $optText;
                            }
                            break;
                        }
                    }
                }
            }
        }

        // Load combo options for FK fields
        if (!empty($comboColumns)) {
            foreach ($jsonData['fields'] ?? [] as $field) {
                $fieldName = $field['name'] ?? '';
                if (!isset($comboColumns[$fieldName])) continue;
                if (($field['type'] ?? '') !== 'combobox') continue;

                $options = [];
                // Support both valueField (legacy) and idField (JSON forms)
                $valueField = $field['valueField'] ?? $field['idField'] ?? 'ID';
                $displayField = $field['displayField'] ?? $valueField;

                // Use custom SQL if provided (may contain calculated/aliased columns)
                $optSql = $field['sql'] ?? $field['dataSource'] ?? '';
                if (empty($optSql) && !empty($field['sourceTable'])) {
                    // Build SQL from sourceTable, idField, displayField
                    $optSql = "SELECT [$valueField], [$displayField] FROM [{$field['sourceTable']}]";
                    if (!empty($field['filter'])) $optSql .= " WHERE {$field['filter']}";
                    if (!empty($field['orderBy'])) $optSql .= " ORDER BY {$field['orderBy']}";
                }

                if (!empty($optSql)) {
                    try {
                        $optRs = Database::openRS($optSql, $conn);
                        while ($optRs && !$optRs->EOF) {
                            // Case-insensitive field access (database may return different case)
                            $id = (string)($optRs->fields[$valueField] ?? $optRs->fields[strtolower($valueField)] ?? $optRs->fields[strtoupper($valueField)] ?? '');
                            $text = $optRs->fields[$displayField] ?? $optRs->fields[strtolower($displayField)] ?? $optRs->fields[strtoupper($displayField)] ?? null;
                            // Show placeholder if text is null (can happen with NULL values in database)
                            if ($text === null || $text === '') {
                                $text = '[Geen omschrijving beschikbaar]';
                            }
                            if ($id !== '') {
                                $fkLookup[$fieldName][$id] = trim($text);
                            }
                            $optRs->MoveNext();
                        }
                    } catch (\Exception $e) {
                        \App\Library\ErrorHandler::report($e, 'Omschrijvingen van gekoppelde records niet geladen (' . $fieldName . ')');
                    }
                }
            }
        }
        return [$comboColumns, $fkLookup, $radioColumns, $radioLookup];
    }

    /**
     * De cellen van de rij als HTML.
     */
    private function renderRowCells($recordId, $listColumns, $fieldsLower, $hasFullAccess, $comboColumns, $fkLookup, $radioColumns, $radioLookup)
    {
        $html = '<tr class="listrow" data-id="' . htmlspecialchars($recordId) . '">';

        // Menu trigger goes inside the first data cell
        $menuTrigger = '<span class="row-menu-trigger" data-id="' . htmlspecialchars($recordId) . '">&#8942;</span>';
        $isFirstCol = true;

        foreach ($listColumns as $col) {
            $fieldName = $col['field'] ?? '';
            // Get value via case-insensitive lookup (DB may return Titel for titel, Code for code, etc.)
            $value = $fieldsLower[strtolower($fieldName)] ?? '';
            $colType = $col['type'] ?? 'text';
            $prefix = $isFirstCol ? $menuTrigger : '';
            $isFirstCol = false;

            if ($colType === 'boolean') {
                $boolVal = ListServiceHelper::toBool($value);
                if ($hasFullAccess) {
                    $switchHtml = '<lib-switch data-field="' . htmlspecialchars($fieldName) . '"' .
                        ($boolVal ? ' checked' : '') . '></lib-switch>';
                    $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="boolean" data-value="' . ($boolVal ? '1' : '0') . '">' . $prefix . $switchHtml . '</td>';
                } else {
                    $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="boolean">' . $prefix . ($boolVal ? 'Ja' : 'Nee') . '</td>';
                }
            } elseif ($colType === 'image') {
                $html .= $this->renderImageCell($fieldName, $value, $col, $prefix);
            } elseif (isset($comboColumns[$fieldName])) {
                $fkValue = trim((string)$value);
                $displayValue = $fkLookup[$fieldName][$fkValue] ?? $fkValue;
                $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="combobox" data-fk-value="' . htmlspecialchars($fkValue) . '">' . $prefix . htmlspecialchars($displayValue) . '</td>';
            } elseif (isset($radioColumns[$fieldName])) {
                // Radiogroup field: use lookup from options
                $radioValue = trim((string)$value);
                $displayValue = $radioLookup[$fieldName][$radioValue] ?? $radioValue;
                $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="radiogroup">' . $prefix . htmlspecialchars($displayValue) . '</td>';
            } elseif ($colType === 'date' || $colType === 'datetime') {
                $value = \App\Library\Date::tabelWaarde($value);
                $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="' . htmlspecialchars($colType) . '">' . $prefix . htmlspecialchars((string)$value) . '</td>';
            } elseif ($colType === 'number') {
                // Strip trailing-zero decimals (12.5000 -> 12.5, 12.0000 -> 12)
                $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="number">' . $prefix . htmlspecialchars($this->formatNumber($value)) . '</td>';
            } else {
                $origValue = $value;
                $value = \App\Library\Date::fixValue($value);
                $detectedType = ($value !== $origValue && preg_match('/^\d{2}-\d{2}-\d{4}/', $value)) ? 'date' : $colType;
                if ($detectedType === 'date') {
                    $value = \App\Library\Date::tabelWaarde($origValue);
                }
                $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="' . htmlspecialchars($detectedType) . '">' . $prefix . htmlspecialchars((string)$value) . '</td>';
            }
        }

        $html .= '</tr>';
        return $html;
    }

    /**
     * De tekst waarmee de rij in de boom wordt getoond (detailveld of eerste kolom).
     */
    private function findRowDisplayText($jsonData, $fieldsLower, $listColumns)
    {
        // Get display text for tree view (first text column value or detailField)
        $detailField = $jsonData['detailField'] ?? '';
        $displayText = '';
        if ($detailField && isset($fieldsLower[strtolower($detailField)])) {
            $displayText = (string)$fieldsLower[strtolower($detailField)];
        } elseif (!empty($listColumns)) {
            // Fall back to first column value
            $firstCol = $listColumns[0]['field'] ?? '';
            if ($firstCol) {
                $displayText = (string)($fieldsLower[strtolower($firstCol)] ?? '');
            }
        }
        return $displayText;
    }

    /**
     * Tellen hoeveel cellen leeg zijn (voor de debuglog).
     */
    private function countEmptyCells($html): array
    {
        // Count empty TDs in generated HTML for debugging
        $emptyTdCount = 0;
        $totalTdCount = 0;
        if (preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $html, $tdMatches)) {
            $totalTdCount = count($tdMatches[1]);
            foreach ($tdMatches[1] as $tdContent) {
                $stripped = strip_tags(trim($tdContent));
                if ($stripped === '' && strpos($tdContent, 'lib-switch') === false) {
                    $emptyTdCount++;
                }
            }
        }
        Logger::debug("getRowHtml: RESULT", [
            'htmlLength' => strlen($html),
            'totalTds' => $totalTdCount,
            'emptyTds' => $emptyTdCount,
            'htmlPreview' => substr($html, 0, 500),
        ]);
        return [$emptyTdCount, $totalTdCount];
    }

    /**
     * Get available columns for JSON form (for column selector UI)
     *
     * @param string $formName JSON form name
     * @return array ['success' => bool, 'columns' => array, 'selected' => array]
     */
    public function getAvailableColumns(string $formName): array
    {
        try {
            // Load raw JSON form definition (not legacy format)
            $formDef = JsonFormLoader::loadRaw($formName);
            if ($formDef === null) {
                return $this->error('JSON formulier niet gevonden: ' . $formName);
            }

            // Get fields from JSON definition
            $fields = $formDef['fields'] ?? [];
            $idField = strtolower($formDef['idField'] ?? 'ID');

            // Control types to skip (same as database forms)
            // Note: radiogroup is a simple single-value field, so it's allowed.
            // image/thumbnail ARE offered — the list renders them as thumbnails, so
            // users want to be able to add an image column via the chooser.
            $skipTypes = [
                'groupseparator', 'label', 'checklist', 'sortlist',
                'file', 'directory', 'hidden',
                'tip', 'custom', 'checklisttree', 'checklistinline',
                'password', 'blockedit', 'xmlstore', 'ignorefield'
            ];

            $columns = [];
            foreach ($fields as $field) {
                $fieldName = $field['name'] ?? '';
                $fieldType = $field['type'] ?? 'textbox';
                $caption = $field['caption'] ?? $fieldName;
                $renderer = $field['renderer'] ?? '';

                // Skip fields without names or special control types
                if (empty($fieldName)) continue;

                // The ID field is offered in the chooser (handy for spotting the
                // last-added record) but stays hidden by default — see the
                // $selected exclusion below. It bypasses the normal skip filters
                // so it still shows when typed as autonumber/hidden or marked
                // visible:false in the definition.
                $isIdField = (strtolower($fieldName) === $idField);
                if (!$isIdField) {
                    if (in_array($fieldType, $skipTypes)) continue;
                    if (str_starts_with($fieldName, '_')) continue; // Skip internal fields
                    if (!empty($renderer)) continue; // Skip fields with custom renderers (complex fields)
                }

                // Map JSON type to display type name
                $typeName = match($fieldType) {
                    'checkbox' => 'vinkje',
                    'combobox', 'userlist' => 'lijst',
                    'memo', 'htmlstrip' => 'lange tekst',
                    default => 'tekst'
                };

                $columns[] = [
                    'name' => $fieldName,
                    'caption' => $caption,
                    'type' => $fieldType,      // Raw field type for logic (memo detection, etc.)
                    'typeLabel' => $typeName,   // Dutch display label
                ];
            }

            // Always offer the ID field in the chooser, even when it isn't declared
            // in "fields" (e.g. an implicit autonumber). Lets users show/sort/search on it.
            $hasIdColumn = false;
            foreach ($columns as $col) {
                if (strtolower($col['name']) === $idField) { $hasIdColumn = true; break; }
            }
            if (!$hasIdColumn) {
                $idFieldOriginal = $formDef['idField'] ?? 'ID';
                array_unshift($columns, [
                    'name' => $idFieldOriginal,
                    'caption' => $idFieldOriginal,
                    'type' => 'number',
                    'typeLabel' => 'getal',
                ]);
            }

            // Get filter field name if defined (should be excluded from default columns)
            $filterFieldName = '';
            if (!empty($formDef['filter']['field'])) {
                $filterFieldName = strtolower($formDef['filter']['field']);
            } elseif (!empty($formDef['filterIdName'])) {
                $filterFieldName = strtolower($formDef['filterIdName']);
            }

            // Get currently selected columns (use form name as key)
            $selected = TableService::forSite($this->context)->getColumnPreferences($formName);

            // Build lookup of memo field names (can't be displayed in table view)
            $memoFieldNames = [];
            foreach ($columns as $col) {
                if (in_array($col['type'], ['memo', 'htmlstrip'])) {
                    $memoFieldNames[] = strtolower($col['name']);
                }
            }

            // If no selection saved, default to available columns
            // (excluding filter field and memo fields which can't be displayed)
            if (empty($selected)) {
                $availableNames = array_column($columns, 'name');
                // Exclude the ID field from the default selection — it's available
                // in the chooser but hidden by default (matches the list render,
                // which also leaves ID out of its default columns).
                $availableNames = array_values(array_filter($availableNames, function($name) use ($idField) {
                    return strtolower($name) !== $idField;
                }));
                // Exclude filter field from default selection - when filtering is applied,
                // all rows have the same filter value, making the column redundant
                if ($filterFieldName !== '') {
                    $availableNames = array_filter($availableNames, function($name) use ($filterFieldName) {
                        return strtolower($name) !== $filterFieldName;
                    });
                    $availableNames = array_values($availableNames); // Re-index array
                }
                // Exclude memo fields from default selection
                if (!empty($memoFieldNames)) {
                    $availableNames = array_filter($availableNames, function($name) use ($memoFieldNames) {
                        return !in_array(strtolower($name), $memoFieldNames);
                    });
                    $availableNames = array_values($availableNames);
                }
                $selected = $availableNames;
            }

            return [
                'success' => true,
                'columns' => $columns,
                'selected' => $selected,
            ];
        } catch (\Exception $e) {
            return $this->error($e->getMessage());
        }
    }

    /**
     * Get list data as JSON for JSON forms (API endpoint)
     *
     * Returns data suitable for JSON API responses.
     *
     * @param string $formName JSON form name
     * @param array $options Options: page, pageSize, search, sortColumn, sortDir, filters
     * @return array ['success' => bool, 'data' => array, 'total' => int]
     */
    public function getListData(string $formName, array $options = []): array
    {
        try {
            // Load JSON form definition
            $formDef = JsonFormLoader::load($formName);
            if ($formDef === null) {
                return $this->error("Formulier '$formName' niet gevonden");
            }

            $jsonData = $formDef['_json'] ?? [];
            $database = $jsonData['database'] ?? 'data';
            $tableName = $jsonData['table'] ?? '';
            $idField = $jsonData['idField'] ?? 'ID';
            $listQuery = rtrim((string) ($jsonData['listQuery'] ?? ''), " \t\r\n;");
            $listColumns = $jsonData['listColumns'] ?? [];

            // Get database connection
            $conn = ListServiceHelper::getJsonFormConnection($database);
            if (!$conn) {
                return $this->error("Database connection '$database' niet beschikbaar");
            }

            // Build the query
            if (!empty($listQuery)) {
                // Strip existing ORDER BY from listQuery - we may add our own for sorting
                $sql = preg_replace('/\s+ORDER\s+BY\s+.+$/i', '', $listQuery);
            } elseif (!empty($tableName)) {
                // Build field list from listColumns or all fields
                $fields = [$idField];
                if (!empty($listColumns)) {
                    foreach ($listColumns as $col) {
                        if (!empty($col['field']) && !in_array($col['field'], $fields)) {
                            $fields[] = $col['field'];
                        }
                    }
                }
                $fieldList = implode(', ', array_map(fn($f) => "[$f]", $fields));
                $sql = "SELECT $fieldList FROM [$tableName]";
            } else {
                return $this->error("Formulier '$formName' heeft geen tabel of listQuery");
            }

            // FIX: Qualify columns with table name when query has JOIN to avoid ambiguous column error
            $hasJoin = stripos($sql, ' JOIN ') !== false;

            // Add search filter if provided
            $search = $options['search'] ?? '';
            if (!empty($search)) {
                // Add WHERE clause for search
                $searchTerm = str_replace("'", "''", $search);
                $searchConditions = [];

                // Search in all text fields from listColumns
                foreach ($listColumns as $col) {
                    $colType = $col['type'] ?? 'text';
                    if ($colType === 'text' || $colType === 'lookup') {
                        $searchConditions[] = "[{$col['field']}] LIKE '%$searchTerm%'";
                    }
                }

                if (!empty($searchConditions)) {
                    if (stripos($sql, 'WHERE') !== false) {
                        $sql .= ' AND (' . implode(' OR ', $searchConditions) . ')';
                    } else {
                        $sql .= ' WHERE (' . implode(' OR ', $searchConditions) . ')';
                    }
                }
            }

            // Add sorting
            $sortColumn = $options['sortColumn'] ?? '';
            $sortDir = strtoupper($options['sortDir'] ?? 'ASC');
            if ($sortDir !== 'DESC') {
                $sortDir = 'ASC';
            }

            // Validate sortColumn against known column names to prevent SQL injection
            if ($sortColumn !== '') {
                $validColumns = [$idField];
                foreach ($listColumns as $col) {
                    if (!empty($col['field'])) {
                        $validColumns[] = $col['field'];
                    }
                }
                if (!in_array($sortColumn, $validColumns, true)) {
                    $sortColumn = '';
                }
            }

            if (!empty($sortColumn)) {
                // Qualify sort column with table name when query has JOIN
                $qualifiedSort = ($hasJoin && $tableName) ? "[$tableName].[$sortColumn]" : "[$sortColumn]";
                $sql .= " ORDER BY $qualifiedSort $sortDir";
            } elseif (isset($jsonData['orderField'])) {
                $orderDir = strtoupper($jsonData['orderDirection'] ?? 'ASC');
                $orderField = $jsonData['orderField'];
                $qualifiedOrder = ($hasJoin && $tableName) ? "[$tableName].[$orderField]" : "[$orderField]";
                $sql .= " ORDER BY $qualifiedOrder $orderDir";
            }

            // Execute query. Er wordt gestreamd en alleen het gevraagde venster
            // bewaard: hiervoor stond hier "alles inladen en er met array_slice
            // één pagina uitknippen", en op een monitoringtabel van een paar
            // honderdduizend regels is dat de volledige memory_limit — de
            // endpoint-tester haalde er een site mee onderuit
            // (form_list.php?formName=cmamonitoring, 128MB op). De teller telt
            // wél alle rijen: de paginering heeft het totaal nodig, en tellen
            // kost geen geheugen. Meer dan een kwart miljoen regels tellen we
            // niet uit — boven die grens is "meer dan N" voor een lijstscherm
            // net zo bruikbaar als het exacte getal, en het scheelt de rest
            // van de scan.
            $page = max(1, (int)($options['page'] ?? 1));
            $pageSize = min(1000, max(10, (int)($options['pageSize'] ?? \App\Library\Settings::get('list_page_size'))));
            $offset = ($page - 1) * $pageSize;
            $maxTelling = 250000;

            $rs = Database::openRS($sql, $conn);
            $pagedItems = [];
            $total = 0;

            if ($rs) {
                while (!$rs->EOF && $total < $maxTelling) {
                    if ($total >= $offset && count($pagedItems) < $pageSize) {
                        $item = [];
                        foreach ($rs->fields as $key => $value) {
                            if (!is_numeric($key)) {
                                $item[$key] = $value;
                            }
                        }
                        $pagedItems[] = $item;
                    }
                    $total++;
                    $rs->MoveNext();
                }
            }

            return [
                'success' => true,
                'data' => $pagedItems,
                'total' => $total,
                'page' => $page,
                'pageSize' => $pageSize,
            ];

        } catch (\Exception $e) {
            return $this->error($e->getMessage());
        }
    }

    /**
     * Get subform list data as JSON for JSON forms (API endpoint)
     *
     * @param string $formName Main form name
     * @param string $subformName Subform name
     * @param string|int $parentId Parent record ID
     * @param array $options Options
     * @return array ['success' => bool, 'data' => array, 'total' => int]
     */
    public function getSubformListData(string $formName, string $subformName, string|int $parentId, array $options = []): array
    {
        try {
            // Try to load subform as standalone definition first
            $formDef = JsonFormLoader::load($subformName);
            $jsonData = $formDef ? ($formDef['_json'] ?? []) : [];

            // If not found or missing foreignKey, look in parent form's subforms array
            if ($formDef === null || empty($jsonData['foreignKey'] ?? '')) {
                $parentFormDef = JsonFormLoader::load($formName);
                if ($parentFormDef !== null) {
                    $parentJson = $parentFormDef['_json'] ?? [];
                    $subforms = $parentJson['subforms'] ?? [];

                    foreach ($subforms as $subform) {
                        $sfName = $subform['name'] ?? ($subform['formName'] ?? '');
                        if ($sfName === $subformName) {
                            // Found inline subform definition
                            $jsonData = array_merge($jsonData, $subform);
                            // Use parent's database if not specified in subform
                            if (empty($jsonData['database'])) {
                                $jsonData['database'] = $parentJson['database'] ?? 'data';
                            }
                            break;
                        }
                    }
                }
            }

            // Check if we have required fields
            if (empty($jsonData)) {
                return $this->error("Subformulier '$subformName' niet gevonden");
            }

            $database = $jsonData['database'] ?? 'data';
            $tableName = $jsonData['table'] ?? '';
            $idField = $jsonData['idField'] ?? 'ID';
            // Support both foreignKey and parentField naming conventions
            $foreignKey = $jsonData['foreignKey'] ?? ($jsonData['parentField'] ?? '');

            if (empty($foreignKey)) {
                return $this->error("Subformulier '$subformName' heeft geen foreignKey gedefinieerd");
            }

            if (empty($tableName)) {
                return $this->error("Subformulier '$subformName' heeft geen tabel gedefinieerd");
            }

            // Get database connection
            $conn = ListServiceHelper::getJsonFormConnection($database);
            if (!$conn) {
                return $this->error("Database connection '$database' niet beschikbaar");
            }

            // Build query with parent filter
            $parentIdSafe = is_numeric($parentId) ? (int)$parentId : "'" . str_replace("'", "''", (string)$parentId) . "'";
            $sql = "SELECT " . $this->memoLastSelectList($conn, $tableName) . " FROM [$tableName] WHERE [$foreignKey] = $parentIdSafe";

            // Add sorting
            if (isset($jsonData['orderField'])) {
                $orderDir = strtoupper($jsonData['orderDirection'] ?? 'ASC');
                $sql .= " ORDER BY [{$jsonData['orderField']}] $orderDir";
            }

            // Execute query
            $rs = Database::openRS($sql, $conn);
            $items = [];

            if ($rs) {
                while (!$rs->EOF) {
                    $item = [];
                    foreach ($rs->fields as $key => $value) {
                        if (!is_numeric($key)) {
                            $item[$key] = $value;
                        }
                    }
                    $items[] = $item;
                    $rs->MoveNext();
                }
            }

            return [
                'success' => true,
                'data' => $items,
                'total' => count($items),
            ];

        } catch (\Exception $e) {
            return $this->error($e->getMessage());
        }
    }

    /**
     * Build a "[col], …, [memo], [memo]" column list for a table, ordering MEMO /
     * long-text columns LAST. MS Access ODBC returns an empty value for any MEMO
     * column that is followed by a non-memo column in the SELECT list, so a plain
     * "SELECT *" (physical column order) silently drops memo data whenever a memo
     * field isn't physically last. Returns '*' when the schema can't be read OR the
     * table has no memo columns — in both cases "SELECT *" is safe (and cheaper), so
     * callers never regress to a broken query.
     *
     * @param mixed $conn PDO/connection accepted by SchemaHelper::getColumns
     */
    private function memoLastSelectList($conn, string $tableName): string
    {
        try {
            // De volgorde doet er alleen bij Access toe; elders is SELECT * goed en scheelt het een query.
            if (Database::getDatabaseType($conn) !== 'access') {
                return '*';
            }
            // Alleen naam en "lang" nodig: queryColumns leest die uit de eigen verbinding, zonder de tweede (native ODBC)
            // verbinding van getColumns, die elk geladen formulier en subformulier 50 tot 280 ms kostte.
            $columns = SchemaHelper::queryColumns($conn, $tableName);
            if (empty($columns)) {
                return '*';
            }
            $normal = [];
            $memo = [];
            foreach ($columns as $col) {
                if ($col['long']) {
                    $memo[] = $col['name'];
                } else {
                    $normal[] = $col['name'];
                }
            }
            if (empty($memo)) {
                return '*'; // no memo columns → SELECT * cannot mis-order anything
            }
            $all = array_merge($normal, $memo);
            return implode(', ', array_map(static fn($c) => "[$c]", $all));
        } catch (\Throwable $e) {
            return '*';
        }
    }

    /**
     * Get single record data for JSON form (API endpoint)
     *
     * @param string $formName JSON form name
     * @param string|int $recordId Record ID
     * @return array ['success' => bool, 'record' => array]
     */
    public function getRecord(string $formName, string|int $recordId): array
    {
        try {
            // Load JSON form definition
            $formDef = JsonFormLoader::load($formName);
            if ($formDef === null) {
                return $this->error("Formulier '$formName' niet gevonden");
            }

            $jsonData = $formDef['_json'] ?? [];
            $database = $jsonData['database'] ?? 'data';
            $tableName = $jsonData['table'] ?? '';
            $idField = $jsonData['idField'] ?? 'ID';

            if (empty($tableName)) {
                return $this->error("Formulier '$formName' heeft geen tabel");
            }

            // Get database connection
            $conn = ListServiceHelper::getJsonFormConnection($database);
            if (!$conn) {
                return $this->error("Database connection '$database' niet beschikbaar");
            }

            // Alleen de velden van het formulier die echt een kolom van de tabel zijn (kopjes, labels en eigen velden hebben er geen: die
            // lieten de query falen met "te weinig parameters"), MEMO-kolommen achteraan (Access ODBC geeft een MEMO voor een gewone kolom
            // leeg terug). Wachtwoordvelden en verborgen velden (ignorefield, bv. de inlogsleutel) gaan nooit mee.
            $kolommen = [];
            foreach (SchemaHelper::queryColumns($conn, $tableName) as $kolom) {
                $kolommen[strtolower($kolom['name'])] = $kolom;
            }
            $gewoon = [$idField];
            $memo = [];
            foreach ($jsonData['fields'] ?? [] as $field) {
                $kolom = $kolommen[strtolower($field['name'] ?? '')] ?? null;
                if ($kolom === null || strcasecmp($kolom['name'], $idField) === 0 || in_array($field['type'] ?? '', ['password', 'ignorefield'], true)) {
                    continue;
                }
                if ($kolom['long']) {
                    $memo[] = $kolom['name'];
                } else {
                    $gewoon[] = $kolom['name'];
                }
            }
            $colList = implode(', ', array_map(static fn($c) => "[$c]", array_unique(array_merge($gewoon, $memo))));

            $idSafe = is_numeric($recordId) ? (int)$recordId : "'" . str_replace("'", "''", (string)$recordId) . "'";
            $sql = "SELECT $colList FROM [$tableName] WHERE [$idField] = $idSafe";

            // Execute query
            $rs = Database::openRS($sql, $conn);

            if ($rs && !$rs->EOF) {
                $record = [];
                foreach ($rs->fields as $key => $value) {
                    if (!is_numeric($key)) {
                        $record[$key] = $value;
                    }
                }
                return [
                    'success' => true,
                    'record' => $record,
                ];
            }

            return $this->error("Record met ID '$recordId' niet gevonden");

        } catch (\Exception $e) {
            return $this->error($e->getMessage());
        }
    }

    // ==================== Private Helper Methods ====================

    /**
     * Get table HTML for JSON config form (data stored in JSON files via ConfigLoader)
     */
    private function getJsonConfigTableHtml(string $formName, string|int|null $activeId, array $options, array $jsonData, ?array $rawFormDef): array
    {
        // Pass filters from options to ConfigFormService
        $filters = $options['filters'] ?? [];
        $result = ConfigFormService::getListData($formName, $filters);
        if (!$result['success']) {
            return $result;
        }

        $items = $result['data'] ?? [];
        $idField = $jsonData['idField'] ?? 'id';
        $listColumns = $jsonData['listColumns'] ?? [];

        // Build columns from fields if listColumns is not defined
        if (empty($listColumns) && !empty($jsonData['fields'])) {
            $skipTypes = ['groupseparator', 'label', 'checklist', 'sortlist', 'image', 'video', 'file', 'thumbnail', 'directory', 'memo', 'xmlstore', 'hidden', 'custom', 'password', 'ignorefield'];
            // Skip the filter field in default columns
            // Check both filterIdName (legacy) and filter.field (new format)
            $filterIdName = strtolower($jsonData['filterIdName'] ?? '');
            if ($filterIdName === '' && isset($jsonData['filter']['field'])) {
                $filterIdName = strtolower($jsonData['filter']['field']);
            }
            $colCount = 0;
            foreach ($jsonData['fields'] as $field) {
                $fieldType = $field['type'] ?? 'textbox';
                $fieldName = $field['name'] ?? '';
                if (empty($fieldName) || strpos($fieldName, '_group') === 0) continue;
                if (in_array($fieldType, $skipTypes)) continue;
                if (strtolower($fieldName) === strtolower($idField)) continue;
                // Respect skipInTableView property from form definition
                if (!empty($field['skipInTableView'])) continue;
                // Skip filter field - not useful in table view when filtering is required
                if ($filterIdName !== '' && strtolower($fieldName) === $filterIdName) continue;

                $colType = $this->detectColumnType($field);

                $listColumns[] = [
                    'field' => $fieldName,
                    'title' => $this->columnTitle($field['caption'] ?? null, $fieldName),
                    'type' => $colType,
                ];
                $colCount++;
            }
        }

        // Fallback: derive columns from listQuery when fields array is empty
        if (empty($listColumns) && !empty($listQuery)) {
            $tables = SqlParser::extractTables($listQuery) ?? [];
            $parsedFields = SqlParser::extractFields($listQuery, $tables) ?? [];
            foreach ($parsedFields as $pf) {
                $colName = $pf['alias'] ?? $pf['field'] ?? '';
                if (empty($colName)) continue;
                if (strtolower($colName) === strtolower($idField)) continue;
                $listColumns[] = [
                    'field' => $colName,
                    'title' => ucfirst(str_replace('_', ' ', $colName)),
                    'type' => 'text',
                ];
            }
        }

        // Apply search filter
        $search = strtolower($options['search'] ?? '');
        if ($search !== '') {
            $items = array_filter($items, function($item) use ($search, $idField) {
                foreach ($item as $key => $value) {
                    if (strtolower($key) !== strtolower($idField) && is_string($value)) {
                        if (stripos($value, $search) !== false) {
                            return true;
                        }
                    }
                }
                return false;
            });
        }

        // Build table HTML
        $displayName = $jsonData['title'] ?? str_replace('_', ' ', $formName);
        $html = '<lib-table><table class="listtable inline-editable filtering sorttable" id="listTable" data-json-form="' . htmlspecialchars($formName) . '" data-name="' . htmlspecialchars($displayName) . '">';

        // Header row
        $html .= '<thead><tr class="listheader">';
        foreach ($listColumns as $col) {
            $title = $col['title'] ?? $this->fieldNameCaption($col['field'] ?? '');
            $width = $col['width'] ?? '';
            $colType = $col['type'] ?? 'text';
            $fieldName = $col['field'] ?? '';
            $style = $width ? ' style="width:' . $width . '"' : '';
            $html .= '<th data-field="' . htmlspecialchars($fieldName) . '" data-type="' . htmlspecialchars($colType) . '"' . $style . '>' . htmlspecialchars($title) . '</th>';
        }
        $html .= '</tr></thead>';

        // Data rows
        $html .= '<tbody>';
        $count = 0;
        // Check if form is editable (for inline switch toggles)
        $hasFullAccess = SecurityHelper::canWriteAtLevel(SecurityHelper::currentUserFormRights(0, $formName), !empty($jsonData['securityByUser']));
        foreach ($items as $item) {
            $recordId = $item[$idField] ?? $item['id'] ?? '';
            $isActive = ($activeId !== null && $recordId == $activeId);
            $rowClass = 'listrow' . ($isActive ? ' active' : '');

            $html .= '<tr class="' . $rowClass . '" data-id="' . htmlspecialchars($recordId) . '">';

            // Menu trigger goes inside the first data cell
            $menuTrigger = '<span class="row-menu-trigger" data-id="' . htmlspecialchars($recordId) . '">&#8942;</span>';
            $isFirstCol = true;

            foreach ($listColumns as $col) {
                $fieldName = $col['field'] ?? '';
                $value = $item[$fieldName] ?? '';
                $colType = $col['type'] ?? 'text';
                $prefix = $isFirstCol ? $menuTrigger : '';
                $isFirstCol = false;

                // Format value based on type
                if ($colType === 'boolean') {
                    $boolVal = ListServiceHelper::toBool($value);
                    if ($hasFullAccess) {
                        // Render as clickable toggle switch using lib-switch web component
                        $switchHtml = '<lib-switch data-field="' . htmlspecialchars($fieldName) . '"' .
                            ($boolVal ? ' checked' : '') . '></lib-switch>';
                        $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="boolean" data-value="' . ($boolVal ? '1' : '0') . '">' . $prefix . $switchHtml . '</td>';
                    } else {
                        $value = $boolVal ? 'Ja' : 'Nee';
                        $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="boolean">' . $prefix . htmlspecialchars((string)$value) . '</td>';
                    }
                } elseif ($colType === 'lookup' && isset($col['lookup'])) {
                    // Use inline lookup table to translate value
                    $lookup = $col['lookup'];
                    $lookupKey = (string)$value;
                    $value = $lookup[$lookupKey] ?? $value;
                    $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="' . htmlspecialchars($colType) . '">' . $prefix . htmlspecialchars((string)$value) . '</td>';
                } elseif ($colType === 'count' && isset($item['_itemCount'])) {
                    // Special computed field for menu item counts
                    $value = $item['_itemCount'];
                    $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="' . htmlspecialchars($colType) . '">' . $prefix . htmlspecialchars((string)$value) . '</td>';
                } elseif (Arr::isArray($value)) {
                    // Array values (like items in menu) - show count
                    $value = count($value) . ' items';
                    $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="' . htmlspecialchars($colType) . '">' . $prefix . htmlspecialchars((string)$value) . '</td>';
                } else {
                    $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="' . htmlspecialchars($colType) . '">' . $prefix . htmlspecialchars((string)$value) . '</td>';
                }
            }

            $html .= '</tr>';
            $count++;
        }

        $html .= '</tbody></table></lib-table>';

        if ($count === 0) {
            $html .= '<div class="no-data">Geen gegevens gevonden</div>';
        }

        // Build field definitions for inline editing
        $fieldDefs = [];
        $comboOptions = [];
        $rawFields = $rawFormDef['fields'] ?? [];
        $skipTypes = ['groupseparator', 'label', 'hidden', 'password', 'image', 'video', 'file', 'checklist', 'sortlist', 'checklisttree', 'checklistinline', 'custom', 'tip', 'ignorefield'];

        foreach ($rawFields as $field) {
            $fieldName = $field['name'] ?? '';
            $fieldType = $field['type'] ?? 'textbox';

            if (empty($fieldName)) continue;
            if (in_array($fieldType, $skipTypes)) continue;
            if (strtolower($fieldName) === strtolower($idField)) continue;
            if (str_starts_with($fieldName, '_')) continue;

            $fieldDefs[] = [
                'name' => $fieldName,
                'caption' => $field['caption'] ?? $this->fieldNameCaption($fieldName),
                'type' => $fieldType,
                'required' => $field['required'] ?? false,
                'readonly' => JsonFormLoader::isReadonly($field),
                'newOnly' => $field['newOnly'] ?? false,
                'maxLength' => $field['maxLength'] ?? 255,
            ];

            // Load combo options for fields with optionsSource.type = "jsonConfig"
            if ($fieldType === 'combo' || $fieldType === 'combobox') {
                $optionsSource = $field['optionsSource'] ?? null;
                if ($optionsSource && ($optionsSource['type'] ?? '') === 'jsonConfig') {
                    $configFile = $optionsSource['configFile'] ?? '';
                    $configArrayKey = $optionsSource['configArrayKey'] ?? '';
                    $valueField = $optionsSource['valueField'] ?? 'id';
                    $labelField = $optionsSource['labelField'] ?? 'name';

                    if ($configFile && $configArrayKey) {
                        $options = ConfigFormService::getOptionsFromConfig($configFile, $configArrayKey, $valueField, $labelField);
                        if (!empty($options)) {
                            $comboOptions[$fieldName] = $options;
                        }
                    }
                }
            }
        }

        // Editability follows the user's rights on the form
        // (admins resolve to FULL_BEHEER via the rights check)
        $hasFullAccess = SecurityHelper::canWriteAtLevel(SecurityHelper::currentUserFormRights(0, $formName), !empty($jsonData['securityByUser']));

        $response = [
            'success' => true,
            'html' => $html,
            'count' => $count,
            'displayMode' => ListMode::DISPLAY_TABLE,
            'fields' => $fieldDefs,
            'permissions' => [
                'canAdd' => ($jsonData['allowAdd'] ?? true) && $hasFullAccess,
                'canEdit' => ($jsonData['allowEdit'] ?? true) && $hasFullAccess,
                'canCopy' => ($jsonData['allowCopy'] ?? ($jsonData['allowAdd'] ?? true)) && $hasFullAccess,
                'canDelete' => ($jsonData['allowDelete'] ?? true) && $hasFullAccess,
            ],
        ];

        if (!empty($comboOptions)) {
            $response['comboOptions'] = $comboOptions;
        }

        return $response;
    }

    /**
     * Get single row HTML for JSON config form (data stored in JSON files via ConfigLoader)
     * Used for refreshing a row after inline edit save
     */
    private function getJsonConfigRowHtml(string $formName, string $recordId, int $displayMode, array $jsonData, array $formDef): array
    {
        // Get the record from ConfigFormService
        $result = ConfigFormService::getRecord($formName, $recordId);
        if (!$result['success']) {
            return $result;
        }

        $item = $result['data'] ?? [];
        $idField = $jsonData['idField'] ?? 'id';
        $listColumns = $jsonData['listColumns'] ?? [];

        // Build columns from fields if listColumns is not defined
        if (empty($listColumns) && !empty($jsonData['fields'])) {
            $skipTypes = ['groupseparator', 'label', 'checklist', 'sortlist', 'image', 'video', 'file', 'thumbnail', 'directory', 'memo', 'xmlstore', 'hidden', 'custom', 'password', 'ignorefield'];
            $filterIdName = strtolower($jsonData['filterIdName'] ?? '');
            if ($filterIdName === '' && isset($jsonData['filter']['field'])) {
                $filterIdName = strtolower($jsonData['filter']['field']);
            }
            $colCount = 0;
            foreach ($jsonData['fields'] as $field) {
                $fieldType = $field['type'] ?? 'textbox';
                $fieldName = $field['name'] ?? '';
                if (empty($fieldName) || strpos($fieldName, '_group') === 0) continue;
                if (in_array($fieldType, $skipTypes)) continue;
                // Respect skipInTableView property from form definition
                if (!empty($field['skipInTableView'])) continue;
                if (strtolower($fieldName) === strtolower($idField)) continue;
                if ($filterIdName !== '' && strtolower($fieldName) === $filterIdName) continue;

                $colType = $this->detectColumnType($field);

                $listColumns[] = [
                    'field' => $fieldName,
                    'title' => $this->columnTitle($field['caption'] ?? null, $fieldName),
                    'type' => $colType,
                ];
                $colCount++;
            }
        }

        // Fallback: derive columns from listQuery when fields array is empty
        if (empty($listColumns) && !empty($listQuery)) {
            $tables = SqlParser::extractTables($listQuery) ?? [];
            $parsedFields = SqlParser::extractFields($listQuery, $tables) ?? [];
            foreach ($parsedFields as $pf) {
                $colName = $pf['alias'] ?? $pf['field'] ?? '';
                if (empty($colName)) continue;
                if (strtolower($colName) === strtolower($idField)) continue;
                $listColumns[] = [
                    'field' => $colName,
                    'title' => ucfirst(str_replace('_', ' ', $colName)),
                    'type' => 'text',
                ];
            }
        }

        // Check if form is editable (for inline switch toggles)
        $hasFullAccess = SecurityHelper::canWriteAtLevel(SecurityHelper::currentUserFormRights(0, $formName), !empty($jsonData['securityByUser']));

        // Build the row HTML
        $html = '<tr class="listrow" data-id="' . htmlspecialchars($recordId) . '">';

        // Menu trigger goes inside the first data cell
        $menuTrigger = '<span class="row-menu-trigger" data-id="' . htmlspecialchars($recordId) . '">&#8942;</span>';
        $isFirstCol = true;

        foreach ($listColumns as $col) {
            $fieldName = $col['field'] ?? '';
            $value = $item[$fieldName] ?? '';
            $colType = $col['type'] ?? 'text';
            $prefix = $isFirstCol ? $menuTrigger : '';
            $isFirstCol = false;

            if ($colType === 'boolean') {
                $boolVal = ListServiceHelper::toBool($value);
                if ($hasFullAccess) {
                    $switchHtml = '<lib-switch data-field="' . htmlspecialchars($fieldName) . '"' .
                        ($boolVal ? ' checked' : '') . '></lib-switch>';
                    $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="boolean" data-value="' . ($boolVal ? '1' : '0') . '">' . $prefix . $switchHtml . '</td>';
                } else {
                    $value = $boolVal ? 'Ja' : 'Nee';
                    $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="boolean">' . $prefix . htmlspecialchars((string)$value) . '</td>';
                }
            } elseif (Arr::isArray($value)) {
                $value = count($value) . ' items';
                $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="' . htmlspecialchars($colType) . '">' . $prefix . htmlspecialchars((string)$value) . '</td>';
            } else {
                $html .= '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="' . htmlspecialchars($colType) . '">' . $prefix . htmlspecialchars((string)$value) . '</td>';
            }
        }

        $html .= '</tr>';

        return [
            'success' => true,
            'html' => $html,
        ];
    }

    /**
     * Convert control type ID to field type name
     * Maps FormRenderer TYPE_* constants to string names
     *
     * @param int $controlType Control type ID
     * @return string Field type name
     */
    /**
     * Detect the column display type from field definition.
     * Reads the field type from the JSON definition. After migrations 7.5.0
     * and 8.5.0, fields have proper type values (date, time, checkbox, etc.).
     * Falls back to dataType detection for unmigrated forms.
     */
    /**
     * Render a table cell for an image column: a lazy-loaded thumbnail that
     * enlarges on hover (handled by cma-list-thumb.js). The stored value is just
     * the filename; the base directory comes from the column's 'path'.
     *
     * @param string $fieldName Column field name (for data-field)
     * @param mixed  $value     Stored cell value (image filename)
     * @param array  $col       Column definition (expects 'path')
     * @param string $prefix    HTML to prepend inside the cell (e.g. the row menu trigger)
     * @return string <td> HTML
     */
    /**
     * Format a numeric cell value for display: strip trailing zeros in the
     * fractional part (and the decimal point if nothing remains), so a value
     * stored with fixed decimals shows "12.5000" as "12.5" and "12.0000" as
     * "12". Non-numeric values (e.g. already-formatted strings) are returned
     * unchanged.
     */
    private function formatNumber($value): string
    {
        $s = trim((string)$value);
        if ($s === '' || !is_numeric($s) || strpos($s, '.') === false) {
            return $s;
        }
        return rtrim(rtrim($s, '0'), '.');
    }

    private function renderImageCell(string $fieldName, $value, array $col, string $prefix = ''): string
    {
        $filename = trim((string)$value);
        $inner = '';
        if ($filename !== '') {
            if (preg_match('#^(https?:)?//#i', $filename)) {
                // Skip external CDN images that reliably 404 (expired inkoop/auction
                // cloudfront links) — attempting to load them floods the JS error
                // log. Render an empty cell instead. Other absolute URLs load as-is.
                if (stripos($filename, 'cloudfront.net') === false) {
                    $enc = htmlspecialchars($filename);
                    $inner = '<img class="cma-list-thumb" src="' . $enc . '" data-full="' . $enc . '" alt="" loading="lazy">';
                }
            } else {
                $base = trim((string)($col['path'] ?? ''), '/');
                $full = '/' . ($base !== '' ? $base . '/' : '') . rawurlencode($filename);
                // Serve the smallest responsive WebP for the ~50px list thumbnail
                // (the original is often multi-MB). data-full keeps the original
                // for the hover-enlarge preview. Falls back to the original when no
                // WebP exists (or for SVGs, which are already scalable).
                $thumb = \App\Library\ResponsiveImage::smallestWebpThumb($base, $filename) ?? $full;
                $inner = '<img class="cma-list-thumb" src="' . htmlspecialchars($thumb)
                    . '" data-full="' . htmlspecialchars($full) . '" alt="" loading="lazy">';
            }
        }
        return '<td data-field="' . htmlspecialchars($fieldName) . '" data-type="image" class="cma-list-thumb-cell">' . $prefix . $inner . '</td>';
    }

    private function detectColumnType(array $field): string
    {
        $fieldType = $field['type'] ?? 'textbox';

        // Direct type mapping - the field type from JSON is the source of truth
        if ($fieldType === 'date') return 'date';
        if ($fieldType === 'time') return 'time';
        if ($fieldType === 'checkbox') return 'boolean';
        if ($fieldType === 'combobox' || $fieldType === 'userlist') return 'combobox';
        if ($fieldType === 'image' || $fieldType === 'thumbnail') return 'image';

        // Fallback: detect from dataType for unmigrated forms. The schema
        // code->category mapping is shared with TableService via FieldType so
        // the legacy and JSON list paths can't drift (they used to: this path
        // was missing time code 134 and numeric codes 14,17-21).
        $category = FieldType::categoryForSchemaType($field['dataType'] ?? '');
        if ($category === 'time') return 'time';
        if ($category === 'date' || !empty($field['dateFormat'])) return 'date';
        if ($category === 'number') return 'number';

        return 'text';
    }

    private function controlTypeToFieldType(int $controlType): string
    {
        return match ($controlType) {
            \Cma\FormRenderer::TYPE_COMBOBOX => 'combobox',
            \Cma\FormRenderer::TYPE_TEXTBOX => 'textbox',
            \Cma\FormRenderer::TYPE_CHECKBOX => 'checkbox',
            \Cma\FormRenderer::TYPE_MEMO => 'memo',
            \Cma\FormRenderer::TYPE_CHECKLIST => 'checklist',
            \Cma\FormRenderer::TYPE_IMAGE => 'image',
            \Cma\FormRenderer::TYPE_VIDEO => 'video',
            \Cma\FormRenderer::TYPE_URL => 'url',
            \Cma\FormRenderer::TYPE_FILE => 'file',
            \Cma\FormRenderer::TYPE_LABEL => 'label',
            \Cma\FormRenderer::TYPE_SORTLIST => 'sortlist',
            \Cma\FormRenderer::TYPE_DIRECTORY => 'directory',
            \Cma\FormRenderer::TYPE_GROUPSEPARATOR => 'groupseparator',
            \Cma\FormRenderer::TYPE_USERLIST => 'userlist',
            \Cma\FormRenderer::TYPE_EMAIL => 'email',
            \Cma\FormRenderer::TYPE_XMLSTORE => 'xmlstore',
            \Cma\FormRenderer::TYPE_HTMLSTRIP => 'htmlstrip',
            \Cma\FormRenderer::TYPE_THUMBNAIL => 'thumbnail',
            \Cma\FormRenderer::TYPE_TIME => 'time',
            \Cma\FormRenderer::TYPE_PASSWORD => 'password',
            \Cma\FormRenderer::TYPE_RADIOGROUP => 'radiogroup',
            \Cma\FormRenderer::TYPE_DATE => 'date',
            default => 'textbox',
        };
    }

    /**
     * Get a value from an associative array using case-insensitive key lookup.
     */
    private function getFieldCaseInsensitive(array $row, string $field): mixed
    {
        if (array_key_exists($field, $row)) {
            return $row[$field];
        }
        $fieldLower = strtolower($field);
        foreach ($row as $key => $value) {
            if (strtolower($key) === $fieldLower) {
                return $value;
            }
        }
        return null;
    }
}
