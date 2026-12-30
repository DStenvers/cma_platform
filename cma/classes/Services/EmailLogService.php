<?php

declare(strict_types=1);

namespace Cma\Services;

require_once __DIR__ . '/../../autoload.php';   // dit bestand wordt ook rechtstreeks geladen (de mail-hook van App\Library\Bootstrap), zonder CMA-bootstrap

use App\Library\Arr;
use App\Library\Database;
use App\Library\Email;
use Cma\Context;

/**
 * EmailLogService
 *
 * Logs all sent emails to tblEmailLog and provides resend/delete functionality.
 * Records are automatically cleaned up after 30 days.
 */
final class EmailLogService
{
    private int $cleanupCounter = 0;

    /** @var self|null the instance behind the static hook entry (see log()), so the cleanup counter survives between mails */
    private static ?self $hook = null;

    public function __construct(private Context $context)
    {
    }

    /**
     * The entry point of the mail hook (App\Library\Bootstrap::registerEmailLog calls this statically, also on a site that has no CMA bootstrap).
     * Builds the service on the context of this request.
     */
    public static function log(array $data): void
    {
        (self::$hook ??= new self(Context::current()))->record($data);
    }

    /**
     * Log an email send attempt
     *
     * @param array $data Email data from the afterSend hook
     */
    public function record(array $data): void
    {
        try {
            $conn = $this->context->connection('data');
            if ($conn === null) return;

            // Format recipients as readable strings
            $to = self::formatAddresses($data['to'] ?? []);
            $cc = self::formatAddresses($data['cc'] ?? []);
            $bcc = self::formatAddresses($data['bcc'] ?? []);

            // Determine status
            $status = 'sent';
            if (!empty($data['simulation'])) {
                $status = 'simulated';
            } elseif (empty($data['success'])) {
                $status = 'error';
            }

            // Get current CMA user if available
            $user = '';
            try {
                $userData = $this->context->userData();
                if ($userData) {
                    $user = $userData['userFullName'] ?? $userData['userLogin'] ?? '';
                }
            } catch (\Exception $e) {
                // Not logged in or security not available
            }

            // Get environment
            $environment = $this->context->application('omgeving', '');

            // Format attachments
            $attachments = '';
            if (!empty($data['attachments'])) {
                $attachments = json_encode($data['attachments'], JSON_UNESCAPED_UNICODE);
            }

            $sql = "INSERT INTO tblEmailLog (datestamp, mail_to, mail_cc, mail_bcc, mail_from, mail_from_name, mail_subject, mail_body, mail_attachments, mail_status, mail_error, mail_environment, mail_user) VALUES (Now(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

            Database::executeOn($conn, $sql, [
                $to,
                $cc,
                $bcc,
                $data['from'] ?? '',
                $data['fromName'] ?? '',
                mb_substr($data['subject'] ?? '', 0, 255),
                $data['body'] ?? '',
                $attachments,
                $status,
                $data['error'] ?? '',
                $environment,
                $user
            ]);

            // Cleanup old records periodically (every 10th insert)
            $this->cleanupCounter++;
            if ($this->cleanupCounter % 10 === 0) {
                $this->cleanup($conn);
            }
        } catch (\Exception $e) {
            \App\Library\ErrorHandler::report($e, 'E-mail niet in de e-mail log opgeslagen');
        }
    }

    /**
     * Resend an email by ID, to the original To and CC. The BCC is left out: Email adds the administrator itself.
     *
     * @param int $id Email log record ID
     * @return array{success: bool, error: string, mode?: string, warnings?: string[]} see deliver()
     */
    public function resend(int $id): array
    {
        $record = $this->getById($id);
        if (!$record) {
            return ['success' => false, 'error' => 'E-mail niet gevonden'];
        }

        return $this->deliver(
            $record,
            self::parseAddresses((string) $record['mail_to']),
            self::parseAddresses((string) $record['mail_cc']),
            (string) $record['mail_subject'],
            (string) $record['mail_body'],
            (string) $record['mail_from'],
            (string) $record['mail_from_name']
        );
    }

    /**
     * Forward a logged email to other recipients, with an optional note above it. Sent by the sender of the site, not the original one.
     *
     * @param int    $id   Email log record ID
     * @param string $to   One or more addresses, separated by a comma or semicolon
     * @param string $note Plain text
     * @return array{success: bool, error: string, mode?: string, warnings?: string[]} see deliver()
     */
    public function forward(int $id, string $to, string $note = ''): array
    {
        $record = $this->getById($id);
        if (!$record) {
            return ['success' => false, 'error' => 'E-mail niet gevonden'];
        }

        // Every typed part has to be an address: a typo must not silently cost a recipient
        $recipients = [];
        foreach (preg_split('/[,;]+/', $to) ?: [] as $part) {
            $part = trim($part);
            if ($part === '') continue;
            $found = self::parseAddresses($part);
            $address = count($found) === 1 ? $found[0] : '';
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                return ['success' => false, 'error' => 'Geen geldig e-mailadres: ' . $part];
            }
            $recipients[] = $address;
        }
        if ($recipients === []) {
            return ['success' => false, 'error' => 'Vul een e-mailadres in om naar door te sturen'];
        }

