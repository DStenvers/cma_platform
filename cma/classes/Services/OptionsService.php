<?php

declare(strict_types=1);

namespace Cma\Services;

use App\Library\Arr;
use App\Library\Cache;
use App\Library\Cookie;
use App\Library\Database;
use App\Library\SQL;
use App\Library\Str;
use Cma\CmaRepository;
use Cma\FormDefinition;
use Cma\FormRenderer;
use Cma\SecurityHelper;
use Cma\ConfigLoader;

/**
 * Options Service
 *
 * Handles combo box and checklist options for form fields.
 * Extracted from FormDataProvider for better maintainability.
 */
class OptionsService extends BaseFormService
{
    /**
     * SQL result cache - avoid executing same query multiple times per request
     * @var array<string, array>
     */
    private array $sqlResultCache = [];

    /**
     * Table record count cache - avoids repeated COUNT queries
     * Structure: 'tableName_dbId' => count
     * @var array<string, int>
     */
    private array $tableCountCache = [];

    /**
     * Cache group for combo options
     */
    private const CACHE_GROUP_COMBOS = 'combos';

    /**
     * Threshold for dynamic combos - tables with more records require search
     */
    private const DYNAMIC_COMBO_THRESHOLD = 1000;

    /**
     * Minimum search length for dynamic combos
     */
    private const DYNAMIC_COMBO_MIN_SEARCH = 3;

    /**
     * PERFORMANCE FIX: Increased combo cache TTL from 5 minutes to 30 minutes
     * Most combo data (status lists, categories, etc.) rarely changes
     * Users can refresh if they need fresh data
     */
    private const COMBO_CACHE_TTL = 1800;

    /**
     * Build SQL for combo options
     *
     * @param array|\ArrayAccess $arrRep Form definition
     * @param int $fieldIndex Field index
     * @param int $controlType Control type
     * @param array $recordContext Optional record context with parameters to replace
     * @return string SQL query
     */
    protected function buildComboSql(array|\ArrayAccess $arrRep, int $fieldIndex, int $controlType, array $recordContext = []): string
    {
        if ($controlType === FormRenderer::TYPE_USERLIST) {
            return 'SELECT ID, userFullName FROM tblUsers ORDER BY userFullName';
        }

        // XMLStore is handled by getXmlStoreOptions() - should not reach here
        if ($controlType === FormRenderer::TYPE_XMLSTORE) {
            return '';
        }

        // Check for custom SQL first
        $sql = $arrRep[\Q_SQLLIST][$fieldIndex] ?? '';
        if (!empty($sql)) {
            // Check if SQL contains parameter placeholders that need record context.
            // In Access SQL, [word] can be either:
            // - Table/column identifier: [TableName].[ColumnName] or FROM [TableName]
            // - Parameter placeholder: [ID], [fkOpleiding], etc.
            // Strategy: If sourceTable is defined, check for common parameter patterns.
            // If no pattern found but SQL fails, it will return error (better than wrong data).
            $sourceTable = $arrRep[\Q_SOURCETABLE][$fieldIndex] ?? '';
            $idField = $arrRep[\Q_CTRLIDFIELD][$fieldIndex] ?? '';
            $displayField = $arrRep[\Q_FOREIGNIDFIELD][$fieldIndex] ?? '';

            // If we have a source table defined, we can use it as fallback for parameter-dependent SQL
            // Check for common parameter patterns
            $hasParameters = preg_match('/\[(?:id|fk[a-z0-9_]*|prod[a-z0-9_]*|parent[a-z0-9_]*|opleiding[a-z0-9_]*)\]/i', $sql);

            // Also check: if sourceTable is defined and SQL contains WHERE with brackets, likely has params
            if (!$hasParameters && !empty($sourceTable) && preg_match('/WHERE\s+.*\[[a-z_][a-z0-9_]*\]/i', $sql)) {
                $hasParameters = true;
            }

            // If parameter found, check if we have context to resolve it
            if ($hasParameters) {
                // Check if record context can provide the parameters
                $canResolve = false;
                if (!empty($recordContext)) {
                    // Check if any context key matches a parameter in the SQL
                    foreach ($recordContext as $param => $value) {
                        if (preg_match('/\[' . preg_quote($param, '/') . '\]/i', $sql)) {
                            $canResolve = true;
                            break;
                        }
                    }
                }

                // If we can resolve with context, return the SQL as-is (params will be replaced by caller)
                if ($canResolve) {
                    return $sql;
                }

                // No context - try to use source table as fallback
                if (!empty($sourceTable) && !empty($idField)) {
                    // Use source table instead of record-dependent SQL
                    // Note: displayField might be an alias from the original SQL, not an actual column in sourceTable
                    // Check if displayField exists in the original SQL as "AS displayField" (indicating it's an alias)
                    $isAlias = !empty($displayField) && preg_match('/\s+as\s+' . preg_quote($displayField, '/') . '\b/i', $sql);

                    if ($isAlias || empty($displayField)) {
                        // displayField is an alias or not set - try to find a real column
                        // Common name field patterns in Dutch/English databases
                        $commonNameFields = ['Naam', 'Name', 'Omschrijving', 'Description', 'Descr', 'Title', 'Titel', 'Label'];
                        $safeDisplayField = $idField; // Default fallback

                        // Try to find a common name field that might exist
                        foreach ($commonNameFields as $nameField) {
                            // Check if this field appears in original SQL (might indicate it exists)
                            if (stripos($sql, $sourceTable . '.' . $nameField) !== false ||
                                stripos($sql, '[' . $nameField . ']') !== false) {
                                $safeDisplayField = $nameField;
                                break;
                            }
                        }
                    } else {
                        $safeDisplayField = $displayField;
                    }

                    return "SELECT [$idField], [$safeDisplayField] FROM [$sourceTable] ORDER BY [$safeDisplayField]";
                }
                // No source table fallback - return empty (can't build query without record context)
                return '';
            }
            return $sql;
        }

        // Build from table/field definitions
        $sourceTable = $arrRep[\Q_SOURCETABLE][$fieldIndex] ?? '';
        $idField = $arrRep[\Q_CTRLIDFIELD][$fieldIndex] ?? '';
        $displayField = $arrRep[\Q_FOREIGNIDFIELD][$fieldIndex] ?? '';

        // If no source table or id field defined, cannot build query
        if (empty($sourceTable) || empty($idField)) {
            return '';
        }

        // Use idField as displayField if not specified
        if (empty($displayField)) {
            $displayField = $idField;
        }

        return "SELECT [$idField], [$displayField] FROM [$sourceTable] ORDER BY [$displayField]";
    }

