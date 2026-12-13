<?php
/**
 * AdoConstantenFsoTest.php — omgezette ASP-code gebruikt alle ADO-cursor- en lockconstanten en de File-eigenschappen van
 * FileSystemObject.
 *
 *  - Elk bestand dat ADO-constanten definieert (library/config/constants.php, het sjabloon _bootstrap_constants.inc) heeft de
 *    volledige set; Bootstrap::defineAdoConstants() definieert elke constante los, zodat een gedeeltelijke set uit een
 *    eerder geladen bestand niet tot "Undefined constant adLockPessimistic" leidt.
 *  - FsoFile kent DateCreated (methode en eigenschap) naast DateLastModified.
 *
 *   php tests/TestRunner.php AdoConstantenFsoTest
 */

require_once __DIR__ . '/TestRunner.php';

class AdoConstantenFsoTest extends TestCase
{
    private const ADO = ['adOpenForwardOnly', 'adOpenKeyset', 'adOpenDynamic', 'adOpenStatic',
        'adLockReadOnly', 'adLockPessimistic', 'adLockOptimistic', 'adLockBatchOptimistic'];

    public function testElkConstantenbestandHeeftDeVolledigeSet(): void
    {
        foreach (['library/config/constants.php', 'templates/_bootstrap_constants.inc'] as $rel) {
            $bron = (string) file_get_contents(__DIR__ . '/../../' . $rel);
            foreach (self::ADO as $naam) {
                $this->assertTrue(strpos($bron, "define('$naam',") !== false, "$rel definieert $naam");
            }
        }
    }

    public function testBootstrapDefinieertElkeConstanteLos(): void
    {
        $bron = (string) file_get_contents(__DIR__ . '/../../src/helpers/Bootstrap.php');
        $this->assertTrue(preg_match('/function defineAdoConstants\(\).*?\n    \}/s', $bron, $m) === 1, 'defineAdoConstants gevonden');
        $this->assertFalse(strpos($m[0], "if (defined('adOpenForwardOnly')) {\n            return;") !== false,
            'geen vroege return op adOpenForwardOnly');
        foreach (self::ADO as $naam) {
            $this->assertTrue(strpos($m[0], "'$naam' =>") !== false, "Bootstrap kent $naam");
        }
        $this->assertTrue(strpos($m[0], 'if (!defined($name))') !== false, 'per constante: alleen als hij nog niet bestaat');
    }

    public function testFsoFileDateCreated(): void
    {
        require_once __DIR__ . '/../../src/library/FileSystemObject.php';
        $pad = tempnam(sys_get_temp_dir(), 'fso');
        try {
            $f = (new \App\Library\FileSystemObject())->GetFile($pad);
            $verwacht = date('Y-m-d H:i:s', filectime($pad));
            $this->assertEquals($verwacht, $f->dateCreated(), 'methode dateCreated()');
            $this->assertEquals($verwacht, $f->DateCreated(), 'hoofdletters, zoals in VBScript');
            $this->assertEquals($verwacht, $f->DateCreated, 'als eigenschap');
        } finally {
            @unlink($pad);
        }
        $this->assertEquals('', (new \App\Library\FileSystemObject())->GetFile($pad)->dateCreated(), 'zonder bestand een lege tekst');
    }
}
