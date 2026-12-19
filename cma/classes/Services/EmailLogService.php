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
     * Resend an email by ID
     *
     * @param int $id Email log record ID
     * @return array ['success' => bool, 'error' => string]
     */
    public function resend(int $id): array
    {
        try {
            $record = $this->getById($id);
            if (!$record) {
                return ['success' => false, 'error' => 'E-mail niet gevonden'];
            }

            $email = new Email();
            $email->setSubject($record['mail_subject'])
                  ->setBody($record['mail_body'])
                  ->setFrom($record['mail_from'], $record['mail_from_name'])
                  ->setUseTemplate(false);

            // Parse and add recipients
            $recipients = self::parseAddresses($record['mail_to']);
            foreach ($recipients as $addr) {
                $email->addRecipient($addr);
            }

            // Parse and add CC
            if (!empty($record['mail_cc'])) {
                $ccRecipients = self::parseAddresses($record['mail_cc']);
                foreach ($ccRecipients as $addr) {
                    $email->addRecipientsCC($addr);
                }
            }

            // Add attachments if they still exist
            if (!empty($record['mail_attachments'])) {
                $attachments = json_decode($record['mail_attachments'], true);
                if (Arr::isArray($attachments)) {
                    foreach ($attachments as $path) {
                        if (file_exists((string) $path)) {
                            $email->addAttachment($path);
                        }
                    }
                }
            }

            // Email::send() ECHOES a simulated-mail debug table on non-production
            // environments. This method feeds a JSON API (email-actions.php), so
            // any echoed HTML lands in front of the JSON body and the client's
            // strict 'json' parse fails ("Kan de e-mail actie niet uitvoeren"
            // while the mail was actually handled). Buffer and discard it.
            ob_start();
            $sent = $email->send();
            ob_end_clean();
            if (!$sent) {
                return ['success' => false, 'error' => $email->getError()];
            }

            return ['success' => true, 'error' => ''];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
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

            $stmt = $conn->prepare("SELECT ID, datestamp, mail_from, mail_from_name, mail_subject, mail_status, mail_environment, mail_user, mail_to, mail_cc, mail_bcc, mail_body, mail_attachments, mail_error FROM tblEmailLog WHERE ID = ?");
            $stmt->execute([$id]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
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

    /**
     * Parse formatted address string back to array of email addresses
     * Input: "Name <email>, Name2 <email2>" or "email1, email2"
     * Output: ["email1", "email2"]
     */
    private static function parseAddresses(string $addressString): array
    {
        $addresses = [];
        $parts = explode(',', $addressString);
        foreach ($parts as $part) {
            $part = trim($part);
            if (empty($part)) continue;
            // Extract email from "Name <email>" format
            if (preg_match('/<([^>]+)>/', $part, $m)) {
                $addresses[] = $m[1];
            } else {
                $addresses[] = $part;
            }
        }
        return $addresses;
    }
}
