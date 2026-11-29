<?php
/**
 * Parser for a SELECT statement: tokens in, an SqlSelect (the model) out.
 *
 * Recursive descent over the tokens from SqlTokenizer. Understands what the report designer and Access queries need: DISTINCT /
 * DISTINCTROW / TOP n [PERCENT], columns with expressions and aliases, FROM with nested join parentheses (the Access way) or plain
 * left-deep joins, comma joins, derived tables, WHERE / HAVING expressions (AND, OR, NOT, comparisons, LIKE, IN, BETWEEN, IS NULL,
 * functions, CASE, parameters), GROUP BY, ORDER BY and LIMIT / OFFSET.
 *
 * Also: joins with a group of tables on the right (a LEFT JOIN (b INNER JOIN c ON ..) ON ..), EXISTS / NOT EXISTS and UNION [ALL].
 *
 * What it does not do (it throws SqlParseException with the reason): INTERSECT / EXCEPT, WITH, SELECT ... INTO, and anything that is not
 * a SELECT.
 *
 * @package Cma\Sql
 */

declare(strict_types=1);

namespace Cma\Sql;

final class SqlSelectParser
{
    /** Words that end a column or a table: they are never an alias. */
    private const RESERVED = [
        'FROM', 'WHERE', 'GROUP', 'ORDER', 'HAVING', 'LIMIT', 'OFFSET', 'UNION', 'INTERSECT', 'EXCEPT', 'INTO',
        'JOIN', 'INNER', 'LEFT', 'RIGHT', 'FULL', 'CROSS', 'OUTER', 'ON', 'AND', 'OR', 'NOT', 'AS', 'SELECT',
        'ASC', 'DESC', 'BETWEEN', 'LIKE', 'ILIKE', 'IN', 'IS', 'WITH', 'FETCH', 'FOR', 'SET',
    ];

    /** @var SqlToken[] */
    private array $t;
    private int $i = 0;

    private function __construct(array $tokens)
    {
        $this->t = $tokens;
    }

    /**
     * @param bool $ansiQuotes "double quotes" are names (SQLite, PostgreSQL) instead of strings (Access)
     * @throws SqlParseException
     */
    public static function parse(string $sql, bool $ansiQuotes = false): SqlSelect
    {
        $p = new self(SqlTokenizer::tokenize($sql, $ansiQuotes));
        $select = $p->parseSelect();
        if ($p->peek()->is(SqlToken::PUNCT, ';')) {
            $p->i++;
        }
        if ($p->peek()->type !== SqlToken::EOF) {
            $v = $p->peek()->value;
            throw $p->err(in_array(strtoupper($v), ['INTERSECT', 'EXCEPT'], true)
                ? strtoupper($v) . ' wordt niet ondersteund' : "Onverwachte tekst '" . $v . "' na de query");
        }
        return $select;
    }

    /**
     * Parse a SELECT, an UPDATE or a DELETE.
     *
     * @return SqlSelect|SqlUpdate|SqlDelete
     * @throws SqlParseException
     */
    public static function parseStatement(string $sql, bool $ansiQuotes = false)
    {
        $p = new self(SqlTokenizer::tokenize($sql, $ansiQuotes));
        if ($p->isWord('UPDATE')) {
            $stmt = $p->parseUpdate();
        } elseif ($p->isWord('DELETE')) {
            $stmt = $p->parseDelete();
        } else {
            return self::parse($sql, $ansiQuotes);
        }
        if ($p->peek()->is(SqlToken::PUNCT, ';')) {
            $p->i++;
        }
        if ($p->peek()->type !== SqlToken::EOF) {
            throw $p->err("Onverwachte tekst '" . $p->peek()->value . "' na de opdracht");
        }
        return $stmt;
    }

    private function parseUpdate(): SqlUpdate
    {
        $this->expectWord('UPDATE');
        [$base, $joins] = $this->parseFromExpr();
        $u = new SqlUpdate($base);
        $u->joins = $joins;
        $this->expectWord('SET');
        do {
            $col = $this->parseColumnRef();
            $tok = $this->next();
            if (!($tok->type === SqlToken::OP && $tok->value === '=')) {
                throw new SqlParseException("Verwacht '=' in de SET maar vond '" . $tok->value . "'", $tok->pos);
            }
            if ($this->valueMissing()) {
                throw $this->err('Lege waarde: bij SET ' . $this->describe($col) . ' ontbreekt de nieuwe waarde.', 'empty_operand');
            }
            $u->sets[] = [$col, $this->parseExpr()];
        } while ($this->acceptPunct(','));
        if ($this->acceptWord('WHERE')) {
            $u->where = $this->parseExpr();
        }
        return $u;
    }

