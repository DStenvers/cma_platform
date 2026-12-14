<?php
/**
 * PreviewKnopTest — de knop die de previewUrl van een formulier opent heet "Voorbeeld", of de tekst uit previewLabel
 * (bv. "Draaiboeken" bij Opleidingen); de formuliereditor bewaart die tekst.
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
        $this->assertStringContainsString('title="Draaiboeken"', $html);
    }

    public function testTekstWordtGeescaped(): void
    {
        $html = FormTemplate::previewKnop('<b>x</b>', 1);
        $this->assertStringNotContainsString('<b>', $html);
    }

    public function testFormuliereditorBewaartDeTekst(): void
    {
        $bron = file_get_contents(dirname(__DIR__) . '/tools/tools_formedit.php');
        $this->assertStringContainsString('id="adv-previewLabel"', $bron);
        $this->assertStringContainsString('def.previewLabel = ', $bron);
    }
}
