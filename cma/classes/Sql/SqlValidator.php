<?php
/**
 * Validates a SELECT statement before it is run: does it read, do its names and aliases hold together, will the database accept its
 * structure, and what does the target dialect change about it.
 *
 *   $r = SqlProcessor::validate($sql, 'access');           // no database needed
 *   $r = SqlProcessor::validate($sql, 'sqlite', $pdo);     // also asks the database to prepare the rendered statement
 *   $r['valid'], $r['errors'], $r['warnings'], $r['tables'], $r['sql']
 *
 * Every issue is ['code' => ..., 'message' => ..., 'position' => int|null]. Errors make the statement invalid, warnings do not.
 * The checks are the ones the databases refuse (or silently get wrong): unknown table qualifiers, the same table twice without an
 * alias, an aggregate in WHERE, a column that is neither grouped nor aggregated (Access, SQL Server, PostgreSQL refuse it; SQLite
 * accepts it, so there it is a warning), UNION parts with a different number of columns, ORDER BY a column number that does not exist.
 *
 * @package Cma\Sql
 */

declare(strict_types=1);

namespace Cma\Sql;

final class SqlValidator
{
    /** @var array<int, array{code:string,message:string,position:?int,level:string}> */
    private array $issues = [];
    private string $dialect;

    private function __construct(string $dialect)
    {
        $this->dialect = $dialect;
    }

    /**
     * @param string            $dialect    the dialect the statement is checked FOR (what it is rendered in and what it is held to)
     * @param \PDO|string|null  $connection when a PDO connection of that dialect is given, the rendered SQL is also prepared on it
     * @param string|null       $from       the dialect the text is WRITTEN in (default: the same). Access text checked for SQLite:
     *                                      validate($sql, 'sqlite', $pdo, 'access'); "text" is a string in Access, a name in SQLite.
     * @return array{valid:bool, errors:array, warnings:array, tables:string[], sql:?string, dialect:string}
     */
    public static function validate(string $sql, string $dialect = SqlDialect::ACCESS, $connection = null, ?string $from = null): array
    {
        $dialect = SqlDialect::normalize($dialect);
        $v = new self($dialect);
        $source = SqlDialect::normalize($from ?? $dialect);
        $ansi = $source === SqlDialect::SQLITE || $source === SqlDialect::POSTGRES;
        $select = null;
        try {
            $select = SqlSelectParser::parseStatement($sql, $ansi);
        } catch (SqlParseException $e) {
            $v->add('error', $e->reason, $e->getMessage(), $e->position);
        }

        $rendered = null;
        if ($select !== null) {
            if ($select instanceof SqlSelect) {
                $v->checkSelect($select, []);
            } else {
                $v->checkWrite($select);
            }
            $r = new SqlRenderer($dialect);
            try {
                $rendered = $r->render($select);
            } catch (SqlParseException $e) {
                $v->add('error', 'dialect', $e->getMessage(), null);
            }
            foreach ($r->warnings() as $w) {
                $v->add('warning', 'dialect', $w, null);
            }
            if ($connection instanceof \PDO && $v->errorCount() === 0 && $rendered !== null) {
                try {
                    $connection->prepare($rendered);
                } catch (\Throwable $e) {
                    $v->add('error', 'database', $e->getMessage(), null);
                }
            }
        }

        $errors = array_values(array_filter($v->issues, fn($i) => $i['level'] === 'error'));
        $warnings = array_values(array_filter($v->issues, fn($i) => $i['level'] === 'warning'));
        $clean = fn(array $list) => array_map(fn($i) => ['code' => $i['code'], 'message' => $i['message'], 'position' => $i['position']], $list);
        return [
            'valid' => $errors === [],
            'errors' => $clean($errors),
            'warnings' => $clean($warnings),
            'tables' => $select instanceof SqlSelect ? $select->tableNames() : ($select ? array_map(fn($t) => $t->name, $select->tables()) : []),
            'sql' => $rendered,
            'dialect' => $dialect,
        ];
    }