    private function parseDelete(): SqlDelete
    {
        $this->expectWord('DELETE');
        // DELETE * FROM t / DELETE t.* FROM t INNER JOIN ... (Access)
        if ($this->peek()->is(SqlToken::OP, '*')) {
            $this->i++;
        } elseif (!$this->isWord('FROM')) {
            $this->parseColumnRef();
        }
        $this->expectWord('FROM');
        [$base, $joins] = $this->parseFromExpr();
        $d = new SqlDelete($base);
        $d->joins = $joins;
        if ($this->acceptWord('WHERE')) {
            $d->where = $this->parseExpr();
        }
        return $d;
    }

    // ---------- token helpers ----------

    /** An exception that carries the position of the token being looked at. */
    private function err(string $message, string $reason = 'syntax'): SqlParseException
    {
        return new SqlParseException($message, $this->peek()->pos, $reason);
    }

    /** Is there nothing where a value should stand (the end, a closing bracket, a comma, or the next keyword)? */
    private function valueMissing(): bool
    {
        $t = $this->peek();
        if ($t->type === SqlToken::EOF || ($t->type === SqlToken::PUNCT && in_array($t->value, [')', ',', ';'], true))) {
            return true;
        }
        return $t->type === SqlToken::WORD && in_array(strtoupper($t->value), ['AND', 'OR', 'ORDER', 'GROUP', 'HAVING', 'WHERE', 'LIMIT', 'UNION', 'FROM', 'SET', 'THEN', 'ELSE', 'END'], true);
    }

    /** The column a comparison belongs to, for the message ("kolom X"). */
    private function describe(SqlExpr $l): string
    {
        return $l->type === SqlExpr::COLUMN ? ($l->table ? $l->table . '.' : '') . $l->name : 'de linkerkant';
    }

    private function peek(int $ahead = 0): SqlToken
    {
        return $this->t[min($this->i + $ahead, count($this->t) - 1)];
    }

    private function next(): SqlToken
    {
        $tok = $this->peek();
        if ($tok->type !== SqlToken::EOF) {
            $this->i++;
        }
        return $tok;
    }

    private function isWord(string $kw, int $ahead = 0): bool
    {
        return $this->peek($ahead)->isWord($kw);
    }

    private function acceptWord(string $kw): bool
    {
        if ($this->isWord($kw)) {
            $this->i++;
            return true;
        }
        return false;
    }

    private function expectWord(string $kw): void
    {
        if (!$this->acceptWord($kw)) {
            throw $this->err("Verwacht '" . $kw . "' maar vond '" . $this->peek()->value . "'");
        }
    }

    private function acceptPunct(string $p): bool
    {
        if ($this->peek()->is(SqlToken::PUNCT, $p)) {
            $this->i++;
            return true;
        }
        return false;
    }

    private function expectPunct(string $p): void
    {
        if (!$this->acceptPunct($p)) {
            throw $this->err("Verwacht '" . $p . "' maar vond '" . ($this->peek()->type === SqlToken::EOF ? 'het einde' : $this->peek()->value) . "'");
        }
    }

    private function isReserved(SqlToken $tok): bool
    {
        return $tok->type === SqlToken::WORD && in_array(strtoupper($tok->value), self::RESERVED, true);
    }

    // ---------- SELECT ----------

    /** A SELECT with the statements UNIONed to it. */
    private function parseSelect(): SqlSelect
    {
        $s = $this->parseSelectCore();
        while ($this->acceptWord('UNION')) {
            $all = $this->acceptWord('ALL');
            if (!$all) {
                $this->acceptWord('DISTINCT');
            }
            $s->unions[] = [$all, $this->parseSelectCore()];
        }
        return $s;
    }

