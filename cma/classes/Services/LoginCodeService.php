<?php

declare(strict_types=1);

namespace Cma\Services;

use App\Library\Cookie;
use App\Library\Database;
use App\Library\Email;
use App\Library\Request;
use App\Library\SQL;
use Cma\SecurityHelper;

/**
 * Inloggen in het CMA met een eenmalige e-mailcode: als de SSO down is (SsoService::isDown()), en voor wie zijn wachtwoord kwijt is
 * ("Inloggegevens vergeten?" op login.php; een wachtwoord is gehasht en dus niet op te sturen).
 *
 * De code staat gehasht in tblUsers (login_code_hash, sha256 over code + guid van de gebruiker),
 * nooit leesbaar. Regels (zelfde als de login van de site):
 *  - 6 cijfers, GELDIG_MIN minuten geldig;
 *  - hooguit MAX_GEBRUIK keer succesvol te gebruiken;
 *  - na MAX_FOUT foute pogingen is de code dood (anders is een 6-cijferige code te raden);
 *  - een nieuwe aanvraag vervangt de vorige en mag pas HERZEND_SEC seconden na de vorige;
 *  - de aanvraag geeft nooit prijs of het adres bestaat.
 * Kolommen: migratie 9.28.0. Alleen gebruikers met een e-mailadres in tblUsers.
 *
 * Een site met eigen accounts (bv. deelnemers) gebruikt dezelfde regels op een eigen tabel: geefCode() en verbruikCode() nemen een
 * verbinding en tabel, met de kolommen ID, login_code_hash, login_code_verstuurd, login_code_gebruikt en login_code_fout. De mail en
 * het opzoeken van het account doet de site zelf.
 */
class LoginCodeService
{
    public const GELDIG_MIN = 15;
    public const MAX_GEBRUIK = 2;
    public const MAX_FOUT = 5;
    public const HERZEND_SEC = 60;

    /** Zes cijfers, cryptografisch willekeurig. */
    public static function maakCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /** Hash zoals opgeslagen; de guid (of anders het ID) maakt dezelfde code bij twee gebruikers tot twee hashes. */
    public static function hash(string $code, string $zout): string
    {
        return hash('sha256', $code . '|' . strtolower(trim($zout, '{} ')));
    }

    /** Zout voor een rij: userGUID, anders het gebruikers-ID. */
    private static function zout(array $rij): string
    {
        $guid = trim((string) ($rij['userGUID'] ?? ''));
        return $guid !== '' ? $guid : 'u' . (int) ($rij['ID'] ?? 0);
    }

    /**
     * Beoordeelt een ingevoerde code tegen de opgeslagen rij. Geen database, dus testbaar.
     * @return string 'ok' | 'geen_code' | 'verlopen' | 'opgebruikt' | 'geblokkeerd' | 'onjuist'
     */
    public static function beoordeel(array $rij, string $code, int $nu): string
    {
        $hash = (string) ($rij['login_code_hash'] ?? '');
        if ($hash === '') {
            return 'geen_code';
        }
        if ((int) ($rij['login_code_fout'] ?? 0) >= self::MAX_FOUT) {
            return 'geblokkeerd';
        }
        if ((int) ($rij['login_code_gebruikt'] ?? 0) >= self::MAX_GEBRUIK) {
            return 'opgebruikt';
        }
        $verstuurd = $rij['login_code_verstuurd'] ?? '';
        $t = is_int($verstuurd) ? $verstuurd : strtotime((string) $verstuurd);
        if ($t === false || $t === null || $nu - $t > self::GELDIG_MIN * 60) {
            return 'verlopen';
        }
        $code = preg_replace('/\D/', '', $code) ?? '';
        if ($code === '' || !hash_equals($hash, self::hash($code, self::zout($rij)))) {
            return 'onjuist';
        }
        return 'ok';
    }

