<?php

declare(strict_types=1);

namespace App\Library;

/**
 * The site-wide settings registry: one entry per setting, read by platform
 * code (Database, Cache, HttpClient, Email, ErrorHandler) and by the admin
 * screen (Cma\Services\SystemSettings validates and writes; the page in
 * cma/tools/tools_settings.php, the docs table and the browser injection are
 * all rendered from this array). A setting that exists here is the only
 * source for its value; the literal it replaced is gone from the code.
 *
 * Per entry:
 *   env         the .env variable
 *   type        bool   — written as true/false
 *               flag   — written as 1/0 (readers compare against the string '1')
 *               int    — bounded by min/max; 'optional' allows an empty value
 *               float  — idem, decimals allowed
 *               text   — free text, one line
 *               secret — like text, never shown again; an empty submission
 *                        keeps the stored value; never exposed to the browser
 *               email  — one or more addresses, comma-separated ('single' => true
 *                        allows one only)
 *               list   — comma-separated values; 'item' => 'int'|'text'
 *               select — one of 'options' (value => label)
 *   default     typed value when nothing is set (arrays for list)
 *   group       slug from GROUPS
 *   label, hint what the admin screen shows
 *   doc         "gelezen door & effect" for the documentation table
 *   app         Application key (or ordered list of keys) from app.php that
 *               stands in when the variable is unset — a site's older config
 *   app_invert  bool only: the app.php key means the opposite
 *   client      name under window.CMA.settings (camelCase); not for secrets
 *   requires    key that must be non-empty when this bool/flag is on
 *   confirm     question asked before saving a changed value
 *   placeholder literal placeholder; without it the app.php value shows
 *   hidden      readable and documented, not on the screen
 *
 * A consumer site adds its own entries through app.php:
 *   $GLOBALS['Application']['settings_groups_extra'] = ['shop' => ['caption' => 'Webshop', 'order' => 500]];
 *   $GLOBALS['Application']['settings_extra'] = ['shop_min_order' => [...same shape...]];
 * Bootstrap registers them right after app.php is loaded (registerExtra()).
 */
final class Settings
{
    private const GROUPS = [
        'notifications' => ['caption' => 'Meldingen per e-mail', 'order' => 100],
        'session'       => ['caption' => 'Sessie & login',       'order' => 150],
        'security'      => ['caption' => 'Beveiliging',          'order' => 160],
        'logging'       => ['caption' => 'Logging',              'order' => 200],
        'retention'     => ['caption' => 'Logs & retentie',      'order' => 250],
        'mail'          => ['caption' => 'Mailserver',           'order' => 300],
        'branding'      => ['caption' => 'Branding & taal',      'order' => 350],
        'lists'         => ['caption' => 'Lijsten',              'order' => 400],
        'dashboard'     => ['caption' => 'Dashboard & client',   'order' => 450],
        'uploads'       => ['caption' => 'Uploads & afbeeldingen', 'order' => 430],
        'editor'        => ['caption' => 'Editor',               'order' => 440],
        'cache'         => ['caption' => 'Cache',                'order' => 500],
        'cache_backend' => ['caption' => 'Cache-opslag',         'order' => 520],
        'timeouts'      => ['caption' => 'Time-outs',            'order' => 600],
        'debug'         => ['caption' => 'Foutweergave',         'order' => 700],
        'llm'           => ['caption' => 'LLM',                  'order' => 750],
        'sso'           => ['caption' => 'SSO',                  'order' => 760],
        'deploy'        => ['caption' => 'Deploy',               'order' => 800],
        'integrations'  => ['caption' => 'Integraties',          'order' => 820],
        'misc'          => ['caption' => 'Overig',               'order' => 850],
        'site'          => ['caption' => 'Deze site',            'order' => 900],
    ];

