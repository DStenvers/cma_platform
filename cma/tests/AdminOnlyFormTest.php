<?php

declare(strict_types=1);

/**
 * AdminOnlyFormTest — het scherm Module-instellingen is alleen voor beheerders: de groepsrechten van een gewone gebruiker geven er nooit toegang
 * toe (SecurityHelper::ADMIN_ONLY_FORMS), en de toolscatalogus toont het met de badge A.
 *
 * Run with: php cma/tests/TestRunner.php AdminOnlyFormTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\SecurityHelper;

class AdminOnlyFormTest extends TestCase
{
    public function testModuleInstellingenIsEenAdminFormulier(): void
    {
        $this->assertTrue(SecurityHelper::isAdminOnlyForm('modulesettings'));
        $this->assertTrue(SecurityHelper::isAdminOnlyForm('ModuleSettings'), 'hoofdletters tellen niet mee');
        $this->assertTrue(SecurityHelper::isAdminOnlyForm(' modulesettings '), 'spaties tellen niet mee');
        $this->assertFalse(SecurityHelper::isAdminOnlyForm('contentblocks'));
        $this->assertFalse(SecurityHelper::isAdminOnlyForm('users'), 'de andere formulieren houden hun groepsrechten');
        $this->assertFalse(SecurityHelper::isAdminOnlyForm(''));
    }

    public function testDeRechtencontroleWeigertEenNietBeheerderVoorEenAdminFormulier(): void
    {
        $bron = (string) file_get_contents(dirname(__DIR__) . '/classes/SecurityHelper.php');
        $admin = strpos($bron, 'if (self::isAdmin()) {', (int) strpos($bron, 'function checkFormRightsByName'));
        $adminOnly = strpos($bron, 'elseif (self::isAdminOnlyForm($formName))', (int) $admin);
        $ingelogd = strpos($bron, 'elseif (self::isLoggedIn()) {', (int) $admin);
        $this->assertTrue($admin !== false && $adminOnly !== false && $ingelogd !== false, 'de drie takken staan er');
        $this->assertTrue($admin < $adminOnly && $adminOnly < $ingelogd, 'eerst admin (volledig), dan het adminformulier (geen toegang), pas daarna de groepsrechten');
    }

    public function testDeToolStaatInDeCatalogusMetDeBadgeA(): void
    {
        $catalogus = (string) file_get_contents(dirname(__DIR__) . '/tools_catalog.inc');
        $this->assertTrue(
            preg_match("/'label' => 'Module-instellingen', 'badge' => 'A', 'href' => 'form\\.php\\?form=modulesettings'/", $catalogus) === 1,
            'Module-instellingen heeft de badge A'
        );
    }

    public function testHetLogZegtWaaromEenCmagWordtAfgewezen(): void
    {
        $g = 'DFF2849F-4F23-4E0B-BB4D-D4C2DACCAB02';
        $this->assertSame('cookie leeg, db=' . substr(sha1($g), 0, 6), SecurityHelper::guidAfwijzing('', $g));
        $this->assertSame('db leeg, cookie=' . substr(sha1($g), 0, 6), SecurityHelper::guidAfwijzing($g, ''));
        $this->assertSame('cookie leeg, db=leeg', SecurityHelper::guidAfwijzing('{}', null));
        $uit = SecurityHelper::guidAfwijzing($g, 'AAAAAAAA-4F23-4E0B-BB4D-D4C2DACCAB02');
        $this->assertStringContainsString('cookie=' . substr(sha1($g), 0, 6) . ' db=', $uit);
        $this->assertStringNotContainsString($g, $uit, 'de GUID zelf komt nooit in het log');
    }
}
