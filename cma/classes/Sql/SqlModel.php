<?php
/**
 * The SQL processor's model: a SELECT statement cut into its parts.
 *
 * SqlSelect
 *   distinct, top, columns[SqlColumn], from (SqlTable) + joins[SqlJoin], where (SqlExpr), groupBy[SqlExpr], having, orderBy, limit/offset
 * SqlExpr is one small class for every expression node (column, literal, function, comparison, AND/OR, BETWEEN, IN, CASE, ...), so a
 * condition can be inspected, changed and written out again in any dialect (SqlRenderer).
 *
 * @package Cma\Sql
 */

declare(strict_types=1);

namespace Cma\Sql;

final class SqlExpr
{
    public const COLUMN = 'column';     // table?, name   (name '*' = star)
    public const STRING = 'string';     // value
    public const NUMBER = 'number';     // value (as written)
    public const DATE = 'date';         // value normalised to 'Y-m-d' or 'Y-m-d H:i:s'
    public const BOOL = 'bool';         // value 'true' | 'false'
    public const NULL = 'null';
    public const PARAM = 'param';       // value (@name, :name, ?)
    public const FUNC = 'func';         // name, args[], distinct
    public const BINARY = 'binary';     // op (AND, OR, =, <>, <, >, <=, >=, LIKE, NOT LIKE, +, -, *, /, %, &, ||), left, right
    public const NOT = 'not';           // left
    public const NEG = 'neg';           // left (unary minus)
    public const PAREN = 'paren';       // left
    public const BETWEEN = 'between';   // left, low, high, not
    public const IN = 'in';             // left, args[] | select, not
    public const ISNULL = 'isnull';     // left, not
    public const CASE = 'case';         // left (operand?), whens[[cond, result]], else
    public const SUBQUERY = 'subquery'; // select
    public const EXISTS = 'exists';     // select, not (NOT EXISTS is NOT around an EXISTS)
    public const RAW = 'raw';           // value: SQL text that is written out as it is (already in the target dialect)

    public string $type;
    public ?string $value = null;
    public ?string $table = null;
    public ?string $name = null;
    public ?string $op = null;
    public ?SqlExpr $left = null;
    public ?SqlExpr $right = null;
    public ?SqlExpr $low = null;
    public ?SqlExpr $high = null;
    /** @var SqlExpr[] */
    public array $args = [];
    public bool $not = false;
    public bool $distinct = false;
    public ?SqlSelect $select = null;
    /** @var array<int, array{0:SqlExpr,1:SqlExpr}> */
    public array $whens = [];
    public ?SqlExpr $else = null;
    /** the name was written in brackets/quotes */
    public bool $quoted = false;

    public function __construct(string $type)
    {
        $this->type = $type;
    }

    public static function column(?string $table, string $name, bool $quoted = false): self
    {
        $e = new self(self::COLUMN);
        $e->table = $table;
        $e->name = $name;
        $e->quoted = $quoted;
        return $e;
    }

    public static function string(string $v): self
    {
        $e = new self(self::STRING);
        $e->value = $v;
        return $e;
    }

    public static function number(string $v): self
    {
        $e = new self(self::NUMBER);
        $e->value = $v;
        return $e;
    }

    public static function date(string $iso): self
    {
        $e = new self(self::DATE);
        $e->value = $iso;
        return $e;
    }

    public static function raw(string $sql): self
    {
        $e = new self(self::RAW);
        $e->value = $sql;
        return $e;
    }

    public static function binary(string $op, SqlExpr $l, SqlExpr $r): self
    {
        $e = new self(self::BINARY);
        $e->op = strtoupper($op) === $op ? $op : strtoupper($op);
        $e->left = $l;
        $e->right = $r;
        return $e;
    }

    public static function paren(SqlExpr $inner): self
    {
        $e = new self(self::PAREN);
        $e->left = $inner;
        return $e;
    }

    public static function func(string $name, array $args = [], bool $distinct = false): self
    {
        $e = new self(self::FUNC);
        $e->name = $name;
        $e->args = $args;
        $e->distinct = $distinct;
        return $e;
    }

