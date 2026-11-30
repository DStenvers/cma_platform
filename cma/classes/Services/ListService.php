<?php

declare(strict_types=1);

namespace Cma\Services;

use App\Library\Application;
use App\Library\Arr;
use App\Library\Cache;
use App\Library\Database;
use App\Library\SQL;
use Cma\CmaRepository;
use Cma\FormDefinition;
use Cma\ListMode;
use Cma\Services\PerformanceLogger;

/**
 * List Service
 *
 * Coordinates list/tree/table display for forms.
 * Delegates to specialized services:
 * - TreeService: Tree HTML rendering
 * - TableService: Table HTML/JSON rendering, column preferences
 * - SubformService: Subform data and rendering
 * - JsonFormService: JSON-based form rendering
 *
 * This is the main entry point for list operations, maintaining backward compatibility.
 */
class ListService extends BaseFormService
{
    // ==================== Main List Data Method ====================

    // ==================== Tree Methods (delegate to TreeService) ====================

    /**
     * Get tree HTML for JSON form
     */
    public function getJsonFormTreeHtml(string $formName, string|int|null $activeId = null, array $options = []): array
    {
        return TreeService::forSite($this->context)->getJsonFormTreeHtml($formName, $activeId, $options);
    }

    // ==================== Table Methods (delegate to TableService) ====================

    /**
     * Get column preferences for a form
     */
    public function getColumnPreferences(int|string $formId): array
    {
        return TableService::forSite($this->context)->getColumnPreferences($formId);
    }

    /**
     * Save column preferences for a form
     */
    public function saveColumnPreferences(int|string $formId, array $columns): bool
    {
        return TableService::forSite($this->context)->saveColumnPreferences($formId, $columns);
    }

    // ==================== Subform Methods (delegate to SubformService) ====================

    /**
     * Get subform table JSON
     */
    public function getSubformTableJson(int|string $formId, string|int $parentId, int $subformIndex, array $options = []): array
    {
        return SubformService::forSite($this->context)->getSubformTableJson($formId, $parentId, $subformIndex, $options);
    }

    /**
     * Get subform table HTML
     */
    public function getSubformTableHtml(int|string $formId, string|int $parentId, int $subformIndex): array
    {
        return SubformService::forSite($this->context)->getSubformTableHtml($formId, $parentId, $subformIndex);
    }

    // ==================== JSON Form Methods (delegate to JsonFormService) ====================

    /**
     * Get table HTML for JSON form
     */
    public function getJsonFormTableHtml(string $formName, string|int|null $activeId = null, array $options = []): array
    {
        return JsonFormService::forSite($this->context)->getTableHtml($formName, $activeId, $options);
    }

    /**
     * Get single row HTML for JSON form
     */
    public function getJsonFormRowHtml(string $formName, string $recordId, int $displayMode = 2, array $columns = []): array
    {
        return JsonFormService::forSite($this->context)->getRowHtml($formName, $recordId, $displayMode, $columns);
    }

    /**
     * Get available columns for JSON form column selector
     */
    public function getJsonFormAvailableColumns(string $formName): array
    {
        return JsonFormService::forSite($this->context)->getAvailableColumns($formName);
    }

    // ==================== Backward Compatibility Methods ====================

    /**
     * Parse search date from dd-mm-yyyy format to yyyy-mm-dd
     * @deprecated Use ListServiceHelper::parseSearchDate() instead
     */
    protected function parseSearchDate(string $dateStr): ?string
    {
        return ListServiceHelper::parseSearchDate($dateStr);
    }

    /**
     * Convert database value to boolean
     * @deprecated Use ListServiceHelper::toBool() instead
     */
    protected function toBool($value): bool
    {
        return ListServiceHelper::toBool($value);
    }

    /**
     * Get database connection for JSON form
     * @deprecated Use ListServiceHelper::getJsonFormConnection() instead
     */
    protected function getJsonFormConnection(string $database)
    {
        return ListServiceHelper::getJsonFormConnection($database);
    }

    /**
     * Get control type name from control type ID
     * @deprecated Use ListServiceHelper::getControlTypeName() instead
     */
    private function getControlTypeName(int $controlType): string
    {
        return ListServiceHelper::getControlTypeName($controlType);
    }

    /**
     * Convert control type ID to field type name
     * @deprecated Use ListServiceHelper::controlTypeToFieldType() instead
     */
    private function controlTypeToFieldType(int $controlType): string
    {
        return ListServiceHelper::controlTypeToFieldType($controlType);
    }

    /**
     * Apply field-specific filters for JSON forms
     * @deprecated Use ListServiceHelper::applyJsonFormFilters() instead
     */
    protected function applyJsonFormFilters(string $sql, array $filters, array $rawFormDef): string
    {
        return ListServiceHelper::applyJsonFormFilters($sql, $filters, $rawFormDef);
    }
}
