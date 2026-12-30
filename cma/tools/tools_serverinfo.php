<?php
use App\Library\Application;
use App\Library\Arr;
use App\Library\Email;
use Cma\ToolbarHelper;
use Cma\SecurityHelper;
use App\Library\Request;
use App\Library\Response;

require_once __DIR__ . '/../bootstrap.inc';
// Een tool-pagina met de lichte JS-bundel (zie cma_js_bundle_light() in bootstrap.inc)
define('CMA_JS_PROFILE', 'light');

/**
 * Is this Application-setting a secret (API key, password, token, …)? Matched by
 * name so its value can be masked on the diagnostics screen. The goal is to make
 * "set but hidden for security" visibly different from "not set at all".
 */
function cma_serverinfo_is_secret(string $key): bool
{
    return (bool) preg_match(
        '/(password|passwd|\bpwd\b|secret|token|credential|api[_-]?key|apikey|access[_-]?key|private[_-]?key|client[_-]?secret|client[_-]?id|oauth|pipeline|authorization|php_auth|cookie|\bsalt\b|[_-]key$|^key$)/i',
        $key
    );
}

/**
 * Does the VALUE look like a secret regardless of its key name? Catches a PAT or
 * embedded credential in an innocuously-named setting (e.g. DEPLOY_PIPELINE
 * holding a GitHub token, or a "user:pass@host" URL).
 */
function cma_serverinfo_value_looks_secret(string $value): bool
{
    return (bool) preg_match(
        '~(gh[opusr]_[A-Za-z0-9_]{16,}|github_pat_[A-Za-z0-9_]{20,}|xox[baprs]-[A-Za-z0-9-]{10,}|sk-[A-Za-z0-9_-]{16,}|AKIA[0-9A-Z]{12,}|AIza[0-9A-Za-z_-]{20,}|://[^/:@\s]+:[^/@\s]{6,}@)~',
        $value
    );
}

/**
 * Mask a secret value: keep the first 3 chars (so the key stays identifiable),
 * then asterisks (capped so a long key doesn't blow out the table). Values of 3
 * chars or fewer are fully masked.
 */
function cma_serverinfo_mask(string $value): string
{
    $len = strlen($value);
    if ($len <= 3) {
        return str_repeat('*', max($len, 1));
    }
    return substr($value, 0, 3) . str_repeat('*', min($len - 3, 12));
}

/**
 * Render one settings value cell: masks secrets, shows arrays/objects/empty
 * distinctly, HTML-escapes everything. Shared by the Application-settings and
 * $_SERVER diagnostics tables so every value goes through the same masking.
 */
function cma_serverinfo_render_value(string $key, $raw): string
{
    if (Arr::isArray($raw)) {
        return '<span class="cma-tool__strong">{ Array }</span>';
    }
    if (is_object($raw)) {
        return '<span class="cma-tool__strong">{ Object }</span>';
    }
    $str = (string)$raw;
    if (cma_serverinfo_is_secret($key) || cma_serverinfo_value_looks_secret($str)) {
        if ($str === '') {
            return '<span class="cma-tool__em">(niet ingesteld)</span>';
        }
        return '<span class="cma-tool__strong">' . htmlspecialchars(cma_serverinfo_mask($str)) . '</span> '
             . '<span class="lnr lnr-lock" title="Verborgen om veiligheidsredenen — alleen de eerste 3 tekens worden getoond"></span> '
             . '<span class="cma-tool__em">verborgen</span>';
    }
    return '<span class="cma-tool__strong">' . htmlspecialchars($str) . '</span>';
}

// =========================================================================
// Test-email handler — POST-and-Redirect-to-Get (so a refresh doesn't
// resend) lives here so it runs before any HTML output.
// =========================================================================
$testMailResult = null;
$envSwitchResult = null;
$emailAvailable = class_exists(\App\Library\Email::class);

