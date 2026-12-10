<?php
/**
 * Een leeg verplicht veld (Access -3701) wordt voor de gebruiker "Het veld '…' is verplicht".
 *
 * Run with: php cma/tests/TestRunner.php DbFoutTekstTest
 */

require_once __DIR__ . '/TestRunner.php';

class DbFoutTekstTest extends TestCase
{
    public function testEngelseEnNederlandseDriver(): void
    {
        require_once dirname(__DIR__) . '/classes/DbFoutTekst.php';
        $verwacht = "Het veld 'tblUsers.userPassword' is verplicht";
        $this->assertSame($verwacht, \Cma\DbFoutTekst::vriendelijk("-3701 You must enter a value in the 'tblUsers.userPassword' field."));
        $this->assertSame($verwacht, \Cma\DbFoutTekst::vriendelijk('SQLSTATE[HY000]: General error: -3701 [Microsoft][ODBC Microsoft Access Driver] You must enter a value in the \'tblUsers.userPassword\' field. (SQLExecDirect)'));
        $this->assertSame($verwacht, \Cma\DbFoutTekst::vriendelijk('[Microsoft][ODBC Microsoft Access-stuurprogramma] Voer een waarde in voor het veld tblUsers.userPassword.'));
    }

    public function testAndereMeldingBlijftGelijk(): void
    {
        require_once dirname(__DIR__) . '/classes/DbFoutTekst.php';
        $this->assertSame('Iets anders', \Cma\DbFoutTekst::vriendelijk('Iets anders'));
    }

    public function testAntwoordVertaaltOokDeRijenVanResults(): void
    {
        require_once dirname(__DIR__) . '/classes/DbFoutTekst.php';
        $a = \Cma\DbFoutTekst::antwoord(['success' => false, 'error' => "You must enter a value in the 'tblX.a' field", 'results' => [['error' => "You must enter a value in the 'tblX.b' field"], ['success' => true]]]);
        $this->assertSame("Het veld 'tblX.a' is verplicht", $a['error']);
        $this->assertSame("Het veld 'tblX.b' is verplicht", $a['results'][0]['error']);
        $this->assertTrue($a['results'][1]['success']);
    }
}
