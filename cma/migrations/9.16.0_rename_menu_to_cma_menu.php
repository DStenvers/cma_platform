<?php
/**
 * Migration 9.16.0: Rename data/menu.json -> data/cma_menu.json
 *
 * The site menu config is renamed to a cma_-prefixed name so all CMA-owned site
 * configs share a clear prefix. MenuService prefers data/cma_menu.json and falls
 * back to the legacy data/menu.json until this migration runs, so the rename is
 * safe to apply at any time. Idempotent: no-op if already renamed.
 */

// $dataDir may be pre-set by a test harness; otherwise derive it from the migration
// location (site root when the runner defines MIGRATION_RUNNING, else the cma/ parent).
if (!isset($dataDir)) {
    $basePath = defined('MIGRATION_RUNNING') ? dirname(__DIR__, 2) : dirname(__DIR__);
    $dataDir  = $basePath . '/data';
}
require_once __DIR__ . '/../classes/Services/OudeRepository.php';
echo \Cma\Services\OudeRepository::hernoemConfig($dataDir, 'menu.json', 'cma_menu.json', 'menus');
