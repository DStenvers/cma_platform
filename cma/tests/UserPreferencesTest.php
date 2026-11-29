<?php

declare(strict_types=1);

/**
 * UserPreferencesTest — de voorkeuren van een CMA-gebruiker (tblUsers + cookies), via een UserPreferences met een eigen Context:
 * een stubverbinding en een vaste klok, geen globale toestand.
 *
 * Run with: php cma/tests/TestRunner.php UserPreferencesTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/StubConnection.php';
require_once __DIR__ . '/TestState.php';

use Cma\Context;
use Cma\Services\UserPreferences;

class UserPreferencesTest extends TestCase
{
    private array $state = [];
    private StubConnection $conn;

    public function setUp(): void
    {
        $this->state = TestState::snapshot();
        $this->conn = StubConnection::create();
        unset($_COOKIE['cma_theme'], $_COOKIE['cma_menu_style'], $_COOKIE['cma_popup_style'], $_COOKIE['cma_debug_mode'], $_COOKIE['cma_debug_overlay'], $_COOKIE['cma_sql_threshold']);
    }

    public function tearDown(): void
    {
        TestState::restore($this->state);
    }

    private function dienst(): UserPreferences
    {
        return new UserPreferences(Context::forTest([
            'connection' => fn(string $naam): \PDO => $this->conn,
            'setting' => static fn(string $k, mixed $d = null): mixed => $k === 'preference_cookie_days' ? 30 : $d,
        ]));
    }

    public function testZonderGebruikerZijnHetDeStandaardwaarden(): void
    {
        $p = $this->dienst()->load(0);
        $this->assertSame('light', $p['prefTheme']);
        $this->assertSame('sidebar', $p['prefMenuStyle']);
        $this->assertSame(-1, $p['prefSqlThreshold']);
        $this->assertSame([], $this->conn->getCalls(), 'geen query voor een anonieme gebruiker');
    }

    public function testDeDatabaseWaardenGaanVoorOpDeStandaard(): void
    {
        $this->conn->enqueueResult([['prefTheme' => 'dark', 'prefMenuStyle' => null, 'prefPopupStyle' => 'popup', 'prefDebugMode' => 1, 'prefDebugOverlay' => 0, 'prefSqlThreshold' => 100]]);
        $p = $this->dienst()->load(7);
        $this->assertSame('dark', $p['prefTheme']);
        $this->assertSame('sidebar', $p['prefMenuStyle'], 'NULL in de database: de cookie of de standaard');
        $this->assertSame('popup', $p['prefPopupStyle']);
        $this->assertTrue((bool) $p['prefDebugMode']);
        $this->assertSame(100, $p['prefSqlThreshold']);
        $sql = (string) $this->conn->getLastCall()['sql'];
        $this->assertStringContainsString('[tblUsers]', $sql, 'dezelfde tabel (de processor schrijft de namen tussen haakjes)');
        $this->assertStringContainsString('[ID] = 7', $sql);
    }

    public function testEenCookieVultEenLegeDatabasewaardeAan(): void
    {
        $_COOKIE['cma_menu_style'] = 'top';
        $this->conn->enqueueResult([['prefTheme' => 'dark', 'prefMenuStyle' => null]]);
        $this->assertSame('top', $this->dienst()->load(7)['prefMenuStyle']);
    }

    public function testZonderRijValtHetTerugOpDeCookies(): void
    {
        $_COOKIE['cma_theme'] = 'dark';
        $_COOKIE['cma_sql_threshold'] = '250';
        $this->conn->enqueueResult([]);
        $p = $this->dienst()->load(7);
        $this->assertSame('dark', $p['prefTheme']);
        $this->assertSame(250, $p['prefSqlThreshold']);
    }

    public function testOpslaanSchrijftNaarDeDatabaseMetGeldigeWaarden(): void
    {
        $this->assertFalse($this->dienst()->save(0, ['prefTheme' => 'dark']), 'zonder gebruiker niets opslaan');
        $this->assertTrue($this->dienst()->save(7, ['prefTheme' => "da'rk", 'prefDebugMode' => true, 'prefSqlThreshold' => '50']));
        $sql = (string) $this->conn->getLastCall()['sql'];
        $this->assertStringContainsString('UPDATE tblUsers SET', $sql);
        $this->assertStringContainsString('WHERE ID = 7', $sql);
        $this->assertStringContainsString('prefDebugMode = 1', $sql);
        $this->assertStringContainsString('prefSqlThreshold = 50', $sql);
        $this->assertStringNotContainsString("da'rk", $sql, 'een aanhalingsteken in een waarde wordt veilig gemaakt');
    }

    public function testEenFoutBijHetOpslaanBreektNietAf(): void
    {
        $this->conn->enqueueException(new \PDOException('kolom ontbreekt'));
        $this->assertTrue($this->dienst()->save(7, ['prefTheme' => 'dark']), 'de cookies worden toch gezet; de beheerder krijgt een melding');
    }

    public function testDeSqlDrempelsBlijvenBeschikbaarAlsConstante(): void
    {
        $this->assertSame([-1, 0, 50, 100, 250], UserPreferences::SQL_THRESHOLDS);
    }
}