// =========================================================================
// Env-switch handler — writes APP_ENVIRONMENT to the currently loaded
// .env file (set by Bootstrap::prepareDotenv into $GLOBALS['_env_file'])
// and redirects so the next request reads the new value. Developers only.
// Runs before any output so the Location header can fire.
// =========================================================================
$siteRoot      = dirname(__DIR__, 2);
$activeEnvName = (string)($GLOBALS['_env_file'] ?? '');
// If Bootstrap didn't expose the loaded file (or left the bare default),
// re-derive it the SAME way Bootstrap::detectAndLoadEnv does — APP_ENVIRONMENT
// pick first, else the first-existing .env.* in L→O→T→A→P order. Without this
// the Omgeving-tab falsely showed ".env bestaat niet" on a site that actually
// runs on .env.local.
if ($activeEnvName === '' || $activeEnvName === '.env') {
    $envMap    = ['L' => '.env.local', 'O' => '.env.development', 'T' => '.env.test', 'A' => '.env.acceptance', 'P' => '.env.production'];
    $appEnvVar = (string)($_ENV['APP_ENVIRONMENT'] ?? $_SERVER['APP_ENVIRONMENT'] ?? '');
    if ($appEnvVar !== '' && isset($envMap[$appEnvVar]) && is_file($siteRoot . '/' . $envMap[$appEnvVar])) {
        $activeEnvName = $envMap[$appEnvVar];
    } else {
        foreach (['L', 'O', 'T', 'A', 'P'] as $ec) {
            if (is_file($siteRoot . '/' . $envMap[$ec])) { $activeEnvName = $envMap[$ec]; break; }
        }
    }
    if ($activeEnvName === '') { $activeEnvName = '.env'; }
}
$activeEnvPath = $siteRoot . '/' . $activeEnvName;

if (Request::post('action', '') === 'switch_env' && SecurityHelper::isDeveloper()) {
    $target = strtoupper(trim((string)Request::post('target', '')));
    if (!in_array($target, ['O', 'L', 'T', 'A', 'P'], true)) {
        $envSwitchResult = ['ok' => false, 'msg' => 'Ongeldige doel-omgeving.'];
    } else {
        $envFile = $activeEnvPath;
        if (!is_file($envFile)) {
            $envSwitchResult = ['ok' => false, 'msg' => 'Actief env-bestand <code>' . htmlspecialchars($activeEnvName) . '</code> bestaat niet (' . htmlspecialchars($envFile) . ').'];
        } elseif (!is_writable($envFile)) {
            $envSwitchResult = ['ok' => false, 'msg' => '<code>' . htmlspecialchars($activeEnvName) . '</code> is niet schrijfbaar — controleer rechten op ' . htmlspecialchars($envFile) . '.'];
        } else {
            $contents = (string)file_get_contents($envFile);
            $newLine  = 'APP_ENVIRONMENT=' . $target;
            $newContents = preg_match('/^APP_ENVIRONMENT=.*$/m', $contents)
                ? preg_replace('/^APP_ENVIRONMENT=.*$/m', $newLine, $contents)
                : rtrim($contents) . "\n" . $newLine . "\n";
            if (file_put_contents($envFile, $newContents) === false) {
                $envSwitchResult = ['ok' => false, 'msg' => 'Schrijven naar <code>.env</code> mislukt.'];
            } else {
                header('Location: tools_serverinfo.php?env_switched=' . urlencode($target));
                exit;
            }
        }
    }
}

// Pick up the success flash from the POST-Redirect-GET round-trip
if ($envSwitchResult === null && Request::query('env_switched', '') !== '') {
    $newEnv = strtoupper(trim((string)Request::query('env_switched', '')));
    if (in_array($newEnv, ['O', 'L', 'T', 'A', 'P'], true)) {
        $envSwitchResult = ['ok' => true, 'msg' => 'Omgeving omgeschakeld — <code>APP_ENVIRONMENT=' . $newEnv . '</code> staat nu in <code>.env</code>.'];
    }
}
if (Request::post('action', '') === 'send_test_mail' && SecurityHelper::isDeveloper()) {
    if (!$emailAvailable) {
        $testMailResult = ['ok' => false, 'msg' => 'App\\Library\\Email is niet beschikbaar op deze site. Voer <code>composer update stenversonline/platform</code> uit.'];
    } else {
        $to        = trim(Request::post('to', ''));
        $fromEmail = trim(Request::post('from_email', ''));
        $fromName  = trim(Request::post('from_name', ''));
        $subject   = trim(Request::post('subject', '')) ?: 'Test e-mail vanuit CMA';
        $body      = trim(Request::post('body', '')) ?: 'Dit is een test-e-mail vanuit de CMA Omgeving-tab.';
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $testMailResult = ['ok' => false, 'msg' => 'Geen geldig ontvanger-e-mailadres opgegeven.'];
        } elseif ($fromEmail !== '' && !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            $testMailResult = ['ok' => false, 'msg' => 'Afzender-adres is geen geldig e-mailadres.'];
        } else {
            try {
                $email = Email::create()
                    ->setSubject($subject)
                    ->setBody(nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')))
                    ->addRecipient($to);
                // Optional custom sender (name + address); falls back to the
                // configured default From when left blank.
                if ($fromEmail !== '') {
                    $email->setFrom($fromEmail, $fromName);
                }
                $sent = $email->send();
                if ($sent) {
                    $sim = Application::get('local', false);
                    $testMailResult = ['ok' => true, 'msg' => $sim
                        ? 'E-mail gesimuleerd (local-mode actief — er is niets echt verzonden).'
                        : 'E-mail succesvol verzonden naar ' . htmlspecialchars($to) . '.'];
                } else {
                    $err = method_exists($email, 'getError') ? $email->getError() : '';
                    $testMailResult = ['ok' => false, 'msg' => 'Verzending mislukt' . ($err ? ': ' . htmlspecialchars($err) : '.')];
                }
            } catch (\Throwable $e) {
                $testMailResult = ['ok' => false, 'msg' => 'Verzending mislukt: ' . htmlspecialchars($e->getMessage())];
            }
        }
    }
}

