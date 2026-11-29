<?php
/**
 * Maps a parsed SELECT (SqlSelect) to the structure the report designer works with: tables, joins, fields, sorting, grouping,
 * DISTINCT, TOP and the conditions of the WHERE clause.
 *
 * Lossless or nothing: the designer builds its SQL again from this structure, so whatever it cannot show must not be dropped silently.
 * A statement with something the designer cannot represent (a derived table, a comma join, table aliases, HAVING, a function or
 * subquery in the WHERE clause, a time in a date, ...) gives null, and the caller keeps the query as SQL (SQL-only mode).
 *
 * @package Cma\Sql
 */

declare(strict_types=1);

namespace Cma\Sql;

final class SqlDesignerMapper
{
    /** @return array<string,mixed>|null null = cannot be shown in the designer without losing something */
    public static function map(SqlSelect $s): ?array
    {
        if ($s->from === null || $s->from->subquery !== null || $s->from->group !== null || $s->having !== null || $s->topPercent || $s->unions) {
            return null;
        }
        foreach ($s->joins as $j) {
            if ($j->table->group !== null) {
                return null; // a join group: the designer joins one table at a time
            }
        }
        // The designer knows tables by their real name, without aliases. A table alias (`FROM users u ... u.id`) is resolved to the real
        // name, which is the same query as long as every table appears once: a self-join (the same table twice) needs its aliases.
        $s = unserialize(serialize($s));
        $byName = [];
        $tables = [];
        foreach ($s->tables() as $t) {
            if ($t->subquery !== null || isset($byName[strtolower($t->name)])) {
                return null;
            }
            $byName[strtolower($t->name)] = true;
            $tables[] = $t->name;
        }
        if (!self::resolveAliases($s)) {
            return null;
        }
        $access = new SqlRenderer(SqlDialect::ACCESS);

        // joins
        $joins = [];
        foreach ($s->joins as $j) {
            if ($j->comma || $j->type === SqlJoin::CROSS || $j->on === null || !self::simpleOn($j->on)) {
                return null;
            }
            $joins[] = ['table' => $j->table->name, 'type' => $j->type, 'on' => $access->expr($j->on)];
        }

        // fields
        $fields = [];
        $expressionAliases = [];
        if (!$s->star) {
            foreach ($s->columns as $c) {
                $e = $c->expr;
                if ($e->type === SqlExpr::COLUMN) {
                    if ($e->name === '*') {
                        return null;
                    }
                    $table = self::tableOf($e, $tables);
                    if ($table === null) {
                        return null;
                    }
                    $fields[] = ['table' => $table, 'field' => $e->name, 'alias' => $c->alias ?? $e->name, 'visible' => true];
                    continue;
                }
                $text = $access->expr($e);
                $alias = $c->alias ?? 'Expr' . crc32($text);
                $expressionAliases[strtolower($alias)] = true;
                $fields[] = ['table' => '', 'field' => $text, 'alias' => $alias, 'expression' => true, 'visible' => true];
            }
        }

        // sorting
        $sorting = [];
        foreach ($s->orderBy as [$e, $dir]) {
            if ($e->type !== SqlExpr::COLUMN || $e->name === '*') {
                return null;
            }
            if ($e->table === null && isset($expressionAliases[strtolower((string) $e->name)])) {
                return null;
            }
            $table = self::tableOf($e, $tables);
            if ($table === null) {
                return null;
            }
            $sorting[] = ['table' => $table, 'field' => $e->name, 'direction' => strtolower($dir)];
        }

        // grouping: the designer groups by every selected field that is not an aggregate
        $grouping = [];
        if ($s->groupBy) {
            foreach ($s->groupBy as $g) {
                if ($g->type !== SqlExpr::COLUMN) {
                    return null;
                }
            }
            foreach ($s->columns as $c) {
                if ($c->expr->type === SqlExpr::COLUMN && $c->expr->name !== '*' && !$c->expr->containsAggregate()) {
                    $table = self::tableOf($c->expr, $tables);
                    if ($table !== null) {
                        $grouping[] = ['table' => $table, 'field' => $c->expr->name];
                    }
                }
            }
        }

        // conditions
        $conditions = [];
        if ($s->where !== null && !self::flatten($s->where, 'AND', $conditions, $tables)) {
            return null;
        }

        return [
            'tables' => $tables,
            'joins' => $joins,
            'fields' => $fields,
            'sorting' => $sorting,
            'grouping' => $grouping,
            'conditions' => $conditions,
            'distinct' => $s->distinct === '' ? false : ($s->distinct === 'DISTINCTROW' ? 'DISTINCTROW' : true),
            'topN' => $s->top,
            'limit' => $s->limit,
            'offset' => $s->offset,
        ];
    }

