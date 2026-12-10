<?php

declare(strict_types=1);

namespace Cma;

require_once __DIR__ . '/SqlProcessor.php';

use App\Library\Arr;
use App\Library\Database;
use App\Library\SQL;
use Cma\Sql\SqlExpr;

/**
 * Query Builder
 *
 * Constructs SQL queries from report definitions with proper escaping
 * and parameter substitution.
 */
class QueryBuilder
{
    /**
     * @var array Report definition
     */
    private array $definition = [];

    /**
     * @var array Runtime parameters
     */
    private array $parameters = [];

    /**
     * @var \PDO|null Database connection
     */
    private $connection = null;

    /**
     * @var array Errors encountered during building
     */
    private array $errors = [];

    /**
     * Filter operators by type category
     */
    public const FILTER_OPERATORS = [
        'text' => [
            '=' => '= ?',
            '<>' => '<> ?',
            'contains' => 'LIKE ?',
            'starts' => 'LIKE ?',
            'ends' => 'LIKE ?',
            'empty' => 'IS NULL OR ? = \'\'',
            'notempty' => 'IS NOT NULL AND ? <> \'\''
        ],
        'number' => [
            '=' => '= ?',
            '<>' => '<> ?',
            '<' => '< ?',
            '>' => '> ?',
            '<=' => '<= ?',
            '>=' => '>= ?',
            'between' => 'BETWEEN ? AND ?'
        ],
        'date' => [
            '=' => '= ?',
            '<>' => '<> ?',
            'before' => '< ?',
            'after' => '> ?',
            '<=' => '<= ?',
            '>=' => '>= ?',
            'between' => 'BETWEEN ? AND ?',
            'today' => '= ?',
            'thisweek' => 'BETWEEN ? AND ?',
            'thismonth' => 'BETWEEN ? AND ?'
        ],
        'boolean' => [
            'yes' => '= ?',
            'no' => '= ?'
        ]
    ];

    /**
     * Create a new QueryBuilder
     *
     * @param array $definition Report definition
     * @param \PDO|string|null $connection Database connection
     */
    public function __construct(array $definition = [], $connection = null)
    {
        $this->definition = $definition;
        $this->connection = $connection;
    }

    /**
     * Set runtime parameters
     *
     * @param array $parameters Associative array of parameter values
     * @return self
     */
    public function setParameters(array $parameters): self
    {
        $this->parameters = $parameters;
        return $this;
    }

    /**
     * Set database connection
     *
     * @param \PDO|string $connection Database connection
     * @return self
     */
    public function setConnection($connection): self
    {
        $this->connection = $connection;
        return $this;
    }

    /**
     * Build the SELECT clause
     * Returns SELECT * if all fields are visible and have no custom aliases
     * Supports DISTINCT option from definition
     *
     * @return string
     */
    public function buildSelect(): string
    {
        $fields = $this->definition['fields'] ?? [];
        $distinct = !empty($this->definition['distinct']);

        $keyword = $distinct ? 'SELECT DISTINCT' : 'SELECT';

        // Only use SELECT * when no fields are specified
        // If specific fields are provided, always use them explicitly
        if (empty($fields)) {
            return $keyword . ' *';
        }

        $selectParts = [];
        foreach ($fields as $field) {
            if (!($field['visible'] ?? true)) {
                continue;
            }

            $tableName = trim($field['table'] ?? '');
            $fieldName = trim($field['field'] ?? '');
            $alias = trim($field['alias'] ?? '');

            if (empty($fieldName)) {
                continue;
            }

            // A field that is an expression (COUNT(*), IIf(...), a calculation): not a column name, so not quoted; it is checked and
            // written out by the SQL processor, which accepts one expression and nothing else
            if (!empty($field['expression'])) {
                $exprSql = $this->expressionSql($fieldName);
                if ($exprSql !== null) {
                    $selectParts[] = $exprSql . ($alias !== '' ? ' AS ' . $this->quoteAlias($alias) : '');
                }
                continue;
            }

            // Build qualified field name
            $qualifiedName = '';
            if (!empty($tableName)) {
                $qualifiedName = $this->quoteIdentifier($tableName) . '.';
            }
            $qualifiedName .= $this->quoteIdentifier($fieldName);

            // Add alias if different from field name
            if (!empty($alias) && $alias !== $fieldName) {
                $qualifiedName .= ' AS ' . $this->quoteAlias($alias);
            }

            $selectParts[] = $qualifiedName;
        }

        if (empty($selectParts)) {
            return $keyword . ' *';
        }

        return $keyword . ' ' . implode(', ', $selectParts);
    }

    /**
     * A user-given expression as Access SQL, or null when it is not exactly one plain expression. Parsed as `SELECT <expression>`: it has to
     * come out as one column, without FROM, WHERE, UNION or a subquery, so nothing but an expression reaches the query.
     */
    private function expressionSql(string $text): ?string
    {
        $select = SqlProcessor::tryParse('SELECT ' . $text);
        $ok = $select !== null && count($select->columns) === 1 && !$select->star && $select->from === null && $select->where === null
            && !$select->groupBy && $select->having === null && !$select->orderBy && !$select->unions && $select->top === null
            && $select->columns[0]->alias === null;
        if ($ok) {
            $col = $select->columns[0]->expr;
            $col->walk(function (SqlExpr $e) use (&$ok) {
                if ($e->select !== null) {
                    $ok = false;
                }
            });
            if ($ok) {
                return (new \Cma\Sql\SqlRenderer(\Cma\Sql\SqlDialect::ACCESS))->expr($col);
            }
        }
        $msg = "Ongeldige uitdrukking in een veld: '" . $text . "' (één uitdrukking, zonder subquery).";
        if (!in_array($msg, $this->errors, true)) {
            $this->errors[] = $msg;
        }
        return null;
    }

