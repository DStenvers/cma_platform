<?php
/**
 * Writes an SqlSelect (the model) out as SQL text in the syntax of a dialect.
 *
 * The same statement comes out differently per database:
 *   access     [names], SELECT TOP n, #m/d/Y# dates, nested join parentheses FROM ((a JOIN b ON ..) JOIN c ON ..), no FULL JOIN, IIf(), &
 *   sqlserver  [names], SELECT TOP n, 'Y-m-d' dates, plain joins, CASE, + for text, OFFSET ... FETCH
 *   sqlite     "names", LIMIT n OFFSET m, 'Y-m-d' dates, plain joins, CASE, || for text
 *   postgres   "names", LIMIT n OFFSET m, TRUE/FALSE, plain joins, CASE, || for text
 * The common Access functions (Date(), Now(), Year(), Nz(), UCase(), Left(), IIf(), ...) are translated too (see func()).
 * What a dialect cannot express is not silently written wrongly: it is written in the nearest valid form and reported in warnings()
 * (a FULL JOIN in Access becomes a LEFT JOIN, an OFFSET in Access is dropped).
 *
 * @package Cma\Sql
 */

declare(strict_types=1);

namespace Cma\Sql;

final class SqlDialect
{
    public const ACCESS = 'access';
    public const SQLSERVER = 'sqlserver';
    public const SQLITE = 'sqlite';
    public const POSTGRES = 'postgres';

    /** Normalise a name or a platform dialect (SQL::dialect()); unknown or MySQL becomes Access, the platform default. */
    public static function normalize(?string $dialect): string
    {
        $d = strtolower((string) $dialect);
        if (in_array($d, [self::SQLSERVER, 'mssql', 'sqlsrv', 'sql server'], true)) {
            return self::SQLSERVER;
        }
        if ($d === self::SQLITE) {
            return self::SQLITE;
        }
        if (in_array($d, [self::POSTGRES, 'pgsql', 'postgresql'], true)) {
            return self::POSTGRES;
        }
        return self::ACCESS;
    }

    /** The dialect of a PDO connection or connection string; Access when it cannot be determined. */
    public static function forConnection($connection): string
    {
        if ($connection === null || !class_exists('\\App\\Library\\SQL')) {
            return self::ACCESS;
        }
        try {
            return self::normalize(\App\Library\SQL::dialect($connection));
        } catch (\Throwable $e) {
            return self::ACCESS;
        }
    }

    public static function usesTop(string $d): bool
    {
        return $d === self::ACCESS || $d === self::SQLSERVER;
    }

    public static function bracketNames(string $d): bool
    {
        return $d === self::ACCESS || $d === self::SQLSERVER;
    }

    /** Quote a name. PostgreSQL gets it in lower case: it folds unquoted names that way and the platform creates its tables like that. */
    public static function quote(string $d, string $name): string
    {
        if ($d === self::POSTGRES) {
            $name = strtolower($name);
        }
        return self::bracketQuoting($d) ? '[' . str_replace(']', ']]', $name) . ']' : '"' . str_replace('"', '""', $name) . '"';
    }

    /**
     * Names in [brackets]: Access and SQL Server, and SQLite too. SQLite also reads "name", but silently as a TEXT when no such column
     * exists (a misspelled column returns the name as a value instead of failing); [name] never does that.
     */
    public static function bracketQuoting(string $d): bool
    {
        return $d === self::ACCESS || $d === self::SQLSERVER || $d === self::SQLITE;
    }
}

final class SqlRenderer
{
    /**
     * Functions whose translation SQL::processSQL() already has (SQL::translateFragment()): the renderer hands them over so there is one
     * rule set, not two. Lower-case names.
     */
    private const LEGACY_FUNCTIONS = [
        SqlDialect::SQLITE => ['dateadd', 'datediff', 'format'],
        SqlDialect::POSTGRES => ['dateadd', 'datediff', 'format', 'instr', 'year', 'month', 'day', 'hour', 'minute', 'second', 'weekday', 'int',
            'cint', 'clng', 'cdbl', 'csng', 'cstr', 'cdate', 'ccur', 'cbool', 'isnull'],
        SqlDialect::SQLSERVER => ['dateadd', 'datediff', 'instr'],
    ];

