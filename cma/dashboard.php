<?php
/**
 * CMA Dashboard
 * Shows menu items in a card-based grid layout
 */

use App\Library\Arr;
use App\Library\Cache;
use App\Library\Cookie;
use App\Library\Response;
use Cma\SecurityHelper;

require_once __DIR__ . '/bootstrap.inc';

// Prevent browser caching - dashboard shows real-time status
Response::noCache();
require_once __DIR__ . '/menurep.inc';
// cmaSnelleToegang(): de tegels van Snelle toegang komen uit de toolscatalogus
require_once __DIR__ . '/tools_catalog.inc';

// Check if logged in
$userId = SecurityHelper::getCurrentUserId();
if (empty($userId)) {
    header('Location: login.php');
    exit;
}

// Get theme preference
$currentTheme = Cookie::get('cma_theme', 'light');
$themeClass = ($currentTheme === 'dark') ? 'dark-mode' : '';
$useSystemTheme = ($currentTheme === 'system');

// Get user access level for AI section
$userLevel = SecurityHelper::getUserLevel();
$userLevelName = SecurityHelper::getUserLevelName($userLevel);
$isAdmin = SecurityHelper::isAdmin();
$isDeveloper = SecurityHelper::isDeveloper();

/**
 * De dashboardkaarten die de síte aandraagt, gevalideerd en op rol gefilterd.
 *
 * Een site registreert kaarten in app.php onder `dashboard_cards_extra` —
 * hetzelfde patroon als `migration_sources_extra` — met per kaart een titel en
 * een JSON-endpoint op de eigen origin; het dashboard rendert de schil en het
 * lib-statusbars-component tekent de payload. Zie documentation.php, onderwerp
 * "Dashboard-kaarten per site", voor het volledige contract.
 *
 * PUUR en defensief zoals MigrationService::loadSources(): geen array is geen
 * kaart, een entry zonder titel of endpoint vervalt stil, en een endpoint dat
 * niet met één enkele '/' begint (dus ook geen '//host' of 'http://…') vervalt
 * — het dashboard haalt uitsluitend van de eigen origin.
 */
function cma_dashboard_site_cards(mixed $config, bool $isAdmin, bool $isDeveloper): array
{
    if (!is_array($config)) {
        return [];
    }
    $cards = [];
    foreach ($config as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $title = isset($entry['title']) && is_string($entry['title']) ? trim($entry['title']) : '';
        $endpoint = isset($entry['endpoint']) && is_string($entry['endpoint']) ? trim($entry['endpoint']) : '';
        if ($title === '' || $endpoint === ''
            || !str_starts_with($endpoint, '/') || str_starts_with($endpoint, '//')) {
            continue;
        }
        $roles = isset($entry['roles']) && is_string($entry['roles']) ? $entry['roles'] : 'all';
        if ($roles === 'admin' && !($isAdmin || $isDeveloper)) {
            continue;
        }
        $link = isset($entry['link']) && is_string($entry['link']) ? trim($entry['link']) : '';
        if ($link !== '' && (!str_starts_with($link, '/') || str_starts_with($link, '//'))) {
            $link = '';
        }
        $cards[] = [
            'title' => $title,
            'endpoint' => $endpoint,
            'icon' => isset($entry['icon']) && is_string($entry['icon']) && $entry['icon'] !== ''
                ? $entry['icon'] : 'lnr-chart-bars',
            'link' => $link,
        ];
    }
    return $cards;
}

$siteCards = cma_dashboard_site_cards(
    \App\Library\Application::get('dashboard_cards_extra', []), $isAdmin, $isDeveloper);

// Load menu data
$arrMenu = loadMenuData();

// Group menu items
$menuGroups = [];
if (Arr::isArray($arrMenu) && isset($arrMenu[MENU_MENUNAME])) {
    for ($i = 0; $i < count($arrMenu[MENU_MENUNAME]); $i++) {
        $menuItemId = $arrMenu[MENU_MENUITEMID][$i] ?? 0;

        // Check access rights
        if (SecurityHelper::checkRights(SecurityHelper::TYPE_MENU, $menuItemId) <= SecurityHelper::ACCESS_NONE) {
            continue;
        }

        $menuName = $arrMenu[MENU_MENUNAME][$i] ?? '';
        $itemName = $arrMenu[MENU_MENUITEMNAME][$i] ?? '';
        $formName = $arrMenu[MENU_FORMNAME][$i] ?? '';

        if (empty($itemName) && !empty($formName)) {
            // Get title from JSON form definition
            $formDef = \Cma\JsonFormLoader::loadRaw($formName);
            $itemName = $formDef['title'] ?? ucfirst($formName);
        }

        $href = $arrMenu[MENU_MENUITEMHREF][$i] ?? '';

        if (!empty($formName)) {
            $href = 'form.php?form=' . urlencode($formName);
        } elseif (!empty($href)) {
            // Replace all .asp with .php for converted pages (including in query strings)
            $href = str_ireplace('.asp', '.php', $href);
        }

        if (empty($href)) continue;

        if (!isset($menuGroups[$menuName])) {
            $menuGroups[$menuName] = [];
        }
        $menuGroups[$menuName][] = [
            'name' => $itemName,
            'href' => $href
        ];
    }
}

