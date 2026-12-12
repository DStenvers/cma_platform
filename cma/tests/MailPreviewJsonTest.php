<?php
/**
 * MailPreviewJsonTest.php — the mail preview never lands in a JSON response.
 *
 * Locally (and on test, where a site may show it) a mail is not sent but shown as a
 * preview table: LibMailer::ShowPreview() and Email::showPreview() echo it. An AJAX route
 * that mails (Ajax::run() sets Content-Type: application/json first) then answered with
 * its JSON followed by the table, which the client could not parse ("onbekende fout").
 * Both previews now stay silent when Response::isJson() says the response is JSON.
 *
 * headers_list() is always empty on the CLI, so Response::isJson() takes the headers as
 * an argument for the behaviour; the two previews are guarded on the source.
 *
 *   php tests/TestRunner.php MailPreviewJsonTest
 */
require_once __DIR__ . '/TestRunner.php';

use App\Library\Response;

class MailPreviewJsonTest extends TestCase
{
    public function testJsonContentTypeIsJson(): void
    {
        $this->assertTrue(Response::isJson(['Content-Type: application/json; charset=utf-8']), 'the header Ajax::run() sets');
        $this->assertTrue(Response::isJson(['X-Powered-By: PHP', 'content-type: application/problem+json']), 'any JSON type, header name case-insensitive');
    }

    public function testOtherResponsesAreNotJson(): void
    {
        $this->assertFalse(Response::isJson([]), 'no headers: an ordinary page');
        $this->assertFalse(Response::isJson(['Content-Type: text/html; charset=UTF-8']), 'an HTML page');
        $this->assertFalse(Response::isJson(['X-Json-Hint: application/json']), 'only the Content-Type header counts');
    }

    public function testCliWithoutHeadersIsNotJson(): void
    {
        $this->assertFalse(Response::isJson(), 'headers_list() is empty on the CLI');
    }

    public function testLibMailerPreviewChecksForJson(): void
    {
        $s = (string) file_get_contents(__DIR__ . '/../../library/classes/class_mailer.inc');
        $i = strpos($s, 'public function ShowPreview(');
        $this->assertTrue($i !== false, 'LibMailer::ShowPreview exists');
        $this->assertStringContainsString('Response::isJson()', substr($s, $i, strpos($s, 'echo', $i) - $i), 'LibMailer::ShowPreview returns before its first echo in a JSON response');
    }

    public function testEmailPreviewChecksForJson(): void
    {
        $s = (string) file_get_contents(__DIR__ . '/../../src/helpers/Email.php');
        $i = strpos($s, 'private function showPreview(');
        $this->assertTrue($i !== false, 'Email::showPreview exists');
        $this->assertStringContainsString('Response::isJson()', substr($s, $i, strpos($s, 'echo', $i) - $i), 'Email::showPreview returns before its first echo in a JSON response');
    }
}
