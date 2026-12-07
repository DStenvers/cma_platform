<?php
/**
 * De automatische breedte van de labelkolom komt van de server (FormTemplate::autoLabelWidth): de client heeft geen veldenlijst en gaf altijd 150px.
 *
 * Run with: php cma/tests/TestRunner.php LabelBreedteAutoTest
 */

require_once __DIR__ . '/TestRunner.php';

class LabelBreedteAutoTest extends TestCase
{
    public function testBreedteVolgtHetLangsteBijschrift(): void
    {
        require_once dirname(__DIR__) . '/classes/FormRenderer.php';
        require_once dirname(__DIR__) . '/classes/FormTemplate.php';
        $this->assertSame(150, \Cma\FormTemplate::autoLabelWidth([]));
        $this->assertSame(110, \Cma\FormTemplate::autoLabelWidth(['Code']));
        $this->assertSame((int) round(30 * 6.5 + 10), \Cma\FormTemplate::autoLabelWidth(['Code', str_repeat('x', 30)]));
        $this->assertSame(360, \Cma\FormTemplate::autoLabelWidth([str_repeat('x', 90)]));
        // opmaak, entiteiten en regels na <br> tellen per regel: 'Titel x' (7) is de langste
        $this->assertSame(110, \Cma\FormTemplate::autoLabelWidth(['<b>Titel</b>&nbsp;x<br>kort']));
        // een groepsscheiding telt niet mee
        $this->assertSame(150, \Cma\FormTemplate::autoLabelWidth([str_repeat('x', 40)], [\Cma\FormRenderer::TYPE_GROUPSEPARATOR]));
    }

    public function testClientGebruiktDeServerBreedte(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__) . '/assets/js/form-controller.js');
        $this->assertStringContainsString('labelColumnWidthAuto', $js);
    }
}
