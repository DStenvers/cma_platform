<?php
/**
 * Combo and checklist options must not come from the browser's HTTP cache: an option added in one form
 * (a new record in the combo's source table) has to appear in the combo of another form right after saving.
 * The form controller clears its own cache (cmaComboCache, sessionStorage) on save and delete, but it cannot
 * clear an HTTP cache entry: with "public, max-age" the old options came back for the whole max-age, even after
 * a reload of the page.
 *
 *   php cma/tests/TestRunner.php ComboGeenBrowsercacheTest
 */
require_once __DIR__ . '/TestRunner.php';

class ComboGeenBrowsercacheTest extends TestCase
{
    public function testComboCombosAndChecklistAreSentWithNoCache(): int
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/form_api.php');
        $ok = (bool) preg_match("/case 'combo':\\s*case 'combos':\\s*case 'checklist':\\s*header\\('Cache-Control: private, no-cache'\\);/", $src);
        $this->assertTrue($ok, "form_api.php: combo, combos and checklist get Cache-Control: private, no-cache");
        $blok = substr($src, (int) strpos($src, "case 'combo':"), 600);
        $blok = substr($blok, 0, (int) strpos($blok, 'break;'));
        $this->assertFalse(stripos($blok, 'max-age') !== false || stripos($blok, 'Expires') !== false, 'no max-age or Expires for combo options');
        return 0;
    }

    public function testCmaComboCacheIsClearedOnSaveAndDelete(): int
    {
        $js = (string) file_get_contents(dirname(__DIR__) . '/assets/js/form-controller.js');
        $this->assertTrue(substr_count($js, 'cmaComboCache.clear();') >= 2, 'form-controller.js clears the combo cache after save and after delete');
        return 0;
    }
}