    private const PLATFORM = [
        // ---- Meldingen ----
        'error_mail_enabled' => ['env' => 'ERROR_MAIL_ENABLED', 'type' => 'bool', 'default' => false, 'group' => 'notifications',
            'label' => 'Fouten mailen', 'requires' => 'error_mail_to',
            'hint' => 'Elke niet-afgevangen fout (foutpagina 500) wordt gemaild. Dezelfde fout gaat hoogstens één keer per uur de deur uit.',
            'doc' => 'ErrorHandler mailt elke niet-afgevangen fout naar ERROR_MAIL_TO; dezelfde fout (klasse, melding, bestand, regel) hoogstens één keer per uur. Zie het logs-topic.'],
        'error_mail_to' => ['env' => 'ERROR_MAIL_TO', 'type' => 'email', 'default' => '', 'group' => 'notifications',
            'label' => 'Ontvanger foutmeldingen', 'hint' => 'Eén of meer adressen, gescheiden door komma\'s.',
            'doc' => 'Eén of meer adressen, kommagescheiden. Leeg = geen mail, ook als de schakelaar aan staat.'],
        'error_mail_bundel' => ['env' => 'ERROR_MAIL_BUNDEL', 'type' => 'bool', 'default' => false, 'group' => 'notifications',
            'label' => 'Fouten één keer per dag mailen', 'requires' => 'error_mail_to',
            'hint' => 'Geen mail per fout, maar om 23:59 één overzicht van die dag: de geplande taak Foutenoverzicht (cma/foutenoverzicht.php). Zonder die taak komt er dan geen foutmail meer.',
            'doc' => 'Met ERROR_MAIL_BUNDEL mailen ErrorHandler en Error geen losse fouten; App\\Library\\ErrorDigest mailt via cma/foutenoverzicht.php (een geplande taak van de site) één overzicht per dag van de PHP-foutlog en de JavaScript-fouten, gegroepeerd per melding.'],
        'error_mail_bcc' => ['env' => 'ERROR_MAIL_BCC', 'type' => 'email', 'default' => '', 'group' => 'notifications',
            'label' => 'Bcc van het foutenoverzicht', 'hint' => 'Krijgt het dagelijkse foutenoverzicht in bcc. Eén of meer adressen, gescheiden door komma\'s.',
            'doc' => 'Bcc-ontvanger(s) van het dagelijkse foutenoverzicht (ErrorDigest), kommagescheiden. Leeg = geen bcc.'],
        'notfound_mail_enabled' => ['env' => 'NOTFOUND_MAIL_ENABLED', 'type' => 'bool', 'default' => false, 'group' => 'notifications',
            'label' => '404-overzicht mailen', 'requires' => 'notfound_mail_to',
            'hint' => 'Elke dag één mail met de niet-gevonden pagina\'s van gisteren. Zoekmachines en scanners worden apart geteld en niet uitgesplitst.',
            'doc' => 'NotFoundDigest mailt elke dag één overzicht van de 404\'s van gisteren naar NOTFOUND_MAIL_TO.'],
        'notfound_mail_to' => ['env' => 'NOTFOUND_MAIL_TO', 'type' => 'email', 'default' => '', 'group' => 'notifications',
            'label' => 'Ontvanger 404-overzicht', 'hint' => 'Eén of meer adressen, gescheiden door komma\'s.',
            'doc' => 'Ontvanger(s) van dat overzicht, kommagescheiden.'],
        'deploy_alert_email' => ['env' => 'DEPLOY_ALERT_EMAIL', 'type' => 'email', 'default' => '', 'group' => 'notifications',
            'label' => 'Ontvanger deploy-alarm', 'hint' => 'Krijgt een mail als een automatische deploy mislukt. Leeg = geen mail.',
            'doc' => '/deploy.php stuurt een best-effort mail() als een deploy mislukt. Zie het deployment-topic.'],
        'deploy_health_email' => ['env' => 'DEPLOY_HEALTH_EMAIL', 'type' => 'email', 'default' => '', 'group' => 'notifications',
            'label' => 'Ontvanger deploy-gezondheid', 'hint' => 'Krijgt bericht als een deploy een probleem achterlaat (onvolledige sync). Leeg = het beheerdersadres, anders het afzenderadres.',
            'doc' => 'DeployHealth: ontvanger van de melding dat een deploy een probleem achterliet; leeg = ADMIN_EMAIL, anders MAIL_FROM.'],

        // ---- Sessie & login ----
        'session_cookie_lifetime' => ['env' => 'SESSION_COOKIE_LIFETIME', 'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 2592000, 'group' => 'session',
            'label' => 'Levensduur sessiecookie (s)', 'hint' => 'Seconden dat de PHP-sessie in de browser blijft. 0 = tot de browser sluit.',
            'doc' => 'Bootstrap::initSession() — lifetime van de sessiecookie; 0 = browsersessie.'],
        'session_cookie_secure' => ['env' => 'SESSION_COOKIE_SECURE', 'type' => 'bool', 'default' => false, 'group' => 'session',
            'label' => 'Sessiecookie alleen via HTTPS', 'hint' => 'Aanzetten zodra de site volledig op https draait.',
            'doc' => 'Bootstrap::initSession() — secure-vlag van de sessiecookie.'],
        'session_cookie_samesite' => ['env' => 'SESSION_COOKIE_SAMESITE', 'type' => 'select', 'default' => 'Lax', 'group' => 'session',
            'options' => ['Lax' => 'Lax', 'Strict' => 'Strict', 'None' => 'None (vereist HTTPS)'],
            'label' => 'SameSite-beleid sessiecookie', 'hint' => 'Strict is veiliger maar breekt terugkeer vanaf een externe betaal- of loginpagina.',
            'doc' => 'Bootstrap::initSession() — SameSite van de sessiecookie.'],
        'csrf_origin_check' => ['env' => 'CSRF_ORIGIN_CHECK', 'type' => 'select', 'default' => 'report', 'group' => 'session',
            'options' => ['off' => 'Uit', 'report' => 'Alleen loggen (standaard)', 'on' => 'Aan: een request van een andere site krijgt 403'],
            'label' => 'Herkomst van schrijvende requests controleren', 'hint' => 'Een POST/PUT/PATCH/DELETE moet van de eigen site komen (Origin of Referer). Requests zonder Origin en Referer (curl, Cypress, server-naar-server) mogen. Zet eerst op "Alleen loggen" en kijk in de PHP-errorlog naar [OriginGuard] voor je het aanzet.',
            'doc' => 'Cma\OriginGuard::guard() in cma/bootstrap.inc — tweede laag naast SameSite=Lax; sso_callback.php en minify.php zijn uitgezonderd.'],
        'csrf_trusted_origins' => ['env' => 'CSRF_TRUSTED_ORIGINS', 'type' => 'text', 'default' => '', 'group' => 'session',
            'label' => 'Extra vertrouwde herkomsten', 'hint' => 'Hosts of origins die ook mogen schrijven, gescheiden door komma of spatie (bv. een proxy- of testhostnaam).',
            'doc' => 'Cma\OriginGuard — lijst naast de eigen host.'],
        'auth_cookie_lifetime' => ['env' => 'AUTH_COOKIE_LIFETIME', 'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 31536000, 'group' => 'session',
            'label' => 'Ingelogd blijven (s)', 'hint' => 'Seconden dat de inlogcookies van het CMA geldig blijven. 0 = tot de browser sluit.',
            'doc' => 'cma/login.php en sso_callback.php — levensduur van de inlogcookies (CMAU, CMAG, laatste login); 0 = browsersessie.'],
        'cookie_secure' => ['env' => 'COOKIE_SECURE', 'type' => 'bool', 'default' => false, 'group' => 'session',
            'label' => 'Cookies alleen via HTTPS', 'hint' => 'Geldt voor de inlog-, voorkeur- en SSO-cookies die het CMA zet. Aanzetten op elke site met een geldig certificaat.',
            'doc' => 'Cookie::set() (standaard secure-vlag) en de SSO-statecookies.'],
        'preference_cookie_days' => ['env' => 'PREFERENCE_COOKIE_DAYS', 'type' => 'int', 'default' => 365, 'min' => 1, 'max' => 3650, 'group' => 'session',
            'label' => 'Bewaartermijn voorkeuren-cookies (dagen)', 'hint' => 'Dagen dat thema, popupstijl en kolomkeuze in de browser blijven staan.',
            'doc' => 'UserPreferences en TableService — levensduur van de voorkeurencookies.'],
        'cma_ip_protect' => ['env' => 'CMA_IP_PROTECT', 'type' => 'bool', 'default' => false, 'group' => 'session', 'app' => 'cma_ip_protect',
            'label' => 'IP-controle bij inloggen', 'hint' => 'Beperkt inloggen tot de IP-adressen die bij de gebruiker of groep staan.',
            'doc' => 'cma/login.php — na een geldig wachtwoord moet het IP-adres in de lijst van de gebruiker/groep staan.'],
        'cma_ip_addresses' => ['env' => 'CMA_IP_ADDRESSES', 'type' => 'text', 'default' => '', 'group' => 'session', 'app' => 'cma_ip_adresses',
            'label' => 'IP-adressen met toegang tot de CMA', 'hint' => 'Leeg = geen beperking. ;-gescheiden IP-adressen of CIDR-bereiken; alleen deze zien het inlogscherm (vereist IP-controle).',
            'doc' => 'cma/login.php — met IP-controle aan en deze lijst gevuld krijgt elk ander adres HTTP 401 vóór het inlogscherm (de oude default.asp cma_ip_adresses).'],

        // ---- Logging ----
        'perf_log_enabled' => ['env' => 'PERF_LOG_ENABLED', 'type' => 'bool', 'default' => true, 'group' => 'logging',
            'label' => 'Performance logging', 'hint' => 'Log API-aanroepen, queries en laadtijden.',
            'doc' => 'Services\\SystemSettings/PerformanceLogger — performance-logging naar .logs/perf.'],
        'perf_phase_log' => ['env' => 'PERF_PHASE_LOG', 'type' => 'bool', 'default' => true, 'group' => 'logging',
            'label' => 'Fase-timing per request', 'hint' => 'Logt per request één regel met de tijd per fase (opstart, bootstrap, login, migratiecontrole, pagina), de rechten en de database (verbinden, de traagste en herhaalde queries, zonder waarden). Staat los van de performance logging: één regel per request.',
            'doc' => 'PerformanceLogger::beginPhases()/flushPhases() — type "phase" in .logs/perf; PerformanceLogger::phaseSummary() en scripts/perf_phases.php rekenen het uit.'],
        'perf_log_min_ms' => ['env' => 'PERF_LOG_MIN_MS', 'type' => 'select', 'default' => '200', 'group' => 'logging', 'client' => 'perfMinMs',
            'options' => ['0' => 'Alles loggen', '200' => 'Alleen wat langer duurt dan 0,2 seconde', '500' => 'Alleen wat langer duurt dan 0,5 seconde', '1000' => 'Alleen wat langer duurt dan 1 seconde'],
            'label' => 'Performancelog: wat komt erin', 'hint' => 'Geldt voor de performance logging en de fase-timing. Met een drempel blijft het logbestand klein en staat er alleen in wat traag was; een mediaan over alle requests kan dan niet. Kies daarvoor Alles loggen.',
            'doc' => 'PerformanceLogger::log() — een regel met een duur tot en met deze drempel (ms) wordt niet geschreven; ook regels zonder duur (geheugen, cachetreffers) alleen bij 0. De browser (perf-logger.js) stuurt ze niet op.'],
        'cache_log_enabled' => ['env' => 'CACHE_LOG_ENABLED', 'type' => 'bool', 'default' => false, 'group' => 'logging',
            'label' => 'Cache logging', 'hint' => 'Een regel per cache-opvraging (hit of miss), in één bestand: alleen aan om een cacheprobleem te zoeken. Een drukke pagina doet er honderden.',
            'doc' => 'Idem, voor de cache-log.'],
        'debug_log_enabled' => ['env' => 'DEBUG_LOG_ENABLED', 'type' => 'bool', 'default' => true, 'group' => 'logging',
            'label' => 'Debug logging', 'hint' => 'Log debug-informatie vanuit de browser (libLog).',
            'doc' => 'Idem, voor de debug-log die api/log.php vanuit de browser ontvangt.'],
        'email_log_enabled' => ['env' => 'EMAIL_LOG_ENABLED', 'type' => 'bool', 'default' => true, 'group' => 'logging',
            'label' => 'E-mail log', 'hint' => 'Bewaar elke verzonden e-mail in de e-mail log (Site gezondheid → E-mail log).',
            'doc' => 'Bootstrap hangt de afterSend-logging aan Email, voor CMA- én front-end-mail.'],
        'sql_log_enabled' => ['env' => 'SQL_LOG_ENABLED', 'type' => 'bool', 'default' => false, 'group' => 'logging',
            'label' => 'SQL logging', 'hint' => 'Log elke query met duur. Niet standaard aan: het is één schrijfactie per query.',
            'doc' => 'Database logt elke query met duur naar SQL_LOG_FILE. Niet standaard aan: één schrijfactie per query.'],
        'error_log_retention_days' => ['env' => 'ERROR_LOG_RETENTION_DAYS', 'type' => 'int', 'default' => 7, 'min' => 1, 'max' => 365, 'group' => 'logging',
            'label' => 'Bewaartermijn foutlog', 'hint' => 'Dagen dat de dagelijkse PHP-foutlogs bewaard blijven (1 t/m 365).',
            'doc' => 'ErrorHandler — dagen dat de dagelijkse PHP-foutlogs bewaard blijven. De opruiming draait bij de eerste fout van een nieuwe dag.'],
        'perf_sql_max_length' => ['env' => 'PERF_SQL_MAX_LENGTH', 'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 100000, 'group' => 'logging',
            'label' => 'Lengte SQL in de performancelog', 'hint' => 'Tekens SQL per regel in de performancelog. 0 = niet afkappen (de hele query). Zet op 500 om logbestanden klein te houden.',
            'doc' => 'PerformanceLogger::logQuery — maximale lengte van de SQL in een performancelog-regel; 0 (standaard) schrijft de hele query, zodat de log bruikbaar is om queries te analyseren en na te spelen.'],
        'sql_log_file' => ['env' => 'SQL_LOG_FILE', 'type' => 'text', 'default' => '', 'group' => 'logging',
            'label' => 'Pad SQL-log', 'hint' => 'Relatief pad hangt aan de siteroot. Leeg = sql_queries.log in de hoofdmap.',
            'doc' => 'Database — doelbestand van de SQL-log. Relatief pad vanaf de siteroot; leeg = sql_queries.log in de siteroot.'],
        'profiler_enabled' => ['env' => 'PROFILER_ENABLED', 'type' => 'bool', 'default' => false, 'group' => 'logging',
            'label' => 'Profiler', 'hint' => 'Schrijft per request een regel met tijdmetingen. Niet gezet = automatisch aan in L/O/T, uit op productie.',
            'doc' => 'Profiler — request-profiling naar CSV. Niet gezet: automatisch aan in L/O/T en uit in P; gezet: deze waarde.'],
        'profiler_log_file' => ['env' => 'PROFILER_LOG_FILE', 'type' => 'text', 'default' => '', 'group' => 'logging',
            'label' => 'Pad profilerlog', 'hint' => 'Relatief pad hangt aan de siteroot. Leeg = profiler.csv in de hoofdmap.',
            'doc' => 'Profiler — doelbestand. Relatief pad vanaf de siteroot; leeg = profiler.csv in de siteroot.'],
        'profiler_threshold_ms' => ['env' => 'PROFILER_THRESHOLD_MS', 'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 60000, 'group' => 'logging',
            'label' => 'Profiler-drempel (ms)', 'hint' => 'Alleen requests trager dan dit worden gelogd. 0 = alles.',
            'doc' => 'Profiler — requests sneller dan deze grens worden niet gelogd.'],

        // ---- Logs & retentie ----
        'app_log_retention_days' => ['env' => 'APP_LOG_RETENTION_DAYS', 'type' => 'int', 'default' => 30, 'min' => 1, 'max' => 365, 'group' => 'retention',
            'label' => 'Bewaartermijn applicatielog', 'hint' => 'Dagen dat .logs/app bewaard blijft; opgeruimd bij "Logs opruimen" in de logreader.',
            'doc' => 'Logger::cleanup() — dagen dat de applicatielog (.logs/app) bewaard blijft.'],
        'perf_log_retention_days' => ['env' => 'PERF_LOG_RETENTION_DAYS', 'type' => 'int', 'default' => 7, 'min' => 1, 'max' => 365, 'group' => 'retention',
            'label' => 'Bewaartermijn performancelog', 'hint' => 'Dagen dat performance-logbestanden bewaard blijven.',
            'doc' => 'PerformanceLogger::cleanup() — dagen dat .logs/perf bewaard blijft.'],
        'debug_log_retention_days' => ['env' => 'DEBUG_LOG_RETENTION_DAYS', 'type' => 'int', 'default' => 7, 'min' => 1, 'max' => 365, 'group' => 'retention',
            'label' => 'Bewaartermijn debug-/browserlog', 'hint' => 'Dagen dat libLog-bestanden bewaard blijven.',
            'doc' => 'api/log.php — dagen dat .logs/debug bewaard blijft.'],
        'notfound_log_retention_days' => ['env' => 'NOTFOUND_LOG_RETENTION_DAYS', 'type' => 'int', 'default' => 60, 'min' => 1, 'max' => 365, 'group' => 'retention',
            'label' => 'Bewaartermijn 404-log', 'hint' => 'Dagen dat de dagelijkse 404-logs bewaard blijven; opgeruimd na het dagelijkse overzicht.',
            'doc' => 'NotFoundDigest::prune() — dagen dat .logs/404 bewaard blijft (opruiming draait na het dagelijkse overzicht, dus alleen met NOTFOUND_MAIL_ENABLED aan).'],
        'email_log_retention_days' => ['env' => 'EMAIL_LOG_RETENTION_DAYS', 'type' => 'int', 'default' => 30, 'min' => 1, 'max' => 365, 'group' => 'retention',
            'label' => 'Bewaartermijn e-maillog', 'hint' => 'Dagen dat verzonden mail in de e-mail log blijft staan.',
            'doc' => 'EmailLogService::cleanup() — dagen dat tblEmailLog bewaard blijft (opruiming bij elke tiende insert).'],
        'error_mail_throttle_seconds' => ['env' => 'ERROR_MAIL_THROTTLE_SECONDS', 'type' => 'int', 'default' => 3600, 'min' => 60, 'max' => 86400, 'group' => 'retention',
            'label' => 'Herhaalinterval foutmail (s)', 'hint' => 'Dezelfde fout wordt hoogstens eens per dit aantal seconden gemaild.',
            'doc' => 'ErrorHandler — markerbestand per foutsignatuur in .logs/phperrors/mailed; binnen dit interval geen tweede mail.'],
        'password_min_strength' => ['env' => 'PASSWORD_MIN_STRENGTH', 'type' => 'select', 'default' => 'medium', 'group' => 'security',
            'options' => ['weak' => 'Zwak (geen eis)', 'medium' => 'Matig', 'strong' => 'Sterk', 'very-strong' => 'Zeer sterk'],
            'label' => 'Minimale sterkte wachtwoord', 'hint' => 'Een nieuw wachtwoord, in de CMA en op de site, moet minstens zo sterk zijn. Een bestaand wachtwoord blijft werken.',
            'doc' => 'WachtwoordSterkte::haalt() op de server en lib-password-strength (min=) in de browser: password.php, het venster Wachtwoord wijzigen, api/change-password.php, het gebruikersformulier en de wachtwoordschermen van de site.'],
        'hack_block_enabled' => ['env' => 'HACK_BLOCK_ENABLED', 'type' => 'bool', 'default' => true, 'group' => 'security',
            'label' => 'Hackpogingen blokkeren', 'hint' => 'Een IP dat te vaak een URL van de hacklijst opvraagt (logreader → 404 → Patronen) krijgt tijdelijk een 403 op elke pagina.',
            'doc' => 'HackBlocker::guard() in de bootstrap — telt 404\'s op hack-paden per IP (REMOTE_ADDR) en blokkeert boven de drempel; blokkades in data/ip_blocks.json.'],
        'hack_block_threshold' => ['env' => 'HACK_BLOCK_THRESHOLD', 'type' => 'int', 'default' => 10, 'min' => 1, 'max' => 1000, 'group' => 'security',
            'label' => 'Max. hackpogingen', 'hint' => 'Wie er meer dan dit aantal doet binnen het tijdvenster, wordt geblokkeerd.',
            'doc' => 'HackBlocker — meer hits dan dit binnen HACK_BLOCK_WINDOW_MINUTES blokkeert het IP.'],
        'hack_block_window_minutes' => ['env' => 'HACK_BLOCK_WINDOW_MINUTES', 'type' => 'int', 'default' => 10, 'min' => 1, 'max' => 1440, 'group' => 'security',
            'label' => 'Tijdvenster (minuten)', 'hint' => 'Over hoeveel minuten de hackpogingen per IP worden geteld.',
            'doc' => 'HackBlocker — telvenster in minuten (.logs/404/hackhits.json houdt alleen hits binnen het venster).'],
        'hack_block_duration_minutes' => ['env' => 'HACK_BLOCK_DURATION_MINUTES', 'type' => 'int', 'default' => 60, 'min' => 1, 'max' => 43200, 'group' => 'security',
            'label' => 'Blokkadeduur (minuten)', 'hint' => 'Hoe lang een IP de eerste keer een 403 krijgt. Elke herhaalde blokkade binnen een week verdubbelt dit, tot maximaal een week. Eerder opheffen kan bij Beveiliging → Geblokkeerde IP\'s.',
            'doc' => 'HackBlocker — duur van de eerste blokkade in minuten; herhalingen binnen 7 dagen verdubbelen (data/ip_block_history.json), maximaal 7 dagen.'],
        'hack_block_exempt_user_agents' => ['env' => 'HACK_BLOCK_EXEMPT_USER_AGENTS', 'type' => 'text', 'default' => '', 'group' => 'security',
            'label' => 'Uitgezonderde browser-tags', 'hint' => 'User-agent-patronen (komma-gescheiden, * = elke tekst, bijvoorbeeld sec-audit*) die nooit worden geteld of geblokkeerd. Een user-agent is door de bezoeker zelf in te stellen: houd het patroon geheim en haal het weg als de audit voorbij is.',
            'doc' => 'HackBlocker::isExemptUserAgent() — verzoeken met een passende User-Agent worden niet geteld en niet geblokkeerd.'],
        'notfound_digest_top' => ['env' => 'NOTFOUND_DIGEST_TOP', 'type' => 'int', 'default' => 30, 'min' => 5, 'max' => 200, 'group' => 'retention',
            'label' => 'Aantal paden in 404-mail', 'hint' => 'Hoeveel paden het dagelijkse overzicht opsomt.',
            'doc' => 'NotFoundDigest — aantal paden in het dagelijkse overzicht; de rest als aantal.'],
        'log_min_level' => ['env' => 'LOG_MIN_LEVEL', 'type' => 'select', 'default' => '', 'optional' => true, 'group' => 'retention',
            'options' => ['debug' => 'DEBUG en hoger', 'info' => 'INFO en hoger', 'notice' => 'NOTICE en hoger', 'warning' => 'WARNING en hoger', 'error' => 'ERROR en hoger'],
            'placeholder' => 'Automatisch (WARNING op productie, anders DEBUG)',
            'label' => 'Minimaal logniveau', 'hint' => 'Vanaf welk niveau er naar het applicatielog wordt geschreven. Leeg = WARNING op productie, DEBUG elders.',
            'doc' => 'Services\Logger — minimumniveau voor .logs/app; leeg = afgeleid van de omgeving.'],
        'js_error_rate_limit' => ['env' => 'JS_ERROR_RATE_LIMIT', 'type' => 'int', 'default' => 100, 'min' => 0, 'max' => 10000, 'group' => 'retention',
            'label' => 'Max. JS-fouten per IP', 'hint' => 'Bovengrens per tijdvenster; daarboven worden meldingen genegeerd.',
            'doc' => 'form_api.php (logJsError) — meldingen per IP per venster.'],
        'js_error_rate_window' => ['env' => 'JS_ERROR_RATE_WINDOW', 'type' => 'int', 'default' => 3600, 'min' => 60, 'max' => 86400, 'group' => 'retention',
            'label' => 'Tijdvenster JS-foutlimiet (s)', 'hint' => 'Periode waarover bovenstaande limiet telt.',
            'doc' => 'form_api.php (logJsError) — venster van de limiet.'],

        // ---- Mailserver ----
        'mail_host' => ['env' => 'MAIL_HOST', 'type' => 'text', 'default' => '', 'group' => 'mail', 'app' => 'mail_server',
            'label' => 'SMTP-server', 'hint' => 'Hostnaam van de mailserver. Leeg = de waarde uit app.php (mail_server), anders localhost.',
            'doc' => 'Email — SMTP-host. Leeg = mail_server uit app.php, anders localhost.'],
        'mail_port' => ['env' => 'MAIL_PORT', 'type' => 'int', 'default' => 0, 'min' => 1, 'max' => 65535, 'optional' => true, 'group' => 'mail', 'app' => 'mail_server_port',
            'label' => 'SMTP-poort', 'hint' => '25 zonder versleuteling, 587 voor TLS, 465 voor SSL. Leeg = de waarde uit app.php, anders 25.',
            'doc' => 'Email — SMTP-poort (25, 587 voor TLS, 465 voor SSL). Leeg = mail_server_port uit app.php, anders 25.'],
        'mail_username' => ['env' => 'MAIL_USERNAME', 'type' => 'text', 'default' => '', 'group' => 'mail', 'app' => 'mail_username',
            'label' => 'SMTP-gebruikersnaam', 'hint' => 'Leeg = geen authenticatie (of de waarde uit app.php).',
            'doc' => 'Email — SMTP-gebruikersnaam; leeg = geen authenticatie, tenzij mail_username in app.php staat.'],
        'mail_password' => ['env' => 'MAIL_PASSWORD', 'type' => 'secret', 'default' => '', 'group' => 'mail', 'app' => 'mail_password',
            'label' => 'SMTP-wachtwoord', 'hint' => 'Wordt niet getoond. Leeg laten houdt het huidige wachtwoord. Test de verbinding via Server informatie → Omgeving → Test-mail.',
            'doc' => 'Email — SMTP-wachtwoord. Het instellingenscherm toont dit nooit terug.'],

        'mail_from' => ['env' => 'MAIL_FROM', 'type' => 'email', 'single' => true, 'default' => '', 'group' => 'mail', 'app' => 'email_from',
            'label' => 'Afzenderadres', 'hint' => 'Van welk adres de site mailt. Leeg = email_from uit app.php; is ook dat leeg, dan het terugvaladres mét een melding in de mail.',
            'doc' => 'Email::resolveSender(): het From-adres van elke mail. Leeg = email_from uit app.php (of een adres in het oudere email_fromname); ontbreekt alles, dan MAIL_FALLBACK_ADDRESS met een melding bovenaan de mail.'],
        'mail_from_name' => ['env' => 'MAIL_FROM_NAME', 'type' => 'text', 'default' => '', 'group' => 'mail', 'app' => 'email_fromname',
            'label' => 'Afzendernaam', 'hint' => 'Naam die in de mailbox van de ontvanger verschijnt. Leeg = de organisatienaam.',
            'doc' => 'Email::resolveSender(): de From-naam. Leeg = email_fromname uit app.php, anders de organisatienaam (COMPANY), anders het adres.'],
        'mail_fallback_address' => ['env' => 'MAIL_FALLBACK_ADDRESS', 'type' => 'email', 'single' => true, 'default' => 'dstenvers@gmail.com', 'group' => 'mail',
            'label' => 'Terugvaladres', 'hint' => 'Alleen gebruikt als geen afzenderadres is ingesteld; de mail krijgt dan een melding bovenaan dat de afzender ingesteld moet worden.',
            'doc' => 'Email: afzender als er nergens een afzenderadres staat (geen MAIL_FROM, geen email_from). Elke zo verstuurde mail begint met een melding dat de afzender ingesteld moet worden.'],
        'admin_email' => ['env' => 'ADMIN_EMAIL', 'type' => 'email', 'default' => '', 'group' => 'mail',
            'label' => 'Kopie-adres voor mail', 'hint' => 'Krijgt een blinde kopie van élke verzonden mail; buiten productie gaat alle mail hierheen in plaats van naar de echte ontvanger. Leeg = geen kopie. Gebruik hier geen alarmadres: dit adres ontvangt ELKE mail.',
            'doc' => 'Email: BCC op elke uitgaande mail; buiten productie (test = true) de enige ontvanger, met de echte geadresseerden in een kop boven de mail. Leeg = geen kopie en buiten productie geen ontvanger. Alleen via ADMIN_EMAIL / Systeeminstellingen: er is geen terugval op app_beheerder_email in app.php, want dat adres is voor kritieke meldingen en hoort niet bij elke mail in kopie te staan.'],
        'mail_template' => ['env' => 'MAIL_TEMPLATE', 'type' => 'text', 'default' => '', 'group' => 'mail', 'app' => 'email_template',
            'label' => 'E-mailsjabloon', 'hint' => 'HTML waarin de body wordt verpakt. Leeg = geen sjabloon.',
            'doc' => 'Email: HTML-sjabloon om mails in te verpakken. Leeg = geen sjabloon.'],
        'mail_bcc_postfix' => ['env' => 'MAIL_BCC_POSTFIX', 'type' => 'text', 'default' => '', 'group' => 'mail', 'app' => 'emailpostfix',
            'label' => 'Domein voor webmaster-kopie', 'hint' => 'Achtervoegsel waarmee de legacy mailfuncties het kopie-adres uit de Windows-gebruikersnaam opbouwen. Leeg = geen kopie.',
            'doc' => 'library/lib_sendmail.inc en lib_getuser.inc: achtervoegsel achter de Windows-gebruikersnaam voor het BCC-adres van de legacy SendMail(). Leeg = geen kopie.'],

        // ---- Branding & taal ----
        'app_name' => ['env' => 'APP_NAME', 'type' => 'text', 'default' => '', 'group' => 'branding', 'app' => ['appname_simple', 'appname', 'Name'],
            'label' => 'Applicatienaam', 'hint' => 'Titel in de browsertab en op foutpagina\'s. Leeg = CMA.',
            'doc' => 'main.php (paginatitel) en ErrorHandler (foutpagina); leeg = appname_simple/appname/Name uit app.php, anders CMA.'],
        'cma_language' => ['env' => 'CMA_LANGUAGE', 'type' => 'select', 'default' => 'NL', 'group' => 'branding', 'app' => 'cma_language',
            'options' => ['NL' => 'Nederlands', 'UK' => 'English'],
            'label' => 'Taal beheerscherm', 'hint' => 'Taal van knoppen en meldingen in het CMA.',
            'doc' => 'Alle CMA-schermen (voorheen gelezen onder cma_language, CMA_Language en CMA_LANGUAGE) — NL of UK.'],
        'mod_language' => ['env' => 'MOD_LANGUAGE', 'type' => 'select', 'default' => '', 'optional' => true, 'group' => 'branding', 'app' => 'mod_language',
            'options' => ['NL' => 'Nederlands', 'UK' => 'English'], 'placeholder' => 'Nederlands',
            'label' => 'Taal front-end formulieren', 'hint' => 'Taal van validatiemeldingen en de kalender op de website zelf.',
            'doc' => 'library/lib_form.inc, class_calendar.inc, Error en login — UK schakelt de Engelse teksten in; leeg = Nederlands.'],
        'library_relative_dates' => ['env' => 'LIBRARY_RELATIVE_DATES', 'type' => 'bool', 'default' => false, 'group' => 'branding', 'app' => 'library_relative_dates',
            'label' => 'Relatieve datums tonen', 'hint' => '"Vandaag" en "gisteren" in plaats van een datum.',
            'doc' => 'Date::formatRelative e.d. — relatieve datumnamen.'],
        'company' => ['env' => 'COMPANY', 'type' => 'text', 'default' => '', 'group' => 'branding', 'app' => 'company',
            'label' => 'Organisatienaam', 'hint' => 'Afzendernaam in e-mail en in meldingen als er geen aparte afzendernaam is.',
            'doc' => 'Email (afzendernaam), task.php (onderwerp) en de serverinformatie. Leeg = company uit app.php.'],

        // ---- Lijsten ----
        'list_page_size' => ['env' => 'LIST_PAGE_SIZE', 'type' => 'int', 'default' => 50, 'min' => 10, 'max' => 1000, 'group' => 'lists', 'client' => 'listPageSize',
            'label' => 'Rijen per pagina', 'hint' => 'Tabellen en bladerknoppen in CMA én front-end (lib-table, lib-pagination, de klassieke tabel) en de paginagrootte van lijstschermen.',
            'doc' => 'lib-table, lib-pagination, de klassieke class_table.inc en de paginagrootte van JsonFormService: rijen per pagina.'],
        'list_scroll_batch' => ['env' => 'LIST_SCROLL_BATCH', 'type' => 'int', 'default' => 500, 'min' => 50, 'max' => 5000, 'group' => 'lists', 'client' => 'listScrollBatch',
            'label' => 'Rijen per scroll-stap', 'hint' => 'Hoeveel rijen een lijst bij doorscrollen in één keer bijlaadt (server én client).',
            'doc' => 'JsonFormService (server) en de infinite scroll in table-preferences.js/form-controller.js (client): rijen per bijlaadstap.'],
        'list_default_columns' => ['env' => 'LIST_DEFAULT_COLUMNS', 'type' => 'int', 'default' => 6, 'min' => 1, 'max' => 100, 'group' => 'lists',
            'label' => 'Kolommen in de tabelweergave', 'hint' => 'Hoeveel velden een lijst standaard als kolom toont, in de volgorde van het detailformulier. Een eigen kolomkeuze (kolomkiezer) of listColumns in de definitie gaat vóór en kent geen grens.',
            'doc' => 'JsonFormService en TableService: de standaardkolommen van de tabelweergave als er geen kolomkeuze is opgeslagen en de definitie geen listColumns heeft. Subformulieren (eigen listQuery) vallen er niet onder.'],
        'list_prefetch_max_rows' => ['env' => 'LIST_PREFETCH_MAX_ROWS', 'type' => 'int', 'default' => 1000, 'min' => 0, 'max' => 100000, 'group' => 'lists', 'client' => 'listPrefetchMaxRows',
            'label' => 'Achtergrond-laden tot', 'hint' => 'Na de eerste pagina haalt een lijst de rest op de achtergrond op, tot dit aantal rijen; wat er nog meer is, laadt bij doorscrollen. 0 = nooit op de achtergrond.',
            'doc' => 'form-controller.js (_autoPrefetchRows): stopt het achtergrond-laden zodra de lijst zoveel rijen heeft. Elke bijgeladen stap kost meer dan de vorige (de kolomfilters en de rijtelling lopen over de hele tabel), dus een lijst van tienduizenden rijen zou de browser minutenlang blokkeren.'],
        'tabel_datum' => ['env' => 'TABEL_DATUM', 'type' => 'select', 'default' => 'kort', 'group' => 'lists', 'app' => 'tabel_datum', 'client' => 'tabelDatum',
            'options' => ['kort' => 'Kort: 12-11-2026', 'lang' => 'Voluit: 12 november 2026'],
            'label' => 'Datums in tabellen', 'hint' => 'Hoe een datum in een lijst of tabel van de CMA staat. Invoervelden houden dd-mm-jjjj.',
            'doc' => 'Date::tabelWaarde() (JsonFormService, SubformService, TreeService) en lib-table (#formatDate, window.CMA.settings.tabelDatum). Sorteren en het kolomfilter lezen beide vormen.'],
        'knoptekst_mobiel' => ['env' => 'KNOPTEKST_MOBIEL', 'type' => 'select', 'default' => 'geen', 'group' => 'branding', 'client' => 'knoptekstMobiel',
            'options' => ['geen' => 'Alleen iconen', 'eigen' => 'Tekst bij de eigen knoppen van een formulier', 'alles' => 'Tekst bij alle knoppen'],
            'label' => 'Knopteksten op een telefoon', 'hint' => 'Een knop waarvan het icoon niet genoeg zegt, houdt altijd zijn tekst. Per eigen knop is het ook in te stellen in de formuliereditor (Tekst op mobiel).',
            'doc' => 'form.css en FormTemplate::generateExtraButtons(): of werkbalkknoppen op een telefoon hun tekst houden. cma.js zet bij "alles" de klasse knoptekst-alles op html.'],
        'list_limit' => ['env' => 'LIST_LIMIT', 'type' => 'int', 'default' => 800, 'min' => 50, 'max' => 100000, 'group' => 'lists',
            'label' => 'Zoekfilter verplicht vanaf', 'hint' => 'Boven dit aantal records toont een lijst eerst een zoekveld in plaats van alles te laden; een formulier kan een eigen limiet hebben.',
            'doc' => 'ListMode::listLimit() via ListService: boven dit aantal records eist een lijst eerst een zoekfilter. Een formulierdefinitie kan een eigen listLimit zetten.'],
        'combo_dynamic_items' => ['env' => 'COMBO_DYNAMIC_ITEMS', 'type' => 'int', 'default' => 50, 'min' => 10, 'max' => 1000, 'group' => 'lists',
            'label' => 'Keuzelijst dynamisch vanaf', 'hint' => 'Boven dit aantal opties wordt een keuzelijst dynamisch geladen (zoeken-terwijl-je-typt) in plaats van volledig.',
            'doc' => 'FormControlHelper::dynamicListItems(): boven dit aantal opties laadt een keuzelijst dynamisch.'],
        'report_preview_rows' => ['env' => 'REPORT_PREVIEW_ROWS', 'type' => 'int', 'default' => 100, 'min' => 10, 'max' => 1000, 'group' => 'lists',
            'label' => 'Rijen in rapportvoorbeeld', 'hint' => 'Standaard aantal rijen in het voorbeeld van de rapportontwerper (maximaal 1000).',
            'doc' => 'api/report-query.php: rijen in het rapportvoorbeeld als de client geen aantal meegeeft (maximaal 1000).'],
        'export_max_rows' => ['env' => 'EXPORT_MAX_ROWS', 'type' => 'int', 'default' => 15000, 'min' => 1000, 'max' => 1000000, 'group' => 'lists', 'client' => 'exportMaxRows',
            'label' => 'Volledige export tot', 'hint' => 'Boven dit aantal rijen biedt een rapport alleen CSV aan; Excel en PDF worden dan te zwaar.',
            'doc' => 'api/report-export.php, report-designer.php en form-controller.js: boven dit aantal alleen CSV-export.'],

        // ---- Uploads & afbeeldingen ----
        'upload_max_mb' => ['env' => 'UPLOAD_MAX_MB', 'type' => 'int', 'default' => 0, 'min' => 1, 'max' => 2048, 'optional' => true, 'group' => 'uploads', 'client' => 'uploadMaxMb',
            'label' => 'Maximale uploadgrootte (MB)', 'hint' => 'Groter wordt geweigerd, vóór en na het versturen. Leeg = de grens van de server (php.ini); hoger dan die grens kan nooit.',
            'doc' => 'Upload::maxBytes() — elke upload (LibUpload, afbeeldingswizard, bijsnijden, bestandsbrowser) weigert boven deze grens; php.ini (upload_max_filesize, post_max_size) blijft de bovengrens. lib-uploader controleert vooraf.'],
        'upload_allowed_extensions' => ['env' => 'UPLOAD_ALLOWED_EXTENSIONS', 'type' => 'list', 'default' => [], 'group' => 'uploads',
            'label' => 'Toegestane bestandsextensies', 'hint' => 'Kommagescheiden, zonder punt (pdf, docx, jpg). Leeg = elk type behalve uitvoerbare bestanden en scripts, die nooit worden aangenomen.',
            'doc' => 'Upload::extensionError() — LibUpload::Save() weigert een bestand waarvan de extensie niet in deze lijst staat. Altijd geweigerd, ook als de lijst leeg is: php, phtml, phar, asp, aspx, config, cgi, exe, bat, ps1 en vergelijkbare uitvoerbare typen (Upload::BLOCKED_EXTENSIONS).'],
        'upload_image_mime_types' => ['env' => 'UPLOAD_IMAGE_MIME_TYPES', 'type' => 'list', 'default' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], 'group' => 'uploads',
            'label' => 'Toegestane afbeeldingstypen', 'hint' => 'MIME-types die de afbeeldingswizard accepteert, kommagescheiden.',
            'doc' => 'form_api.php (uploadImage) — MIME-types die de afbeeldingswizard accepteert.'],
        'image_default_path' => ['env' => 'IMAGE_DEFAULT_PATH', 'type' => 'text', 'default' => '/images/', 'group' => 'uploads', 'app' => 'path_images',
            'label' => 'Standaardmap afbeeldingen', 'hint' => 'Waar de afbeeldingswizard uploads neerzet als het formulier geen map meegeeft.',
            'doc' => 'form_api.php (uploadImage) — doelmap als het formulier er geen meegeeft.'],
        'image_webp_quality' => ['env' => 'IMAGE_WEBP_QUALITY', 'type' => 'int', 'default' => 85, 'min' => 40, 'max' => 100, 'group' => 'uploads',
            'label' => 'WebP-kwaliteit', 'hint' => 'Hoger = mooier en zwaarder. 85 is een goede balans.',
            'doc' => 'ResponsiveImage::defaultQuality() — WebP-kwaliteit van uploads en varianten.'],
        'image_jpeg_quality' => ['env' => 'IMAGE_JPEG_QUALITY', 'type' => 'int', 'default' => 92, 'min' => 40, 'max' => 100, 'group' => 'uploads',
            'label' => 'JPEG-kwaliteit', 'hint' => 'Gebruikt als de server geen WebP kan maken.',
            'doc' => 'form_api.php (uploadImage) — JPEG-kwaliteit zonder WebP-ondersteuning.'],
        'image_crop_quality' => ['env' => 'IMAGE_CROP_QUALITY', 'type' => 'int', 'default' => 97, 'min' => 40, 'max' => 100, 'group' => 'uploads',
            'label' => 'Kwaliteit na bijsnijden', 'hint' => 'Kwaliteit waarmee een bijgesneden foto wordt opgeslagen.',
            'doc' => 'imageupload_crop.php — compressie van het bijsnijdresultaat.'],
        'responsive_image_sizes' => ['env' => 'RESPONSIVE_IMAGE_SIZES', 'type' => 'list', 'item' => 'int', 'default' => [300, 400, 800, 1200], 'group' => 'uploads',
            'label' => 'Breedtes responsieve varianten', 'hint' => 'Komma-gescheiden pixelbreedtes die per afbeelding worden gegenereerd. Bestaande varianten blijven staan.',
            'doc' => 'ResponsiveImage::sizes() — breedtes van de WebP-varianten in .responsive/.'],