    /**
     * Build the FROM clause with JOINs
     * MS Access requires nested parentheses around multiple JOINs
     *
     * @return string
     */
    public function buildFrom(): string
    {
        $tables = $this->definition['tables'] ?? [];

        if (empty($tables)) {
            // No tables selected yet - not an error, just return empty
            return '';
        }

        // Collect base table and all joins
        $baseTable = null;
        $allJoins = [];

        foreach ($tables as $table) {
            $tableName = $table['name'] ?? '';
            $joins = $table['joins'] ?? [];

            if (empty($tableName)) {
                continue;
            }

            // First table becomes the base
            if ($baseTable === null) {
                $baseTable = $tableName;
            }

            // Collect all joins
            foreach ($joins as $join) {
                $joinTable = $join['table'] ?? '';
                $joinType = strtoupper($join['type'] ?? 'INNER');
                $joinOn = $join['on'] ?? '';

                if (empty($joinTable) || empty($joinOn)) {
                    continue;
                }

                // Validate join type
                if (!in_array($joinType, ['INNER', 'LEFT', 'RIGHT', 'FULL'])) {
                    $joinType = 'INNER';
                }

                // Access has no FULL JOIN ("De JOIN-bewerking bevat een syntaxisfout"). Without a connection the target is Access, the
                // platform default; the join becomes a LEFT JOIN and the designer shows why, instead of the database refusing the query.
                if ($joinType === 'FULL' && $this->targetIsAccess()) {
                    $this->errors[] = "FULL JOIN met '" . $joinTable . "' wordt door Access niet ondersteund en is als LEFT JOIN uitgevoerd; kies LEFT of RIGHT.";
                    $joinType = 'LEFT';
                }

                $allJoins[] = [
                    'table' => $joinTable,
                    'type' => $joinType,
                    'on' => $joinOn
                ];
            }
        }

        if ($baseTable === null) {
            return '';
        }

        $this->checkTablesAreConnected($baseTable, $allJoins);

        // No joins - simple FROM clause
        if (empty($allJoins)) {
            return 'FROM ' . $this->quoteIdentifier($baseTable);
        }

        // Build set of tables that are in the FROM clause
        $tablesInFrom = [strtolower($baseTable)];
        foreach ($allJoins as $join) {
            $tablesInFrom[] = strtolower($join['table']);
        }

        // Validate that ON clauses only reference tables in the FROM
        foreach ($allJoins as $join) {
            $referencedTables = $this->extractTablesFromOnClause($join['on']);
            foreach ($referencedTables as $refTable) {
                if (!in_array(strtolower($refTable), $tablesInFrom)) {
                    $this->errors[] = "Table '{$refTable}' is referenced in JOIN ON clause but is not in the FROM clause. " .
                                     "Make sure all tables used in relationships are properly connected.";
                }
            }
        }

        // MS Access requires parentheses around multiple JOINs
        // Pattern: FROM (((table1 INNER JOIN table2 ON cond) INNER JOIN table3 ON cond) ...)
        $joinCount = count($allJoins);
        $openParens = str_repeat('(', $joinCount);

        $result = 'FROM ' . $openParens . $this->quoteIdentifier($baseTable);

        foreach ($allJoins as $index => $join) {
            $joinPart = "\n" . $join['type'] . ' JOIN ' . $this->quoteIdentifier($join['table']);
            $joinPart .= ' ON ' . $this->sanitizeJoinCondition($join['on']) . ')';
            $result .= $joinPart;
        }

        return $result;
    }

    /**
     * Report tables that fields, conditions, sorting or grouping use but that the FROM clause does not contain (no relationship to
     * the base table), and a table that is joined twice. Both give SQL the database rejects ("no such column", "ambiguous column"),
     * so the designer shows the reason instead of a database error.
     *
     * @param string $baseTable
     * @param array  $allJoins
     */
    private function checkTablesAreConnected(string $baseTable, array $allJoins): void
    {
        $inFrom = [strtolower($baseTable) => true];
        foreach ($allJoins as $join) {
            $key = strtolower($join['table']);
            if (isset($inFrom[$key])) {
                $this->errors[] = "Tabel '" . $join['table'] . "' komt twee keer in de FROM voor; een tabel twee keer gebruiken (zelfkoppeling) wordt nog niet ondersteund.";
            }
            $inFrom[$key] = true;
        }

        $used = [];
        foreach (['fields', 'conditions', 'sorting', 'grouping'] as $section) {
            foreach (($this->definition[$section] ?? []) as $item) {
                if (!is_array($item) || ($section === 'fields' && !($item['visible'] ?? true))) {
                    continue;
                }
                $name = trim((string)($item['table'] ?? ''));
                if ($name !== '' && !isset($inFrom[strtolower($name)])) {
                    $used[strtolower($name)] = $name;
                }
            }
        }
        foreach ($used as $name) {
            $this->errors[] = "Tabel '" . $name . "' wordt gebruikt maar is niet verbonden met de andere tabellen; leg een relatie met een tabel uit het rapport.";
        }
    }

