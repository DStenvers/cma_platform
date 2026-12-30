<?php

declare(strict_types=1);
/**
 * Migration 9.33.0: in tblEmailLog staat het adres van een ontvanger zonder naam één keer ("a@b.nl" in plaats van "a@b.nl <a@b.nl>").
 *
 * Alleen Aan, CC en BCC, en alleen waar het adres als zijn eigen naam herhaald is; een echte naam blijft staan. Een lange lijst (kan bij
 * lezen of schrijven afgekapt zijn) en een waarde met een vraagteken (mogelijk een onleesbaar teken) blijven zoals ze zijn.
 * Idempotent: een tweede keer vindt hij niets meer.
 */

use App\Library\Database;
use Cma\Services\EmailLogService;

$conn = Database::getConnection('data');
if (!$conn) {
    return ['success' => false, 'error' => 'Kan geen verbinding maken met de data-database'];
}
if (!Database::tableExistsPDO($conn, 'tblEmailLog')) {
    return ['success' => true, 'message' => 'geen e-maillog op deze site'];
}

$aangepast = 0;
$conn->beginTransaction();
try {
    foreach (Database::fetchAll('SELECT ID, mail_to, mail_cc, mail_bcc FROM tblEmailLog', [], $conn) as $rij) {
        $nieuw = [];
        foreach (['mail_to', 'mail_cc', 'mail_bcc'] as $kolom) {
            $oud = (string) ($rij[$kolom] ?? '');
            if ($oud === '' || strlen($oud) > 4000 || str_contains($oud, '?')) {
                continue;
            }
            $schoon = EmailLogService::withoutRepeatedAddress($oud);
            if ($schoon !== $oud) {
                $nieuw[$kolom] = $schoon;
            }
        }
        if ($nieuw !== []) {
            Database::executeOn($conn, 'UPDATE tblEmailLog SET ' . implode(' = ?, ', array_keys($nieuw)) . ' = ? WHERE ID = ?', [...array_values($nieuw), (int) $rij['ID']]);
            $aangepast++;
        }
    }
    $conn->commit();
} catch (\Throwable $e) {
    $conn->rollBack();
    return ['success' => false, 'error' => 'E-maillog niet aangepast: ' . $e->getMessage()];
}

return ['success' => true, 'message' => $aangepast === 0 ? 'geen dubbele adressen in het e-maillog' : "$aangepast e-mail(s) in het log met het adres één keer"];
