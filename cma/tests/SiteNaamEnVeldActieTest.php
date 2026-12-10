<?php
/**
 * Cma\SiteNaam (klantspecifiek gedrag op de sitenaam, als tekst vergeleken) en de actie "delete" van een veld:
 * JsonFormLoader leest "action" in, FormRenderer maakt het label van zo'n veld rood (veld-delete).
 *
 * Run with: php tests/TestRunner.php SiteNaamEnVeldActieTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/FormControlHelper.php';
require_once dirname(__DIR__) . '/classes/FormRenderer.php';
require_once dirname(__DIR__) . '/classes/SiteNaam.php';
require_once dirname(__DIR__) . '/classes/form_constants.php';
require_once dirname(__DIR__) . '/classes/JsonFormLoader.php';
require_once dirname(__DIR__) . '/classes/FormTemplate.php';

use Cma\FormRenderer;
use Cma\SiteNaam;

class SiteNaamEnVeldActieTest extends TestCase
{
    private $bewaar;

    public function setUp(): void
    {
        $this->bewaar = $GLOBALS['Application'] ?? null;
    }

    public function tearDown(): void
    {
        $GLOBALS['Application'] = $this->bewaar;
    }

    public function testSiteNaamVergelijktTekstZonderOpmaak(): void
    {
        $GLOBALS['Application'] = ['appname' => 'mijn <font class=green>&bull;</font> RINO', 'company' => 'mijn <font class=green>&bull;</font> RINO', 'org' => 'RINO amsterdam'];
        $this->assertTrue(SiteNaam::is('mijn•RINO'), 'appname met HTML en entiteit');
        $this->assertTrue(SiteNaam::is('RINO Amsterdam'), 'org, hoofdletters en spatie maken niet uit');
        $this->assertFalse(SiteNaam::is('RINO Portal'));
        $this->assertFalse(SiteNaam::is('RINO'), 'geen deel-overeenkomst');
        $this->assertFalse(SiteNaam::is(''));
    }

    public function testLiteratuurPluginStandaardUit(): void
    {
        $GLOBALS['Application'] = ['appname' => 'mijn <font class=green>&bull;</font> RINO'];
        $this->assertFalse(\Cma\FormTemplate::literatuurPlugin(), 'ook voor mijn•RINO standaard uit');
        $GLOBALS['Application']['cma_literatuur_plugin'] = true;
        $this->assertTrue(\Cma\FormTemplate::literatuurPlugin(), 'alleen als de site hem aanzet');
    }

    public function testAndereKlantIsGeenRino(): void
    {
        $GLOBALS['Application'] = ['appname' => 'Andere klant', 'company' => 'Andere klant BV'];
        $this->assertFalse(SiteNaam::is('mijn•RINO'));
        $this->assertFalse(SiteNaam::is('RINO Amsterdam'));
    }

    public function testLabelVanEenVeldOpDeleteIsRood(): void
    {
        $uit = FormRenderer::renderFormRow('oud', 'Oud veld', '<input name="oud">', ['action' => 'delete']);
        $this->assertStringContainsString('<td class="c1 veld-delete" title="' . FormRenderer::DELETE_TITLE . '">Oud veld</td>', $uit);
        $uit = FormRenderer::renderFormRow('oud', 'Oud veld', '<input name="oud">', ['action' => 'Delete ', 'groupId' => 2]);
        $this->assertStringContainsString('<td class="c1_g veld-delete"', $uit, 'ook in een groep, hoofdletterongevoelig');
    }

    public function testAndereActieGeeftGewoonLabel(): void
    {
        foreach (['', 'vervalt', 'beheer'] as $actie) {
            $uit = FormRenderer::renderFormRow('naam', 'Naam', '<input name="naam">', ['action' => $actie]);
            $this->assertStringContainsString('<td class="c1">Naam</td>', $uit);
            $this->assertStringNotContainsString('veld-delete', $uit);
        }
    }

    public function testCssMaaktHetLabelRood(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__) . '/assets/css/form.css');
        $this->assertStringContainsString('td.c1.veld-delete', $css);
        $this->assertStringContainsString('.next_col > span.veld-delete', $css);
        $this->assertMatchesRegularExpression('/veld-delete\s*\{[^}]*color:\s*#c00000;[^}]*text-decoration:\s*line-through/', $css, 'rood én doorgestreept');
    }

    public function testLoaderLeestDeActie(): void
    {
        $m = new ReflectionMethod(\Cma\JsonFormLoader::class, 'convertToLegacyFormat');
        $m->setAccessible(true);
        $legacy = $m->invoke(null, ['table' => 't', 'idField' => 'ID', 'fields' => [
            ['name' => 'a', 'type' => 'textbox', 'caption' => 'A', 'action' => 'delete'],
            ['name' => 'b', 'type' => 'textbox', 'caption' => 'B'],
        ]]);
        $this->assertSame(['delete', ''], array_values($legacy[\Q_FORM_ACTIE]));
    }
}
