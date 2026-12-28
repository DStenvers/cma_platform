<?php
/**
 * GedeeldBestand leest een bestand dat andere requests tegelijk beschrijven met LOCK_EX. Op Windows mislukt fgets() zolang een schrijver
 * het bestand vergrendeld houdt ("Read of 8192 bytes failed with errno=13 Permission denied") en stopt een leeslus stil halverwege; de
 * test met een echt tweede PHP-proces laat zien dat GedeeldBestand wacht en alles leest.
 */
require_once __DIR__ . '/TestRunner.php';
cma_test_laad_autoload(); // via de autoloader: in een site staat het platform onder vendor/, niet naast cma/

use App\Library\GedeeldBestand;

class GedeeldBestandTest extends TestCase
{
    private string $pad;

    public function setUp(): void
    {
        $this->pad = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gedeeld-' . bin2hex(random_bytes(6)) . '.log';
    }

    public function tearDown(): void
    {
        @unlink($this->pad);
        @unlink($this->pad . '.slot');
    }

    private function regels(int $vanaf = 0): array
    {
        return iterator_to_array(GedeeldBestand::regels($this->pad, $vanaf), false);
    }

    public function testElkeRegelMetZijnRegeleinde(): void
    {
        file_put_contents($this->pad, "een\ntwee\r\ndrie");
        $this->assertSame(["een\n", "twee\r\n", 'drie'], $this->regels(), 'ook de laatste regel zonder regeleinde');
    }

    public function testRegelsOverDeGrensVanEenBlok(): void
    {
        // Meer dan één blok (256 KB), met een regel die over de grens loopt.
        $verwacht = [];
        for ($i = 0; $i < 3000; $i++) {
            $verwacht[] = str_repeat(chr(97 + $i % 26), 150) . " $i\n";
        }
        $verwacht[] = str_repeat('x', 300000) . "\n";
        $verwacht[] = "laatste\n";
        file_put_contents($this->pad, implode('', $verwacht));
        $this->assertSame($verwacht, $this->regels());
    }

    public function testVanafEenPositieZonderDeAangesnedenRegel(): void
    {
        file_put_contents($this->pad, "regel 1\nregel 2\nregel 3\n");
        $this->assertSame(["regel 2\n", "regel 3\n"], $this->regels(3), 'midden in regel 1 begonnen: die valt weg');
        $this->assertSame(["regel 3\n"], $this->regels(8), 'precies aan het begin van regel 2: ook die telt als aangesneden');
        $this->assertSame(["regel 1\n", "regel 2\n", "regel 3\n"], $this->regels(0));
    }

    public function testGeenBestand(): void
    {
        $this->assertSame([], $this->regels(), 'geen bestand: geen regels, geen fout');
        $this->assertFalse(GedeeldBestand::lees($this->pad));
        $this->assertSame([], $this->regels(10));
    }

    public function testLeesGeeftDeInhoud(): void
    {
        file_put_contents($this->pad, '1798473323.123456');
        $this->assertSame('1798473323.123456', GedeeldBestand::lees($this->pad));
        file_put_contents($this->pad, '');
        $this->assertSame('', GedeeldBestand::lees($this->pad));
    }

    /**
     * Een tweede PHP-procedure houdt het bestand met LOCK_EX vast en voegt daarna een regel toe, zoals een request dat logt. De lezer
     * wacht tot hij klaar is en leest alle regels, ook de nieuwe. Met een gewone fgets() mislukt de lezing op Windows in die tijd.
     */
    public function testWachtOpEenSchrijverMetLockEx(): void
    {
        file_put_contents($this->pad, "oud 1\noud 2\n");
        $slot = $this->pad . '.slot';
        $script = '$h = fopen(' . var_export($this->pad, true) . ', "a"); flock($h, LOCK_EX); file_put_contents(' . var_export($slot, true)
            . ', "1"); usleep(700000); fwrite($h, "nieuw\n"); fflush($h); flock($h, LOCK_UN); fclose($h);';
        $proces = proc_open([PHP_BINARY, '-n', '-r', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pijpen);
        $this->assertTrue(is_resource($proces), 'de schrijver start');
        $tot = microtime(true) + 10;
        while (!is_file($slot) && microtime(true) < $tot) {
            usleep(10000);
        }
        $this->assertTrue(is_file($slot), 'de schrijver heeft het bestand vergrendeld');

        if (PHP_OS_FAMILY === 'Windows') {
            // Zonder GedeeldBestand: de gewone lezing mislukt zolang de vergrendeling staat.
            $h = fopen($this->pad, 'rb');
            $gewoon = @fgets($h);
            fclose($h);
            $this->assertFalse($gewoon, 'op Windows mislukt fgets() terwijl een ander het bestand met LOCK_EX vasthoudt');
            $this->assertFalse(@file_get_contents($this->pad) === "oud 1\noud 2\n", 'en file_get_contents() ook');
        }

        $begin = microtime(true);
        $gelezen = $this->regels();
        $gewacht = microtime(true) - $begin;
        foreach ($pijpen as $p) {
            fclose($p);
        }
        proc_close($proces);
        $this->assertSame(["oud 1\n", "oud 2\n", "nieuw\n"], $gelezen, 'alles gelezen, ook de regel die de schrijver toevoegde');
        $this->assertGreaterThan(0.2, $gewacht, 'de lezer wachtte op de schrijver');
        $this->assertSame("oud 1\noud 2\nnieuw\n", GedeeldBestand::lees($this->pad));
    }
}
