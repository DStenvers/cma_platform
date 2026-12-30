<?php

declare(strict_types=1);

namespace Cma\Services;

use App\Library\Application;
use App\Library\Cookie;
use App\Library\Database;
use App\Library\Request;
use App\Library\Server;
use App\Library\SQL;

/**
 * SSO Service voor OAuth2 authenticatie
 *
 * Implementeert OAuth2 Authorization Code flow met Eudonet Identity Provider.
 * Hergebruikt configuratie uit .env bestanden.
 */
class SsoService
{
    // Cookie namen voor SSO state management
    private const COOKIE_SSO_STATE = 'cma_sso_state';
    private const COOKIE_SSO_NONCE = 'cma_sso_nonce';
    private const COOKIE_SSO_CODE_VERIFIER = 'cma_sso_code_verifier';
    private const COOKIE_SSO_RETURN_URL = 'cma_sso_return_url';
    /** Rem op het opnieuw beginnen na een verlopen inlogpoging (zie restartExpiredLogin()). */
    private const COOKIE_SSO_RESTART = 'cma_sso_opnieuw';
    /** Zelf uitgelogd: de volgende SSO-login met prompt=login (zie forcedLoginUrl()). */
    public const COOKIE_SSO_LOGGED_OUT = 'cma_sso_uitgelogd';

    /**
     * Controleer of SSO is ingeschakeld
     */
    public static function isEnabled(): bool
    {
        return (bool) \App\Library\Settings::get('sso_enabled');
    }

    /**
     * Controleer of SSO verplicht is (geen lokale login)
     */
    public static function isForced(): bool
    {
        return (bool) \App\Library\Settings::get('sso_force');
    }

    /**
     * Is de huidige gebruiker via de SSO ingelogd? Dan toont de CMA nergens "Wachtwoord wijzigen": het wachtwoord hoort bij de IdP.
     * Bij verplichte SSO geldt dat altijd, ook na een inlogcode tijdens een storing: er bestaan dan geen CMA-wachtwoorden.
     */
    public static function loggedInViaSso(): bool
    {
        return self::isEnabled() && (self::isForced() || Cookie::get(\Cma\SecurityHelper::COOKIE_VIA_SSO, '') === '1');
    }

    /**
     * Staat de SSO down? De site bewaakt de IdP (task_sso_check.php) en zet dan de vlag
     * <cache_directory>/sso_status.json; het CMA leest die alleen en beoordeelt hem nooit zelf op leeftijd.
     * Buiten productie simuleert ?sso_down=1 een storing.
     */
    public static function isDown(): bool
    {
        if (!self::isEnabled()) {
            return false;
        }
        if ((string) Request::query('sso_down', '') === '1' && strtoupper((string) Application::get('omgeving', '')) !== 'P') {
            return true;
        }
        $dir = rtrim((string) \App\Library\Settings::get('cache_directory'), '/\\');
        if ($dir === '') {
            // Geen cache_directory ingesteld: dezelfde standaard als de site (.cache in de site-root), anders ziet het CMA de vlag nooit
            $dir = dirname(__DIR__, 3) . '/.cache';
        }
        $pad = $dir . DIRECTORY_SEPARATOR . 'sso_status.json';
        if (!is_file($pad)) {
            return false;
        }
        $vlag = json_decode((string) @file_get_contents($pad), true);
        return is_array($vlag) && !empty($vlag['down']);
    }

    /**
     * Genereer een random string voor state/nonce
     */
    public static function generateRandomString(int $length = 32): string
    {
        $bytes = random_bytes($length);
        return bin2hex($bytes);
    }