/**
* Main
*/
function main(): void
{
    global $testMailResult, $envSwitchResult, $activeEnvName, $activeEnvPath;

    Response::noCache();
    cma_html_header('CMA - Server informatie');
    echo '<BODY class="contentbody tools tool-serverinfo">';
    ToolbarHelper::tool('Server informatie', 'Bekijk server en PHP configuratie');
    echo '<div id="c" class="tools">';

    // Build tabs array — Omgeving lands first so the most actionable
    // info (env summary, test-mail, env switcher) is the default view.
    $tabs = ['Omgeving', 'Applicatie instellingen'];
    if (SecurityHelper::isDeveloper()) {
        $tabs[] = 'PHP info';
    }

    echo '<cma-tabs tabs="' . htmlspecialchars(json_encode($tabs)) . '">';

    // =====================================================================
    // Tab 0: Omgeving — env summary + test-mail + test/prod indicators
    //                  + environment switcher
    // =====================================================================
    echo '<div slot="tab-0">';
    renderEnvironmentTab($testMailResult, $envSwitchResult, $activeEnvName, $activeEnvPath);
    echo '</div>';

    // Tab 1: Application settings (was tab-0)
    echo '<div slot="tab-1">';
    $AppVal = null;
    $strKey = "";
    echo '<table>';
    echo '<TR><TD colspan=2><h2>Applicatie-instellingen</h2></TD></TR>';
    echo '<TR><TD colspan=2><span class="cma-tool__em">Waarden met een slot (<span class="lnr lnr-lock"></span>) zijn gevoelig (API-keys, wachtwoorden, tokens) en worden gedeeltelijk verborgen — alleen de eerste 3 tekens zijn zichtbaar. Instellingen zonder waarde worden weggelaten om ruis te vermijden.</span></TD></TR>';
    foreach (Application::getAll() as $AppVal => $__value) {
        if (substr($AppVal, 0, max(0, min(5, strlen($AppVal)))) === 'conn_') {
            continue;
        }
        $raw = Application::get($AppVal, '');
        // Skip settings with no value — an unset/empty key is just noise here.
        // Arrays/objects (e.g. the "start" config object) count as configured.
        if (!Arr::isArray($raw) && !is_object($raw) && trim((string)$raw) === '') {
            continue;
        }
        echo '<TR><TD>' . htmlspecialchars((string)$AppVal) . '</TD><TD>'
           . cma_serverinfo_render_value((string)$AppVal, $raw) . '</TD></TR>';
    }
    echo '<TR><TD colspan=2>&nbsp;</TD></TR>';
    echo '<TR><TD colspan=2><h2>Serverinstellingen</h2></TD></TR>';
    // Intentionally iterates $_SERVER to display all server variables for diagnostics
    foreach ($_SERVER as $strKey => $value) {
        echo '<TR><TD>' . htmlspecialchars($strKey) . '</TD><TD>' . cma_serverinfo_render_value((string)$strKey, $value) . '</TD></TR>';
    }
    echo '</table>';
    echo '</div>';

    // Tab 2: PHP Info - Developer only (was tab-1)
    if (SecurityHelper::isDeveloper()) {
        echo '<div slot="tab-2">';

        // Show php.ini edit link in development environments (L=Local, O=Ontwikkeling, T=Test)
        $env = Application::get('omgeving', '');
        $isDev = in_array($env, ['L', 'O', 'T']);
        $phpIniPath = php_ini_loaded_file();
        $additionalInis = php_ini_scanned_files();
        $userIniFilename = ini_get('user_ini.filename');

        if ($isDev) {
            echo '<div class="si-ini">';

            // Main php.ini
            if ($phpIniPath) {
                $vscodeUrl = 'vscode://file/' . str_replace('\\', '/', $phpIniPath);
                echo '<div class="si-ini-rij">';
                echo '<div class="si-ini-pad">';
                echo '<span class="cma-tool__strong">php.ini:</span><br>';
                echo '<code class="si-klein">' . htmlspecialchars($phpIniPath) . '</code>';
                echo '</div>';
                echo '<a href="' . htmlspecialchars($vscodeUrl) . '" class="btn btn-primary si-knop">';
                echo '<span class="lnr lnr-pencil"></span> Open in VS Code</a>';
                echo '</div>';
            } else {
                echo '<div class="si-ruimte"><span class="cma-tool__strong">php.ini:</span> <span class="cma-tool__em">Niet gevonden</span></div>';
            }

            // Additional scanned ini files
            if ($additionalInis) {
                $iniFiles = array_filter(array_map('trim', explode(',', $additionalInis)));
                echo '<div class="si-ruimte">';
                echo '<span class="cma-tool__strong">Extra ini bestanden:</span><br>';
                foreach ($iniFiles as $iniFile) {
                    $vscodeUrl = 'vscode://file/' . str_replace('\\', '/', $iniFile);
                    echo '<a class="si-ini-extra" href="' . htmlspecialchars($vscodeUrl) . '">';
                    echo htmlspecialchars(basename($iniFile)) . '</a>';
                }
                echo '</div>';
            }

            // User ini filename (.user.ini)
            if ($userIniFilename) {
                echo '<div>';
                echo '<span class="cma-tool__strong">User ini bestand:</span> <code>' . htmlspecialchars($userIniFilename) . '</code>';
                echo ' <span class="si-gedempt">(per-directory override)</span>';
                echo '</div>';
            }

            echo '</div>';

            // APCu status warning
            if (!function_exists('apcu_enabled') || !apcu_enabled()) {
                echo '<lib-message class="si-melding" type="warning">';
                echo '<span class="cma-tool__strong">APCu is niet actief!</span> Voeg de volgende regels toe aan php.ini voor betere performance:<br>';
                echo '<code class="si-code">';
                echo 'extension=apcu<br>apc.enabled=1<br>apc.shm_size=128M';
                echo '</code>';
                echo '</lib-message>';
            }
        }

        echo '<div class="phpinfo-container">';

        // Capture phpinfo output and embed it
        ob_start();
        phpinfo();
        $phpinfo = \App\Library\SecretMask::phpinfo((string) ob_get_clean());

        // Extract just the body content from phpinfo and clean up styles
        if (preg_match('/<body[^>]*>(.*)<\/body>/is', $phpinfo, $matches)) {
            // Remove inline styles that conflict with our layout
            $content = preg_replace('/<style[^>]*>.*?<\/style>/is', '', $matches[1]);
            echo $content;
        } else {
            echo $phpinfo;
        }

        echo '</div>';
        echo '</div>';
    }

    echo '</cma-tabs>';

    echo '</div></BODY></HTML>';
}