    private string $d;
    /** Access through the ODBC driver: its quirks are written out (see odbc()). */
    private bool $odbc;
    /** @var string[] */
    private array $warnings = [];

    /**
     * @param bool $odbc Access through the ODBC driver. That driver reads a few things differently from the Access engine itself, so the
     *                   statement is written the way it accepts: one line, `IIF`, `= -1`, `LIKE '%guid%'` for a Replication-ID column, no
     *                   self-referential alias, `#yyyy-mm-dd#` dates, `DELETE *`. Ignored for the other dialects.
     */
    public function __construct(string $dialect = SqlDialect::ACCESS, bool $odbc = false)
    {
        $this->d = SqlDialect::normalize($dialect);
        $this->odbc = $odbc && $this->d === SqlDialect::ACCESS;
    }

    /** Convenience: render a statement in a dialect. */
    /** @param SqlSelect|SqlUpdate|SqlDelete $s */
    public static function toSql($s, string $dialect = SqlDialect::ACCESS, bool $odbc = false): string
    {
        return (new self($dialect, $odbc))->render($s);
    }

    /** The separator between the clauses of a statement: a new line, or for ODBC one line (it collapses whitespace outside text anyway). */
    private function nl(): string
    {
        return $this->odbc ? ' ' : "\n";
    }

    /** What had to be changed to make the statement valid in this dialect. */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** @param SqlSelect|SqlUpdate|SqlDelete $s */
    public function render($s): string
    {
        if ($s instanceof SqlUpdate) {
            return $this->renderUpdate($s);
        }
        if ($s instanceof SqlDelete) {
            return $this->renderDelete($s);
        }
        $sql = $this->renderCore($s);
        foreach ($s->unions as [$all, $next]) {
            $sql .= $this->nl() . 'UNION' . ($all ? ' ALL' : '') . $this->nl() . $this->renderCore($next);
        }
        return $sql;
    }

    private function renderUpdate(SqlUpdate $u): string
    {
        $d = $this->d;
        if ($u->joins && $d !== SqlDialect::ACCESS && $d !== SqlDialect::SQLSERVER) {
            throw new SqlParseException('UPDATE met een join kan niet voor ' . $d . ' worden geschreven.');
        }
        $sets = [];
        foreach ($u->sets as [$col, $val]) {
            // Access takes tbl.col as a target; the other dialects want the bare column name
            $target = $d === SqlDialect::ACCESS ? $this->expr($col) : SqlDialect::quote($d, (string) $col->name);
            $sets[] = $target . ' = ' . $this->expr($val);
        }
        if ($d === SqlDialect::SQLSERVER && $u->joins) {
            $sql = 'UPDATE ' . $this->table($u->table) . ' SET ' . implode(', ', $sets) . ' FROM ' . $this->joinBlock($u->table, $u->joins, ' ');
        } else {
            $sql = 'UPDATE ' . ($u->joins ? $this->joinBlock($u->table, $u->joins, ' ') : $this->table($u->table)) . ' SET ' . implode(', ', $sets);
        }
        return $sql . ($u->where !== null ? ' WHERE ' . $this->expr($u->where) : '');
    }

    /** `SELECT COUNT(*)` over the rows an UPDATE addresses (its tables, joins and WHERE), whether or not they would change. */
    public function renderMatchCount(SqlUpdate $u): string
    {
        if ($u->joins && $this->d !== SqlDialect::ACCESS && $this->d !== SqlDialect::SQLSERVER) {
            throw new SqlParseException('UPDATE met een join kan niet voor ' . $this->d . ' worden geschreven.');
        }
        $from = $u->joins ? $this->joinBlock($u->table, $u->joins, ' ') : $this->table($u->table);
        return 'SELECT COUNT(*) AS n FROM ' . $from . ($u->where !== null ? ' WHERE ' . $this->expr($u->where) : '');
    }