        // ---- Editor ----
        'editor_image_max_width' => ['env' => 'EDITOR_IMAGE_MAX_WIDTH', 'type' => 'int', 'default' => 800, 'min' => 100, 'max' => 6000, 'group' => 'editor', 'app' => 'cma_htmledit_img_maxwidth', 'client' => 'editorImageMaxWidth',
            'label' => 'Max. breedte afbeelding in editor', 'hint' => 'Grotere afbeeldingen worden bij uploaden verkleind.',
            'doc' => 'FormTemplate en form_api.php (uploadImage) — maximale breedte van editor-afbeeldingen.'],
        'editor_image_max_height' => ['env' => 'EDITOR_IMAGE_MAX_HEIGHT', 'type' => 'int', 'default' => 600, 'min' => 100, 'max' => 6000, 'group' => 'editor', 'app' => 'cma_htmledit_img_maxheight', 'client' => 'editorImageMaxHeight',
            'label' => 'Max. hoogte afbeelding in editor', 'hint' => 'Idem; de verhouding blijft behouden.',
            'doc' => 'FormTemplate en form_api.php (uploadImage) — maximale hoogte van editor-afbeeldingen.'],
        'editor_image_path' => ['env' => 'EDITOR_IMAGE_PATH', 'type' => 'text', 'default' => '', 'group' => 'editor', 'app' => 'cma_htmledit_img_path',
            'label' => 'Afbeeldingsmap editor', 'hint' => 'Map waarin de editor afbeeldingen zoekt en plaatst.',
            'doc' => 'FormTemplate, wizards/link-pages.php en tools_db_consistency — map van editor-afbeeldingen.'],
        'editor_css' => ['env' => 'EDITOR_CSS', 'type' => 'text', 'default' => '', 'group' => 'editor', 'app' => 'cma_htmledit_css', 'client' => 'editorCss',
            'label' => 'Stylesheet in de editor', 'hint' => 'URL van de CSS zodat tekst in de editor er uitziet als op de site (meer gescheiden door een komma). Leeg = alleen de opmaak van de CMA (assets/css/cma.css).',
            'doc' => 'CMA.editorOpmaak (cma-editor.js) — contentsCss van CKEditor: deze stylesheet(s) (meer gescheiden door een komma), dan /assets/css/cma.css. Leeg = alleen cma.css.'],
        'editor_body_class' => ['env' => 'EDITOR_BODY_CLASS', 'type' => 'text', 'default' => '', 'group' => 'editor', 'app' => 'cma_htmledit_body_class', 'client' => 'editorBodyClass',
            'label' => 'Klasse van de tekst in de editor', 'hint' => 'De klasse die de tekst op de site heeft (bv. tekst), zodat de opmaak van de site ook in de editor geldt. Leeg = geen.',
            'doc' => 'CMA.editorOpmaak (cma-editor.js) — bodyClass van CKEditor.'],
        'editor_tables' => ['env' => 'EDITOR_TABLES', 'type' => 'bool', 'default' => false, 'group' => 'editor', 'app' => 'cma_htmledit_tables', 'client' => 'editorTables',
            'label' => 'Tabellen in de eenvoudige werkbalk', 'hint' => 'Aan = ook tekstvelden met de eenvoudige werkbalk krijgen de knoppen Tabel en Tabel bewerken. De volledige werkbalk heeft ze altijd.',
            'doc' => 'CMA.editorWerkbalk (cma-editor.js) — Table en TabelBeheer (plugins quicktable en tabelbeheer) in de eenvoudige werkbalk.'],
        'editor_allow_br' => ['env' => 'EDITOR_ALLOW_BR', 'type' => 'bool', 'default' => true, 'group' => 'editor', 'app' => 'cma_htmledit_allowBR', 'app_invert' => true,
            'label' => 'Enter maakt een regeleinde', 'hint' => 'Uit = Enter maakt een nieuwe alinea in plaats van een regeleinde.',
            'doc' => 'main.php en FormTemplate — allowBR van CKEditor. De oudere key cma_htmledit_allowBR betekent het omgekeerde en wordt omgedraaid gelezen.'],

