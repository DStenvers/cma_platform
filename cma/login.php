<?php
/**
 * @deprecated This file serves the old menu and preferences/change password 
 */
use App\Library\Application;
use App\Library\Arr;
use App\Library\Cookie;
use App\Library\Database;
use App\Library\Request;
use App\Library\Response;
use App\Library\SQL;
use Cma\SecurityHelper;
use Cma\Wachtwoord;
use Cma\Services\LoginCodeService;
use Cma\Services\Logger;
use Cma\Services\SsoService;

require_once __DIR__ . '/bootstrap.inc';

/**
* Main
* @deprecated See file-level deprecation notice
*/
function main()
{
    global $lang_LoginInvalid, $lang_welcome, $lang_password_change;
    Response::noCache();
    $strError = '';
    $sIPAdres = Request::cloudflareIp() ?: Request::server('REMOTE_HOST', '');
    // App-wide allowlist (old default.asp cma_ip_adresses): with IP-controle on and
    // a list configured, other addresses do not even get the login screen
    $cmaIpList = trim((string)\App\Library\Settings::get('cma_ip_addresses'));
    if (\App\Library\Settings::get('cma_ip_protect') && $cmaIpList !== '' && !Application::get('local', '')) {
        $allowed = array_values(array_filter(array_map('trim', preg_split('/[;,\s]+/', $cmaIpList)), 'strlen'));
        if (!SecurityHelper::ipMatchesAnyPattern($sIPAdres, $allowed)) {
            Response::setStatus(401);
            echo 'Access denied';
            return;
        }
    }
    $blnOK = $sIPAdres == '109.237.208.163' || $sIPAdres == '185.224.89.229';
    // always grant access from the server (given a valid login)
    $strPageAction = Request::query('pageaction', '');
    $blnLoggedIn = false;
    $SQL = null;
    $rs = null;
    $dbconn = null;
    $SQLGroup = null;
    $dummy = null;
    $blnShowForm = true;
    $intUserID = SecurityHelper::getCurrentUserId();

    // Cookie present but no valid session (return visit, not a POST): clear it and show the
    // login form. This prevents redirect loops: login → main → default → login
    if ($intUserID === '' && SecurityHelper::hasSessionCookie() && Request::post('naam', '') == '') {
        SecurityHelper::endSession();
    }

    // SSO verplicht (SSO_ENABLED + CMA_SSO_FORCE): geen wachtwoordlogin. Wie niet is ingelogd,
    // gaat meteen naar de IdP — behalve als er een SSO-fout te tonen is (anders een lus).
    $bSsoForced = SsoService::isEnabled() && SsoService::isForced();
    // SSO down (vlag van de site-taak): geen redirect naar de IdP, de SSO-knop vervalt en de gebruiker
    // kan een inlogcode naar zijn e-mailadres laten sturen (Cma\Services\LoginCodeService).
    // Dezelfde inlogcode is er voor wie zijn wachtwoord kwijt is ("Inloggegevens vergeten?"): een wachtwoord is gehasht
    // (Cma\Wachtwoord) en dus niet op te sturen. Niet bij verplichte SSO die werkt: dan gaat inloggen alleen via de SSO.
    $bSsoDown = SsoService::isDown();
    $strCodeMelding = '';
    $strCodeFout = '';
    $strCodeEmail = '';
    // Na het versturen van een code (en na een mislukte code) staat alleen nog de code in beeld; het e-mailadres gaat verborgen mee.
    $bCodeStap = false;
    $bCodeOpnieuw = false;
    if (($bSsoDown || !$bSsoForced) && $intUserID == '') {
        $strCodeActie = Request::post('actie', '');
        $strCodeEmail = trim((string) Request::post('codeemail', ''));
        if ($strCodeActie === 'logincode_aanvragen') {
            if (!filter_var($strCodeEmail, FILTER_VALIDATE_EMAIL)) {
                // Dezelfde controle als in de browser (type=email, form_valid); de server controleert altijd zelf.
                $strCodeFout = 'Dit is geen geldig e-mailadres.';
            } else {
                LoginCodeService::aanvragen($strCodeEmail, $bSsoDown);
                // Nooit prijsgeven of het adres bestaat.
                $strCodeMelding = 'Als dit e-mailadres bij een gebruiker hoort, hebben we een inlogcode gestuurd. De code is ' . LoginCodeService::GELDIG_MIN . ' minuten geldig.';
                $bCodeStap = true;
            }
        } elseif ($strCodeActie === 'logincode_opnieuw') {
            // Nieuwe code aanvragen: terug naar het e-mailadres, ingevuld met het adres van de vorige aanvraag.
            $bCodeOpnieuw = true;
        } elseif ($strCodeActie === 'logincode_inloggen') {
            $strReden = '';
            $rijCode = LoginCodeService::gebruik($strCodeEmail, (string) Request::post('logincode', ''), $strReden);
            if ($rijCode !== null) {
                LoginCodeService::login($rijCode);
                Logger::info('CMA login met e-mailcode', ['user' => $rijCode['userLogin'], 'sso_down' => $bSsoDown]);
                // Wachtwoord vergeten: meteen een nieuw wachtwoord instellen (password.php vraagt dan niet het oude).
                header('Location: ' . ($bSsoDown ? 'main.php' : 'password.php'));
                exit;
            }
            Logger::warning('CMA login met e-mailcode mislukt', ['reden' => $strReden]);
            $strCodeFout = 'Inloggen met de code is niet gelukt. Controleer de code, of vraag een nieuwe code aan.';
            $bCodeStap = true;
        }
    }
    if ($bSsoForced && !$bSsoDown && $intUserID == '' && Request::query('sso_error', '') === '') {
        Response::noCache();
        header('Location: ' . SsoService::forcedLoginUrl());
        exit;
    }

    $dbconn = Database::getConnection('users');
    // Bij verplichte SSO wordt een geposte naam/wachtwoord genegeerd.
    if (Request::post('naam', '') != '' && !$bSsoForced) {
        // Case-insensitive login lookup
        // Use lower() with PHP fallback for ODBC Access where lower()/lcase() may not work
        $postLogin = strtolower(Request::post('naam', '') ?? '');
        // Bare minimum: only the columns the login itself reads. The preference
        // and debug columns (prefTheme, userGUID, SkipTips, ...) are added by
        // migrations that run AFTER login, so a users database copied from
        // another environment must still be able to log in without them.
        // ... and of those, only the ones this database actually has: a copied
        // users database may even miss userIPAddresses (Access then fails the
        // whole query with "te weinig parameters").
        $gewensteKolommen = ['ID', 'userLogin', 'userPassword', 'userIPAddresses'];
        $kolommen = SecurityHelper::tblUsersKolommen($dbconn, $gewensteKolommen);
        // userGUID gaat mee zodra de kolom er is. Zonder lijkt elke gebruiker een lege GUID te hebben: elke login schreef dan een nieuwe GUID weg en
        // logde daarmee alle andere sessies van dezelfde gebruiker uit (een andere browser, een testrun). Een ontbrekende kolom blijft toegestaan.
        $kolommen = array_merge($kolommen, SecurityHelper::tblUsersKolommen($dbconn, ['userGUID']));
        $SQL = 'select ' . implode(', ', $kolommen) . ' from tblUsers WHERE lower(userLogin)=' . SQL::postString($postLogin);
        $rs = Database::openRS($SQL, $dbconn, adOpenForwardOnly);
        // If lower() fails (ODBC Access), fall back to scanning all users in PHP
        if ($rs !== null && $rs->EOF) {
            $SQL = 'select ' . implode(', ', $kolommen) . ' from tblUsers';
            $rsAll = Database::openRS($SQL, $dbconn, adOpenForwardOnly);
            if ($rsAll !== null) {
                while (!$rsAll->EOF) {
                    if (strtolower($rsAll->fields['userLogin'] ?? '') === $postLogin) {
                        $rs = $rsAll; // found - use this recordset positioned at the match
                        break;
                    }
                    $rsAll->MoveNext();
                }
            }
        }
        // Ook met het e-mailadres (userEMail, dezelfde opzoeking als de inlogcode): wie zijn wachtwoord na een inlogcode instelde,
        // kent vaak alleen zijn adres. Een gebruikersnaam gaat voor.
        $bViaEmail = false;
        if ($rs !== null && $rs->EOF && strpos($postLogin, '@') !== false) {
            $rijEmail = LoginCodeService::zoekGebruiker($postLogin);
            if ($rijEmail !== null) {
                $rs = Database::openRS('select ' . implode(', ', $kolommen) . ' from tblUsers WHERE ID=' . (int) $rijEmail['ID'], $dbconn, adOpenForwardOnly);
                $bViaEmail = true;
            }
        }
        if ($rs === null) {
            $drv = '?';
            try { $drv = $dbconn instanceof \PDO ? $dbconn->getAttribute(\PDO::ATTR_DRIVER_NAME) : 'geen verbinding'; } catch (\Throwable $e) {}
            // Clear, human message that points at the real cause: the 'users'
            // connection in databases.json. A SQLite driver here almost always
            // means the connection wasn't defined and fell through to a local
            // file. Technical detail kept on one line for the operator.
            // Show the real driver message ("Te weinig parameters. Verwacht 2" =
            // missing columns, "kan object niet vinden" = missing table) and the
            // file that was actually opened, so the operator sees WHICH database
            // is wrong instead of guessing from a generic sentence.
            $dbErr = Database::getLastError();
            $aanwezig = SecurityHelper::tblUsersBestaandeKolommen($dbconn);
            $ontbrekend = $aanwezig === null ? [] : array_diff($gewensteKolommen, $kolommen);
            $dsn = '';
            try { $dsn = Database::getDsn('users'); } catch (\Throwable $e) { $dsn = '(onbekend: ' . $e->getMessage() . ')'; }
            throw new \Exception(
                'De gebruikersdatabase kon niet worden gelezen (tabel tblUsers op de '
                . htmlspecialchars($drv) . '-verbinding). '
                . 'Controleer de "users"-connectie in data/databases.json.'
                . '<br>Verbinding: ' . htmlspecialchars($dsn)
                . '<br>Query: ' . htmlspecialchars($SQL)
                . '<br>Foutmelding: ' . htmlspecialchars($dbErr !== '' ? $dbErr : '(geen foutmelding van de driver)')
                . '<br>Aanwezige kolommen: ' . htmlspecialchars($aanwezig === null ? '(tabel niet te lezen)' : implode(', ', $aanwezig))
                . ($ontbrekend !== [] ? '<br>Ontbrekende kolommen: ' . htmlspecialchars(implode(', ', $ontbrekend)) : '')
            );
        }
        if ($rs->EOF) {
            $strError = $lang_LoginInvalid;
        } else {
            $blnOK = true;
            $strWachtwoord = (string) Request::post('wachtwoord', '');
            if (!Wachtwoord::klopt($strWachtwoord, $rs->fields['userPassword'] ?? null)) {
                $strError = $lang_LoginInvalid;
             } else {
                // Een oud wachtwoord (platte tekst, kleine-lettershash of hash zonder sleutel) wordt bij een goede login een hash van precies wat er getypt is.
                if (Wachtwoord::moetVernieuwd($rs->fields['userPassword'] ?? null)) {
                    Database::executeOn('users', 'UPDATE tblUsers SET userPassword=? WHERE ID=?', [Wachtwoord::maak($strWachtwoord), (int) $rs->fields['ID']]);
                }
                $blnOK = !\App\Library\Settings::get('cma_ip_protect');
                $blnLoggedIn = true;
                if (!$blnOK) {
                    if (Application::get('local', '')) {
                        $blnOK = true;
                    } else {
                        if (($rs->fields['userIPAddresses'] ?? '') != '') {
                            $ipPatterns = Arr::splitAlways($rs->fields['userIPAddresses'], ';');
                            if (SecurityHelper::ipMatchesAnyPattern($sIPAdres, $ipPatterns)) {
                                $blnOK = true;
                            }
                        }
                        if (!$blnOK) {
                            $SQLGroup = 'SELECT tblGroups.groupIPAddresses FROM tblGroups INNER JOIN tblGroupMembers ON tblGroups.ID = tblGroupMembers.fkGroup WHERE (tblGroups.groupIPAddresses Is Not Null) AND (fkUser=' . $rs->fields['ID'] . ')';
                            $rsGroup = Database::openRS($SQLGroup, $dbconn, adOpenForwardOnly, adLockReadOnly);
                            if ($rsGroup === null) {
                                throw new \Exception('Database query failed: ' . Database::getLastError());
                            }
                            if ($rsGroup->EOF) {
                                $blnOK = true;
                            } else {
                                $strError = 'Niet geautoriseerd IP adres (' . $sIPAdres . ')';
                                while (!$rsGroup->EOF) {
                                    $groupIpPatterns = Arr::splitAlways($rsGroup->fields['groupIPAddresses'], ';');
                                    if (SecurityHelper::ipMatchesAnyPattern($sIPAdres, $groupIpPatterns)) {
                                        $blnOK = true;
                                        $strError = '';
                                    }
                                    $rsGroup->MoveNext();
                                }
                            }
                        }
                    }
                }
                if ($blnOK) {
                    $intUserID = $rs->fields['ID'];

                    // Set authentication cookies (userID + userGUID for dual validation)
                    $authLifetime = (int) \App\Library\Settings::get('auth_cookie_lifetime');

                    // Get or generate userGUID for dual validation (consistent with SSO callback)
                    $row = $rs->fields;
                    $userGUID = $row['userGUID'] ?? '';
                    if (empty($userGUID)) {
                        $userGUID = \App\Library\Str::guid();
                        try {
                            $guidConn = Database::getConnection('users');
                            if ($guidConn) {
                                Database::query("UPDATE tblUsers SET userGUID = ? WHERE ID = ?", [$userGUID, intval($rs->fields['ID'])], $guidConn);
                            }
                        } catch (\Exception $e) {
                            // GUID column may not exist yet - non-fatal
                            error_log("[login] Could not save userGUID: " . $e->getMessage());
                        }
                    }
                    SecurityHelper::startSession((int)$rs->fields['ID'], $userGUID, $authLifetime);
                    Cookie::set(SecurityHelper::COOKIE_LAST_LOGIN, $bViaEmail ? trim((string) Request::post('naam', '')) : $rs->fields['userLogin'], $authLifetime);
                } else {
                    SecurityHelper::endSession();
                }
            }
            if (Database::getFieldValue('users', 'select count(*) as Aantal from tblGroups where (ID=0)', '') < '1') {
                Database::executeOn('users', "INSERT INTO tblGroups (ID, grpName) VALUES (0, 'Iedereen')");
            }
        }
        $dbconn = null;
        $blnShowForm = SecurityHelper::getCurrentUserId() == '';
        if (!$blnShowForm) {
            // The sidebar shell is the only layout (classic retired) — always
            // land on main.php after login.
            $menuStyle = 'sidebar';
            if ($menuStyle === 'sidebar') {
                $query = Request::server('QUERY_STRING', '');
                $redirect = 'main.php' . ($query ? '?' . $query : '');
                header('Location: ' . $redirect);
                exit();
            }
            if (Request::query('formID', '') != '') {
                echo '<script>window.location=\'form.php?' . Request::server('QUERY_STRING', '') . '\';window.parent.frames[\'U\'].location.reload(false);</script>';
                exit();
            }
        }
    }
    // Preload main bundle while user types password - browser cache priming
    // cma_html_header will load the full bundle which includes cma.js
    $extraHead = '<link rel="preload" href="' . cma_css_url() . '" as="style">' . PHP_EOL;
    $extraHead .= '<link rel="preload" href="' . cma_js_url() . '" as="script">' . PHP_EOL;
    $extraHead .= '<link rel="preload" href="../library/jquery.min.js" as="script">' . PHP_EOL;
    // Only load form validation (language-specific, not in bundle)
    $extraHead .= '<script src="' . minify_asset('../library/formval_' . strtolower(\App\Library\Settings::get('cma_language')) . '.js') . '"></script>';
    cma_html_header('', $extraHead, false);
    // force refresh of menu-bar
    if (Request::post('naam', '') != '' && $blnOK && $blnLoggedIn) {
        // The sidebar shell is the only layout (classic retired) — always go to
        // main.php after a successful login.
        $menuStyle = 'sidebar';
        if ($menuStyle === 'sidebar') {
            echo '<script>window.top.location="main.php";</script>';
            exit();
        }
        echo '		<script>
        if (window.parent.frames) {
            window.parent.frames[\'U\'].location.reload(false);
            window.parent.frames[\'C\'].location="login.php?dummy";
        }
        </script>';
        exit();
    }
    echo '</head>';
    // Use flexbox for vertical centering when showing login form only
    if ($blnShowForm && $intUserID == '') {
        echo '<body class="login-page" style="display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;background:var(--login-bg, linear-gradient(135deg, #1e1e2d 0%, #434372 100%));">';
        echo '<div>';
    } else {
        echo '<body class="' . ($blnShowForm ? '' : 'blockselect') . '" style="margin-top:35px">';
    }
    // Skip table structure for login-only centered layout
    if (!($blnShowForm && $intUserID == '')) {
        echo '<table style="width:100%">';
        echo '<tr valign=top>';
    }
    if ($intUserID != '') {
        // Gebruiker is ingelogd - redirect naar main.php
        header('Location: main.php');
        exit();
    } else {
        // For login-only centered layout, skip the empty td columns
        if (!($blnShowForm && $intUserID == '')) {
            echo '	<td style="width:25%"></td>';
            echo '	<td style="text-align:center;width:50%">';
        }
        if ($blnShowForm) {
            Response::cacheExpires(20);
            flush();
            ob_flush();
            $bShowForgotten = false;
            echo '<form onkeydown="if((13 == event.keyCode) || (13 == event.which)) {this.submit()}" data-button-name="Inloggen" action="login.php?dummy=' . date("H:i:s") . '&' . Request::server('QUERY_STRING', '') . '" data-show-tooltip="N" id="login" name="login" method="post" autocomplete="off">' . PHP_EOL;
            // Get app logo for login header
            $appLogoConfig = cma_get_app_logo();
            $logoPath = $appLogoConfig['logo'] ?? '';
            $bgColor = $appLogoConfig['backgroundColor'] ?? '#3F096E';
            $logoHeight = $appLogoConfig['height'] ?? 62;
            // Login box with logo header
            echo '<div class="kader">' . PHP_EOL;
            if (!empty($logoPath)) {
                echo '<div class="login-header" style="background:' . htmlspecialchars($bgColor) . ';padding:20px;text-align:center;">';
                echo '<img src="' . htmlspecialchars($logoPath) . '" alt="Logo" style="max-height:' . ($logoHeight + 20) . 'px;max-width:100%;height:auto;">';
                echo '</div>' . PHP_EOL;
            }
            // Toon SSO foutmelding indien aanwezig
            $ssoError = Request::query('sso_error', '');
            if (!empty($ssoError)) {
                // white-space: pre-line — de SSO-meldingen hebben meerdere regels (zie
                // SsoService::accountNotFoundMessage()).
                echo '<lib-message type="error" closable style="margin:15px;white-space:pre-line;">';
                echo htmlspecialchars($ssoError);
                echo '</lib-message>' . PHP_EOL;
            }
            // De inlogcode, bij een SSO die down is en bij "Inloggegevens vergeten?", in twee stappen: eerst het e-mailadres, na het
            // versturen alleen de code (lib-code: zes vakjes) met de knop Inloggen met code. De velden horen via form= bij de twee
            // formulieren onderaan (codeAanvraagFrm, codeInlogFrm), want ze staan in het inlogformulier en geneste forms mogen niet.
            // De blokken eromheen hebben onkeydown="event.stopPropagation()": de Enter-handler van het inlogformulier doet niet mee;
            // Enter verstuurt dan het formulier van het veld zelf, met de validatie (onsubmit).
            $codeMeldingen = function () use ($strCodeMelding, $strCodeFout) {
                if ($strCodeMelding !== '') {
                    echo '<lib-message type="info" style="text-align:left;">' . htmlspecialchars($strCodeMelding) . '</lib-message>';
                }
                if ($strCodeFout !== '') {
                    echo '<lib-message type="error" style="text-align:left;">' . htmlspecialchars($strCodeFout) . '</lib-message>';
                }
            };
            $codeStap = function (string $terug) use ($strCodeEmail, $bCodeStap) {
                if ($bCodeStap) {
                    echo '<div class="login-row"><lib-code id=logincode_id name=logincode form=codeInlogFrm length=6 data-required=Y data-length=6 data-label="Inlogcode" aria-label="Inlogcode" autofocus></lib-code></div>';
                    echo '<div class="login-row login-actions"><button type="submit" class="btn btn-primary" form=codeInlogFrm>Inloggen met code</button>'
                        . '<span class=login_vergeten><a href="login.php?vergeten=1" onclick="document.getElementById(\'codeOpnieuwFrm\').submit();return false;">Nieuwe code aanvragen</a></span></div>';
                    return;
                }
                echo '<div class="login-row"><label class=email for=codeemail_id><span>e-mailadres</span></label><input type=email class=email id=codeemail_id name=codeemail form=codeAanvraagFrm data-required=Y maxlength=100 placeholder="E-mailadres" data-label="E-mailadres" autocomplete="email" value="' . htmlspecialchars($strCodeEmail) . '"></div>';
                echo '<div class="login-row login-actions"><button type="submit" class="btn btn-primary" form=codeAanvraagFrm>Verstuur inlogcode</button>' . $terug . '</div>';
            };
            // SSO Login knop (indien ingeschakeld)
            if ($bSsoDown) {
                echo '<div class="sso-down" onkeydown="event.stopPropagation()" style="padding:0 20px 10px;">';
                echo '<lib-message type="warning" style="text-align:left;">Single Sign-On is niet actief. Vraag een inlogcode aan: we sturen die naar je e-mailadres.</lib-message>';
                $codeMeldingen();
                $codeStap('');
                echo '</div>' . PHP_EOL;
            } elseif (SsoService::isEnabled()) {
                $ssoProviderName = SsoService::getProviderName();
                echo '<div class="sso-login" style="padding:20px;text-align:center;">';
                echo '<a href="sso_login.php' . ($bSsoForced ? '?prompt=login' : '') . '" class="btn btn-primary sso-button">';
                echo htmlspecialchars($ssoProviderName);
                echo '</a>';
                echo '</div>' . PHP_EOL;

                // Scheidingslijn met "of" — niet bij verplichte SSO: daar is er geen "of".
                if (!$bSsoForced) {
                    echo '<div class="login-divider" style="display:flex;align-items:center;margin:10px 20px;">';
                    echo    '<hr><span style="padding:0 15px;color:#666;font-size:var(--font-size-sm);">of</span><hr>';
                    echo '</div>' . PHP_EOL;
                }
            }
            if ($bSsoForced) {
                // Alleen de foutmelding en de SSO-knop: geen naam/wachtwoord, geen "vergeten".
                echo '</div></form>' . PHP_EOL;
            } else {
            // Na een aanvraag of een mislukte code staat het "vergeten"-deel open, ook met ?vergeten=1 (de link Nieuwe code aanvragen); bij
            // een SSO die down is staat de inlogcode al bovenaan.
            $bShowForgotten = !$bSsoDown && ($strCodeMelding !== '' || $strCodeFout !== '' || $bCodeOpnieuw || Request::query('vergeten', '') !== '');
            echo '<input type=hidden value="' . Request::server('QUERY_STRING', '') . '" name=nextpage />';
            // Shown by the sso-button click handler in place of the naam/wachtwoord
            // form; sso_login.php redirects straight to the IDP, so this dialog
            // stays visible during SSO
            echo '<lib-message type="info" id="ssoBusy" style="display:none;margin:15px;text-align:left;">Single Sign-On geactiveerd. Bezig met aanmelden.</lib-message>' . PHP_EOL;
            echo '<div id="loginForm"' . ($bShowForgotten ? ' style="display:none"' : '') . '>';
            if ($strError) {
                echo '<div class="login-row loginerror">' . $strError . '</div>';
            }
            echo '<div class="login-row"><label class=naam for=txtLogin><span>e-mailadres</span></label><input type=text class=naam id="txtLogin" data-required=Y name=naam placeholder="E-mailadres" data-label="E-mailadres" data-disable-checkmark=Y autocomplete="username" value="' . htmlspecialchars((string) Cookie::get(SecurityHelper::COOKIE_LAST_LOGIN, '')) . '"></div>';
            echo '<div class="login-row"><label class=password for=txtPW><span>wachtwoord</span></label><input class=wachtwoord type=password id="txtPW" data-required=Y placeholder=Wachtwoord data-disable-checkmark=Y maxlength=32 name=wachtwoord autocomplete="current-password"></div>';
            echo '<div class="login-row login-actions">';
            echo '<button type="submit" class="btn btn-primary" id="btnLogin">Inloggen</button>';
            if (!$bSsoDown) {
                echo "<span class=login_vergeten><a href=# onclick=\"jQuery('#loginForm').hide();jQuery('#login_vergeten_form').show();jQuery('#codeemail_id').focus()\">Inloggegevens vergeten?</a></span>";
            }
            echo '</div></div></form>' . PHP_EOL;
            if (!$bSsoDown) {
                // Inloggegevens vergeten: een inlogcode per e-mail (LoginCodeService), daarna kan de gebruiker zijn wachtwoord wijzigen.
                echo '<div id="login_vergeten_frm" onkeydown="event.stopPropagation()">' . PHP_EOL;
                    echo '<div id=login_vergeten_form' . ($bShowForgotten ? ' style="display:block"' : '') . '>';
                    if ($strCodeMelding === '' && $strCodeFout === '') {
                        echo '<div class="login-row">We sturen een inlogcode naar je e-mailadres.<br>&nbsp;</div>';
                    }
                    $codeMeldingen();
                    $codeStap('<span class=login_vergeten><a href=# onclick="jQuery(\'#loginForm\').show();jQuery(\'#login_vergeten_form\').hide();jQuery(\'#txtLogin\').focus()">Terug naar inloggen</a></span>');
                    echo '</div>' . PHP_EOL;
                echo '</div>' . PHP_EOL;
            }
            echo '</div>' . PHP_EOL;
            }
            if ($bSsoDown || !$bSsoForced) {
                // De velden staan in .sso-down of in het "vergeten"-deel (form=). Bij de code gaat het e-mailadres van de aanvraag verborgen mee.
                // novalidate: de validatie (form_valid in onsubmit) meldt een ongeldig adres of een te korte code, niet het ballonnetje van de browser.
                echo '<form id="codeAanvraagFrm" action="login.php" method="post" novalidate onsubmit="return form_valid(this)"><input type=hidden name=actie value=logincode_aanvragen></form>' . PHP_EOL;
                echo '<form id="codeInlogFrm" action="login.php" method="post" novalidate onsubmit="return form_valid(this)"><input type=hidden name=actie value=logincode_inloggen><input type=hidden name=codeemail value="' . htmlspecialchars($strCodeEmail) . '"></form>' . PHP_EOL;
                echo '<form id="codeOpnieuwFrm" action="login.php" method="post"><input type=hidden name=actie value=logincode_opnieuw><input type=hidden name=codeemail value="' . htmlspecialchars($strCodeEmail) . '"></form>' . PHP_EOL;
            }
            echo '<script>';
            echo 'jQuery(document).ready(function() { ';
            if ($strError) {
                echo 'jQuery("form#login div.kader").addClass("shake");' . PHP_EOL;
            }
            if ($bCodeStap) {
                // De code: lib-code zet de cursor zelf in het eerste vakje (autofocus).
            } elseif ($bShowForgotten || $bCodeOpnieuw) {
                echo 'document.getElementById("codeemail_id").focus();' . PHP_EOL;
            } else {
                // Always move focus to the login-name field when the login screen is
                // shown (even when a previous name is remembered), and select any
                // pre-filled value so it can be typed over straight away.
                echo 'var _lf = document.getElementById("txtLogin"); if (_lf) { _lf.focus(); if (_lf.select) _lf.select(); }' . PHP_EOL;
            }
            // SSO: stay in this login dialog while the (immediate) redirect to
            // the IDP runs — replace the naam/wachtwoord form (and the "of"
            // divider) with the busy message, then let the navigation to
            // sso_login.php proceed.
            echo 'jQuery("a.sso-button").on("click", function() {' . PHP_EOL;
            echo '    jQuery("#txtLogin, #txtPW").val("");' . PHP_EOL;
            echo '    jQuery("#loginForm, .login-divider").hide();' . PHP_EOL;
            echo '    jQuery("#ssoBusy").show();' . PHP_EOL;
            echo '});' . PHP_EOL;
            echo '});</script>' . PHP_EOL;
        } else {
            ob_flush();
            flush();
        }
        // For login-only centered layout, skip closing td
        if (!($blnShowForm && $intUserID == '')) {
            echo '	</td>';
        }
    }
    // Skip password change section for login-only centered layout
    if ($blnShowForm && $intUserID == '') {
        // Don't show welcome section for login-only layout
    } else {
        echo '<td style="width:25%;text-align:right;padding-left:10px;padding-right:30px;vertical-align:top">';
        if (SecurityHelper::getCurrentUserId() != '') {
            // Welcome message with profile links
            echo '<div class="kader welkomkader">';
            echo    $lang_welcome . ' <span class="cma-page__strong">' . SecurityHelper::getCurrentUserName() . '</span>!';
            echo    '<div class="profile-links">';
            echo      '<a href="preferences.php" target="C">' . (\App\Library\Settings::get('cma_language') === 'UK' ? 'Preferences' : 'Voorkeuren') . '</a>';
            if (!SsoService::loggedInViaSso()) {
                echo  '<a href="password.php" target="C">' . $lang_password_change . '</a>';
            }
            echo    '</div>';
            echo '</div>';
        }
        echo '</td></tr></table>';
    }
    // Close wrapper div for login-only centered layout
    if ($blnShowForm && $intUserID == '') {
        echo '</div>';
    }
    echo '</body>';
    echo '</html>';
}
// Call main function
main();
?>