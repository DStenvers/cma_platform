<?php

declare(strict_types=1);

namespace Cma;

/**
 * De testsleutel (header X-CMA-Test-Token) waarmee de endpoint-tester als beheerder binnenkomt. Per omgeving in te stellen met
 * CMA_TEST_TOKEN in de .env: een eigen waarde, of "uit". Niet ingesteld: alleen op test (T) geldt de standaardwaarde, verder is hij uit.
 * Op acceptatie en productie bestaat hij nooit.
 */
final class TestSleutel
{
    public const STANDAARD = 'cma_endpoint_test_2025';

    /** De sleutel die in deze omgeving geldt; '' = uit. */
    public static function waarde(string $omgeving, ?string $ingesteld): string
    {
        $omgeving = strtoupper($omgeving);
        if (!in_array($omgeving, ['O', 'L', 'T'], true)) {
            return '';
        }
        $ingesteld = trim((string) $ingesteld);
        if ($ingesteld === '') {
            return $omgeving === 'T' ? self::STANDAARD : '';
        }
        return in_array(strtolower($ingesteld), ['uit', 'off', 'geen'], true) ? '' : $ingesteld;
    }

    /** Als waarde(), met CMA_TEST_TOKEN uit de omgeving. */
    public static function huidige(string $omgeving): string
    {
        $ingesteld = $_ENV['CMA_TEST_TOKEN'] ?? $_SERVER['CMA_TEST_TOKEN'] ?? getenv('CMA_TEST_TOKEN');
        return self::waarde($omgeving, $ingesteld === false ? null : (string) $ingesteld);
    }

    public static function klopt(string $ontvangen, string $geldig): bool
    {
        return $geldig !== '' && hash_equals($geldig, $ontvangen);
    }
}
