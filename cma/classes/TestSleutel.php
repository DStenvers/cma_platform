<?php

declare(strict_types=1);

namespace Cma;

/**
 * De testsleutel (header X-CMA-Test-Token) waarmee de endpoint-tester als beheerder binnenkomt. Alleen op ontwikkeling, lokaal en test (O/L/T),
 * en alleen als CMA_TEST_TOKEN in de .env een eigen waarde heeft: zonder die waarde (of met "uit") is hij uit. Een vaste standaardwaarde in de
 * broncode zou iedereen die de code kent beheerder op test maken. Op acceptatie en productie bestaat hij nooit.
 */
final class TestSleutel
{
    /** De sleutel die in deze omgeving geldt; '' = uit. */
    public static function waarde(string $omgeving, ?string $ingesteld): string
    {
        if (!in_array(strtoupper($omgeving), ['O', 'L', 'T'], true)) {
            return '';
        }
        $ingesteld = trim((string) $ingesteld);
        return $ingesteld === '' || in_array(strtolower($ingesteld), ['uit', 'off', 'geen'], true) ? '' : $ingesteld;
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
