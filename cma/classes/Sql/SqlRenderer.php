<?php
/**
 * Writes an SqlSelect (the model) out as SQL text in the syntax of a dialect.
 *
 * The same statement comes out differently per database:
 *   access     [names], SELECT TOP n, #m/d/Y# dates, nested join parentheses FROM ((a JOIN b ON ..) JOIN c ON ..), no FULL JOIN, IIf(), &
 *   sqlserver  [names], SELECT TOP n, 'Y-m-d' dates, plain joins, CASE, + for text, OFFSET ... FETCH
 *   sqlite     "names", LIMIT n OFFSET m, 'Y-m-d' dates, plain joins, CASE, || for text
 *   postgres   "names", LIMIT n OFFSET m, TRUE/FALSE, plain joins, CASE, || for text
 * What a dialect cannot express is not silently written wrongly: it is written in the nearest valid form and reported in warnings()
 * (a FULL JOIN in Access becomes a LEFT JOIN, an OFFSET in Access is dropped).
 *
 * @package Cma\Sql
 */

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

    public static function quote(string $d, string $name): string
    {
        return self::bracketNames($d) ? '[' . str_replace(']', ']]', $name) . ']' : '"' . str_replace('"', '""', $name) . '"';
    }
}

final class SqlRenderer
{
    private string $d;
    /** @var string[] */
    private array $warnings = [];

    public function __construct(string $dialect = SqlDialect::ACCESS)
    {
        $this->d = SqlDialect::normalize($dialect);
    }

    /** Convenience: render a statement in a dialect. */
    public static function toSql(SqlSelect $s, string $dialect = SqlDialect::ACCESS): string
    {
        return (new self($dialect))->render($s);
    }

    /** What had to be changed to make the statement valid in this dialect. */
    public function warnings(): array
    {
        return $this->warnings;
    }

