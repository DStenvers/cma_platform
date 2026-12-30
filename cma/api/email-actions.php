<?php
/**
 * Email Log Actions API
 *
 * Handles get/resend/forward/delete actions for email log records (the mail window of assets/js/email-log.js).
 * Admin-only access.
 */

declare(strict_types=1);

use App\Library\Request;
use App\Library\Response;
use Cma\SecurityHelper;
use Cma\Context;
use Cma\Services\EmailLogService;

require_once __DIR__ . '/../bootstrap.inc';

Response::noCache();
header('Content-Type: application/json; charset=utf-8');

// Admin-only access
if (!SecurityHelper::isAdmin()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Geen toegang']);
    exit;
}

$action = Request::post('action', '');
$id = (int)Request::post('id', 0);

if ($id <= 0) {
    echo json_encode(['success' => false, 'error' => 'Ongeldig ID']);
    exit;
}

switch ($action) {
    case 'get':
        $message = (new EmailLogService(Context::current()))->message($id);
        // Een oude mail kan tekens bevatten die geen UTF-8 zijn; die mogen het antwoord niet leeg maken
        echo json_encode($message === null
            ? ['success' => false, 'error' => 'E-mail niet gevonden']
            : ['success' => true, 'error' => '', 'message' => $message], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        break;

    case 'forward':
        $result = (new EmailLogService(Context::current()))->forward($id, (string) Request::post('to', ''), (string) Request::post('note', ''));
        echo json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE);
        break;

    case 'resend':
        $result = (new EmailLogService(Context::current()))->resend($id);
        echo json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE);
        break;

    case 'delete':
        $success = (new EmailLogService(Context::current()))->delete($id);
        echo json_encode(['success' => $success, 'error' => $success ? '' : 'Verwijderen mislukt']);
        break;

    default:
        echo json_encode(['success' => false, 'error' => 'Onbekende actie: ' . $action]);
        break;
}