    private function parseSelectCore(): SqlSelect
    {
        $this->expectWord('SELECT');
        $s = new SqlSelect();

        if ($this->acceptWord('DISTINCTROW')) {
            $s->distinct = 'DISTINCTROW';
        } elseif ($this->acceptWord('DISTINCT')) {
            $s->distinct = 'DISTINCT';
        } else {
            $this->acceptWord('ALL');
        }
        if ($this->acceptWord('TOP')) {
            $n = $this->next();
            if ($n->type !== SqlToken::NUMBER || !ctype_digit($n->value)) {
                throw $this->err('Na TOP hoort een geheel getal');
            }
            $s->top = (int) $n->value;
            $s->topPercent = $this->acceptWord('PERCENT');
        }

        // columns
        if ($this->peek()->is(SqlToken::OP, '*') && !$this->peek(1)->is(SqlToken::PUNCT, '.')) {
            $this->i++;
            $s->star = true;
        } else {
            do {
                $s->columns[] = $this->parseColumn();
            } while ($this->acceptPunct(','));
        }

        if ($this->acceptWord('FROM')) {
            [$base, $joins] = $this->parseFromExpr();
            $s->from = $base;
            $s->joins = $joins;
        }
        if ($this->acceptWord('WHERE')) {
            $s->where = $this->parseExpr();
        }
        if ($this->isWord('GROUP') && $this->isWord('BY', 1)) {
            $this->i += 2;
            do {
                $s->groupBy[] = $this->parseExpr();
            } while ($this->acceptPunct(','));
        }
        if ($this->acceptWord('HAVING')) {
            $s->having = $this->parseExpr();
        }
        if ($this->isWord('ORDER') && $this->isWord('BY', 1)) {
            $this->i += 2;
            do {
                $e = $this->parseExpr();
                $dir = 'ASC';
                if ($this->acceptWord('DESC')) {
                    $dir = 'DESC';
                } else {
                    $this->acceptWord('ASC');
                }
                $s->orderBy[] = [$e, $dir];
            } while ($this->acceptPunct(','));
        }
        if ($this->acceptWord('LIMIT')) {
            $s->limit = $this->parseInt('LIMIT');
            if ($this->acceptWord('OFFSET')) {
                $s->offset = $this->parseInt('OFFSET');
            }
        } elseif ($this->acceptWord('OFFSET')) {
            $s->offset = $this->parseInt('OFFSET');
        }
        return $s;
    }

    private function parseInt(string $what): int
    {
        $n = $this->next();
        if ($n->type !== SqlToken::NUMBER || !ctype_digit($n->value)) {
            throw $this->err('Na ' . $what . ' hoort een geheel getal');
        }
        return (int) $n->value;
    }

    private function parseColumn(): SqlColumn
    {
        $expr = $this->parseExpr();
        $alias = null;
        if ($this->acceptWord('AS')) {
            $alias = $this->parseAliasName();
        } else {
            $n = $this->peek();
            if (($n->type === SqlToken::WORD && !$this->isReserved($n)) || $n->type === SqlToken::QIDENT) {
                $alias = $this->parseAliasName();
            }
        }
        return new SqlColumn($expr, $alias);
    }

    private function parseAliasName(): string
    {
        $n = $this->next();
        if (in_array($n->type, [SqlToken::WORD, SqlToken::QIDENT, SqlToken::DQSTRING, SqlToken::STRING], true)) {
            return $n->value;
        }
        throw $this->err("Verwacht een naam na AS maar vond '" . $n->value . "'");
    }

    // ---------- FROM ----------

    /** @return array{0:SqlTable,1:SqlJoin[]} */
    private function parseFromExpr(): array
    {
        [$base, $joins] = $this->parseFromPrimary();
        while (true) {
            if ($this->acceptPunct(',')) {
                [$tbl, $inner] = $this->parseFromPrimary();
                if ($inner) {
                    throw $this->err('Een tabelgroep na een komma wordt niet ondersteund');
                }
                $j = new SqlJoin(SqlJoin::CROSS, $tbl);
                $j->comma = true;
                $joins[] = $j;
                continue;
            }
            $type = $this->parseJoinType();
            if ($type === null) {
                break;
            }
            [$tbl, $inner] = $this->parseFromPrimary();
            if ($inner) {
                // a LEFT JOIN (b INNER JOIN c ON ...) ON ...: the group stays one operand of this join
                $group = new SqlTable();
                $group->group = new SqlJoinGroup($tbl, $inner);
                $tbl = $group;
            }
            $on = null;
            if ($type !== SqlJoin::CROSS) {
                $this->expectWord('ON');
                $on = $this->parseExpr();
            }
            $joins[] = new SqlJoin($type, $tbl, $on);
        }
        return [$base, $joins];
    }

