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

namespace Cma;

require_once __DIR__ . '/Sql/SqlTokenizer.php';
require_once __DIR__ . '/Sql/SqlModel.php';
require_once __DIR__ . '/Sql/SqlSelectParser.php';
require_once __DIR__ . '/Sql/SqlRenderer.php';
require_once __DIR__ . '/Sql/SqlDesignerMapper.php';

use Cma\Sql\SqlDesignerMapper;
use Cma\Sql\SqlParseException;
use Cma\Sql\SqlRenderer;
use Cma\Sql\SqlSelect;
use Cma\Sql\SqlSelectParser;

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

    public static function render(SqlSelect $select, string $dialect = 'access'): string
    {
        return SqlRenderer::toSql($select, $dialect);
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

    public static function toDesigner(SqlSelect $select): ?array
    {
        return SqlDesignerMapper::map($select);
    }
}
