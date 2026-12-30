<?php

declare(strict_types=1);

namespace Cma;

use App\Library\Arr;
use App\Library\Cache;
use App\Library\Cookie;

/**
 * CMA Security Helper
 *
 * Provides user authentication and permission checking functionality.
 */
class SecurityHelper
{
    // Security type constants
    public const TYPE_MENU = 10;
    public const TYPE_REPORT = 20;
    public const TYPE_FORM = 30;

    // Access level constants
    public const ACCESS_NONE = 0;
    public const ACCESS_READ = 10;
    public const ACCESS_CHANGE_OWN_DATA = 20;
    public const ACCESS_FULL = 30;
    public const ACCESS_FULL_BEHEER = 40;

    // Array index constants for group rights query result
    private const ARR_OBJECTID = 0;
    private const ARR_ACCESSTYPE = 1;
    /** Column index of tblGroups.isBeheer in the rights array (after the five buttons). */
    private const ARR_ISBEHEER = 7;
    /** Group 0 "Iedereen": its rights apply to every logged-in user, without membership rows. */
    public const GROUP_EVERYONE = 0;

    // Cookie constants
    public const COOKIE_USERID = 'CMAU';
    public const COOKIE_USERGUID = 'CMAG';  // Must match userGUID in database for validation
    public const COOKIE_ORIGINAL_USERID = 'CMAU_ORIGINAL';  // "Inloggen als": de beheerder erachter
    /** @deprecated No longer used - userLevel is fetched from database */
    public const COOKIE_ADMIN = 'CMAADM';
    /** @deprecated No longer used - userLevel is fetched from database */
    public const COOKIE_LEVEL = 'CMALEVEL';
    /** @deprecated No longer used - username is fetched from database */
    public const COOKIE_USERNAME = 'CMAUNAME';
    public const COOKIE_SKIP_NOT = 'CMASK_NOT';
    public const COOKIE_LAST_LOGIN = 'CMAlast_login_name';
    /** Deze sessie is via de SSO begonnen (startSession): dan is er geen wachtwoord om te wijzigen, zie SsoService::loggedInViaSso(). */
    public const COOKIE_VIA_SSO = 'cma_via_sso';

    // User level constants
    public const LEVEL_USER = 0;
    public const LEVEL_ADMIN = 1;
    public const LEVEL_DEVELOPER = 2;

    // Static cache for indexed rights lookups (optimization)
    private static array $groupRightsIndex = [];

    // Static cache for menu item lookups by form name
    private static array $menuItemCache = [];

    // Cached validation result for current request
    private static ?bool $isValidatedCache = null;

    /**
     * Controleer of de huidige gebruiker is ingelogd.
     *
     * Een sessie bestaat uit TWEE cookies: CMAU (tblUsers.ID) en CMAG (tblUsers.userGUID, gezet
     * door login.php / sso_callback.php). Tot v1.52.26 telde alleen CMAU: wie zelf een cookie
     * CMAU=1 zette was ingelogd als gebruiker 1 - ook met een verkeerde CMAG, want een
     * ontbrekende CMAG werd zelfs automatisch aangevuld. Nu moet CMAG overeenkomen met de
     * userGUID in de database (zie guidKlopt()).
     */
    public static function isLoggedIn(): bool
    {
        // Use cached result if available
        if (self::$isValidatedCache !== null) {
            return self::$isValidatedCache;
        }

        $userId = Cookie::get(self::COOKIE_USERID, '');

        // Must have userID cookie
        if ($userId === '' || !ctype_digit((string)$userId)) {
            self::$isValidatedCache = false;
            return false;
        }

        // Validate user exists in database
        $userData = self::getCurrentUserData();
        if ($userData === null) {
            error_log("[SecurityHelper::isLoggedIn] getCurrentUserData returned null for CMAU=$userId");
            self::$isValidatedCache = false;
            return false;
        }

        // De GUID-cookie moet bij deze gebruiker horen.
        $dbGuid = self::getUserGuidOfNull((int)$userId);
        $cookieGuid = (string)Cookie::get(self::COOKIE_USERGUID, '');
        $guidKlopt = self::guidKlopt($cookieGuid, $dbGuid);
        if (!$guidKlopt && self::guidKloptMetVerseLezing($cookieGuid, $dbGuid, static fn() => self::getUserGuidVers((int)$userId))) {
            // De gedeelde (persistente) verbinding zag de GUID nog niet die een ander proces net schreef: een verse lezing klopt wel.
            error_log("[SecurityHelper::isLoggedIn] CMAG klopt bij een verse lezing maar niet bij de gedeelde verbinding (verouderde lezing, hersteld) CMAU=$userId");
            $guidKlopt = true;
        }
        if (!$guidKlopt) {
            error_log("[SecurityHelper::isLoggedIn] CMAG past niet bij CMAU=$userId - geen sessie (" . self::guidAfwijzing((string)Cookie::get(self::COOKIE_USERGUID, ''), $dbGuid) . ')');
            self::$isValidatedCache = false;
            return false;
        }
        if ($dbGuid === null) {
            error_log('[SecurityHelper::isLoggedIn] tblUsers heeft geen kolom userGUID: sessie alleen op CMAU (onveilig; draai de migraties)');
        }

        self::$isValidatedCache = true;
        return true;
    }

    /**
     * Hoort deze CMAG-cookie bij de gebruiker? Zuivere beslissing, los te testen.
     *
     * - $dbGuid null  = de kolom userGUID bestaat niet (oude, gekopieerde gebruikersdatabase,
     *   migraties nog niet gedraaid). Dan valt er niets te vergelijken en blijft het oude
     *   gedrag, anders kan daar niemand meer inloggen (login.php kan de GUID dan niet opslaan).
     * - $dbGuid ''    = de kolom bestaat maar is leeg voor deze gebruiker: geen sessie. Bij de
     *   volgende gewone login schrijft login.php een GUID.
     * - anders        = de cookie moet gelijk zijn (zonder accolades, hoofdletterongevoelig).
     */
    /**
     * Klopt de cookie, eventueel na één verse lezing? Een persistente Access-verbinding houdt tot een paar seconden een oude waarde vast: een
     * gebruiker die net inlogt (of van wie de GUID net is geschreven) werd dan door een ander proces afgewezen en kreeg weer de login. Pas als de
     * gedeelde lezing NIET klopt, de cookie niet leeg is, en een verse lezing (nieuwe verbinding) iets anders geeft, telt de verse waarde.
     * De gewone route (de cookie klopt) kost niets extra.
     *
     * @param callable():(?string) $verseLezer geeft de GUID uit de database via een nieuwe verbinding, of null als dat niet lukt
     */
    public static function guidKloptMetVerseLezing(string $cookieGuid, ?string $dbGuid, callable $verseLezer): bool
    {
        if (self::guidKlopt($cookieGuid, $dbGuid)) {
            return true;
        }
        if (trim(trim($cookieGuid), '{}') === '') {
            return false;   // geen cookie: een verse lezing verandert daar niets aan
        }
        $vers = $verseLezer();
        if ($vers === null || $vers === $dbGuid) {
            return false;   // niets nieuws gelezen: het blijft een afwijzing
        }
        return self::guidKlopt($cookieGuid, $vers);
    }