// Een beheerder heeft de Snelle toegang (cmaSnelleToegang): wat daar als tegel staat, of de tegel Tools (tools.php), staat niet
// nog eens in de kaart Systeem van het menuraster. Blijft die kaart leeg, dan vervalt hij.
if ($isAdmin && isset($menuGroups['Systeem'])) {
    $alsTegel = array_merge(['tools.php'], array_map(static fn($t) => strtolower($t['href']), cmaSnelleToegang($isDeveloper)));
    $menuGroups['Systeem'] = array_values(array_filter($menuGroups['Systeem'],
        static fn($item) => !in_array(strtolower($item['href']), $alsTegel, true)));
    if ($menuGroups['Systeem'] === []) {
        unset($menuGroups['Systeem']);
    }
}
?>
<!DOCTYPE html>
<html lang="nl"<?= $themeClass ? ' class="' . $themeClass . '"' : '' ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dashboard - CMA</title>
    <?php cma_css(); ?>
    <?php cma_error_handler(); ?>
    <?php if ($useSystemTheme): ?>
    <script>
    // Apply system theme preference before page renders
    (function() {
        if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
            document.documentElement.classList.add('dark-mode');
        }
        window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function(e) {
            document.documentElement.classList.toggle('dark-mode', e.matches);
        });
    })();
    </script>
    <?php endif; ?>
    <style>
        * { box-sizing: border-box; }
        html, body {
            height: 100%;
            margin: 0;
            padding: 0;
        }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: var(--bg-surface, #f5f5f5);
            color: var(--text-primary, #333);
            overflow-y: auto;
        }

        .dashboard-container {
            padding: 20px;
            min-height: 100%;
            overflow: auto;
        }

        /* Dashboard card - consistent with CMA styling */
        .dashboard-card {
            background: var(--bg-card, #fff);
            border-radius: 6px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.08);
            overflow: hidden;
            border: 1px solid var(--border-color, #e0e0e0);
            margin-bottom: 20px;
        }

        .dashboard-card-header {
            background: var(--color-primary, #204496);
            color: #fff;
            padding: 12px 16px;
            font-size: var(--font-size-md);
            font-weight: 100;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .dashboard-card-header .lnr::before {
            color: #fff;
            font-size: var(--font-size-lg);
        }

        /* Header action icons (export / view-all) right-aligned in the header.
           Wrapped in .header-actions so the group hugs the right even when the
           export button starts hidden (display:none until there is data). */
        .dashboard-card-header .header-actions {
            margin-left: auto;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }

        .dashboard-card-header .header-action {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0;
            border-radius: 4px;
            border: 1px solid transparent;
            background: none;
            cursor: pointer;
            color: #fff;
        }

        .dashboard-card-header .header-action:hover {
            background: rgba(255, 255, 255, 0.15);
            border-color: rgba(255, 255, 255, 0.3);
        }

        .dashboard-card-header .header-action .lnr {
            font-size: var(--font-size-lg);
            line-height: 1;
        }

        .dashboard-card-body {
            padding: 16px;
        }

        /* Warning card - for migration alerts (orange, not yellow) */
        .dashboard-card.warning .dashboard-card-header {
            background: #e4a400;
        }

        /* Grid layouts */
        .menu-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 20px;
        }

        @media (min-width: 1900px) {
            .menu-grid { grid-template-columns: repeat(5, 1fr); }
        }
        @media (max-width: 1200px) {
            .menu-grid { grid-template-columns: repeat(3, 1fr); }
        }
        @media (max-width: 900px) {
            .menu-grid { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 600px) {
            .menu-grid { grid-template-columns: 1fr; }
        }

        /* Menu card - matches dashboard-card base */
        .menu-card {
            background: var(--bg-card, #fff);
            border-radius: 6px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.08);
            overflow: hidden;
            border: 1px solid var(--border-color, #e0e0e0);
        }

        .menu-card-header {
            background: var(--color-primary, #204496);
            color: #fff;
            padding: 12px 16px;
            font-size: var(--font-size-md);
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .menu-card-header .lnr::before {
            color: #fff;
            font-size: var(--font-size-lg);
        }

        .menu-card-body {
            padding: 8px 0;
        }

        .menu-card-body a {
            display: block;
            padding: 10px 16px;
            color: var(--text-primary, #333);
            text-decoration: none;
            font-size: var(--font-size);
            transition: background 0.15s ease;
            border-left: 3px solid transparent;
        }

        .menu-card-body a:hover {
            background: var(--bg-hover);
            color: var(--color-primary);
            border-left-color: var(--color-accent);
        }

        /* Quick access grid */
        .quick-access-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(120px, 1fr));
            gap: 12px;
        }

        .quick-card {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 16px 12px;
            background: var(--bg-surface, #f5f5f5);
            border: 1px solid var(--border-color, #e0e0e0);
            border-radius: 6px;
            text-decoration: none;
            color: var(--text-primary, #333);
            transition: all 0.2s ease;
        }

        .quick-card:hover {
            background: var(--bg-card, #fff);
            border-color: var(--color-info, #077ab2);
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
        }

        .quick-card .lnr {
            width: auto;
            height: auto;
            margin-bottom: 8px;
        }

        .quick-card .lnr::before {
            font-size: var(--font-size-3xl);
            color: var(--color-primary, #204496);
        }

        .quick-card:hover .lnr::before {
            color: var(--color-accent, #077ab2);
        }

        .quick-card span:last-child {
            font-size: var(--font-size-sm);
            font-weight: 500;
            text-align: center;
        }

        .quick-card.developer-only {
            border-left: 3px solid var(--color-accent, #077ab2);
        }

        /* Migration link */
        .migration-link {
            display: inline-block;
            margin-top: 10px;
            padding: 6px 12px;
            background: var(--color-primary, #204496);
            color: #fff;
            border-radius: 4px;
            text-decoration: none;
            font-size: var(--font-size);
            font-weight: 500;
        }

        .migration-link:hover {
            color: #ffffff;
            background-color: var(--color-primary-hover, #1a3a7d);
        }

        /* AI Prompt Box - minimal chat-like design */
        .ai-prompt-box {
            background: var(--bg-card, #fff);
            border-radius: 12px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
            border: 1px solid var(--border-color, #e0e0e0);
            margin-bottom: 20px;
            overflow: hidden;
        }

        .ai-prompt-wrapper {
            position: relative;
            padding: 16px;
            padding-bottom: 60px;
        }

        .ai-prompt-input {
            width: 100%;
            min-height: 60px;
            padding: 12px;
            border: none;
            border-radius: 0;
            font-size: var(--font-size-md);
            font-family: inherit;
            resize: none;
            outline: none;
            background: transparent;
        }

        .ai-prompt-input:focus {
            border: none;
            box-shadow: none;
            background: transparent;
            outline: none !important;
        }

        .ai-prompt-input::placeholder {
            color: var(--text-muted, #999);
            font-style: italic;
        }

        .ai-submit-btn {
            position: absolute;
            right: 16px;
            bottom: 16px;
            padding: 8px 16px;
            background: var(--color-primary, #204496);
            color: #fff;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-size: var(--font-size);
            font-weight: 500;
            font-family: inherit;
            transition: background 0.2s, transform 0.1s;
        }

        .ai-submit-btn:hover {
            background: var(--color-info, #077ab2);
            transform: translateY(-1px);
        }

        .ai-submit-btn:active {
            transform: translateY(0);
        }

        .ai-response {
            margin: 0 16px 16px 16px;
            padding: 12px;
            background: var(--bg-surface, #f5f5f5);
            border-radius: 8px;
            border-left: 3px solid var(--color-info, #077ab2);
            display: none;
        }

        .ai-response.visible {
            display: block;
        }

        .ai-response-message {
            display: flex;
            align-items: center;
            gap: 8px;
            color: var(--color-info, #077ab2);
            font-size: var(--font-size);
        }

        .ai-response-message .lnr {
            width: auto;
            height: auto;
        }

        .ai-response-message .lnr::before {
            font-size: var(--font-size-lg);
            color: var(--color-info, #077ab2);
        }

        /* Stats grid for developer dashboard */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 20px;
            margin-bottom: 20px;
        }

        /* Vanaf 1600px: alle kaarten in één raster met drie kolommen, in plaats van rijen van één of twee die over de hele breedte uitrekken. */
        @media (min-width: 1600px) {
            .stats-raster {
                display: grid;
                grid-template-columns: repeat(3, minmax(0, 1fr));
                gap: 20px;
                margin-bottom: 20px;
            }
            .stats-raster > .stats-grid { display: contents; }
        }

        .stats-card {
            background: var(--bg-card, #fff);
            border-radius: 6px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.08);
            border: 1px solid var(--border-color, #e0e0e0);
        }

        .stats-card-header {
            background: var(--bg-surface, #f5f5f5);
            padding: 10px 16px;
            font-size: var(--font-size);
            font-weight: 100;
            border-bottom: 1px solid var(--border-color, #e0e0e0);
            display: flex;
            align-items: center;
            gap: 8px;
            border-top-left-radius: 8px;
            border-top-right-radius: 8px;
        }

        .stats-card-header .lnr::before {
            font-size: var(--font-size-md);
            color: var(--color-primary, #204496);
        }

        .stats-card-header .header-action {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0px;
            border-radius: 4px;
            border: 1px solid transparent;
            background: none;
            cursor: pointer;
            color: var(--text-primary, #333);
        }

        .stats-card-header .header-action:first-of-type {
            margin-left: auto;
        }

        .stats-card-header .header-action:hover {
            background: var(--bg-hover);
            border-color: var(--border-hover);
            color: var(--color-accent);
        }

        .stats-card-header .header-action .lnr {
            font-size: var(--font-size-lg);
            line-height: 1;
        }

        .stats-card-body {
            padding: 16px;
            /* Constrain width for text-overflow to work */
            overflow: hidden;
        }

        /* Horizontal bar items (used in performance stats) */
        .hbar-item {
            display: flex;
            align-items: center;
            min-width: 0; /* Required for text-overflow in flex children */
        }
        .hbar-label {
            flex: 1;
            min-width: 0; /* Required for text-overflow in flex children */
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .hbar-value {
            flex-shrink: 0;
        }

        /* Performance SQL links */
        .perf-sql-link {
            color: var(--text-primary, #333);
            cursor: pointer;
        }
        .perf-sql-link:hover {
            color: var(--color-primary, #3F096E);
            text-decoration: underline;
        }
        /* Performance API links */
        /* Cijfertegels en staafjes die ergens heen leiden: dit dashboard was
           een muur van getallen waar je nergens op kon klikken — elke fout
           wees je alleen op zijn bestaan, niet op zijn logregel. Alles wat
           klikbaar is zegt dat nu ook met de cursor en een hover. */
        .stat-item.clickable { cursor: pointer; border-radius: 6px; }
        .stat-item.clickable:hover { background: var(--bg-hover, #eef4fa); }
        .stat-item.clickable:hover .stat-value { text-decoration: underline; }
        .hbar-label[href] { color: inherit; }
        .hbar-label[href]:hover { color: var(--color-primary, #204496); text-decoration: underline; }
        .error-popup-row { padding: 8px 0; border-bottom: 1px solid var(--border-color, #e0e0e0); }
        .error-popup-row a.error-zoek { font-size: var(--font-size-xs); color: var(--color-primary, #204496);
            text-decoration: none; white-space: nowrap; margin-left: 8px; }
        .error-popup-row a.error-zoek:hover { text-decoration: underline; }

        .perf-api-link {
            color: var(--text-primary, #333);
            cursor: pointer;
        }
        .perf-api-link:hover {
            color: var(--color-warning, #f59e0b);
            text-decoration: underline;
        }
        /* API Details dialog content - used inside lib-dialog */
        .api-detail-row {
            display: flex;
            margin-bottom: 10px;
            font-size: var(--font-size);
        }
        .api-detail-label {
            font-weight: 600;
            min-width: 100px;
            color: var(--text-muted, #666);
        }
        .api-detail-value {
            flex: 1;
            word-break: break-all;
        }
        .api-detail-value.duration {
            color: var(--color-warning, #f59e0b);
            font-weight: 600;
        }
        .api-detail-context {
            background: var(--bg-surface-alt);
            color: var(--text-primary);
            padding: 10px;
            border-radius: 4px;
            font-family: "Consolas", "Monaco", monospace;
            font-size: var(--font-size-xs);
            white-space: pre-wrap;
            overflow-x: auto;
        }
        /* API Re-test results - used inside lib-dialog */
        .api-retest-results {
            margin-top: 12px;
            background: var(--bg-surface-alt);
            border-radius: 4px;
            padding: 12px;
            max-height: 200px;
            overflow-y: auto;
        }
        .api-retest-row {
            display: flex;
            justify-content: space-between;
            padding: 4px 0;
            font-size: var(--font-size-sm);
            border-bottom: 1px solid var(--border-color, #e0e0e0);
        }
        .api-retest-row:last-child {
            border-bottom: none;
        }
        .api-retest-row.success { color: var(--color-success, #28a745); }
        .api-retest-row.error { color: var(--color-error, #dc3545); }
        .api-retest-summary {
            margin-top: 8px;
            padding-top: 8px;
            font-weight: 600;
            font-size: var(--font-size);
        }

        /* Bar chart styling - stacked bars */
        .bar-chart {
            display: flex;
            align-items: flex-end;
            gap: 2px;
            height: 60px;
            padding-top: 8px;
        }

        .bar-chart .bar {
            flex: 1;
            min-width: 6px;
            display: flex;
            flex-direction: column-reverse;
            border-radius: 2px 2px 0 0;
            position: relative;
            overflow: visible;
        }

        .bar-chart .bar .bar-segment {
            width: 100%;
            transition: opacity 0.2s;
        }

        .bar-chart .bar .bar-segment.error { background: var(--color-error, #dc3545); }
        .bar-chart .bar .bar-segment.warning { background: var(--color-warning, #f59e0b); }
        .bar-chart .bar .bar-segment.notice { background: var(--color-info, #077ab2); }
        .bar-chart .bar .bar-segment.other { background: var(--text-muted, #999); }

        .bar-chart .bar:hover .bar-segment {
            opacity: 0.8;
        }

        .bar-chart .bar[data-count]:hover::after {
            content: attr(data-count);
            position: absolute;
            bottom: 100%;
            left: 50%;
            transform: translateX(-50%);
            background: #333;
            color: #fff;
            padding: 2px 6px;
            border-radius: 3px;
            font-size: var(--font-size-2xs);
            white-space: nowrap;
            z-index: 10;
        }

        /* Stats row */
        .stats-row {
            display: flex;
            justify-content: space-between;
            margin-top: 12px;
            padding-top: 12px;
            border-top: 1px solid var(--border-color, #e0e0e0);
        }

        .stat-item {
            text-align: center;
        }

        .stat-value {
            font-size: var(--font-size-2xl);
            font-weight: 600;
            color: var(--color-primary, #204496);
        }

        .stat-value.error { color: var(--color-error, #dc3545); }
        .stat-value.warning { color: var(--color-warning, #f59e0b); }
        .stat-value.success { color: var(--color-success, #28a745); }

        .stat-label {
            font-size: var(--font-size-xs);
            color: var(--text-muted, #666);
            margin-top: 2px;
        }

        /* Donut chart for cache ratio */
        .donut-chart {
            width: 80px;
            height: 80px;
            border-radius: 50%;
            position: relative;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto;
        }

        .donut-chart::before {
            content: '';
            position: absolute;
            width: 50px;
            height: 50px;
            background: var(--bg-card, #fff);
            border-radius: 50%;
        }

        .donut-value {
            position: relative;
            z-index: 1;
            font-size: var(--font-size-md);
            font-weight: 600;
        }

        /* Cache misses list */
        .cache-misses-list {
            flex: 1;
            min-width: 0;
            font-size: var(--font-size-xs);
            border-left: 1px solid var(--border-color, #ddd);
            padding-left: 15px;
        }
        .cache-misses-title {
            font-weight: 600;
            color: var(--text-secondary, #666);
            margin-bottom: 6px;
        }
        .cache-miss-item {
            display: flex;
            gap: 8px;
            padding: 2px 0;
            color: var(--text-muted, #999);
        }
        .cache-miss-time {
            color: var(--text-muted, #999);
            white-space: nowrap;
        }
        .cache-misses-kinds {
            flex: 1 1 240px;
        }
        .cache-misses-kinds .cache-miss-item {
            max-width: 480px;
        }
        .cache-miss-kind {
            flex: 1;
            min-width: 0;
            color: var(--text-primary, #333);
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .cache-miss-count {
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }
        .cache-miss-key {
            color: var(--color-error, #dc3545);
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        /* Log settings panel */
        .log-settings-panel {
            border-top: 1px solid var(--border-color, #ddd);
            padding: 12px 16px;
            background: var(--bg-surface-alt);
            font-size: var(--font-size-sm);
        }
        .log-settings-panel .log-setting-row {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 4px 0;
        }
        .log-settings-panel .log-setting-icon {
            width: 16px;
            text-align: center;
        }
        .log-settings-panel .log-setting-icon.enabled { color: var(--color-success, #28a745); }
        .log-settings-panel .log-setting-icon.disabled { color: var(--text-muted, #999); }
        .log-settings-panel .log-setting-label {
            min-width: 140px;
            color: var(--text-primary, #333);
        }
        .log-settings-panel .log-setting-status {
            color: var(--text-muted, #666);
            font-size: var(--font-size-xs);
        }
        .log-settings-panel .log-setting-status.file-exists { color: var(--color-success, #28a745); }
        .log-settings-panel .log-setting-status.file-missing { color: var(--color-warning, #f59e0b); }
        .log-settings-panel .log-settings-footer {
            margin-top: 8px;
            padding-top: 8px;
            border-top: 1px solid var(--border-color, #ddd);
            text-align: right;
        }
        .log-settings-panel .log-settings-footer a {
            color: var(--color-primary, #204496);
            text-decoration: none;
            font-size: var(--font-size-xs);
        }
        .log-settings-panel .log-settings-footer a:hover {
            text-decoration: underline;
        }

        /* .stats-loading (het grijze vlak met de spinner) staat in assets/css/style.css: ook de beheerpagina's van een site gebruiken hem */
        .stats-loading-ruim { margin: 16px; }
        .stats-leeg { margin: 0; color: var(--text-muted, #666); }

        /* Inklappen: de hele titelbalk is de knop; op desktop een chevron helemaal rechts (na de actie-iconen) */
        .kop-inklapbaar { cursor: pointer; user-select: none; }
        .kop-inklapbaar:focus-visible { outline: 2px solid var(--color-accent, #204496); outline-offset: -2px; }
        .kop-chevron { margin-left: auto; transition: transform .15s ease; }
        .header-action ~ .kop-chevron, .header-actions ~ .kop-chevron { margin-left: 4px; }
        .ingeklapt .kop-chevron { transform: rotate(-90deg); }
        .ingeklapt > :not(:first-child) { display: none !important; }
        .ingeklapt { align-self: start; }
        .ingeklapt > .dashboard-card-header, .ingeklapt > .stats-card-header { border-bottom: 0; border-radius: inherit; }
        @media (max-width: 768px) {
            .kop-inklapbaar > .kop-chevron { display: none; }
        }
        .alle-formulieren > .dashboard-card-body { background: var(--bg-surface, #f5f5f5); }

        .stats-error {
            color: var(--color-error, #dc3545);
            font-size: var(--font-size-sm);
            padding: 8px;
            background: rgba(220,53,69,0.1);
            border-radius: 4px;
        }

        /* Horizontal bar chart for forms stats */
        .hbar-chart {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }

        .hbar-item {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .hbar-label {
            flex: 0 0 auto;
            min-width: 180px;
            max-width: 300px;
            font-size: var(--font-size-xs);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            color: var(--text-primary, #333);
            text-decoration: none;
        }
        .hbar-track {
            flex: 1;
        }

        a.hbar-label:hover {
            color: var(--color-primary, #204496);
            text-decoration: underline;
        }

        .hbar-track {
            flex: 6;
            height: 16px;
            background: var(--bg-surface, #f5f5f5);
            border-radius: 3px;
            overflow: hidden;
        }

        .hbar-fill {
            height: 100%;
            background: linear-gradient(90deg, var(--color-info, #077ab2), var(--color-primary, #204496));
            border-radius: 3px;
            transition: width 0.3s ease;
        }

        .hbar-value {
            width: 40px;
            font-size: var(--font-size-xs);
            font-weight: 600;
            text-align: right;
            color: var(--text-muted, #666);
        }

        .activity-badge {
            display: inline-block;
            padding: 2px 6px;
            border-radius: 3px;
            font-size: var(--font-size-2xs);
            font-weight: 500;
        }

        .activity-badge.view { background: #e3f2fd; color: #1565c0; }
        .activity-badge.edit { background: #fff3e0; color: #ef6c00; }
        .activity-badge.add { background: #e8f5e9; color: #2e7d32; }
        .activity-badge.delete { background: #ffebee; color: #c62828; }
        .activity-badge.login { background: #e0f2f1; color: #00695c; }

        .activity-table-wrap {
            max-height: 200px;
            overflow-y: auto;
        }

        .activity-table-wrap .listtable {
            width: 100%;
        }

        .activity-table-wrap .activity-form-link {
            text-decoration: none;
            color: var(--text-primary);
        }

        .activity-table-wrap td.activity-time {
            text-align: right;
            color: var(--text-muted);
            font-size: var(--font-size-2xs);
        }

        /* Security stats */
        .security-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 12px;
        }

        .security-item {
            background: var(--bg-surface, #f5f5f5);
            border-radius: 6px;
            padding: 12px;
            text-align: center;
        }

        .security-item.alert {
            background: rgba(220,53,69,0.1);
            border: 1px solid rgba(220,53,69,0.3);
        }

        .security-value {
            font-size: var(--font-size-3xl);
            font-weight: 700;
            color: var(--color-primary, #204496);
        }

        .security-item.alert .security-value {
            color: var(--color-error, #dc3545);
        }

        .security-label {
            font-size: var(--font-size-xs);
            color: var(--text-muted, #666);
            margin-top: 4px;
        }

        /* Template cache grid */
        .cache-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 12px;
            text-align: center;
        }

        .cache-item {
            padding: 8px;
        }

        .cache-value {
            font-size: var(--font-size-2xl);
            font-weight: 600;
            color: var(--color-primary, #204496);
        }

        .cache-value.success { color: var(--color-success, #28a745); }

        .cache-label {
            font-size: var(--font-size-2xs);
            color: var(--text-muted, #666);
            margin-top: 2px;
        }

        /* Frequent forms grid */
        .frequent-forms-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(140px, 1fr));
            gap: 10px;
        }

        .frequent-form-link {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 4px 4px;
            background: var(--bg-surface, #f5f5f5);
            border: 1px solid var(--border-color, #e0e0e0);
            border-radius: 6px;
            text-decoration: none;
            color: var(--text-primary, #333);
            font-size: var(--font-size-sm);
            transition: all 0.2s ease;
        }

        .frequent-form-link:hover {
            background: var(--bg-card, #fff);
            border-color: var(--color-info, #077ab2);
            box-shadow: 0 2px 6px rgba(0,0,0,0.08);
        }

        .frequent-form-link .lnr {
            width: auto;
            height: auto;
        }

        .frequent-form-link .lnr::before {
            font-size: var(--font-size-lg);
            color: var(--color-primary, #204496);
        }

        .frequent-form-link:hover .lnr::before {
            color: var(--color-accent, #077ab2);
        }

        .frequent-form-link span:last-child {
            flex: 1;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .frequent-form-count {
            font-size: var(--font-size-2xs);
            color: var(--text-muted, #666);
            background: var(--bg-card, #fff);
            padding: 2px 6px;
            border-radius: 10px;
        }

        .frequent-forms-empty {
            text-align: center;
            padding: 20px;
            color: var(--text-muted, #666);
            font-size: var(--font-size);
        }
    </style>
    <?php // escapeHtml() en ucfirst() komen uit cma-utils.js; zonder dat bestand viel Mijn recente activiteit stil om ("Kan activiteit niet laden") ?>
    <?php cma_script('assets/js/cma-utils.js'); ?>
    <?php cma_script('../library/webcomponents/lib-loader.js'); ?>
    <?php cma_script('../library/webcomponents/lib-dialog.js'); ?>
    <?php cma_script('../library/webcomponents/lib-histogram.js'); ?>
    <?php cma_script('../library/webcomponents/lib-tip.js'); ?>
    <?php if ($siteCards !== []) { cma_script('../library/webcomponents/lib-statusbars.js'); } ?>
    <?php cma_script('assets/js/cma-tours.js'); ?>
</head>
<body data-user-level="<?php echo $isDeveloper ? 'D' : ($isAdmin ? 'A' : ''); ?>">
<div class="dashboard-container">
    <?php
    // Show migration notification for admin/developer users
    $showMigrationNotice = ($isAdmin || $isDeveloper)
        && ($GLOBALS['_migraties_open']['aantal'] ?? 0) > 0;
    if ($showMigrationNotice):
        $pendingCount = (int) $GLOBALS['_migraties_open']['aantal'];
        // Vereist (een waarschuwing) alleen als de code er een nodig heeft (MigrationService::isNodig()); anders een gewone kaart die zegt
        // dat de CMA ook zonder werkt, met het icoon van Platform updates in het menu.
        $nodigCount = (int) $GLOBALS['_migraties_open']['nodig'];
    ?>
    <div class="dashboard-card<?= $nodigCount > 0 ? ' warning' : '' ?>">
        <div class="dashboard-card-header">
            <span class="lnr <?= $nodigCount > 0 ? 'lnr-warning' : 'lnr-arrow-right' ?>"></span>
            <?= $nodigCount > 0 ? 'Platform update vereist' : ($pendingCount === 1 ? 'Platform update klaar' : 'Platform updates klaar') ?>
        </div>
        <div class="dashboard-card-body">
            Er <?= $pendingCount === 1 ? 'staat' : 'staan' ?> <?= $pendingCount ?> <?= $pendingCount === 1 ? 'update' : 'updates' ?> klaar voor deze site<?php
            if ($nodigCount === 0): ?>; de CMA werkt ook zonder.<?php
            elseif ($pendingCount === 1): ?>; die is nodig om de CMA goed te laten werken.<?php
            else: ?>, waarvan <?= $nodigCount ?> nodig om de CMA goed te laten werken.<?php endif; ?>
            <br>
            <a href="tools.php?tool=migrations" class="migration-link">Bekijk de updates</a>
        </div>
    </div>
    <?php endif; ?>

    <?php
    // Reminder to run the 404 analysis again (hack patterns), every three months
    $analyseReminder = ($isAdmin || $isDeveloper)
        && \App\Library\Llm::isConfigured()
        && \App\Library\Settings::get('hack_block_enabled')
        && \App\Library\NotFoundAnalyzer::reminderDue(dirname(__DIR__));
    if ($analyseReminder):
        $laatsteAnalyse = \App\Library\NotFoundAnalyzer::lastRun(dirname(__DIR__));
    ?>
    <div class="dashboard-card warning">
        <div class="dashboard-card-header">
            <span class="lnr lnr-warning"></span>
            404-log laten analyseren
        </div>
        <div class="dashboard-card-body">
            De hack-URL's zijn <?= $laatsteAnalyse ? 'voor het laatst op ' . \App\Library\Date::displayDate($laatsteAnalyse) . ' met de 404-analyse bijgewerkt' : 'nog nooit met de 404-analyse bijgewerkt' ?>. Draai hem opnieuw om nieuwe scanpatronen te vinden.
            <br>
            <a href="tools.php?tool=hackurls" class="migration-link">Naar Hack-URL's</a>
        </div>
    </div>
    <?php endif; ?>

    <?php
    // Geplande taken (beheerders): een kaart alleen als er iets mis is: de klok tikt niet terwijl er taken aan staan, of de laatste run
    // van een taak is mislukt. Het dashboard mag hier nooit op vallen.
    $cronMis = [];
    $cronKlokStil = false;
    if ($isAdmin || $isDeveloper) {
        try {
            $cronPlanner = \Cma\Cron\Scheduler::forSite();
            $cronAan = array_filter($cronPlanner->tasks(), static fn($t) => $cronPlanner->isEnabled($t));
            $cronKlokStil = $cronAan !== [] && !$cronPlanner->clockTicking();
            foreach ($cronAan as $cronTaak) {
                $cronStand = $cronPlanner->state($cronTaak->key());
                if (($cronStand['last_status'] ?? '') === \Cma\Cron\Task::ERROR) {
                    $cronMis[] = $cronTaak->name() . ((string) ($cronStand['last_summary'] ?? '') !== '' ? ': ' . $cronStand['last_summary'] : '');
                }
            }
        } catch (\Throwable $e) {
            $cronMis = ['De geplande taken zijn niet te lezen: ' . $e->getMessage()];
        }
    }
    if ($cronKlokStil || $cronMis !== []):
    ?>
    <div class="dashboard-card warning" id="geplandeTakenCard">
        <div class="dashboard-card-header">
            <span class="lnr lnr-clock"></span>
            <?= $cronKlokStil ? 'De klok van de geplande taken tikt niet' : (count($cronMis) === 1 ? 'Een geplande taak is mislukt' : 'Geplande taken zijn mislukt') ?>
        </div>
        <div class="dashboard-card-body">
            <?php if ($cronKlokStil): ?>Er start geen geplande taak tot cma/cron.php weer elke minuut draait.<?php endif; ?>
            <?php foreach ($cronMis as $cronRegel): ?>
                <div><?= htmlspecialchars($cronRegel) ?></div>
            <?php endforeach; ?>
            <br>
            <a href="tools.php?tool=cron" class="migration-link">Naar Geplande taken</a>
        </div>
    </div>
    <?php endif; ?>

    <!-- Debug logging notification - shown via JS when verbose logging is enabled -->
    <div class="dashboard-card warning" id="loggingNotice" style="display: none;">
        <div class="dashboard-card-header">
            <span class="lnr lnr-cog"></span>
            Uitgebreide logging actief
        </div>
        <div class="dashboard-card-body">
            <span id="loggingNoticeText">Er is uitgebreide logging ingeschakeld.</span>
            Dit kan de systeemprestaties negatief beïnvloeden.
            <br>
            <a href="tools/tools_settings.php" class="migration-link" onclick="return navigateToPreferences();">Systeeminstellingen wijzigen</a>
        </div>
    </div>

    <?php
    // PHP version and performance advice for admin/developer users (rules in PhpAdvice)
    $phpWarnings = [];
    if ($isAdmin || $isDeveloper) {
        require_once __DIR__ . '/classes/Services/PhpAdvice.php';
        $phpWarnings = \Cma\Services\PhpAdvice::warnings(
            PHP_VERSION,
            function_exists('opcache_get_status') && opcache_get_status(false) !== false,
            function_exists('apcu_fetch'),
            intdiv(\App\Library\Upload::iniBytes((string) ini_get('realpath_cache_size')), 1024),
            \Cma\Services\PhpAdvice::fastCgi()
        );
    }
    if (!empty($phpWarnings)):
    ?>
    <div class="dashboard-card warning">
        <div class="dashboard-card-header">
            <span class="lnr lnr-warning"></span>
            PHP-versie en prestatie-instellingen
        </div>
        <div class="dashboard-card-body">
            <?php foreach ($phpWarnings as $w): ?>
                <div style="margin-bottom: 6px;"><?= $w ?></div>
            <?php endforeach; ?>
            <br>
            <a href="tools.php?tool=serverinfo" class="migration-link">Server informatie</a>
        </div>
    </div>
    <?php endif; ?>

    <!-- AI Question Section - disabled for now
    <div class="ai-prompt-box" id="aiSection" data-user-level="<?= $userLevel ?>" data-user-level-name="<?= htmlspecialchars($userLevelName) ?>">
        <div class="ai-prompt-wrapper">
            <textarea class="ai-prompt-input" id="aiQuestion" placeholder="Stel je vraag aan AI en laat je verrassen..." rows="3"></textarea>
            <button type="button" class="ai-submit-btn" id="aiSubmit">Verras me!</button>
        </div>
        <div class="ai-response" id="aiResponse">
            <div class="ai-response-message">
                <span class="lnr lnr-hourglass"></span>
                <span id="aiResponseText">Nog even geduld, we zijn de AI nog aan het trainen</span>
            </div>
        </div>
    </div>
    -->

    <!-- De kaarten hieronder staan in rijen (stats-grid); vanaf 1600px lopen ze door in één raster met drie kolommen (stats-raster). -->
    <div class="stats-raster">
    <!-- User widgets row - for all users -->
    <div class="stats-grid">
        <!-- Vaak gebruikt -->
        <div class="dashboard-card" id="frequentFormsCard" style="margin-bottom: 0;">
            <div class="dashboard-card-header">
                <span class="lnr lnr-star"></span>
                Vaak gebruikt
            </div>
            <div class="dashboard-card-body" id="frequentForms">
                <div class="stats-loading"><lib-loader active delay="0" size="small"></lib-loader></div>
            </div>
        </div>

        <!-- Recente activiteit -->
        <div class="dashboard-card" id="recentActivityCard" style="margin-bottom: 0;">
            <div class="dashboard-card-header">
                <span class="lnr lnr-history"></span>
                Mijn recente activiteit
                <div class="header-actions">
                    <a href="#" class="header-action" id="exportActivityBtn" onclick="exportRecentActivity(); return false;" data-tooltip="Exporteer naar CSV" style="display:none;">
                        <span class="lnr lnr-download"></span>
                    </a>
                    <a href="form.php?form=cmamonitoring" class="header-action" data-tooltip="Alle activiteit bekijken">
                        <span class="lnr lnr-list"></span>
                    </a>
                </div>
            </div>
            <div class="dashboard-card-body" id="recentActivity" style="padding: 0;">
                <div class="stats-loading stats-loading-ruim"><lib-loader active delay="0" size="small"></lib-loader></div>
            </div>
        </div>
    </div>

    <?php if ($siteCards !== []): ?>
    <!-- Site-eigen statuskaarten: de site registreert ze in app.php
         (dashboard_cards_extra); de rolfiltering is al gebeurd in
         cma_dashboard_site_cards(). Elke kaart haalt zijn eigen JSON en één
         kapot endpoint raakt de rest van het dashboard niet. -->
    <div class="stats-grid">
        <?php foreach ($siteCards as $siteCard): ?>
        <div class="stats-card">
            <div class="stats-card-header">
                <span class="lnr <?= htmlspecialchars($siteCard['icon']) ?>"></span>
                <?= htmlspecialchars($siteCard['title']) ?>
                <?php if ($siteCard['link'] !== ''): ?>
                <a href="<?= htmlspecialchars($siteCard['link']) ?>" class="header-action" data-tooltip="Details bekijken">
                    <span class="lnr lnr-list"></span>
                </a>
                <?php endif; ?>
            </div>
            <div class="stats-card-body" data-site-card-endpoint="<?= htmlspecialchars($siteCard['endpoint']) ?>">
                <div class="stats-loading"><lib-loader active delay="0" size="small"></lib-loader></div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($isAdmin || $isDeveloper): ?>
    <!-- Health & Cache Stats for admins/developers - Row 1 -->
    <div class="stats-grid" id="statsGrid">
        <div class="stats-card">
            <div class="stats-card-header">
                <span class="lnr lnr-heart-pulse"></span>
                Systeemgezondheid (afgelopen week)
                <a href="#" class="header-action" id="showLogSettingsBtn" onclick="toggleLogSettings(); return false;" data-tooltip="Log instellingen bekijken">
                    <span class="lnr lnr-cog"></span>
                </a>
                <a href="#" class="header-action" id="showErrorsBtn" onclick="showErrorPopup(); return false;" data-tooltip="Laatste errors bekijken" style="display:none;">
                    <span class="lnr lnr-list"></span>
                </a>
            </div>
            <div class="stats-card-body" id="healthStats">
                <div class="stats-loading"><lib-loader active delay="0" size="small"></lib-loader></div>
            </div>
            <div class="log-settings-panel" id="logSettingsPanel" style="display:none;">
                <div class="log-settings-content">
                    <div class="log-settings-loading">Laden...</div>
                </div>
            </div>
        </div>
        <div class="stats-card">
            <div class="stats-card-header">
                <span class="lnr lnr-box"></span>
                Cache prestaties
                <a href="#" class="header-action" onclick="openCacheTool(); return false;" data-tooltip="Cache leegmaken">
                    <span class="lnr lnr-eraser"></span>
                </a>
            </div>
            <div class="stats-card-body" id="cacheStats">
                <div class="stats-loading"><lib-loader active delay="0" size="small"></lib-loader></div>
            </div>
        </div>
    </div>

    <!-- Activity & Forms Stats - Row 2 -->
    <div class="stats-grid">
        <div class="stats-card">
            <div class="stats-card-header">
                <span class="lnr lnr-chart-bars"></span>
                Gebruikersactiviteit (7 dagen)
                <a href="#" class="header-action" onclick="openCmaMonitoring(); return false;" data-tooltip="CMA Monitoring openen">
                    <span class="lnr lnr-list"></span>
                </a>
            </div>
            <div class="stats-card-body" id="activityStats">
                <div class="stats-loading"><lib-loader active delay="0" size="small"></lib-loader></div>
            </div>
        </div>
        <div class="stats-card" id="formsStatsCard" data-standaard-ingeklapt="1">
            <div class="stats-card-header">
                <span class="lnr lnr-layers"></span>
                Meest gebruikte formulieren
            </div>
            <div class="stats-card-body" id="formsStats">
                <div class="stats-loading"><lib-loader active delay="0" size="small"></lib-loader></div>
            </div>
        </div>
    </div>

    <!-- Security Overview & Performance - Row 3 -->
    <div class="stats-grid" id="securityPerfRow">
        <div class="stats-card" id="securityCard">
            <div class="stats-card-header">
                <span class="lnr lnr-warning"></span>
                Beveiligingsoverzicht
            </div>
            <div class="stats-card-body" id="securityStats">
                <div class="stats-loading"><lib-loader active delay="0" size="small"></lib-loader></div>
            </div>
        </div>
        <?php if ($isDeveloper): ?>
        <div class="stats-card" id="performanceCard">
            <div class="stats-card-header">
                <span class="lnr lnr-hourglass"></span>
                Prestaties
            </div>
            <div class="stats-card-body" id="performanceStats">
                <div class="stats-loading"><lib-loader active delay="0" size="small"></lib-loader></div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- 404 monitoring - admins & developers -->
    <div class="stats-grid">
        <div class="stats-card" id="notFoundCard">
            <div class="stats-card-header">
                <span class="lnr lnr-warning"></span>
                Pagina niet gevonden (404, 14 dagen)
                <a href="tools.php?tool=logs&log=404" class="header-action" data-tooltip="404-logs bekijken in logreader">
                    <span class="lnr lnr-list"></span>
                </a>
            </div>
            <div class="stats-card-body" id="notFoundStats">
                <div class="stats-loading"><lib-loader active delay="0" size="small"></lib-loader></div>
            </div>
        </div>
        <div class="stats-card" id="notFoundTopCard">
            <div class="stats-card-header">
                <span class="lnr lnr-link"></span>
                Meest gemiste URLs
            </div>
            <div class="stats-card-body" id="notFoundTop">
                <div class="stats-loading"><lib-loader active delay="0" size="small"></lib-loader></div>
            </div>
        </div>
    </div>

    <?php if ($isDeveloper): ?>
    <!-- JavaScript Logs - Row 4 (Developer only) -->
    <div class="stats-grid">
        <div class="stats-card">
            <div class="stats-card-header">
                <span class="lnr lnr-code"></span>
                JavaScript errors (afgelopen week)
                <a href="tools.php?tool=logs&log=jserrors" class="header-action" id="showJSLogsBtn" data-tooltip="JavaScript logs bekijken in logreader" style="display:none;">
                    <span class="lnr lnr-list"></span>
                </a>
            </div>
            <div class="stats-card-body" id="jslogStats">
                <div class="stats-loading"><lib-loader active delay="0" size="small"></lib-loader></div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php endif; ?>
    </div>

    <?php if ($isAdmin): ?>
    <!-- Quick access for admins/developers -->
    <div class="dashboard-card">
        <div class="dashboard-card-header">
            <span class="lnr lnr-rocket"></span>
            Snelle toegang
        </div>
        <div class="dashboard-card-body">
            <div class="quick-access-grid">
                <a href="tools.php" class="quick-card">
                    <span class="lnr lnr-cog"></span>
                    <span>Tools</span>
                </a>
                <?php foreach (cmaSnelleToegang($isDeveloper) as $tegel): ?>
                <a href="<?= htmlspecialchars($tegel['href']) ?>" class="quick-card<?= $tegel['developer'] ? ' developer-only' : '' ?>">
                    <span class="lnr <?= htmlspecialchars($tegel['icon']) ?>"></span>
                    <span><?= htmlspecialchars($tegel['label']) ?></span>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php /* Menu grid — same group structure as the sidebar menu, rendered
       at the bottom of every dashboard regardless of role. Earlier
       gated to normal-users-only, but admins/developers also want it
       back as the quick-jump panel under the stats widgets. */ ?>
    <?php if ($menuGroups !== []): ?>
    <div class="dashboard-card alle-formulieren" id="alleFormulierenCard" data-standaard-ingeklapt="1">
        <div class="dashboard-card-header">
            <span class="lnr lnr-list"></span>
            Alle formulieren
        </div>
        <div class="dashboard-card-body">
    <div class="menu-grid">
        <?php foreach ($menuGroups as $groupName => $items): ?>
        <div class="menu-card">
            <div class="menu-card-header"><span class="lnr <?= htmlspecialchars(menuGroupIcon($groupName)) ?>"></span><?= htmlspecialchars($groupName) ?></div>
            <div class="menu-card-body">
                <?php foreach ($items as $item): ?>
                <a href="<?= htmlspecialchars($item['href']) ?>"><?= htmlspecialchars($item['name']) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
        </div>
    </div>
    <?php endif; ?>

    <script>
    // Inklappen per sectie: een klik op de titelbalk (niet op een actie-icoon of link erin) klapt de kaart in of uit. De stand blijft
    // bewaard per kaart (localStorage); een kaart met data-standaard-ingeklapt begint ingeklapt tot iemand hem openklapt.
    (function () {
        'use strict';
        var SLEUTEL = 'cma_dashboard_ingeklapt';
        var stand = {};
        try { stand = JSON.parse(localStorage.getItem(SLEUTEL) || '{}') || {}; } catch (e) { stand = {}; }
        function bewaar() {
            try { localStorage.setItem(SLEUTEL, JSON.stringify(stand)); } catch (e) { /* privévenster: alleen deze keer */ }
        }
        document.querySelectorAll('.dashboard-container .dashboard-card > .dashboard-card-header, .dashboard-container .stats-card > .stats-card-header').forEach(function (kop) {
            var kaart = kop.parentElement;
            var naam = kaart.id || kop.textContent.replace(/\s+/g, ' ').trim();
            if (naam === '') return;
            var chevron = document.createElement('span');
            chevron.className = 'lnr lnr-chevron-down kop-chevron';
            chevron.setAttribute('aria-hidden', 'true');
            kop.appendChild(chevron);
            kop.classList.add('kop-inklapbaar');
            kop.setAttribute('role', 'button');
            kop.setAttribute('tabindex', '0');
            function zet(dicht) {
                kaart.classList.toggle('ingeklapt', dicht);
                kop.setAttribute('aria-expanded', dicht ? 'false' : 'true');
                chevron.setAttribute('data-tooltip', dicht ? 'Uitklappen' : 'Inklappen');
            }
            zet(Object.prototype.hasOwnProperty.call(stand, naam) ? !!stand[naam] : kaart.hasAttribute('data-standaard-ingeklapt'));
            function wissel() {
                var dicht = !kaart.classList.contains('ingeklapt');
                zet(dicht);
                stand[naam] = dicht;
                bewaar();
            }
            kop.addEventListener('click', function (e) {
                if (e.target.closest('a, button, input, select, .header-action, .header-actions')) return;
                wissel();
            });
            kop.addEventListener('keydown', function (e) {
                if ((e.key === 'Enter' || e.key === ' ') && e.target === kop) {
                    e.preventDefault();
                    wissel();
                }
            });
        });
    })();

    (function() {
        'use strict';

        // AI Question handler - disabled for now
        /*
        var aiSection = document.getElementById('aiSection');
        var aiInput = document.getElementById('aiQuestion');
        var aiSubmit = document.getElementById('aiSubmit');
        var aiResponse = document.getElementById('aiResponse');
        var aiResponseText = document.getElementById('aiResponseText');

        // Get user level from data attribute
        var userLevel = aiSection ? aiSection.dataset.userLevel : '';
        var userLevelName = aiSection ? aiSection.dataset.userLevelName : '';

        function submitAiQuestion() {
            var question = aiInput.value.trim();
            if (!question) {
                aiInput.focus();
                return;
            }

            // Show response area with training message
            aiResponse.classList.add('visible');
            aiResponseText.textContent = 'Nog even geduld, we zijn de AI nog aan het trainen';

            // Log the question with user level for future implementation
            if (typeof cmaLog !== 'undefined') {
                cmaLog.log('AI Question submitted:', {
                    question: question,
                    userLevel: userLevel,
                    userLevelName: userLevelName
                });
            }

            // Future: Send to API endpoint
            // fetch('api/ai_question.php', {
            //     method: 'POST',
            //     headers: { 'Content-Type': 'application/json' },
            //     body: JSON.stringify({
            //         question: question,
            //         userLevel: userLevel
            //     })
            // }).then(response => response.json())
            //   .then(data => { aiResponseText.textContent = data.answer; });
        }

        if (aiSubmit) {
            aiSubmit.addEventListener('click', submitAiQuestion);
        }

        if (aiInput) {
            // Submit on Ctrl+Enter (since Enter creates new lines in textarea)
            aiInput.addEventListener('keydown', function(e) {
                if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
                    e.preventDefault();
                    submitAiQuestion();
                }
            });
        }
        */

        // Handle menu card clicks when loaded in sidebar
        document.querySelectorAll('.menu-card-body a, .quick-card').forEach(function(link) {
            link.addEventListener('click', function(e) {
                if (window.parent && window.parent !== window && typeof window.parent.loadPage === 'function') {
                    e.preventDefault();
                    window.parent.loadPage(this.getAttribute('href'));
                }
            });
        });

        // Load frequent forms for all users
        var frequentForms = document.getElementById('frequentForms');
        var frequentFormsCard = document.getElementById('frequentFormsCard');

        if (frequentForms) {
            loadFrequentForms();
        }

        // Site-eigen statuskaarten (dashboard_cards_extra): elke kaart haalt
        // onafhankelijk zijn eigen JSON — één site-endpoint dat hapert mag de
        // platformkaarten niet raken, dus geen Promise.all en geen throw naar
        // buiten. De payload gaat als property naar lib-statusbars; zie het
        // contract in documentation.php ("Dashboard-kaarten per site").
        document.querySelectorAll('[data-site-card-endpoint]').forEach(function (body) {
            fetch(body.getAttribute('data-site-card-endpoint'), {
                headers: { 'Accept': 'application/json' }
            })
                .then(function (response) {
                    if (!response.ok) throw new Error('HTTP ' + response.status);
                    return response.json();
                })
                .then(function (payload) {
                    if (!payload || payload.error) {
                        throw new Error(payload && payload.error ? payload.error : 'lege payload');
                    }
                    var chart = document.createElement('lib-statusbars');
                    chart.data = payload;
                    body.replaceChildren(chart);
                })
                .catch(function (error) {
                    body.innerHTML = '<div class="stats-error">Kan status niet laden</div>';
                    throw error; // naar de foutafhandeling (JavaScript-log), niet stil
                });
        });

        // Load recent activity for all users
        var recentActivity = document.getElementById('recentActivity');
        var recentActivityCard = document.getElementById('recentActivityCard');

        if (recentActivity) {
            loadRecentActivity();
        }

        function loadFrequentForms() {
            fetch('api/user_forms.php')
                .then(function(response) {
                    if (!response.ok) throw new Error('API fout');
                    return response.json();
                })
                .then(function(forms) {
                    renderFrequentForms(forms);
                })
                .catch(function(error) {
                    frequentForms.innerHTML = '<div class="stats-error">Kan formulieren niet laden</div>';
                    throw error; // naar de foutafhandeling (JavaScript-log), niet stil
                });
        }

        function renderFrequentForms(forms) {
            if (!forms || forms.length === 0) {
                // Hide card if no frequent forms
                if (frequentFormsCard) {
                    frequentFormsCard.style.display = 'none';
                }
                return;
            }

            var linksHtml = forms.slice(0, 10).map(function(f) {
                var legacyUrl = 'form.php?form=' + encodeURIComponent(f.name);
                var icon = f.icon || 'lnr-file-empty';
                var displayName = f.title || ucfirst(f.name);
                return '<a href="' + legacyUrl + '" class="frequent-form-link">' +
                    '<span class="lnr ' + icon + '"></span>' +
                    '<span title="' + displayName + '">' + displayName + '</span>' +
                '</a>';
            }).join('');

            frequentForms.innerHTML = '<div class="frequent-forms-grid">' + linksHtml + '</div>';
        }

        function loadRecentActivity() {
            fetch('api/user_activity.php')
                .then(function(response) {
                    if (!response.ok) throw new Error('API fout');
                    return response.json();
                })
                .then(function(data) {
                    renderRecentActivity(data);
                })
                .catch(function(error) {
                    recentActivity.innerHTML = '<div class="stats-error">Kan activiteit niet laden</div>';
                    throw error; // naar de foutafhandeling (JavaScript-log), niet stil
                });
        }

        // Store activity data for export
        var recentActivityData = [];

        function renderRecentActivity(data) {
            if (!data.success || !data.entries || data.entries.length === 0) {
                // Hide card if no recent activity
                if (recentActivityCard) {
                    recentActivityCard.style.display = 'none';
                }
                return;
            }

            // Store for export
            recentActivityData = data.entries;

            // Show export button
            var exportBtn = document.getElementById('exportActivityBtn');
            if (exportBtn) {
                exportBtn.style.display = 'flex';
            }

            // Build a lib-table (dark-mode aware .listtable styling)
            var html = '<div class="activity-table-wrap">' +
                '<lib-table export="n"><table class="listtable">' +
                '<thead><tr class="listheader">' +
                '<th style="width: 80px;">Actie</th>' +
                '<th>Formulier</th>' +
                '<th style="width: 60px;">Tijd</th>' +
                '</tr></thead><tbody>';

            data.entries.forEach(function(entry) {
                var actionClass = 'view';
                var actionLabel = entry.action;
                if (entry.action === 'edit' || entry.action === 'wijzig') {
                    actionClass = 'edit';
                    actionLabel = 'Bewerkt';
                } else if (entry.action === 'add') {
                    actionClass = 'add';
                    actionLabel = 'Nieuw';
                } else if (entry.action === 'delete') {
                    actionClass = 'delete';
                    actionLabel = 'Verwijderd';
                } else if (entry.action === 'view') {
                    actionLabel = 'Bekeken';
                }

                var href = 'form.php?form=' + encodeURIComponent(entry.form);
                if (entry.record) {
                    href += '&id=' + entry.record;
                }

                html += '<tr class="listrow">' +
                    '<td><span class="activity-badge ' + actionClass + '">' + actionLabel + '</span></td>' +
                    '<td><a href="' + href + '" class="activity-form-link">' + escapeHtml(entry.formTitle) + '</a></td>' +
                    '<td class="activity-time">' + entry.time + '</td>' +
                '</tr>';
            });

            html += '</tbody></table></lib-table></div>';
            recentActivity.innerHTML = html;
        }

        function exportRecentActivity() {
            if (!recentActivityData || recentActivityData.length === 0) return;

            var csv = 'Actie;Formulier;Tijd\n';
            recentActivityData.forEach(function(entry) {
                var actionLabel = entry.action;
                if (entry.action === 'edit' || entry.action === 'wijzig') actionLabel = 'Bewerkt';
                else if (entry.action === 'add') actionLabel = 'Nieuw';
                else if (entry.action === 'delete') actionLabel = 'Verwijderd';
                else if (entry.action === 'view') actionLabel = 'Bekeken';

                csv += '"' + actionLabel + '";"' + (entry.formTitle || '').replace(/"/g, '""') + '";"' + entry.time + '"\n';
            });

            var blob = new Blob(['\ufeff' + csv], { type: 'text/csv;charset=utf-8;' });
            var link = document.createElement('a');
            link.href = URL.createObjectURL(blob);
            link.download = 'recente_activiteit.csv';
            link.click();
            URL.revokeObjectURL(link.href);
        }
        window.exportRecentActivity = exportRecentActivity;

        // Load dashboard stats for admins/developers
        var healthStats = document.getElementById('healthStats');
        var cacheStats = document.getElementById('cacheStats');
        var activityStats = document.getElementById('activityStats');
        var formsStats = document.getElementById('formsStats');
        var securityStats = document.getElementById('securityStats');
        var performanceStats = document.getElementById('performanceStats');
        var jslogStats = document.getElementById('jslogStats');
        var notFoundStats = document.getElementById('notFoundStats');
        var notFoundTop = document.getElementById('notFoundTop');

        if (healthStats || cacheStats || jslogStats || notFoundStats) {
            loadDashboardStats();
        }

        function loadDashboardStats() {
            fetch('api/dashboard_stats.php?action=all')
                .then(function(response) {
                    if (!response.ok) throw new Error('API fout');
                    return response.json();
                })
                .then(function(data) {
                    if (healthStats && data.errors) {
                        renderHealthStats(data.errors);
                    }
                    if (cacheStats && data.cache) {
                        renderCacheStats(data.cache);
                    }
                    if (activityStats && data.activity) {
                        renderActivityStats(data.activity);
                    }
                    if (formsStats && data.forms) {
                        renderFormsStats(data.forms);
                    }
                    if (securityStats && data.logins) {
                        renderSecurityStats(data.logins);
                    }
                    if (performanceStats && data.performance) {
                        renderPerformanceStats(data.performance);
                    }
                    if (jslogStats && data.jslog) {
                        renderJSLogStats(data.jslog);
                    }
                    if (notFoundStats && data.notfound) {
                        renderNotFoundStats(data.notfound);
                    }
                    // Store log settings for the toggle panel
                    if (data.log_settings) {
                        logSettingsData = data.log_settings;
                        // Check if verbose logging is enabled and show notification
                        checkVerboseLogging(data.log_settings);
                    }
                })
                .catch(function(error) {
                    var errorHtml = '<div class="stats-error">Kan gegevens niet laden</div>';
                    if (healthStats) healthStats.innerHTML = errorHtml;
                    if (cacheStats) cacheStats.innerHTML = errorHtml;
                    if (activityStats) activityStats.innerHTML = errorHtml;
                    if (formsStats) formsStats.innerHTML = errorHtml;
                    if (securityStats) securityStats.innerHTML = errorHtml;
                    if (performanceStats) performanceStats.innerHTML = errorHtml;
                    if (jslogStats) jslogStats.innerHTML = errorHtml;
                    if (notFoundStats) notFoundStats.innerHTML = errorHtml;
                    if (notFoundTop) notFoundTop.innerHTML = errorHtml;
                });
        }

        // Store last errors for popup
        var lastErrors = [];

        function renderHealthStats(errors) {
            if (!errors.exists) {
                healthStats.innerHTML = '<div class="stats-error">Errorlog niet gevonden</div>';
                return;
            }

            // Store last errors for popup
            lastErrors = errors.last_errors || [];

            // Show/hide the errors button based on whether there are errors
            var showErrorsBtn = document.getElementById('showErrorsBtn');
            if (showErrorsBtn) {
                showErrorsBtn.style.display = lastErrors.length > 0 ? 'flex' : 'none';
            }

            // Create stacked bar chart for daily errors by type (last 7 days)
            var daily = errors.daily || [];
            var maxCount = Math.max.apply(null, daily.map(function(d) { return d.count; })) || 1;
            var barsHtml = daily.map(function(d) {
                var totalHeight = Math.max(2, (d.count / maxCount) * 100);
                var errorPct = d.count > 0 ? (d.error / d.count * 100) : 0;
                var warningPct = d.count > 0 ? (d.warning / d.count * 100) : 0;
                var noticePct = d.count > 0 ? (d.notice / d.count * 100) : 0;
                var otherPct = d.count > 0 ? (d.other / d.count * 100) : 0;
                var tooltip = d.day + ': ' + d.count + ' (E:' + d.error + ' W:' + d.warning + ' N:' + d.notice + ')';
                return '<div class="bar" style="height:' + totalHeight + '%;" data-count="' + tooltip + '">' +
                    (d.error > 0 ? '<div class="bar-segment error" style="height:' + errorPct + '%;"></div>' : '') +
                    (d.warning > 0 ? '<div class="bar-segment warning" style="height:' + warningPct + '%;"></div>' : '') +
                    (d.notice > 0 ? '<div class="bar-segment notice" style="height:' + noticePct + '%;"></div>' : '') +
                    (d.other > 0 ? '<div class="bar-segment other" style="height:' + otherPct + '%;"></div>' : '') +
                '</div>';
            }).join('');

            var weekTypes = errors.by_type_week || {};
            // Calculate total including 'other' for accurate display
            var totalWeek = (weekTypes.error || 0) + (weekTypes.warning || 0) + (weekTypes.notice || 0) + (weekTypes.other || 0);

            // Nothing logged this week (all columns 0) — hide the whole card
            // instead of showing an empty bar chart.
            var healthCard = healthStats.closest('.stats-card');
            if (totalWeek === 0 && healthCard) {
                healthCard.style.display = 'none';
                return;
            }

            // Elke tegel springt naar zijn eigen niveau in de logviewer. Het
            // filter gebruikt dezelfde woorden waarop dashboard_stats de
            // regels verdeelt ('Fatal error' / 'Warning' / 'Notice'), dus wat
            // je te zien krijgt is precies wat deze tegel telde. "Overig" is
            // alles wat niet matcht en heeft dus geen filter.
            var phpTegel = function(waardeHtml, label, filter) {
                var href = 'tools.php?tool=logs&log=php'
                    + (filter ? '&filter=' + encodeURIComponent(filter) : '');
                return '<div class="stat-item clickable" onclick="cmaDashboardGaNaar(\'' + href + '\')"' +
                    ' title="Open deze regels in de logviewer">' +
                    waardeHtml + '<div class="stat-label">' + label + '</div></div>';
            };
            healthStats.innerHTML =
                '<div class="bar-chart">' + barsHtml + '</div>' +
                '<div class="stats-row">' +
                    phpTegel('<div class="stat-value error">' + (weekTypes.error || 0) + '</div>', 'Fouten', 'Fatal error') +
                    phpTegel('<div class="stat-value warning">' + (weekTypes.warning || 0) + '</div>', 'Waarschuwingen', 'Warning') +
                    phpTegel('<div class="stat-value" style="color:var(--color-info, #077ab2);">' + (weekTypes.notice || 0) + '</div>', 'Meldingen', 'Notice') +
                    phpTegel('<div class="stat-value" style="color:var(--text-muted, #999);">' + (weekTypes.other || 0) + '</div>', 'Overig', '') +
                '</div>';
        }

        function showErrorPopup() {
            if (lastErrors.length === 0) {
                return;
            }

            var errorsHtml = lastErrors.map(function(e) {
                // Het filter is een kaal stuk van de melding: zonder opmaak, en
                // kort genoeg dat pad- en regelverschillen niet meefilteren.
                var kaal = String(e.message || '').replace(/<[^>]*>/g, '');
                var zoek = 'tools.php?tool=logs&log=php&filter=' + encodeURIComponent(kaal.slice(0, 60));
                return '<div class="error-popup-row">' +
                    '<div style="display:flex; justify-content:space-between; align-items:baseline;">' +
                        '<span style="font-weight: 600; color: var(--text-muted, #666); font-size: var(--font-size-xs);">' + e.time + '</span>' +
                        '<a class="error-zoek" href="' + zoek + '">zoek in log →</a>' +
                    '</div>' +
                    '<div style="font-family: monospace; font-size: var(--font-size-xs); word-break: break-word;">' + e.message + '</div>' +
                '</div>';
            }).join('');

            if (errorsHtml === '') {
                errorsHtml = '<div style="padding: 8px 0;">Geen recente errors</div>';
            }

            // Use lib-dialog component
            var dialog = document.createElement('lib-dialog');
            dialog.id = 'errorDialog';
            dialog.setAttribute('title', 'Laatste errors (vandaag)');
            dialog.setAttribute('type', 'danger');
            dialog.setAttribute('size', 'large');
            dialog.innerHTML =
                '<div style="max-height: 500px; overflow-y: auto;">' + errorsHtml + '</div>' +
                '<div slot="footer" style="display: flex; justify-content: space-between; align-items: center; width: 100%;">' +
                    '<a href="tools/logs" onclick="return navigateToLog()" style="color: var(--color-primary, #204496); text-decoration: none; font-size: var(--font-size-sm);">Volledige errorlog bekijken</a>' +
                    '<button class="btn btn-primary" onclick="document.getElementById(\'errorDialog\').close()">Sluiten</button>' +
                '</div>';

            document.body.appendChild(dialog);
            dialog.open();

            // Clean up dialog when closed
            dialog.addEventListener('dialog-close', function() {
                dialog.remove();
            });
        }

        // Log settings panel toggle and render
        var logSettingsLoaded = false;
        var logSettingsData = null;

        // Make globally accessible for onclick handler
        window.toggleLogSettings = function() {
            var panel = document.getElementById('logSettingsPanel');
            if (!panel) return;

            if (panel.style.display === 'none') {
                panel.style.display = 'block';
                if (!logSettingsLoaded) {
                    renderLogSettings(logSettingsData);
                }
            } else {
                panel.style.display = 'none';
            }
        };

        function renderLogSettings(settings) {
            var panel = document.getElementById('logSettingsPanel');
            if (!panel) return;

            var content = panel.querySelector('.log-settings-content');
            if (!content) return;

            if (!settings) {
                content.innerHTML = '<div style="color: var(--text-muted, #666);">Geen gegevens beschikbaar</div>';
                return;
            }

            var html = '';
            var logs = ['perf_log', 'cache_log', 'debug_log', 'php_error_log'];

            logs.forEach(function(key) {
                var log = settings[key];
                if (!log) return;

                var iconClass = log.enabled ? 'enabled' : 'disabled';
                var icon = log.enabled ? '✓' : '○';
                var statusClass = '';
                var statusText = '';

                if (log.enabled) {
                    if (log.exists) {
                        statusClass = 'file-exists';
                        statusText = 'Bestand aanwezig';
                    } else if (log.path) {
                        statusClass = 'file-missing';
                        statusText = 'Bestand niet gevonden';
                    }
                } else {
                    statusText = 'Uitgeschakeld';
                }

                html += '<div class="log-setting-row">' +
                    '<span class="log-setting-icon ' + iconClass + '">' + icon + '</span>' +
                    '<span class="log-setting-label">' + log.label + '</span>' +
                    '<span class="log-setting-status ' + statusClass + '">' + statusText + '</span>' +
                '</div>';
            });

            html += '<div class="log-settings-footer">' +
                '<a href="tools/tools_settings.php" onclick="return navigateToPreferences()">Systeeminstellingen wijzigen</a>' +
            '</div>';

            content.innerHTML = html;
            logSettingsLoaded = true;
        }

        // Check if verbose logging is enabled and show notification
        function checkVerboseLogging(settings) {
            if (!settings) return;

            var enabledLogs = [];
            var logLabels = {
                'perf_log': 'Performance logging',
                'cache_log': 'Cache logging',
                'debug_log': 'Debug logging'
            };

            // Check which logs are enabled (exclude php_error_log as that's always needed)
            ['perf_log', 'cache_log', 'debug_log'].forEach(function(key) {
                if (settings[key] && settings[key].enabled && settings[key].notice !== false) {
                    enabledLogs.push(logLabels[key]);
                }
            });

            var notice = document.getElementById('loggingNotice');
            var noticeText = document.getElementById('loggingNoticeText');

            if (enabledLogs.length > 0 && notice && noticeText) {
                // Build readable text
                var text;
                if (enabledLogs.length === 1) {
                    text = enabledLogs[0] + ' is ingeschakeld.';
                } else if (enabledLogs.length === 2) {
                    text = enabledLogs.join(' en ') + ' zijn ingeschakeld.';
                } else {
                    text = enabledLogs.slice(0, -1).join(', ') + ' en ' + enabledLogs[enabledLogs.length - 1] + ' zijn ingeschakeld.';
                }
                noticeText.textContent = text;
                notice.style.display = 'block';
            }
        }

        // The logging switches live in Systeeminstellingen (tools_settings.php)
        function navigateToPreferences() {
            if (typeof window.loadPage === 'function') {
                window.loadPage('tools/tools_settings.php');
                return false;
            }
            return true;
        }

        function navigateToLog() {
            var dialog = document.getElementById('errorDialog');
            if (dialog) dialog.close();
            if (typeof window.loadPage === 'function') {
                window.loadPage('tools.php?tool=logs&log=php');
                return false;
            }
            return true;
        }

        // Navigatie vanaf een tegel: binnen de CMA-schil via loadPage (dan
        // bewegen menu en adresbalk mee), en anders een gewone navigatie —
        // zelfde afweging als navigateToLog hieronder.
        function gaNaar(href) {
            if (typeof window.loadPage === 'function') {
                window.loadPage(href);
            } else {
                window.location.href = href;
            }
        }
        window.cmaDashboardGaNaar = gaNaar;

        // Expose functions to global scope for onclick handlers
        window.showErrorPopup = showErrorPopup;
        window.navigateToLog = navigateToLog;
        window.navigateToPreferences = navigateToPreferences;

        function openCacheTool() {
            if (typeof window.loadPage === 'function') {
                window.loadPage('tools.php?tool=clearcache');
                return false;
            }
            window.location.href = 'tools.php?tool=clearcache';
            return false;
        }
        window.openCacheTool = openCacheTool;

        function openCmaMonitoring() {
            if (typeof window.loadPage === 'function') {
                window.loadPage('form.php?form=cmamonitoring');
                return false;
            }
            window.location.href = 'form.php?form=cmamonitoring';
            return false;
        }
        window.openCmaMonitoring = openCmaMonitoring;

        function renderCacheStats(cache) {
            // No APCu installed -> cache.apcu is null (see dashboard_stats.php) and
            // the cache-performance card is empty/meaningless, so hide it entirely.
            if (!cache || !cache.apcu) {
                var cacheCard = cacheStats.closest('.stats-card');
                if (cacheCard) cacheCard.style.display = 'none';
                return;
            }
            // No activity yet (0 hits AND 0 misses) -> the card would just show a
            // meaningless "0% / 0 / 0", so hide it (same as the no-APCu case).
            if ((Number(cache.hits) || 0) === 0 && (Number(cache.misses) || 0) === 0) {
                var idleCard = cacheStats.closest('.stats-card');
                if (idleCard) idleCard.style.display = 'none';
                return;
            }
            var ratio = Math.round(cache.hit_ratio || 0);
            var ratioClass = ratio >= 80 ? 'success' : (ratio >= 50 ? 'warning' : 'error');

            // Create conic gradient for donut chart
            var gradient = 'conic-gradient(var(--color-success, #28a745) 0% ' + ratio + '%, var(--color-error, #dc3545) ' + ratio + '% 100%)';

            // The kinds of cache entry that were most often not there
            var soortenHtml = '';
            if (cache.missers_per_soort && cache.missers_per_soort.length > 0) {
                soortenHtml = '<div class="cache-misses-list cache-misses-kinds">' +
                    '<div class="cache-misses-title">Meeste misses per soort</div>' +
                    cache.missers_per_soort.map(function(s) {
                        var gelezen = s.hits + s.misses;
                        return '<div class="cache-miss-item" title="' + escapeHtml(s.naam) + '">' +
                            '<span class="cache-miss-kind">' + escapeHtml(s.naam) + '</span>' +
                            '<span class="cache-miss-count">' + s.misses.toLocaleString('nl-NL') + ' van ' + gelezen.toLocaleString('nl-NL') +
                                ' (' + Math.round(s.misses / gelezen * 100) + '%)</span>' +
                        '</div>';
                    }).join('') +
                '</div>';
            }

            // Build misses list
            var missesHtml = '';
            if (cache.recent_misses && cache.recent_misses.length > 0) {
                missesHtml = '<div class="cache-misses-list">' +
                    '<div class="cache-misses-title">Recente misses:</div>' +
                    cache.recent_misses.slice(0, 5).map(function(m) {
                        var shortKey = m.key.length > 50 ? m.key.substring(0, 50) + '...' : m.key;
                        var timeOnly = m.time.split(' ')[1] || m.time;
                        return '<div class="cache-miss-item" title="' + escapeHtml(m.key) + '">' +
                            '<span class="cache-miss-time">' + timeOnly + '</span>' +
                            '<span class="cache-miss-key">' + escapeHtml(shortKey) + '</span>' +
                        '</div>';
                    }).join('') +
                '</div>';
            }

            cacheStats.innerHTML =
                '<div style="display: flex; flex-wrap: wrap; align-items: flex-start; gap: 20px;">' +
                    '<div style="flex: 0 1 200px; min-width: 0;">' +
                        '<div style="display: flex; align-items: flex-start; gap: 15px;">' +
                            '<div>' +
                                '<div class="donut-chart" style="background: ' + gradient + ';">' +
                                    '<span class="donut-value ' + ratioClass + '">' + ratio + '%</span>' +
                                '</div>' +
                                '<div style="margin-top: 6px; font-size: var(--font-size-xs); color: var(--text-muted); text-align: center;">' +
                                    'Backend: <span class="cma-page__strong">' + (cache.backend || '-') + '</span>' +
                                '</div>' +
                            '</div>' +
                            '<div style="flex: 1;">' +
                                '<div class="stat-item" style="margin-bottom: 8px;">' +
                                    '<div class="stat-value success">' + Number(cache.hits).toLocaleString('nl-NL') + '</div>' +
                                    '<div class="stat-label">Hits</div>' +
                                '</div>' +
                                '<div class="stat-item">' +
                                    '<div class="stat-value error">' + Number(cache.misses).toLocaleString('nl-NL') + '</div>' +
                                    '<div class="stat-label">Misses</div>' +
                                '</div>' +
                            '</div>' +
                        '</div>' +
                    '</div>' +
                    soortenHtml +
                    missesHtml +
                '</div>' +
                '<div class="stat-label">APCu, geteld in het php-proces dat deze kaart vulde' + (cache.sinds ? ', sinds ' + escapeHtml(cache.sinds) : '') + '. Elk proces telt apart.</div>';
        }

        function renderActivityStats(activity) {
            if (activity.error || !activity.daily || activity.daily.length === 0) {
                // No data -> hide the card instead of showing an empty "Geen gegevens".
                var activityCard = activityStats.closest('.stats-card');
                if (activityCard) activityCard.style.display = 'none';
                return;
            }

            // Create bar chart for daily activity
            var maxCount = Math.max.apply(null, activity.daily.map(function(d) { return d.count; })) || 1;
            var barsHtml = activity.daily.map(function(d) {
                var height = Math.max(2, (d.count / maxCount) * 100);
                return '<div class="bar" style="height:' + height + '%; background: var(--color-info, #077ab2);" data-count="' + d.date + ': ' + d.count + '"></div>';
            }).join('');

            activityStats.innerHTML =
                '<div class="bar-chart">' + barsHtml + '</div>' +
                '<div class="stats-row">' +
                    '<div class="stat-item">' +
                        '<div class="stat-value">' + activity.total_actions + '</div>' +
                        '<div class="stat-label">Acties</div>' +
                    '</div>' +
                    '<div class="stat-item">' +
                        '<div class="stat-value">' + activity.unique_users + '</div>' +
                        '<div class="stat-label">Gebruikers</div>' +
                    '</div>' +
                '</div>';
        }

        function renderNotFoundStats(nf) {
            // Nothing logged -> hide both 404 cards (keeps the dashboard tidy).
            // Hack attempts alone still show the card: they are counted apart, not hidden.
            if (!nf || !nf.exists || ((Number(nf.total) || 0) === 0 && (Number(nf.hack) || 0) === 0)) {
                [notFoundStats, notFoundTop].forEach(function(el) {
                    if (el) { var c = el.closest('.stats-card'); if (c) c.style.display = 'none'; }
                });
                return;
            }

            // Per-day bar chart (same .bar-chart/.bar pattern as the activity widget).
            var daily = nf.daily || [];
            var maxCount = Math.max.apply(null, daily.map(function(d) { return d.count; }).concat([1]));
            var barsHtml = daily.map(function(d) {
                var height = Math.max(2, (d.count / maxCount) * 100);
                return '<div class="bar" style="height:' + height + '%; background: var(--color-warning, #e0a800);" data-count="' + d.date + ': ' + d.count + '"></div>';
            }).join('');

            var nfLog = function(extra) {
                return "cmaDashboardGaNaar('tools.php?tool=logs&log=404" + (extra || '') + "')";
            };
            notFoundStats.innerHTML =
                '<div class="bar-chart">' + barsHtml + '</div>' +
                '<div class="stats-row">' +
                    '<div class="stat-item clickable" onclick="' + nfLog() + '" title="Open de 404-log van vandaag"><div class="stat-value">' + nf.today + '</div><div class="stat-label">Vandaag</div></div>' +
                    '<div class="stat-item clickable" onclick="' + nfLog() + '" title="Open de 404-log"><div class="stat-value">' + nf.total + '</div><div class="stat-label">14 dagen</div></div>' +
                    '<div class="stat-item clickable" onclick="' + nfLog('&tab=hack') + '" title="URLs op de hacklijst — apart geteld, niet in de grafiek"><div class="stat-value">' + (nf.hack || 0) + '</div><div class="stat-label">Hackpogingen</div></div>' +
                '</div>';

            // Most-missed URLs (reuses the .hbar-* list from the forms widget).
            if (notFoundTop) {
                var top = nf.top || [];
                if (top.length === 0) {
                    var tc = notFoundTop.closest('.stats-card');
                    if (tc) tc.style.display = 'none';
                } else {
                    var maxTop = top[0].count || 1;
                    notFoundTop.innerHTML = '<div class="hbar-chart">' + top.map(function(t) {
                        var pct = Math.round((t.count / maxTop) * 100);
                        var shortPath = t.path.length > 46 ? '…' + t.path.slice(-45) : t.path;
                        // Elke gemiste URL linkt naar zijn eigen regels in de
                        // logreader: het filter is de pure padtekst.
                        var nfHref = 'tools.php?tool=logs&log=404&filter=' + encodeURIComponent(t.path);
                        return '<div class="hbar-item">' +
                            '<a class="hbar-label" href="' + nfHref + '" title="' + escapeHtml(t.path) + '">' + escapeHtml(shortPath) + '</a>' +
                            '<div class="hbar-track"><div class="hbar-fill" style="width:' + pct + '%"></div></div>' +
                            '<span class="hbar-value">' + t.count + '</span>' +
                        '</div>';
                    }).join('') + '</div>';
                }
            }
        }

        function renderFormsStats(forms) {
            if (forms.error || !forms.forms || forms.forms.length === 0) {
                // Hide card if no data
                var formsCard = formsStats.closest('.stats-card');
                if (formsCard) {
                    formsCard.style.display = 'none';
                }
                return;
            }

            var maxCount = forms.forms[0].count || 1;
            var barsHtml = forms.forms.slice(0, 5).map(function(f) {
                var pct = Math.round((f.count / maxCount) * 100);
                var href = 'form.php?form=' + encodeURIComponent(f.name);
                var displayTitle = f.title || ucfirst(f.name);
                return '<div class="hbar-item">' +
                    '<a class="hbar-label" href="' + href + '" title="' + displayTitle + '">' + displayTitle + '</a>' +
                    '<div class="hbar-track"><div class="hbar-fill" style="width:' + pct + '%"></div></div>' +
                    '<span class="hbar-value">' + f.count + '</span>' +
                '</div>';
            }).join('');

            formsStats.innerHTML = '<div class="hbar-chart">' + barsHtml + '</div>';
        }

        function renderSecurityStats(logins) {
            if (logins.error) {
                // No data -> hide the card instead of showing an empty "Geen gegevens".
                var securityCardErr = document.getElementById('securityCard');
                if (securityCardErr) securityCardErr.style.display = 'none';
                return;
            }

            // Hide the card if both values are 0
            if (logins.today === 0 && logins.week === 0) {
                var securityCard = document.getElementById('securityCard');
                if (securityCard) {
                    securityCard.style.display = 'none';
                }
                checkSecurityPerfRow();
                return;
            }

            var todayAlert = logins.today > 5 ? ' alert' : '';
            var weekAlert = logins.week > 20 ? ' alert' : '';

            securityStats.innerHTML =
                '<div class="security-grid">' +
                    '<div class="security-item' + todayAlert + '">' +
                        '<div class="security-value">' + logins.today + '</div>' +
                        '<div class="security-label">Vandaag mislukt</div>' +
                    '</div>' +
                    '<div class="security-item' + weekAlert + '">' +
                        '<div class="security-value">' + logins.week + '</div>' +
                        '<div class="security-label">Deze week</div>' +
                    '</div>' +
                '</div>';
        }

        // Check if Row 3 should be hidden (both security and performance cards hidden)
        function checkSecurityPerfRow() {
            var row = document.getElementById('securityPerfRow');
            var secCard = document.getElementById('securityCard');
            var perfCard = document.getElementById('performanceCard');
            if (row) {
                var secHidden = secCard && secCard.style.display === 'none';
                var perfHidden = !perfCard || perfCard.style.display === 'none';
                if (secHidden && perfHidden) {
                    row.style.display = 'none';
                }
            }
        }

        function renderPerformanceStats(perf) {
            if (!perf || ((!perf.slow_queries || perf.slow_queries.length === 0) && (!perf.slow_api || perf.slow_api.length === 0))) {
                // Hide the entire card when no slow operations
                var perfCard = document.getElementById('performanceCard');
                if (perfCard) {
                    perfCard.style.display = 'none';
                }
                checkSecurityPerfRow();
                return;
            }

            var html = '';

            // Slow queries section
            if (perf.slow_queries && perf.slow_queries.length > 0) {
                html += '<div style="margin-bottom: 12px;">' +
                    '<div style="font-weight: 600; font-size: var(--font-size-xs); color: var(--text-muted, #666); margin-bottom: 6px;">Trage queries</div>';
                perf.slow_queries.slice(0, 3).forEach(function(q) {
                    var duration = q.ms ? Math.round(q.ms) + 'ms' : '-';
                    var sqlPreview = (q.sql || '-').substring(0, 254);
                    if (q.sql && q.sql.length > 254) sqlPreview += '...';
                    var queryUrl = 'tools.php?tool=query&sql=' + encodeURIComponent(q.sql || '');
                    html += '<div class="hbar-item" style="margin-bottom: 4px; display: flex; align-items: center;">' +
                        '<a href="' + queryUrl + '" class="hbar-label perf-sql-link" style="flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: var(--font-size-xs); text-decoration: none;" title="Klik om te openen in Query Tool&#10;&#10;' + (q.sql || '').replace(/"/g, '&quot;') + '">' + sqlPreview + '</a>' +
                        '<span class="hbar-value" style="color: var(--color-error, #dc3545); min-width: 50px; text-align: right; font-size: var(--font-size-xs); font-weight: 600;">' + duration + '</span>' +
                    '</div>';
                });
                html += '</div>';
            }

            // Slow API calls section
            if (perf.slow_api && perf.slow_api.length > 0) {
                // Store slow_api data for popup access
                window._slowApiData = perf.slow_api;

                html += '<div>' +
                    '<div style="font-weight: 600; font-size: var(--font-size-xs); color: var(--text-muted, #666); margin-bottom: 6px;">Trage API calls</div>';
                perf.slow_api.slice(0, 3).forEach(function(a, idx) {
                    var duration = a.ms ? Math.round(a.ms) + 'ms' : '-';
                    var endpoint = (a.action || '-').substring(0, 254);
                    if (a.action && a.action.length > 254) endpoint += '...';
                    html += '<div class="hbar-item" style="margin-bottom: 4px; display: flex; align-items: center;">' +
                        '<a href="#" class="hbar-label perf-api-link" style="flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: var(--font-size-xs); text-decoration: none;" title="Klik voor details" data-api-idx="' + idx + '" onclick="showApiPopup(' + idx + '); return false;">' + endpoint + '</a>' +
                        '<span class="hbar-value" style="color: var(--color-warning, #f59e0b); min-width: 50px; text-align: right; font-size: var(--font-size-xs); font-weight: 600;">' + duration + '</span>' +
                    '</div>';
                });
                html += '</div>';
            }

            performanceStats.innerHTML = html;
        }

        // Store last JS errors for popup
        var lastJSErrors = [];

        function renderJSLogStats(jslog) {
            if (!jslog) {
                jslogStats.innerHTML = '<p class="stats-leeg">Geen JavaScript-fouten deze week.</p>';
                return;
            }

            // Store last errors for popup
            lastJSErrors = jslog.last_errors || [];

            // Show/hide the logs button based on whether there are entries
            var showJSLogsBtn = document.getElementById('showJSLogsBtn');
            var totalWeek = (jslog.week.error || 0) + (jslog.week.warning || 0) + (jslog.week.info || 0);
            if (showJSLogsBtn) {
                showJSLogsBtn.style.display = totalWeek > 0 ? 'flex' : 'none';
            }

            // Hide card if no data
            if (totalWeek === 0) {
                var jslogCard = jslogStats.closest('.stats-card');
                if (jslogCard) {
                    jslogCard.style.display = 'none';
                }
                return;
            }

            var errorClass = jslog.week.error > 10 ? 'error' : (jslog.week.error > 0 ? 'warning' : 'success');

            var jsTegel = function(waardeHtml, label) {
                return '<div class="stat-item clickable"' +
                    ' onclick="cmaDashboardGaNaar(\'tools.php?tool=logs&log=jserrors\')"' +
                    ' title="Open de JavaScript-log in de logviewer">' +
                    waardeHtml + '<div class="stat-label">' + label + '</div></div>';
            };
            jslogStats.innerHTML =
                '<div class="stats-row" style="margin-top: 0; padding-top: 0; border-top: none;">' +
                    jsTegel('<div class="stat-value error">' + (jslog.week.error || 0) + '</div>', 'Errors') +
                    jsTegel('<div class="stat-value warning">' + (jslog.week.warning || 0) + '</div>', 'Warnings') +
                    jsTegel('<div class="stat-value" style="color:var(--color-info, #077ab2);">' + (jslog.week.info || 0) + '</div>', 'Info') +
                '</div>';
        }

        function showJSLogsPopup() {
            if (lastJSErrors.length === 0) {
                return;
            }

            var errorsHtml = lastJSErrors.map(function(e) {
                var zoek = 'tools.php?tool=logs&log=jserrors&filter='
                    + encodeURIComponent(String(e.message || e.source || '').slice(0, 60));
                return '<div class="error-popup-row">' +
                    '<div style="display: flex; justify-content: space-between; align-items: baseline;">' +
                        '<span style="font-weight: 600; color: var(--color-primary, #204496); font-size: var(--font-size-xs);">' + escapeHtml(e.source || 'unknown') + '</span>' +
                        '<span style="color: var(--text-muted, #666); font-size: var(--font-size-xs);">' + e.time +
                        ' <a class="error-zoek" href="' + zoek + '">zoek in log →</a></span>' +
                    '</div>' +
                    '<div style="font-family: monospace; font-size: var(--font-size-xs); word-break: break-word; margin-top: 4px;">' + escapeHtml(e.message || '') + '</div>' +
                '</div>';
            }).join('');

            if (errorsHtml === '') {
                errorsHtml = '<div style="padding: 8px 0;">Geen recente JavaScript errors</div>';
            }

            // Use lib-dialog component
            var dialog = document.createElement('lib-dialog');
            dialog.id = 'jslogDialog';
            dialog.setAttribute('title', 'Laatste JavaScript Errors');
            dialog.setAttribute('type', 'danger');
            dialog.setAttribute('size', 'large');
            dialog.innerHTML =
                '<div style="max-height: 500px; overflow-y: auto;">' + errorsHtml + '</div>' +
                '<div slot="footer">' +
                    '<button class="btn btn-primary" onclick="document.getElementById(\'jslogDialog\').close()">Sluiten</button>' +
                '</div>';

            document.body.appendChild(dialog);
            dialog.open();

            // Clean up dialog when closed
            dialog.addEventListener('dialog-close', function() {
                dialog.remove();
            });
        }

        // Expose to global scope
        window.showJSLogsPopup = showJSLogsPopup;

        // Show API details popup using lib-dialog
        function showApiPopup(idx) {
            var data = window._slowApiData ? window._slowApiData[idx] : null;
            if (!data) return;

            // Close existing dialog if any
            hideApiPopup();

            var html = '';
            html += '<div class="api-detail-row"><span class="api-detail-label">Actie:</span><span class="api-detail-value">' + escapeHtml(data.action || '-') + '</span></div>';
            html += '<div class="api-detail-row"><span class="api-detail-label">Duur:</span><span class="api-detail-value duration">' + (data.ms ? Math.round(data.ms) + ' ms' : '-') + '</span></div>';

            if (data.ts) {
                var timestamp = data.ts;
                if (typeof timestamp === 'number') {
                    var d = new Date(timestamp * 1000);
                    timestamp = d.toLocaleString('nl-NL');
                }
                html += '<div class="api-detail-row"><span class="api-detail-label">Tijdstip:</span><span class="api-detail-value">' + escapeHtml(timestamp) + '</span></div>';
            }

            if (data.url) {
                html += '<div class="api-detail-row"><span class="api-detail-label">URL:</span><span class="api-detail-value">' + escapeHtml(data.url) + '</span></div>';
            }

            if (data.method) {
                html += '<div class="api-detail-row"><span class="api-detail-label">Methode:</span><span class="api-detail-value">' + escapeHtml(data.method) + '</span></div>';
            }

            if (data.ctx && Object.keys(data.ctx).length > 0) {
                html += '<div class="api-detail-row" style="flex-direction: column;">' +
                    '<span class="api-detail-label" style="margin-bottom: 6px;">Context:</span>' +
                    '<div class="api-detail-context">' + escapeHtml(JSON.stringify(data.ctx, null, 2)) + '</div>' +
                '</div>';
            }

            // Build URL for re-testing
            var retestUrl = data.url;
            if (!retestUrl && data.action) {
                var params = ['action=' + encodeURIComponent(data.action)];
                if (data.ctx && data.ctx.form) {
                    params.push('form=' + encodeURIComponent(data.ctx.form));
                }
                retestUrl = 'form_api.php?' + params.join('&');
            }

            // Add re-test section if we have a URL
            if (retestUrl) {
                data.url = retestUrl;
                window._currentApiRetest = data;

                html += '<div style="margin-top: 16px; padding-top: 16px; border-top: 1px solid var(--border-color, #e0e0e0);">' +
                    '<button class="btn btn-primary" onclick="reTestApi()" id="retestBtn">Test opnieuw (10x)</button>' +
                    '<div id="retestResults" style="display: none; width: 100%; margin-top: 40px;"></div>' +
                '</div>';
            }

            // Create lib-dialog - use large size for 35% more width than medium
            var dialog = document.createElement('lib-dialog');
            dialog.id = 'apiDialog';
            dialog.setAttribute('title', 'API Call Details');
            dialog.setAttribute('size', 'large');
            dialog.innerHTML = html +
                '<div slot="footer">' +
                    '<button class="btn btn-primary" onclick="hideApiPopup()">Sluiten</button>' +
                '</div>';

            document.body.appendChild(dialog);
            dialog.open();

            dialog.addEventListener('dialog-close', function() {
                window._currentApiRetest = null;
                dialog.remove();
            });
        }

        function hideApiPopup() {
            var dialog = document.getElementById('apiDialog');
            if (dialog) {
                dialog.close();
            }
            window._currentApiRetest = null;
        }

        // Re-test API call 10 times and show results
        async function reTestApi() {
            var data = window._currentApiRetest;
            if (!data || !data.url) return;

            var btn = document.getElementById('retestBtn');
            var resultsDiv = document.getElementById('retestResults');

            if (!btn || !resultsDiv) return;

            // Disable button and show loading text
            btn.disabled = true;
            btn.textContent = 'Bezig...';
            resultsDiv.style.display = 'block';
            resultsDiv.innerHTML = '<div style="text-align: center; color: var(--text-muted, #666);">Bezig met testen...</div>';

            var results = [];
            var successCount = 0;
            var errorCount = 0;
            var totalTime = 0;

            // Run 10 tests sequentially
            for (var i = 0; i < 10; i++) {
                var testNum = i + 1;
                var startTime = performance.now();

                try {
                    // Add cache buster to prevent caching
                    var testUrl = data.url + (data.url.includes('?') ? '&' : '?') + '_retest=' + Date.now() + '_' + i;
                    var response = await fetch(testUrl, {
                        method: data.method || 'GET',
                        cache: 'no-store'
                    });
                    var endTime = performance.now();
                    var duration = Math.round(endTime - startTime);
                    totalTime += duration;

                    if (response.ok) {
                        successCount++;
                        results.push({ num: testNum, success: true, ms: duration, status: response.status });
                    } else {
                        errorCount++;
                        results.push({ num: testNum, success: false, ms: duration, status: response.status });
                    }
                } catch (err) {
                    var endTime = performance.now();
                    var duration = Math.round(endTime - startTime);
                    totalTime += duration;
                    errorCount++;
                    results.push({ num: testNum, success: false, ms: duration, error: err.message });
                }

                // Update results display after each test
                updateRetestDisplay(resultsDiv, results, successCount, errorCount, totalTime, testNum);
            }

            // Re-enable button
            btn.disabled = false;
            btn.textContent = 'Test opnieuw (10x)';
        }

        function updateRetestDisplay(container, results, successCount, errorCount, totalTime, completed) {
            var html = '';

            // Add histogram at the top if all tests complete
            if (completed >= 10) {
                var times = results.map(function(r) { return r.ms; });
                var colors = results.map(function(r) { return r.success ? 'success' : 'error'; });

                html += '<lib-histogram ' +
                    'mode="values" ' +
                    'data="' + times.join(',') + '" ' +
                    'colors="' + colors.join(',') + '" ' +
                    'unit="ms" ' +
                    'height="180" ' +
                    'show-stats="bottom" ' +
                    'show-labels="false">' +
                '</lib-histogram>';

                // Success/error count
                html += '<div class="api-retest-summary" style="margin-top: 8px; color: ' +
                    (errorCount > 0 ? 'var(--color-error, #dc3545)' : 'var(--color-success, #28a745)') + ';">' +
                    successCount + '/10 succesvol' + (errorCount > 0 ? ', ' + errorCount + ' fouten' : '') +
                '</div>';
            }

            // Individual test results
            results.forEach(function(r) {
                var statusClass = r.success ? 'success' : 'error';
                var statusText = r.success ? 'OK' : (r.error || 'HTTP ' + r.status);
                html += '<div class="api-retest-row ' + statusClass + '">' +
                    '<span>Test #' + r.num + '</span>' +
                    '<span>' + r.ms + ' ms - ' + statusText + '</span>' +
                '</div>';
            });

            container.innerHTML = html;
        }

        // escapeHtml() and ucfirst() provided by cma-utils.js

        // Expose popup functions to global scope for onclick handlers
        window.showApiPopup = showApiPopup;
        window.hideApiPopup = hideApiPopup;
        window.reTestApi = reTestApi;

    })();
    </script>
</div>

</body>
</html>
