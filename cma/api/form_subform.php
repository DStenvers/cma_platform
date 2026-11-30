<?php
/**
 * API Endpoint: Subform Data (lib-table format)
 *
 * GET /cma/api/form_subform.php?formId=X&parentId=Y&subform=0
 * GET /cma/api/form_subform.php?form=formName&parentId=Y&subform=0
 *
 * Returns JSON subform data for the <lib-data-table> by the subform tab in form.php.
 * Supports pagination, sorting, and filtering.
 * Supports both numeric formId (legacy) and string form names (JSON forms).
 */

declare(strict_types=1);

use App\Library\Arr;
use App\Library\Request;
use App\Library\Response;
use Cma\SecurityHelper;
use Cma\Services\ListService;
use Cma\Services\ConfigFormService;
use Cma\Services\Logger;
use Cma\JsonFormLoader;

require_once __DIR__ . '/../bootstrap.inc';

// Set JSON response headers
Response::noCache();
header('Content-Type: application/json; charset=utf-8');

try {
    // A form name, or a numeric formId that is translated to the name here (Cma\FormIdResolver); from here on only the name is used
    $formName = Request::query('form', '');
    $formName = \Cma\FormIdResolver::forSite()->nameOrExit(Request::query('formId', ''), (string) $formName);
    $parentId = Request::queryIntAndGuid('parentId');
    $subformIndex = (int)Request::query('subform', '0');

    if (empty($formName)) {
        echo json_encode(['success' => false, 'error' => 'FormID or form name is required']);
        exit;
    }

    if (empty($parentId)) {
        echo json_encode(['success' => false, 'error' => 'ParentID is required']);
        exit;
    }

    // Per-form authorization: subform data needs at least read access on the
    // (parent) form (parity with the form_api.php path; global login is
    // already enforced by bootstrap)
    if (SecurityHelper::currentUserFormRights(0, (string) $formName) < SecurityHelper::ACCESS_READ) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Geen toegang tot dit formulier']);
        exit;
    }

    // A JSON config form (database=json) is served by ConfigFormService
    Logger::debug("form_subform: Request", ['formName' => $formName, 'parentId' => $parentId, 'subformIndex' => $subformIndex]);
    $formDef = JsonFormLoader::load((string) $formName);
    Logger::debug("form_subform: formDef loaded", ['loaded' => $formDef ? 'yes' : 'no']);
    if ($formDef) {
        $isJson = ConfigFormService::isJsonConfigForm($formDef);
        Logger::debug("form_subform: isJsonConfigForm", ['isJson' => $isJson ? 'yes' : 'no', 'database' => $formDef['_json']['database'] ?? 'not set']);
    }
    if ($formDef && ConfigFormService::isJsonConfigForm($formDef)) {
        // Use ConfigFormService for JSON config forms
        Logger::debug("form_subform: Using ConfigFormService::getSubformListData");
        $result = ConfigFormService::getSubformListData((string) $formName, $parentId, $subformIndex);
        Logger::debug("form_subform: Result", ['result' => $result]);
        echo json_encode($result, JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Build options from request parameters
    $options = [];

    // Pagination
    $pageSize = Request::queryInt('pageSize') ?: Request::queryInt('limit');
    if ($pageSize > 0) {
        $options['pageSize'] = $pageSize;
    }

    $lastId = Request::query('lastId', '');
    if ($lastId !== '') {
        $options['lastId'] = $lastId;
    }

    // Sorting
    $sortColumn = Request::query('sortColumn', '');
    if ($sortColumn !== '') {
        $options['sortColumn'] = $sortColumn;
        $options['sortDir'] = Request::query('sortDirection', Request::query('sortDir', 'ASC'));
    }

    // Search
    $search = Request::query('search', '');
    if ($search !== '') {
        $options['search'] = $search;
    }

    // Column filters
    $filtersJson = Request::query('filters', '');
    if ($filtersJson !== '') {
        $filters = json_decode((string) $filtersJson, true);
        if (Arr::isArray($filters)) {
            $options['filters'] = $filters;
        }
    }

    // Get subform data using the new method
    $result = ListService::forSite()->getSubformTableJson((string) $formName, $parentId, $subformIndex, $options);

    echo json_encode($result, JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    Logger::error('API form_subform error', [
        'message' => $e->getMessage(),
        'formName' => $formName ?? null,
        'parentId' => $parentId ?? null,
        'subformIndex' => $subformIndex ?? null,
        'file' => $e->getFile(),
        'line' => $e->getLine()
    ]);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
    ]);
}
