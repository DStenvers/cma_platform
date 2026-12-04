<?php
/**
 * SQL processor: cuts a SELECT into an object (SqlSelect) and writes it out again in the syntax of a database dialect.
 *
 *   $select = SqlProcessor::parse($sql);                 // tokens -> model (throws SqlParseException)
 *   $select->top = 10; $select->where = ...;             // look at it, change it
 *   $sql = SqlProcessor::render($select, 'sqlite');      // model -> SQL for that dialect
 *   $sql = SqlProcessor::translate($accessSql, 'sqlite') // parse + render: SQL from one dialect to another
 *   $designer = SqlProcessor::toDesigner($select);       // the structure the report designer works with (or null)
 *
 * Parts: Sql/SqlTokenizer.php (tokens), Sql/SqlModel.php (the model), Sql/SqlSelectParser.php (recursive descent),
 * Sql/SqlRenderer.php (dialects), Sql/SqlDesignerMapper.php (model -> report designer).
 *
 * @package Cma
 */

declare(strict_types=1);

namespace Cma;

require_once __DIR__ . '/Sql/SqlTokenizer.php';
require_once __DIR__ . '/Sql/SqlModel.php';
require_once __DIR__ . '/Sql/SqlSelectParser.php';
require_once __DIR__ . '/Sql/SqlRenderer.php';
require_once __DIR__ . '/Sql/SqlDesignerMapper.php';
require_once __DIR__ . '/Sql/SqlValidator.php';
require_once __DIR__ . '/Sql/SqlOptimizer.php';

use Cma\Sql\SqlDesignerMapper;
use Cma\Sql\SqlOptimizer;
use Cma\Sql\SqlParseException;
use Cma\Sql\SqlRenderer;
use Cma\Sql\SqlSelect;
use Cma\Sql\SqlSelectParser;
use Cma\Sql\SqlValidator;

final class SqlProcessor
{
    /**
     * @param string|null $dialect the dialect the text is written in: "double quotes" are names in sqlite and postgres, strings in
     *                             access (the default) and sqlserver
     * @throws SqlParseException
     */
    public static function parse(string $sql, ?string $dialect = null): SqlSelect
    {
        return SqlSelectParser::parse($sql, self::ansiQuotes($dialect));
    }

    /**
     * Parse a SELECT, an UPDATE or a DELETE.
     *
     * @return SqlSelect|SqlUpdate|SqlDelete
     * @throws SqlParseException
     */
    public static function parseStatement(string $sql, ?string $dialect = null)
    {
        return SqlSelectParser::parseStatement($sql, self::ansiQuotes($dialect));
    }

    /** Parse, or null when the SQL is not a SELECT this processor understands. */
    public static function tryParse(string $sql, ?string $dialect = null): ?SqlSelect
    {
        try {
            return SqlSelectParser::parse($sql, self::ansiQuotes($dialect));
        } catch (SqlParseException $e) {
            return null;
        }
    }

    private static function ansiQuotes(?string $dialect): bool
    {
        $d = \Cma\Sql\SqlDialect::normalize($dialect);
        return $d === \Cma\Sql\SqlDialect::SQLITE || $d === \Cma\Sql\SqlDialect::POSTGRES;
    }

    /** @param SqlSelect|\Cma\Sql\SqlUpdate|\Cma\Sql\SqlDelete $select */
    public static function render($select, string $dialect = 'access', bool $odbc = false): string
    {
        return SqlRenderer::toSql($select, $dialect, $odbc);
    }

    /** Render with the warnings (what had to change to be valid in this dialect). @return array{0:string,1:string[]} */
    public static function renderWithWarnings(SqlSelect $select, string $dialect = 'access'): array
    {
        $r = new SqlRenderer($dialect);
        $sql = $r->render($select);
        return [$sql, $r->warnings()];
    }

    /**
     * SQL from one dialect to another. The source dialect is access unless told otherwise.
     *
     * @throws SqlParseException
     */
    public static function translate(string $sql, string $toDialect, ?string $fromDialect = null): string
    {
        return SqlRenderer::toSql(SqlSelectParser::parse($sql, self::ansiQuotes($fromDialect)), $toDialect);
    }

    /**
     * Check a statement without running it: syntax (with the position), names and aliases, aggregates, GROUP BY, UNION, and what the dialect
     * changes. With a PDO connection of that dialect the rendered statement is also prepared on it. See Sql/SqlValidator.php.
     *
     * @param \PDO|string|null $connection
     * @param string|null      $from the dialect the text is written in, when that is not $dialect
     * @return array{valid:bool, errors:array, warnings:array, tables:string[], sql:?string, dialect:string}
     */
    public static function validate(string $sql, string $dialect = 'access', $connection = null, ?string $from = null): array
    {
        return SqlValidator::validate($sql, $dialect, $connection, $from);
    }

    /**
     * `UPDATE t SET a = 1 WHERE id = 5` becomes `... AND (a <> 1 OR a IS NULL)`: a row that already has the value is not written. Works on a
     * copy. The statement is returned unchanged when that is not possible (a value that is not a plain value, or text SQL Server compares
     * by collation). Note: the database then reports only the rows that changed as affected. See Sql/SqlOptimizer.php.
     *
     * @return \Cma\Sql\SqlUpdate
     */
    public static function skipUnchangedRows(\Cma\Sql\SqlUpdate $update, string $dialect = 'access'): \Cma\Sql\SqlUpdate
    {
        $copy = $update->copy();
        SqlOptimizer::skipUnchangedRows($copy, $dialect);
        return $copy;
    }

    /**
     * The count query for an UPDATE that skipUnchangedRows() adds its check to: how many rows the statement addresses. Null when the check
     * is not added (then the database already reports the matched rows). Database::execute() asks this when nothing changed.
     */
    public static function unchangedRowsCountSql(\Cma\Sql\SqlUpdate $update, string $dialect = 'access'): ?string
    {
        $copy = $update->copy();
        if (!SqlOptimizer::skipUnchangedRows($copy, $dialect)) {
            return null;
        }
        return (new \Cma\Sql\SqlRenderer($dialect))->renderMatchCount($update);
    }

    public static function toDesigner(SqlSelect $select): ?array
    {
        return SqlDesignerMapper::map($select);
    }
}