    // ---------- building without SQL text ----------

    /** A column from "name" or "table.name" (use the two-argument column() for a name that contains a dot). */
    public static function col(string $ref): self
    {
        $pos = strrpos($ref, '.');
        return $pos === false ? self::column(null, $ref) : self::column(substr($ref, 0, $pos), substr($ref, $pos + 1));
    }

    /** A PHP value as a literal: int/float -> number, string -> text, bool, null, DateTimeInterface -> date (with a time when it has one). */
    public static function value($v): self
    {
        if ($v instanceof self) {
            return $v;
        }
        if ($v === null) {
            return new self(self::NULL);
        }
        if (is_bool($v)) {
            $e = new self(self::BOOL);
            $e->value = $v ? 'true' : 'false';
            return $e;
        }
        if (is_int($v) || is_float($v)) {
            return self::number(rtrim(rtrim(number_format((float) $v, 10, '.', ''), '0'), '.') ?: '0');
        }
        if ($v instanceof \DateTimeInterface) {
            return self::date($v->format($v->format('H:i:s') === '00:00:00' ? 'Y-m-d' : 'Y-m-d H:i:s'));
        }
        return self::string((string) $v);
    }

    /** column <op> value, e.g. compare('tblKlant.Plaats', '=', 'Utrecht'). $left may be an SqlExpr or a "table.column" text. */
    public static function compare($left, string $op, $right): self
    {
        return self::binary($op, is_string($left) ? self::col($left) : $left, self::value($right));
    }

    public static function eq($left, $right): self
    {
        return self::compare($left, '=', $right);
    }

    public static function like($left, string $pattern, bool $not = false): self
    {
        return self::binary($not ? 'NOT LIKE' : 'LIKE', is_string($left) ? self::col($left) : $left, self::string($pattern));
    }

    public static function between($left, $low, $high, bool $not = false): self
    {
        $e = new self(self::BETWEEN);
        $e->left = is_string($left) ? self::col($left) : $left;
        $e->low = self::value($low);
        $e->high = self::value($high);
        $e->not = $not;
        return $e;
    }

    /** column IN (v1, v2, ...) */
    public static function in($left, array $values, bool $not = false): self
    {
        $e = new self(self::IN);
        $e->left = is_string($left) ? self::col($left) : $left;
        $e->args = array_map(fn($v) => self::value($v), $values);
        $e->not = $not;
        return $e;
    }

    public static function isNull($left, bool $not = false): self
    {
        $e = new self(self::ISNULL);
        $e->left = is_string($left) ? self::col($left) : $left;
        $e->not = $not;
        return $e;
    }

    /** a AND b AND c ... (null parts are skipped; an OR inside is wrapped in brackets). Null when nothing is left. */
    public static function all(?self ...$parts): ?self
    {
        return self::chain('AND', $parts);
    }

    /** a OR b OR c ... (null parts are skipped). Null when nothing is left. */
    public static function any(?self ...$parts): ?self
    {
        return self::chain('OR', $parts);
    }

    private static function chain(string $op, array $parts): ?self
    {
        $out = null;
        foreach ($parts as $p) {
            if ($p === null) {
                continue;
            }
            if ($op === 'AND' && $p->type === self::BINARY && $p->op === 'OR') {
                $p = self::paren($p);
            }
            $out = $out === null ? $p : self::binary($op, $out, $p);
        }
        return $out;
    }

    /** Wrap this expression in brackets. */
    public function bracketed(): self
    {
        return self::paren($this);
    }

    /** Call $fn for this expression and every expression below it (not into subqueries). */
    public function walk(callable $fn): void
    {
        $fn($this);
        foreach ([$this->left, $this->right, $this->low, $this->high, $this->else] as $c) {
            if ($c !== null) {
                $c->walk($fn);
            }
        }
        foreach ($this->args as $a) {
            $a->walk($fn);
        }
        foreach ($this->whens as [$w, $r]) {
            $w->walk($fn);
            $r->walk($fn);
        }
    }

