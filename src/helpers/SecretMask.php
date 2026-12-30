<?php

declare(strict_types=1);

namespace App\Library;

/**
 * Geheimen (wachtwoorden, API-sleutels, tokens) onleesbaar maken in alles wat een fout toont of vastlegt: van een waarde blijven alleen
 * de eerste tekens staan, "Afv[...]". De ErrorHandler haalt er de foutpagina, de JSON-fout, de mail en het log doorheen.
 *
 * Twee lagen, omdat dezelfde sleutel op veel plekken staat (tabblad Server, drie keer in PHP Info, een argument in de call stack):
 *  - op naam: array(), phpinfo(), env() maskeren de waarde bij een naam als MOLLIE_API_KEY of CSRF_SECRET;
 *  - op waarde: text() vervangt elke geheime waarde die dit request kent (omgeving, POST, cookies, sessie), waar die ook in de tekst
 *    staat, plus wachtwoorden in een DSN of URL en bekende sleutelvormen.
 *
 * Gooit nooit: hij draait terwijl er al iets mis is.
 */
final class SecretMask
{
    private const MARK = '[...]';

    /** Namen waarvan de waarde niet op het scherm hoort. Ruim: te veel maskeren verbergt een waarde, te weinig lekt een geheim. */
    private const NAME = '/pass|pwd|(?:^|_)pw(?:$|_)|secret|key|token|auth|credential|client_id|username|salt|hash|signature|private|cert|dsn|conn|webhook|bearer|sess|cookie|wachtwoord|sleutel/i';

    /** Wel een treffer in NAME, maar geen geheim. */
    private const HARMLESS = '/^(PWD|OLDPWD|USERNAME|HTTP_CONNECTION|AUTH_TYPE|HTTPS_(SECRET)?KEYSIZE|CERT_FLAGS|HTTPS_SERVER_\w+)$/i';

    /** Namen waarvan de waarde ook elders in de tekst vervangen wordt: smaller, anders verdwijnt een gewoon woord uit de hele pagina. */
    private const STRONG = '/pass(?!ive)|pwd|(?:^|_)pw(?:$|_)|secret|key|token|authorization|credential|salt|signature|private|bearer|sessid|session_?id|wachtwoord|sleutel|HTTP_COOKIE/i';

    private const GUID = '/^\{?[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\}?$/i';

    public static function isSecretName(string $name): bool
    {
        return preg_match(self::NAME, $name) === 1 && preg_match(self::HARMLESS, $name) !== 1;
    }

    /** De eerste tekens en [...]: drie bij een lange waarde, één bij een korte, geen bij minder dan vier tekens. */
    public static function value(string $value): string
    {
        $value = trim($value);
        if ($value === '' || str_ends_with($value, self::MARK) || trim($value, '*') === '') {
            return $value;
        }
        $length = strlen($value);
        $show = $length >= 12 ? 3 : ($length >= 4 ? 1 : 0);
        $start = preg_match('/^.{' . $show . '}/us', $value, $m) === 1 ? $m[0] : '';
        return $start . self::MARK;
    }