/**
 * Render the Omgeving tab — environment summary, test-email form, the
 * differences-between-test-and-prod table, and a env-switch shortcut.
 */
function renderEnvironmentTab(?array $testMailResult, ?array $envSwitchResult, string $activeEnvName, string $activeEnvPath): void
{
    // ---- Environment summary ----
    $envCode  = strtoupper((string)Application::get('omgeving', '?'));
    $envNames = [
        'O' => 'Ontwikkeling', 'L' => 'Lokaal', 'T' => 'Test',
        'A' => 'Acceptatie', 'P' => 'Productie'
    ];
    $envName = $envNames[$envCode] ?? 'Onbekend';
    $envBadgeType = match ($envCode) {
        'P'      => 'error',       // red — pay attention, this is live
        'A'      => 'warning',
        'T', 'O', 'L' => 'information',
        default  => 'information',
    };

    $cmaVersion = defined('CMA_APP_VERSION') ? CMA_APP_VERSION : 'onbekend';

    // Switch target — flip between T and P. From any other env (O/L/A)
    // the default target is P. Developers only.
    $envSwitchCell = '';
    if (SecurityHelper::isDeveloper()) {
        $target = $envCode === 'P' ? 'T' : 'P';
        $targetName = $envNames[$target] ?? $target;
        $confirmMsg = htmlspecialchars(
            'Schakel APP_ENVIRONMENT om naar ' . $target . ' (' . $targetName . ')? '
            . 'Deze wijziging wordt in .env weggeschreven en geldt voor alle gebruikers van deze site.',
            ENT_QUOTES, 'UTF-8'
        );
        $envSwitchCell  = '<form class="si-omgeving-form" method="post" action="">';
        $envSwitchCell .= '<input type="hidden" name="action" value="switch_env">';
        $envSwitchCell .= '<input type="hidden" name="target" value="' . $target . '">';
        $envSwitchCell .= '<button type="submit" class="btn btn-secondary btn-sm" '
                       .  'data-confirm="' . $confirmMsg . '" data-confirm-title="Omgeving wisselen" data-confirm-ok="Wisselen" data-confirm-cancel="Annuleren" '
                       .  'title="Schakel APP_ENVIRONMENT om naar ' . htmlspecialchars($targetName) . '">';
        $envSwitchCell .= '<span class="lnr lnr-sync"></span> Wissel naar ' . htmlspecialchars($target);
        $envSwitchCell .= '</button>';
        $envSwitchCell .= '</form>';
    }

    if ($envSwitchResult !== null) {
        $type = $envSwitchResult['ok'] ? 'success' : 'error';
        echo '<lib-message class="si-melding" type="' . $type . '" closable>' . $envSwitchResult['msg'] . '</lib-message>';
    }

    // Active .env file — set by Bootstrap::prepareDotenv based on either
    // APP_ENVIRONMENT in the OS env or the first existing .env.* file.
    // Show its basename (operator-visible) and flag whether it actually
    // exists on disk; an "unset" badge points at a misconfigured install.
    $envFileExists = is_file($activeEnvPath);
    $envFileCell = '<code>' . htmlspecialchars($activeEnvName) . '</code>';
    if (!$envFileExists) {
        $envFileCell .= ' <lib-label type="warning">niet gevonden</lib-label>'
            . '<br><span class="cma-tool__em">Gezocht op <code>' . htmlspecialchars($activeEnvPath) . '</code> — geen <code>.env.*</code> op de site-root gevonden. '
            . 'Als de site z\'n config uit OS-omgevingsvariabelen of <code>app.php</code> haalt is dat geen fout.</span>';
    } elseif (!is_writable($activeEnvPath)) {
        $envFileCell .= ' <lib-label type="warning">alleen-lezen</lib-label>';
    }

    // The sender the site really uses, from the one place that decides it.
    $senderInfo = \App\Library\Email::resolveSender();
    $fromAddr   = $senderInfo['email'] . ($senderInfo['configured'] ? '' : ' (terugvaladres — afzender niet ingesteld)');
    $fromName   = $senderInfo['name'];
    $simulation = (bool)Application::get('local', false);
    $testWrap   = (bool)Application::get('test', false);
    $mailServer = (string)Application::get('mail_server', 'localhost');
    // Wat Email echt gebruikt (ADMIN_EMAIL / Systeeminstellingen); app_beheerder_email in app.php is geen terugval meer.
    $adminMail  = (string) \App\Library\Settings::get('admin_email');
    $llmUrl     = (string) \App\Library\Settings::get('llm_url');
    $deployKey  = trim((string)(getenv('DEPLOY_SECRET') ?: ($_ENV['DEPLOY_SECRET'] ?? '')));
    // Wát de deploy met composer doet, is minstens zo belangrijk als of het geheim er is:
    // op 'install' volgt de server de vastgelegde composer.lock en blijft het platform
    // staan waar het staat, ook als er een nieuwe versie klaar ligt. Dat is een bewuste
    // keuze, maar wel een die je wilt kunnen ZIEN zonder de .env op de server te openen.
    // De versie die NU in vendor/ staat. Naast de methode hierboven maakt dat in één blik
    // duidelijk of de server achterloopt op wat er klaar ligt.
    $platformVersie = static function (): string {
        foreach ([dirname(__DIR__, 2), dirname(__DIR__, 3)] as $wortel) {
            $json = $wortel . '/vendor/stenversonline/platform/composer.json';
            if (is_file($json)) {
                $d = json_decode((string) @file_get_contents($json), true);
                if (is_array($d) && (string)($d['version'] ?? '') !== '') { return (string) $d['version']; }
                return 'onbekend (geen version in composer.json)';
            }
        }
        return 'niet gevonden';
    };
    $deployComposer = trim((string)(getenv('DEPLOY_COMPOSER_UPDATE') ?: ($_ENV['DEPLOY_COMPOSER_UPDATE'] ?? '')));
    $deployBranch   = trim((string)(getenv('DEPLOY_BRANCH') ?: ($_ENV['DEPLOY_BRANCH'] ?? '')));
    if ($deployComposer === '' ) {
        $deployMethode = 'update van de standaardpakketten (instelling niet gezet)';
    } elseif (strcasecmp($deployComposer, 'update') === 0) {
        $deployMethode = 'composer update van de standaardpakketten';
    } elseif (strcasecmp($deployComposer, 'install') === 0) {
        $deployMethode = 'composer install — vendor/ volgt composer.lock, het platform wordt NIET bijgewerkt';
    } elseif ($deployComposer === '-') {
        $deployMethode = 'composer-stap wordt overgeslagen';
    } else {
        $deployMethode = 'composer update van: ' . $deployComposer;
    }

    $boolLabel = static fn(bool $b, string $onLabel = 'Ja', string $offLabel = 'Nee'): string =>
        '<lib-label type="' . ($b ? 'warning' : 'success') . '">' . ($b ? $onLabel : $offLabel) . '</lib-label>';
    $code  = static fn(string $v): string => '<code>' . htmlspecialchars($v) . '</code>';
    $unset = '<span class="cma-tool__em">niet ingesteld</span>';

    // Render one settings category as an <h2> + listtable. Each category gets
    // its own icon so operators can scan the page by topic (mail/deploy/etc.).
    $renderTable = static function (string $icon, string $title, array $rows): void {
        echo '<h2><span class="lnr ' . $icon . '"></span> ' . htmlspecialchars($title) . '</h2>';
        echo '<lib-table><table class="listtable">';
        echo '<thead><tr class="listheader"><th class="si-instelling">Instelling</th><th>Waarde</th></tr></thead><tbody>';
        foreach ($rows as [$label, $value]) {
            echo '<tr><td>' . htmlspecialchars($label) . '</td><td>' . $value . '</td></tr>';
        }
        echo '</tbody></table></lib-table>';
    };

    $renderTable('lnr-cog', 'Omgeving', [
        ['Omgeving',            '<lib-label type="' . $envBadgeType . '">' . htmlspecialchars($envCode . ' — ' . $envName) . '</lib-label>' . $envSwitchCell],
        ['Actief .env bestand', $envFileCell],
        ['CMA platform versie', $code('v' . $cmaVersion)],
        ['Applicatie naam',     ($appNaam = trim(strip_tags((string) \App\Library\Settings::get('app_name')))) !== '' ? htmlspecialchars($appNaam) : $unset],
        ['Debug mode',          Application::get('debug', false) ? 'Aan' : 'Uit'],
    ]);

    // Hoeveel verzoeken PHP tegelijk verwerkt: onder IIS het maxInstances van FastCGI (de rest wacht in de rij).
    require_once dirname(__DIR__) . '/classes/Services/PhpAdvice.php';
    $fastCgi = \Cma\Services\PhpAdvice::fastCgi();
    $fastCgiCel = static function (array $f) use ($code): string {
        $max = $f['max'];
        if ($max === null) {
            return '<span class="cma-tool__em">niet te lezen</span>';
        }
        $uit = $code($max === 0 ? '0 (IIS bepaalt zelf)' : (string) $max . ($max === \Cma\Services\PhpAdvice::FASTCGI_IIS_STANDAARD ? ' (standaard van IIS)' : ''));
        if ($max !== 0 && $max < \Cma\Services\PhpAdvice::FASTCGI_AANBEVOLEN) {
            $uit .= ' <lib-label type="warning">te laag</lib-label><br><span class="cma-tool__em">Als administrator in PowerShell: </span>'
                . $code(\Cma\Services\PhpAdvice::fastCgiCommando($f['php']));
        }
        if ($f['werkstation']) {
            $uit .= '<br><span class="cma-tool__em">Windows zonder Server: IIS verwerkt hier hoogstens 3 (Home) of 10 (Pro) verzoeken tegelijk.</span>';
        }
        return $uit;
    };

    $renderTable('lnr-server', 'Server', array_merge([
        ['PHP versie',      $code(PHP_VERSION . ' (' . PHP_SAPI . ')')],
        ['Server software', htmlspecialchars($_SERVER['SERVER_SOFTWARE'] ?? '?')],
        ['Host',            $code($_SERVER['HTTP_HOST'] ?? '?')],
        ['HTTPS',           !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'Ja' : '<span class="cma-tool__em">Nee</span>'],
        ['Document root',   $code($_SERVER['DOCUMENT_ROOT'] ?? '?')],
    ], $fastCgi !== null ? [['PHP-processen tegelijk (FastCGI maxInstances)', $fastCgiCel($fastCgi)]] : []));

    $renderTable('lnr-equalizer', 'PHP-limieten', [
        ['Memory limit',  $code((string)ini_get('memory_limit'))],
        ['Upload max',    $code((string)ini_get('upload_max_filesize'))],
        ['Post max',      $code((string)ini_get('post_max_size'))],
        ['Max execution', htmlspecialchars((string)ini_get('max_execution_time')) . ' s'],
    ]);

    $renderTable('lnr-envelope', 'Mail', [
        ['Mail-simulatie (geen echte verzending)', $boolLabel($simulation, 'Aan (local)', 'Uit')],
        ['Test-wrap op uitgaande mail',            $boolLabel($testWrap, 'Aan', 'Uit')],
        ['SMTP-server',                            $code($mailServer)],
        ['Afzender-adres (email_from)',            $fromAddr !== '' ? $code($fromAddr) : $unset],
        ['Afzender-naam (email_fromname)',         $fromName !== '' ? htmlspecialchars($fromName) : $unset],
        ['Beheerder e-mail (BCC op alle mail)',    $adminMail !== '' ? $code($adminMail) : $unset],
    ]);

    $renderTable('lnr-rocket', 'Deployment', [
        ['DEPLOY_SECRET aanwezig',   $boolLabel($deployKey !== '', 'Ja', 'Nee')],
        ['Composer bij een deploy',  htmlspecialchars($deployMethode)],
        ['DEPLOY_COMPOSER_UPDATE',   $deployComposer === '' ? $unset : $code($deployComposer)],
        ['Branch',                   $deployBranch === '' ? $unset . ' (dan: main)' : $code($deployBranch)],
        ['Platformversie nu geïnstalleerd', $code($platformVersie())],
    ]);

    // Hoe vaak stond de vaste (persistente) verbinding met een Access-bestand uit? Na elke schrijfactie opent elk request
    // db_persistent_write_pause seconden lang een verse verbinding (Database::persistentPauseShare()).
    $accessDsns = [];
    foreach (\App\Library\Database::namedConnectionDsns() as $naam => $dsn) {
        $pad = \App\Library\DatabaseRelease::accessPath($dsn);
        if ($pad !== '') {
            $sleutel = strtolower($pad);
            $accessDsns[$sleutel]['dsn'] = $dsn;
            $accessDsns[$sleutel]['namen'][] = $naam;
        }
    }
    if ($accessDsns !== []) {
        echo '<h2><span class="lnr lnr-database"></span> Vaste databaseverbinding</h2>';
        $regels = [];
        foreach ($accessDsns as $db) {
            foreach (\App\Library\Database::writeMomentDays($db['dsn']) as $dag => $bestand) {
                $r = \App\Library\Database::persistentPauseShare($db['dsn'], $dag);
                $regels[] = '<tr><td>' . htmlspecialchars(\App\Library\Date::displayDate($dag)) . '</td>'
                    . '<td>' . htmlspecialchars(implode(', ', $db['namen'])) . '</td>'
                    . '<td class="si-getal">' . $r['schrijfmomenten'] . '</td>'
                    . '<td class="si-getal">' . number_format($r['aandeel_uit'], 1, ',', '.') . '%</td></tr>';
            }
        }
        if ($regels === []) {
            echo '<p class="cma-tool__em">Nog geen schrijfmomenten vastgelegd (gezocht in <code>.cache/db</code>).</p>';
        } else {
            echo '<lib-table><table class="listtable">'
                . '<thead><tr class="listheader"><th>Dag</th><th>Database</th><th class="si-getal">Schrijfmomenten (8-18 uur)</th>'
                . '<th class="si-getal">Werktijd zonder vaste verbinding</th></tr></thead><tbody>'
                . implode('', $regels) . '</tbody></table></lib-table>';
        }
    }

    $renderTable('lnr-lock', 'Beveiliging', [
        ['Display errors',                  $boolLabel((bool)ini_get('display_errors'), 'Aan', 'Uit')],
        ['Cookie secure flag (HTTPS-only)', $boolLabel((bool)ini_get('session.cookie_secure'), 'Aan', 'Uit')],
        ['Error log',                       $code((string)(ini_get('error_log') ?: 'php default'))],
    ]);

    $renderTable('lnr-brain', 'Integraties', [
        ['LLM_URL', $llmUrl !== '' ? $code($llmUrl) : $unset],
    ]);

    // ---- Test e-mail form ----
    if (SecurityHelper::isDeveloper()) {
        echo '<h2><span class="lnr lnr-envelope"></span> Test e-mail versturen</h2>';
        if ($testMailResult !== null) {
            $type = $testMailResult['ok'] ? 'success' : 'error';
            echo '<lib-message class="si-melding" type="' . $type . '" closable>' . $testMailResult['msg'] . '</lib-message>';
        }
        if (!class_exists(\App\Library\Email::class)) {
            echo '<lib-message type="warning">';
            echo 'De <code>App\\Library\\Email</code> klasse is op deze site niet beschikbaar. ';
            echo 'Voer <code>composer update stenversonline/platform</code> uit zodat <code>vendor/</code> wordt bijgewerkt.';
            echo '</lib-message>';
        } else {
            $prefillTo    = htmlspecialchars($adminMail);
            // The sender the site really uses (Email::resolveSender); an
            // unconfigured sender leaves the address empty so the tester sees it.
            $senderInfo   = \App\Library\Email::resolveSender();
            $prefillFromE = htmlspecialchars($senderInfo['configured'] ? $senderInfo['email'] : '');
            $prefillFromN = htmlspecialchars($senderInfo['name']);
            // Outlook-style "new mail" compose window (styling in .cma-mailcompose,
            // style.css). From defaults to the configured sender; leave it as-is or
            // override name + address per test.
            echo '<form method="post" action="" class="cma-mailcompose">';
            echo '<input type="hidden" name="action" value="send_test_mail">';
            echo '<div class="cma-mailcompose__bar"><span class="lnr lnr-envelope"></span> Nieuw bericht — test</div>';
            echo '<div class="cma-mailcompose__row"><span class="cma-mailcompose__lbl">Van</span><span class="cma-mailcompose__from">';
            echo '<input class="name" type="text" name="from_name" value="' . $prefillFromN . '" placeholder="Afzendernaam" aria-label="Afzendernaam">';
            echo '<input class="addr" type="email" name="from_email" value="' . $prefillFromE . '" placeholder="afzender@voorbeeld.nl" aria-label="Afzenderadres">';
            echo '</span></div>';
            echo '<div class="cma-mailcompose__row"><span class="cma-mailcompose__lbl">Aan</span>';
            echo '<input type="email" name="to" required value="' . $prefillTo . '" placeholder="ontvanger@voorbeeld.nl" aria-label="Aan"></div>';
            echo '<div class="cma-mailcompose__row"><span class="cma-mailcompose__lbl">Onderwerp</span>';
            echo '<input type="text" name="subject" value="Test e-mail vanuit CMA" aria-label="Onderwerp"></div>';
            echo '<textarea class="cma-mailcompose__body" name="body" placeholder="Bericht" aria-label="Bericht">Dit is een test-e-mail vanuit de CMA Omgeving-tab.</textarea>';
            echo '<div class="cma-mailcompose__actions"><button type="submit" class="btn btn-primary"><span class="lnr lnr-paper-plane"></span> Verzenden</button></div>';
            echo '</form>';
            if ($simulation) {
                echo '<lib-message class="si-boven" type="info" compact>';
                echo 'Local-mode is actief — de verzending wordt gesimuleerd en de body wordt in een preview-venster getoond i.p.v. via SMTP geleverd.';
                echo '</lib-message>';
            }
        }
    }

}

// Call main function
main();
?>
