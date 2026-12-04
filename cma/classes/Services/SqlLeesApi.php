<?php

declare(strict_types=1);

namespace Cma\Services;

/**
 * Alleen-lezen SQL voor ontwikkelhulpmiddelen (api/sql-lezen.php). Staat uit tot de site data/sql-lees-api.json heeft:
 *   {"sleutelHash": "<sha256 van de sleutel>", "geldigTot": "2027-03-31", "databases": ["data", "rt"]}
 * Alleen op ontwikkel-, lokale en testomgevingen, nooit op de gebruikersdatabase, één SELECT per verzoek, geheime kolommen niet.
 */
final class SqlLeesApi
{
    public const MAX_RIJEN = 200;
    /** Zo lang mag een vraag op een externe PostgreSQL duren; daarna breekt de server hem zelf af. */
    public const TIJDSLIMIET_MS = 10000;
    public const OMGEVINGEN = ['O', 'L', 'T'];
    private const NOOIT = ['users', 'rep'];
    private const GEHEIM = '/guid|passw|wachtwoord|pwd|toegangscode|token|secret|geheim|hash|salt|iban|bsn|\bchk\b/i';
    private const VERBODEN = '/\b(insert|update|delete|drop|alter|create|into|grant|revoke|truncate|copy|exec|execute|call|merge|union|set|do|lock|vacuum|listen|notify|declare|shell)\b'
        . '|\b(pg_\w*|dblink\w*|lo_\w+|set_config|current_setting|query_to_xml\w*|row_to_json|to_jsonb?|jsonb?_\w+)\b|database\s*=|\[\s*;/i';

    /** Gaat de sleutel niet leesbaar over het internet: https, of een verzoek vanaf een intern of loopback-adres. */
    public static function veiligeVerbinding(array $server): bool
    {
        $https = strtolower((string) ($server['HTTPS'] ?? ''));
        $adres = (string) ($server['REMOTE_ADDR'] ?? '');
        return ($https !== '' && $https !== 'off')
            || (filter_var($adres, FILTER_VALIDATE_IP) !== false && filter_var($adres, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false);
    }

    /** @param array<string,mixed>|null $config */
    public static function magBinnen(?array $config, string $omgeving, string $sleutel, string $vandaag, bool $veilig): bool
    {
        $hash = strtolower((string) ($config['sleutelHash'] ?? ''));
        $tot = (string) ($config['geldigTot'] ?? '');
        $omgeving = strtoupper($omgeving);
        if (!in_array($omgeving, self::OMGEVINGEN, true) || ($omgeving === 'T' && !$veilig)) {
            return false;
        }
        if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $tot) !== 1 || $vandaag > $tot) {
            return false;
        }
        return $sleutel !== '' && hash_equals($hash, hash('sha256', $sleutel));
    }

    /** @param array<string,mixed> $config */
    public static function magDatabase(array $config, string $naam): bool
    {
        $naam = strtolower($naam);
        return !in_array($naam, self::NOOIT, true) && in_array($naam, array_map('strtolower', (array) ($config['databases'] ?? [])), true);
    }

    /** '' als de query mag, anders waarom niet. */
    public static function weigering(string $sql): string
    {
        $sql = trim(rtrim(trim($sql), ';'));
        if (preg_match('/^(select|with)\b/i', $sql) !== 1) {
            return 'alleen SELECT';
        }
        if (preg_match(self::GEHEIM, $sql) === 1) {
            return 'de query noemt een geheime kolom (guid, wachtwoord, token, hash, iban, bsn)';
        }
        // Tekstwaarden eruit; namen tussen dubbele quotes blijven staan zodat "pg_read_file"() niet ontsnapt.
        $kaal = (string) preg_replace_callback('/\'(?:[^\'\\\\]|\'\')*\'|"[^"\']*"/', static fn(array $m): string => $m[0][0] === "'" ? ' ? ' : ' ' . trim($m[0], '"') . ' ', $sql);
        if (preg_match('/[\'"\\\\$;]|--|\/\*/', $kaal) === 1) {
            return 'geen puntkomma, commentaar, backslash, $ of losse aanhalingstekens';
        }
        if (preg_match(self::VERBODEN, $kaal, $m) === 1) {
            return 'niet toegestaan: ' . trim($m[0]);
        }
        if (preg_match('/\bin\b(?!\s*\()/i', $kaal) === 1) {
            return 'IN alleen met een haakje (geen andere database)';
        }
        return '';
    }

    /** Wat er in de transactie vooraf gaat aan een vraag op PostgreSQL. @return string[] */
    public static function postgresVooraf(): array
    {
        return ['SET TRANSACTION READ ONLY', 'SET LOCAL statement_timeout = ' . self::TIJDSLIMIET_MS];
    }

    /** PostgreSQL: de server hoeft nooit meer te leveren dan wat het antwoord kan bevatten (één extra rij voor "meer"). */
    public static function postgresBegrensd(string $sql): string
    {
        return 'SELECT * FROM (' . $sql . ') AS sql_lezen LIMIT ' . (self::MAX_RIJEN + 1);
    }

    /** @param array<string,mixed> $rij @return array<string,mixed> */
    public static function maskeer(array $rij): array
    {
        foreach ($rij as $kolom => $waarde) {
            if ($waarde !== null && preg_match(self::GEHEIM, (string) $kolom) === 1) {
                $rij[$kolom] = '(verborgen)';
            } elseif (is_string($waarde) && preg_match('//u', $waarde) !== 1) {
                $rij[$kolom] = (string) iconv('Windows-1252', 'UTF-8//IGNORE', $waarde);
            }
        }
        return $rij;
    }
}
