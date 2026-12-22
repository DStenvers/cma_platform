<?php
/**
 * 404 lists API — hack attempts and ignored 404s (App\Library\NotFoundLists).
 *
 *   GET  ?action=list                                  → {success, lijsten, labels}
 *   POST {action:"add",    lijst, patroon}             → {success, lijsten, melding}  (melding: hoeveel regels van tabblad wisselen)
 *   POST {action:"update", lijst, oud, patroon}        → {success, lijsten, melding}
 *   POST {action:"remove", lijst, patroon}             → {success, lijsten, melding}
 *   POST {action:"defaults"}                         → {success, lijsten}  (default hack list, only while the list holds <= 2)
 *   POST {action:"analyse"}                          → {success, voorstellen:[{patroon,reden,aantal,voorbeelden}]}  (LLM over de laatste dagen 404-log)
 *   POST {action:"unblock", ip}                        → {success}  (HackBlocker)
 *   POST {action:"block",   ip, minuten}               → {success}  (HackBlocker, by hand)
 *
 * Used by the 404 log in the logreader (marking a miss from its detail window,
 * and the tabs "Patronen" and "Blokkades"). Administrators and up.
 */

declare(strict_types=1);

use App\Library\HackBlocker;
use App\Library\Llm;
use App\Library\NotFoundAnalyzer;
use App\Library\NotFoundLists;
use App\Library\Request;
use App\Library\Response;
use Cma\SecurityHelper;

require_once __DIR__ . '/../bootstrap.inc';

Response::noCache();
header('Content-Type: application/json; charset=utf-8');

if (!SecurityHelper::isAdmin()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Geen toegang']);
    exit;
}

$lists = NotFoundLists::forSite(dirname(__DIR__, 2));
$input = Request::server('REQUEST_METHOD') === 'POST'
    ? (json_decode((string) file_get_contents('php://input'), true) ?: [])
    : [];
$action = (string) ($input['action'] ?? Request::query('action', 'list'));

$antwoord = static function (bool $ok, string $fout = '', string $melding = '') use ($lists): void {
    $uit = ['success' => $ok, 'lijsten' => $lists->all(), 'labels' => NotFoundLists::LABELS];
    if (!$ok) {
        $uit['error'] = $fout;
    } elseif ($melding !== '') {
        $uit['melding'] = $melding;
    }
    echo json_encode($uit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
};

switch ($action) {
    case 'list':
        $antwoord(true);
        break;

    case 'add':
    case 'update':
    case 'remove':
        if (Request::server('REQUEST_METHOD') !== 'POST') {
            http_response_code(405);
            $antwoord(false, 'Alleen POST');
            break;
        }
        $lijst = (string) ($input['lijst'] ?? '');
        $patroon = (string) ($input['patroon'] ?? '');
        if (!NotFoundLists::isList($lijst) || trim($patroon) === '') {
            http_response_code(400);
            $antwoord(false, 'Onbekende lijst of leeg patroon');
            break;
        }
        // De logreader deelt de regels in bij het lezen, dus ze wisselen vanzelf van tabblad; hier alleen tellen hoeveel.
        // Het log wordt één keer gelezen: wat er ondertussen bijkomt, telt niet als verplaatst.
        $paden = NotFoundLists::pathCounts(NotFoundAnalyzer::allLines(dirname(__DIR__, 2) . '/.logs/404'));
        $gemistVoor = $lists->missed($paden);
        [$ok, $fout, $gedaan] = match ($action) {
            'add' => [$lists->add($lijst, $patroon, SecurityHelper::getCurrentUserName()), 'Dit patroon staat al op de lijst, of de lijst kon niet worden opgeslagen', 'toegevoegd'],
            'update' => [$lists->update($lijst, (string) ($input['oud'] ?? ''), $patroon), 'Het nieuwe patroon staat al op de lijst, het oude niet meer, of de lijst kon niet worden opgeslagen', 'gewijzigd'],
            'remove' => [$lists->remove($lijst, $patroon), 'Patroon niet gevonden', 'verwijderd'],
        };
        if (!$ok) {
            $antwoord(false, $fout);
            break;
        }
        $gemistNa = $lists->missed($paden);
        $eraf = array_sum(array_diff_key($gemistVoor, $gemistNa));
        $erbij = array_sum(array_diff_key($gemistNa, $gemistVoor));
        $regels = static fn (int $n): string => $n === 1 ? '1 regel' : $n . ' regels';
        $delen = array_filter([
            $eraf > 0 ? $regels($eraf) . ' overgezet van Gemist naar ' . NotFoundLists::LABELS[$lijst] : '',
            $erbij > 0 ? $regels($erbij) . ' terug naar Gemist' : '',
        ]);
        $antwoord(true, '', 'Patroon ' . $gedaan . ': ' . ($delen === [] ? 'geen regels in het 404-log verplaatst' : implode(', ', $delen)));
        break;

    case 'defaults':
        if (Request::server('REQUEST_METHOD') !== 'POST') {
            http_response_code(405);
            $antwoord(false, 'Alleen POST');
            break;
        }
        $ok = $lists->addDefaults(SecurityHelper::getCurrentUserName());
        $antwoord($ok, 'De hacklijst is al gevuld, of de lijst kon niet worden opgeslagen');
        break;

    case 'analyse':
        if (Request::server('REQUEST_METHOD') !== 'POST') {
            http_response_code(405);
            $antwoord(false, 'Alleen POST');
            break;
        }
        if (!Llm::isConfigured()) {
            $antwoord(false, 'Er is geen LLM ingesteld (Beheerstools → LLM management)');
            break;
        }
        $siteRoot = dirname(__DIR__, 2);
        $kandidaten = NotFoundAnalyzer::candidates(NotFoundAnalyzer::recentLines($siteRoot . '/.logs/404'), $lists);
        $resultaat = NotFoundAnalyzer::suggest($kandidaten, $lists);
        if ($resultaat['ok']) {
            NotFoundAnalyzer::markRun($siteRoot);
        }
        echo json_encode(
            ['success' => $resultaat['ok'], 'error' => $resultaat['error'], 'voorstellen' => $resultaat['suggestions'], 'paden' => count($kandidaten)],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        break;

    case 'unblock':
        if (Request::server('REQUEST_METHOD') !== 'POST') {
            http_response_code(405);
            $antwoord(false, 'Alleen POST');
            break;
        }
        $ok = (new HackBlocker(dirname(__DIR__, 2)))->unblock((string) ($input['ip'] ?? ''));
        $antwoord($ok, $ok ? '' : 'Dit IP is niet (meer) geblokkeerd');
        break;

    case 'block':
        if (Request::server('REQUEST_METHOD') !== 'POST') {
            http_response_code(405);
            $antwoord(false, 'Alleen POST');
            break;
        }
        $ip = trim((string) ($input['ip'] ?? ''));
        if ($ip !== '' && ($ip === (string) Request::server('REMOTE_ADDR') || HackBlocker::isOwnServer($ip, $_SERVER))) {
            http_response_code(400);
            $antwoord(false, 'Je kunt je eigen IP-adres of dat van deze server niet blokkeren');
            break;
        }
        $ok = (new HackBlocker(dirname(__DIR__, 2)))->blockManually($ip, (int) ($input['minuten'] ?? 0));
        if (!$ok) {
            http_response_code(400);
        }
        $antwoord($ok, $ok ? '' : 'Geen geldig IP-adres of aantal minuten, of de blokkade kon niet worden opgeslagen');
        break;

    default:
        http_response_code(400);
        $antwoord(false, 'Onbekende actie');
}