    private function parseJoinType(): ?string
    {
        foreach (['INNER' => SqlJoin::INNER, 'LEFT' => SqlJoin::LEFT, 'RIGHT' => SqlJoin::RIGHT, 'FULL' => SqlJoin::FULL, 'CROSS' => SqlJoin::CROSS] as $w => $type) {
            if ($this->isWord($w)) {
                $this->i++;
                $this->acceptWord('OUTER');
                $this->expectWord('JOIN');
                return $type;
            }
        }
        if ($this->acceptWord('JOIN')) {
            return SqlJoin::INNER;
        }
        return null;
    }

    /** A table, a derived table, or a parenthesised group of joins (flattened: Access writes `((a JOIN b ON ..) JOIN c ON ..)`). */
    private function parseFromPrimary(): array
    {
        if ($this->peek()->is(SqlToken::PUNCT, '(')) {
            if ($this->isWord('SELECT', 1)) {
                $this->i++;
                $sub = $this->parseSelect();
                $this->expectPunct(')');
                $tbl = new SqlTable();
                $tbl->subquery = $sub;
                $tbl->alias = $this->parseTableAlias();
                return [$tbl, []];
            }
            $this->i++;
            [$base, $joins] = $this->parseFromExpr();
            $this->expectPunct(')');
            return [$base, $joins];
        }
        $name = $this->parseName();
        $tbl = new SqlTable($name[count($name) - 1]);
        if (count($name) > 1) {
            $tbl->schema = $name[count($name) - 2];
        }
        $tbl->alias = $this->parseTableAlias();
        return [$tbl, []];
    }

    private function parseTableAlias(): ?string
    {
        if ($this->acceptWord('AS')) {
            return $this->parseAliasName();
        }
        $n = $this->peek();
        if (($n->type === SqlToken::WORD && !$this->isReserved($n)) || $n->type === SqlToken::QIDENT) {
            $this->i++;
            return $n->value;
        }
        return null;
    }

    /** @return string[] the parts of a (dotted) name */
    private function parseName(): array
    {
        $parts = [];
        do {
            $n = $this->next();
            if ($n->type !== SqlToken::WORD && $n->type !== SqlToken::QIDENT && $n->type !== SqlToken::DQSTRING) {
                throw $this->err("Verwacht een naam maar vond '" . ($n->type === SqlToken::EOF ? 'het einde' : $n->value) . "'");
            }
            $parts[] = $n->value;
        } while ($this->peek()->is(SqlToken::PUNCT, '.') && $this->peek(1)->type !== SqlToken::EOF && ++$this->i);
        return $parts;
    }

    // ---------- expressions ----------

    public function parseExpr(): SqlExpr
    {
        return $this->parseOr();
    }

    private function parseOr(): SqlExpr
    {
        $l = $this->parseAnd();
        while ($this->acceptWord('OR')) {
            $l = SqlExpr::binary('OR', $l, $this->parseAnd());
        }
        return $l;
    }

    private function parseAnd(): SqlExpr
    {
        $l = $this->parseNot();
        while ($this->acceptWord('AND')) {
            $l = SqlExpr::binary('AND', $l, $this->parseNot());
        }
        return $l;
    }

    private function parseNot(): SqlExpr
    {
        if ($this->isWord('NOT') && !$this->isWord('LIKE', 1) && !$this->isWord('ILIKE', 1) && !$this->isWord('IN', 1) && !$this->isWord('BETWEEN', 1)) {
            $this->i++;
            $e = new SqlExpr(SqlExpr::NOT);
            $e->left = $this->parseNot();
            return $e;
        }
        return $this->parseComparison();
    }