    public function render(SqlSelect $s): string
    {
        $d = $this->d;
        $top = $s->top;
        $limit = $s->limit;
        $offset = $s->offset;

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
                $cols[] = $this->expr($c->expr) . ($c->alias !== null && $c->alias !== '' ? ' AS ' . SqlDialect::quote($d, $c->alias) : '');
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
                    $this->warnings[] = 'OFFSET bestaat niet in Access en is weggelaten.';
                    if ($limit !== null && $top === null) {
                        $parts[0] = preg_replace('/^SELECT( DISTINCTROW| DISTINCT)?/', '$0 TOP ' . $limit, $parts[0], 1);
                    }
                }
            } else {
                $parts[] = ($limit !== null ? 'LIMIT ' . $limit : 'LIMIT ALL') . ($offset !== null ? ' OFFSET ' . $offset : '');
                if ($d === SqlDialect::SQLITE && $limit === null) {
                    $parts[count($parts) - 1] = 'LIMIT -1 OFFSET ' . (int) $offset;
                }
            }
        }
        return implode("\n", $parts);
    }

    // ---------- FROM ----------

    private function from(SqlSelect $s): string
    {
        $d = $this->d;
        $joins = $s->joins;
        $real = array_values(array_filter($joins, fn(SqlJoin $j) => !$j->comma && $j->type !== SqlJoin::CROSS));
        $nested = $d === SqlDialect::ACCESS ? count($real) : 0;
        $out = 'FROM ' . str_repeat('(', $nested) . $this->table($s->from);

        foreach ($joins as $j) {
            if ($j->comma || $j->type === SqlJoin::CROSS) {
                if ($d === SqlDialect::ACCESS || $j->comma) {
                    $out .= ', ' . $this->table($j->table);
                } else {
                    $out .= "\nCROSS JOIN " . $this->table($j->table);
                }
                continue;
            }
            $type = $j->type;
            if ($type === SqlJoin::FULL && $d === SqlDialect::ACCESS) {
                $this->warnings[] = "FULL JOIN met '" . $j->table->name . "' bestaat niet in Access en is een LEFT JOIN geworden.";
                $type = SqlJoin::LEFT;
            }
            $out .= "\n" . $type . ' JOIN ' . $this->table($j->table) . ' ON ' . ($j->on !== null ? $this->expr($j->on) : '1=1') . ($nested ? ')' : '');
        }
        return $out;
    }

    private function table(SqlTable $t): string
    {
        $d = $this->d;
        if ($t->subquery !== null) {
            $sql = '(' . (new self($d))->render($t->subquery) . ')';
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
                return $this->expr($e->left) . ' ' . $this->operator((string) $e->op) . ' ' . $this->expr($e->right);
            case SqlExpr::NOT:
                return 'NOT ' . $this->expr($e->left);
            case SqlExpr::NEG:
                return '-' . $this->expr($e->left);
            case SqlExpr::PAREN:
                return '(' . $this->expr($e->left) . ')';
            case SqlExpr::BETWEEN:
                return $this->expr($e->left) . ($e->not ? ' NOT' : '') . ' BETWEEN ' . $this->expr($e->low) . ' AND ' . $this->expr($e->high);
            case SqlExpr::IN:
                $inner = $e->select !== null ? (new self($d))->render($e->select) : implode(', ', array_map(fn($a) => $this->expr($a), $e->args));
                return $this->expr($e->left) . ($e->not ? ' NOT' : '') . ' IN (' . $inner . ')';
            case SqlExpr::ISNULL:
                return $this->expr($e->left) . ' IS ' . ($e->not ? 'NOT ' : '') . 'NULL';
            case SqlExpr::SUBQUERY:
                return '(' . (new self($d))->render($e->select) . ')';
            case SqlExpr::CASE:
                return $this->caseExpr($e);
        }
        return '';
    }

    private function operator(string $op): string
    {
        $d = $this->d;
        switch ($op) {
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
            return '#' . ($dt ? $dt->format(strlen($iso) > 10 ? 'm/d/Y H:i:s' : 'm/d/Y') : $iso) . '#';
        }
        return "'" . $iso . "'";
    }

    private function func(SqlExpr $e): string
    {
        $d = $this->d;
        $name = (string) $e->name;
        $up = strtoupper($name);
        $args = array_map(fn($a) => $this->expr($a), $e->args);

        if ($up === 'IIF' && count($e->args) === 3 && $d !== SqlDialect::ACCESS) {
            return 'CASE WHEN ' . $args[0] . ' THEN ' . $args[1] . ' ELSE ' . $args[2] . ' END';
        }
        if ($up === 'NOW' && !$args) {
            return ['access' => 'Now()', 'sqlserver' => 'GETDATE()', 'sqlite' => "datetime('now')", 'postgres' => 'NOW()'][$d];
        }
        if (in_array($up, ['LEN', 'LENGTH'], true)) {
            $name = SqlDialect::bracketNames($d) ? 'Len' : 'LENGTH';
        } elseif (in_array($up, ['MID', 'SUBSTRING', 'SUBSTR'], true)) {
            $name = $d === SqlDialect::ACCESS ? 'Mid' : ($d === SqlDialect::SQLITE ? 'SUBSTR' : 'SUBSTRING');
        } elseif (in_array($up, ['CHR', 'CHAR'], true)) {
            $name = $d === SqlDialect::ACCESS ? 'Chr' : ($d === SqlDialect::POSTGRES ? 'CHR' : 'CHAR');
        }
        return $name . '(' . ($e->distinct ? 'DISTINCT ' : '') . implode(', ', $args) . ')';
    }

    private function caseExpr(SqlExpr $e): string
    {
        if ($this->d === SqlDialect::ACCESS) {
            // Access has no CASE: nested IIf()
            $out = $e->else !== null ? $this->expr($e->else) : 'Null';
            foreach (array_reverse($e->whens) as [$cond, $then]) {
                $test = $e->left !== null ? $this->expr($e->left) . ' = ' . $this->expr($cond) : $this->expr($cond);
                $out = 'IIf(' . $test . ', ' . $this->expr($then) . ', ' . $out . ')';
            }
            return $out;
        }
        $out = 'CASE' . ($e->left !== null ? ' ' . $this->expr($e->left) : '');
        foreach ($e->whens as [$cond, $then]) {
            $out .= ' WHEN ' . $this->expr($cond) . ' THEN ' . $this->expr($then);
        }
        return $out . ($e->else !== null ? ' ELSE ' . $this->expr($e->else) : '') . ' END';
    }

    /** SQL text written with [brackets] (what the platform builds) in the quoting of this dialect; text inside '...' is left alone. */
    private function requote(string $sql): string
    {
        if (SqlDialect::bracketNames($this->d) || strpos($sql, '[') === false) {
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
                $out .= '"' . str_replace('"', '""', substr($sql, $i + 1, $e - $i - 1)) . '"';
                $i = $e;
            } else {
                $out .= $c;
            }
        }
        return $out;
    }
}
