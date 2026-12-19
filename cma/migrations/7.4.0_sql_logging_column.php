<?php
/**
 * Migration 7.4.0: SQL logging schakelaar
 *
 * - Voegt prefSqlLogging kolom toe aan tblUsers (INTEGER, default 0)
 * - Laat prefSqlThreshold staan: UserPreferences leest en bewaart hem (de drempel bleef), en migratie 6.5.0 voegt hem toe.
 *   Weghalen maakte 6.5.0 weer openstaand (schema drift) en liet het CMA tot de volgende deploy een fout melden bij het lezen
 *   van de voorkeuren. MigrationSchemaDriftTest bewaakt dat geen migratie een kolom weghaalt die een andere toevoegt.
 */

use App\Library\Database;

$conn = Database::getConnection('users');
if (!$conn) {
    return ['success' => false, 'error' => 'Kan geen verbinding maken met users database'];
}

$messages = [];

try {
    // Add prefSqlLogging column (addColumnPDO handles "already exists" gracefully)
    $result = Database::addColumnPDO($conn, 'tblUsers', 'prefSqlLogging', 'INTEGER', '0');
    if ($result['success']) {
        $messages[] = $result['message'] ?? 'Kolom prefSqlLogging toegevoegd';
    } else {
        return ['success' => false, 'error' => 'Kan prefSqlLogging niet toevoegen: ' . ($result['error'] ?? '')];
    }


    return [
        'success' => true,
        'message' => implode('; ', $messages)
    ];

} catch (\PDOException $e) {
    return [
        'success' => false,
        'error' => 'Database fout: ' . $e->getMessage()
    ];
}