    /** Names (lower case) of the tables this expression refers to through a qualified column. */
    public function tableRefs(): array
    {
        $out = [];
        $this->walk(function (SqlExpr $e) use (&$out) {
            if ($e->type === self::COLUMN && $e->table !== null && $e->table !== '') {
                $out[strtolower($e->table)] = true;
            }
        });
        return array_keys($out);
    }

    /** True for an aggregate function call (COUNT, SUM, AVG, MIN, MAX, FIRST, LAST). */
    public function isAggregate(): bool
    {
        return $this->type === self::FUNC && in_array(strtoupper((string) $this->name), ['COUNT', 'SUM', 'AVG', 'MIN', 'MAX', 'FIRST', 'LAST', 'STDEV', 'VAR'], true);
    }

    /** Does this expression contain an aggregate function anywhere? */
    public function containsAggregate(): bool
    {
        if ($this->isAggregate()) {
            return true;
        }
        foreach ([$this->left, $this->right, $this->low, $this->high, $this->else] as $c) {
            if ($c !== null && $c->containsAggregate()) {
                return true;
            }
        }
        foreach ($this->args as $a) {
            if ($a->containsAggregate()) {
                return true;
            }
        }
        foreach ($this->whens as [$w, $t]) {
            if ($w->containsAggregate() || $t->containsAggregate()) {
                return true;
            }
        }
        return false;
    }
}

final class SqlColumn
{
    public SqlExpr $expr;
    public ?string $alias;

    public function __construct(SqlExpr $expr, ?string $alias = null)
    {
        $this->expr = $expr;
        $this->alias = $alias;
    }
}

final class SqlTable
{
    public string $name = '';
    public ?string $schema = null;
    public ?string $alias = null;
    /** a derived table: FROM (SELECT ...) */
    public ?SqlSelect $subquery = null;
    /** a group of joined tables on the right of a join: a LEFT JOIN (b INNER JOIN c ON ...) ON ... (what the Access query designer writes) */
    public ?SqlJoinGroup $group = null;

    public function __construct(string $name = '', ?string $alias = null)
    {
        $this->name = $name;
        $this->alias = $alias;
    }
}

/** A base table with its joins, used as one operand of a join. */
final class SqlJoinGroup
{
    public SqlTable $base;
    /** @var SqlJoin[] */
    public array $joins = [];

    public function __construct(SqlTable $base, array $joins = [])
    {
        $this->base = $base;
        $this->joins = $joins;
    }
}

final class SqlJoin
{
    public const INNER = 'INNER';
    public const LEFT = 'LEFT';
    public const RIGHT = 'RIGHT';
    public const FULL = 'FULL';
    public const CROSS = 'CROSS';

    public string $type;
    public SqlTable $table;
    public ?SqlExpr $on;
    /** written as `FROM a, b` instead of a JOIN */
    public bool $comma = false;

    public function __construct(string $type, SqlTable $table, ?SqlExpr $on = null)
    {
        $this->type = $type;
        $this->table = $table;
        $this->on = $on;
    }
}

/** UPDATE <table [joins]> SET col = value, ... [WHERE ...] */
final class SqlUpdate
{
    public SqlTable $table;
    /** @var SqlJoin[] (Access: UPDATE (a INNER JOIN b ON ..) SET ...) */
    public array $joins = [];
    /** @var array<int, array{0:SqlExpr,1:SqlExpr}> column, value */
    public array $sets = [];
    public ?SqlExpr $where = null;

    public function __construct(SqlTable $table)
    {
        $this->table = $table;
    }

    public static function table(string $name): self
    {
        return new self(new SqlTable($name));
    }

    /** Add an assignment: set('Naam', 'x') or set('tbl.Naam', SqlExpr). */
    public function set(string $column, $value): self
    {
        $this->sets[] = [SqlExpr::col($column), SqlExpr::value($value)];
        return $this;
    }

