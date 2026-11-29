<?php

declare(strict_types=1);

/**
 * TestStateTest — TestState bewaart en herstelt de globale toestand, en de lijst blijft compleet:
 *  - een statische eigenschap, putenv() en een superglobal die in de test veranderen, zijn na restore() weer zoals ze waren;
 *  - elke klasse in src/helpers en cma/classes met statische eigenschappen staat in TestState::CLASSES of in NIET_GERESET (met reden).
 *
 * Run with: php cma/tests/TestRunner.php TestStateTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/TestState.php';

class TestStateTest extends TestCase
{
    public function testSnapshotEnRestoreHerstellenStatischeToestandEnOmgeving(): void
    {
        $state = TestState::snapshot();
        $debug = new \ReflectionProperty(\App\Library\Debug::class, 'enabled');
        $debug->setAccessible(true);
        $voor = $debug->getValue();
        $debug->setValue(null, !$voor);
        putenv('TESTSTATE_PROEF=1');
        $_ENV['TESTSTATE_PROEF'] = '1';
        $_GET['teststate'] = 'x';
        \App\Library\Settings::reset();

        $this->assertSame(!$voor, $debug->getValue());
        TestState::restore($state);

        $this->assertSame($voor, $debug->getValue(), 'statische eigenschap terug');
        $this->assertFalse(getenv('TESTSTATE_PROEF'), 'putenv weg');
        $this->assertFalse(isset($_ENV['TESTSTATE_PROEF']), '$_ENV terug');
        $this->assertFalse(isset($_GET['teststate']), '$_GET terug');
    }

    public function testEenOverschrevenEnvWaardeKomtTerug(): void
    {
        putenv('TESTSTATE_BESTAAT=oud');
        $state = TestState::snapshot();
        putenv('TESTSTATE_BESTAAT=nieuw');
        TestState::restore($state);
        $this->assertSame('oud', getenv('TESTSTATE_BESTAAT'));
        putenv('TESTSTATE_BESTAAT');
    }

    public function testElkeKlasseMetStatischeToestandIsOpgenomenOfUitgezonderd(): void
    {
        $root = dirname(__DIR__, 2);
        $kandidaten = [];
        foreach (glob($root . '/src/helpers/*.php') ?: [] as $f) {
            $kandidaten[] = 'App\\Library\\' . basename($f, '.php');
        }
        foreach (array_merge(glob($root . '/cma/classes/*.php') ?: [], glob($root . '/cma/classes/Services/*.php') ?: []) as $f) {
            $kandidaten[] = 'Cma\\' . str_replace('/', '\\', substr($f, strlen($root . '/cma/classes/'), -4));
        }
        $mis = [];
        foreach ($kandidaten as $fq) {
            if ((!class_exists($fq) && !trait_exists($fq)) || TestState::staticProperties($fq) === []) {
                continue;
            }
            if (!in_array($fq, TestState::CLASSES, true) && !isset(TestState::NIET_GERESET[$fq])) {
                $mis[] = $fq;
            }
        }
        $this->assertSame([], $mis, 'klassen met statische eigenschappen die niet in TestState staan: ' . implode(', ', $mis));
    }

    public function testEenKlasseStaatNietInBeideLijsten(): void
    {
        $this->assertSame([], array_intersect(TestState::CLASSES, array_keys(TestState::NIET_GERESET)));
    }
}