    private function renderDelete(SqlDelete $x): string
    {
        $d = $this->d;
        if ($x->joins && $d !== SqlDialect::ACCESS && $d !== SqlDialect::SQLSERVER) {
            throw new SqlParseException('DELETE met een join kan niet voor ' . $d . ' worden geschreven.');
        }
        if ($d === SqlDialect::ACCESS && $x->joins) {
            $sql = 'DELETE ' . SqlDialect::quote($d, $x->table->alias ?? $x->table->name) . '.* FROM ' . $this->joinBlock($x->table, $x->joins, ' ');
        } elseif ($d === SqlDialect::SQLSERVER && $x->joins) {
            $sql = 'DELETE ' . SqlDialect::quote($d, $x->table->alias ?? $x->table->name) . ' FROM ' . $this->joinBlock($x->table, $x->joins, ' ');
        } else {
            $sql = ($this->odbc ? 'DELETE * FROM ' : 'DELETE FROM ') . $this->table($x->table);
        }
        return $sql . ($x->where !== null ? ' WHERE ' . $this->expr($x->where) : '');
    }

    private function renderCore(SqlSelect $s): string
    {
        $d = $this->d;
        $top = $s->top;
        $limit = $s->limit;
        $offset = $s->offset;

        // TOP n en LIMIT/OFFSET samen (SQL uit twee bronnen, bv. een lijstquery met TOP 1000 waar de pager LIMIT 501 achter zet): een beperking
        // gaat nooit verloren, de kleinste telt. Een TOP bij een OFFSET is in feite een LIMIT (SQL Server staat TOP niet toe naast OFFSET).
        if (!$s->topPercent) {
            if ($top !== null && $limit !== null) {
                $limit = min($top, $limit);
                $top = null;
            } elseif ($top !== null && $offset !== null) {
                $limit = $top;
                $top = null;
            }
        }

        if (!SqlDialect::usesTop($d)) {
            if ($top !== null && $limit === null) {
                $limit = $top;
                if ($s->topPercent) {
                    $this->warnings[] = 'TOP n PERCENT bestaat niet in ' . $d . ' en is een gewone limiet geworden.';
                }
            }
            $top = null;
        } elseif ($limit !== null && $top === null && $offset === null) {
            $top = $limit;
            $limit = null;
        }

        $head = 'SELECT';
        if ($s->distinct !== '') {
            $head .= ($s->distinct === 'DISTINCTROW' && $d === SqlDialect::ACCESS) ? ' DISTINCTROW' : ' DISTINCT';
        }
        if ($top !== null) {
            $head .= ' TOP ' . $top . ($s->topPercent ? ' PERCENT' : '');
        }
        if ($s->star || !$s->columns) {
            $head .= ' *';
        } else {
            $cols = [];
            foreach ($s->columns as $c) {
                $cols[] = $this->expr($c->expr) . ($c->alias !== null && $c->alias !== '' && !$this->selfAlias($c) ? ' AS ' . SqlDialect::quote($d, $c->alias) : '');
            }
            $head .= ' ' . implode(', ', $cols);
        }
        $parts = [$head];

        if ($s->from !== null) {
            $parts[] = $this->from($s);
        }
        if ($s->where !== null) {
            $parts[] = 'WHERE ' . $this->expr($s->where);
        }
        if ($s->groupBy) {
            $parts[] = 'GROUP BY ' . implode(', ', array_map(fn($e) => $this->expr($e), $s->groupBy));
        }
        if ($s->having !== null) {
            $parts[] = 'HAVING ' . $this->expr($s->having);
        }
        if ($s->orderBy) {
            $parts[] = 'ORDER BY ' . implode(', ', array_map(fn($o) => $this->expr($o[0]) . ' ' . $o[1], $s->orderBy));
        }

        if ($limit !== null || $offset !== null) {
            if (SqlDialect::usesTop($d)) {
                if ($d === SqlDialect::SQLSERVER) {
                    if (!$s->orderBy) {
                        $this->warnings[] = 'OFFSET in SQL Server vraagt om een ORDER BY.';
                    }
                    $parts[] = 'OFFSET ' . (int) $offset . ' ROWS' . ($limit !== null ? ' FETCH NEXT ' . $limit . ' ROWS ONLY' : '');
                } else {
                    // Access kent geen OFFSET en een SQL-tekst kan het niet uitdrukken. Geen stille benadering (een andere rij dan gevraagd is
                    // erger dan een fout): een harde stop. Het kan wel via een RecordSet, zie SQL::splitAccessOffset() en Database::openRS().
                    throw new SqlParseException('OFFSET wordt in Access niet ondersteund in een SQL-tekst; open de query als RecordSet (Database::openRS) of '
                        . 'pagineer met een sleutel (WHERE id > ...).', null, 'unsupported_offset');
                }
            } else {
                $parts[] = ($limit !== null ? 'LIMIT ' . $limit : 'LIMIT ALL') . ($offset !== null ? ' OFFSET ' . $offset : '');
                if ($d === SqlDialect::SQLITE && $limit === null) {
                    $parts[count($parts) - 1] = 'LIMIT -1 OFFSET ' . (int) $offset;
                }
            }
        }
        return implode($this->nl(), $parts);
    }