    /**
     * The tables and columns a statement refers to, for building a stub schema (every column text): [table => [column, ...]].
     * A column without a table goes to the base table. Used to check a rendered statement against a database that has just these tables.
     *
     * @return array<string, string[]>
     */
    public static function inferSchema(SqlSelect $s): array
    {
        $schema = [];
        self::collectSchema($s, $schema);
        return $schema;
    }

    private static function collectSchema(SqlSelect $s, array &$schema): void
    {
        $byAlias = [];
        $base = null;
        foreach ($s->tables() as $t) {
            if ($t->subquery !== null) {
                self::collectSchema($t->subquery, $schema);
                continue;
            }
            $schema[$t->name] = $schema[$t->name] ?? [];
            $byAlias[strtolower($t->alias ?? $t->name)] = $t->name;
            $byAlias[strtolower($t->name)] = $t->name;
            $base = $base ?? $t->name;
        }
        $aliases = [];
        foreach ($s->columns as $c) {
            if ($c->alias !== null) {
                $aliases[strtolower($c->alias)] = true;
            }
        }
        $visit = function (SqlExpr $e) use (&$visit, &$schema, $byAlias, $base, $aliases): void {
            if ($e->type === SqlExpr::COLUMN && $e->name !== '*') {
                $table = $e->table !== null && $e->table !== '' ? ($byAlias[strtolower($e->table)] ?? null) : $base;
                if ($e->table === null && isset($aliases[strtolower((string) $e->name)])) {
                    return; // refers to a select alias
                }
                if ($table !== null && !in_array(strtolower((string) $e->name), array_map('strtolower', $schema[$table] ?? []), true)) { // names are case-insensitive
                    $schema[$table][] = $e->name;
                }
            }
            foreach (self::subselects($e) as $sub) {
                self::collectSchema($sub, $schema);
            }
        };
        foreach (self::expressions($s) as $e) {
            $e->walk($visit);
        }
        foreach ($s->unions as [, $u]) {
            self::collectSchema($u, $schema);
        }
    }

    // ---------- checks ----------

    private function add(string $level, string $code, string $message, ?int $position): void
    {
        $this->issues[] = ['level' => $level, 'code' => $code, 'message' => $message, 'position' => $position];
    }

    private function errorCount(): int
    {
        return count(array_filter($this->issues, fn($i) => $i['level'] === 'error'));
    }

