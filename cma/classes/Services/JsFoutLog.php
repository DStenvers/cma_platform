<?php
/**
 * Een JavaScript-fout uit de browser bewaren in tblCMAJavascriptErrors (de bron van Logbestanden lezen > JavaScript Errors en van de
 * kaart op het dashboard). library/assets/js/error-handler.js stuurt elke fout naar cma/api/js_fout.php; dat adres staat buiten de
 * logincontrole van de CMA, want de fouten van de front-end komen juist van bezoekers zonder CMA-sessie. Eerder stuurde de handler naar
 * form_api.php?action=logJsError: dat valt onder die logincontrole, dus op een server kwam alleen een fout van iemand die toevallig ook
 * in de CMA was ingelogd binnen (op test: geen enkele). form_api.php kent de actie nog en roept deze klasse aan.
 *
 * Per IP-adres hooguit js_error_rate_limit fouten per js_error_rate_window seconden (Systeeminstellingen).
 */

declare(strict_types=1);

namespace Cma\Services;

use App\Library\Cache;
use App\Library\Database;
use App\Library\Request;
use App\Library\Settings;
use Cma\SecurityHelper;

final class JsFoutLog
{
    /**
     * Bewaar de fout uit de POST van error-handler.js.
     *
     * @return array{success: bool, error?: string}
     */
    public static function bewaarVerzoek(): array
    {
        // Zonder melding valt er niets te bewaren: geen lege regel in het log (en het telt niet mee voor de limiet)
        if (trim((string) Request::post('message', '')) === '') {
            return ['success' => false, 'error' => 'Geen melding'];
        }
        $sleutel = 'jsError_' . md5((string) Request::ip());
        $aantal = (int) (Cache::get($sleutel) ?? 0);
        if ($aantal >= (int) Settings::get('js_error_rate_limit')) {
            return ['success' => false, 'error' => 'Rate limited'];
        }
        Cache::set($sleutel, $aantal + 1, (int) Settings::get('js_error_rate_window'));

        $gebruiker = '';
        try {
            if (SecurityHelper::isLoggedIn()) {
                $gebruiker = (string) SecurityHelper::getCurrentUserName();
            }
        } catch (\Throwable $e) {
            // Geen CMA-sessie of de gebruikersdatabase hapert: de fout zelf telt, wie het was is bijzaak.
        }

        $velden = [
            'message'   => (string) Request::post('message', ''),
            'url'       => (string) Request::post('url', ''),
            'line'      => Request::postInt('line'),
            'column'    => Request::postInt('column'),
            'stack'     => (string) Request::post('stack', ''),
            'pageUrl'   => (string) Request::post('pageUrl', ''),
            'userAgent' => (string) Request::post('userAgent', ''),
            'extraInfo' => (string) Request::post('extraInfo', ''),
            'user'      => $gebruiker,
        ];
        try {
            self::bewaar($velden);
            return ['success' => true];
        } catch (\Throwable $e) {
            // Zonder deze regel zou het wegvallen van de foutlog zelf onzichtbaar zijn: elke fout uit de browser verdwijnt dan spoorloos.
            Logger::error('logJsError DB write failed', ['message' => $velden['message'], 'url' => $velden['url'], 'error' => $e->getMessage()]);
            return ['success' => false, 'error' => 'Database error'];
        }
    }

    /**
     * Schrijf één fout weg. Gooit bij een databasefout.
     *
     * @param array{message: string, url: string, line: int, column: int, stack: string, pageUrl: string, userAgent: string, extraInfo: string, user: string} $v
     */
    public static function bewaar(array $v): void
    {
        $kort = static fn(string $s, int $n): string => mb_substr($s, 0, $n);
        Database::query(
            'INSERT INTO tblCMAJavascriptErrors (datestamp, error_message, error_url, error_line, error_column, error_stack, user_login, user_agent, page_url, extra_info)'
            . ' VALUES (Now(), ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $kort($v['message'], 2000),
                $kort($v['url'], 500),
                (int) $v['line'],
                (int) $v['column'],
                $kort($v['stack'], 4000),
                $kort($v['user'], 100),
                $kort($v['userAgent'], 500),
                $kort($v['pageUrl'], 500),
                $kort($v['extraInfo'], 2000),
            ],
            Database::getConnection('data')
        );
    }
}
