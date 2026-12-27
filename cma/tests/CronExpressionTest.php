<?php

declare(strict_types=1);

/**
 * CronExpressionTest — de planning in cron-notatie (Cma\Cron\CronExpression): previous() en next() rond een moment, reeksen, stappen,
 * lijsten, zondag als 0 en 7, de regel van cron voor dag én weekdag (één van beide), 29 februari, een datum die nooit komt, de overgang
 * naar zomertijd, en elke onjuiste notatie als fout.
 *
 *   php cma/tests/TestRunner.php CronExpressionTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\Cron\CronExpression;

class CronExpressionTest extends TestCase
{
    private string $tijdzone = '';

    public function setUp(): void
    {
        $this->tijdzone = date_default_timezone_get();
        date_default_timezone_set('Europe/Amsterdam');
    }

    public function tearDown(): void
    {
        date_default_timezone_set($this->tijdzone);
    }

    private static function t(string $s): DateTimeImmutable
    {
        return new DateTimeImmutable($s);
    }

    private static function f(?DateTimeImmutable $t): ?string
    {
        return $t?->format('Y-m-d H:i');
    }

    public function testElkeDagOmZesUur(): void
    {
        $c = new CronExpression('0 6 * * *');
        $this->assertEquals('2026-12-26 06:00', self::f($c->previous(self::t('2026-12-27 05:59'))));
        $this->assertEquals('2026-12-27 06:00', self::f($c->previous(self::t('2026-12-27 06:00:45'))), 'het moment zelf telt mee, op de minuut');
        $this->assertEquals('2026-12-28 06:00', self::f($c->next(self::t('2026-12-27 06:00'))), 'next() is strikt erna');
        $this->assertEquals('2026-12-27 06:00', self::f($c->next(self::t('2026-12-27 05:59:59'))));
        $this->assertTrue($c->matches(self::t('2026-12-27 06:00')));
        $this->assertFalse($c->matches(self::t('2026-12-27 06:01')));
    }

    public function testStappenEnReeksenOpWerkdagen(): void
    {
        $c = new CronExpression('*/15 8-18 * * 1-5');
        // vrijdag 1 januari 2027 18:50 -> maandag 4 januari 08:00
        $this->assertEquals('2027-01-04 08:00', self::f($c->next(self::t('2027-01-01 18:50'))));
        $this->assertEquals('2027-01-01 18:45', self::f($c->previous(self::t('2027-01-01 18:50'))));
        $this->assertEquals('2027-01-01 18:45', self::f($c->previous(self::t('2027-01-03 12:00'))), 'het weekend overslaan');
    }

    public function testLijstEnStapVanafEenGetal(): void
    {
        $c = new CronExpression('5/15,58 * * * *');
        $minuten = [];
        $t = self::t('2026-12-27 10:00');
        for ($i = 0; $i < 5; $i++) {
            $t = $c->next($t);
            $minuten[] = (int) $t->format('i');
        }
        $this->assertEquals([5, 20, 35, 50, 58], $minuten);
    }

    public function testZondagIsNulEnZeven(): void
    {
        // 27 december 2026 is een zondag
        $this->assertTrue((new CronExpression('0 9 * * 0'))->matches(self::t('2026-12-27 09:00')));
        $this->assertTrue((new CronExpression('0 9 * * 7'))->matches(self::t('2026-12-27 09:00')));
        $this->assertFalse((new CronExpression('0 9 * * 1-6'))->matches(self::t('2026-12-27 09:00')));
    }

    public function testDagOfWeekdagAlsBeideBeperkt(): void
    {
        $c = new CronExpression('0 0 13 * 5');
        $this->assertTrue($c->matches(self::t('2027-01-13 00:00')), 'de 13e, een woensdag');
        $this->assertTrue($c->matches(self::t('2027-01-01 00:00')), 'een vrijdag');
        $this->assertFalse($c->matches(self::t('2027-01-04 00:00')), 'maandag de 4e');
    }

    public function testDagMetSterIsGeenBeperkingVoorDeOfRegel(): void
    {
        // */2 begint met *: dan moeten dag en weekdag allebei kloppen (oneven dagen die een maandag zijn)
        $c = new CronExpression('0 0 */2 * 1');
        $this->assertFalse($c->matches(self::t('2027-01-06 00:00')), 'woensdag de 6e: een even dag en geen maandag');
        $this->assertFalse($c->matches(self::t('2027-01-04 00:00')), 'maandag de 4e: geen oneven dag');
        $this->assertTrue($c->matches(self::t('2027-01-11 00:00')), 'maandag de 11e');
    }

    public function testNegenentwintigFebruariEnEenDatumDieNooitKomt(): void
    {
        $this->assertEquals('2028-02-29 00:00', self::f((new CronExpression('0 0 29 2 *'))->next(self::t('2026-12-27 10:00'))));
        $this->assertNull((new CronExpression('0 0 31 2 *'))->next(self::t('2026-12-27 10:00')));
        $this->assertNull((new CronExpression('0 0 31 2 *'))->previous(self::t('2026-12-27 10:00')));
    }

    public function testDeOvergangNaarZomertijdSlaatDeDagOver(): void
    {
        // 28 maart 2027: van 2:00 naar 3:00, dus 2:30 bestaat niet
        $c = new CronExpression('30 2 * * *');
        $this->assertEquals('2027-03-29 02:30', self::f($c->next(self::t('2027-03-27 03:00'))));
        $this->assertEquals('2027-03-27 02:30', self::f($c->previous(self::t('2027-03-28 12:00'))));
        $this->assertEquals('2027-03-28 03:00', self::f((new CronExpression('0 3 * * *'))->next(self::t('2027-03-28 01:00'))));
    }

    public function testOnjuisteNotatieIsEenFout(): void
    {
        foreach (['', '0 6 * *', '* * * * * *', '60 * * * *', '* 24 * * *', '* * 0 * *', '* * * 13 *', '* * * * 8', 'a * * * *',
            '5-1 * * * *', '*/0 * * * *', '1,,2 * * * *', '@daily', '0 6 * * mon'] as $fout) {
            $gegooid = false;
            try {
                new CronExpression($fout);
            } catch (InvalidArgumentException) {
                $gegooid = true;
            }
            $this->assertTrue($gegooid, 'geen fout op "' . $fout . '"');
        }
    }

    public function testTekstIsDeNotatie(): void
    {
        $this->assertEquals('0 6 * * *', (string) new CronExpression('  0 6 * * *  '));
    }
}