    /**
     * Mag deze gebruiker een nieuw wachtwoord instellen zonder het oude? Ja als hij de laatste GELDIG_MIN minuten met een inlogcode is
     * ingelogd ("Inloggegevens vergeten?", of een nieuwe beheerder van cma/eerste_beheerder.php, die zijn wachtwoord niet kent).
     * Na het instellen vervalt de code (vergeetCode). Geen database, dus testbaar.
     */
    public static function magWachtwoordZonderOud(array $rij, int $nu): bool
    {
        if ((string) ($rij['login_code_hash'] ?? '') === '' || (int) ($rij['login_code_gebruikt'] ?? 0) < 1) {
            return false;
        }
        $verstuurd = $rij['login_code_verstuurd'] ?? '';
        $t = is_int($verstuurd) ? $verstuurd : strtotime((string) $verstuurd);
        return $t !== false && $nu - $t <= self::GELDIG_MIN * 60;
    }

    /** De rij van een gebruiker voor magWachtwoordZonderOud(), of null (ook als de kolommen van de inlogcode ontbreken). */
    public static function rijVoorId(int $id): ?array
    {
        $conn = Database::getConnection('users');
        $kolommen = SecurityHelper::tblUsersKolommen($conn, ['ID', 'login_code_hash', 'login_code_verstuurd', 'login_code_gebruikt']);
        if (!in_array('login_code_hash', $kolommen, true)) {
            return null;
        }
        $rij = Database::fetchOne('SELECT ' . implode(', ', $kolommen) . ' FROM tblUsers WHERE ID = ?', [$id], $conn);
        return $rij ?: null;
    }

    /** De code is gebruikt om een wachtwoord in te stellen: hij werkt daarna niet meer. */
    public static function vergeetCode(int $id): void
    {
        Database::executeOn('users', 'UPDATE tblUsers SET login_code_hash = NULL WHERE ID = ?', [$id]);
    }

    /**
     * Legt een nieuwe code vast voor deze rij en geeft hem terug om te mailen. Null als de vorige code korter dan HERZEND_SEC geleden is gemaakt.
     */
    public static function geefCode(array $rij, $verbinding = 'users', string $tabel = 'tblUsers'): ?string
    {
        $vorig = strtotime((string) ($rij['login_code_verstuurd'] ?? ''));
        if ($vorig !== false && (string) ($rij['login_code_hash'] ?? '') !== '' && time() - $vorig < self::HERZEND_SEC) {
            return null;
        }
        $code = self::maakCode();
        Database::executeOn($verbinding, 'UPDATE ' . self::tabelnaam($tabel)
            . ' SET login_code_hash=?, login_code_verstuurd=?, login_code_gebruikt=0, login_code_fout=0 WHERE ID=?',
            [self::hash($code, self::zout($rij)), date('Y-m-d H:i:s'), (int) $rij['ID']]);
        return $code;
    }

    /** Controleert de code van deze rij en telt het gebruik of de foute poging op. De reden gaat in $reden, alleen voor de log. */
    public static function verbruikCode(array $rij, string $code, string &$reden = '', $verbinding = 'users', string $tabel = 'tblUsers'): bool
    {
        $tabel = self::tabelnaam($tabel);
        $id = (int) $rij['ID'];
        $reden = self::beoordeel($rij, $code, time());
        if ($reden === 'onjuist') {
            Database::executeOn($verbinding, "UPDATE $tabel SET login_code_fout=login_code_fout+1 WHERE ID=?", [$id]);
            return false;
        }
        if ($reden !== 'ok') {
            return false;
        }
        // Voorwaardelijk ophogen: twee gelijktijdige requests kunnen zo niet beide de laatste beurt pakken.
        $geraakt = Database::executeOn($verbinding, "UPDATE $tabel SET login_code_gebruikt=login_code_gebruikt+1 WHERE ID=? AND login_code_gebruikt<?",
            [$id, self::MAX_GEBRUIK]);
        if ($geraakt < 1) {
            $reden = 'opgebruikt';
            return false;
        }
        return true;
    }

    /** De tabelnaam gaat letterlijk in de SQL: alleen letters, cijfers en onderstrepingstekens. */
    private static function tabelnaam(string $tabel): string
    {
        if (!preg_match('/^\w+$/', $tabel)) {
            throw new \InvalidArgumentException('Ongeldige tabelnaam voor een inlogcode: ' . $tabel);
        }
        return $tabel;
    }