    /** Replace every table alias by the real table name in all expressions of the statement; false when a qualifier is unknown. */
    private static function resolveAliases(SqlSelect $s): bool
    {
        $map = [];
        foreach ($s->tables() as $tbl) {
            $map[strtolower($tbl->alias ?? $tbl->name)] = $tbl->name;
            $map[strtolower($tbl->name)] = $map[strtolower($tbl->name)] ?? $tbl->name;
            $tbl->alias = null;
        }
        $ok = true;
        $fix = function (SqlExpr $e) use (&$fix, $map, &$ok): void {
            if ($e->type === SqlExpr::COLUMN && $e->table !== null && $e->table !== '') {
                $real = $map[strtolower($e->table)] ?? null;
                if ($real === null) {
                    $ok = false;
                } else {
                    $e->table = $real;
                }
            }
            foreach ([$e->left, $e->right, $e->low, $e->high, $e->else] as $c) {
                if ($c !== null) {
                    $fix($c);
                }
            }
            foreach ($e->args as $a) {
                $fix($a);
            }
            foreach ($e->whens as [$w, $r]) {
                $fix($w);
                $fix($r);
            }
        };
        foreach ($s->columns as $c) {
            $fix($c->expr);
        }
        foreach ($s->joins as $j) {
            if ($j->on !== null) {
                $fix($j->on);
            }
        }
        foreach (array_filter([$s->where, $s->having]) as $e) {
            $fix($e);
        }
        foreach ($s->groupBy as $e) {
            $fix($e);
        }
        foreach ($s->orderBy as [$e]) {
            $fix($e);
        }
        return $ok;
    }

    /** The real table of a column: its qualifier (which has to be in the FROM) or, unqualified, the base table. */
    private static function tableOf(SqlExpr $col, array $tables): ?string
    {
        if ($col->table === null || $col->table === '') {
            return $tables[0] ?? null;
        }
        foreach ($tables as $t) {
            if (strcasecmp($t, $col->table) === 0) {
                return $t;
            }
        }
        return null;
    }

    /** An ON condition the designer's join builder accepts: qualified columns (and numbers) compared with = < > <= >= <>, joined by AND/OR. */
    private static function simpleOn(SqlExpr $e): bool
    {
        if ($e->type === SqlExpr::BINARY && in_array($e->op, ['AND', 'OR'], true)) {
            return self::simpleOn($e->left) && self::simpleOn($e->right);
        }
        if ($e->type !== SqlExpr::BINARY || !in_array($e->op, ['=', '<>', '<', '>', '<=', '>='], true)) {
            return false;
        }
        foreach ([$e->left, $e->right] as $side) {
            $ok = ($side->type === SqlExpr::COLUMN && $side->table !== null && $side->name !== '*') || $side->type === SqlExpr::NUMBER;
            if (!$ok) {
                return false;
            }
        }
        return true;
    }

    // ---------- conditions ----------