    public function where(?SqlExpr $e): self
    {
        $this->where = $e;
        return $this;
    }

    public function andWhere(SqlExpr $e): self
    {
        $this->where = SqlExpr::all($this->where, $e);
        return $this;
    }

    public function copy(): self
    {
        return unserialize(serialize($this));
    }

    /** @return SqlTable[] */
    public function tables(): array
    {
        $s = new SqlSelect();
        $s->from = $this->table;
        $s->joins = $this->joins;
        return $s->tables();
    }
}

/** DELETE [*] FROM <table [joins]> [WHERE ...] */
final class SqlDelete
{
    public SqlTable $table;
    /** @var SqlJoin[] */
    public array $joins = [];
    public ?SqlExpr $where = null;

    public function __construct(SqlTable $table)
    {
        $this->table = $table;
    }

    public static function from(string $name): self
    {
        return new self(new SqlTable($name));
    }

    public function where(?SqlExpr $e): self
    {
        $this->where = $e;
        return $this;
    }

    public function andWhere(SqlExpr $e): self
    {
        $this->where = SqlExpr::all($this->where, $e);
        return $this;
    }

    public function copy(): self
    {
        return unserialize(serialize($this));
    }

    /** @return SqlTable[] */
    public function tables(): array
    {
        $s = new SqlSelect();
        $s->from = $this->table;
        $s->joins = $this->joins;
        return $s->tables();
    }
}

final class SqlSelect
{
    /** '' | 'DISTINCT' | 'DISTINCTROW' */
    public string $distinct = '';
    public ?int $top = null;
    public bool $topPercent = false;
    /** @var SqlColumn[] empty = SELECT * */
    public array $columns = [];
    /** SELECT * written as such (columns stays empty) */
    public bool $star = false;
    public ?SqlTable $from = null;
    /** @var SqlJoin[] */
    public array $joins = [];
    public ?SqlExpr $where = null;
    /** @var SqlExpr[] */
    public array $groupBy = [];
    public ?SqlExpr $having = null;
    /** @var array<int, array{0:SqlExpr,1:string}> expression + 'ASC'|'DESC' */
    public array $orderBy = [];
    public ?int $limit = null;
    public ?int $offset = null;
    /** @var array<int, array{0:bool,1:SqlSelect}> UNION / UNION ALL with the next statements: [all, select] */
    public array $unions = [];

    // ---------- building and changing without SQL text ----------

    /** A new statement on a base table: SqlSelect::from('tblKlant')->column('tblKlant.Naam')->... */
    public static function from(string $table, ?string $alias = null): self
    {
        $s = new self();
        $s->from = new SqlTable($table, $alias);
        return $s;
    }

    /** Add a column: "table.column" or "column" text, or any SqlExpr (a function, a CASE, ...). */
    public function column($expr, ?string $alias = null): self
    {
        $this->star = false;
        $this->columns[] = new SqlColumn(is_string($expr) ? SqlExpr::col($expr) : $expr, $alias);
        return $this;
    }

    /** Add several columns: ['tblKlant.Naam', 'tblKlant.Plaats' => 'Woonplaats'] (a string key is the alias of the column). */
    public function columnsFrom(array $list): self
    {
        foreach ($list as $k => $v) {
            is_int($k) ? $this->column($v) : $this->column($k, (string) $v);
        }
        return $this;
    }

    /** Remove the column with this alias or, without an alias, this column name ("table.column" or "column"). Returns how many went. */
    public function removeColumn(string $aliasOrName): int
    {
        $before = count($this->columns);
        $this->columns = array_values(array_filter($this->columns, function (SqlColumn $c) use ($aliasOrName) {
            if ($c->alias !== null && strcasecmp($c->alias, $aliasOrName) === 0) {
                return false;
            }
            if ($c->expr->type === SqlExpr::COLUMN) {
                $full = ($c->expr->table !== null && $c->expr->table !== '' ? $c->expr->table . '.' : '') . $c->expr->name;
                return strcasecmp($full, $aliasOrName) !== 0 && ($c->alias !== null || strcasecmp((string) $c->expr->name, $aliasOrName) !== 0);
            }
            return true;
        }));
        return $before - count($this->columns);
    }

