<?php

declare(strict_types=1);

/**
 * IntKeysStrictTest — PHP maakt van een numerieke sleutel een int ($_GET['5'], een JSON-lijst): onder strict_types geeft strtolower()/strcasecmp()
 * daarop een TypeError. Request en ToolbarHelper lezen de hele querystring door; een URL met ?5=x mag nooit een 500 geven.
 *
 * Run with: php cma/tests/TestRunner.php IntKeysStrictTest
 */

require_once __DIR__ . '/TestRunner.php';

use App\Library\Request;

class IntKeysStrictTest extends TestCase
{
    private array $bewaard = [];

    public function setUp(): void
    {
        $this->bewaard = [$_GET, $_POST];
    }

    public function tearDown(): void
    {
        [$_GET, $_POST] = $this->bewaard;
    }

    public function testEenNumeriekeQuerysleutelGeeftGeenTypeError(): void
    {
        $_GET = [5 => 'x', 'naam' => 'Jansen', 'NAAM2' => 'b'];
        $this->assertSame('Jansen', Request::query('naam', ''));
        $this->assertSame('b', Request::query('naam2', ''), 'hoofdletterongevoelig, ook als er een int-sleutel in $_GET zit');
        $this->assertSame('', Request::query('bestaat_niet', ''));
    }

    public function testEenNumeriekePostsleutelGeeftGeenTypeError(): void
    {
        $_POST = [7 => 'y', 'Veld' => 'waarde'];
        $this->assertSame('waarde', Request::post('veld', ''));
        $this->assertSame('', Request::post('onbekend', ''));
    }

    public function testDeBeschermingenZittenInDeBron(): void
    {
        $bron = (string) file_get_contents(dirname(__DIR__) . '/classes/ToolbarHelper.php');
        $this->assertStringContainsString('strtolower((string) $key)', $bron);
    }
}
