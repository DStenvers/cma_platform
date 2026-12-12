<?php
/**
 * Rewrites of a parsed statement that keep what it does to the data and avoid work.
 *
 * skipUnchangedRows(): `UPDATE t SET a = 1 WHERE id = 5` writes row 5 even when a already is 1. Adding the check that a row really changes,
 * `... WHERE id = 5 AND (a <> 1 OR a IS NULL)`, leaves those rows alone: no write, no lock held for it, no change for a trigger, replication
 * or an audit trail to see. The row ends up the same either way; what differs is the number of rows the database reports as affected, which
 * is now the number that changed instead of the number that matched. A caller that reads "0 rows" as "the id does not exist" must not use this.
 *
 * Done carefully:
 *  - `col <> v` is unknown (not true) for a NULL col, so a NULL col needs `OR col IS NULL`; setting a column TO NULL needs `col IS NOT NULL`.
 *  - Only a plain value is checked (number, date, boolean, NULL, text). `SET a = a + 1`, `SET a = b` or a parameter always may change the
 *    row, so a statement with one of those is left exactly as it is (the check would have to be "true").
 *  - Text: Access and SQL Server compare text without regard to case, so changing 'abc' into 'ABC' would be skipped as "unchanged". For Access
 *    the check is StrComp(col, 'ABC', 0) <> 0 (binary); SQL Server text with letters is not touched (collations and trailing spaces); SQLite
 *    and PostgreSQL compare case-sensitively already.
 *  - Several SET columns: the row is skipped only when ALL of them are unchanged (the checks are ORed).
 *  - Applying it twice does nothing the second time.
 *
 * @package Cma\Sql
 */

declare(strict_types=1);

namespace Cma\Sql;

final class SqlOptimizer
{
    /**
     * @return bool true when the check was added
     */
    public static function skipUnchangedRows(SqlUpdate $u, string $dialect = SqlDialect::ACCESS): bool
    {
        $dialect = SqlDialect::normalize($dialect);
        if (!$u->sets) {
            return false;
        }
        $terms = [];
        foreach ($u->sets as [$col, $val]) {
            $term = self::changedTest($col, $val, $dialect);
            if ($term === null) {
                return false; // one assignment may always change the row: nothing can be skipped
            }
            $terms[] = $term;
        }
        $guard = SqlExpr::any(...$terms);
        // the same check twice is no check
        if ($u->where !== null) {
            $r = new SqlRenderer($dialect);
            if (strpos($r->expr($u->where), $r->expr($guard)) !== false) {
                return false;
            }
        }
        $u->andWhere(count($terms) > 1 ? SqlExpr::paren($guard) : $guard);
        return true;
    }

    /** "the column would change" for one assignment, or null when that cannot be said from a plain value. */
    private static function changedTest(SqlExpr $col, SqlExpr $val, string $dialect): ?SqlExpr
    {
        $c = SqlExpr::column($col->table, (string) $col->name, $col->quoted);
        switch ($val->type) {
            case SqlExpr::NULL:
                return SqlExpr::isNull($c, true);
            case SqlExpr::NUMBER:
            case SqlExpr::DATE:
            case SqlExpr::BOOL:
                return SqlExpr::paren(SqlExpr::any(SqlExpr::binary('<>', $c, $val), SqlExpr::isNull(SqlExpr::column($col->table, (string) $col->name, $col->quoted))));
            case SqlExpr::NEG:
                if ($val->left === null || $val->left->type !== SqlExpr::NUMBER) {
                    return null;
                }
                return SqlExpr::paren(SqlExpr::any(SqlExpr::binary('<>', $c, $val), SqlExpr::isNull(SqlExpr::column($col->table, (string) $col->name, $col->quoted))));
            case SqlExpr::STRING:
                return self::textChanged($c, $col, $val, $dialect);
        }
        return null;
    }

    private static function textChanged(SqlExpr $c, SqlExpr $col, SqlExpr $val, string $dialect): ?SqlExpr
    {
        $text = (string) $val->value;
        $hasLetters = preg_match('/\p{L}/u', $text) === 1;
        $padded = $text !== trim($text);
        $isNull = SqlExpr::isNull(SqlExpr::column($col->table, (string) $col->name, $col->quoted));
        if ($dialect === SqlDialect::SQLITE || $dialect === SqlDialect::POSTGRES) {
            return SqlExpr::paren(SqlExpr::any(SqlExpr::binary('<>', $c, $val), $isNull));
        }
        if ($padded) {
            return null; // trailing spaces are ignored by the comparison in Access and SQL Server
        }
        // Access: always StrComp, also without letters. A text value may go into a number or date column (`SET id = '91'`, which Access
        // converts in the SET), but `[id] <> '91'` in the WHERE is a type error (-3030, "Gegevenstypen komen niet overeen in
        // criteriumexpressie") and the whole UPDATE fails. StrComp turns the column into text first; at worst a row is written for nothing.
        if ($dialect === SqlDialect::ACCESS) {
            $cmp = SqlExpr::binary('<>', SqlExpr::func('StrComp', [$c, $val, SqlExpr::number('0')]), SqlExpr::number('0'));
            return SqlExpr::paren(SqlExpr::any($cmp, $isNull));
        }
        if (!$hasLetters) {
            return SqlExpr::paren(SqlExpr::any(SqlExpr::binary('<>', $c, $val), $isNull)); // SQL Server converts '91' to the column's type itself
        }
        return null; // SQL Server: depends on the collation of the column
    }
}
