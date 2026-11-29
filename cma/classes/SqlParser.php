<?php
/**
 * SQL Parser
 *
 * Parses SQL SELECT queries and extracts structure (tables, fields, joins, sorting, etc.)
 * Used by both the report-query API and unit tests.
 *
 * @package Cma
 */

declare(strict_types=1);

namespace Cma;

require_once __DIR__ . '/SqlProcessor.php';

class SqlParser
{
    /**
     * Parse a SQL SELECT query and extract its structure
     *
     * @param string $sql SQL query to parse
     * @return array|null Parsed structure or null if unparseable
     */
    public static function parse(string $sql): ?array
    {
        // The SQL processor (Cma\SqlProcessor: tokenizer + parser + model) reads the statement; the designer structure comes from its
        // SqlDesignerMapper. null = not a SELECT the designer can show without losing something (the caller then keeps it as SQL).
        $select = SqlProcessor::tryParse($sql);
        return $select === null ? null : SqlProcessor::toDesigner($select);
    }

    /**
     * Extract table names from FROM and JOIN clauses
     * Handles MS Access nested JOIN syntax: FROM (([table1] JOIN [table2] ON ...) JOIN [table3] ON ...)
     */
    public static function extractTables(string $sql): ?array
    {
        $tables = [];

        // The base table: the first name after FROM, also behind the opening parentheses Access writes around nested joins
        // (`FROM ((tblA INNER JOIN tblB ON ...) INNER JOIN tblC ON ...)`; without this the base table was lost and the designer built a
        // different query). A derived table (`FROM (SELECT ...`) cannot be shown in the designer.
        if (preg_match('/\bFROM\s*\(*\s*(\[[^\]]+\]|\w+)/i', $sql, $fromMatch)) {
            $tableName = trim($fromMatch[1], '[]');
            if (strcasecmp($tableName, 'SELECT') === 0) {
                return null;
            }
            $tables[] = $tableName;
        }

        // `FROM a, b` (a comma join) names more tables than the designer can represent: say so instead of dropping the second table
        if (preg_match('/\bFROM\b(.*?)(?:\bWHERE\b|\bGROUP\s+BY\b|\bORDER\s+BY\b|\bHAVING\b|$)/is', $sql, $fromSection)) {
            $fromOnly = preg_replace('/\bON\b.*?(?=\b(?:INNER|LEFT|RIGHT|FULL|OUTER|CROSS|JOIN)\b|\)|$)/is', ' ', $fromSection[1]);
            if (strpos((string) $fromOnly, ',') !== false) {
                return null;
            }
        }

        // Check for nested parentheses pattern (MS Access multiple JOINs)
        if (preg_match('/\bFROM\s+\(/i', $sql)) {
            if (preg_match_all('/\[(\w+)\](?=\s*(?:INNER|LEFT|RIGHT|FULL|OUTER|CROSS)?\s*JOIN|\s*ON|\s*\))/i', $sql, $bracketMatches, PREG_OFFSET_CAPTURE)) {
                foreach ($bracketMatches[1] as $match) {
                    $tableName = $match[0];
                    $offset = $match[1];

                    if ($offset > 1) {
                        $charBeforeBracket = $sql[$offset - 2];
                        if ($charBeforeBracket === '.') {
                            continue;
                        }
                    }

                    if (!in_array($tableName, $tables)) {
                        $tables[] = $tableName;
                    }
                }
            }
        }

        // Also match regular JOIN clauses (for non-nested syntax)
        if (preg_match_all('/\b(?:LEFT|RIGHT|INNER|FULL|OUTER|CROSS)?\s*JOIN\s+(\[?[\w]+\]?)(?:\s+(?:AS\s+)?(\w+))?/i', $sql, $joinMatches, PREG_SET_ORDER)) {
            foreach ($joinMatches as $match) {
                $joinTable = trim($match[1], '[]');
                if (!in_array($joinTable, $tables)) {
                    $tables[] = $joinTable;
                }
            }
        }

        // If still no tables found, try to extract all bracketed table names from FROM onwards
        if (empty($tables)) {
            if (preg_match('/\bFROM\s+(.+?)(?:\s+WHERE\b|\s+ORDER\s+BY\b|\s+GROUP\s+BY\b|$)/is', $sql, $fromSection)) {
                $fromPart = $fromSection[1];
                if (preg_match_all('/\[(\w+)\]/i', $fromPart, $allBrackets)) {
                    foreach ($allBrackets[1] as $name) {
                        if (!in_array($name, $tables)) {
                            $tables[] = $name;
                        }
                    }
                    $tables = self::filterToTableNames($fromPart, $tables);
                }
            }
        }

        return empty($tables) ? null : $tables;
    }