    public function clearColumns(): self
    {
        $this->columns = [];
        $this->star = false;
        return $this;
    }

    /** $distinct: true / 'DISTINCT', 'DISTINCTROW', or false / '' to switch it off. */
    public function distinct($distinct = true): self
    {
        $this->distinct = $distinct === true ? 'DISTINCT' : ($distinct ? strtoupper((string) $distinct) : '');
        return $this;
    }

    public function top(?int $n, bool $percent = false): self
    {
        $this->top = $n;
        $this->topPercent = $n !== null && $percent;
        return $this;
    }

    public function limit(?int $n, ?int $offset = null): self
    {
        $this->limit = $n;
        $this->offset = $offset;
        return $this;
    }

    /**
     * Join a table. $on is an SqlExpr, or the two column references to compare: joinTable('LEFT', 'tblOrder', 'tblKlant.ID', 'tblOrder.fkKlant').
     *
     * @param string|SqlExpr $left  "table.column" or the whole ON expression when $right is null
     */
    public function joinTable(string $type, string $table, $left, ?string $right = null, ?string $alias = null): self
    {
        $on = $right === null ? $left : SqlExpr::binary('=', SqlExpr::col($left), SqlExpr::col($right));
        $this->joins[] = new SqlJoin(strtoupper($type), new SqlTable($table, $alias), $on);
        return $this;
    }

    /** Remove the join(s) with this table (and nothing else). Returns how many went. */
    public function removeJoin(string $table): int
    {
        $before = count($this->joins);
        $this->joins = array_values(array_filter($this->joins, fn(SqlJoin $j) => strcasecmp($j->table->name, $table) !== 0));
        return $before - count($this->joins);
    }

    /** Replace the whole WHERE clause. */
    public function where(?SqlExpr $e): self
    {
        $this->where = $e;
        return $this;
    }

    /** Add a condition with AND (an OR already in the WHERE is put in brackets first). */
    public function andWhere(SqlExpr $e): self
    {
        $this->where = SqlExpr::all($this->where, $e);
        return $this;
    }

    /** Add a condition with OR. */
    public function orWhere(SqlExpr $e): self
    {
        $this->where = $this->where === null ? $e : SqlExpr::binary('OR', $this->where, $e);
        return $this;
    }

    /** @param string|SqlExpr $e */
    public function groupByColumn($e): self
    {
        $this->groupBy[] = is_string($e) ? SqlExpr::col($e) : $e;
        return $this;
    }

    public function having(?SqlExpr $e): self
    {
        $this->having = $e;
        return $this;
    }

    /** @param string|SqlExpr $e */
    public function orderByColumn($e, string $direction = 'ASC'): self
    {
        $this->orderBy[] = [is_string($e) ? SqlExpr::col($e) : $e, strtoupper($direction) === 'DESC' ? 'DESC' : 'ASC'];
        return $this;
    }

    public function clearOrderBy(): self
    {
        $this->orderBy = [];
        return $this;
    }

    /** The names of the tables in the FROM clause, in order. */
    public function tableNames(): array
    {
        return array_map(fn(SqlTable $t) => $t->name, $this->tables());
    }

    /** A deep copy: changing the copy never changes this statement. */
    public function copy(): self
    {
        return unserialize(serialize($this));
    }

    /** All tables of the FROM clause: the base table and the joined tables (also those inside a join group), in order. */
    public function tables(): array
    {
        $out = [];
        $add = function (SqlTable $t) use (&$out, &$add): void {
            if ($t->group !== null) {
                $add($t->group->base);
                foreach ($t->group->joins as $j) {
                    $add($j->table);
                }
                return;
            }
            $out[] = $t;
        };
        if ($this->from) {
            $add($this->from);
        }
        foreach ($this->joins as $j) {
            $add($j->table);
        }
        return $out;
    }
}