    /**
     * PKCE code_verifier (RFC 7636): 64 tekens uit [A-Za-z0-9-_], bewaard in een cookie tot
     * de callback hem bij het token-verzoek meestuurt. Eudonet CRM weigert een autorisatie zonder
     * ("Only code challenge method 'S256' is supported"); andere IdP's negeren hem.
     */
    public static function generateCodeVerifier(): string
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        Cookie::set(self::COOKIE_SSO_CODE_VERIFIER, $verifier, 0, '/', '', null, true);
        return $verifier;
    }

    /**
     * PKCE code_challenge bij een verifier: base64url(SHA-256(verifier)), methode S256.
     */
    public static function codeChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * Genereer state parameter en sla op in cookie
     */
    public static function generateState(): string
    {
        $state = self::generateRandomString(16);
        Cookie::set(self::COOKIE_SSO_STATE, $state, 0, '/', '', null, true);
        return $state;
    }

    /**
     * Genereer nonce parameter en sla op in cookie
     */
    public static function generateNonce(): string
    {
        $nonce = self::generateRandomString(16);
        Cookie::set(self::COOKIE_SSO_NONCE, $nonce, 0, '/', '', null, true);
        return $nonce;
    }

    /**
     * Sla return URL op in cookie
     */
    public static function setReturnUrl(string $url): void
    {
        Cookie::set(self::COOKIE_SSO_RETURN_URL, $url, 0, '/', '', null, true);
    }

    /**
     * Haal return URL op uit cookie
     */
    public static function getReturnUrl(): string
    {
        $url = Cookie::get(self::COOKIE_SSO_RETURN_URL, '');
        Cookie::delete(self::COOKIE_SSO_RETURN_URL);
        return $url;
    }

    /**
     * Valideer state parameter tegen cookie
     */
    public static function validateState(string $state): bool
    {
        $storedState = Cookie::get(self::COOKIE_SSO_STATE, '');
        Cookie::delete(self::COOKIE_SSO_STATE);

        if (empty($state) || empty($storedState)) {
            return false;
        }

        return hash_equals($storedState, $state);
    }

    /**
     * Hoort deze terugkeer van de IdP niet (meer) bij de inlogpoging van deze browser, en mag het inloggen opnieuw beginnen? State en
     * PKCE-verifier staan in cookies tot de browser sluit: na een herstart zijn ze weg, en een nieuwere poging in een ander tabblad
     * overschrijft ze. Eén keer per twee minuten: ontbreken de cookies steeds, dan volgt de foutmelding in plaats van een lus.
     */
    public static function restartExpiredLogin(string $state): bool
    {
        $storedState = (string) Cookie::get(self::COOKIE_SSO_STATE, '');
        if ($storedState !== '' && hash_equals($storedState, $state) && (string) Cookie::get(self::COOKIE_SSO_CODE_VERIFIER, '') !== '') {
            return false;
        }
        if ((string) Cookie::get(self::COOKIE_SSO_RESTART, '') !== '') {
            return false;
        }
        Cookie::set(self::COOKIE_SSO_RESTART, '1', 120, '/', '', null, true);
        return true;
    }

    /**
     * Bouw de authorization URL voor redirect naar IDP
     */
    public static function getAuthorizationUrl(string $returnUrl = '', string $promptOverride = ''): string
    {
        $state = self::generateState();
        $nonce = self::generateNonce();
        $codeVerifier = self::generateCodeVerifier();

        if (!empty($returnUrl)) {
            self::setReturnUrl($returnUrl);
        }

        $idpUrl = rtrim((string) \App\Library\Settings::get('sso_idp_url'), '/');
        $authEndpoint = ltrim((string) \App\Library\Settings::get('sso_authorize_endpoint'), '/');
        $clientId = (string) \App\Library\Settings::get('sso_client_id');
        $redirectUri = self::getCallbackUrl();
        $scope = (string) \App\Library\Settings::get('sso_scope');
        $responseType = (string) \App\Library\Settings::get('sso_response_type');
        $prompt = $promptOverride !== '' ? $promptOverride : (string) \App\Library\Settings::get('sso_prompt');

        $params = [
            'response_type' => $responseType,
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'scope' => $scope,
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::codeChallenge($codeVerifier),
            'code_challenge_method' => 'S256',
        ];

        // Lege prompt = parameter weglaten: wie al bij de IdP is ingelogd, komt dan zonder
        // wachtwoord terug ("prompt=" leeg weigert Keycloak).
        if ($prompt !== '') {
            $params['prompt'] = $prompt;
        }

        return $idpUrl . '/' . $authEndpoint . '?' . http_build_query($params);
    }

    /**
     * Waar login.php heen gaat als SSO verplicht is: sso_login.php, na zelf uitloggen met
     * prompt=login — anders logt de nog lopende IdP-sessie je direct weer in.
     */
    public static function forcedLoginUrl(): string
    {
        // Eén keer: daarna is de markering op. Log je intussen elders in (bv. op de
        // front-end via de IdP), dan gaat de volgende keer weer stil.
        if (Cookie::get(self::COOKIE_SSO_LOGGED_OUT, '') !== '') {
            Cookie::delete(self::COOKIE_SSO_LOGGED_OUT);
            return 'sso_login.php?prompt=login';
        }
        return 'sso_login.php';
    }

    /**
     * Moet de IdP-fout opnieuw geprobeerd worden met prompt=login? Bij prompt=none zonder
     * IdP-sessie antwoordt de IdP login_required/interaction_required: dan gewoon het
     * inlogscherm van de IdP tonen in plaats van een fout.
     */
    public static function needsInteractiveLogin(string $error): bool
    {
        return in_array($error, ['login_required', 'interaction_required', 'consent_required', 'account_selection_required'], true);
    }

    /**
     * Haal de callback URL op
     *
     * Uses sso_client_base_url from config, or auto-detects from current request
     */
    public static function getCallbackUrl(): string
    {
        $baseUrl = (string) \App\Library\Settings::get('sso_client_base_url');

        // Auto-detect base URL if not configured or if it doesn't match current host
        if (empty($baseUrl) || self::shouldAutoDetectBaseUrl($baseUrl)) {
            $protocol = (!empty(Request::server('HTTPS')) && Request::server('HTTPS') !== 'off') ? 'https://' : 'http://';
            $host = Request::server('HTTP_HOST', Request::server('SERVER_NAME', 'localhost'));
            $baseUrl = $protocol . $host;
        }

        $baseUrl = rtrim($baseUrl, '/');
        // ltrim: "/cma/sso_callback.php" gaf anders een dubbele slash.
        $callbackPath = ltrim((string) \App\Library\Settings::get('sso_callback_url'), '/');
        return $baseUrl . '/' . $callbackPath;
    }

    /**
     * Check if we should auto-detect base URL instead of using configured value
     * Returns true if configured URL is for a different domain (e.g., local dev vs production)
     */
    private static function shouldAutoDetectBaseUrl(string $configuredUrl): bool
    {
        $currentHost = Request::server('HTTP_HOST', Request::server('SERVER_NAME'));
        if (empty($currentHost)) {
            return false;
        }

        // Parse configured URL to get host
        $parsed = parse_url($configuredUrl);
        $configuredHost = $parsed['host'] ?? '';

        // If hosts don't match, auto-detect (e.g., config says mijn.rino.lc but we're on test-mijn.rino.nl)
        return !empty($configuredHost) && $configuredHost !== $currentHost;
    }

    /**
     * Exchange authorization code voor tokens
     *
     * @param string $code Authorization code van IDP
     * @return array|null Token response of null bij fout
     */
    public static function exchangeCodeForToken(string $code): ?array
    {
        $idpUrl = rtrim((string) \App\Library\Settings::get('sso_idp_url'), '/');
        $tokenEndpoint = ltrim((string) \App\Library\Settings::get('sso_token_endpoint'), '/');
        $tokenUrl = $idpUrl . '/' . $tokenEndpoint;

        $clientId = (string) \App\Library\Settings::get('sso_client_id');
        $clientSecret = (string) \App\Library\Settings::get('sso_client_secret');
        $redirectUri = self::getCallbackUrl();
        $grantType = (string) \App\Library\Settings::get('sso_grant_type');

        $postData = [
            'grant_type' => $grantType,
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
        ];
        // PKCE: dezelfde verifier als bij getAuthorizationUrl(); eenmalig bruikbaar.
        $codeVerifier = (string) Cookie::get(self::COOKIE_SSO_CODE_VERIFIER, '');
        Cookie::delete(self::COOKIE_SSO_CODE_VERIFIER);
        if ($codeVerifier !== '') {
            $postData['code_verifier'] = $codeVerifier;
        }

        // cURL request naar token endpoint
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $tokenUrl,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($postData),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
            ],
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            // Zonder User-Agent geeft de IdP-proxy (nginx) een 403.
            CURLOPT_USERAGENT => 'mijnRINO/1.0 (+https://mijn.rino.nl)',
        ]);

        $response = curl_exec($ch);
        if (class_exists(PerformanceLogger::class, false)) {
            PerformanceLogger::curl($ch);   // de tijd van deze aanroep in de faseregel (extern)
        }
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);

        if ($error) {
            Logger::error('SSO Token Exchange Error', ['error' => $error]);
            return null;
        }

        if ($httpCode !== 200) {
            Logger::error('SSO Token Exchange HTTP Error', ['httpCode' => $httpCode, 'response' => $response]);
            return null;
        }

        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            Logger::error('SSO Token Exchange JSON Error', ['error' => json_last_error_msg()]);
            return null;
        }

        // Check voor error in response
        if (isset($data['error'])) {
            Logger::error('SSO Token Exchange IDP Error', ['error' => $data['error'], 'description' => $data['error_description'] ?? '']);
            return null;
        }

        return $data;
    }

    /**
     * Parse en valideer ID token (JWT)
     *
     * @param string $idToken JWT id_token van IDP
     * @return array|null Decoded payload of null bij fout
     */
    public static function parseIdToken(string $idToken): ?array
    {
        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            Logger::warning('SSO: Invalid JWT format', ['expectedParts' => 3, 'actualParts' => count($parts)]);
            return null;
        }

        // Decode payload (part 1)
        $payload = self::base64UrlDecode($parts[1]);
        if ($payload === false) {
            Logger::warning('SSO: Failed to decode JWT payload');
            return null;
        }

        $data = json_decode($payload, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            Logger::warning('SSO: Invalid JWT payload JSON', ['error' => json_last_error_msg()]);
            return null;
        }

        // Valideer nonce
        $storedNonce = Cookie::get(self::COOKIE_SSO_NONCE, '');
        Cookie::delete(self::COOKIE_SSO_NONCE);

        if (!empty($storedNonce) && isset($data['nonce'])) {
            if (!hash_equals($storedNonce, $data['nonce'])) {
                Logger::warning('SSO: Nonce mismatch');
                return null;
            }
        }

        // Valideer expiration
        if (isset($data['exp']) && $data['exp'] < time()) {
            Logger::warning('SSO: Token expired', ['exp' => $data['exp'], 'now' => time()]);
            return null;
        }

        return $data;
    }

    /**
     * Base64 URL decode (JWT variant)
     */
    private static function base64UrlDecode(string $input): string|false
    {
        $remainder = strlen($input) % 4;
        if ($remainder) {
            $input .= str_repeat('=', 4 - $remainder);
        }
        return base64_decode(strtr($input, '-_', '+/'));
    }

    /**
     * Zoek CMA user op email adres
     *
     * @param string $email Email adres uit SSO token (sub claim)
     * @return array|null User data of null indien niet gevonden
     */
    public static function findCmaUserByEmail(string $email): ?array
    {
        if (empty($email)) {
            return null;
        }

        $conn = Database::getConnection('users');
        if ($conn === null) {
            Logger::error('SSO: Cannot connect to users database');
            return null;
        }

        // Zoek op email (primair) of login (fallback)
        $emailSafe = SQL::postString(strtolower($email));
        $sql = "SELECT ID, userLogin, userFullName, userPassword, userEMail, userSkipNotifyOwnRecords, userIPAddresses, userLevel, prefTheme, prefMenuStyle, prefPopupStyle, userGUID, prefSqlLogging, prefDebugMode, prefDebugOverlay, SkipTips FROM tblUsers WHERE (LCASE(userEMail) = $emailSafe OR LCASE(userLogin) = $emailSafe)";

        $rs = Database::openRS($sql, $conn, adOpenForwardOnly);
        if ($rs === null || $rs->EOF) {
            return null;
        }

        return [
            'id' => $rs->fields['ID'],
            'login' => $rs->fields['userLogin'],
            'fullName' => $rs->fields['userFullName'],
            'email' => $rs->fields['userEMail'],
            'guid' => $rs->fields['userGUID'] ?? '',
            'level' => $rs->fields['userLevel'] ?? ($rs->fields['userAdministrator'] ? 1 : 0),
            'isAdmin' => !empty($rs->fields['userAdministrator']),
            'skipNotify' => !empty($rs->fields['userSkipNotifyOwnRecords']),
        ];
    }

    /**
     * De identiteiten uit het ID-token waarop een CMA-gebruiker gezocht wordt, in volgorde:
     * sub, email, preferred_username, upn. Uniek en niet leeg. sub is niet bij elke IdP een
     * e-mailadres; dan vindt de e-mail-claim de gebruiker alsnog.
     *
     * @return string[]
     */
    public static function identityCandidates(array $tokenData): array
    {
        $result = [];
        foreach (['sub', 'email', 'preferred_username', 'upn'] as $claim) {
            $value = trim((string) (is_scalar($tokenData[$claim] ?? null) ? $tokenData[$claim] : ''));
            if ($value !== '' && !in_array(strtolower($value), array_map('strtolower', $result), true)) {
                $result[] = $value;
            }
        }
        return $result;
    }

    /**
     * Melding als er bij geen van de identiteiten een CMA-gebruiker hoort: welk account de
     * IdP doorgaf en wat er moet gebeuren. Regels gescheiden door "\n" (login.php toont ze
     * als losse regels).
     *
     * @param string[] $candidates uit identityCandidates()
     */
    public static function accountNotFoundMessage(array $candidates): string
    {
        $provider = self::getProviderName();
        $provider = $provider !== '' ? $provider : 'de identity provider';
        $email = '';
        foreach ($candidates as $candidate) {
            if (strpos($candidate, '@') !== false) {
                $email = $candidate;
                break;
            }
        }

        if ($candidates === []) {
            return 'Inloggen via ' . $provider . ' is gelukt, maar ' . $provider . ' gaf geen account door (geen sub of e-mail in het token).' . "\n"
                . 'Oplossing: laat ' . $provider . ' het e-mailadres meesturen in de claim sub of email.';
        }

        $shown = implode(' / ', $candidates);
        $lines = [
            'Je bent bij ' . $provider . ' ingelogd als ' . $shown . ', maar in het CMA bestaat geen gebruiker met dat e-mailadres of die loginnaam.',
        ];
        if ($email !== '') {
            $lines[] = 'Oplossing: laat een CMA-beheerder bij Gebruikers het e-mailadres van jouw gebruiker op ' . $email
                . ' zetten, of een nieuwe gebruiker met dat e-mailadres aanmaken. Probeer daarna opnieuw in te loggen.';
        } else {
            $lines[] = 'Let op: ' . $provider . ' stuurde geen e-mailadres mee, alleen ' . $shown . '. Het CMA zoekt gebruikers op e-mailadres of loginnaam.';
            $lines[] = 'Oplossing: laat ' . $provider . ' het e-mailadres meesturen (claim sub of email), of laat een CMA-beheerder bij Gebruikers de loginnaam van jouw gebruiker op ' . $candidates[0] . ' zetten.';
        }
        return implode("\n", $lines);
    }

    /**
     * Haal de naam van de SSO provider op voor weergave
     */
    public static function getProviderName(): string
    {
        return (string) \App\Library\Settings::get('sso_provider_name');
    }

    /**
     * Verwijder alle SSO gerelateerde cookies
     */
    public static function clearSsoCookies(): void
    {
        Cookie::delete(self::COOKIE_SSO_STATE);
        Cookie::delete(self::COOKIE_SSO_NONCE);
        Cookie::delete(self::COOKIE_SSO_RETURN_URL);
    }
}