        // ---- Dashboard & client ----
        'dashboard_stats_days' => ['env' => 'DASHBOARD_STATS_DAYS', 'type' => 'int', 'default' => 7, 'min' => 1, 'max' => 90, 'group' => 'dashboard',
            'label' => 'Periode dashboardstatistieken (dagen)', 'hint' => 'Over hoeveel dagen gebruik, fouten en formulieren worden geteld.',
            'doc' => 'api/dashboard_stats.php — venster van de activiteits-, fouten- en formulierkaarten.'],
        'dashboard_notfound_days' => ['env' => 'DASHBOARD_NOTFOUND_DAYS', 'type' => 'int', 'default' => 14, 'min' => 1, 'max' => 90, 'group' => 'dashboard',
            'label' => 'Periode 404-grafiek (dagen)', 'hint' => 'Hoe ver de grafiek met niet-gevonden pagina\'s terugkijkt.',
            'doc' => 'api/dashboard_stats.php — venster van de 404-kaart.'],
        'perf_client_batch_size' => ['env' => 'PERF_CLIENT_BATCH_SIZE', 'type' => 'int', 'default' => 20, 'min' => 1, 'max' => 500, 'group' => 'dashboard', 'client' => 'perfBatchSize',
            'label' => 'Meetpunten per verzending', 'hint' => 'Hoeveel browsermetingen in één keer naar de server gaan.',
            'doc' => 'cma/assets/js/perf-logger.js — batchgrootte van de browsermetingen.'],
        'perf_client_batch_interval' => ['env' => 'PERF_CLIENT_BATCH_INTERVAL', 'type' => 'int', 'default' => 5000, 'min' => 500, 'max' => 60000, 'group' => 'dashboard', 'client' => 'perfBatchInterval',
            'label' => 'Verzendinterval metingen (ms)', 'hint' => 'Hoe vaak de browser verzamelde metingen doorstuurt.',
            'doc' => 'cma/assets/js/perf-logger.js — interval van de verzending.'],
        'perf_client_max_queue' => ['env' => 'PERF_CLIENT_MAX_QUEUE', 'type' => 'int', 'default' => 200, 'min' => 20, 'max' => 5000, 'group' => 'dashboard', 'client' => 'perfMaxQueue',
            'label' => 'Max. metingen in wachtrij', 'hint' => 'Bovengrens zodat een trage server het geheugen niet volloopt.',
            'doc' => 'cma/assets/js/perf-logger.js — wachtrijlimiet.'],
        'table_filter_max_checkboxes' => ['env' => 'TABLE_FILTER_MAX_CHECKBOXES', 'type' => 'int', 'default' => 30, 'min' => 5, 'max' => 500, 'group' => 'dashboard', 'client' => 'tableFilterMaxCheckboxes',
            'label' => 'Max. aanvinkbare filterwaarden', 'hint' => 'Daarboven wordt het kolomfilter een vrije-tekstzoekveld.',
            'doc' => 'lib-table — unieke waarden waarboven een kolomfilter een tekstveld wordt.'],