    /** @param string[] $outer table names/aliases visible from the statement around this one (correlated subqueries) */
    private function checkSelect(SqlSelect $s, array $outer): void
    {
        // names in scope
        $scope = $outer;
        $seen = [];
        foreach ($s->tables() as $t) {
            $key = strtolower($t->alias ?? $t->name);
            if ($t->subquery === null && $t->name === '') {
                continue;
            }
            if (isset($seen[$key])) {
                $this->add('error', 'duplicate_table', "Tabel '" . ($t->alias ?? $t->name) . "' staat twee keer in de FROM; geef een van de twee een alias.", null);
            }
            $seen[$key] = true;
            $scope[] = $key;
            if ($t->alias !== null) {
                $scope[] = strtolower($t->name);
            }
            if ($t->subquery !== null) {
                $this->checkSelect($t->subquery, $outer);
            }
        }
        $this->checkJoinGroups($s);

        // every expression: qualifiers, subqueries
        foreach (self::expressions($s) as $e) {
            $e->walk(function (SqlExpr $x) use ($scope) {
                if ($x->type === SqlExpr::COLUMN && $x->table !== null && $x->table !== '' && !in_array(strtolower($x->table), $scope, true)) {
                    $this->add('error', 'unknown_table', "Onbekende tabel of alias '" . $x->table . "' bij kolom '" . $x->name . "'.", null);
                }
            });
            foreach (self::allSubselects($e) as $sub) {
                $this->checkSelect($sub, $scope);
            }
        }

        // aggregate in WHERE
        if ($s->where !== null && $s->where->containsAggregate()) {
            $this->add('error', 'aggregate_in_where', 'Een aggregaatfunctie (COUNT, SUM, ...) hoort in HAVING, niet in WHERE.', null);
        }
        foreach ($s->joins as $j) {
            if ($j->on !== null && $j->on->containsAggregate()) {
                $this->add('error', 'aggregate_in_on', 'Een aggregaatfunctie kan niet in een ON-voorwaarde.', null);
            }
        }

        $this->checkGrouping($s);
        $nullChecks = self::expressions($s);
        $this->checkNullComparisons($nullChecks);

        // HAVING without grouping or an aggregate
        if ($s->having !== null && !$s->groupBy && !$s->having->containsAggregate()) {
            $this->add('warning', 'having_without_group', 'HAVING zonder GROUP BY en zonder aggregaat: dat is een WHERE.', null);
        }

        // ORDER BY a column number
        foreach ($s->orderBy as [$e]) {
            if ($e->type === SqlExpr::NUMBER && ctype_digit((string) $e->value) && $s->columns && !$s->star) {
                $n = (int) $e->value;
                if ($n < 1 || $n > count($s->columns)) {
                    $this->add('error', 'order_by_position', 'ORDER BY ' . $n . ' bestaat niet: de query heeft ' . count($s->columns) . ' kolommen.', null);
                }
            }
        }

        // TOP together with LIMIT
        if ($s->top !== null && $s->limit !== null) {
            $this->add('warning', 'top_and_limit', 'TOP en LIMIT samen: de kleinste telt niet, alleen TOP wordt gebruikt.', null);
        }
        if ($s->from === null && $s->columns) {
            foreach ($s->columns as $c) {
                $refs = [];
                $c->expr->walk(function (SqlExpr $x) use (&$refs) {
                    if ($x->type === SqlExpr::COLUMN) {
                        $refs[] = $x->name;
                    }
                });
                if ($refs) {
                    $this->add('error', 'columns_without_from', "Kolom '" . $refs[0] . "' zonder FROM.", null);
                    break;
                }
            }
        }

        // UNION: the same number of columns in every part
        if ($s->unions && !$s->star) {
            foreach ($s->unions as [, $u]) {
                if (!$u->star && count($u->columns) !== count($s->columns)) {
                    $this->add('error', 'union_columns', 'UNION met een verschillend aantal kolommen (' . count($s->columns) . ' en ' . count($u->columns) . ').', null);
                }
                $this->checkSelect($u, $outer);
            }
        } else {
            foreach ($s->unions as [, $u]) {
                $this->checkSelect($u, $outer);
            }
        }
    }

    /**
     * UPDATE and DELETE: the same name checks, plus what makes them dangerous: no WHERE (every row), a WHERE that is always true, a
     * comparison with NULL (never true), the same column assigned twice.
     *
     * @param SqlUpdate|SqlDelete $w
     */
    private function checkWrite($w): void
    {
        $scope = [];
        $seen = [];
        foreach ($w->tables() as $t) {
            $key = strtolower($t->alias ?? $t->name);
            if (isset($seen[$key])) {
                $this->add('error', 'duplicate_table', "Tabel '" . ($t->alias ?? $t->name) . "' staat twee keer in de opdracht; geef een van de twee een alias.", null);
            }
            $seen[$key] = true;
            $scope[] = $key;
            if ($t->alias !== null) {
                $scope[] = strtolower($t->name);
            }
        }
        $exprs = [];
        foreach ($w->joins as $j) {
            if ($j->on !== null) {
                $exprs[] = $j->on;
            }
        }
        if ($w->where !== null) {
            $exprs[] = $w->where;
        }
        if ($w instanceof SqlUpdate) {
            $targets = [];
            foreach ($w->sets as [$col, $val]) {
                $exprs[] = $col;
                $exprs[] = $val;
                $key = strtolower((string) $col->name);
                if (isset($targets[$key])) {
                    $this->add('error', 'duplicate_assignment', "Kolom '" . $col->name . "' staat twee keer in de SET.", null);
                }
                $targets[$key] = true;
            }
            if (!$w->sets) {
                $this->add('error', 'syntax', 'UPDATE zonder SET.', null);
            }
        }
        foreach ($exprs as $e) {
            $e->walk(function (SqlExpr $x) use ($scope) {
                if ($x->type === SqlExpr::COLUMN && $x->table !== null && $x->table !== '' && !in_array(strtolower($x->table), $scope, true)) {
                    $this->add('error', 'unknown_table', "Onbekende tabel of alias '" . $x->table . "' bij kolom '" . $x->name . "'.", null);
                }
            });
            foreach (self::allSubselects($e) as $sub) {
                $this->checkSelect($sub, $scope);
            }
        }
        $this->checkNullComparisons($exprs);
        $kind = $w instanceof SqlUpdate ? 'UPDATE' : 'DELETE';
        if ($w->where === null) {
            $this->add('warning', 'no_where', $kind . ' zonder WHERE geldt voor elke rij van de tabel.', null);
        } else {
            if ($w->where->containsAggregate()) {
                $this->add('error', 'aggregate_in_where', 'Een aggregaatfunctie hoort niet in de WHERE van een ' . $kind . '.', null);
            }
            if (self::alwaysTrue($w->where)) {
                $this->add('warning', 'where_always_true', 'De WHERE is altijd waar: de ' . $kind . ' geldt voor elke rij van de tabel.', null);
            }
        }
    }

