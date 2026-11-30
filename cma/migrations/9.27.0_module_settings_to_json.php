<?php

declare(strict_types=1);

/**
 * Migration 9.27.0: module-instellingen van de tabel naar data/module_settings.json
 *
 * De module-parameters stonden in tblCMAModuleParameters (en bij de klassieke CMA in tblModuleParameters). Ze staan nu in
 * data/module_settings.json, bewerkt met het scherm Module-instellingen en gelezen met Cma\Services\ModuleParameters::get()/all().
 * Deze migratie neemt de rijen eenmalig over. Zie Cma\Services\ModuleSettingsMigrator voor de regels: niets wordt overschreven of
 * verwijderd, een tweede run doet niets, en lukt het schrijven niet dan faalt de migratie met de reden en blijft de versie ongewijzigd.
 */

use App\Library\Database;
use Cma\Services\ModuleSettingsMigrator;

require_once dirname(__DIR__) . '/autoload.php';

$conn = null;
try {
    $conn = Database::getConnection('data');
} catch (\Throwable $e) {
    return ['success' => false, 'message' => "Geen verbinding met database 'data': " . $e->getMessage()];
}

return ModuleSettingsMigrator::migrate($conn instanceof \PDO ? $conn : null);
