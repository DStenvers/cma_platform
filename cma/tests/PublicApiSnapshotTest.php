<?php

declare(strict_types=1);

/**
 * PublicApiSnapshotTest — het vangnet onder de omvorming van de statische klassen (plans/statische-klassen.md):
 *
 *  - app_library.json: de publieke API (methoden, parameters, types) van de App\Library-facade die de live site zwaar gebruikt (Database, Request,
 *    Cookie, Settings, ...). Een methode die verdwijnt of een andere handtekening krijgt is rood. Er bijkomen mag.
 *  - cma_site_api.json: de vijf Cma\-klassen die de site rechtstreeks aanroept en precies de aanroepvormen die in mijnrino_php voorkomen
 *    (SecurityHelper::isAdmin/isLoggedIn/getCurrentUserName/getCurrentUserId, JsonFormLoader::getFormNameBySourceId, DirectoryUrlService::resolve,
 *    SystemSettings::updateEnvSetting) en de ene aanroep die App\Library zelf doet (EmailLogService::log, de mail-hook). Die moeten blijven bestaan, ook als erachter objecten komen.
 *
 * Een bewuste wijziging: UPDATE_API_SNAPSHOT=1 php cma/tests/TestRunner.php PublicApiSnapshotTest schrijft de fixtures opnieuw; de diff in git laat
 * dan zien wat er in de publieke API veranderde.
 *
 * Run with: php cma/tests/TestRunner.php PublicApiSnapshotTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

class PublicApiSnapshotTest extends TestCase
{
    private const APP_LIBRARY = [
        'Application', 'Arr', 'Cache', 'Cookie', 'Database', 'Date', 'Email', 'Encryption', 'File', 'Html', 'Log', 'RecordSet', 'Regexp', 'Request',
        'Response', 'SQL', 'Server', 'Session', 'Settings', 'Str', 'Table',
    ];

    /** klasse => methoden die de site rechtstreeks aanroept (zie plans/statische-klassen.md, sectie 3) */
    private const SITE_API = [
        'Cma\\SecurityHelper' => ['isAdmin', 'isLoggedIn', 'getCurrentUserName', 'getCurrentUserId'],
        'Cma\\JsonFormLoader' => ['getFormNameBySourceId'],
        'Cma\\Services\\DirectoryUrlService' => ['resolve'],
        'Cma\\Services\\SystemSettings' => ['updateEnvSetting'],
        'Cma\\Services\\EmailLogService' => ['log'],   // de mail-hook van App\Library\Bootstrap::registerEmailLog (ook op de site)
        'Cma\\CmaRepository' => [],
    ];

    private function handtekening(\ReflectionMethod $m): string
    {
        $p = [];
        foreach ($m->getParameters() as $par) {
            $p[] = ($par->hasType() ? $par->getType() . ' ' : '') . ($par->isVariadic() ? '...' : '') . ($par->isPassedByReference() ? '&' : '') . '$' . $par->getName()
                . ($par->isOptional() && !$par->isVariadic() ? '=' : '');
        }
        return ($m->isStatic() ? 'static ' : '') . $m->getName() . '(' . implode(', ', $p) . ')' . ($m->hasReturnType() ? ': ' . $m->getReturnType() : '');
    }

    /** @return array<string,string[]> klasse => handtekeningen (gesorteerd) */
    private function api(array $klassen, ?array $alleenMethoden = null): array
    {
        $uit = [];
        foreach ($klassen as $fq) {
            $rc = new \ReflectionClass($fq);
            $lijst = [];
            foreach ($rc->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
                if ($m->getDeclaringClass()->getName() !== $fq) {
                    continue;
                }
                if ($alleenMethoden !== null && !in_array($m->getName(), $alleenMethoden[$fq] ?? [], true)) {
                    continue;
                }
                $lijst[$m->getName()] = $this->handtekening($m);
            }
            ksort($lijst);
            $uit[$fq] = array_values($lijst);
        }
        ksort($uit);
        return $uit;
    }

    private function fixture(string $naam): string
    {
        return __DIR__ . '/fixtures/public_api/' . $naam . '.json';
    }

    private function vergelijk(string $naam, array $nu, bool $exact): void
    {
        $pad = $this->fixture($naam);
        if (getenv('UPDATE_API_SNAPSHOT') === '1' || !is_file($pad)) {
            file_put_contents($pad, json_encode($nu, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }
        $oud = json_decode((string) file_get_contents($pad), true);
        $this->assertTrue(is_array($oud), $naam . ' leesbaar');
        foreach ($oud as $klasse => $methoden) {
            $this->assertTrue(isset($nu[$klasse]), "$klasse bestaat niet meer");
            foreach ($methoden as $h) {
                $this->assertTrue(in_array($h, $nu[$klasse], true), "$klasse: handtekening verdwenen of gewijzigd: $h");
            }
            if ($exact) {
                $this->assertSame($methoden, $nu[$klasse], "$klasse: publieke API is veranderd (UPDATE_API_SNAPSHOT=1 om bewust bij te werken)");
            }
        }
    }

    public function testDeAppLibraryFacadeBehoudtZijnPubliekeApi(): void
    {
        $klassen = array_map(static fn(string $k): string => 'App\\Library\\' . $k, self::APP_LIBRARY);
        $this->vergelijk('app_library', $this->api($klassen), false);
    }

    public function testDeSiteApiVanCmaBlijftBestaan(): void
    {
        $klassen = array_keys(self::SITE_API);
        $this->vergelijk('cma_site_api', $this->api($klassen, self::SITE_API), true);
    }

    public function testDeSiteApiMethodenZijnStatischAanroepbaar(): void
    {
        foreach (self::SITE_API as $fq => $methoden) {
            foreach ($methoden as $m) {
                $rm = new \ReflectionMethod($fq, $m);
                $this->assertTrue($rm->isStatic() && $rm->isPublic(), "$fq::$m moet publiek en statisch blijven (de site roept hem zo aan)");
            }
        }
    }
}