    /**
     * De waarde bij een naam, klaar om te tonen: gemaskeerd als de naam op een geheim wijst, anders alleen wat er aan geheimen in staat.
     * Een array wordt JSON, met dezelfde regel per sleutel.
     */
    public static function named(string $name, mixed $value): string
    {
        if (is_array($value)) {
            return self::text((string) json_encode(self::array($value), JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
        if (is_object($value)) {
            return get_class($value);
        }
        $value = is_scalar($value) ? (string) $value : '';
        return self::isSecretName($name) || preg_match(self::GUID, $value) === 1 ? self::value($value) : self::text($value);
    }

    /**
     * @param array<array-key,mixed> $values
     * @return array<array-key,mixed>
     */
    public static function array(array $values, int $depth = 0): array
    {
        foreach ($values as $k => $v) {
            if (is_array($v)) {
                $values[$k] = $depth < 6 ? self::array($v, $depth + 1) : self::MARK;
            } elseif (is_scalar($v) && !is_bool($v) && self::isSecretName((string) $k)) {
                $values[$k] = self::value((string) $v);
            }
        }
        return $values;
    }

    /** Lopende tekst of HTML: elke geheime waarde van dit request, wachtwoorden in een DSN of URL, en bekende sleutelvormen. */
    public static function text(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $text = strtr($text, self::replacements());
        // schema://gebruiker:WACHTWOORD@host
        $text = self::replace('#(://[^:/@\s"\'<>]+:)([^@/\s"\'<>]+)(?=@)#', $text);
        // Pwd=...; in een verbindingstekst. Zonder spaties om het =-teken en niet vóór een $ of aanhalingsteken: dat is broncode.
        $text = self::replace('/((?:pwd|passwd|password)=)(?![$"\'\[&(])((?:&(?:amp|lt|gt|quot|#0?39);|[^;\s"\'<>])+)/i', $text);
        $text = self::replace('/(\bBearer\s+)([\w.~+\/=-]{16,})/i', $text);
        // Sleutels die aan hun vorm te herkennen zijn (Anthropic/OpenAI, Mollie, GitHub, AWS), ook als ze hard in de code staan
        return self::replace('/(\b)(sk-[\w-]{16,}|(?:test|live)_[A-Za-z0-9]{20,}|gh[pousr]_\w{20,}|github_pat_\w{20,}|AKIA[A-Z0-9]{16})\b/', $text);
    }

    /** Eén regel broncode: ook een letterlijk ingevuld wachtwoord of sleutel ($password = 'x', 'api_key' => 'x'). */
    public static function code(string $line): string
    {
        return self::text(preg_replace_callback(
            '/((?:password|passwd|pwd|secret|api_?key|token|wachtwoord)\w*[\'"]?\]?\s*(?:=>|=|:|,)\s*([\'"]))([^\'"]{6,})(?=\2)/i',
            static fn(array $m): string => $m[1] . self::value($m[3]),
            $line
        ) ?? $line);
    }

    /** De inhoud van een .env-bestand: per regel op naam, en anders een wachtwoord dat in de waarde zit. */
    public static function env(string $content): string
    {
        $lines = explode("\n", $content);
        foreach ($lines as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            // Ook een uitgezette regel (# API_KEY=...) kan een echte sleutel bevatten
            if (preg_match('/^(\s*#?\s*)([\w.]+)\s*=(.*)$/s', $line, $m) !== 1) {
                $lines[$i] = self::embedded($line);
                continue;
            }
            $value = trim($m[3]);
            $lines[$i] = trim($m[1], " \t") . (str_contains($m[1], '#') ? ' ' : '') . $m[2] . '='
                . (self::isSecretName($m[2]) ? self::value(trim($value, '"\'')) : self::embedded($value));
        }
        return implode("\n", $lines);
    }

    /** Een losse waarde (.env, DSN) waarvan de naam niets verraadt: hier telt elke toewijzing als token=... of key=... */
    public static function embedded(string $value): string
    {
        return self::text(self::replace('/((?:pwd|passwd|password|pass|secret|token|api[_-]?key|key|auth)\s*=\s*)([^;\s"\']+)/i', $value));
    }

    /** De HTML van phpinfo(): de rijen met omgevingsvariabelen en $_SERVER, $_COOKIE ... op naam, de rest op waarde. */
    public static function phpinfo(string $html): string
    {
        $html = preg_replace_callback(
            '#(<td class="e">)([^<]*)(</td>\s*<td class="v">)(.*?)(</td>)#s',
            static function (array $m): string {
                $name = trim(html_entity_decode($m[2], ENT_QUOTES));
                if (preg_match('/^\$_\w+\[[\'"]?(.*?)[\'"]?\]$/', $name, $n) === 1) {
                    $name = $n[1];
                } elseif (preg_match('/[^A-Za-z0-9_()]/', $name) === 1) {
                    return $m[0];   // een ini-instelling (session.name) of een versie-regel
                }
                $value = trim(html_entity_decode(strip_tags($m[4]), ENT_QUOTES));
                if ($value === '' || $value === 'no value' || !(self::isSecretName($name) || preg_match(self::GUID, $value) === 1)) {
                    return $m[0];
                }
                return $m[1] . $m[2] . $m[3] . htmlspecialchars(self::value($value), ENT_QUOTES | ENT_SUBSTITUTE) . $m[5];
            },
            $html
        ) ?? '';   // liever geen PHP Info dan een met leesbare sleutels
        return self::text($html);
    }

    /** Vervangt groep 2 van het patroon door de gemaskeerde waarde. */
    private static function replace(string $pattern, string $text): string
    {
        return preg_replace_callback($pattern, static fn(array $m): string => $m[1] . self::value($m[2]), $text) ?? $text;
    }

    /**
     * De geheime waarden van dit request met hun vervanging, in elke schrijfwijze waarin ze in de uitvoer kunnen staan (HTML, JSON, URL,
     * en afgekapt op 15 tekens zoals in getTraceAsString()).
     *
     * @return array<string,string>
     */
    private static function replacements(): array
    {
        $found = [];
        foreach ([getenv(), $_ENV, $_SERVER, $_GET, $_POST, $_COOKIE, $_SESSION ?? []] as $source) {
            if (is_array($source)) {
                self::collect($source, $found);
            }
        }
        $map = [];
        foreach (array_keys($found) as $secret) {
            $secret = (string) $secret;
            $mask = self::value($secret);
            $forms = [$secret, htmlspecialchars($secret, ENT_QUOTES | ENT_SUBSTITUTE), trim((string) json_encode($secret), '"'),
                trim((string) json_encode($secret, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), '"'), rawurlencode($secret), urlencode($secret)];
            if (strlen($secret) > 15) {
                $forms[] = substr($secret, 0, 15) . '...';
                $forms[] = htmlspecialchars(substr($secret, 0, 15), ENT_QUOTES | ENT_SUBSTITUTE) . '...';
            }
            foreach ($forms as $form) {
                if (strlen($form) >= 6) {
                    $map[$form] = $mask;
                }
            }
        }
        return $map;
    }

    /**
     * @param array<array-key,mixed> $source
     * @param array<array-key,true> $found
     */
    private static function collect(array $source, array &$found, int $depth = 0): void
    {
        foreach ($source as $name => $value) {
            if (is_array($value)) {
                if ($depth < 4) {
                    self::collect($value, $found, $depth + 1);
                }
                continue;
            }
            if (!is_string($value)) {
                continue;
            }
            $value = trim($value);
            // Een kort getal of een paar tekens (een id, true) is geen geheim en komt overal in de tekst voor
            if (strlen($value) < 6 || (ctype_digit($value) && strlen($value) < 10)) {
                continue;
            }
            // Een map of bestand (SSL_KEY_FILE) vervangen maakt elk pad in de foutmelding onleesbaar
            if (preg_match('#^(/|[A-Za-z]:[\\\\/])#', $value) === 1 && @file_exists($value)) {
                continue;
            }
            if ((preg_match(self::STRONG, (string) $name) === 1 && preg_match(self::HARMLESS, (string) $name) !== 1)
                || ($source === $_COOKIE && preg_match(self::GUID, $value) === 1)) {
                $found[$value] = true;
            }
        }
    }
}