    // ---------- FROM ----------

    private function from(SqlSelect $s): string
    {
        return 'FROM ' . $this->joinBlock($s->from, $s->joins, $this->nl());
    }

    /**
     * A base table with its joins. Access wants one pair of brackets per join around everything before it:
     * ((a INNER JOIN b ON ..) INNER JOIN c ON ..). The other dialects write the joins one after the other.
     * Inside a join group ($sep = ' ') the same text sits between its own brackets.
     */
    private function joinBlock(SqlTable $base, array $joins, string $sep): string
    {
        $d = $this->d;
        $real = array_values(array_filter($joins, fn(SqlJoin $j) => !$j->comma && $j->type !== SqlJoin::CROSS));
        $nested = $d === SqlDialect::ACCESS ? count($real) : 0;
        $out = str_repeat('(', $nested) . $this->table($base);

        foreach ($joins as $j) {
            if ($j->comma || $j->type === SqlJoin::CROSS) {
                $out .= ($d === SqlDialect::ACCESS || $j->comma) ? ', ' . $this->table($j->table) : $sep . 'CROSS JOIN ' . $this->table($j->table);
                continue;
            }
            $type = $j->type;
            if ($type === SqlJoin::FULL && $d === SqlDialect::ACCESS) {
                $this->warnings[] = "FULL JOIN met '" . $j->table->name . "' bestaat niet in Access en is een LEFT JOIN geworden.";
                $type = SqlJoin::LEFT;
            }
            $out .= $sep . $type . ' JOIN ' . $this->table($j->table) . ' ON ' . ($j->on !== null ? $this->expr($j->on) : '1=1') . ($nested ? ')' : '');
        }
        return $out;
    }

    private function table(SqlTable $t): string
    {
        $d = $this->d;
        if ($t->group !== null) {
            $inner = $this->joinBlock($t->group->base, $t->group->joins, ' ');
            // Access already put brackets around a group with joins; a group in the other dialects, or a group without joins, needs its own
            $hasBrackets = $d === SqlDialect::ACCESS && array_filter($t->group->joins, fn(SqlJoin $j) => !$j->comma && $j->type !== SqlJoin::CROSS);
            return ($hasBrackets ? $inner : '(' . $inner . ')') . ($t->alias ? ' AS ' . SqlDialect::quote($d, $t->alias) : '');
        }
        if ($t->subquery !== null) {
            $sql = '(' . (new self($d, $this->odbc))->render($t->subquery) . ')';
        } else {
            $sql = ($t->schema !== null && $t->schema !== '' ? SqlDialect::quote($d, $t->schema) . '.' : '') . SqlDialect::quote($d, $t->name);
        }
        return $sql . ($t->alias !== null && $t->alias !== '' ? ' AS ' . SqlDialect::quote($d, $t->alias) : '');
    }

