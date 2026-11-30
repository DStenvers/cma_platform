<?php
/**
 * LoggerSanitizeContextTest — Logger::sanitizeContext() haalt wachtwoorden en tokens uit de context vóór het loggen. Met strict_types (1.59.100+)
 * gaf een context met GEHEELE sleutels (een lijst, bv. POST-velden als array of [0 => ...]) een TypeError: strtolower(): Argument #1 ($string)
 * must be of type string, int given. Elke form_api.php-aanroep die de POST logt (opslaan, verwijderen) gaf daardoor 500.
 *
 * Run with: php cma/tests/TestRunner.php LoggerSanitizeContextTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\Services\Logger;

class LoggerSanitizeContextTest extends TestCase
{
    private function saneer(array $context): array
    {
        $m = new \ReflectionMethod(Logger::class, 'sanitizeContext');
        $m->setAccessible(true);
        return $m->invoke(null, $context);
    }

    public function testGeheleSleutelsGevenGeenTypeError(): void
    {
        $uit = $this->saneer([0 => 'a', 1 => ['x', 'y'], 'naam' => 'b']);
        $this->assertSame('a', $uit[0]);
        $this->assertSame(['x', 'y'], $uit[1]);
        $this->assertSame('b', $uit['naam']);
    }

    public function testGevoeligeSleutelsWordenNogSteedsGemaskeerd(): void
    {
        $uit = $this->saneer(['userPassword' => 'geheim', 'API_KEY' => 'k', 'geneste' => ['Token' => 't', 0 => 'ok'], 'naam' => 'n']);
        $this->assertSame('[REDACTED]', $uit['userPassword']);
        $this->assertSame('[REDACTED]', $uit['API_KEY']);
        $this->assertSame('[REDACTED]', $uit['geneste']['Token']);
        $this->assertSame('ok', $uit['geneste'][0]);
        $this->assertSame('n', $uit['naam']);
    }
}
