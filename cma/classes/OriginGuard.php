<?php

declare(strict_types=1);

namespace Cma;

/**
 * OriginGuard — tweede laag naast SameSite=Lax tegen CSRF: een muterend request (POST/PUT/PATCH/DELETE) moet van de eigen site komen.
 *
 * Een browser stuurt bij een cross-site POST altijd een Origin-header mee (en Sec-Fetch-Site: cross-site), en een aanvaller kan die niet
 * weglaten of vervalsen. Daarom:
 *   - GET/HEAD/OPTIONS: nooit gecontroleerd (die muteren niet; dat is de afspraak van de CMA).
 *   - Sec-Fetch-Site: cross-site  -> schending (een moderne browser zegt zelf dat het van elders komt).
 *   - Origin aanwezig             -> moet dezelfde host (en poort) zijn als het request, of in csrf_trusted_origins staan. "null" is een schending.
 *   - Alleen Referer aanwezig     -> idem, op de host van de Referer.
 *   - Geen van beide               -> TOEGESTAAN. Dat is geen browser-CSRF (een browser stuurt bij POST altijd Origin): curl, Cypress cy.request,
 *                                   server-naar-server en de endpoint-tester sturen er geen. Een aanvaller kan een browser niet beide laten
 *                                   weglaten, dus dit laat geen gat.
 * Modus (setting csrf_origin_check): off | report (standaard: toestaan en loggen) | on (403 bij een schending).
 *
 * Pure beslislogica (geen globals), zodat ze te testen is; cma/bootstrap.inc roept guard() aan.
 */
final class OriginGuard
{
    public const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /** Scripts die een cross-site request horen te krijgen: de IdP stuurt de gebruiker terug (SSO) en statische bestanden. */
    public const EXEMPT_SCRIPTS = ['sso_callback.php', 'minify.php'];

    /**
     * @param array<string,mixed> $server  $_SERVER (REQUEST_METHOD, HTTP_HOST, HTTP_ORIGIN, HTTP_REFERER, HTTP_SEC_FETCH_SITE, HTTPS, SCRIPT_NAME)
     * @param string              $mode    off|report|on
     * @param string              $trusted extra toegestane origins, gescheiden door komma, spatie of ;
     * @return array{allowed:bool,violation:bool,reason:string}
     */
    public static function evaluate(array $server, string $mode, string $trusted = '', string $script = ''): array
    {
        $ok = ['allowed' => true, 'violation' => false, 'reason' => ''];
        $mode = strtolower(trim($mode));
        $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        if ($mode === 'off' || in_array($method, self::SAFE_METHODS, true)) {
            return $ok;
        }
        foreach (self::EXEMPT_SCRIPTS as $exempt) {
            if ($script !== '' && stripos($script, $exempt) !== false) {
                return $ok;
            }
        }

        $reason = self::violationReason($server, $trusted);
        if ($reason === '') {
            return $ok;
        }
        return ['allowed' => $mode !== 'on', 'violation' => true, 'reason' => $reason];
    }

    /** '' als het request van de eigen site komt (of niet van een browser), anders de reden. */
    private static function violationReason(array $server, string $trusted): string
    {
        $site = strtolower((string) ($server['HTTP_SEC_FETCH_SITE'] ?? ''));
        $origin = trim((string) ($server['HTTP_ORIGIN'] ?? ''));
        $referer = trim((string) ($server['HTTP_REFERER'] ?? ''));
        $trustedHosts = self::hosts($trusted);
        $own = self::hostKey((string) ($server['HTTP_HOST'] ?? ''), self::isHttps($server));

        if ($origin !== '') {
            if (strtolower($origin) === 'null') {
                return 'Origin: null';
            }
            $key = self::originKey($origin);
            if ($key !== '' && ($key === $own || in_array($key, $trustedHosts, true))) {
                return '';
            }
            return 'Origin ' . $origin . ' is niet ' . ($own !== '' ? $own : 'deze site');
        }
        if ($site === 'cross-site') {
            return 'Sec-Fetch-Site: cross-site';
        }
        if ($referer !== '') {
            $key = self::originKey($referer);
            if ($key !== '' && ($key === $own || in_array($key, $trustedHosts, true))) {
                return '';
            }
            return 'Referer ' . $referer . ' is niet ' . ($own !== '' ? $own : 'deze site');
        }
        return '';   // geen Origin en geen Referer: geen browser-CSRF
    }

    private static function isHttps(array $server): bool
    {
        $h = strtolower((string) ($server['HTTPS'] ?? ''));
        return ($h !== '' && $h !== 'off') || (string) ($server['SERVER_PORT'] ?? '') === '443';
    }

    /** host[:poort] in kleine letters, zonder de standaardpoort. */
    private static function hostKey(string $hostPort, bool $https): string
    {
        $hostPort = strtolower(trim($hostPort));
        if ($hostPort === '') {
            return '';
        }
        $default = $https ? ':443' : ':80';
        return substr($hostPort, -strlen($default)) === $default ? substr($hostPort, 0, -strlen($default)) : $hostPort;
    }

    /** De host[:poort] van een Origin of Referer (een URL). */
    private static function originKey(string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p) || empty($p['host'])) {
            return '';
        }
        $https = strtolower((string) ($p['scheme'] ?? '')) === 'https';
        $port = isset($p['port']) ? ':' . $p['port'] : '';
        return self::hostKey(strtolower($p['host']) . $port, $https);
    }

    /** @return string[] host[:poort]-sleutels uit een lijst origins of hosts */
    private static function hosts(string $list): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', trim($list)) ?: [] as $item) {
            if ($item === '') {
                continue;
            }
            $key = self::originKey(preg_match('#^https?://#i', $item) ? $item : 'https://' . $item);
            if ($key !== '') {
                $out[] = $key;
                $out[] = self::hostKey(preg_replace('#^https?://#i', '', strtolower($item)), false);
            }
        }
        return $out;
    }

    /**
     * De controle voor het huidige request: bij een schending loggen, en in modus "on" met 403 stoppen.
     * Aangeroepen vanuit cma/bootstrap.inc, vóór de login-controle.
     */
    public static function guard(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $mode = (string) \App\Library\Settings::get('csrf_origin_check');
        $r = self::evaluate($_SERVER, $mode, (string) \App\Library\Settings::get('csrf_trusted_origins'), (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        if (!$r['violation']) {
            return;
        }
        error_log('[OriginGuard] ' . ($r['allowed'] ? 'schending (alleen gelogd)' : 'geweigerd') . ': ' . ($_SERVER['REQUEST_METHOD'] ?? '') . ' '
            . ($_SERVER['REQUEST_URI'] ?? '') . ' — ' . $r['reason']);
        if ($r['allowed']) {
            return;
        }
        http_response_code(403);
        $api = stripos((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '/api/') !== false || stripos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'json') !== false
            || stripos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'json') !== false;
        if ($api) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Request geweigerd: afkomstig van een andere site.', 'csrf' => true]);
        } else {
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Request geweigerd: afkomstig van een andere site.';
        }
        exit;
    }
}