    // ---------- expressions ----------

    public function expr(SqlExpr $e): string
    {
        $d = $this->d;
        switch ($e->type) {
            case SqlExpr::COLUMN:
                if ($e->name === '*') {
                    return ($e->table !== null ? SqlDialect::quote($d, $e->table) . '.' : '') . '*';
                }
                return ($e->table !== null && $e->table !== '' ? SqlDialect::quote($d, $e->table) . '.' : '') . SqlDialect::quote($d, (string) $e->name);
            case SqlExpr::STRING:
                return "'" . str_replace("'", "''", (string) $e->value) . "'";
            case SqlExpr::NUMBER:
            case SqlExpr::PARAM:
                return (string) $e->value;
            case SqlExpr::DATE:
                return $this->date((string) $e->value);
            case SqlExpr::BOOL:
                $t = $e->value === 'true';
                return $d === SqlDialect::ACCESS ? ($t ? 'True' : 'False') : ($d === SqlDialect::POSTGRES ? ($t ? 'TRUE' : 'FALSE') : ($t ? '1' : '0'));
            case SqlExpr::NULL:
                return 'NULL';
            case SqlExpr::RAW:
                return $this->requote((string) $e->value);
            case SqlExpr::FUNC:
                return $this->func($e);
            case SqlExpr::BINARY:
                if ($this->odbc && $e->op === '=' && $e->right->type === SqlExpr::STRING && $e->left->type === SqlExpr::COLUMN
                    && preg_match('/guid$/i', (string) $e->left->name)
                    && preg_match('/^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}$/', (string) $e->right->value)) {
                    // Replication-ID columns return no rows for '=' through the ODBC driver: LIKE finds them
                    return $this->expr($e->left) . " LIKE '%" . $e->right->value . "%'";
                }
                return $this->expr($e->left) . ' ' . $this->operator((string) $e->op) . ' ' . $this->operandRight($e);
            case SqlExpr::NOT:
                return 'NOT ' . $this->expr($e->left);
            case SqlExpr::NEG:
                return '-' . $this->expr($e->left);
            case SqlExpr::PAREN:
                return '(' . $this->expr($e->left) . ')';
            case SqlExpr::BETWEEN:
                return $this->expr($e->left) . ($e->not ? ' NOT' : '') . ' BETWEEN ' . $this->expr($e->low) . ' AND ' . $this->expr($e->high);
            case SqlExpr::IN:
                $inner = $e->select !== null ? (new self($d, $this->odbc))->render($e->select) : implode(', ', array_map(fn($a) => $this->expr($a), $e->args));
                return $this->expr($e->left) . ($e->not ? ' NOT' : '') . ' IN (' . $inner . ')';
            case SqlExpr::ISNULL:
                return $this->expr($e->left) . ' IS ' . ($e->not ? 'NOT ' : '') . 'NULL';
            case SqlExpr::SUBQUERY:
                return '(' . (new self($d, $this->odbc))->render($e->select) . ')';
            case SqlExpr::EXISTS:
                return 'EXISTS (' . (new self($d, $this->odbc))->render($e->select) . ')';
            case SqlExpr::CASE:
                return $this->caseExpr($e);
        }
        return '';
    }

    /**
     * The right side of a comparison. Access stores True as -1; the other databases have 1 (SQL Server, SQLite) or a real boolean
     * (PostgreSQL), so `x = -1` and `x <> -1` become `= 1` / `= TRUE` there, as processSQL() does.
     */
    private function operandRight(SqlExpr $e): string
    {
        $r = $e->right;
        if ($this->odbc && in_array($e->op, ['=', '<>'], true) && $r->type === SqlExpr::BOOL) {
            return $r->value === 'true' ? '-1' : '0';   // True is -1 in Access; the ODBC driver does not know the word in a comparison
        }
        if ($this->d !== SqlDialect::ACCESS && in_array($e->op, ['=', '<>'], true) && $r->type === SqlExpr::NEG
            && $r->left->type === SqlExpr::NUMBER && $r->left->value === '1') {
            return $this->d === SqlDialect::POSTGRES ? 'TRUE' : '1';
        }
        return $this->expr($r);
    }

