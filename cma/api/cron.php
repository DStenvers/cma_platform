<?php
/**
 * Geplande taken — de knoppen van het scherm (cma/tools/tools_cron.php). Beheerders en hoger.
 *
 *   POST {action: "run",     task}  → {success, melding, waarschuwing}  Nu uitvoeren: de volgende tik van de klok start de taak
 *   POST {action: "enable",  task}  → {success, melding}               aanzetten (haalt geen gemiste runs in)
 *   POST {action: "disable", task}  → {success, melding}               uitzetten
 *
 * Dit start zelf geen proces: een proces vanuit IIS stopt met het verzoek of met de FastCGI-time-out. cma/cron.php draait de taak.
 */

declare(strict_types=1);

use App\Library\Request;
use App\Library\Response;
use Cma\Cron\Scheduler;
use Cma\SecurityHelper;

require_once __DIR__ . '/../bootstrap.inc';

Response::noCache();
header('Content-Type: application/json; charset=utf-8');

$antwoord = static function (array $uit, int $status = 200): never {
    http_response_code($status);
    echo json_encode($uit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

if (!SecurityHelper::isAdmin()) {
    $antwoord(['success' => false, 'error' => 'Geen toegang'], 403);
}
if (Request::server('REQUEST_METHOD') !== 'POST') {
    $antwoord(['success' => false, 'error' => 'Alleen POST'], 405);
}

$invoer = json_decode((string) file_get_contents('php://input'), true);
$invoer = is_array($invoer) ? $invoer : [];
$planner = Scheduler::forSite();
$taak = $planner->task((string) ($invoer['task'] ?? ''));
if ($taak === null) {
    $antwoord(['success' => false, 'error' => 'Deze taak bestaat niet (meer); vernieuw het scherm.'], 404);
}
$gebruiker = SecurityHelper::getCurrentUserData() ?? [];
$door = trim((string) ($gebruiker['userFullName'] ?? '')) ?: (string) ($gebruiker['userLogin'] ?? '');

switch ((string) ($invoer['action'] ?? '')) {
    case 'run':
        if (!$planner->isEnabled($taak)) {
            $antwoord(['success' => false, 'error' => $taak->name() . ' staat uit; zet hem eerst aan.'], 409);
        }
        $planner->requestRun($taak, $door);
        $antwoord($planner->clockTicking()
            ? ['success' => true, 'melding' => $taak->name() . ' start binnen een minuut.', 'waarschuwing' => false]
            : ['success' => true, 'melding' => $taak->name() . ' start zodra de klok tikt; die tikt nu niet.', 'waarschuwing' => true]);
        // no break: $antwoord stopt

    case 'enable':
    case 'disable':
        $aan = $invoer['action'] === 'enable';
        $planner->setEnabled($taak, $aan, $door);
        $antwoord(['success' => true, 'melding' => $taak->name() . ($aan ? ' staat aan.' : ' staat uit.')]);
        // no break: $antwoord stopt

    default:
        $antwoord(['success' => false, 'error' => 'Onbekende actie'], 400);
}
