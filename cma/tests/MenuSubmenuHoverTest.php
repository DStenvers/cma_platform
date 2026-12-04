<?php
/**
 * Het zwevende submenu van het CMA-hoofdmenu (main.js, main.css, main.php): bij hover over een groepskop, bij een ingeklapte
 * menubalk en bij een uitgeklapte balk voor een groep die dicht staat. Statische controle op de bron; het gedrag wordt in een
 * browser getest door de site die het platform gebruikt.
 *
 * Run with: php cma/tests/TestRunner.php MenuSubmenuHoverTest
 */

require_once __DIR__ . '/TestRunner.php';

class MenuSubmenuHoverTest extends TestCase
{
    private function lees(string $pad): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../' . $pad));
    }

    public function testOokBijEenUitgeklapteBalk(): void
    {
        $js = $this->lees('assets/js/main.js');
        $this->assertStringContainsString("!sidebar.classList.contains('collapsed') && menuGroup.classList.contains('expanded')", $js);
        $this->assertStringContainsString('positionMenuPopup(sidebar, menuGroup);', $js);
        $css = $this->lees('assets/css/main.css');
        $this->assertStringContainsString('.cma-sidebar .cma-menu-group.popup-active .cma-menu-popup', $css);
    }

    public function testAlleenAanklikbareItems(): void
    {
        // de naam van het hoofdmenu staat al op de groepskop; in het submenu alleen items die iets doen
        $this->assertStringNotContainsString('cma-menu-popup-title', $this->lees('main.php'));
        $this->assertStringNotContainsString('cma-menu-popup-title', $this->lees('assets/css/main.css'));
    }

    public function testGeenMargeEnGeenPijltje(): void
    {
        $css = $this->lees('assets/css/main.css');
        $this->assertTrue((bool) preg_match('/\n\.cma-sidebar \.cma-menu-popup \{[^}]*\n    padding: 0;/', $css), 'geen marge boven en onder in het submenu');
        $this->assertStringNotContainsString('.cma-menu-popup::before', $css);
        $this->assertStringNotContainsString('popup-pijl', $this->lees('assets/js/main.js'));
    }

    public function testGeenTooltipOverHetSubmenu(): void
    {
        $php = $this->lees('main.php');
        $this->assertFalse((bool) preg_match('/cma-menu-group-icon lnr [^\n]*title="<\?= Server::htmlEncode\(\$menu/', $php));
    }
}