    /** CMA-gebruiker met dit e-mailadres (userEMail), of null. */
    public static function zoekGebruiker(string $email): ?array
    {
        $email = trim($email);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $rs = Database::openRS(
            'SELECT ID, userLogin, userFullName, userEMail, userGUID, login_code_hash, login_code_verstuurd, login_code_gebruikt, login_code_fout'
            . ' FROM tblUsers WHERE LCASE(userEMail)=' . SQL::postString(strtolower($email)),
            'users', adOpenForwardOnly);
        if ($rs === null || $rs->EOF) {
            return null;
        }
        // fields is een CaseArray (ArrayObject), geen array: zonder omzetting een TypeError voor elk bekend adres.
        $rij = $rs->fields;
        return $rij instanceof \ArrayObject ? $rij->getArrayCopy() : (array) $rij;
    }

    /**
     * Maakt een code en mailt hem, als het adres bij een CMA-gebruiker hoort. Doet niets (en zegt
     * ook niets) bij een onbekend adres of een te snelle herhaling. Geeft true als er een mail is gegaan.
     * $ssoDown: de reden in de mail (SSO niet beschikbaar, of wachtwoord vergeten).
     */
    public static function aanvragen(string $email, bool $ssoDown = true): bool
    {
        $rij = self::zoekGebruiker($email);
        if ($rij === null) {
            return false;
        }
        $code = self::geefCode($rij);
        if ($code === null) {
            return false;
        }

        $host = str_replace('www.', '', strtolower((string) Request::server('SERVER_NAME', '')));
        $naam = htmlspecialchars((string) ($rij['userFullName'] ?? ''), ENT_QUOTES, 'UTF-8');
        $mailer = new Email();
        $mailer->setSubject('Inlogcode CMA ' . $host);
        $mailer->setBody('Hallo ' . $naam . ',<br><br>' . ($ssoDown ? 'Single Sign-On is op dit moment niet beschikbaar. ' : '')
            . 'Met deze code log je in op de CMA van ' . htmlspecialchars($host, ENT_QUOTES, 'UTF-8')
            . ($ssoDown ? '' : '; daarna kun je je wachtwoord wijzigen') . ':<br><br><b>' . $code . '</b><br><br>De code is ' . self::GELDIG_MIN
            . ' minuten geldig en werkt ' . self::MAX_GEBRUIK . ' keer. Heb je dit niet aangevraagd, dan kun je deze mail negeren.');
        $mailer->addRecipient((string) $rij['userEMail']);
        $verstuurd = $mailer->send();
        if (!$verstuurd) {
            Logger::error('CMA logincode: mail niet verstuurd', ['error' => $mailer->getError()]);
        }
        return $verstuurd;
    }

    /**
     * Controleert de code en telt het gebruik op. Geeft de gebruiker (zoals zoekGebruiker) bij succes,
     * anders null (de reden gaat in $reden, alleen voor de log: de gebruiker krijgt altijd dezelfde melding).
     */
    public static function gebruik(string $email, string $code, string &$reden = ''): ?array
    {
        $rij = self::zoekGebruiker($email);
        if ($rij === null) {
            $reden = 'onbekend';
            return null;
        }
        if (!self::verbruikCode($rij, $code, $reden)) {
            return null;
        }
        return $rij;
    }

    /** Logt de gebruiker in (zelfde cookies als wachtwoord- en SSO-login); maakt een userGUID als die ontbreekt. */
    public static function login(array $rij): void
    {
        $guid = trim((string) ($rij['userGUID'] ?? ''));
        if ($guid === '') {
            $guid = \App\Library\Str::guid();
            Database::executeOn('users', 'UPDATE tblUsers SET userGUID=? WHERE ID=?', [$guid, (int) $rij['ID']]);
        }
        $levensduur = (int) \App\Library\Settings::get('auth_cookie_lifetime');
        SecurityHelper::startSession((int) $rij['ID'], $guid, $levensduur);
        Cookie::set(SecurityHelper::COOKIE_LAST_LOGIN, (string) $rij['userLogin'], $levensduur);
    }
}