    private function parseComparison(): SqlExpr
    {
        $l = $this->parseAdditive();
        $tok = $this->peek();

        if ($tok->type === SqlToken::OP && in_array($tok->value, ['=', '<>', '<', '>', '<=', '>='], true)) {
            $this->i++;
            // `WHERE ID = ` (an empty PHP variable inlined): refused with the reason, since the statement would otherwise be cut short or,
            // in a loose database, applied to a whole table
            if ($this->valueMissing()) {
                throw $this->err("Lege waarde: na '" . $tok->value . "' ontbreekt een waarde (" . $this->describe($l) . ').', 'empty_operand');
            }
            return SqlExpr::binary($tok->value, $l, $this->parseAdditive());
        }
        if ($this->isWord('IS')) {
            $this->i++;
            $e = new SqlExpr(SqlExpr::ISNULL);
            $e->left = $l;
            $e->not = $this->acceptWord('NOT');
            $this->expectWord('NULL');
            return $e;
        }
        $not = false;
        if ($this->isWord('NOT') && ($this->isWord('LIKE', 1) || $this->isWord('ILIKE', 1) || $this->isWord('IN', 1) || $this->isWord('BETWEEN', 1))) {
            $this->i++;
            $not = true;
        }
        if ($this->acceptWord('LIKE') || $this->acceptWord('ILIKE')) {
            if ($this->valueMissing()) {
                throw $this->err('Lege waarde: na LIKE ontbreekt een patroon (' . $this->describe($l) . ').', 'empty_operand');
            }
            return SqlExpr::binary($not ? 'NOT LIKE' : 'LIKE', $l, $this->parseAdditive());
        }
        if ($this->acceptWord('BETWEEN')) {
            $e = new SqlExpr(SqlExpr::BETWEEN);
            $e->left = $l;
            $e->not = $not;
            if ($this->valueMissing()) {
                throw $this->err('Lege waarde: na BETWEEN ontbreekt de ondergrens (' . $this->describe($l) . ').', 'empty_operand');
            }
            $e->low = $this->parseAdditive();
            $this->expectWord('AND');
            if ($this->valueMissing()) {
                throw $this->err('Lege waarde: na BETWEEN ... AND ontbreekt de bovengrens (' . $this->describe($l) . ').', 'empty_operand');
            }
            $e->high = $this->parseAdditive();
            return $e;
        }
        if ($this->acceptWord('IN')) {
            $e = new SqlExpr(SqlExpr::IN);
            $e->left = $l;
            $e->not = $not;
            $this->expectPunct('(');
            if ($this->peek()->is(SqlToken::PUNCT, ')') || $this->peek()->is(SqlToken::PUNCT, ',')) {
                throw $this->err('Lege lijst: IN () zonder waarden (' . $this->describe($l) . ').', 'empty_in_list');
            }
            if ($this->isWord('SELECT')) {
                $e->select = $this->parseSelect();
            } else {
                do {
                    $e->args[] = $this->parseExpr();
                } while ($this->acceptPunct(','));
            }
            $this->expectPunct(')');
            return $e;
        }
        return $l;
    }

    private function parseAdditive(): SqlExpr
    {
        $l = $this->parseMultiplicative();
        while (true) {
            $tok = $this->peek();
            if ($tok->type === SqlToken::OP && in_array($tok->value, ['+', '-', '&', '||'], true)) {
                $this->i++;
                $l = SqlExpr::binary($tok->value, $l, $this->parseMultiplicative());
                continue;
            }
            return $l;
        }
    }

    private function parseMultiplicative(): SqlExpr
    {
        $l = $this->parseUnary();
        while (true) {
            $tok = $this->peek();
            if ($tok->type === SqlToken::OP && in_array($tok->value, ['*', '/', '%'], true)) {
                $this->i++;
                $l = SqlExpr::binary($tok->value, $l, $this->parseUnary());
                continue;
            }
            if ($this->isWord('MOD')) {
                $this->i++;
                $l = SqlExpr::binary('MOD', $l, $this->parseUnary());
                continue;
            }
            return $l;
        }
    }

    private function parseUnary(): SqlExpr
    {
        if ($this->peek()->is(SqlToken::OP, '-')) {
            $this->i++;
            $e = new SqlExpr(SqlExpr::NEG);
            $e->left = $this->parseUnary();
            return $e;
        }
        if ($this->peek()->is(SqlToken::OP, '+')) {
            $this->i++;
        }
        return $this->parsePrimary();
    }