    /** Is the query meant for Access? True without a connection (the platform default) and for an ODBC connection. */
    private function targetIsAccess(): bool
    {
        if (!($this->connection instanceof \PDO)) {
            return true;
        }
        try {
            return SQL::dialect($this->connection) === SQL::DIALECT_ACCESS;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Extract table names from an ON clause
     *
     * @param string $onClause The ON clause (e.g., "[tblA].[field] = [tblB].[field]")
     * @return array List of table names found
     */
    private function extractTablesFromOnClause(string $onClause): array
    {
        $tables = [];
        // Match [tableName].[fieldName] patterns
        if (preg_match_all('/\[(\w+)\]\.\[(\w+)\]/', $onClause, $matches)) {
            foreach ($matches[1] as $tableName) {
                if (!in_array($tableName, $tables)) {
                    $tables[] = $tableName;
                }
            }
        }
        return $tables;
    }

    /**
     * Build the WHERE clause
     * Tries new conditions array first, falls back to legacy field-based filters
     *
     * @return string
     */
    public function buildWhere(): string
    {
        // Try new conditions array first
        $conditions = $this->definition['conditions'] ?? [];

        if (!empty($conditions)) {
            return $this->buildWhereFromConditions($conditions);
        }

        // Fallback to legacy field-based filters
        return $this->buildWhereFromFields();
    }

    /**
     * Build WHERE clause from new conditions array format
     * Supports multiple conditions per field, custom ordering, and AND/OR logic
     *
     * @param array $conditions Array of condition objects
     * @return string
     */
    private function buildWhereFromConditions(array $conditions): string
    {
        // 1. every condition becomes a leaf: its SQL (null = skipped, e.g. an empty value) with its logic and its brackets
        $leaves = [];
        foreach ($conditions as $cond) {
            $logic = strtoupper($cond['logic'] ?? 'AND');
            $leaf = [
                'sql' => null,
                'logic' => in_array($logic, ['AND', 'OR'], true) ? $logic : 'AND',
                'prefix' => $this->sanitizeBrackets($cond['prefix'] ?? ''),
                'suffix' => $this->sanitizeBrackets($cond['suffix'] ?? ''),
            ];
            $leaf['sql'] = $this->conditionSql($cond);
            $leaves[] = $leaf;
        }

        // 2. a skipped condition takes nothing with it that others depend on: its opening brackets and its AND/OR go to the next
        // condition, its closing brackets to the previous one (a bracket pair around only that condition just disappears). Before, an
        // unmatched bracket stayed behind and the SQL was invalid.
        $out = [];
        $pendingPrefix = '';
        $pendingLogic = null;
        foreach ($leaves as $leaf) {
            $open = substr_count($leaf['prefix'], '(');
            $close = substr_count($leaf['suffix'], ')');
            if ($leaf['sql'] === null) {
                $pair = min($open, $close);
                $open -= $pair;
                $close -= $pair;
                if ($open > 0) {
                    $pendingPrefix .= str_repeat('(', $open);
                    $pendingLogic = $pendingLogic ?? $leaf['logic'];
                }
                if ($close > 0 && $out) {
                    $out[count($out) - 1]['suffix'] .= str_repeat(')', $close);
                }
                continue;
            }
            if ($pendingLogic !== null) {
                $leaf['logic'] = $pendingLogic;
            }
            $leaf['prefix'] = $pendingPrefix . $leaf['prefix'];
            $pendingPrefix = '';
            $pendingLogic = null;
            $out[] = $leaf;
        }
        if (!$out) {
            return '';
        }

        // 3. last safety net: brackets that still do not pair up are dropped
        $depth = 0;
        foreach ($out as $k => $leaf) {
            $prefix = str_replace(' ', '', $leaf['prefix']);
            $suffix = '';
            $depth += strlen($prefix);
            for ($n = substr_count($leaf['suffix'], ')'); $n > 0; $n--) {
                if ($depth > 0) {
                    $depth--;
                    $suffix .= ')';
                }
            }
            $out[$k]['prefix'] = $prefix;
            $out[$k]['suffix'] = $suffix;
        }
        for ($k = count($out) - 1; $k >= 0 && $depth > 0; $k--) {
            $drop = min($depth, strlen($out[$k]['prefix']));
            $out[$k]['prefix'] = substr($out[$k]['prefix'], 0, strlen($out[$k]['prefix']) - $drop);
            $depth -= $drop;
        }

        $parts = [];
        foreach ($out as $k => $leaf) {
            $parts[] = ($k > 0 ? $leaf['logic'] . ' ' : '') . $leaf['prefix'] . $leaf['sql'] . $leaf['suffix'];
        }
        return 'WHERE ' . implode("\n", $parts);
    }

    /** The SQL of one condition of the conditions array, or null when it is to be skipped (no operator, no value, no field, invalid). */
    private function conditionSql(array $cond): ?string
    {
        $operator = $cond['operator'] ?? '';
        if (empty($operator)) {
            return null;
        }

        $value = $this->substituteParameter($cond['value'] ?? '');
        $value2 = $this->substituteParameter($cond['value2'] ?? '');

        // Skip empty values (except for empty/notempty/today/thisweek/thismonth/yes/no operators)
        $noValueOperators = ['empty', 'notempty', 'today', 'thisweek', 'thismonth', 'yes', 'no'];
        if ($value === '' && !in_array($operator, $noValueOperators)) {
            return null;
        }

        $tableName = trim($cond['table'] ?? '');
        $fieldName = trim($cond['field'] ?? '');
        if (empty($fieldName)) {
            return null;
        }

        $qualifiedName = '';
        if (!empty($tableName)) {
            $qualifiedName = $this->quoteIdentifier($tableName) . '.';
        }
        $qualifiedName .= $this->quoteIdentifier($fieldName);

        // Get type category from condition or default to text
        $typeCategory = $cond['typeCategory'] ?? 'text';
        if (!$this->valuesAreValid($qualifiedName, $operator, $value, $value2, $typeCategory)) {
            return null;
        }

        $conditionSql = $this->buildCondition($qualifiedName, $operator, $value, $value2, $typeCategory);
        return empty($conditionSql) ? null : $conditionSql;
    }

    /**
     * Build WHERE clause from legacy field-based filters
     *
     * @return string
     */
    private function buildWhereFromFields(): string
    {
        $fields = $this->definition['fields'] ?? [];
        $conditions = [];

        foreach ($fields as $field) {
            $filter = $field['filter'] ?? null;
            if (empty($filter)) {
                continue;
            }

            $operator = $filter['operator'] ?? '';
            $value = $filter['value'] ?? '';
            $value2 = $filter['value2'] ?? '';

            if (empty($operator)) {
                continue;
            }

            // Substitute parameters
            $value = $this->substituteParameter($value);
            $value2 = $this->substituteParameter($value2);

            // Skip if parameter is empty and not set
            if ($value === '' && !in_array($operator, ['empty', 'notempty'])) {
                continue;
            }

            $tableName = trim($field['table'] ?? '');
            $fieldName = trim($field['field'] ?? '');

            // Build qualified field name
            $qualifiedName = '';
            if (!empty($tableName)) {
                $qualifiedName = $this->quoteIdentifier($tableName) . '.';
            }
            $qualifiedName .= $this->quoteIdentifier($fieldName);

            // Get field type category for proper quoting
            $dataType = $field['dataType'] ?? 0;
            $typeCategory = SchemaHelper::categorizeType((int)$dataType);

            if (!$this->valuesAreValid($qualifiedName, $operator, $value, $value2, $typeCategory)) {
                continue;
            }

            // Build condition with brackets and logic
            $condition = $this->buildCondition($qualifiedName, $operator, $value, $value2, $typeCategory);
            if (!empty($condition)) {
                // Add brackets from filter
                $prefix = $this->sanitizeBrackets($filter['prefix'] ?? '');
                $suffix = $this->sanitizeBrackets($filter['suffix'] ?? '');
                $condition = $prefix . $condition . $suffix;

                // Add logic for conditions after first
                if (!empty($conditions)) {
                    $logic = strtoupper($filter['logic'] ?? 'AND');
                    if (!in_array($logic, ['AND', 'OR'])) {
                        $logic = 'AND';
                    }
                    $condition = $logic . ' ' . $condition;
                }

                $conditions[] = $condition;
            }
        }

        if (empty($conditions)) {
            return '';
        }

        return 'WHERE ' . implode("\n", $conditions);
    }

    /**
     * Does a condition carry values that fit its type? A number that is not a number or a date that does not parse used to become
     * `0` or `NULL` in silence, so the report ran and returned the wrong rows. Now the condition is skipped and the error is reported.
     * `between` without a second value is not an error: buildCondition() turns it into `>=`.
     */
    private function valuesAreValid(string $field, string $operator, string $value, string $value2, string $typeCategory): bool
    {
        $noValue = ['empty', 'notempty', 'today', 'thisweek', 'thismonth', 'yes', 'no'];
        if (in_array($operator, $noValue, true) || in_array($operator, ['contains', 'starts', 'ends'], true)) {
            return true;
        }
        $values = ($operator === 'between' && $value2 !== '') ? [$value, $value2] : [$value];
        foreach ($values as $v) {
            if ($typeCategory === 'number' && !is_numeric(str_replace(',', '.', $v))) {
                $this->errors[] = "De waarde '" . $v . "' bij " . $field . ' is geen getal; de voorwaarde is overgeslagen.';
                return false;
            }
            if ($typeCategory === 'date' && SQL::postDateStr($v) === 'NULL') {
                $this->errors[] = "De waarde '" . $v . "' bij " . $field . ' is geen datum; de voorwaarde is overgeslagen.';
                return false;
            }
        }
        return true;
    }

    /**
     * Build a single WHERE condition
     *
     * @param string $field Qualified field name
     * @param string $operator Operator
     * @param string $value First value
     * @param string $value2 Second value (for BETWEEN)
     * @param string $typeCategory Type category (text, number, date, boolean)
     * @return string
     */
    private function buildCondition(string $field, string $operator, string $value, string $value2, string $typeCategory): string
    {
        switch ($operator) {
            case '=':
            case '<>':
            case '<':
            case '>':
            case '<=':
            case '>=':
                return $field . ' ' . $operator . ' ' . $this->quoteValue($value, $typeCategory);

            case 'contains':
                return $field . ' LIKE ' . $this->quoteValue('%' . $value . '%', 'text');

            case 'starts':
                return $field . ' LIKE ' . $this->quoteValue($value . '%', 'text');

            case 'ends':
                return $field . ' LIKE ' . $this->quoteValue('%' . $value, 'text');

            // Only a text column can hold '': comparing a number, date or yes/no column with '' is a data type mismatch in Access
            case 'empty':
                return $typeCategory === 'text' ? '(' . $field . ' IS NULL OR ' . $field . ' = \'\')' : $field . ' IS NULL';

            case 'notempty':
                return $typeCategory === 'text' ? '(' . $field . ' IS NOT NULL AND ' . $field . ' <> \'\')' : $field . ' IS NOT NULL';

            case 'between':
                if ($value2 === '') {
                    return $field . ' >= ' . $this->quoteValue($value, $typeCategory);
                }
                return $field . ' BETWEEN ' . $this->quoteValue($value, $typeCategory) .
                       ' AND ' . $this->quoteValue($value2, $typeCategory);

            case 'before':
                return $field . ' < ' . $this->quoteValue($value, $typeCategory);

            case 'after':
                return $field . ' > ' . $this->quoteValue($value, $typeCategory);

            // A date literal holds no time, so "until 23:59:59" collapsed to the day itself and the range was empty for today. Half-open
            // ranges (>= start AND < the day after the end) include the whole last day, and the brackets keep AND/OR next to it correct.
            case 'today':
                return '(' . $field . ' >= ' . $this->quoteValue(date('Y-m-d'), 'date') .
                       ' AND ' . $field . ' < ' . $this->quoteValue(date('Y-m-d', strtotime('tomorrow')), 'date') . ')';

            case 'thisweek':
                return '(' . $field . ' >= ' . $this->quoteValue(date('Y-m-d', strtotime('monday this week')), 'date') .
                       ' AND ' . $field . ' < ' . $this->quoteValue(date('Y-m-d', strtotime('monday next week')), 'date') . ')';

            case 'thismonth':
                return '(' . $field . ' >= ' . $this->quoteValue(date('Y-m-01'), 'date') .
                       ' AND ' . $field . ' < ' . $this->quoteValue(date('Y-m-01', strtotime('first day of next month')), 'date') . ')';

            case 'yes':
                return $field . ' = 1';

            case 'no':
                return $field . ' = 0';

            default:
                return '';
        }
    }

    /**
     * Build the ORDER BY clause
     *
     * @return string
     */
    public function buildOrderBy(): string
    {
        $sorting = $this->definition['sorting'] ?? [];

        if (empty($sorting)) {
            return '';
        }

        $orderParts = [];
        foreach ($sorting as $sort) {
            $tableName = trim($sort['table'] ?? '');
            $field = trim($sort['field'] ?? '');
            $direction = strtoupper($sort['direction'] ?? 'ASC');

            if (empty($field)) {
                continue;
            }

            if (!in_array($direction, ['ASC', 'DESC'])) {
                $direction = 'ASC';
            }

            // Build qualified field name
            $qualifiedName = '';
            if (!empty($tableName)) {
                $qualifiedName = $this->quoteIdentifier($tableName) . '.';
            }
            $qualifiedName .= $this->quoteIdentifier($field);

            $orderParts[] = $qualifiedName . ' ' . $direction;
        }

        if (empty($orderParts)) {
            return '';
        }

        return 'ORDER BY ' . implode(', ', $orderParts);
    }

    /**
     * Build the GROUP BY clause
     * Automatically includes fields from conditions to prevent MS Access errors
     *
     * @return string
     */
    public function buildGroupBy(): string
    {
        $grouping = $this->definition['grouping'] ?? [];

        if (empty($grouping)) {
            return '';
        }

        $groupParts = [];
        $groupedFields = []; // Track which fields are already grouped (lowercase key)

        foreach ($grouping as $group) {
            $tableName = is_string($group) ? '' : trim($group['table'] ?? '');
            $field = is_string($group) ? trim($group) : trim($group['field'] ?? '');

            if (empty($field)) {
                continue;
            }

            // Build qualified field name
            $qualifiedName = '';
            if (!empty($tableName)) {
                $qualifiedName = $this->quoteIdentifier($tableName) . '.';
            }
            $qualifiedName .= $this->quoteIdentifier($field);

            $groupParts[] = $qualifiedName;
            $groupedFields[strtolower($tableName . '.' . $field)] = true;
        }

        // Auto-include fields from conditions that aren't already grouped
        $conditions = $this->definition['conditions'] ?? [];
        foreach ($conditions as $cond) {
            $tableName = trim($cond['table'] ?? '');
            $fieldName = trim($cond['field'] ?? '');

            if (empty($fieldName)) {
                continue;
            }

            $key = strtolower($tableName . '.' . $fieldName);
            if (!isset($groupedFields[$key])) {
                $qualifiedName = '';
                if (!empty($tableName)) {
                    $qualifiedName = $this->quoteIdentifier($tableName) . '.';
                }
                $qualifiedName .= $this->quoteIdentifier($fieldName);

                $groupParts[] = $qualifiedName;
                $groupedFields[$key] = true;
            }
        }

        // Auto-include visible fields from SELECT that aren't already grouped
        $fields = $this->definition['fields'] ?? [];
        foreach ($fields as $field) {
            if (!($field['visible'] ?? true)) {
                continue;
            }

            // An expression field: an aggregate (COUNT(*), SUM(..)) is never grouped; any other calculation has to be (Access refuses a
            // SELECT column that is neither aggregated nor grouped)
            if (!empty($field['expression'])) {
                $exprSql = $this->expressionSql(trim($field['field'] ?? ''));
                $parsed = $exprSql === null ? null : SqlProcessor::tryParse('SELECT ' . trim($field['field']));
                if ($exprSql !== null && $parsed !== null && !$parsed->columns[0]->expr->containsAggregate() && !isset($groupedFields['expr:' . strtolower($exprSql)])) {
                    $groupParts[] = $exprSql;
                    $groupedFields['expr:' . strtolower($exprSql)] = true;
                }
                continue;
            }

            $tableName = trim($field['table'] ?? '');
            $fieldName = trim($field['field'] ?? '');

            if (empty($fieldName)) {
                continue;
            }

            $key = strtolower($tableName . '.' . $fieldName);
            if (!isset($groupedFields[$key])) {
                $qualifiedName = '';
                if (!empty($tableName)) {
                    $qualifiedName = $this->quoteIdentifier($tableName) . '.';
                }
                $qualifiedName .= $this->quoteIdentifier($fieldName);

                $groupParts[] = $qualifiedName;
                $groupedFields[$key] = true;
            }
        }

        if (empty($groupParts)) {
            return '';
        }

        return 'GROUP BY ' . implode(', ', $groupParts);
    }

    /**
     * Put `TOP n` into a SELECT in the place Access wants it: after DISTINCT / DISTINCTROW (`SELECT DISTINCT TOP 5 a`), not before
     * (`SELECT TOP 5 DISTINCT a` is a syntax error). A query that already has a TOP is left alone.
     */
    public static function addTop(string $sql, int $limit): string
    {
        if ($limit < 1 || preg_match('/\bTOP\s+\d+\b/i', $sql)) {
            return $sql;
        }
        return preg_replace('/^(\s*SELECT\s+(?:DISTINCTROW\s+|DISTINCT\s+)?)/i', '$1TOP ' . $limit . ' ', $sql, 1);
    }

    /**
     * Limit the rows of a raw SQL query in the syntax of the database it runs on. Access and SQL Server get `TOP n` in the SELECT
     * (a query that starts with WITH is left as it is: there is no general place for TOP); every other database (PostgreSQL, SQLite,
     * MySQL) gets the query wrapped in `SELECT * FROM (...) LIMIT n`, which works for a WITH query too. Before 1.59.190 every
     * connection got TOP, which PostgreSQL rejects. A closing semicolon is removed first: it may not stand inside the parentheses.
     */
    public static function limitRawSql(string $sql, int $limit, string $dialect): string
    {
        $sql = self::withoutClosingSemicolon($sql);
        if ($limit < 1) {
            return $sql;
        }
        if (\Cma\Sql\SqlDialect::usesTop($dialect)) {
            return preg_match('/^\s*WITH\b/i', $sql) ? $sql : self::addTop($sql, $limit);
        }
        return "SELECT * FROM (\n" . $sql . "\n) AS rapport_beperkt LIMIT " . $limit;
    }

    /** The raw SQL without a closing semicolon (and the white space around it): COUNT and LIMIT put the query inside parentheses. */
    public static function withoutClosingSemicolon(string $sql): string
    {
        return (string) preg_replace('/[\s;]+$/', '', trim($sql));
    }

    /**
     * May this raw SQL be run by the report designer? Null when it may, else the reason. Only a single SELECT, also one that starts with
     * WITH (common table expressions, PostgreSQL / SQL Server / SQLite): no statements that change data or structure (also not inside
     * a WITH), no `SELECT ... INTO` (creates a table in Access) and no second statement after a semicolon.
     */
    public static function rawSqlError(string $sql): ?string
    {
        $trimmed = trim($sql);
        if ($trimmed === '') {
            return 'SQL-query is verplicht';
        }
        if (!preg_match('/^(SELECT|WITH)\b/i', $trimmed)) {
            return 'Alleen SELECT-queries zijn toegestaan';
        }
        // Text values and [bracketed names] are data, not commands: `WHERE Status = 'update'` and a column called [Update] are fine
        $scan = preg_replace("/'(?:[^']|'')*'/", "''", $trimmed);
        $scan = preg_replace('/\[[^\]]*\]/', '[]', (string) $scan);
        foreach (['INSERT', 'UPDATE', 'DELETE', 'DROP', 'TRUNCATE', 'ALTER', 'CREATE', 'EXEC', 'EXECUTE', 'GRANT', 'REVOKE', 'INTO'] as $keyword) {
            if (preg_match('/\b' . $keyword . '\b/i', (string) $scan)) {
                return "Query bevat niet-toegestaan keyword: $keyword";
            }
        }
        if (preg_match('/;\s*\S/', (string) $scan)) {
            return 'Er mag maar één query tegelijk worden uitgevoerd';
        }
        return null;
    }

    /**
     * Build the complete SQL query
     *
     * @param int|null $limit Optional row limit (overrides topN from definition for preview)
     * @return string
     */
    public function toSql(?int $limit = null): string
    {
        // If SQL mode, return the raw SQL directly
        if (($this->definition['mode'] ?? '') === 'sql' && !empty($this->definition['rawSql'])) {
            $sql = $this->definition['rawSql'];

            // The raw SQL comes from the browser. Preview, count and export all run what this returns, so the check lives here: anything
            // but a single SELECT is reported as an error and no SQL is returned (callers refuse to run an empty query or one with errors).
            $rawError = is_string($sql) ? self::rawSqlError($sql) : 'SQL-query is verplicht';
            if ($rawError !== null) {
                $this->errors[] = $rawError;
                return '';
            }

            // Limit in the syntax of the connection (TOP for Access / SQL Server, LIMIT for the rest); without a closing semicolon,
            // because the count query puts this SQL inside parentheses
            return self::limitRawSql($sql, (int) ($limit ?? 0), \Cma\Sql\SqlDialect::forConnection($this->connection));
        }

        $parts = [];

        $select = $this->buildSelect();

        // Determine effective limit: explicit $limit parameter takes precedence, else use topN from definition
        $effectiveLimit = $limit ?? ($this->definition['topN'] ?? null);

        if ($effectiveLimit !== null && $effectiveLimit > 0) {
            // Insert TOP after DISTINCT if present, otherwise after SELECT
            // MS Access requires: SELECT DISTINCT TOP N field1, field2 FROM ...
            if (preg_match('/^SELECT DISTINCT\s+/i', $select)) {
                $select = preg_replace('/^SELECT DISTINCT\s+/i', 'SELECT DISTINCT TOP ' . $effectiveLimit . ' ', $select);
            } else {
                $select = preg_replace('/^SELECT\s+/i', 'SELECT TOP ' . $effectiveLimit . ' ', $select);
            }
        }
        $parts[] = $select;

        $from = $this->buildFrom();
        if (!empty($from)) {
            $parts[] = $from;
        }

        $where = $this->buildWhere();
        if (!empty($where)) {
            $parts[] = $where;
        }

        $groupBy = $this->buildGroupBy();
        if (!empty($groupBy)) {
            $parts[] = $groupBy;
        }

        $orderBy = $this->buildOrderBy();
        if (!empty($orderBy)) {
            $parts[] = $orderBy;
        }

        return $this->forTargetDialect(implode("\n", $parts));
    }

    /**
     * The builder writes Access SQL (the platform default). For a connection to another database (SQL Server, SQLite, PostgreSQL) the
     * SQL processor reads that text and writes it out again in the syntax of that database: names, TOP / LIMIT, dates, nested join
     * parentheses. Not translatable (it cannot be parsed): the Access text stays and the error is reported.
     */
    private function forTargetDialect(string $sql): string
    {
        $dialect = \Cma\Sql\SqlDialect::forConnection($this->connection);
        if ($dialect === \Cma\Sql\SqlDialect::ACCESS || $sql === '') {
            return $sql;
        }
        try {
            [$out, $warnings] = SqlProcessor::renderWithWarnings(SqlProcessor::parse($sql), $dialect);
            foreach ($warnings as $w) {
                $this->errors[] = $w;
            }
            return $out;
        } catch (\Cma\Sql\SqlParseException $e) {
            $this->errors[] = 'De SQL kon niet voor ' . $dialect . ' worden omgezet: ' . $e->getMessage();
            return $sql;
        }
    }

    /**
     * Execute query and return preview data
     *
     * @param int $limit Maximum rows to return (0 = no limit)
     * @return array ['success' => bool, 'data' => array, 'columns' => array, 'error' => string|null]
     */
    public function executePreview(int $limit = 0): array
    {
        if ($this->connection === null) {
            return [
                'success' => false,
                'data' => [],
                'columns' => [],
                'error' => 'No database connection'
            ];
        }

        try {
            // Generate SQL without TOP - let lib-table handle virtualization
            $sql = $this->toSql();

            if (empty($sql) || !empty($this->errors)) {
                return [
                    'success' => false,
                    'data' => [],
                    'columns' => [],
                    'error' => implode(', ', $this->errors)
                ];
            }

            // Get PDO connection
            $pdo = $this->connection;
            if (is_string($pdo)) {
                $pdo = Database::getConnection($pdo);
            }

            $stmt = $pdo->query($sql);
            $data = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'odbc') {
                foreach ($data as &$row) {
                    $row = array_map(static fn($v) => is_string($v) ? Database::fromOdbc($v) : $v, $row);
                }
                unset($row);
            }

            // Get column info from first row or query metadata
            $columns = [];
            if (!empty($data)) {
                $columns = array_keys($data[0]);
            }

            return [
                'success' => true,
                'data' => $data,
                'columns' => $columns,
                'sql' => $sql,
                'rowCount' => count($data),
                'error' => null
            ];

        } catch (\Exception $e) {
            return [
                'success' => false,
                'data' => [],
                'columns' => [],
                'sql' => $this->toSql($limit),
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Execute a count query to get the total number of rows
     *
     * @return array ['success' => bool, 'count' => int, 'error' => string|null]
     */
    public function executeCount(): array
    {
        if ($this->connection === null) {
            return [
                'success' => false,
                'count' => 0,
                'error' => 'No database connection'
            ];
        }

        try {
            // Generate the base SQL and wrap it in a COUNT query
            $sql = $this->toSql();

            if (empty($sql) || !empty($this->errors)) {
                return [
                    'success' => false,
                    'count' => 0,
                    'error' => implode(', ', $this->errors)
                ];
            }

            // Wrap query in COUNT
            $countSql = "SELECT COUNT(*) as cnt FROM ({$sql}) AS count_query";

            // Get PDO connection
            $pdo = $this->connection;
            if (is_string($pdo)) {
                $pdo = Database::getConnection($pdo);
            }

            $stmt = $pdo->query($countSql);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            $count = (int)($row['cnt'] ?? 0);

            return [
                'success' => true,
                'count' => $count,
                'error' => null
            ];

        } catch (\Exception $e) {
            return [
                'success' => false,
                'count' => 0,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Get any errors encountered during building
     *
     * @return array
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Quote a database identifier (table/column name)
     *
     * @param string $identifier
     * @return string
     */
    private function quoteIdentifier(string $identifier): string
    {
        // Remove any existing brackets
        $cleaned = str_replace(['[', ']'], '', $identifier);

        // Handle qualified names (table.column)
        if (strpos($cleaned, '.') !== false) {
            $parts = explode('.', $cleaned);
            return '[' . implode('].[', $parts) . ']';
        }

        return '[' . $cleaned . ']';
    }

    /**
     * Quote a column alias. Unlike quoteIdentifier() a dot is not a table separator here: `a.b` becomes `[a_b]`, because
     * `AS [a].[b]` is not valid SQL. Brackets and control characters are removed.
     */
    private function quoteAlias(string $alias): string
    {
        $clean = trim(preg_replace('/[\[\]\x00-\x1f]/', '', str_replace('.', '_', $alias)) ?? '');
        return '[' . ($clean === '' ? 'veld' : $clean) . ']';
    }

    /**
     * Brackets around a condition: only parentheses (and spaces) are allowed. The text comes from the browser and
     * ends up in the WHERE clause as it is, so anything else would be SQL typed by the user.
     */
    private function sanitizeBrackets($value): string
    {
        $value = is_string($value) ? $value : '';
        if (preg_match('/^[\s()]*$/', $value)) {
            return $value;
        }
        $this->errors[] = 'Ongeldige haakjes bij een voorwaarde: alleen ( en ) zijn toegestaan.';
        return '';
    }

    /**
     * Quote a value based on type category
     *
     * @param string $value
     * @param string $typeCategory
     * @return string
     */
    private function quoteValue(string $value, string $typeCategory): string
    {
        switch ($typeCategory) {
            case 'number':
                // Validate and return numeric value
                if (is_numeric($value)) {
                    return str_replace(',', '.', $value);
                }
                return '0';

            case 'boolean':
                return ($value === '1' || strtolower($value) === 'true' || strtolower($value) === 'yes') ? '1' : '0';

            case 'date':
                // Use SQL helper for proper date formatting
                return SQL::postDateStr($value);

            case 'text':
            default:
                // Escape string value
                return SQL::postString($value);
        }
    }

    /**
     * Substitute parameter reference with actual value
     *
     * @param string $value Value that may contain parameter reference (@param)
     * @return string
     */
    private function substituteParameter(string $value): string
    {
        // Check if value is a parameter reference
        if (strpos($value, '@') === 0) {
            $paramName = substr($value, 1);
            if (isset($this->parameters[$paramName])) {
                return (string)$this->parameters[$paramName];
            }
            // Also check with @ prefix
            if (isset($this->parameters[$value])) {
                return (string)$this->parameters[$value];
            }
            return '';
        }

        return $value;
    }

    /**
     * Sanitize a JOIN condition to prevent SQL injection
     * Only allows basic comparison operators and identifiers
     *
     * @param string $condition
     * @return string
     */
    private function sanitizeJoinCondition(string $condition): string
    {
        // Parse and rebuild the condition to ensure safety
        // Allow: identifiers, =, AND, OR, parentheses
        // Pattern matches: table.column = table.column patterns

        // First validate that it only contains safe characters
        if (!preg_match('/^[\w\.\[\]\s=<>]+(?:\s+(?:AND|OR)\s+[\w\.\[\]\s=<>]+)*$/i', $condition)) {
            $this->errors[] = 'Invalid join condition: ' . $condition;
            return '1=0'; // Safe fallback
        }

        return $condition;
    }

    /**
     * Get available filter operators for a type category
     *
     * @param string $typeCategory
     * @return array
     */
    public static function getOperatorsForType(string $typeCategory): array
    {
        $operators = [
            'text' => [
                ['value' => '=', 'label' => 'is gelijk aan'],
                ['value' => '<>', 'label' => 'is niet gelijk aan'],
                ['value' => 'contains', 'label' => 'bevat'],
                ['value' => 'starts', 'label' => 'begint met'],
                ['value' => 'ends', 'label' => 'eindigt met'],
                ['value' => 'empty', 'label' => 'is leeg'],
                ['value' => 'notempty', 'label' => 'is niet leeg']
            ],
            'number' => [
                ['value' => '=', 'label' => 'is gelijk aan'],
                ['value' => '<>', 'label' => 'is niet gelijk aan'],
                ['value' => '<', 'label' => 'kleiner dan'],
                ['value' => '>', 'label' => 'groter dan'],
                ['value' => '<=', 'label' => 'kleiner of gelijk aan'],
                ['value' => '>=', 'label' => 'groter of gelijk aan'],
                ['value' => 'between', 'label' => 'tussen']
            ],
            'date' => [
                ['value' => '=', 'label' => 'is gelijk aan'],
                ['value' => '<>', 'label' => 'is niet gelijk aan'],
                ['value' => 'before', 'label' => 'voor'],
                ['value' => 'after', 'label' => 'na'],
                ['value' => '<=', 'label' => 'op of voor'],
                ['value' => '>=', 'label' => 'op of na'],
                ['value' => 'between', 'label' => 'tussen'],
                ['value' => 'today', 'label' => 'vandaag'],
                ['value' => 'thisweek', 'label' => 'deze week'],
                ['value' => 'thismonth', 'label' => 'deze maand']
            ],
            'boolean' => [
                ['value' => 'yes', 'label' => 'ja'],
                ['value' => 'no', 'label' => 'nee'],
                ['value' => 'empty', 'label' => 'is leeg'],
                ['value' => 'notempty', 'label' => 'is niet leeg']
            ]
        ];

        return $operators[$typeCategory] ?? $operators['text'];
    }
}