        // ---- Cache ----
        'cache_default_ttl' => ['env' => 'CACHE_DEFAULT_TTL', 'type' => 'int', 'default' => 86400, 'min' => 60, 'max' => 2592000, 'group' => 'cache',
            'label' => 'Standaard cachetijd (s)', 'hint' => 'Levensduur van een cache-item zonder eigen tijd, en de browsercache van formulierdefinities.',
            'doc' => 'Cache::set() zonder eigen ttl, en de browsercache van formulierdefinities (form.php). Seconden.'],
        'list_cache_ttl' => ['env' => 'LIST_CACHE_TTL', 'type' => 'int', 'default' => 60, 'min' => 0, 'max' => 86400, 'group' => 'cache', 'app' => 'list_cache_ttl',
            'label' => 'Lijstcache (s)', 'hint' => 'Hoe lang een lijstresultaat hergebruikt wordt, op de server en in de browser. 0 = uit.',
            'doc' => 'ListService (servercache van lijstresultaten) en form_api.php (browsercache van ongefilterde lijsten). 0 = uit.'],
        'lookup_cache_ttl' => ['env' => 'LOOKUP_CACHE_TTL', 'type' => 'int', 'default' => 1800, 'min' => 0, 'max' => 86400, 'group' => 'cache',
            'label' => 'Kolomdefinitiecache (s)', 'hint' => 'Browsercache van de kolomdefinities van lijsten. Keuzelijsten en checklists komen niet uit de browsercache: een nieuwe optie moet meteen zichtbaar zijn.',
            'doc' => 'form_api.php: browsercache van kolomdefinities (action=columns). Keuzelijsten en checklists (combo, combos, checklist) krijgen Cache-Control: private, no-cache.'],
        'api_cache_ttl' => ['env' => 'API_CACHE_TTL', 'type' => 'int', 'default' => 300, 'min' => 0, 'max' => 86400, 'group' => 'cache',
            'label' => 'Overige API-cache (s)', 'hint' => 'Browsercache voor de overige API-antwoorden van het CMA.',
            'doc' => 'form_api.php setCacheHeaders(): de overige API-antwoorden.'],
        'asset_cache_days' => ['env' => 'ASSET_CACHE_DAYS', 'type' => 'int', 'default' => 28, 'min' => 1, 'max' => 365, 'group' => 'cache',
            'label' => 'Bundels in browsercache (dagen)', 'hint' => 'Hoe lang JavaScript- en CSS-bundels in de browser blijven; een nieuwe versie krijgt een nieuwe URL, dus dit mag lang.',
            'doc' => 'minify.php: browsercache van de JS/CSS-bundels. Een nieuwe versie krijgt een nieuwe URL, dus dit mag lang.'],

        // ---- Cache-opslag (Cache falls back to the app.php keys of older sites) ----
        'cache_enabled' => ['env' => 'CACHE_ENABLED', 'type' => 'bool', 'default' => true, 'group' => 'cache_backend', 'app' => 'cma_caching',
            'label' => 'Cache aan', 'hint' => 'Uit alleen bij het opsporen van verouderde gegevens.',
            'doc' => 'Cache — master-schakelaar van de cachelaag.'],
        'cache_backend' => ['env' => 'CACHE_BACKEND', 'type' => 'select', 'default' => 'auto', 'group' => 'cache_backend', 'app' => 'cache_backend',
            'options' => ['auto' => 'Automatisch (Redis, anders APCu, anders bestanden)', 'redis' => 'Redis', 'apcu' => 'APCu', 'file' => 'Bestanden'],
            'label' => 'Cache-opslag', 'hint' => 'Een wijziging vraagt een recycle van de app-pool.',
            'doc' => 'Cache — welke backend; auto kiest Redis, anders APCu, anders bestanden.'],
        'cache_directory' => ['env' => 'CACHE_DIRECTORY', 'type' => 'text', 'default' => '', 'group' => 'cache_backend', 'app' => 'cache_directory',
            'label' => 'Cachemap', 'hint' => 'Map voor de bestandscache. Leeg = de tijdelijke map van de server.',
            'doc' => 'Cache (bestandsbackend) en de cache-leegmaker. Leeg = sys_get_temp_dir()/cma_cache.'],
        'opcache_revalidate_freq' => ['env' => 'OPCACHE_REVALIDATE_FREQ', 'type' => 'int', 'default' => -1, 'min' => -1, 'max' => 3600, 'group' => 'cache_backend',
            'label' => 'Controle op gewijzigde PHP (s)', 'hint' => 'Hoe vaak OPcache kijkt of een PHP-bestand veranderd is. -1 = automatisch: 60 op acceptatie en productie, elders de waarde van php.ini.',
            'doc' => 'Opcache::stelControleIn(): opcache.revalidate_freq voor dit verzoek. Een deploy en Cache leegmaken verversen gewijzigde scripts zelf (Opcache::ververs()).'],
        'redis_host' => ['env' => 'REDIS_HOST', 'type' => 'text', 'default' => '127.0.0.1', 'group' => 'cache_backend', 'app' => 'redis_host',
            'label' => 'Redis-server', 'hint' => 'Hostnaam of IP.', 'doc' => 'Cache (Redis-backend) en de cache-leegmaker.'],
        'redis_port' => ['env' => 'REDIS_PORT', 'type' => 'int', 'default' => 6379, 'min' => 1, 'max' => 65535, 'group' => 'cache_backend', 'app' => 'redis_port',
            'label' => 'Redis-poort', 'hint' => 'Standaard 6379.', 'doc' => 'Cache (Redis-backend) en de cache-leegmaker.'],
        'redis_timeout' => ['env' => 'REDIS_TIMEOUT', 'type' => 'float', 'default' => 2.5, 'min' => 0.1, 'max' => 30, 'group' => 'cache_backend', 'app' => 'redis_timeout',
            'label' => 'Redis-time-out (s)', 'hint' => 'Wachttijd op de verbinding.', 'doc' => 'Cache (Redis-backend): verbindingstime-out in seconden.'],
        'redis_password' => ['env' => 'REDIS_PASSWORD', 'type' => 'secret', 'default' => '', 'group' => 'cache_backend', 'app' => 'redis_password',
            'label' => 'Redis-wachtwoord', 'hint' => 'Wordt niet getoond. Leeg = geen authenticatie.', 'doc' => 'Cache (Redis-backend).'],
        'redis_database' => ['env' => 'REDIS_DATABASE', 'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 15, 'group' => 'cache_backend', 'app' => 'redis_database',
            'label' => 'Redis-database', 'hint' => 'Nummer om meerdere sites op één server te scheiden.', 'doc' => 'Cache (Redis-backend).'],
        'redis_prefix' => ['env' => 'REDIS_PREFIX', 'type' => 'text', 'default' => 'cma_', 'group' => 'cache_backend', 'app' => 'redis_prefix',
            'label' => 'Redis-sleutelvoorvoegsel', 'hint' => 'Voorkomt botsingen tussen sites op dezelfde Redis.', 'doc' => 'Cache (Redis-backend).'],

