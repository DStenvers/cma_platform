<?php

namespace Cma\Services;

use App\Library\Arr;
use App\Library\Cookie;
use App\Library\Database;
use App\Library\Server;
use App\Library\SQL;
use App\Library\Str;
use Cma\CmaRepository;
use Cma\FormControlHelper;
use Cma\FormDefinition;
use Cma\JsonFormLoader;
use Cma\ListMode;
use Cma\SecurityHelper;

/**
 * Table Service
 *
 * Handles table/grid display for forms.
 * Contains all table-related methods extracted from ListService.
 */
class TableService extends BaseFormService
{
    /**
     * Get user's column preferences
     *
     * @param int|string $formId Form ID or JSON form name
     * @return array Selected column names, empty if using defaults
     */
    public function getColumnPreferences(int|string $formId): array
    {
        $cookieValue = Cookie::get($this->columnCookieName($formId), '');

        // Preferences saved before the name was lowercased (callers pass the JSON
        // form name with whatever casing they have, so 'Opleidingen' and
        // 'opleidingen' used to write two separate cookies).
        if ($cookieValue === '' && (string)$formId !== strtolower((string)$formId)) {
            $cookieValue = Cookie::get('cma_cols_' . $formId, '');
        }

        if ($cookieValue === '') {
            return [];
        }

        return array_filter(explode(',', $cookieValue));
    }

    /**
     * Cookie name for a form's column preferences.
     *
     * Lowercased: $formId is either a numeric form ID or a JSON form name, and
     * the name's casing differs per caller. Cookie names are case-sensitive, so
     * without this the same list ends up with one preference cookie per casing.
     *
     * @param int|string $formId Form ID or JSON form name
     * @return string
     */
    private function columnCookieName(int|string $formId): string
    {
        return 'cma_cols_' . strtolower((string)$formId);
    }

    /**
     * Save column preferences
     *
     * @param int|string $formId Form ID or JSON form name
     * @param array $columns Column names to save
     * @return bool Success
     */
    public function saveColumnPreferences(int|string $formId, array $columns): bool
    {
        $cookieValue = implode(',', $columns);

        // Save for 1 year
        Cookie::set($this->columnCookieName($formId), $cookieValue, (int) \App\Library\Settings::get('preference_cookie_days') * 24 * 60 * 60);

        // Drop a mixed-case leftover so it can't shadow the lowercase one later
        if ((string)$formId !== strtolower((string)$formId)) {
            Cookie::delete('cma_cols_' . $formId);
        }
        return true;
    }

    // =========================================================================
    // Private helper methods
    // =========================================================================

    /**
     * Get column data type for table header
     */
    private function getColumnDataType(int $controlType, ?int $fieldIndex, array $arrRep): string
    {
        $dataType = 'text';
        if ($controlType == FormControlHelper::TYPE_CHECKBOX) {
            $dataType = 'boolean';
        } elseif ($controlType == FormControlHelper::TYPE_COMBOBOX || $controlType == FormControlHelper::TYPE_USERLIST) {
            $dataType = 'combobox';
        }

        if ($fieldIndex !== null) {
            // Shared schema code->category mapping (see FieldType) — keeps this
            // legacy path and JsonFormService::detectColumnType in lock-step.
            // A schema date/time/number type wins over the control-type default
            // set above, preserving prior behaviour.
            $category = FieldType::categoryForSchemaType($arrRep[\Q_SCHEMA_DATATYPE][$fieldIndex] ?? '');
            if ($category !== null) {
                $dataType = $category;
            }
        }

        return $dataType;
    }

}