    /** De GUID van een gebruiker via een NIEUWE, niet-persistente verbinding (ziet dus ook een schrijfactie van enkele seconden geleden); null bij een fout. */
    private static function getUserGuidVers(int $userId): ?string
    {
        try {
            $conn = \App\Library\Database::newConnection('users');
            $stmt = $conn->query('SELECT userGUID FROM tblUsers WHERE ID = ' . $userId);
            $rij = $stmt ? $stmt->fetch(\PDO::FETCH_NUM) : false;
            return $rij === false ? '' : (string) $rij[0];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Waarom een CMAG wordt afgewezen, voor het log: de cookie is leeg, de database heeft geen GUID, of de twee verschillen. Bij een verschil
     * staat een korte afdruk (6 tekens van de sha1, nooit de GUID zelf) van beide erbij: wisselt de afdruk van de database in de tijd, dan
     * schrijft iets de GUID om (SSO-login, inlogcode, "Inloggen als" met een lege GUID); blijft hij gelijk, dan is het de cookie die oud is.
     */
    public static function guidAfwijzing(string $cookieGuid, ?string $dbGuid): string
    {
        $kaal = static fn(string $g): string => strtoupper(trim(trim($g), '{}'));
        $afdruk = static fn(string $g): string => substr(sha1($kaal($g)), 0, 6);
        if ($kaal($cookieGuid) === '') {
            return 'cookie leeg, db=' . ($dbGuid === null || $kaal($dbGuid) === '' ? 'leeg' : $afdruk($dbGuid));
        }
        if ($dbGuid === null || $kaal($dbGuid) === '') {
            return 'db leeg, cookie=' . $afdruk($cookieGuid);
        }
        return 'cookie=' . $afdruk($cookieGuid) . ' db=' . $afdruk($dbGuid);
    }

    public static function guidKlopt(string $cookieGuid, ?string $dbGuid): bool
    {
        if ($dbGuid === null) {
            return true;
        }
        $kaal = static fn(string $g): string => strtoupper(trim(trim($g), '{}'));
        $db = $kaal($dbGuid);
        return $db !== '' && hash_equals($db, $kaal($cookieGuid));
    }

    /**
     * userGUID van de gebruiker; '' als die leeg is, null als de kolom niet bestaat.
     */
    private static function getUserGuidOfNull(int $userId): ?string
    {
        try {
            $conn = \App\Library\Database::getConnection('users');
            if (!($conn instanceof \PDO)) {
                return '';
            }
            if (self::tblUsersKolommen($conn, ['userGUID']) === []) {
                return null;
            }
        } catch (\Throwable $e) {
            return '';
        }
        return self::getUserGuid($userId);
    }

    /**
     * Get userGUID from database for a given user ID
     */
    private static function getUserGuid(int $userId): string
    {
        try {
            $conn = \App\Library\Database::getConnection('users');
            if ($conn === null) return '';
            $rs = \App\Library\Database::openRS(
                "SELECT userGUID FROM tblUsers WHERE ID = $userId",
                $conn, 0
            );
            if ($rs && !$rs->EOF) {
                return (string)($rs->fields['userGUID'] ?? '');
            }
        } catch (\Exception $e) {
            // userGUID column may not exist yet - non-fatal
        }
        return '';
    }

    /**
     * Controleer of de huidige gebruiker een administrator is (of hoger)
     * Developers worden ook als administrators beschouwd
     */
    public static function isAdmin(): bool
    {
        if (!self::isLoggedIn()) {
            return false;
        }
        return self::getUserLevel() >= self::LEVEL_ADMIN;
    }

    /**
     * Check if current user is a developer
     */
    public static function isDeveloper(): bool
    {
        if (!self::isLoggedIn()) {
            return false;
        }
        return self::getUserLevel() >= self::LEVEL_DEVELOPER;
    }

    /**
     * Check if debug mode is enabled for current user
     * Debug mode is only available to admins/developers who have enabled it in preferences
     */
    public static function isDebugMode(): bool
    {
        // Must be admin or developer
        if (!self::isAdmin() && !self::isDeveloper()) {
            return false;
        }
        // Check preference cookie
        return Cookie::get('cma_debug_mode', 'N') === 'J';
    }

    // Static cache for user data to avoid repeated database queries
    private static ?array $currentUserCache = null;

    /** Kolomnamen van tblUsers zoals de database ze echt heeft (één probe per request). */
    private static ?array $tblUsersKolommenCache = null;

    /**
     * Welke van de gewenste kolommen tblUsers echt heeft.
     *
     * Een gebruikersdatabase die uit een andere omgeving is gekopieerd mist
     * kolommen die hier pas door een migratie zijn toegevoegd — en die migraties
     * draaien pas ná het inloggen. Access meldt een onbekende kolom als "te weinig
     * parameters", dus één ontbrekende kolom sloot iedereen buiten. Daarom vragen
     * login en sessiecontrole alleen de kolommen op die er zijn; wat ontbreekt
     * leest de aanroeper als leeg (?? '').
     *
     * Kan de tabel niet worden gelezen, dan komt de gewenste lijst ongewijzigd
     * terug: de query zelf meldt dan wat er mis is.
     *
     * @param string[] $gewenst
     * @return string[]
     */
    public static function tblUsersKolommen(\PDO $conn, array $gewenst): array
    {
        $bestaand = self::tblUsersBestaandeKolommen($conn);
        if ($bestaand === null) {
            return $gewenst;
        }
        return self::kiesBestaandeKolommen($bestaand, $gewenst);
    }

    /**
     * Zuivere selectie: de gewenste kolommen die in de bestaande lijst voorkomen,
     * hoofdletterongevoelig (Access geeft de namen terug zoals ze zijn aangemaakt).
     *
     * @param string[] $bestaand
     * @param string[] $gewenst
     * @return string[]
     */
    public static function kiesBestaandeKolommen(array $bestaand, array $gewenst): array
    {
        $index = [];
        foreach ($bestaand as $kolom) {
            $index[strtolower((string)$kolom)] = true;
        }
        return array_values(array_filter($gewenst, static fn($k) => isset($index[strtolower($k)])));
    }

    /**
     * De kolomnamen van tblUsers, of null als de tabel niet te lezen is.
     * Een lege resultaatset (WHERE 1=0) volstaat: de kolommeta komt ook zonder rijen.
     *
     * @return string[]|null
     */
    public static function tblUsersBestaandeKolommen(\PDO $conn): ?array
    {
        if (self::$tblUsersKolommenCache !== null) {
            return self::$tblUsersKolommenCache;
        }
        try {
            $stmt = $conn->query(\App\Library\SQL::processSQL($conn, 'SELECT TOP 1 * FROM tblUsers WHERE 1=0'));
            if ($stmt === false) {
                return null;
            }
            $kolommen = [];
            for ($i = 0, $n = $stmt->columnCount(); $i < $n; $i++) {
                $meta = $stmt->getColumnMeta($i);
                if (!empty($meta['name'])) {
                    $kolommen[] = (string)$meta['name'];
                }
            }
            if ($kolommen === []) {
                return null;
            }
            self::$tblUsersKolommenCache = $kolommen;
            return $kolommen;
        } catch (\Throwable $e) {
            // null means "schema unknown" to the callers; a connection error
            // must not read as that without a trace.
            \App\Library\ErrorHandler::report($e, 'Kolommen van tblUsers niet gelezen');
            return null;
        }
    }

    /**
     * Get the current user's level (0=User, 1=Admin, 2=Developer)
     * Fetches from database to avoid trusting cookies for security
     */
    public static function getUserLevel(): int
    {
        $userData = self::getCurrentUserData();
        // Use userLevel if available, otherwise fall back to userAdministrator (legacy)
        if (isset($userData['userLevel']) && $userData['userLevel'] !== null) {
            return (int)$userData['userLevel'];
        }
        // Legacy: userAdministrator=true maps to LEVEL_ADMIN
        if (!empty($userData['userAdministrator'])) {
            return self::LEVEL_ADMIN;
        }
        return self::LEVEL_USER;
    }

    /**
     * Get current user data from database (cached for the request)
     * @return array|null User data or null if not found
     */
    public static function getCurrentUserData(): ?array
    {
        if (self::$currentUserCache !== null) {
            return self::$currentUserCache;
        }

        $userId = Cookie::get(self::COOKIE_USERID, '');
        if ($userId === '') {
            // Niet in de CMA ingelogd (bv. een pagina van de site): geen fout, dus ook geen regel in het logboek.
            return null;
        }

        try {
            $conn = \App\Library\Database::getConnection('users');
            if ($conn === null) {
                error_log("[SecurityHelper::getCurrentUserData] Database connection 'users' returned null");
                return null;
            }
            $safeId = intval($userId);
            // Use direct PDO instead of RecordSet — RecordSet has field lookup issues with Access ODBC
            // Bare minimum: only the columns this method returns. The preference and
            // debug columns are added by migrations that run after login, so a users
            // database copied from another environment must not lock everyone out.
            $kolommen = self::tblUsersKolommen($conn, ['ID', 'userLogin', 'userFullName', 'userEMail', 'userSkipNotifyOwnRecords', 'userLevel']);
            $stmt = $conn->prepare("SELECT " . implode(', ', $kolommen) . " FROM tblUsers WHERE ID = ?");
            $stmt->execute([$safeId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            $userData = null;
            if ($row) {
                $dbLevel = $row['userLevel'] ?? null;
                $dbAdmin = $row['userAdministrator'] ?? null;

                // Use userLevel column if available and > 0, fall back to userAdministrator boolean
                if ($dbLevel !== null && $dbLevel !== '' && intval($dbLevel) > 0) {
                    $userLevel = intval($dbLevel);
                } else {
                    $isAdmin = $dbAdmin;
                    $userLevel = ($isAdmin === true || $isAdmin === 1 || $isAdmin === -1 || $isAdmin === '1' || $isAdmin === '-1') ? self::LEVEL_ADMIN : self::LEVEL_USER;
                }
                $userData = [
                    'ID' => $row['ID'],
                    'userLogin' => \App\Library\Database::fromOdbc((string) ($row['userLogin'] ?? '')),
                    'userFullName' => \App\Library\Database::fromOdbc((string) ($row['userFullName'] ?? '')),   // Access: Windows-1252
                    'userLevel' => $userLevel,
                    'userEmail' => $row['userEMail'] ?? '',
                    'userSkipNotifyOwnRecords' => $row['userSkipNotifyOwnRecords'] ?? 0,
                ];
            } else {
                error_log("[SecurityHelper::getCurrentUserData] No user found for ID=$safeId");
            }
            self::$currentUserCache = $userData;
            return self::$currentUserCache;
        } catch (\Throwable $e) {
            error_log("[SecurityHelper::getCurrentUserData] Error: " . get_class($e) . ": " . $e->getMessage());
            return null;
        }
    }

    /**
     * Clear the user data cache (call after logout or user switch)
     */
    public static function clearUserCache(): void
    {
        self::$currentUserCache = null;
        self::$isValidatedCache = null;
        self::$tblUsersKolommenCache = null;
    }

    /**
     * Get the current user's full name from database
     */
    public static function getCurrentUserName(): string
    {
        $userData = self::getCurrentUserData();
        return $userData['userFullName'] ?? '';
    }

    /**
     * Check if current user has skip notifications setting enabled
     */
    public static function skipNotifyOwnRecords(): bool
    {
        $userData = self::getCurrentUserData();
        $value = $userData['userSkipNotifyOwnRecords'] ?? 0;
        return $value === true || $value === 1 || $value === -1 || $value === '1' || $value === '-1';
    }

    /**
     * Get user level display name
     */
    public static function getUserLevelName(int $level): string
    {
        return match($level) {
            self::LEVEL_DEVELOPER => 'Developer',
            self::LEVEL_ADMIN => 'Administrator',
            default => 'Gebruiker',
        };
    }

    /**
     * Het ID van de ingelogde gebruiker, alleen bij een geldige sessie (isLoggedIn()); anders ''.
     * Dit is de enige plek waar code buiten deze klasse het gebruikers-ID vandaan haalt: de
     * login-cookies worden alleen hier gelezen en geschreven.
     */
    public static function getCurrentUserId(): string
    {
        return self::isLoggedIn() ? (string) Cookie::get(self::COOKIE_USERID, '') : '';
    }

    /**
     * Staat er een sessiecookie, geldig of niet? Alleen voor de inlogpagina (een verlopen cookie
     * opruimen) en foutmeldingen; voor toegang telt uitsluitend isLoggedIn().
     */
    public static function hasSessionCookie(): bool
    {
        return Cookie::get(self::COOKIE_USERID, '') !== '';
    }

    /**
     * Begin een sessie voor deze gebruiker: CMAU + CMAG. $lifetime in seconden, 0 = sessiecookie.
     * Leegt de cache, zodat isLoggedIn() in dezelfde request de nieuwe gebruiker ziet.
     * $viaSso: ingelogd via de SSO; null = ongewijzigd laten ("Inloggen als": de beheerder erachter blijft dezelfde).
     */
    public static function startSession(int $userId, string $guid, int $lifetime = 0, ?bool $viaSso = false): void
    {
        if ($viaSso === true) {
            Cookie::set(self::COOKIE_VIA_SSO, '1', $lifetime);
        } elseif ($viaSso === false) {
            Cookie::delete(self::COOKIE_VIA_SSO);
        }
        Cookie::set(self::COOKIE_USERID, (string) $userId, $lifetime);
        Cookie::set(self::COOKIE_USERGUID, $guid, $lifetime);
        self::clearUserCache();
        // Bij het inloggen één keer echt tellen welke migraties openstaan (ook schema-drift: een database die buiten de CMA om is
        // teruggezet) en het vlagbestand bijwerken; de CMA-pagina's lezen daarna alleen dat bestand (cma/bootstrap.inc).
        require_once dirname(__DIR__) . '/classes/Services/MigrationService.php';
        (new \Cma\Services\MigrationService())->syncFlag();
    }

    /**
     * Alleen voor deze request als deze gebruiker gelden, zonder cookies naar de browser te
     * sturen. Voor de endpoint-tester (testtoken, alleen O/L/T, zie bootstrap.inc).
     */
    public static function assumeSessionForRequest(int $userId, string $guid): void
    {
        $_COOKIE[self::COOKIE_USERID] = (string) $userId;
        $_COOKIE[self::COOKIE_USERGUID] = $guid;
        self::clearUserCache();
    }

    /** Beëindig de sessie: CMAU + CMAG weg, cache leeg. */
    public static function endSession(): void
    {
        Cookie::delete(self::COOKIE_USERID);
        Cookie::delete(self::COOKIE_USERGUID);
        Cookie::delete(self::COOKIE_VIA_SSO);
        self::clearUserCache();
    }

    /** "Inloggen als": het ID van de beheerder die een ander account gebruikt, of ''. */
    public static function getOriginalUserId(): string
    {
        return (string) Cookie::get(self::COOKIE_ORIGINAL_USERID, '');
    }

    /** Zet ('' = wis) de beheerder achter "Inloggen als"; sessiecookie. */
    public static function setOriginalUserId(string $userId): void
    {
        if ($userId === '') {
            Cookie::set(self::COOKIE_ORIGINAL_USERID, '', -1);
        } else {
            Cookie::set(self::COOKIE_ORIGINAL_USERID, $userId, 0);
        }
    }

    /**
     * Resolve the current user's access level for a form identified by either
     * its numeric id or its JSON form name (name wins when both are given).
     * Convenience for API endpoints that accept both identifiers; admins
     * resolve to ACCESS_FULL_BEHEER via the underlying checks.
     */
    /**
     * May a user with this access level change records of the form?
     * FULL (30+) always; "Alleen eigen records" (20) only on forms with
     * securityByUser — the lists are then limited to the user's own rows and
     * FormDataProvider checks the row's userid on save/delete.
     */
    public static function canWriteAtLevel(int $accessLevel, bool $securityByUser): bool
    {
        return $accessLevel >= self::ACCESS_FULL
            || ($securityByUser && $accessLevel === self::ACCESS_CHANGE_OWN_DATA);
    }

    public static function currentUserFormRights(int $formId, string $formName = ''): int
    {
        // No early return on a missing user id: admin status is carried by its
        // own cookie and resolves to FULL_BEHEER inside the checks below, while
        // a not-logged-in user resolves to ACCESS_NONE there anyway.
        $t0 = hrtime(true);
        $userId = (int)self::getCurrentUserId();
        $rights = $formName !== ''
            ? self::checkFormRightsByName($userId, $formName)
            : self::checkFormRights($userId, $formId);
        if (class_exists('\\Cma\\Services\\PerformanceLogger', false)) {
            \Cma\Services\PerformanceLogger::addTime('rights', (hrtime(true) - $t0) / 1e6);   // fase-timing: tijd in de rechtencontrole
        }
        return $rights;
    }

    /**
     * Get user's display name
     */
    public static function getUserName(int $userId): string
    {
        if ($userId <= 0 || !self::isLoggedIn()) {
            return '';
        }

        $sql = 'SELECT userFullName, userLogin FROM tblUsers where (ID=' . $userId . ')';
        $arrUser = Cache::retrieve('cma_access_username_' . $userId, 'users', $sql);

        if (Arr::isArray($arrUser)) {
            if (($arrUser[0][0] ?? '') !== '') {
                return $arrUser[0][0];
            }
            return $arrUser[1][0] ?? '';
        }

        return '';
    }

    /**
     * Check notification settings for a user on a form
     * Does NOT take into account the value of COOKIE_SKIP_NOT
     */
    public static function checkNotifyForUser(int $userId, int $formId): bool
    {
        $sql = 'SELECT count(*) as aantal from tblNotifications where ( fkUserID=' . $userId . ' and fkFormID=' . $formId . ' )';
        $arrNotify = Cache::retrieveFromFile('CMA_access_notify_' . $userId . '_' . $formId, 'users', $sql);
        return ($arrNotify[0][0] ?? 0) > 0;
    }

    /**
     * Get email addresses that should be notified of changes to a form
     * Returns semicolon-delimited string of email addresses
     */
    public static function getNotifyEmailsForForm(int $formId): string
    {
        $sql = 'SELECT tblUsers.userEMail, tblUsers.ID FROM tblUsers INNER JOIN tblNotifications ON tblUsers.ID = tblNotifications.fkUserID WHERE (tblNotifications.fkFormID=' . $formId . ')';
        $arrNotify = Cache::retrieveFromFile('CMA_access_notify_email_' . $formId, 'users', $sql);

        $result = '';
        if (Arr::isArray($arrNotify)) {
            for ($t = 0; $t <= (count($arrNotify) - 1); $t++) {
                // check for notifications made by the current user
                $blnSkip = false;
                if (!$blnSkip) {
                    if ($result !== '') {
                        $result .= ';';
                    }
                    $result .= $arrNotify[0][$t];
                }
            }
        }
        return $result;
    }

    /**
     * Check access rights for a specific user
     */
    public static function checkRightsForUser(int $userId, int $type, int $objectId, int $buttonId = -1, ?array &$debugInfo = null): int
    {
        $accessType = self::ACCESS_NONE;
        $typeNames = [self::TYPE_MENU => 'MENU', self::TYPE_REPORT => 'REPORT', self::TYPE_FORM => 'FORM'];

        if ($debugInfo !== null) {
            $debugInfo[] = "CheckRightsforUser: UserID=$userId, Type=" . ($typeNames[$type] ?? $type) . ", ObjectID=$objectId";
        }

        if (self::isAdmin()) {
            $accessType = self::ACCESS_FULL;
            if ($debugInfo !== null) {
                $debugInfo[] = "  => User is admin, returning FULL (30)";
            }
        } elseif (self::isLoggedIn()) {
            // Rights of the user's groups plus those of group 0 "Iedereen" (every logged-in
            // user is implicitly a member, as in the classic CMA). tblGroups.isBeheer travels
            // along: FULL through a beheer group becomes FULL_BEHEER (see below).
            $sql = self::groupRightsSql('tblGroupMembers.fkUser = ' . $userId, $type);
            $arrRights = Cache::retrieveFromFile('CMA_access_' . $userId . '_' . $type, 'users', $sql);
            $arrEveryone = Cache::retrieveFromFile('CMA_access_everyone_' . $type, 'users',
                self::groupRightsSql('tblGroups.ID = ' . self::GROUP_EVERYONE, $type, false));
            $arrRights = self::mergeRightsArrays($arrRights, $arrEveryone);
            $bBeheer = false;
            if ($debugInfo !== null) {
                $debugInfo[] = "  Group rights query returned: " . (Arr::isArray($arrRights) ? count($arrRights[0] ?? []) . " rows" : "no results");
            }

            if (Arr::isArray($arrRights)) {
                [$accessType, $bBeheer] = self::accessFromRightsRows($arrRights, $objectId, $buttonId, $debugInfo);
            }
            // Beheer functions only for someone who already has full rights, through a
            // group flagged isBeheer (classic security.inc). Main forms are checked as
            // menu items and subforms as forms, so both types qualify.
            if ($bBeheer && $accessType === self::ACCESS_FULL && ($type === self::TYPE_FORM || $type === self::TYPE_MENU)) {
                $accessType = self::ACCESS_FULL_BEHEER;
                if ($debugInfo !== null) {
                    $debugInfo[] = "  => beheer group with FULL => FULL_BEHEER (40)";
                }
            }
        } else {
            if ($debugInfo !== null) {
                $debugInfo[] = "  => Not logged in, returning NONE (0)";
            }
        }

        if ($debugInfo !== null) {
            $debugInfo[] = "  Final result: $accessType";
        }
        return $accessType;
    }

    /**
     * Toegang uit de rijen van groupRightsSql() voor één object.
     *
     * Zonder knopnummer ($buttonId -1): het hoogste secAccessType over de rijen van dat
     * object, zoals CheckRightsforUser in de klassieke security.inc.
     *
     * Met een knopnummer (1..5): VOLLEDIG als een van de groepen van de gebruiker het vinkje
     * "Knop N" (secButtonN) voor dit object heeft, anders GEEN. Besluit 16-10-2026 (mijnRINO):
     * de knoprechten moeten echt gelden. De klassieke code gaf max(toegang, secButtonN ? 30 : 0)
     * terug, waardoor iedereen met toegang tot het formulier alle knoppen zag en het vinkje
     * niets uitmaakte; dat is hier bewust verlaten. Beheerders zien alle knoppen
     * (checkFormButtonRights).
     *
     * @param array      $arrRights Kolom-georiënteerde rijen (secObjectID, AccessType, secButton1..5, isBeheer)
     * @param int|string $objectId  Menu-item- of formulier-ID
     * @param int        $buttonId  -1 = geen knop, 1..5 = secButtonN
     * @return array{0: int, 1: bool} [toegang, via een beheergroep]
     */
    public static function accessFromRightsRows(array $arrRights, $objectId, int $buttonId = -1, ?array &$debugInfo = null): array
    {
        $accessType = self::ACCESS_NONE;
        $bBeheer = false;
        $matchFound = false;
        $knopAan = false;
        for ($t = 0; $t <= (count($arrRights[0] ?? []) - 1); $t++) {
            if ($debugInfo !== null) {
                $debugInfo[] = "    Row $t: ObjectID=" . ($arrRights[self::ARR_OBJECTID][$t] ?? 'null') . ", AccessType=" . ($arrRights[self::ARR_ACCESSTYPE][$t] ?? 'null');
            }
            if (($arrRights[self::ARR_OBJECTID][$t] ?? '') == $objectId . '') {
                $matchFound = true;
                $accessType = max($accessType, (int) ($arrRights[self::ARR_ACCESSTYPE][$t] ?? 0)); // ODBC levert tekst: "30"
                $bBeheer = $bBeheer || !empty($arrRights[self::ARR_ISBEHEER][$t]);
                if ($buttonId > -1 && !empty($arrRights[self::ARR_ACCESSTYPE + $buttonId][$t])) {
                    $knopAan = true;
                }
                if ($debugInfo !== null) {
                    $debugInfo[] = "    => MATCH! AccessType now: $accessType";
                }
            }
        }
        if (!$matchFound && $debugInfo !== null) {
            $debugInfo[] = "  => No matching ObjectID found in group rights!";
        }
        if ($buttonId > -1) {
            // Een knop: alleen het vinkje telt (zie hierboven), niet de toegang tot het formulier.
            $accessType = ($matchFound && $knopAan) ? self::ACCESS_FULL : self::ACCESS_NONE;
        }
        return [$accessType, $bBeheer];
    }

    /**
     * The group-rights query behind checkRightsForUser(): per object the highest access
     * type over the selected groups, the five button flags and the isBeheer flag.
     * $where selects the groups: the user's memberships, or group 0 for "Iedereen"
     * ($withMembers=false joins tblGroups straight to tblGroupRights).
     */
    private static function groupRightsSql(string $where, int $type, bool $withMembers = true): string
    {
        $from = $withMembers
            ? '(tblGroups INNER JOIN tblGroupMembers ON tblGroups.ID = tblGroupMembers.fkGroup) INNER JOIN tblGroupRights ON tblGroups.ID = tblGroupRights.fkGroup'
            : 'tblGroups INNER JOIN tblGroupRights ON tblGroups.ID = tblGroupRights.fkGroup';
        // Aggregated so it needs no GROUP BY entry: 1 when any selected group that grants
        // the object is a beheer group (Yes/No is -1/0 in Access, hence the IIf).
        $beheer = self::groupsHaveBeheerColumn() ? 'Max(IIf(tblGroups.isBeheer, 1, 0))' : 'Max(0)';
        return 'SELECT tblGroupRights.secObjectID, Max(tblGroupRights.secAccessType) AS AccessType, '
            . 'tblGroupRights.secButton1, tblGroupRights.secButton2, tblGroupRights.secButton3, tblGroupRights.secButton4, tblGroupRights.secButton5, '
            . $beheer . ' AS isBeheer '
            . 'FROM ' . $from . ' '
            . 'WHERE (' . $where . ') AND tblGroupRights.secObjectType = ' . $type . ' '
            . 'GROUP BY tblGroupRights.secObjectID, tblGroupRights.secButton1, tblGroupRights.secButton2, tblGroupRights.secButton3, tblGroupRights.secButton4, tblGroupRights.secButton5 '
            . 'HAVING Max(tblGroupRights.secAccessType) > 0';
    }

    /** Is tblGroups.isBeheer there (migration 9.24.0)? Cached per request. */
    private static ?bool $groupsBeheerColumn = null;
    private static function groupsHaveBeheerColumn(): bool
    {
        if (self::$groupsBeheerColumn === null) {
            try {
                $conn = Database::getConnection('users');
                self::$groupsBeheerColumn = $conn !== null && Database::columnExistsPDO($conn, 'tblGroups', 'isBeheer');
            } catch (\Throwable $e) {
                self::$groupsBeheerColumn = false;
            }
        }
        return self::$groupsBeheerColumn;
    }

    /** Append the rows of a second column-major rights array to the first. */
    private static function mergeRightsArrays($a, $b)
    {
        // Cache::retrieveFromFile() geeft een ColumnMajorArray (een ArrayObject); accessFromRightsRows() en array_values() willen
        // een gewone array. Zonder dit gaf een gebruiker zonder groep (of zonder rechten voor "Iedereen") een TypeError op elke pagina.
        $gewoon = static fn($x) => $x instanceof \ArrayObject ? array_values(array_map('array_values', $x->getArrayCopy())) : $x;
        $a = $gewoon($a);
        $b = $gewoon($b);
        if (!Arr::isArray($b) || count($b[0] ?? []) === 0) {
            return $a;
        }
        if (!Arr::isArray($a) || count($a[0] ?? []) === 0) {
            return $b;
        }
        $out = [];
        $cols = max(count($a), count($b));
        for ($c = 0; $c < $cols; $c++) {
            $out[$c] = array_merge(array_values($a[$c] ?? []), array_values($b[$c] ?? []));
        }
        return $out;
    }

    /**
     * In-request cache for form rights
     * @var array<string, int>
     */
    private static array $formRightsCache = [];

    /** De tabellen waarvan een wijziging de rechten of meldingen van een gebruiker verandert. */
    private const RECHTENTABELLEN = ['tblusers', 'tblgroups', 'tblgroupmembers', 'tblgrouprights', 'tblnotifications'];

    /**
     * Na het opslaan of verwijderen van een record in $tabel: bepaalt die tabel rechten (gebruikers, groepen, leden, rechten,
     * meldingen), dan de bewaarde rechten wissen. Ze worden bewaard zonder vervaltijd (CMA_access_*, CMA_form_rights_*), dus
     * zonder dit gold een wijziging pas na het legen van de cache.
     */
    public static function rechtenGewijzigd(string $tabel): void
    {
        if (!in_array(strtolower($tabel), self::RECHTENTABELLEN, true)) {
            return;
        }
        Cache::clearPrefix('CMA_access_');
        Cache::clearPrefix('CMA_form_rights_');
        self::$groupRightsIndex = [];
        self::$formRightsCache = [];
    }

    /**
     * Check form-specific rights directly from tblGroupRights (TYPE_FORM)
     * Used for subforms that have their own rights defined
     *
     * @param int $userId User ID
     * @param int $formId Form's sourceFormId
     * @param array|null $debugInfo Debug output array (optional)
     * @return int|null Access level or null if no specific rights defined
     */
    private static function checkFormSpecificRights(int $userId, int $formId, ?array &$debugInfo = null): ?int
    {
        if (!self::isLoggedIn()) {
            return null;
        }

        // Query for form-specific rights (TYPE_FORM = 30)
        $sql = 'SELECT tblGroupRights.secObjectID, Max(tblGroupRights.secAccessType) AS AccessType ' .
            'FROM (tblGroups INNER JOIN tblGroupMembers ON tblGroups.ID = tblGroupMembers.fkGroup) ' .
            'INNER JOIN tblGroupRights ON tblGroups.ID = tblGroupRights.fkGroup ' .
            'WHERE tblGroupMembers.fkUser = ' . $userId . ' ' .
            'AND tblGroupRights.secObjectType = ' . self::TYPE_FORM . ' ' .
            'AND tblGroupRights.secObjectID = ' . $formId . ' ' .
            'GROUP BY tblGroupRights.secObjectID ' .
            'HAVING Max(tblGroupRights.secAccessType) > 0';

        $arrRights = Cache::retrieveFromFile('CMA_form_rights_' . $userId . '_' . $formId, 'users', $sql);

        if ($debugInfo !== null) {
            $debugInfo[] = "  Checking form-specific rights for formId=$formId";
        }

        if (Arr::isArray($arrRights) && !empty($arrRights[0])) {
            $accessType = (int)($arrRights[1][0] ?? 0);
            if ($debugInfo !== null) {
                $debugInfo[] = "  => Form-specific rights found: $accessType";
            }
            return $accessType;
        }

        if ($debugInfo !== null) {
            $debugInfo[] = "  => No form-specific rights found";
        }
        return null;
    }

    /**
     * Check form access rights via menu lookup
     * For subforms: checks form-specific rights first, then falls back to parent form rights
     * For main forms: checks via menu item lookup
     */
    public static function checkFormRights(int $userId, int $formId, bool $debug = false): int
    {
        // Check in-request cache first (skip if debug mode)
        $cacheKey = $userId . '_' . $formId;
        if (!$debug && isset(self::$formRightsCache[$cacheKey])) {
            return self::$formRightsCache[$cacheKey];
        }

        $accessType = self::ACCESS_NONE;
        $debugInfo = [];

        if ($debug) {
            $debugInfo[] = "CheckFormRights called with UserID=$userId, FormID=$formId";
            $debugInfo[] = "bLoggedIn=" . (self::isLoggedIn() ? 'true' : 'false');
        }

        if (self::isAdmin()) {
            $accessType = self::ACCESS_FULL_BEHEER;
            if ($debug) {
                $debugInfo[] = "User is ADMIN => FULL_BEHEER (40)";
            }
        } elseif (self::isLoggedIn()) {
            // Check if this is a subform
            $parentFormId = JsonFormLoader::getParentFormId($formId);
            $isSubform = $parentFormId !== null;

            if ($debug) {
                $debugInfo[] = "Is subform: " . ($isSubform ? "yes (parent=$parentFormId)" : "no");
            }

            if ($isSubform) {
                // For subforms: check form-specific rights first
                $formSpecificRights = $debug
                    ? self::checkFormSpecificRights($userId, $formId, $debugInfo)
                    : self::checkFormSpecificRights($userId, $formId);

                if ($formSpecificRights !== null) {
                    // Subform has its own rights defined
                    $accessType = $formSpecificRights;
                    if ($debug) {
                        $debugInfo[] = "Using subform-specific rights: $accessType";
                    }
                } else {
                    // Fall back to parent form rights
                    if ($debug) {
                        $debugInfo[] = "Falling back to parent form rights (formId=$parentFormId)";
                    }
                    $accessType = self::checkFormRights($userId, $parentFormId, $debug);
                    // Don't duplicate debug info - it's already in $GLOBALS
                }
            } else {
                // For main forms: use menu item lookup
                $formName = self::getFormNameById($formId);
                if ($debug) {
                    $debugInfo[] = "Looking up form name for formId: $formId";
                    $debugInfo[] = "Form name found: " . ($formName ?? 'none');
                }

                $menuItemId = $formName !== null ? self::getMenuItemIdForFormName($formName) : null;
                if ($debug) {
                    $debugInfo[] = "Menu item ID found: " . ($menuItemId ?? 'none');
                }

                if ($menuItemId !== null) {
                    if ($debug) {
                        $debugInfo[] = "Checking rights for menu item ID: $menuItemId";
                        $accessType = self::checkRightsForUser($userId, self::TYPE_MENU, $menuItemId, -1, $debugInfo);
                    } else {
                        $accessType = self::checkRightsForUser($userId, self::TYPE_MENU, $menuItemId);
                    }
                } else {
                    // No menu item found - form is not in menu, deny access for non-admins
                    if ($debug) {
                        $debugInfo[] = "No menu item found for form - denying access";
                    }
                    $accessType = self::ACCESS_NONE;
                }
            }
        } else {
            if ($debug) {
                $debugInfo[] = "User not logged in => NONE (0)";
            }
        }

        if ($debug) {
            $debugInfo[] = "Final access type: $accessType";
            $security_debug = $debugInfo;
        }

        // Store in request cache
        self::$formRightsCache[$cacheKey] = $accessType;

        return $accessType;
    }

    /**
     * Check form access rights by form name (for JSON forms)
     * For subforms: checks form-specific rights first, then falls back to parent form rights
     * For main forms: uses menu item lookup
     *
     * @param int $userId User ID
     * @param string $formName JSON form filename (without .json)
     * @param bool $debug Enable debug output
     * @return int Access level
     */
    /** Forms that only an administrator may use: the group rights of a user never give access to them. */
    public const ADMIN_ONLY_FORMS = ['modulesettings'];

    /** Is this a form only an administrator may open (ADMIN_ONLY_FORMS)? Case does not matter. */
    public static function isAdminOnlyForm(string $formName): bool
    {
        return in_array(strtolower(trim($formName)), self::ADMIN_ONLY_FORMS, true);
    }

    public static function checkFormRightsByName(int $userId, string $formName, bool $debug = false): int
    {
        // Check in-request cache first (skip if debug mode)
        $cacheKey = $userId . '_name_' . $formName;
        if (!$debug && isset(self::$formRightsCache[$cacheKey])) {
            return self::$formRightsCache[$cacheKey];
        }

        $accessType = self::ACCESS_NONE;
        $debugInfo = [];

        if ($debug) {
            $debugInfo[] = "CheckFormRightsByName called with UserID=$userId, FormName=$formName";
            $debugInfo[] = "bLoggedIn=" . (self::isLoggedIn() ? 'true' : 'false');
        }

        if (self::isAdmin()) {
            $accessType = self::ACCESS_FULL_BEHEER;
            if ($debug) {
                $debugInfo[] = "User is ADMIN => FULL_BEHEER (40)";
            }
        } elseif (self::isAdminOnlyForm($formName)) {
            // Forms only an administrator may open: group rights do not apply, whatever they say
            $accessType = self::ACCESS_NONE;
            if ($debug) {
                $debugInfo[] = "Form is admin-only and the user is not an admin => NONE (0)";
            }
        } elseif (self::isLoggedIn()) {
            // Get form ID and check if this is a subform
            $formId = JsonFormLoader::getFormIdByName($formName);
            $parentFormId = $formId !== null ? JsonFormLoader::getParentFormId($formId) : null;
            $isSubform = $parentFormId !== null;

            if ($debug) {
                $debugInfo[] = "FormId: " . ($formId ?? 'none') . ", Is subform: " . ($isSubform ? "yes (parent=$parentFormId)" : "no");
            }

            if ($isSubform && $formId !== null) {
                // For subforms: check form-specific rights first
                $formSpecificRights = $debug
                    ? self::checkFormSpecificRights($userId, $formId, $debugInfo)
                    : self::checkFormSpecificRights($userId, $formId);

                if ($formSpecificRights !== null) {
                    // Subform has its own rights defined
                    $accessType = $formSpecificRights;
                    if ($debug) {
                        $debugInfo[] = "Using subform-specific rights: $accessType";
                    }
                } else {
                    // Fall back to parent form rights
                    if ($debug) {
                        $debugInfo[] = "Falling back to parent form rights (formId=$parentFormId)";
                    }
                    $accessType = self::checkFormRights($userId, $parentFormId, $debug);
                }
            } else {
                // For main forms: use menu item lookup
                $menuItemId = self::getMenuItemIdForFormName($formName);
                if ($debug) {
                    $debugInfo[] = "Menu item ID found: " . ($menuItemId ?? 'none');
                }

                if ($menuItemId !== null) {
                    if ($debug) {
                        $debugInfo[] = "Checking rights for menu item ID: $menuItemId";
                        $accessType = self::checkRightsForUser($userId, self::TYPE_MENU, $menuItemId, -1, $debugInfo);
                    } else {
                        $accessType = self::checkRightsForUser($userId, self::TYPE_MENU, $menuItemId);
                    }
                } else {
                    // No menu item found - form is not in menu, deny access for non-admins
                    if ($debug) {
                        $debugInfo[] = "No menu item found for form - denying access";
                    }
                    $accessType = self::ACCESS_NONE;
                }
            }
        } else {
            if ($debug) {
                $debugInfo[] = "User not logged in => NONE (0)";
            }
        }

        if ($debug) {
            $debugInfo[] = "Final access type: $accessType";
            $security_debug = $debugInfo;
        }

        // Store in request cache
        self::$formRightsCache[$cacheKey] = $accessType;

        return $accessType;
    }

    /**
     * Rechten voor extra knop $buttonId (1..5) van een formulier, zoals
     * CheckFormButtonRights in de klassieke security.inc: beheerder = VOLLEDIG; een
     * hoofdformulier via zijn menu-item, een subformulier via zijn eigen formulierrechten
     * (TYPE_FORM), beide door checkRightsForUser() met het knopnummer erbij (zie
     * accessFromRightsRows(): de knop staat er alleen met het vinkje "Knop N"). Een subformulier
     * zonder eigen rechten volgt het hoofdformulier, net als checkFormRights() hier doet
     * voor de toegang tot het formulier zelf; zo hangen formulier en knop aan dezelfde regel.
     * Een knop is zichtbaar bij een resultaat > 0.
     */
    public static function checkFormButtonRights(int $userId, int $formId, int $buttonId): int
    {
        $accessType = self::ACCESS_NONE;

        if (self::isAdmin()) {
            $accessType = self::ACCESS_FULL;
        } elseif (self::isLoggedIn()) {
            $parentFormId = JsonFormLoader::getParentFormId($formId);

            if ($parentFormId !== null) {
                // Subformulier: eigen rechten, anders die van het hoofdformulier
                $accessType = self::checkFormSpecificRights($userId, $formId) !== null
                    ? self::checkRightsForUser($userId, self::TYPE_FORM, $formId, $buttonId)
                    : self::checkFormButtonRights($userId, $parentFormId, $buttonId);
            } else {
                // Hoofdformulier: via het menu-item
                $menuItemId = self::getMenuItemIdForForm($formId);
                if ($menuItemId !== null) {
                    $accessType = self::checkRightsForUser($userId, self::TYPE_MENU, $menuItemId, $buttonId);
                }
            }
        }

        return $accessType;
    }

    /** Bitmasker voor alle vijf extra knoppen: bit N-1 = knop N. */
    public const EXTRA_BUTTONS_ALL = 31;

    /**
     * Welke extra knoppen (slots 1..5) de huidige gebruiker op dit JSON-formulier ziet,
     * als bitmasker (bit N-1 = knop N). Beheerder: alle; niet ingelogd of een formulier
     * zonder sourceFormId: geen (zo'n formulier krijgt een gewone gebruiker ook niet te zien,
     * zie MenuService::getFormAccessLevel()). Het masker hoort in de cachesleutel van het
     * formuliersjabloon (FormTemplate::getForJsonForm()).
     */
    public static function currentUserExtraButtonMask(string $formName): int
    {
        if (self::isAdmin()) {
            return self::EXTRA_BUTTONS_ALL;
        }
        if (!self::isLoggedIn()) {
            return 0;
        }
        $formId = JsonFormLoader::getFormIdByName($formName);
        $userId = (int)self::getCurrentUserId();
        if ($formId === null || $userId <= 0) {
            return 0;
        }
        return self::extraButtonMask(fn (int $slot): int => self::checkFormButtonRights($userId, $formId, $slot));
    }

    /**
     * Bitmasker uit een rechtenfunctie per knopnummer: knop N telt mee als
     * $rightsForSlot(N) > 0 (de ASP-toolbar: "if CheckFormButtonRights(...) then").
     *
     * @param callable(int): int $rightsForSlot
     */
    public static function extraButtonMask(callable $rightsForSlot): int
    {
        $mask = 0;
        for ($slot = 1; $slot <= 5; $slot++) {
            if ((int)$rightsForSlot($slot) > 0) {
                $mask |= 1 << ($slot - 1);
            }
        }
        return $mask;
    }

    /**
     * Get form name from form ID using JSON definitions
     *
     * @param int $formId Database form ID (sourceFormId in JSON)
     * @return string|null Form name or null if not found
     */
    private static function getFormNameById(int $formId): ?string
    {
        return JsonFormLoader::formNaamPerBronId()[$formId] ?? null;
    }

    /**
     * Get menu item ID for a form name
     * Uses JSON config (menu.json) via MenuService
     *
     * @param string $formName JSON form filename (without .json)
     * @return int|null Menu item ID or null if not found
     */
    private static function getMenuItemIdForFormName(string $formName): ?int
    {
        // Check cache first
        if (isset(self::$menuItemCache[$formName])) {
            return self::$menuItemCache[$formName];
        }

        // Use MenuService to find menu item
        $menuItemId = Services\MenuService::getMenuItemIdForForm($formName);
        self::$menuItemCache[$formName] = $menuItemId;
        return $menuItemId;
    }

    /**
     * Get menu item ID for a form by its database ID
     * Maps formId -> formName -> menuItemId
     *
     * @param int $formId Database form ID
     * @return int|null Menu item ID or null if not found
     */
    private static function getMenuItemIdForForm(int $formId): ?int
    {
        $formName = self::getFormNameById($formId);
        if ($formName === null) {
            return null;
        }
        return self::getMenuItemIdForFormName($formName);
    }

    /**
     * Check access rights for the current user
     */
    public static function checkRights(int $type, int $value): int
    {
        if (self::isAdmin()) {
            return self::ACCESS_FULL;
        }
        if (self::isLoggedIn()) {
            return self::checkRightsForUser((int) self::getCurrentUserId(), $type, $value, -1);
        }
        return self::ACCESS_NONE;
    }

    /**
     * Check if an IP address matches a pattern (exact match or CIDR notation)
     *
     * @param string $ipAddress The IP address to check (e.g., "192.168.1.4")
     * @param string $pattern The pattern to match against (e.g., "192.168.1.4" or "192.168.1.0/24")
     * @return bool True if the IP matches the pattern
     */
    public static function ipMatchesPattern(string $ipAddress, string $pattern): bool
    {
        $ipAddress = trim($ipAddress);
        $pattern = trim($pattern);

        if ($ipAddress === '' || $pattern === '') {
            return false;
        }

        // Check if pattern contains CIDR notation
        if (strpos($pattern, '/') !== false) {
            return self::ipInCidrRange($ipAddress, $pattern);
        }

        // Exact match comparison
        return $ipAddress === $pattern;
    }

    /**
     * Check if an IP address is within a CIDR range
     *
     * @param string $ipAddress The IP address to check
     * @param string $cidr The CIDR notation (e.g., "192.168.1.0/24")
     * @return bool True if the IP is within the range
     */
    private static function ipInCidrRange(string $ipAddress, string $cidr): bool
    {
        $parts = explode('/', $cidr);
        if (count($parts) !== 2) {
            return false;
        }

        $networkIp = $parts[0];
        $prefix = (int)$parts[1];

        // Validate prefix length
        if ($prefix < 0 || $prefix > 32) {
            return false;
        }

        // Convert to long integers
        $ipLong = ip2long($ipAddress);
        $networkLong = ip2long($networkIp);

        // Check for invalid IP addresses
        if ($ipLong === false || $networkLong === false) {
            return false;
        }

        // Calculate the subnet mask
        // For /24: -1 << (32-24) = -1 << 8 = 0xFFFFFF00
        $mask = -1 << (32 - $prefix);

        // Check if the IP is in the range
        // Both IP and network must have same bits when masked
        return ($ipLong & $mask) === ($networkLong & $mask);
    }

    /**
     * Check if an IP address matches any pattern in a list
     *
     * @param string $ipAddress The IP address to check
     * @param array $patterns Array of patterns (exact IPs or CIDR notation)
     * @return bool True if the IP matches any pattern
     */
    public static function ipMatchesAnyPattern(string $ipAddress, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (self::ipMatchesPattern($ipAddress, $pattern)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check access rights for a specific group
     */
    public static function checkGroupRights(int $groupId, int $type, int $objectId, int $buttonId): int
    {
        $accessType = self::ACCESS_NONE;
        if ($groupId < 0) {
            return $accessType;
        }

        $cacheKey = 'CMA_access_group_' . $groupId . '_' . $type;

        // Check if we have an indexed version already
        if (!isset(self::$groupRightsIndex[$cacheKey])) {
            $sql = 'SELECT tblGroupRights.secObjectID, tblGroupRights.secAccessType, tblGroupRights.secButton1, tblGroupRights.secButton2, tblGroupRights.secButton3, tblGroupRights.secButton4, tblGroupRights.secButton5  FROM tblGroups INNER JOIN tblGroupRights ON tblGroups.ID = tblGroupRights.fkGroup GROUP BY tblGroups.ID, tblGroupRights.secObjectType, tblGroupRights.secObjectID, tblGroupRights.secAccessType, tblGroupRights.secButton1, tblGroupRights.secButton2, tblGroupRights.secButton3, tblGroupRights.secButton4, tblGroupRights.secButton5 HAVING ( (tblGroups.ID=' . $groupId . ') AND (tblGroupRights.secObjectType=' . $type . ') AND (tblGroupRights.secAccessType>0))';
            $arrRights = Cache::retrieve($cacheKey, 'users', $sql);

            // Build indexed lookup for O(1) access
            self::$groupRightsIndex[$cacheKey] = [];
            if (Arr::isArray($arrRights)) {
                for ($t = 0; $t <= (count($arrRights) - 1); $t++) {
                    $objId = $arrRights[self::ARR_OBJECTID][$t];
                    self::$groupRightsIndex[$cacheKey][$objId] = [
                        'accessType' => (int) $arrRights[self::ARR_ACCESSTYPE][$t], // ODBC levert tekst
                        'button1' => $arrRights[self::ARR_ACCESSTYPE + 1][$t] ?? 0,
                        'button2' => $arrRights[self::ARR_ACCESSTYPE + 2][$t] ?? 0,
                        'button3' => $arrRights[self::ARR_ACCESSTYPE + 3][$t] ?? 0,
                        'button4' => $arrRights[self::ARR_ACCESSTYPE + 4][$t] ?? 0,
                        'button5' => $arrRights[self::ARR_ACCESSTYPE + 5][$t] ?? 0,
                    ];
                }
            }
        }

        // O(1) lookup by objectID
        if (isset(self::$groupRightsIndex[$cacheKey][$objectId])) {
            $rights = self::$groupRightsIndex[$cacheKey][$objectId];
            $accessType = $rights['accessType'];
            if ($buttonId > 0 && $buttonId <= 5) {
                $accessType = ($rights['button' . $buttonId] != 0 ? self::ACCESS_FULL : self::ACCESS_NONE);
            }
        }

        return $accessType;
    }
}