    private function parsePrimary(): SqlExpr
    {
        // dbo.instr(...): a SQL Server schema in front of a function; the function is what counts
        if ($this->peek()->type === SqlToken::WORD && strcasecmp($this->peek()->value, 'dbo') === 0
            && $this->peek(1)->is(SqlToken::PUNCT, '.') && $this->peek(2)->type === SqlToken::WORD && $this->peek(3)->is(SqlToken::PUNCT, '(')) {
            $this->i += 2;
        }
        $tok = $this->peek();
        switch ($tok->type) {
            case SqlToken::NUMBER:
                $this->i++;
                return SqlExpr::number($tok->value);
            case SqlToken::DQSTRING:
                // "t"."c" is a name even where "text" is a string
                if ($this->peek(1)->is(SqlToken::PUNCT, '.')) {
                    return $this->parseColumnRef();
                }
                $this->i++;
                return SqlExpr::string($tok->value);
            case SqlToken::STRING:
                $this->i++;
                return SqlExpr::string($tok->value);
            case SqlToken::DATE:
                $this->i++;
                return SqlExpr::date(self::normalizeDate($tok->value));
            case SqlToken::PARAM:
                $this->i++;
                $e = new SqlExpr(SqlExpr::PARAM);
                $e->value = $tok->value;
                return $e;
            case SqlToken::PUNCT:
                if ($tok->value === '(') {
                    $this->i++;
                    if ($this->isWord('SELECT')) {
                        $e = new SqlExpr(SqlExpr::SUBQUERY);
                        $e->select = $this->parseSelect();
                        $this->expectPunct(')');
                        return $e;
                    }
                    $inner = $this->parseExpr();
                    $this->expectPunct(')');
                    return SqlExpr::paren($inner);
                }
                break;
            case SqlToken::QIDENT:
                return $this->parseColumnRef();
            case SqlToken::WORD:
                return $this->parseWordExpr($tok);
        }
        throw $this->err("Onverwacht '" . ($tok->type === SqlToken::EOF ? 'einde van de query' : $tok->value) . "' in een uitdrukking");
    }

    private function parseWordExpr(SqlToken $tok): SqlExpr
    {
        $up = strtoupper($tok->value);
        if ($up === 'NULL') {
            $this->i++;
            return new SqlExpr(SqlExpr::NULL);
        }
        if ($up === 'TRUE' || $up === 'FALSE') {
            $this->i++;
            $e = new SqlExpr(SqlExpr::BOOL);
            $e->value = strtolower($up);
            return $e;
        }
        if ($up === 'CASE') {
            return $this->parseCase();
        }
        // typed literals: INTERVAL '1 day', TIMESTAMP '2026-01-01 10:00', DATE '2026-01-01' (kept as written)
        if (in_array($up, ['INTERVAL', 'TIMESTAMP', 'DATE', 'TIME'], true) && $this->peek(1)->type === SqlToken::STRING) {
            $this->i++;
            $lit = $this->next();
            return SqlExpr::raw(strtoupper($tok->value) . " '" . str_replace("'", "''", $lit->value) . "'");
        }
        // CURRENT_DATE / CURRENT_TIMESTAMP are written without brackets
        if (in_array($up, ['CURRENT_DATE', 'CURRENT_TIMESTAMP', 'CURRENT_TIME', 'LOCALTIMESTAMP', 'LOCALTIME'], true) && !$this->peek(1)->is(SqlToken::PUNCT, '(')) {
            $this->i++;
            return SqlExpr::func($up);
        }
        if ($up === 'EXISTS') {
            $this->i++;
            $this->expectPunct('(');
            $e = new SqlExpr(SqlExpr::EXISTS);
            $e->select = $this->parseSelect();
            $this->expectPunct(')');
            return $e;
        }
        // Left( and Right( are functions (Access); Left JOIN / Right JOIN are joins, which is told apart by the bracket
        $isFunctionCall = $this->peek(1)->is(SqlToken::PUNCT, '(');
        if ($this->isReserved($tok) && !($isFunctionCall && in_array($up, ['LEFT', 'RIGHT'], true))) {
            throw $this->err("Onverwacht '" . $tok->value . "' in een uitdrukking");
        }
        if ($isFunctionCall && $up === 'CAST') {
            // CAST(expr AS type): the type is kept as written (VARCHAR(10), DOUBLE PRECISION, ...)
            $this->i += 2;
            $f = SqlExpr::func($tok->value);
            $f->args[] = $this->parseExpr();
            $this->expectWord('AS');
            $type = '';
            $depth = 0;
            while (!($depth === 0 && $this->peek()->is(SqlToken::PUNCT, ')')) && $this->peek()->type !== SqlToken::EOF) {
                $x = $this->next();
                $depth += $x->is(SqlToken::PUNCT, '(') ? 1 : ($x->is(SqlToken::PUNCT, ')') ? -1 : 0);
                $type .= ($type !== '' && $x->type === SqlToken::WORD ? ' ' : '') . $x->value;
            }
            $this->expectPunct(')');
            $f->args[] = SqlExpr::raw($type);
            return $f;
        }
        if ($isFunctionCall && $up === 'EXTRACT') {
            // EXTRACT(YEAR FROM expr)
            $this->i += 2;
            $f = SqlExpr::func($tok->value);
            $f->args[] = SqlExpr::raw(strtoupper($this->next()->value));
            $this->expectWord('FROM');
            $f->args[] = $this->parseExpr();
            $this->expectPunct(')');
            return $f;
        }
        if ($isFunctionCall) {
            $this->i += 2;
            $f = SqlExpr::func($tok->value);
            if ($this->peek()->is(SqlToken::OP, '*')) {
                $this->i++;
                $f->args[] = SqlExpr::column(null, '*');
            } elseif (!$this->peek()->is(SqlToken::PUNCT, ')')) {
                // DATEADD(day, 7, x) (SQL Server): the first argument is a date part, not a column
                if (in_array($up, ['DATEADD', 'DATEDIFF', 'DATEPART', 'DATENAME', 'DATETRUNC'], true)
                    && $this->peek()->type === SqlToken::WORD && $this->peek(1)->is(SqlToken::PUNCT, ',')) {
                    $f->args[] = SqlExpr::raw($this->next()->value);
                    $this->i++;
                }
                $f->distinct = $this->acceptWord('DISTINCT');
                do {
                    $f->args[] = $this->parseExpr();
                } while ($this->acceptPunct(','));
            }
            $this->expectPunct(')');
            return $f;
        }
        return $this->parseColumnRef();
    }