    /** `x = NULL` and `x <> NULL` are never true: it has to be IS NULL / IS NOT NULL. @param SqlExpr[] $exprs */
    private function checkNullComparisons(array $exprs): void
    {
        foreach ($exprs as $e) {
            $e->walk(function (SqlExpr $x) {
                if ($x->type === SqlExpr::BINARY && in_array($x->op, ['=', '<>', '<', '>', '<=', '>='], true)
                    && (($x->left !== null && $x->left->type === SqlExpr::NULL) || ($x->right !== null && $x->right->type === SqlExpr::NULL))) {
                    $this->add('warning', 'null_comparison', 'Een vergelijking met NULL is nooit waar; gebruik IS NULL of IS NOT NULL.', null);
                }
            });
        }
    }

    /** Is this condition true for every row (1 = 1, True, ID = ID, LIKE '%', an OR with such a part, ...)? Conservative: only the plain forms. */
    private static function alwaysTrue(SqlExpr $e): bool
    {
        switch ($e->type) {
            case SqlExpr::BOOL:
                return $e->value === 'true';
            case SqlExpr::NUMBER:
                return (float) $e->value !== 0.0;
            case SqlExpr::PAREN:
                return self::alwaysTrue($e->left);
            case SqlExpr::BINARY:
                if ($e->op === 'AND') {
                    return self::alwaysTrue($e->left) && self::alwaysTrue($e->right);
                }
                if ($e->op === 'OR') {
                    return self::alwaysTrue($e->left) || self::alwaysTrue($e->right);
                }
                if ($e->op === '=') {
                    $l = $e->left;
                    $r = $e->right;
                    if ($l->type === $r->type && in_array($l->type, [SqlExpr::NUMBER, SqlExpr::STRING, SqlExpr::DATE], true)) {
                        return $l->value === $r->value;
                    }
                    return $l->type === SqlExpr::COLUMN && $r->type === SqlExpr::COLUMN && strcasecmp((string) $l->table, (string) $r->table) === 0
                        && strcasecmp((string) $l->name, (string) $r->name) === 0;
                }
                if ($e->op === 'LIKE') {
                    return $e->right->type === SqlExpr::STRING && in_array($e->right->value, ['%', '*'], true);
                }
                return false;
        }
        return false;
    }

    private function checkJoinGroups(SqlSelect $s): void
    {
        $check = function (SqlTable $base, array $joins) use (&$check, $s): void {
            foreach ($joins as $j) {
                if ($j->type !== SqlJoin::CROSS && !$j->comma && $j->on === null) {
                    $this->add('error', 'join_without_on', "JOIN met '" . $j->table->name . "' zonder ON-voorwaarde.", null);
                }
                if ($j->table->group !== null) {
                    $check($j->table->group->base, $j->table->group->joins);
                }
            }
        };
        if ($s->from !== null) {
            $check($s->from, $s->joins);
        }
    }

