<?php
/**
 * Formulier E-mail log: adressen, namen en onderwerp zijn invoervelden van één regel, geen memo of tekstvak. Een textbox met
 * een maxLength boven 128 rendert FormRenderer als tekstvak.
 *
 * Run with: php cma/tests/TestRunner.php EmailLogFormTest
 */

require_once __DIR__ . '/TestRunner.php';

class EmailLogFormTest extends TestCase
{
    public function testAdresEnNaamveldenZijnEnkelregelig(): void
    {
        $form = json_decode((string) file_get_contents(dirname(__DIR__) . '/assets/forms/definitions/emaillog.json'), true);
        $types = array_column($form['fields'], 'type', 'name');
        $lengtes = array_column($form['fields'], 'maxLength', 'name');
        foreach (['mail_to', 'mail_cc', 'mail_bcc', 'mail_from', 'mail_from_name', 'mail_subject'] as $veld) {
            $this->assertTrue($types[$veld] === 'textbox', $veld);
            $this->assertTrue(($lengtes[$veld] ?? 0) <= 128, $veld . ': maxLength boven 128 geeft een tekstvak');
        }
    }
}