    /**
     * Extract fields from SELECT clause
     */
    public static function extractFields(string $sql, array $tables): ?array
    {
        if (!preg_match('/SELECT\s+(.*?)\s+FROM\b/is', $sql, $selectMatch)) {
            return null;
        }

        $selectPart = trim($selectMatch[1]);

        // Handle SELECT *
        if ($selectPart === '*') {
            return [];
        }

        // Handle TOP N, DISTINCT, DISTINCTROW prefixes
        $selectPart = preg_replace('/^(?:DISTINCTROW|DISTINCT)\s+/i', '', $selectPart) ?? $selectPart;
        $selectPart = preg_replace('/^TOP\s+\d+\s*/i', '', $selectPart) ?? $selectPart;

        // Split by commas (but not inside parentheses)
        $fields = [];
        $depth = 0;
        $current = '';

        for ($i = 0; $i < strlen($selectPart); $i++) {
            $char = $selectPart[$i];
            if ($char === '(') {
                $depth++;
                $current .= $char;
            } elseif ($char === ')') {
                $depth--;
                $current .= $char;
            } elseif ($char === ',' && $depth === 0) {
                $fields[] = trim($current);
                $current = '';
            } else {
                $current .= $char;
            }
        }
        if (!empty(trim($current))) {
            $fields[] = trim($current);
        }

        // Parse each field
        $parsedFields = [];
        foreach ($fields as $field) {
            $parsed = self::parseFieldExpression($field, $tables);
            if ($parsed !== null) {
                $parsedFields[] = $parsed;
            }
        }

        return $parsedFields;
    }

    /**
     * Parse a single field expression
     */
    public static function parseFieldExpression(string $expr, array $tables): ?array
    {
        $expr = trim($expr);

        // Check for alias (AS alias or just alias)
        $alias = null;

        // Pattern for quoted/bracketed aliases (may contain spaces)
        if (preg_match('/\bAS\s+("[^"]+"|\'[^\']+\'|\[[^\]]+\])$/i', $expr, $aliasMatch)) {
            $alias = trim($aliasMatch[1], '"\'[]');
            $alias = self::sanitizeAlias($alias);
            $expr = preg_replace('/\bAS\s+("[^"]+"|\'[^\']+\'|\[[^\]]+\])$/i', '', $expr) ?? $expr;
            $expr = trim($expr);
        }
        // Pattern for simple word aliases (no spaces)
        elseif (preg_match('/\bAS\s+([\w]+)$/i', $expr, $aliasMatch)) {
            $alias = $aliasMatch[1];
            $expr = preg_replace('/\bAS\s+[\w]+$/i', '', $expr);
            $expr = trim((string) $expr);
        } elseif (preg_match('/\s+([\w]+)$/i', $expr, $aliasMatch)) {
            $potentialAlias = $aliasMatch[1];
            if (!preg_match('/^[\w\.]+$/', trim($expr))) {
                $alias = $potentialAlias;
                $expr = preg_replace('/\s+[\w]+$/i', '', $expr);
                $expr = trim((string) $expr);
            }
        }

        // Check for table.field pattern
        if (preg_match('/^(\[?[\w]+\]?)\.(\[?[\w]+\]?)$/', $expr, $fieldMatch)) {
            $tableName = trim($fieldMatch[1], '[]');
            $fieldName = trim($fieldMatch[2], '[]');

            return [
                'table' => $tableName,
                'field' => $fieldName,
                'alias' => $alias ?? $fieldName,
                'visible' => true
            ];
        }

        // Simple field name (no table prefix)
        if (preg_match('/^\[?([\w]+)\]?$/', $expr, $simpleMatch)) {
            $fieldName = $simpleMatch[1];
            $tableName = !empty($tables) ? $tables[0] : '';

            return [
                'table' => $tableName,
                'field' => $fieldName,
                'alias' => $alias ?? $fieldName,
                'visible' => true
            ];
        }

        // Complex expression (function, calculation, IIf, Switch, etc.)
        if (!empty($alias)) {
            return [
                'table' => '',
                'field' => $expr,
                'alias' => $alias,
                'expression' => true,
                'visible' => true
            ];
        }

        // Expression without alias - generate alias from expression
        // This handles cases like IIf(...) or Switch(...) without explicit AS
        if (preg_match('/\b(IIf|Switch|COUNT|SUM|AVG|MIN|MAX|FIRST|LAST)\s*\(/i', $expr)) {
            return [
                'table' => '',
                'field' => $expr,
                'alias' => 'Expr' . crc32($expr),
                'expression' => true,
                'visible' => true
            ];
        }

        return null;
    }

    /**
     * Filter bracketed names to only include actual table names
     */
    public static function filterToTableNames(string $fromPart, array $candidates): array
    {
        $tables = [];

        foreach ($candidates as $name) {
            $tablePattern = '/(?:\bFROM\s+\(*\s*\[' . preg_quote($name, '/') . '\]|' .
                            '\bJOIN\s+\[' . preg_quote($name, '/') . '\]|' .
                            '\[' . preg_quote($name, '/') . '\]\s*(?:INNER|LEFT|RIGHT|FULL|OUTER|CROSS)?\s*JOIN|' .
                            '\[' . preg_quote($name, '/') . '\]\s*ON\b)/i';

            if (preg_match($tablePattern, $fromPart)) {
                $tables[] = $name;
            }
        }

        return $tables;
    }

    /**
     * Sanitize an alias - removes spaces and invalid SQL identifier characters
     *
     * @param string $alias The input alias
     * @return string The sanitized alias
     */
    public static function sanitizeAlias(string $alias): string
    {
        if (empty($alias)) return '';
        $alias = preg_replace('/\s+/', '_', $alias) ?? '';
        $alias = preg_replace('/[^a-zA-Z0-9_]/', '', $alias) ?? '';
        return $alias;
    }
}