    private function operator(string $op): string
    {
        $d = $this->d;
        switch ($op) {
            case 'LIKE':
            case 'NOT LIKE':
                // Access LIKE ignores case; PostgreSQL's does not
                return $d === SqlDialect::POSTGRES ? str_replace('LIKE', 'ILIKE', $op) : $op;
            case '&':
            case '||':
                return $d === SqlDialect::ACCESS ? '&' : ($d === SqlDialect::SQLSERVER ? '+' : '||');
            case 'MOD':
            case '%':
                return $d === SqlDialect::ACCESS ? 'Mod' : '%';
        }
        return $op;
    }

    private function date(string $iso): string
    {
        if ($this->d === SqlDialect::ACCESS) {
            $dt = \DateTime::createFromFormat(strlen($iso) > 10 ? 'Y-m-d H:i:s' : 'Y-m-d', $iso);
            if ($this->odbc) {
                return '#' . $iso . '#';   // #yyyy-mm-dd#: no month/day ambiguity for the driver
            }
            return '#' . ($dt ? $dt->format(strlen($iso) > 10 ? 'm/d/Y H:i:s' : 'm/d/Y') : $iso) . '#';
        }
        // SQL Server reads 'yyyy-mm-dd' depending on the language of the login; CAST(.. AS DATETIME) is what processSQL() writes too
        return $this->d === SqlDialect::SQLSERVER ? "CAST('" . $iso . "' AS DATETIME)" : "'" . $iso . "'";
    }