    /**
     * Walk the WHERE expression left to right into the flat list the designer uses (a condition, its AND/OR and its brackets).
     * Written out again the same way the text comes out in the same order, so the meaning stays what it was.
     */
    private static function flatten(SqlExpr $e, string $logic, array &$out, array $tables): bool
    {
        if ($e->type === SqlExpr::BINARY && in_array($e->op, ['AND', 'OR'], true)) {
            return self::flatten($e->left, $logic, $out, $tables) && self::flatten($e->right, $e->op, $out, $tables);
        }
        // col IN (1, 2, 3) is col = 1 OR col = 2 OR col = 3 (and NOT IN is <> ... AND <> ...): the designer has no list operator
        if ($e->type === SqlExpr::IN && $e->select === null && $e->args && $e->left->type === SqlExpr::COLUMN && $e->left->name !== '*') {
            $t = self::tableOf($e->left, $tables);
            if ($t === null) {
                return false;
            }
            $first = count($out);
            foreach ($e->args as $i => $a) {
                $lit = self::literal($a);
                if ($lit === null) {
                    return false;
                }
                $c = self::base($t, (string) $e->left->name, $e->not ? '<>' : '=', $lit[0], '', $lit[1]);
                $c['logic'] = $i === 0 ? $logic : ($e->not ? 'AND' : 'OR');
                $out[] = $c;
            }
            if (count($e->args) > 1) {
                $out[$first]['prefix'] = '(';
                $out[count($out) - 1]['suffix'] = ')';
            }
            return true;
        }
        if ($e->type === SqlExpr::PAREN) {
            $special = self::emptyPair($e->left, $tables);
            if ($special !== null) {
                $special['logic'] = $logic;
                $out[] = $special;
                return true;
            }
            $first = count($out);
            if (!self::flatten($e->left, $logic, $out, $tables) || count($out) === $first) {
                return false;
            }
            $out[$first]['prefix'] = '(' . $out[$first]['prefix'];
            $last = count($out) - 1;
            $out[$last]['suffix'] .= ')';
            return true;
        }
        $c = self::leaf($e, $tables);
        if ($c === null) {
            return false;
        }
        $c['logic'] = $logic;
        $out[] = $c;
        return true;
    }

    private static function base(?string $table, string $field, string $op, string $v, string $v2, string $type): array
    {
        return ['table' => $table, 'field' => $field, 'operator' => $op, 'value' => $v, 'value2' => $v2,
            'typeCategory' => $type, 'logic' => 'AND', 'prefix' => '', 'suffix' => ''];
    }

    /** (col IS NULL OR col = '') and (col IS NOT NULL AND col <> '') are the designer's "is empty" / "is not empty" on text. */
    private static function emptyPair(SqlExpr $e, array $tables): ?array
    {
        if ($e->type !== SqlExpr::BINARY || !in_array($e->op, ['OR', 'AND'], true)) {
            return null;
        }
        $or = $e->op === 'OR';
        $a = $e->left;
        $b = $e->right;
        if ($a->type !== SqlExpr::ISNULL || $a->not !== !$or || $a->left->type !== SqlExpr::COLUMN
            || $b->type !== SqlExpr::BINARY || $b->op !== ($or ? '=' : '<>')
            || $b->left->type !== SqlExpr::COLUMN || $b->right->type !== SqlExpr::STRING || $b->right->value !== '') {
            return null;
        }
        if (strcasecmp((string) $a->left->name, (string) $b->left->name) !== 0 || strcasecmp((string) $a->left->table, (string) $b->left->table) !== 0) {
            return null;
        }
        $table = self::tableOf($a->left, $tables);
        return $table === null ? null : self::base($table, (string) $a->left->name, $or ? 'empty' : 'notempty', '', '', 'text');
    }