        // ---- Time-outs ----
        'db_connect_timeout' => ['env' => 'DB_CONNECT_TIMEOUT', 'type' => 'int', 'default' => 10, 'min' => 1, 'max' => 300, 'group' => 'timeouts',
            'label' => 'Databaseverbinding (s)', 'hint' => 'Wachttijd op het openen van een databaseverbinding.',
            'doc' => 'Database: seconden wachten op een databaseverbinding (PDO::ATTR_TIMEOUT).'],
        'db_query_timeout' => ['env' => 'DB_QUERY_TIMEOUT', 'type' => 'int', 'default' => 1000, 'min' => 1, 'max' => 86400, 'group' => 'timeouts',
            'label' => 'Query (s)', 'hint' => 'Maximale looptijd van één query op MySQL en SQL Server.',
            'doc' => 'Database: maximale looptijd van een query op MySQL (max_execution_time) en SQL Server (SQLSRV_ATTR_QUERY_TIMEOUT).'],
        'db_unicode_codes' => ['env' => 'DB_UNICODE_CODES', 'type' => 'bool', 'default' => false, 'group' => 'timeouts', 'app' => 'db_unicode_codes',
            'label' => 'Tekens buiten Windows-1252 als code', 'hint' => 'Alleen MS Access via ODBC. Aan: letters zoals ı en ş worden als &#305; opgeslagen en bij lezen weer de letter; uit: ze worden een vraagteken. Niet meer uitzetten als er al codes in de database staan.',
            'doc' => 'Database::encodeForOdbc() en Database::fromOdbc(): codeert tekens buiten Windows-1252 als &#NNN; bij schrijven en zet ze bij lezen terug. Standaard uit; ook via app.php db_unicode_codes.'],
        'db_persistent_write_pause' => ['env' => 'DB_PERSISTENT_WRITE_PAUSE', 'type' => 'int', 'default' => 15, 'min' => 0, 'max' => 600, 'group' => 'timeouts',
            'label' => 'Pauze na een schrijfactie (seconden)', 'hint' => 'Zo lang na een schrijfactie op een Access-bestand opent een verzoek een verse verbinding in plaats van de persistente, zodat het de nieuwe waarde ziet. Access ververst zijn leescache na ongeveer 5 seconden (gemeten tot bijna 8); kleiner dan 10 is niet veilig.',
            'doc' => 'Database::usePersistentConnection(): seconden sinds de schrijfstempel (Database::noteWrite(), AccessPdo) waarin een Access-bestand vers geopend wordt.'],
        'db_engine_hold' => ['env' => 'DB_ENGINE_HOLD', 'type' => 'bool', 'default' => true, 'group' => 'timeouts',
            'label' => 'Access-engine geladen houden', 'hint' => 'Alleen MS Access zonder persistente verbinding (vlak na een schrijfactie, of tijdens onderhoud). Aan: één blijvende verbinding met een leeg hulpbestand (in de tijdelijke map) houdt de engine geladen, zodat openen en sluiten van de database per request geen ~800 ms meer kost. De database zelf wordt nog steeds per request vers geopend.',
            'doc' => 'Database::holdAccessEngine(): persistente PDO naar Database::engineHoldFile() in sys_get_temp_dir() (kopie van src/resources/access-engine.mdb) vóór de eerste niet-persistente Access-verbinding van een request. Niet tijdens onderhoud (maintenance.flag).'],
        'http_timeout' => ['env' => 'HTTP_TIMEOUT', 'type' => 'int', 'default' => 30, 'min' => 1, 'max' => 600, 'group' => 'timeouts',
            'label' => 'HTTP-aanroepen (s)', 'hint' => 'Uitgaande HTTP-aanroepen van de site (koppelingen, feeds).',
            'doc' => 'HttpClient: uitgaande GET/POST zonder eigen time-out.'],
        'http_download_timeout' => ['env' => 'HTTP_DOWNLOAD_TIMEOUT', 'type' => 'int', 'default' => 60, 'min' => 1, 'max' => 3600, 'group' => 'timeouts',
            'label' => 'HTTP-downloads (s)', 'hint' => 'Uitgaande downloads van bestanden.',
            'doc' => 'HttpClient::downloadFile().'],
        'llm_timeout' => ['env' => 'LLM_TIMEOUT', 'type' => 'int', 'default' => 90, 'min' => 5, 'max' => 3600, 'group' => 'timeouts',
            'label' => 'LLM-aanroepen (s)', 'hint' => 'Tekstaanroepen naar het taalmodel; beeldanalyse krijgt het dubbele.',
            'doc' => 'Llm: tekstaanroepen; beeldanalyse krijgt het dubbele.'],
        'process_timeout' => ['env' => 'PROCESS_TIMEOUT', 'type' => 'int', 'default' => 300, 'min' => 10, 'max' => 86400, 'group' => 'timeouts',
            'label' => 'Achtergrondprocessen (s)', 'hint' => 'Maximale looptijd van een proces dat het CMA start (tests, conversies).',
            'doc' => 'Services\\ProcessRunner: achtergrondprocessen die het CMA start.'],

        // ---- SSO (the older sso_*/cma_sso_* keys in app.php remain the fallback) ----
        'sso_enabled' => ['env' => 'SSO_ENABLED', 'type' => 'bool', 'default' => false, 'group' => 'sso', 'app' => 'cma_sso_enabled',
            'label' => 'Inloggen via SSO', 'hint' => 'Toont de SSO-knop op het inlogscherm.', 'doc' => 'SsoService::isEnabled().'],
        'sso_force' => ['env' => 'CMA_SSO_FORCE', 'type' => 'bool', 'default' => false, 'group' => 'sso', 'app' => 'cma_force_sso',
            'label' => 'SSO verplicht', 'hint' => 'Alleen het CMA: geen wachtwoordformulier; niet-ingelogd gaat meteen naar de IdP, na uitloggen met prompt=login. (De front-end heeft een eigen schakelaar.)', 'doc' => 'SsoService::isForced().'],
        'sso_idp_url' => ['env' => 'SSO_IDP_URL', 'type' => 'text', 'default' => '', 'group' => 'sso', 'app' => ['sso_idp_url', 'sso_idp_conn'],
            'label' => 'Adres identity provider', 'hint' => 'Basis-URL van de SSO-server, zonder afsluitende slash.', 'doc' => 'SsoService — basis-URL van de IdP.'],
        'sso_authorize_endpoint' => ['env' => 'SSO_AUTHORIZE_ENDPOINT', 'type' => 'text', 'default' => 'oauth2/authorize', 'group' => 'sso', 'app' => 'sso_idp_authendpoint',
            'label' => 'Autorisatie-pad', 'hint' => 'Pad achter het IdP-adres waar de gebruiker naartoe wordt gestuurd.', 'doc' => 'SsoService — authorize endpoint.'],
        'sso_token_endpoint' => ['env' => 'SSO_TOKEN_ENDPOINT', 'type' => 'text', 'default' => 'oauth2/token', 'group' => 'sso', 'app' => 'sso_idp_tokenendpoint',
            'label' => 'Token-pad', 'hint' => 'Pad waar de code voor een token wordt ingewisseld.', 'doc' => 'SsoService — token endpoint.'],
        'sso_client_id' => ['env' => 'SSO_CLIENT_ID', 'type' => 'text', 'default' => '', 'group' => 'sso', 'app' => 'sso_client_id',
            'label' => 'Client-ID', 'hint' => 'Door de identity provider uitgegeven applicatie-ID.', 'doc' => 'SsoService — OAuth client id.'],
        'sso_client_secret' => ['env' => 'SSO_CLIENT_SECRET', 'type' => 'secret', 'default' => '', 'group' => 'sso', 'app' => 'sso_client_secret',
            'label' => 'Client-secret', 'hint' => 'Wordt niet getoond. Leeg laten houdt de huidige waarde.', 'doc' => 'SsoService — OAuth client secret.'],
        'sso_scope' => ['env' => 'SSO_SCOPE', 'type' => 'text', 'default' => 'openid', 'group' => 'sso', 'app' => 'sso_login_scope',
            'label' => 'Scope', 'hint' => 'Welke gegevens worden opgevraagd, spatie-gescheiden.', 'doc' => 'SsoService — OAuth scope.'],
        'sso_response_type' => ['env' => 'SSO_RESPONSE_TYPE', 'type' => 'text', 'default' => 'code', 'group' => 'sso', 'app' => 'sso_login_type',
            'label' => 'Response type', 'hint' => 'Vrijwel altijd code.', 'doc' => 'SsoService — response_type.'],
        'sso_prompt' => ['env' => 'SSO_PROMPT', 'type' => 'text', 'default' => 'login', 'group' => 'sso', 'app' => 'sso_login_prompt',
            'label' => 'Prompt-gedrag', 'hint' => 'login dwingt opnieuw inloggen af, none gebruikt een bestaande sessie.', 'doc' => 'SsoService — prompt-parameter.'],
        'sso_grant_type' => ['env' => 'SSO_GRANT_TYPE', 'type' => 'text', 'default' => 'authorization_code', 'group' => 'sso', 'app' => 'sso_grand_type',
            'label' => 'Grant type', 'hint' => 'Vrijwel altijd authorization_code.', 'doc' => 'SsoService — grant_type (de oudere app.php-key heet sso_grand_type).'],
        'sso_client_base_url' => ['env' => 'SSO_CLIENT_BASE_URL', 'type' => 'text', 'default' => '', 'group' => 'sso', 'app' => 'sso_client_base_url',
            'label' => 'Basis-URL van deze site', 'hint' => 'Leeg = afleiden uit het verzoek. Vullen bij een reverse proxy.', 'doc' => 'SsoService — basis voor de redirect-URI.'],
        'sso_callback_url' => ['env' => 'CMA_SSO_CALLBACK_URL', 'type' => 'text', 'default' => 'cma/sso_callback.php', 'group' => 'sso', 'app' => 'cma_sso_callback_url',
            'label' => 'Callback-pad', 'hint' => 'Alleen het CMA (de front-end heeft SSO_CALLBACK_URL). Moet exact overeenkomen met de redirect-URI bij de identity provider; een voorloop-slash mag.', 'doc' => 'SsoService — callback-pad.'],
        'sso_provider_name' => ['env' => 'SSO_PROVIDER_NAME', 'type' => 'text', 'default' => 'SSO login', 'group' => 'sso', 'app' => 'sso_provider_name',
            'label' => 'Naam op de inlogknop', 'hint' => 'Bijvoorbeeld "Inloggen met Microsoft".', 'doc' => 'SsoService — label van de SSO-knop.'],

        // ---- Overig ----
        'cma_monitoring' => ['env' => 'CMA_MONITORING', 'type' => 'bool', 'default' => false, 'group' => 'misc', 'app' => 'cma_monitoring',
            'label' => 'Wijzigingen bijhouden', 'hint' => 'Legt per record vast wie wat wanneer heeft aangepast (CMA Monitoring).',
            'doc' => 'FormDataProvider::logMonitoring() — schrijft tblCMAMonitoring bij elke save en delete.'],
        'cron_tasks_dir' => ['env' => 'CRON_TASKS_DIR', 'type' => 'text', 'default' => 'src/admin/tasks', 'group' => 'misc',
            'label' => 'Map met geplande taken', 'hint' => 'Vanaf de root van de site: één klassebestand per taak (Geplande taken).',
            'doc' => 'Cma\\Cron\\Scheduler::forSite() — de taken die cma/cron.php elke minuut nakijkt.'],

        // ---- Foutweergave ----
        'force_debug' => ['env' => 'FORCE_DEBUG', 'type' => 'flag', 'default' => false, 'group' => 'debug',
            'label' => 'Fouten tonen op productie', 'hint' => 'Toont foutdetails aan iedere bezoeker, ook op productie. Alleen tijdelijk aanzetten; beheerders zien de details altijd al.',
            'doc' => 'Bootstrap — 1 houdt verbose errors aan, ook op P.'],
        'cma_debug' => ['env' => 'CMA_DEBUG', 'type' => 'flag', 'default' => false, 'group' => 'debug',
            'label' => 'CMA-debugmodus voor iedereen', 'hint' => 'Zet de debugmodus van het CMA voor alle gebruikers aan (console-logging, debug-overlay). Alleen voor jezelf: groep Ontwikkelaar hieronder.',
            'doc' => 'cma/bootstrap.inc — 1 zet de CMA-debugmodus aan (constante CMA_DEBUG_MODE, gebruikt door de front-end-logging). Los van FORCE_DEBUG: dit gaat over de CMA-UI, niet over PHP-foutweergave.'],