    private function parseCase(): SqlExpr
    {
        $this->expectWord('CASE');
        $e = new SqlExpr(SqlExpr::CASE);
        if (!$this->isWord('WHEN')) {
            $e->left = $this->parseExpr();
        }
        while ($this->acceptWord('WHEN')) {
            $cond = $this->parseExpr();
            $this->expectWord('THEN');
            $e->whens[] = [$cond, $this->parseExpr()];
        }
        if ($this->acceptWord('ELSE')) {
            $e->else = $this->parseExpr();
        }
        $this->expectWord('END');
        return $e;
    }

    private function parseColumnRef(): SqlExpr
    {
        $parts = [];
        $quoted = false;
        do {
            $n = $this->next();
            if ($n->type === SqlToken::OP && $n->value === '*') {
                $parts[] = '*';
                break;
            }
            if ($n->type !== SqlToken::WORD && $n->type !== SqlToken::QIDENT && $n->type !== SqlToken::DQSTRING) {
                throw $this->err("Verwacht een kolomnaam maar vond '" . $n->value . "'");
            }
            $quoted = $quoted || $n->type !== SqlToken::WORD;
            $parts[] = $n->value;
        } while ($this->peek()->is(SqlToken::PUNCT, '.') && ++$this->i);
        $name = $parts[count($parts) - 1];
        $table = count($parts) > 1 ? $parts[count($parts) - 2] : null;
        return SqlExpr::column($table, $name, $quoted);
    }

    /** #11/28/2026#, #2026-11-28#, #11/28/2026 14:30:00# -> 'Y-m-d' or 'Y-m-d H:i:s' */
    public static function normalizeDate(string $raw): string
    {
        $raw = trim($raw);
        // Access reads #01-02-2026# as January 2 (month first), with slashes or hyphens, and so did processSQL() always. Only when the first
        // number cannot be a month (#15-02-2026#) is it the day: Access would refuse that one, here it is the Dutch writing of the date.
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d', 'm/d/Y H:i:s', 'm/d/Y H:i', 'm/d/Y', 'm-d-Y H:i:s', 'm-d-Y H:i', 'm-d-Y',
            'd-m-Y H:i:s', 'd-m-Y H:i', 'd-m-Y', 'd/m/Y H:i:s', 'd/m/Y H:i', 'd/m/Y'] as $fmt) {
            $d = \DateTime::createFromFormat('!' . $fmt, $raw);
            $err = \DateTime::getLastErrors();
            if ($d !== false && (!$err || ($err['warning_count'] === 0 && $err['error_count'] === 0))) {
                return strpos($fmt, 'H') !== false ? $d->format('Y-m-d H:i:s') : $d->format('Y-m-d');
            }
        }
        throw new SqlParseException("Onbekende datum '" . $raw . "'");
    }
}