    /**
     * A function call, in the spelling of the dialect. The Access functions every Access application uses are translated for the other
     * databases (and the other way round): IIf, Now(), Date(), Year/Month/Day, Nz / COALESCE, UCase / UPPER, LCase / LOWER, Left / Right,
     * Len / LENGTH, Mid / SUBSTRING / SUBSTR, Chr / CHAR. Anything else is written as it came (Format(), DateAdd() and the like have no
     * single equivalent, so they stay and the statement has to be checked for that dialect).
     */
    private function func(SqlExpr $e): string
    {
        $d = $this->d;
        $name = (string) $e->name;
        $low = strtolower($name);
        $args = array_map(fn($a) => $this->expr($a), $e->args);
        $n = count($args);
        $access = $d === SqlDialect::ACCESS;
        $brackets = SqlDialect::bracketNames($d); // access and sqlserver

        if ($access) {
            // SQL Server spellings that Access knows under another name
            if ($low === 'concat' && $n === 2) {
                return $args[0] . ' & ' . $args[1];
            }
            if ($this->odbc && in_array($low, ['getdate', 'current_timestamp'], true) && $n === 0) {
                return 'Date()';   // what processSQL() has always written for Access
            }
            if (in_array($low, ['dateadd', 'datediff'], true) && $n >= 1 && $e->args[0]->type === SqlExpr::RAW) {
                // DATEADD(day, 1, x): Access wants the date part as text ('d')
                $parts = ['year' => 'yyyy', 'yy' => 'yyyy', 'yyyy' => 'yyyy', 'quarter' => 'q', 'month' => 'm', 'mm' => 'm', 'day' => 'd', 'dd' => 'd',
                    'dayofyear' => 'y', 'week' => 'ww', 'wk' => 'ww', 'hour' => 'h', 'hh' => 'h', 'minute' => 'n', 'mi' => 'n', 'second' => 's', 'ss' => 's'];
                $code = $parts[strtolower((string) $e->args[0]->value)] ?? null;
                if ($code !== null) {
                    $args[0] = "'" . $code . "'";
                }
            }
            if ($this->odbc && $low === 'iif') {
                return 'IIF(' . implode(', ', $args) . ')';   // capitals: the driver reads IIf( as a parameter marker
            }
        }

        // functions whose translation processSQL() already has: one rule set
        if (!$access && in_array($low, self::LEGACY_FUNCTIONS[$d] ?? [], true) && class_exists('\\App\\Library\\SQL')) {
            $accessText = new self(SqlDialect::ACCESS);
            $snippet = $name . '(' . implode(', ', array_map(fn($a) => $accessText->expr($a), $e->args)) . ')';
            $out = \App\Library\SQL::translateFragment($d, $snippet);
            if ($out !== $snippet) {
                return $this->spaceCommas($this->requote($out));
            }
        }
        // Access domain aggregates with one argument are the plain aggregates elsewhere (as processSQL() does)
        if (!$access && $n === 1 && preg_match('/^d(avg|sum|count|max|min)$/', $low, $m)) {
            return strtoupper($m[1]) . '(' . $args[0] . ')';
        }

        if ($low === 'cast' && $n === 2) {
            return 'CAST(' . $args[0] . ' AS ' . $args[1] . ')';
        }
        if ($low === 'extract' && $n === 2) {
            // EXTRACT(YEAR FROM x) is PostgreSQL / ANSI; the other dialects have their own year/month/day functions
            $field = strtolower($args[0]);
            if (in_array($field, ['year', 'month', 'day'], true) && $d !== SqlDialect::POSTGRES) {
                return $this->func(SqlExpr::func($field, [$e->args[1]]));
            }
            return 'EXTRACT(' . $args[0] . ' FROM ' . $args[1] . ')';
        }

        if ($low === 'iif' && $n === 3 && !$access) {
            return 'CASE WHEN ' . $args[0] . ' THEN ' . $args[1] . ' ELSE ' . $args[2] . ' END';
        }
        if (in_array($low, ['now', 'current_timestamp', 'getdate', 'localtimestamp'], true) && $n === 0) {
            return ['access' => 'Now()', 'sqlserver' => 'GETDATE()', 'sqlite' => "datetime('now', 'localtime')", 'postgres' => 'LOCALTIMESTAMP'][$d];
        }
        if (($low === 'date' || $low === 'current_date' || $low === 'curdate') && $n === 0) {
            return ['access' => 'Date()', 'sqlserver' => 'CAST(GETDATE() AS date)', 'sqlite' => "date('now', 'localtime')", 'postgres' => 'CURRENT_DATE'][$d];
        }
        if (in_array($low, ['year', 'month', 'day'], true) && $n === 1) {
            if ($d === SqlDialect::SQLITE) {
                return "CAST(strftime('" . ['year' => '%Y', 'month' => '%m', 'day' => '%d'][$low] . "', " . $args[0] . ') AS INTEGER)';
            }
            return $d === SqlDialect::POSTGRES ? 'EXTRACT(' . strtoupper($low) . ' FROM ' . $args[0] . ')' : ($access ? ucfirst($low) : strtoupper($low)) . '(' . $args[0] . ')';
        }
        if (in_array($low, ['nz', 'coalesce', 'ifnull'], true) && $n === 2) {
            return $access ? 'Nz(' . $args[0] . ', ' . $args[1] . ')' : 'COALESCE(' . $args[0] . ', ' . $args[1] . ')';
        }
        if (in_array($low, ['ucase', 'upper'], true) && $n === 1) {
            return ($access ? 'UCase' : 'UPPER') . '(' . $args[0] . ')';
        }
        if (in_array($low, ['lcase', 'lower'], true) && $n === 1) {
            return ($access ? 'LCase' : 'LOWER') . '(' . $args[0] . ')';
        }
        if (($low === 'left' || $low === 'right') && $n === 2) {
            if ($d === SqlDialect::SQLITE) {
                return $low === 'left' ? 'SUBSTR(' . $args[0] . ', 1, ' . $args[1] . ')' : 'SUBSTR(' . $args[0] . ', -(' . $args[1] . '))';
            }
            return ($access ? ucfirst($low) : strtoupper($low)) . '(' . $args[0] . ', ' . $args[1] . ')';
        }
        if (in_array($low, ['len', 'length'], true)) {
            $name = $brackets ? 'Len' : 'LENGTH';
        } elseif (in_array($low, ['mid', 'substring', 'substr'], true)) {
            $name = $access ? 'Mid' : ($d === SqlDialect::SQLITE ? 'SUBSTR' : 'SUBSTRING');
        } elseif (in_array($low, ['chr', 'char'], true)) {
            $name = $access ? 'Chr' : ($d === SqlDialect::POSTGRES ? 'CHR' : 'CHAR');
        }
        return $name . '(' . ($e->distinct ? 'DISTINCT ' : '') . implode(', ', $args) . ')';
    }

