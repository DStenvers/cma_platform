<?php
/**
 * Een JavaScript-fout uit de browser bewaren (library/assets/js/error-handler.js stuurt hem hierheen met sendBeacon).
 *
 * Zonder login: de fouten van de front-end komen van bezoekers zonder CMA-sessie. Daarom staat dit adres in $_excludedPages van
 * bootstrap.inc. Alleen POST; het bewaren zelf (met de limiet per IP-adres) staat in Cma\Services\JsFoutLog.
 */

declare(strict_types=1);

use App\Library\Request;
use App\Library\Response;
use Cma\Services\JsFoutLog;

require_once __DIR__ . '/../bootstrap.inc';

Response::noCache();
header('Content-Type: application/json; charset=utf-8');

if (Request::method() !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Alleen POST']);
    exit;
}

echo json_encode(JsFoutLog::bewaarVerzoek());