    /**
     * Get field value from row with case-insensitive key lookup
     *
     * ODBC may return column names with different casing than the SQL query.
     * This method handles that by trying exact match first, then case-insensitive.
     *
     * @param array $row Row data
     * @param string $fieldName Field name to find
     * @return mixed|null Field value or null if not found
     */
    protected function getFieldCaseInsensitive(array $row, string $fieldName): mixed
    {
        if ($fieldName === '') {
            return null;
        }

        // Try exact match first (fastest)
        if (isset($row[$fieldName])) {
            return $row[$fieldName];
        }

        // Case-insensitive lookup
        $lowerFieldName = strtolower($fieldName);
        foreach ($row as $key => $value) {
            if (strtolower((string)$key) === $lowerFieldName) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Get table record count with caching
     *
     * Uses memory cache first, then persistent file cache (1 hour TTL).
     * This allows efficient checking of whether a table needs dynamic combo loading.
     *
     * @param string $tableName Table name
     * @param mixed $conn Database connection
     * @param string $databaseId Database ID for cache key
     * @return int Record count
     */
    public function getTableRecordCount(string $tableName, $conn, string $databaseId = ''): int
    {
        if (empty($tableName)) {
            return 0;
        }

        $cacheKey = 'tblcount_' . strtolower($tableName) . '_' . $databaseId;

        // Level 1: Memory cache (fastest, within request)
        if (isset($this->tableCountCache[$cacheKey])) {
            return $this->tableCountCache[$cacheKey];
        }

        // Level 2: Persistent file cache (1 hour TTL)
        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            $this->tableCountCache[$cacheKey] = (int)$cached;
            return (int)$cached;
        }

        // Level 3: Database query
        try {
            $sql = "SELECT COUNT(*) AS cnt FROM [$tableName]";
            $rs = Database::openRS($sql, $conn);

            if ($rs === null || $rs->EOF) {
                return 0;
            }

            $count = (int)($rs->fields['cnt'] ?? $rs->fields[0] ?? 0);

            // Cache for 1 hour (table sizes don't change frequently)
            $this->tableCountCache[$cacheKey] = $count;
            Cache::set($cacheKey, $count, 3600);

            return $count;
        } catch (\Exception $e) {
            // 0 picks the "small table, load everything" branch; say why.
            \App\Library\ErrorHandler::report($e, 'Aantal records niet geteld voor de keuzelijst');
            return 0;
        }
    }

    /**
     * Check if a table requires dynamic combo loading (search-based)
     *
     * @param string $tableName Table name
     * @param mixed $conn Database connection
     * @param string $databaseId Database ID
     * @return bool True if table has more than DYNAMIC_COMBO_THRESHOLD records
     */
    public function isLargeTable(string $tableName, $conn, string $databaseId = ''): bool
    {
        $count = $this->getTableRecordCount($tableName, $conn, $databaseId);
        return $count > self::DYNAMIC_COMBO_THRESHOLD;
    }
}