        $subject = (string) $record['mail_subject'];
        if (!preg_match('/^(fw|fwd|doorst):/i', $subject)) {
            $subject = 'FW: ' . $subject;
        }

        return $this->deliver($record, array_values(array_unique($recipients)), [], $subject, self::forwardBody($record, $note));
    }

    /**
     * One logged email as the mail window shows it (assets/js/email-log.js).
     *
     * @return array<string, mixed>|null null when it does not exist
     */
    public function message(int $id): ?array
    {
        $record = $this->getById($id);
        if (!$record) {
            return null;
        }

        return [
            'id' => (int) $record['ID'],
            'date' => (string) $record['datestamp'],
            'from' => (string) $record['mail_from'],
            'fromName' => (string) $record['mail_from_name'],
            'fromCompany' => self::isCompany((string) $record['mail_from_name'], (string) \App\Library\Settings::get('company')),
            'to' => self::displayAddresses((string) $record['mail_to']),
            'cc' => self::displayAddresses((string) $record['mail_cc']),
            'bcc' => self::displayAddresses((string) $record['mail_bcc']),
            'subject' => (string) $record['mail_subject'],
            'body' => (string) $record['mail_body'],
            'status' => (string) $record['mail_status'],
            'error' => (string) $record['mail_error'],
            'environment' => (string) $record['mail_environment'],
            'user' => (string) $record['mail_user'],
            'attachments' => array_map(static fn(string $path): array => [
                'name' => self::fileName($path),
                'size' => is_file($path) ? (int) filesize($path) : null,
                'available' => is_file($path),
            ], self::attachmentPaths($record)),
        ];
    }

    /**
     * Send a (new) mail based on a logged one, with its attachments. Says what really happened: 'mode' is 'live', 'test' (the mail goes
     * to the administrator) or 'simulated' (nothing leaves the server), and 'warnings' names what could not be sent along.
     *
     * @param array<string, mixed> $record
     * @param string[] $to
     * @param string[] $cc
     * @return array{success: bool, error: string, mode?: string, warnings?: string[]}
     */
    private function deliver(array $record, array $to, array $cc, string $subject, string $body, string $from = '', string $fromName = ''): array
    {
        if ($to === []) {
            return ['success' => false, 'error' => 'Deze e-mail heeft geen geldig adres bij Aan'];
        }
        // Email::send() skips a mail without subject or content and still returns true
        if (trim($subject) === '' || trim(str_replace(['<br>', '<br/>'], '', $body)) === '') {
            return ['success' => false, 'error' => 'Een e-mail zonder onderwerp of inhoud wordt niet verzonden'];
        }

        try {
            $email = new Email();
            $email->setSubject($subject)->setBody($body)->setUseTemplate(false);
            if ($from !== '') {
                $email->setFrom($from, $fromName);
            }
            foreach ($to as $address) {
                $email->addRecipient($address);
            }
            foreach ($cc as $address) {
                $email->addRecipientCC($address);
            }

            $warnings = [];
            foreach (self::attachmentPaths($record) as $path) {
                if (is_file($path)) {
                    $email->addAttachment($path);
                } else {
                    $warnings[] = 'Bijlage niet meer aanwezig: ' . self::fileName($path);
                }
            }

            // Email::send() ECHOES a simulated-mail debug table on non-production
            // environments. This method feeds a JSON API (email-actions.php), so
            // any echoed HTML lands in front of the JSON body and the client's
            // strict 'json' parse fails. Buffer and discard it.
            ob_start();
            try {
                $sent = $email->send();
            } finally {
                ob_end_clean();
            }
            if (!$sent) {
                return ['success' => false, 'error' => $email->getError() ?: 'De mailserver heeft de e-mail niet aangenomen'];
            }

            $mode = $this->context->application('local', false) ? 'simulated' : ($this->context->application('test', false) ? 'test' : 'live');
            return ['success' => true, 'error' => '', 'mode' => $mode, 'warnings' => $warnings];
        } catch (\Exception $e) {
            \App\Library\ErrorHandler::report($e, 'E-mail uit de e-mail log niet verzonden');
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * The body of a forwarded mail: the note, the original header lines and the original body. The original is often a complete
     * HTML document, so the text goes inside its <body>. This is an email: mail clients need inline styles.
     *
     * @param array<string, mixed> $record
     */
    private static function forwardBody(array $record, string $note): string
    {
        $e = static fn(mixed $text): string => htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        $from = self::formatAddresses([[(string) $record['mail_from'], (string) $record['mail_from_name']]]);
        $lines = ['Van' => $from, 'Verzonden' => date('d-m-Y H:i', (int) strtotime((string) $record['datestamp'])),
            'Aan' => self::displayAddresses((string) $record['mail_to']), 'CC' => self::displayAddresses((string) $record['mail_cc']),
            'Onderwerp' => $record['mail_subject']];

        $head = trim($note) === '' ? '' : '<div>' . nl2br($e(trim($note))) . '</div><br>';
        $head .= '<div style="border-top:1px solid #cccccc;padding:8px 0 12px 0;font-family:Arial,sans-serif;font-size:13px">';
        foreach ($lines as $label => $value) {
            if (trim((string) $value) !== '') {
                $head .= '<span style="font-weight:600">' . $label . ':</span> ' . $e($value) . '<br>';
            }
        }
        $head .= '</div>';

        $body = (string) $record['mail_body'];
        if (preg_match('/<body\b[^>]*>/i', $body, $m, PREG_OFFSET_CAPTURE)) {
            return substr_replace($body, $head, $m[0][1] + strlen($m[0][0]), 0);
        }
        return $head . $body;
    }

    /**
     * @param array<string, mixed> $record
     * @return string[]
     */
    private static function attachmentPaths(array $record): array
    {
        $paths = json_decode((string) $record['mail_attachments'], true);
        return Arr::isArray($paths) ? array_values(array_map('strval', $paths)) : [];
    }

    /** The file name of a Windows or Unix path (basename() on Linux does not know the backslash). */
    private static function fileName(string $path): string
    {
        return basename(str_replace('\\', '/', $path));
    }

    /** Is the sender's name the organisation itself (setting COMPANY)? The mail window then shows the favicon. Case, quotes and markup do not count. */
    public static function isCompany(string $name, string $company): bool
    {
        $plain = static fn(string $text): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ',
            html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')), " \t\n\r'\""), 'UTF-8');
        return $plain($name) !== '' && $plain($name) === $plain($company);
    }

    /** "a@b.nl <a@b.nl>" (Email uses the address as name when there is none) reads as "a@b.nl". */
    private static function displayAddresses(string $addresses): string
    {
        return (string) preg_replace('/([^\s,;<>]+) <\1>/i', '$1', $addresses);
    }

    /**
     * Delete an email log record
     *
     * @param int $id Email log record ID
     * @return bool
     */
    public function delete(int $id): bool
    {
        try {
            $conn = $this->context->connection('data');
            if ($conn === null) return false;

            $stmt = $conn->prepare("DELETE FROM tblEmailLog WHERE ID = ?");
            $stmt->execute([$id]);
            return true;
        } catch (\Exception $e) {
            error_log('EmailLogService::delete failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Get a single email log record by ID
     *
     * @param int $id
     * @return array|null
     */
    public function getById(int $id): ?array
    {
        try {
            $conn = $this->context->connection('data');
            if ($conn === null) return null;

            // Through Database, not $conn directly: Access returns Windows-1252, and characters outside it (●) as &#9679;
            $row = Database::fetchOne("SELECT ID, datestamp, mail_from, mail_from_name, mail_subject, mail_status, mail_environment, mail_user, mail_to, mail_cc, mail_bcc, mail_body, mail_attachments, mail_error FROM tblEmailLog WHERE ID = ?", [$id], $conn);
            return $row ?: null;
        } catch (\Exception $e) {
            \App\Library\ErrorHandler::report($e, 'E-mail log record niet gelezen');
            return null;
        }
    }

    /**
     * Delete records older than EMAIL_LOG_RETENTION_DAYS
     *
     * @param \PDO|null $conn Optional connection (reuse existing)
     */
    public function cleanup(?\PDO $conn = null): void
    {
        try {
            if ($conn === null) {
                $conn = $this->context->connection('data');
            }
            if ($conn === null) return;

            $days = (int) $this->context->setting('email_log_retention_days');
            $conn->exec("DELETE FROM tblEmailLog WHERE datestamp < DateAdd('d', -{$days}, Now())");
        } catch (\Exception $e) {
            error_log('EmailLogService::cleanup failed: ' . $e->getMessage());
        }
    }

    /**
     * Format PHPMailer address array to readable string
     * Input: [[email, name], [email, name], ...]
     * Output: "Name <email>, Name2 <email2>"
     */
    private static function formatAddresses(array $addresses): string
    {
        $parts = [];
        foreach ($addresses as $addr) {
            if (Arr::isArray($addr)) {
                $email = $addr[0] ?? '';
                $name = $addr[1] ?? '';
                $parts[] = !empty($name) ? "$name <$email>" : $email;
            } else {
                $parts[] = $addr;
            }
        }
        return implode(', ', $parts);
    }

    /** A stored address list in which an address is not repeated as its own name: "a@b.nl <a@b.nl>" becomes "a@b.nl". */
    public static function withoutRepeatedAddress(string $addresses): string
    {
        return (string) preg_replace('/(^|, )([^\s<>,;]+@[^\s<>,;]+) <(\2)>(?=,|$)/i', '$1$3', $addresses);
    }

    /**
     * Parse formatted address string back to array of email addresses
     * Input: "Name <email>, Name2 <email2>" or "email1, email2"; a name may contain a comma ("Jansen, P <email>")
     * Output: ["email1", "email2"]
     */
    private static function parseAddresses(string $addressString): array
    {
        preg_match_all('/<([^<>\s]+@[^<>\s]+)>|([^\s,;<>]+@[^\s,;<>]++)(?!\s*<)/', $addressString, $m);
        return array_values(array_unique(array_map(static fn(string $a, string $b): string => $a !== '' ? $a : $b, $m[1], $m[2])));
    }
}
