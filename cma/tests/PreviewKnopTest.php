<?php
/**
 * PreviewKnopTest — de knop die de previewUrl van een formulier opent heet "Voorbeeld", of de tekst uit previewLabel
 * (bv. "Draaiboeken" bij Opleidingen); de formuliereditor bewaart die tekst. De URL van de knop (en van afterPostUrl en de
 * extra knoppen) wordt site-absoluut: "../eval_voorbeeld.php" uit de klassieke CMA opende vanaf /cma/form/<naam> in /cma/.
 *
 *   php cma/tests/TestRunner.php PreviewKnopTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/../classes/FormTemplate.php';

use Cma\FormTemplate;

class PreviewKnopTest extends TestCase
{
    public function testZonderTekstHeetDeKnopVoorbeeld(): void
    {
        foreach (['', '   '] as $leeg) {
            $html = FormTemplate::previewKnop($leeg, 3);
            $this->assertStringContainsString('<span class="btn-text">Voorbeeld</span>', $html);
            $this->assertStringContainsString('title="Voorbeeld"', $html);
            $this->assertStringContainsString('data-btn-order="3"', $html);
            $this->assertStringContainsString('data-action="preview"', $html);
        }
    }

    public function testEigenTekstOpKnopEnTooltip(): void
    {
        $html = FormTemplate::previewKnop(' Draaiboeken ', 1);
        $this->assertStringContainsString('<span class="btn-text">Draaiboeken</span>', $html);
        $this->assertStringContainsString('tb-btn--tekst', $html, 'een eigen tekst blijft op een telefoon staan');
        $this->assertStringNotContainsString('tb-btn--tekst', FormTemplate::previewKnop('', 1));
        $this->assertStringContainsString('title="Draaiboeken"', $html);
    }

    public function testTekstWordtGeescaped(): void
    {
        $html = FormTemplate::previewKnop('<b>x</b>', 1);
        $this->assertStringNotContainsString('<b>', $html);
    }

    public function testDefinitieUrlWordtSiteAbsoluut(): void
    {
        $gevallen = [
            '../eval_voorbeeld.php?template=[ID]' => '/eval_voorbeeld.php?template=[ID]',
            ' ../cma_afterpost.asp ' => '/cma_afterpost.php',
            '../eval_document.asp?guid=[guid]&pageNew=Y' => '/eval_document.php?guid=[guid]&pageNew=Y',
            '/index.php?pageaction=nieuws&ID=[id]' => '/index.php?pageaction=nieuws&ID=[id]',
            'tools.php?x=1' => '/cma/tools.php?x=1',
            '//[domein]/profiel/profile-edit.php?email=[Email]' => '//[domein]/profiel/profile-edit.php?email=[Email]',
            'https://example.org/a.asp' => 'https://example.org/a.asp',
            'javascript:alert(recordId)' => 'javascript:alert(recordId)',
            'mailto:info@example.org' => 'mailto:info@example.org',
            '#' => '#',
            '' => '',
            '   ' => '',
        ];
        foreach ($gevallen as $in => $uit) {
            $this->assertEquals($uit, FormTemplate::resolveDefinitionUrl($in), 'invoer "' . $in . '"');
        }
    }

    public function testVoorbeeldknopEnExtraKnoppenGebruikenDeOmzetting(): void
    {
        $bron = file_get_contents(dirname(__DIR__) . '/classes/FormTemplate.php');
        $this->assertStringContainsString("'previewUrl' => self::resolveDefinitionUrl(", $bron);
        $this->assertStringContainsString("'afterPostUrl' => self::resolveDefinitionUrl(", $bron);
        $this->assertStringContainsString("\$url = self::resolveDefinitionUrl((string) (\$this->arrRep[\$icon['url']][0] ?? ''));", $bron);
    }

    public function testFormuliereditorBewaartDeTekst(): void
    {
        $bron = file_get_contents(dirname(__DIR__) . '/tools/tools_formedit.php');
        $this->assertStringContainsString('id="adv-previewLabel"', $bron);
        $this->assertStringContainsString('def.previewLabel = ', $bron);
    }
}
