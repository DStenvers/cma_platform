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

    public function __construct(string $name = '', ?string $alias = null)
    {
        $this->name = $name;
        $this->alias = $alias;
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

    /** All tables of the FROM clause: the base table and the joined tables, in order. */
    public function tables(): array
    {
        $t = $this->from ? [$this->from] : [];
        foreach ($this->joins as $j) {
            $t[] = $j->table;
        }
        return $t;
    }
}