    /**
     * `Field AS FIELD` (the alias is the column name, in any case): Access is case-insensitive, so the ODBC driver reads it as a circular
     * reference and refuses. The alias adds nothing there, so it is left out. Only a plain column; `IIF(..) AS x` and `Count(*) AS n` keep theirs.
     */
    private function selfAlias(SqlColumn $c): bool
    {
        return $this->odbc && $c->expr->type === SqlExpr::COLUMN && $c->expr->name !== '*' && strcasecmp((string) $c->expr->name, (string) $c->alias) === 0;
    }

    private function caseExpr(SqlExpr $e): string
    {
        if ($this->d === SqlDialect::ACCESS) {
            // Access has no CASE: nested IIf()
            $out = $e->else !== null ? $this->expr($e->else) : 'Null';
            foreach (array_reverse($e->whens) as [$cond, $then]) {
                $test = $e->left !== null ? $this->expr($e->left) . ' = ' . $this->expr($cond) : $this->expr($cond);
                $out = ($this->odbc ? 'IIF(' : 'IIf(') . $test . ', ' . $this->expr($then) . ', ' . $out . ')';
            }
            return $out;
        }
        $out = 'CASE' . ($e->left !== null ? ' ' . $this->expr($e->left) : '');
        foreach ($e->whens as [$cond, $then]) {
            $out .= ' WHEN ' . $this->expr($cond) . ' THEN ' . $this->expr($then);
        }
        return $out . ($e->else !== null ? ' ELSE ' . $this->expr($e->else) : '') . ' END';
    }

    /** A space after every comma outside a 'string', so text from processSQL() reads the same as the renderer's own output. */
    private function spaceCommas(string $sql): string
    {
        return (string) preg_replace_callback("/'(?:[^']|'')*'|,(?=\\S)/", static fn($m) => $m[0] === ',' ? ', ' : $m[0], $sql);
    }

    /** SQL text written with [brackets] (what the platform builds) in the quoting of this dialect; text inside '...' is left alone. */
    private function requote(string $sql): string
    {
        if (SqlDialect::bracketQuoting($this->d) || strpos($sql, '[') === false) {
            return $sql;
        }
        $out = '';
        $n = strlen($sql);
        for ($i = 0; $i < $n; $i++) {
            $c = $sql[$i];
            if ($c === "'") {
                $j = $i + 1;
                while ($j < $n && !($sql[$j] === "'" && ($sql[$j + 1] ?? '') !== "'")) {
                    $j += ($sql[$j] === "'" ? 2 : 1);
                }
                $out .= substr($sql, $i, $j - $i + 1);
                $i = $j;
            } elseif ($c === '[' && ($e = strpos($sql, ']', $i)) !== false) {
                $out .= '"' . str_replace('"', '""', $this->d === SqlDialect::POSTGRES ? strtolower(substr($sql, $i + 1, $e - $i - 1)) : substr($sql, $i + 1, $e - $i - 1)) . '"';
                $i = $e;
            } else {
                $out .= $c;
            }
        }
        return $out;
    }
}
