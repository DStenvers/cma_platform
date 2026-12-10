<?php

declare(strict_types=1);
/**
 * Migration 9.29.0: dubbele indexen in tblCMAMonitoring weghalen.
 *
 * 9.5.0 maakte idx_CMAMonitoring_datestamp en idx_CMAMonitoring_Username aan naast de oudere tblCMAMonitoring_dat en
 * tblCMAMonitoring_user op dezelfde velden, en sommige sites hebben ook nog mon_desc op ID naast de primaire sleutel. Elke extra index
 * kost bij elke schrijfactie (en die tabel krijgt bij elke actie een regel). Welke index blijft, bepaalt IndexAdvisor::dubbeleIndexen():
 * de primaire sleutel, een unieke index, dan de idx_-naam van het platform. Alleen exact dezelfde velden in dezelfde volgorde tellen als dubbel.
 *
 * Idempotent: een tweede run vindt niets meer. Zijn de indexen niet te lezen (geen Access of geen 32-bit PowerShell), dan overgeslagen.
 */

use App\Library\Database;
use Cma\Services\IndexAdvisor;

$conn = Database::getConnection('data');
if (!$conn) {
    return ['success' => false, 'error' => 'Kan geen verbinding maken met de data-database'];
}
IndexAdvisor::forgetIndexes('data');
$alle = IndexAdvisor::existingIndexes('data');
if ($alle === null) {
    return ['success' => true, 'message' => 'Overgeslagen: de indexen zijn op deze server niet te lezen (alleen Access met 32-bit PowerShell)'];
}
$dubbel = IndexAdvisor::dubbeleIndexen($alle['tblcmamonitoring'] ?? []);
if ($dubbel === []) {
    return ['success' => true, 'message' => 'Geen dubbele indexen in tblCMAMonitoring'];
}
$messages = [];
foreach ($dubbel as $weg => $blijft) {
    $res = Database::dropIndexPDO($conn, 'tblCMAMonitoring', (string) $weg);
    if (!($res['success'] ?? false)) {
        return ['success' => false, 'error' => "Index '$weg' niet verwijderd: " . ($res['error'] ?? '')];
    }
    $messages[] = "'$weg' verwijderd (zelfde velden als '$blijft')";
}
IndexAdvisor::forgetIndexes('data');
return ['success' => true, 'message' => implode('; ', $messages)];