    /**
     * A column in the SELECT that is neither in GROUP BY nor inside an aggregate: Access, SQL Server and PostgreSQL refuse that (SQLite
     * runs it and returns an arbitrary row's value, so there it is a warning).
     */
    private function checkGrouping(SqlSelect $s): void
    {
        $hasAggregate = false;
        foreach ($s->columns as $c) {
            $hasAggregate = $hasAggregate || $c->expr->containsAggregate();
        }
        if (!$s->groupBy && !$hasAggregate) {
            return;
        }
        $grouped = [];
        $groupedText = [];
        $acc = new SqlRenderer(SqlDialect::ACCESS);
        foreach ($s->groupBy as $g) {
            $groupedText[strtolower($acc->expr($g))] = true;
            if ($g->type === SqlExpr::COLUMN) {
                $grouped[strtolower((string) $g->name)] = true;
                $grouped[strtolower(($g->table ?? '') . '.' . $g->name)] = true;
            }
        }
        $level = $this->dialect === SqlDialect::SQLITE ? 'warning' : 'error';
        foreach ($s->columns as $c) {
            if ($c->expr->containsAggregate() || isset($groupedText[strtolower($acc->expr($c->expr))])) {
                continue;
            }
            $bad = null;
            $this->walkOutsideAggregates($c->expr, function (SqlExpr $x) use (&$bad, $grouped) {
                if ($bad === null && $x->type === SqlExpr::COLUMN && $x->name !== '*'
                    && !isset($grouped[strtolower(($x->table ?? '') . '.' . $x->name)]) && !isset($grouped[strtolower((string) $x->name)])) {
                    $bad = $x;
                }
            });
            if ($bad !== null) {
                $this->add($level, 'not_in_group_by', "Kolom '" . ($bad->table ? $bad->table . '.' : '') . $bad->name . "' staat niet in GROUP BY en zit niet in een aggregaat.", null);
            }
        }
    }

    private function walkOutsideAggregates(SqlExpr $e, callable $fn): void
    {
        if ($e->isAggregate()) {
            return;
        }
        $fn($e);
        foreach ([$e->left, $e->right, $e->low, $e->high, $e->else] as $c) {
            if ($c !== null) {
                $this->walkOutsideAggregates($c, $fn);
            }
        }
        foreach ($e->args as $a) {
            $this->walkOutsideAggregates($a, $fn);
        }
        foreach ($e->whens as [$w, $t]) {
            $this->walkOutsideAggregates($w, $fn);
            $this->walkOutsideAggregates($t, $fn);
        }
    }

    // ---------- helpers ----------

    /** All the expressions of a statement (not of its UNION parts or subqueries). @return SqlExpr[] */
    private static function expressions(SqlSelect $s): array
    {
        $out = [];
        foreach ($s->columns as $c) {
            $out[] = $c->expr;
        }
        $collectJoins = function (array $joins) use (&$collectJoins, &$out): void {
            foreach ($joins as $j) {
                if ($j->on !== null) {
                    $out[] = $j->on;
                }
                if ($j->table->group !== null) {
                    $collectJoins($j->table->group->joins);
                }
            }
        };
        $collectJoins($s->joins);
        foreach ([$s->where, $s->having] as $e) {
            if ($e !== null) {
                $out[] = $e;
            }
        }
        foreach ($s->groupBy as $e) {
            $out[] = $e;
        }
        foreach ($s->orderBy as [$e]) {
            $out[] = $e;
        }
        return $out;
    }

    /** The subselects directly in this expression node (IN (SELECT), EXISTS, scalar subquery). @return SqlSelect[] */
    private static function subselects(SqlExpr $e): array
    {
        return $e->select !== null ? [$e->select] : [];
    }

    /** The subselects anywhere in an expression tree. @return SqlSelect[] */
    private static function allSubselects(SqlExpr $e): array
    {
        $out = [];
        $e->walk(function (SqlExpr $x) use (&$out) {
            if ($x->select !== null) {
                $out[] = $x->select;
            }
        });
        return $out;
    }
}
