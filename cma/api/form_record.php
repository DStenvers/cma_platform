<?php
/**
 * API Endpoint: Form Record Data
 *
 * GET    /cma/api/form_record.php?formId=X&id=Y  - Get record
 * POST   /cma/api/form_record.php                - Create/update record
 * DELETE /cma/api/form_record.php                - Delete record
 *
 * POST/DELETE expect JSON body with formId, id, and data.
 */

declare(strict_types=1);

use App\Library\Arr;
use App\Library\Request;
use App\Library\Response;
use Cma\FormDataProvider;
use Cma\SecurityHelper;
use Cma\Services\ConfigFormService;
use Cma\Services\JsonFormService;
use Cma\Services\Logger;

require_once __DIR__ . '/../bootstrap.inc';

// Set JSON response headers
Response::noCache();
header('Content-Type: application/json; charset=utf-8');

try {
    $method = Request::server('REQUEST_METHOD');

    switch ($method) {
        case 'GET':
            // Get record data. A form name ('formName', or 'form' for backwards compatibility), or a numeric formId that is translated to the name here
            // (Cma\FormIdResolver); from here on only the name is used.
            $formName = Request::query('formName', '') ?: Request::query('form', '');
            $formName = \Cma\FormIdResolver::forSite()->nameOrExit(Request::query('formId', ''), (string) $formName);
            $rawRecordId = Request::query('id', '');  // Raw ID for JSON config forms (may have letters like "B99")
            $recordId = Request::queryIntAndGuid('id');  // Numeric/GUID ID for database forms
            $filter = Request::query('filter', '');  // JSON filter like {"Titel":"Tab"}

            if (empty($formName)) {
                echo json_encode(['success' => false, 'error' => 'formId or formName is required']);
                exit;
            }

            // Per-form authorization: reading a record needs at least read
            // access on the form (parity with the form_api.php path; global
            // login is already enforced by bootstrap)
            if (SecurityHelper::currentUserFormRights(0, (string) $formName) < SecurityHelper::ACCESS_READ) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Geen toegang tot dit formulier']);
                exit;
            }

            // The JSON form of this name
            $formDef = \Cma\JsonFormLoader::load((string) $formName);
            if ($formDef) {
                // Check if this is a JSON config form
                if (ConfigFormService::isJsonConfigForm($formDef)) {
                    // Use ConfigFormService for JSON config forms
                    // Use raw ID since JSON config forms can have alphanumeric IDs like "B99"
                    if (!empty($filter)) {
                        // Parse JSON filter
                        $filterCriteria = json_decode((string) $filter, true);
                        if (!Arr::isArray($filterCriteria)) {
                            echo json_encode(['success' => false, 'error' => 'Invalid filter JSON']);
                            exit;
                        }
                        $result = ConfigFormService::getRecordByFilter((string) $formName, $filterCriteria);
                    } else {
                        $result = ConfigFormService::getRecord((string) $formName, $rawRecordId);
                    }
                    echo json_encode($result, JSON_UNESCAPED_UNICODE);
                    exit;
                }

                // Use JsonFormService for database-backed JSON forms
                $result = JsonFormService::forSite()->getRecord((string) $formName, $rawRecordId !== '' ? $rawRecordId : $recordId);
                echo json_encode($result, JSON_UNESCAPED_UNICODE);
                exit;
            }

            // A name that no JSON form has (the numeric-id path that used to follow here is gone: an id is translated to a name at the top)
            echo json_encode(['success' => false, 'error' => 'Form not found: ' . $formName]);
            break;

        case 'POST':
            // Create or update record
            $input = json_decode((string) file_get_contents('php://input'), true);

            if ($input === null) {
                echo json_encode(['success' => false, 'error' => 'Invalid JSON input']);
                exit;
            }

            // The form: a name ('formName' / 'form') or a numeric formId, translated to the name here (Cma\FormIdResolver); the rights check runs on the name
            $formName = \Cma\FormIdResolver::forSite()->nameOrExit($input['formId'] ?? '', (string) ($input['formName'] ?? $input['form'] ?? ''), true);
            $recordId = $input['id'] ?? null;
            $data = $input['data'] ?? [];

            if (empty($data)) {
                echo json_encode(['success' => false, 'error' => 'No data provided']);
                exit;
            }

            // Per-form authorization: writing needs full access on the form
            if (SecurityHelper::currentUserFormRights(0, $formName) < SecurityHelper::ACCESS_FULL) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Geen toegang tot dit formulier']);
                exit;
            }

            $result = FormDataProvider::saveJsonFormRecord($formName, $recordId === null || $recordId === '' ? null : (string) $recordId, $data);
            echo json_encode($result, JSON_UNESCAPED_UNICODE);
            break;

        case 'DELETE':
            // Delete record
            $input = json_decode((string) file_get_contents('php://input'), true);

            if ($input === null) {
                echo json_encode(['success' => false, 'error' => 'Invalid JSON input']);
                exit;
            }

            // The form: a name ('formName' / 'form') or a numeric formId, translated to the name here (Cma\FormIdResolver); the rights check runs on the name
            $formName = \Cma\FormIdResolver::forSite()->nameOrExit($input['formId'] ?? '', (string) ($input['formName'] ?? $input['form'] ?? ''), true);
            $recordId = $input['id'] ?? null;

            if ($recordId === '' || $recordId === null) {
                echo json_encode(['success' => false, 'error' => 'Record ID is required']);
                exit;
            }

            // Per-form authorization: deleting needs full access on the form
            if (SecurityHelper::currentUserFormRights(0, $formName) < SecurityHelper::ACCESS_FULL) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Geen toegang tot dit formulier']);
                exit;
            }

            $result = FormDataProvider::deleteJsonFormRecord($formName, (string) $recordId);
            echo json_encode($result, JSON_UNESCAPED_UNICODE);
            break;

        default:
            echo json_encode(['success' => false, 'error' => 'Method not allowed']);
            http_response_code(405);
    }
} catch (Exception $e) {
    Logger::error('API form_record error', [
        'message' => $e->getMessage(),
        'method' => $method ?? 'unknown',
        'formName' => $formName ?? null,
        'recordId' => $recordId ?? null,
        'file' => $e->getFile(),
        'line' => $e->getLine()
    ]);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
    ]);
}