    private static function leaf(SqlExpr $e, array $tables): ?array
    {
        if ($e->type === SqlExpr::ISNULL && $e->left->type === SqlExpr::COLUMN && $e->left->name !== '*') {
            $t = self::tableOf($e->left, $tables);
            // typeCategory number: the designer then writes just IS NULL / IS NOT NULL, which is exactly what was typed
            return $t === null ? null : self::base($t, (string) $e->left->name, $e->not ? 'notempty' : 'empty', '', '', 'number');
        }
        if ($e->type === SqlExpr::BETWEEN && !$e->not && $e->left->type === SqlExpr::COLUMN) {
            $lo = self::literal($e->low);
            $hi = self::literal($e->high);
            $t = self::tableOf($e->left, $tables);
            if ($lo === null || $hi === null || $t === null || $lo[1] !== $hi[1]) {
                return null;
            }
            return self::base($t, (string) $e->left->name, 'between', $lo[0], $hi[0], $lo[1]);
        }
        if ($e->type !== SqlExpr::BINARY) {
            return null;
        }
        $left = $e->left;
        $right = $e->right;
        $op = (string) $e->op;

        if ($op === 'LIKE' && $left->type === SqlExpr::COLUMN && $right->type === SqlExpr::STRING) {
            $t = self::tableOf($left, $tables);
            $p = (string) $right->value;
            if ($t === null) {
                return null;
            }
            if (preg_match('/^%([^%_]*)%$/', $p, $m)) {
                return self::base($t, (string) $left->name, 'contains', $m[1], '', 'text');
            }
            if (preg_match('/^([^%_]*)%$/', $p, $m)) {
                return self::base($t, (string) $left->name, 'starts', $m[1], '', 'text');
            }
            if (preg_match('/^%([^%_]*)$/', $p, $m)) {
                return self::base($t, (string) $left->name, 'ends', $m[1], '', 'text');
            }
            // LIKE without a wildcard ignores case, = does not (SQLite, PostgreSQL): not the same condition, so it stays SQL
            return null;
        }
        if (!in_array($op, ['=', '<>', '<', '>', '<=', '>='], true)) {
            return null;
        }
        // literal on the left: flip the comparison
        if ($left->type !== SqlExpr::COLUMN && $right->type === SqlExpr::COLUMN) {
            [$left, $right] = [$right, $left];
            $op = ['<' => '>', '>' => '<', '<=' => '>=', '>=' => '<='][$op] ?? $op;
        }
        if ($left->type !== SqlExpr::COLUMN || $left->name === '*') {
            return null;
        }
        $t = self::tableOf($left, $tables);
        // col = True / False: the designer's yes/no operators (written as = 1 / = 0, which Access and SQL Server read the same way)
        if ($right->type === SqlExpr::BOOL && $op === '=' && $t !== null) {
            return self::base($t, (string) $left->name, $right->value === 'true' ? 'yes' : 'no', '', '', 'boolean');
        }
        $lit = self::literal($right);
        if ($lit === null || $t === null) {
            return null;
        }
        // the designer's operators per type: a date has before / after (< >) and on-or-before / on-or-after (<= >=); text has only
        // = and <> (no ordering), so `text < 'x'` stays SQL
        if ($lit[1] === 'text' && !in_array($op, ['=', '<>'], true) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $lit[0])) {
            $lit[1] = 'date'; // an ordering comparison with a 'yyyy-mm-dd' string is a date comparison
        }
        if ($lit[1] === 'date') {
            $op = ['<' => 'before', '>' => 'after'][$op] ?? $op;
        } elseif ($lit[1] === 'text' && !in_array($op, ['=', '<>'], true)) {
            return null;
        }
        return self::base($t, (string) $left->name, $op, $lit[0], '', $lit[1]);
    }

    /** @return array{0:string,1:string}|null value and typeCategory of a literal the designer can carry */
    private static function literal(SqlExpr $e): ?array
    {
        switch ($e->type) {
            case SqlExpr::NUMBER:
                return [(string) $e->value, 'number'];
            case SqlExpr::NEG:
                return $e->left->type === SqlExpr::NUMBER ? ['-' . $e->left->value, 'number'] : null;
            case SqlExpr::STRING:
                // an empty value means "no filter" to the designer's builder, so `= ''` cannot be carried (it would silently disappear)
                return $e->value === '' ? null : [(string) $e->value, 'text'];
            case SqlExpr::DATE:
                // the designer keeps a date without a time
                return strlen((string) $e->value) === 10 ? [(string) $e->value, 'date'] : null;
            case SqlExpr::PARAM:
                return preg_match('/^@\w+$/', (string) $e->value) ? [(string) $e->value, 'text'] : null;
        }
        return null;
    }
}