        // ---- LLM ----
        'llm_provider' => ['env' => 'LLM_PROVIDER', 'type' => 'select', 'default' => '', 'optional' => true, 'group' => 'llm',
            'options' => ['ollama' => 'Ollama / lokaal', 'anthropic' => 'Anthropic', 'openai' => 'OpenAI'], 'placeholder' => 'Automatisch (uit adres of sleutel)',
            'label' => 'LLM-aanbieder', 'hint' => 'Leeg = automatisch afleiden uit het adres of de sleutel.',
            'doc' => 'Llm — welke aanbieder; leeg = afleiden uit LLM_URL/LLM_KEY. Zie het LLM-topic.'],
        'llm_url' => ['env' => 'LLM_URL', 'type' => 'text', 'default' => '', 'group' => 'llm',
            'label' => 'LLM-adres', 'hint' => 'Endpoint van een lokale Ollama of LM Studio, bijv. http://localhost:11434/api/generate.',
            'doc' => 'Llm — endpoint van een lokaal model; leeg = gehoste aanbieder.'],
        'llm_model' => ['env' => 'LLM_MODEL', 'type' => 'text', 'default' => '', 'group' => 'llm',
            'label' => 'Model', 'hint' => 'Modelnaam bij de gekozen aanbieder. Leeg = het standaardmodel van de aanbieder.',
            'doc' => 'Llm — modelnaam; leeg = standaardmodel per aanbieder.'],
        'llm_key' => ['env' => 'LLM_KEY', 'type' => 'secret', 'default' => '', 'group' => 'llm',
            'label' => 'API-sleutel LLM', 'hint' => 'Wordt niet getoond. Nodig bij Anthropic of OpenAI.',
            'doc' => 'Llm — API-sleutel van de gehoste aanbieder; valt terug op OCR_VISION_KEY bij dezelfde aanbieder.'],
        'llm_fallback_model' => ['env' => 'LLM_FALLBACK_MODEL', 'type' => 'text', 'default' => 'claude-haiku-4-5', 'group' => 'llm',
            'label' => 'Terugvalmodel', 'hint' => 'Gebruikt als het lokale model onbereikbaar is.',
            'doc' => 'Llm/tools_llm — model bij de terugval naar Anthropic als het lokale model niet antwoordt.'],
        'llm_vision_model' => ['env' => 'LLM_VISION_MODEL', 'type' => 'text', 'default' => '', 'group' => 'llm',
            'label' => 'Model voor afbeeldingen', 'hint' => 'Een tekstmodel leest geen plaatjes; hier een multimodaal model. Leeg = zelfde als Model.',
            'doc' => 'Llm — model voor beeldanalyse; leeg = LLM_MODEL.'],
        'llm_models_dir' => ['env' => 'LLM_MODELS_DIR', 'type' => 'text', 'default' => '', 'group' => 'llm',
            'label' => 'Map met lokale modellen', 'hint' => 'Waar de analysetool naar modelbestanden zoekt. Leeg = C:\\llama\\models of ~/llama-models.',
            'doc' => 'tools/llm_analyse.php — map met lokale modelbestanden.'],
        'ocr_vision_provider' => ['env' => 'OCR_VISION_PROVIDER', 'type' => 'select', 'default' => 'anthropic', 'group' => 'llm',
            'options' => ['anthropic' => 'Anthropic', 'openai' => 'OpenAI'],
            'label' => 'OCR-aanbieder', 'hint' => 'Bepaalt of de OCR-sleutel ook voor de LLM gebruikt mag worden.',
            'doc' => 'Llm — aanbieder van de OCR-sleutel; bij dezelfde aanbieder dient OCR_VISION_KEY als LLM-sleutel.'],
        'ocr_vision_key' => ['env' => 'OCR_VISION_KEY', 'type' => 'secret', 'default' => '', 'group' => 'llm',
            'label' => 'API-sleutel OCR', 'hint' => 'Wordt niet getoond.',
            'doc' => 'Llm — sleutel voor beeldanalyse/OCR; hergebruikt als LLM-sleutel bij dezelfde aanbieder.'],

        // ---- Deploy (read by /deploy.php with its own env reader; the screen writes the same file) ----
        'deploy_secret' => ['env' => 'DEPLOY_SECRET', 'type' => 'secret', 'default' => '', 'group' => 'deploy',
            'label' => 'Deploy-secret', 'hint' => 'Wordt niet getoond. Dezelfde waarde als in de GitHub-webhook.',
            'doc' => '/deploy.php — HMAC-secret van de webhook. Zie het deployment-topic.'],
        'deploy_branch' => ['env' => 'DEPLOY_BRANCH', 'type' => 'text', 'default' => 'main', 'group' => 'deploy',
            'label' => 'Branch', 'hint' => 'Welke branch deze site uitrolt.', 'doc' => '/deploy.php — alleen pushes naar deze branch worden uitgerold.'],
        'deploy_site_root' => ['env' => 'DEPLOY_SITE_ROOT', 'type' => 'text', 'default' => '', 'group' => 'deploy',
            'label' => 'Siteroot', 'hint' => 'Git-werkmap. Leeg = de map waar deploy.php staat.', 'doc' => '/deploy.php — git-werkmap; leeg = de map van deploy.php.'],
        'deploy_pipeline' => ['env' => 'DEPLOY_PIPELINE', 'type' => 'text', 'default' => '', 'group' => 'deploy',
            'label' => 'Eigen deploy-stappen', 'hint' => 'Puntkomma-gescheiden commando\'s; {branch} wordt vervangen. Leeg = git pull --ff-only origin {branch}. Zet hier geen wachtwoorden in.',
            'doc' => '/deploy.php — commando\'s in plaats van de standaard pull.'],
        'deploy_run_tests' => ['env' => 'DEPLOY_RUN_TESTS', 'type' => 'text', 'default' => '', 'group' => 'deploy',
            'label' => 'Testcommando', 'hint' => 'Draait vóór de recycle; een rode test blokkeert de deploy. Leeg = geen tests.',
            'doc' => '/deploy.php — commando na pull/composer, vóór de recycle.'],
        'deploy_migrate' => ['env' => 'DEPLOY_MIGRATE', 'type' => 'flag', 'default' => true, 'group' => 'deploy',
            'label' => 'Migraties automatisch draaien', 'hint' => 'Uit = zelf toepassen via Beheer → Migraties.',
            'doc' => '/deploy.php — draait cma/migrate.php na een geslaagde deploy.'],
        'deploy_migrate_backup' => ['env' => 'DEPLOY_MIGRATE_BACKUP', 'type' => 'flag', 'default' => true, 'group' => 'deploy',
            'label' => 'Back-up vóór migreren', 'hint' => 'Maakt een databasekopie voordat een migratie draait.',
            'doc' => '/deploy.php — back-up van de databases vóór de migraties.'],
        'deploy_composer_update' => ['env' => 'DEPLOY_COMPOSER_UPDATE', 'type' => 'list', 'default' => ['stenversonline/platform'], 'group' => 'deploy',
            'label' => 'Pakketten bijwerken', 'hint' => 'Komma-gescheiden Composer-pakketten die bij elke deploy worden geüpdatet; "install" = composer install volgens de lock.',
            'doc' => '/deploy.php — pakketten voor composer update; de waarde install kiest composer install.'],
        'deploy_composer_clear_cache' => ['env' => 'DEPLOY_COMPOSER_CLEAR_CACHE', 'type' => 'flag', 'default' => false, 'group' => 'deploy',
            'label' => 'Composer-cache legen', 'hint' => 'Alleen nodig als updates blijven hangen op oude versies.',
            'doc' => '/deploy.php — composer clear-cache vóór de update.'],
        'deploy_no_reset' => ['env' => 'DEPLOY_NO_RESET', 'type' => 'flag', 'default' => false, 'group' => 'deploy',
            'label' => 'Lokale wijzigingen behouden', 'hint' => 'Slaat de git checkout -- . vóór de pull over.',
            'doc' => '/deploy.php — geen reset van de werkmap vóór de pull.'],
        'deploy_no_pre_pull_touch' => ['env' => 'DEPLOY_NO_PRE_PULL_TOUCH', 'type' => 'flag', 'default' => false, 'group' => 'deploy',
            'label' => 'Geen recycle vóór de pull', 'hint' => 'Alleen op servers zonder bestandsvergrendeling.',
            'doc' => '/deploy.php — sla de app-pool-recycle vóór de pull over.'],
        'deploy_no_maintenance' => ['env' => 'DEPLOY_NO_MAINTENANCE', 'type' => 'flag', 'default' => false, 'group' => 'deploy',
            'label' => 'Geen onderhoudspagina tijdens deploy', 'hint' => 'Bezoekers zien dan half-bijgewerkte code.',
            'doc' => '/deploy.php — geen maintenance.flag tijdens de deploy.'],
        'deploy_recycle_touch' => ['env' => 'DEPLOY_RECYCLE_TOUCH', 'type' => 'text', 'default' => '', 'group' => 'deploy',
            'label' => 'Bestand voor app-pool recycle', 'hint' => 'Wordt na een geslaagde deploy aangeraakt. Leeg = web.config in de siteroot.',
            'doc' => '/deploy.php — bestand dat na succes wordt aangeraakt (IIS-recycle); leeg = web.config.'],
        'deploy_post_hook' => ['env' => 'DEPLOY_POST_HOOK', 'type' => 'text', 'default' => '', 'group' => 'deploy',
            'label' => 'Script na deploy', 'hint' => 'PHP-bestand dat na een geslaagde deploy wordt ingeladen.',
            'doc' => '/deploy.php — PHP-bestand na een geslaagde deploy.'],
        'deploy_log_file' => ['env' => 'DEPLOY_LOG_FILE', 'type' => 'text', 'default' => '', 'group' => 'deploy',
            'label' => 'Pad deploy-log', 'hint' => 'Leeg = .logs/deploy/deploy.log in de siteroot.',
            'doc' => '/deploy.php en DeployHealth — logbestand; leeg = .logs/deploy/deploy.log.'],

