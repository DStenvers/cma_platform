<?php
/**
 * Formulier E-mail log: adressen en namen zijn invoervelden van één regel, geen memo.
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
        foreach (['mail_to', 'mail_cc', 'mail_bcc', 'mail_from', 'mail_from_name'] as $veld) {
            $this->assertTrue($types[$veld] === 'textbox', $veld);
        }
    }
}
