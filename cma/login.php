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
use App\Library\Email;
use Cma\SchemaHelper;
use Cma\SecurityHelper;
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
    $bSsoDown = SsoService::isDown();
    $strCodeMelding = '';
    $strCodeFout = '';
    $strCodeEmail = '';
    if ($bSsoDown && $intUserID == '') {
        $strCodeActie = Request::post('actie', '');
        $strCodeEmail = trim((string) Request::post('codeemail', ''));
        if ($strCodeActie === 'logincode_aanvragen') {
            LoginCodeService::aanvragen($strCodeEmail);
            // Nooit prijsgeven of het adres bestaat.
            $strCodeMelding = 'Als dit e-mailadres bij een gebruiker hoort, hebben we een inlogcode gestuurd. De code is ' . LoginCodeService::GELDIG_MIN . ' minuten geldig.';
        } elseif ($strCodeActie === 'logincode_inloggen') {
            $strReden = '';
            $rijCode = LoginCodeService::gebruik($strCodeEmail, (string) Request::post('logincode', ''), $strReden);
            if ($rijCode !== null) {
                LoginCodeService::login($rijCode);
                Logger::info('CMA login met e-mailcode (SSO down)', ['user' => $rijCode['userLogin']]);
                header('Location: main.php');
                exit;
            }
            Logger::warning('CMA login met e-mailcode mislukt', ['reden' => $strReden]);
            $strCodeFout = 'Inloggen met de code is niet gelukt. Controleer het e-mailadres en de code, of vraag een nieuwe code aan.';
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
            if ((is_null(Request::post('wachtwoord', '')) ? "" : strtolower(Request::post('wachtwoord', ''))) != (is_null($rs->fields['userPassword']) ? "" : strtolower($rs->fields['userPassword']))) {
                $strError = $lang_LoginInvalid;
             } else {
                $blnOK = !\App\Library\Settings::get('cma_ip_protect');
                $blnLoggedIn = true;
                if (!$blnOK) {
                    if (Application::get('local', '')) {
                        $blnOK = true;
                    } else {
                        if ((is_null(Request::post('naam', '')) ? "" : strtolower(Request::post('naam', ''))) == 'admin') {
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
                }
                if ($blnOK) {
                    $intUserID = $rs->fields['ID'];

                    // Set authentication cookies (userID + userGUID for dual validation)
                    $authLifetime = (int) \App\Library\Settings::get('auth_cookie_lifetime');

                    // Get or generate userGUID for dual validation (consistent with SSO callback)
                    $row = $rs->fields;
                    $userGUID = $row['userGUID'] ?? '';
                    if (empty($userGUID)) {
                        $userGUID = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
                            mt_rand(0, 0xffff), mt_rand(0, 0xffff),
                            mt_rand(0, 0xffff),
                            mt_rand(0, 0x0fff) | 0x4000,
                            mt_rand(0, 0x3fff) | 0x8000,
                            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
                        );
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
                    Cookie::set(SecurityHelper::COOKIE_LAST_LOGIN, $rs->fields['userLogin'], $authLifetime);
                } else {
                    SecurityHelper::endSession();
                }
            }
            // Bootstrap een beheerder als er nog geen is. Drie dingen gaan hier
            // makkelijk mis, en gingen dat ook:
            //  - De adminvlag heet op moderne sites `userLevel`; `userAdministrator`
            //    is de legacy-kolom (zie SecurityHelper::getUserLevel, dat beide
            //    kent). Access meldt een onbekende kolom als "te weinig parameters",
            //    dus vragen naar de verkeerde kolom ziet eruit als een parameterfout.
            //  - Database::execute() schrijft naar de DEFAULT connectie (`data`).
            //    tblUsers leeft in `users`, dus de INSERT landde in de verkeerde
            //    database en faalde met "kan de uitvoertabel niet vinden". Elke
            //    paginaload schreef zo twee stacktraces naar het errorlog.
            //  - "Geen userLevel" betekende hier automatisch "dan legacy". Dat is
            //    een gok: er is een derde toestand, namelijk dat het schema niet
            //    is vast te stellen. Die eindigde gegarandeerd in een query op een
            //    kolom die niet bestaat. Vraag daarom naar BEIDE kolommen en doe
            //    niets als geen van beide er is — een beheerder aanmaken in een
            //    database die je niet kunt lezen is toch kansloos.
            // De verbinding gaat als NAAM mee, niet als PDO-object: SchemaHelper
            // kan alleen aan een naam zien om welke database het gaat.
            $heeftUserLevel = SchemaHelper::hasColumn('users', 'tblUsers', 'userLevel');
            $heeftLegacyVlag = !$heeftUserLevel
                && SchemaHelper::hasColumn('users', 'tblUsers', 'userAdministrator');
            if ($heeftUserLevel || $heeftLegacyVlag) {
                $adminColumn = $heeftUserLevel ? 'userLevel >= 1' : 'userAdministrator = true';
                if (Database::getFieldValue('users', 'select count(*) as Aantal from tblUsers where (' . $adminColumn . ')', '') < '1') {
                    $adminInsert = $heeftUserLevel
                        ? "INSERT INTO tblUsers (userLogin, userFullName, userPassword, userLevel) VALUES ('Admin', 'Administrator', 'Admin', 1)"
                        : "INSERT INTO tblUsers (userLogin, userFullName, userPassword, userAdministrator) VALUES ('Admin', 'Administrator', 'Admin', True)";
                    Database::executeOn('users', $adminInsert);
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
        echo '<body class="login-page" style="display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;background:linear-gradient(135deg, #1e1e2d 0%, #434372 100%);">';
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
            // SSO Login knop (indien ingeschakeld)
            if ($bSsoDown) {
                // Controls horen via form= bij de twee formulieren onderaan (geneste forms mogen niet);
                // stopPropagation: de Enter-handler van het inlogformulier mag hier niet meedoen.
                echo '<div class="sso-down" onkeydown="event.stopPropagation()" style="padding:0 20px 10px;">';
                echo '<lib-message type="warning" style="text-align:left;">Single Sign-On is niet actief. Vraag een inlogcode aan: we sturen die naar je e-mailadres.</lib-message>';
                if ($strCodeMelding !== '') {
                    echo '<lib-message type="info" style="text-align:left;">' . htmlspecialchars($strCodeMelding) . '</lib-message>';
                }
                if ($strCodeFout !== '') {
                    echo '<lib-message type="error" style="text-align:left;">' . htmlspecialchars($strCodeFout) . '</lib-message>';
                }
                echo '<div class="login-row"><label class=email for=codeemail_id><span>email adres</span></label><input type=email class=email id=codeemail_id name=codeemail form=codeAanvraagFrm placeholder="email adres" autocomplete="email" maxlength=100 value="' . htmlspecialchars($strCodeEmail) . '"></div>';
                echo '<div class="login-row login-actions"><button type="submit" class="btn btn-primary" form=codeAanvraagFrm>Verstuur inlogcode</button></div>';
                echo '<div class="login-row"><label class=password for=logincode_id><span>code</span></label><input type=text inputmode=numeric class=wachtwoord id=logincode_id name=logincode form=codeInlogFrm placeholder="6-cijferige code" autocomplete="one-time-code" maxlength=12></div>';
                echo '<div class="login-row login-actions"><button type="submit" class="btn btn-primary" form=codeInlogFrm>Inloggen met code</button></div>';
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
            if (Request::post('actie', '') == 'login_vergeten' && Request::post('email', '') != '') {
                $postEmail = strtolower(Request::post('email', '') ?? '');
                $SQL = 'select ID, userLogin, userPassword from tblUsers WHERE userEMail=' . SQL::postString($postEmail);
                $rs = Database::openRS($SQL, 'users', adOpenDynamic, adLockOptimistic);
                if ($rs === null) {
                    throw new \Exception('Database query failed: ' . Database::getLastError());
                }
                if ($rs->EOF) {
                    if (\App\Library\Settings::get('mod_language') == 'UK') {
                        $strError = 'Email address not found';
                    } else {
                        $strError = 'Email adres niet gevonden';
                    }
                    $bShowForgotten = true;
                } else {
                    $Mailer = new Email();
                    $Mailer->setBody('Zoals verzocht sturen wij je hierbij jouw login gegevens voor de Content Management Applicatie van ' . str_replace('www.', '', (is_null(Request::server('SERVER_NAME', '')) ? "" : strtolower(Request::server('SERVER_NAME', '')))) . '.<BR><BR>Login : ' . $rs->fields['userLogin'] . '<br>Wachtwoord : ' . $rs->fields['userPassword'] . '<br><br>Beide zijn niet hoofdlettergevoelig.');
                    $Mailer->setSubject('Login informatie CMA ' . str_replace('www.', '', (is_null(Request::server('SERVER_NAME', '')) ? "" : strtolower(Request::server('SERVER_NAME', '')))));
                    $Mailer->addRecipient(Request::post('email', ''));
                    if (!$Mailer->send()) {
                        error_log('[login.php] Failed to send password recovery email: ' . $Mailer->getError());
                    }
                    $Mailer = null;
                }
                if ($strError == '') {
                    echo 'Jouw login-gegevens zijn verstuurd naar ' . Request::post('email', '') . '.<br>';
                }
            }
            echo '<input type=hidden value="' . Request::server('QUERY_STRING', '') . '" name=nextpage />';
            // Shown by the sso-button click handler in place of the naam/wachtwoord
            // form; sso_login.php redirects straight to the IDP, so this dialog
            // stays visible during SSO
            echo '<lib-message type="info" id="ssoBusy" style="display:none;margin:15px;text-align:left;">Single Sign-On geactiveerd. Bezig met aanmelden.</lib-message>' . PHP_EOL;
            echo '<div id="loginForm"' . ($bShowForgotten ? ' style="display:none"' : '') . '>';
            if ($strError) {
                echo '<div class="login-row loginerror">' . $strError . '</div>';
            }
            echo '<div class="login-row"><label class=naam for=txtLogin><span>naam</span></label><input type=text class=naam id="txtLogin" data-required=Y name=naam placeholder=Naam data-disable-checkmark=Y autocomplete="username" value="' . Cookie::get(SecurityHelper::COOKIE_LAST_LOGIN, '') . '"></div>';
            echo '<div class="login-row"><label class=password for=txtPW><span>wachtwoord</span></label><input class=wachtwoord type=password id="txtPW" data-required=Y placeholder=Wachtwoord data-disable-checkmark=Y maxlength=32 name=wachtwoord autocomplete="current-password"></div>';
            echo '<div class="login-row login-actions">';
            echo '<button type="submit" class="btn btn-primary" id="btnLogin">Inloggen</button>';
            echo "<span class=login_vergeten><a href=# onclick=\"jQuery('#loginForm').hide();jQuery('#login_vergeten_form').show();jQuery('#email_id').focus()\">Inloggegevens vergeten?</a></span></div></div></form>" . PHP_EOL;
            echo '<form onkeydown="if((13 == event.keyCode) || (13 == event.which)) {this.submit()}" action="login.php" data-button-name="Verstuur login" id="login_vergeten_frm" name="login_vergeten_frm" method="post">' . PHP_EOL;
                echo '<input type=hidden name=actie value=login_vergeten>' . PHP_EOL;
                echo '<div id=login_vergeten_form' . ($bShowForgotten ? ' style="display:block"' : '') . '>';
                echo '<div class="login-row">Geef je email adres, we sturen je login-gegevens daarnaar op.<br>&nbsp;</div>';
                echo '<div class="login-row"><label class=email for=email_id><span>email adres</span></label><input type=text class=email id=email_id data-validation-type=email data-required=Y maxlength=56 name=email placeholder="email adres" autocomplete="email"></div>';
                echo '<div class="login-row login-actions"><a class="btn-primary" href="javascript:if (form_valid(document.forms.login_vergeten_frm)){document.forms.login_vergeten_frm.submit()}" id="go">Verstuur login</a><span class=login_vergeten><a href=# onclick="jQuery(\'#loginForm\').show();jQuery(\'#login_vergeten_form\').hide();jQuery(\'#email_id\').focus()">Terug naar inloggen</a></span></div>';
                echo '</div>' . PHP_EOL;
            echo '</form>' . PHP_EOL;
            echo '</div>' . PHP_EOL;
            }
            if ($bSsoDown) {
                // De velden staan in .sso-down (form=); het e-mailadres gaat bij beide formulieren mee.
                echo '<form id="codeAanvraagFrm" action="login.php" method="post"><input type=hidden name=actie value=logincode_aanvragen></form>' . PHP_EOL;
                echo '<form id="codeInlogFrm" action="login.php" method="post" onsubmit="document.getElementById(\'codeInlogEmail\').value=document.getElementById(\'codeemail_id\').value"><input type=hidden name=actie value=logincode_inloggen><input type=hidden id=codeInlogEmail name=codeemail value=""></form>' . PHP_EOL;
            }
            echo '<script>';
            echo 'jQuery(document).ready(function() { ';
            if ($strError) {
                echo 'jQuery("form#login div.kader").addClass("shake");' . PHP_EOL;
            }
            if ($bShowForgotten) {
                echo 'document.getElementById("email_id").focus();' . PHP_EOL;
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
            echo      '<a href="password.php" target="C">' . $lang_password_change . '</a>';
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