        // ---- Integraties ----
        'google_oauth_client_id' => ['env' => 'GOOGLE_OAUTH_CLIENT_ID', 'type' => 'text', 'default' => '', 'group' => 'integrations',
            'label' => 'Google client-ID', 'hint' => 'Voor inloggen met een Google-account. Leeg = Google-login uit.',
            'doc' => 'GoogleOAuth — zonder ID en secret is Google-login uit; de oudere GOOGLE_CLIENT_ID werkt als terugval.'],
        'google_oauth_client_secret' => ['env' => 'GOOGLE_OAUTH_CLIENT_SECRET', 'type' => 'secret', 'default' => '', 'group' => 'integrations',
            'label' => 'Google client-secret', 'hint' => 'Wordt niet getoond.', 'doc' => 'GoogleOAuth — de oudere GOOGLE_CLIENT_SECRET werkt als terugval.'],
        'google_api_key' => ['env' => 'GOOGLE_API_KEY', 'type' => 'secret', 'default' => '', 'group' => 'integrations', 'app' => 'Google_api_key',
            'label' => 'Google Maps-sleutel', 'hint' => 'Wordt niet getoond. Voor geocoderen en routeberekening.', 'doc' => 'library/lib_geocode.inc — geocoding en routes.'],
        'allowed_external_url' => ['env' => 'ALLOWED_EXTERNAL_URL', 'type' => 'text', 'default' => '', 'group' => 'integrations', 'app' => 'allowed_external_url',
            'label' => 'Toegestaan extern adres', 'hint' => 'Alleen URL\'s die dit bevatten mogen als externe module worden opgehaald. Leeg = geen beperking.',
            'doc' => 'library/lib_externhtml.inc — beperking op externe module-URL\'s.'],
        'nodejs_path' => ['env' => 'NODEJS_PATH', 'type' => 'text', 'default' => '', 'group' => 'integrations',
            'label' => 'Pad naar Node.js', 'hint' => 'Nodig op IIS, waar PATH niet is ingesteld; bijv. C:/Program Files/nodejs.',
            'doc' => 'tools_testrunner.php — zonder deze map kan de Cypress-runner op IIS niet starten.'],
        'db_type' => ['env' => 'DB_TYPE', 'type' => 'select', 'default' => 'mysql', 'group' => 'integrations',
            'options' => ['mysql' => 'MySQL / MariaDB', 'pgsql' => 'PostgreSQL', 'sqlserver' => 'SQL Server'],
            'label' => 'Back-up: databasetype', 'hint' => 'Voor mysqldump/pg_dump bij back-ups en herstel van een server-database.',
            'doc' => 'BackupService/tools_backup — welk dump-programma.'],
        'db_host' => ['env' => 'DB_HOST', 'type' => 'text', 'default' => 'localhost', 'group' => 'integrations',
            'label' => 'Back-up: databasehost', 'hint' => 'Server van de te dumpen database.', 'doc' => 'BackupService/tools_backup.'],
        'db_port' => ['env' => 'DB_PORT', 'type' => 'int', 'default' => 0, 'min' => 1, 'max' => 65535, 'optional' => true, 'group' => 'integrations',
            'label' => 'Back-up: poort', 'hint' => 'Leeg = 3306 (MySQL) of 5432 (PostgreSQL).', 'doc' => 'BackupService/tools_backup; leeg = de standaardpoort van het type.'],
        'db_name' => ['env' => 'DB_NAME', 'type' => 'text', 'default' => '', 'group' => 'integrations',
            'label' => 'Back-up: databasenaam', 'hint' => 'Leeg = de naam uit databases.json.', 'doc' => 'BackupService/tools_backup; leeg = de naam uit databases.json.'],
        'db_user' => ['env' => 'DB_USER', 'type' => 'text', 'default' => '', 'group' => 'integrations',
            'label' => 'Back-up: gebruiker', 'hint' => 'Databasegebruiker voor de dump.', 'doc' => 'BackupService/tools_backup.'],
        'db_password' => ['env' => 'DB_PASSWORD', 'type' => 'secret', 'default' => '', 'group' => 'integrations',
            'label' => 'Back-up: wachtwoord', 'hint' => 'Wordt niet getoond.', 'doc' => 'BackupService/tools_backup.'],
    ];

    /** @deprecated Use definitions(); this constant holds the platform entries only. */
    public const DEFINITIONS = self::PLATFORM;

    private const TYPES = ['bool', 'flag', 'int', 'float', 'text', 'secret', 'email', 'list', 'select'];

    /** @var array<string,array>|null merged registry, memoized once extras are known */
    private static ?array $merged = null;

    /** @var array<string,array> */
    private static array $extra = [];

    /** @var array<string,array{caption:string,order:int}> */
    private static array $extraGroups = [];

    /** @var array<string,string> rejected site entries: key => reason */
    private static array $rejected = [];

    private static bool $extrasRegistered = false;

    /**
     * Every setting, platform first, then the site's own. Before the site's
     * extras are registered (early bootstrap), the platform entries.
     *
     * @return array<string,array>
     */
    public static function definitions(): array
    {
        if (!self::$extrasRegistered) {
            return self::PLATFORM;
        }
        if (self::$merged === null) {
            self::$merged = self::PLATFORM + self::$extra;
        }
        return self::$merged;
    }

    /**
     * Groups in display order: slug => ['caption', 'order'].
     *
     * @return array<string,array{caption:string,order:int}>
     */
    public static function groups(): array
    {
        $groups = self::GROUPS + self::$extraGroups;
        uasort($groups, static fn ($a, $b) => $a['order'] <=> $b['order']);
        return $groups;
    }

    /**
     * Register a site's own settings (app.php: settings_extra / settings_groups_extra).
     * Entries that do not fit are skipped and listed in rejectedExtra(), so the
     * documentation topic can show them. Platform keys and env names win.
     *
     * @param  array<string,mixed> $settings
     * @param  array<string,mixed> $groups
     * @return array<string,string> the rejected entries with the reason
     */
    public static function registerExtra(array $settings, array $groups = []): array
    {
        foreach ($groups as $slug => $g) {
            if (is_string($slug) && preg_match('/^[a-z][a-z0-9_]*$/', $slug) && !isset(self::GROUPS[$slug]) && is_array($g) && isset($g['caption'])) {
                self::$extraGroups[$slug] = ['caption' => (string) $g['caption'], 'order' => (int) ($g['order'] ?? 800)];
            }
        }
        $usedEnv = array_map(static fn ($d) => $d['env'], self::PLATFORM + self::$extra);
        foreach ($settings as $key => $def) {
            $reason = self::validateExtra($key, $def, $usedEnv);
            if ($reason !== null) {
                self::$rejected[(string) $key] = $reason;
                continue;
            }
            if (!isset(self::GROUPS[$def['group']]) && !isset(self::$extraGroups[$def['group']])) {
                $def['group'] = 'site';
            }
            $def['hint'] = (string) ($def['hint'] ?? '');
            $def['doc']  = (string) ($def['doc'] ?? $def['hint']);
            self::$extra[$key] = $def;
            $usedEnv[$key] = $def['env'];
        }
        self::$extrasRegistered = true;
        self::$merged = null;
        return self::$rejected;
    }

    /** @return array<string,string> */
    public static function rejectedExtra(): array
    {
        return self::$rejected;
    }

    /** Forget the site's extras (tests). */
    public static function reset(): void
    {
        self::$merged = null;
        self::$extra = [];
        self::$extraGroups = [];
        self::$rejected = [];
        self::$extrasRegistered = false;
    }

    /**
     * Current value of one setting, typed per its definition: the .env
     * variable when set, else $fallback when given, else the app.php key(s)
     * the entry names, else the registry default.
     *
     * @return bool|int|float|string|array
     */
    public static function get(string $key, $fallback = null)
    {
        $def = self::definition($key);
        $raw = EnvFile::value($def['env']);
        if ($raw !== null && trim($raw) !== '') {
            return self::cast($def, $raw);
        }
        if ($fallback !== null) {
            return $fallback;
        }
        $app = self::appValue($def);
        if ($app !== null) {
            return self::cast($def, $app, true);
        }
        return $def['default'];
    }

    /** The value without a .env line: the app.php value if there is one, else the registry default. */
    public static function fallback(string $key)
    {
        $def = self::definition($key);
        $app = self::appValue($def);
        return $app !== null ? self::cast($def, $app, true) : $def['default'];
    }

    /**
     * Would this .env value (the right-hand side of KEY=…, quoted or not) give the same as no line at all? Empty always does (get()
     * treats it as unset); otherwise the typed value is compared with fallback(). Not for deciding whether a line may go: where
     * app.php reads the setting from the .env itself, the fallback is that very line (see isUnchanged()).
     */
    public static function isFallback(string $key, string $envValue): bool
    {
        $def = self::definition($key);
        $raw = EnvFile::parse($def['env'] . '=' . $envValue)[$def['env']] ?? '';
        if (trim($raw) === '') {
            return true;
        }
        return self::cast($def, $raw) == self::fallback($key);
    }

    /**
     * Would writing this .env value (the right-hand side of KEY=…, quoted or not) leave the setting as it is now? Empty is unchanged
     * only when there is no .env line (get() treats empty as unset); otherwise the typed value is compared with get().
     * Systeeminstellingen uses it to leave every setting the admin did not change alone: the line stays as it is, or stays absent.
     * Not compared with fallback(): for many settings app.php reads its value from that same .env line, so a filled-in value would
     * always look like "the default" and its line would be removed.
     */
    public static function isUnchanged(string $key, string $envValue): bool
    {
        $def = self::definition($key);
        $raw = EnvFile::parse($def['env'] . '=' . $envValue)[$def['env']] ?? '';
        if (trim($raw) === '') {
            $current = EnvFile::value($def['env']);
            return $current === null || trim($current) === '';
        }
        return self::cast($def, $raw) == self::get($key);
    }

    /** Where the current value comes from: 'env', 'app' or 'default'. */
    public static function source(string $key): string
    {
        $def = self::definition($key);
        $raw = EnvFile::value($def['env']);
        if ($raw !== null && trim($raw) !== '') {
            return 'env';
        }
        return self::appValue($def) !== null ? 'app' : 'default';
    }

    /** True when the .env variable itself is set (not the app.php fallback). */
    public static function isSet(string $key): bool
    {
        return self::source($key) === 'env';
    }

    /**
     * The settings the browser side needs, as window.CMA.settings: every entry
     * with a 'client' name, cast per type. Secrets are never included.
     *
     * @return array<string,mixed>
     */
    public static function forClient(): array
    {
        $out = [];
        foreach (self::definitions() as $key => $def) {
            if (empty($def['client']) || $def['type'] === 'secret') {
                continue;
            }
            $out[$def['client']] = self::get($key);
        }
        return $out;
    }

    /**
     * A short fingerprint of every setting's current value (secrets left out). A cached page that has settings baked in
     * (the form templates of FormTemplate: CMA.settings and the editor config) carries it and is made again when it differs,
     * so a changed .env or app.php reaches the forms without emptying the cache.
     */
    public static function fingerprint(): string
    {
        $waarden = [];
        foreach (self::definitions() as $key => $def) {
            if (($def['type'] ?? '') === 'secret') {
                continue;
            }
            $waarden[$key] = self::get($key);
        }
        return substr(md5((string) json_encode($waarden)), 0, 12);
    }

    /** The script tag that injects forClient() into a page. */
    public static function clientScript(): string
    {
        return '<script>window.CMA=window.CMA||{};window.CMA.settings='
            . json_encode(self::forClient(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
            . ';</script>';
    }

    // ---- internals -------------------------------------------------------------

    /** @return array<string,mixed> */
    private static function definition(string $key): array
    {
        $def = self::definitions()[$key] ?? null;
        if ($def === null) {
            throw new \InvalidArgumentException("Unknown system setting: $key");
        }
        return $def;
    }

    /** The first non-empty app.php value the entry names, or null. */
    private static function appValue(array $def): ?string
    {
        if (empty($def['app']) || !isset($GLOBALS['Application'])) {
            return null;
        }
        foreach ((array) $def['app'] as $appKey) {
            $v = Application::get($appKey, null);
            if ($v === null || $v === '') {
                continue;
            }
            if (is_bool($v)) {
                return $v ? '1' : '0'; // an explicit false in app.php is a value, not "unset"
            }
            if (is_array($v)) {
                return implode(',', $v);
            }
            return (string) $v;
        }
        return null;
    }

    /**
     * @param  array<string,mixed> $def
     * @return bool|int|float|string|array
     */
    private static function cast(array $def, string $raw, bool $fromApp = false)
    {
        switch ($def['type']) {
            case 'bool':
                $b = filter_var($raw, FILTER_VALIDATE_BOOLEAN);
                return ($fromApp && !empty($def['app_invert'])) ? !$b : $b;
            case 'flag':
                return trim($raw) === '1';
            case 'int':
                return max($def['min'], min($def['max'], (int) $raw));
            case 'float':
                return max((float) $def['min'], min((float) $def['max'], (float) $raw));
            case 'list':
                $items = array_values(array_filter(array_map('trim', explode(',', $raw)), 'strlen'));
                return ($def['item'] ?? 'text') === 'int' ? array_map('intval', $items) : $items;
            case 'select':
                $v = trim($raw);
                return array_key_exists($v, $def['options'] ?? []) ? $v : $def['default'];
            default:
                return trim($raw);
        }
    }

    /**
     * @param mixed $key
     * @param mixed $def
     * @param array<string,string> $usedEnv
     */
    private static function validateExtra($key, $def, array $usedEnv): ?string
    {
        if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]*$/', $key)) {
            return 'sleutel moet kleine letters, cijfers en _ zijn';
        }
        if (isset(self::PLATFORM[$key])) {
            return 'sleutel bestaat al in het platform';
        }
        if (!is_array($def)) {
            return 'definitie is geen array';
        }
        foreach (['env', 'type', 'default', 'label', 'group'] as $required) {
            if (!array_key_exists($required, $def)) {
                return "'$required' ontbreekt";
            }
        }
        if (!is_string($def['env']) || !preg_match('/^[A-Z][A-Z0-9_]*$/', $def['env'])) {
            return 'env moet HOOFDLETTERS_MET_UNDERSCORES zijn';
        }
        if (in_array($def['env'], $usedEnv, true)) {
            return 'env ' . $def['env'] . ' is al in gebruik';
        }
        if (!in_array($def['type'], self::TYPES, true)) {
            return 'onbekend type ' . (is_scalar($def['type']) ? $def['type'] : '?');
        }
        if (in_array($def['type'], ['int', 'float'], true) && (!isset($def['min']) || !isset($def['max']))) {
            return 'min en max ontbreken';
        }
        if ($def['type'] === 'select' && (empty($def['options']) || !is_array($def['options']))) {
            return 'options ontbreken';
        }
        if ($def['type'] === 'secret' && !empty($def['client'])) {
            return 'een secret hoort niet in de browser';
        }
        return null;
    }
}
