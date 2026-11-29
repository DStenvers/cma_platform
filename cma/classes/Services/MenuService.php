<?php

declare(strict_types=1);

namespace Cma\Services;

use App\Library\Cache;
use Cma\ConfigLoader;
use Cma\SecurityHelper;

/**
 * Menu Service
 *
 * Loads menu configuration from /site/config/menu.json (external)
 * Stores menu configuration in /site/data/menu.json
 * Replaces database-based menu from tblMenu and tblMenuItems
 *
 * Access Levels:
 * - "user" (default): All logged-in users
 * - "admin": Requires admin privileges
 * - "developer": Requires developer privileges
 */
class MenuService
{
    private static ?array $menuData = null;

    /**
     * Access level values (higher = more privileges)
     */
    private const ACCESS_LEVELS = [
        'user' => 0,
        'admin' => 1,
        'developer' => 2,
    ];

    /**
     * Config path (in /site/data/, outside CMA so updates don't overwrite it)
     */
    private const CONFIG_PATH = __DIR__ . '/../../../data/cma_menu.json';
    /** Legacy filename, read as a fallback until the site runs the rename migration. */
    private const LEGACY_CONFIG_PATH = __DIR__ . '/../../../data/menu.json';

    /**
     * Get the active config path: prefer data/cma_menu.json, fall back to the legacy
     * data/menu.json until the consumer site has been migrated (see the
     * *_rename_menu_to_cma_menu migration). Defaults to the new name when neither exists.
     */
    private static function getConfigPath(): string
    {
        if (is_file(self::CONFIG_PATH)) {
            return self::CONFIG_PATH;
        }
        if (is_file(self::LEGACY_CONFIG_PATH)) {
            return self::LEGACY_CONFIG_PATH;
        }
        return self::CONFIG_PATH;
    }

    /**
     * Haal applicatie configuratie op (logo, kleuren, etc.)
     * Reads from config/app.json
     *
     * @return array
     */
    public static function getApplicationConfig(): array
    {
        $appConfig = ConfigLoader::getAppConfig();
        $company = $appConfig['company'] ?? [];

        return [
            'logo' => $company['logo'] ?? '',
            'logoWidth' => $company['logoWidth'] ?? 200,
            'logoHeight' => $company['logoHeight'] ?? 50,
            'url' => $company['url'] ?? '../',
            'backgroundColor' => $company['backgroundColor'] ?? '#3F096E'
        ];
    }

    /**
     * Haal specifieke applicatie waarde op
     *
     * @param string $key Sleutel (logo, logoWidth, logoHeight, url, backgroundColor)
     * @param mixed $default Standaardwaarde
     * @return mixed
     */
    public static function getApplicationValue(string $key, $default = null)
    {
        $config = self::getApplicationConfig();
        return $config[$key] ?? $default;
    }

    /**
     * Get all menus with their items
     *
     * @param bool $filterByAccess If true, filter by current user's access level
     * @return array
     */
    public static function getMenus(bool $filterByAccess = false): array
    {
        self::loadMenuData();
        $menus = self::$menuData['menus'] ?? [];

        // Visibility (enabled/visible) is NOT user-specific, so honour it for
        // EVERY caller — not only when access-filtering. Previously these flags
        // were checked only inside filterMenusByAccessLevel(), so render paths
        // that call getMenus() without $filterByAccess (e.g. JsonFormRenderer's
        // forms tree) ignored a menu item's "active"/visible flag completely.
        $menus = self::filterVisibleItems($menus);

        if ($filterByAccess) {
            $menus = self::filterMenusByAccessLevel($menus);
        }

        return $menus;
    }

    /**
     * Drop disabled menus and disabled/invisible items. Applied to every
     * getMenus() result regardless of access filtering. Robust against the
     * legacy "N"/"0"/"false" string flag values (see isFlagDisabled()).
     *
     * @param array $menus
     * @return array
     */
    private static function filterVisibleItems(array $menus): array
    {
        $result = [];
        foreach ($menus as $menu) {
            if (self::isFlagDisabled($menu['enabled'] ?? null)) {
                continue;
            }
            $items = [];
            foreach ($menu['items'] ?? [] as $item) {
                if (self::isFlagDisabled($item['enabled'] ?? null)) {
                    continue;
                }
                if (self::isFlagDisabled($item['visible'] ?? null)) {
                    continue;
                }
                $items[] = $item;
            }
            $menu['items'] = $items;
            $result[] = $menu;
        }
        return $result;
    }

    /**
     * Get current user's access level value
     *
     * @return int 0=user, 1=admin, 2=developer
     */
    private static function getCurrentAccessLevel(): int
    {
        if (SecurityHelper::isDeveloper()) {
            return self::ACCESS_LEVELS['developer'];
        }
        if (SecurityHelper::isAdmin()) {
            return self::ACCESS_LEVELS['admin'];
        }
        return self::ACCESS_LEVELS['user'];
    }

    /**
     * Treat any of the common "disabled" representations the same way.
     * Missing key / null → not disabled (default-on). Anything else
     * runs through the truthy mapping that mirrors
     * ConfigFormService::convertFieldValue for checkbox/switch types,
     * with one extra: a bare "0" / "false" / "no" / "n" / "off" all
     * count as off so legacy saved values (notably the
     * form-associated lib-switch "N") drop out cleanly.
     */
    private static function isFlagDisabled($v): bool
    {
        if ($v === null) { return false; }
        if (is_bool($v)) { return $v === false; }
        if (is_int($v) || is_float($v)) { return ((int)$v) === 0; }
        if (is_string($v)) {
            $s = strtolower(trim($v));
            return in_array($s, ['', '0', 'false', 'no', 'n', 'off'], true);
        }
        return false;
    }

    /**
     * Filter menus based on user's access level
     *
     * @param array $menus
     * @return array Filtered menus
     */
    private static function filterMenusByAccessLevel(array $menus): array
    {
        $userLevel = self::getCurrentAccessLevel();
        $filteredMenus = [];

        foreach ($menus as $menu) {
            // Skip disabled menus.  Robust against legacy "N" / "false"
            // strings the form-associated lib-switch used to save —
            // older saved configs may have flag values that aren't
            // strictly `=== false` but still mean disabled.
            if (self::isFlagDisabled($menu['enabled'] ?? null)) {
                continue;
            }

            // Check menu-level access
            $menuLevel = self::ACCESS_LEVELS[$menu['accessLevel'] ?? 'user'] ?? 0;
            if ($menuLevel > $userLevel) {
                continue; // User doesn't have access to this menu
            }

            // Filter items within the menu
            $filteredItems = [];
            foreach ($menu['items'] ?? [] as $item) {
                // Skip disabled or invisible items
                if (self::isFlagDisabled($item['enabled'] ?? null)) {
                    continue;
                }
                if (self::isFlagDisabled($item['visible'] ?? null)) {
                    continue;
                }
                $itemLevel = self::ACCESS_LEVELS[$item['accessLevel'] ?? 'user'] ?? 0;
                if ($itemLevel <= $userLevel) {
                    $filteredItems[] = $item;
                }
            }

            // Only include menu if it has visible items
            if (!empty($filteredItems)) {
                $menu['items'] = $filteredItems;
                $filteredMenus[] = $menu;
            }
        }

        return $filteredMenus;
    }

    /**
     * Get a specific menu by ID
     *
     * @param int $menuId
     * @return array|null
     */
    public static function getMenu(int $menuId): ?array
    {
        self::loadMenuData();
        foreach (self::$menuData['menus'] ?? [] as $menu) {
            if (($menu['id'] ?? 0) === $menuId) {
                return $menu;
            }
        }
        return null;
    }

    /**
     * Get menu item by ID
     *
     * @param int $itemId
     * @return array|null
     */
    public static function getMenuItem(int $itemId): ?array
    {
        self::loadMenuData();
        foreach (self::$menuData['menus'] ?? [] as $menu) {
            foreach ($menu['items'] ?? [] as $item) {
                if (($item['id'] ?? 0) === $itemId) {
                    return $item;
                }
            }
        }
        return null;
    }

    /**
     * Form access types (can be set per menu item)
     */
    private const FORM_ACCESS = [
        'none' => SecurityHelper::ACCESS_NONE,
        'readonly' => SecurityHelper::ACCESS_READ,
        'full' => SecurityHelper::ACCESS_FULL,
    ];

    /**
     * Get access level for a form (centralized access check)
     *
     * Logic:
     * 1. Admin/Developer: Always full access (ACCESS_FULL_BEHEER)
     * 2. Normal user: Check group-based rights from tblGroupRights
     * 3. If no rights found: No access (ACCESS_NONE)
     *
     * @param string $formName Form name to check
     * @return int SecurityHelper access constant (ACCESS_NONE, ACCESS_READ, ACCESS_FULL, ACCESS_FULL_BEHEER)
     */
    public static function getFormAccessLevel(string $formName): int
    {
        // Must be logged in
        if (!SecurityHelper::isLoggedIn()) {
            return SecurityHelper::ACCESS_NONE;
        }

        // Admins and developers always have full access
        if (SecurityHelper::isAdmin()) {
            return SecurityHelper::ACCESS_FULL_BEHEER;
        }

        // Normal user: check group-based rights
        $formId = \Cma\JsonFormLoader::getFormIdByName($formName);

        if ($formId === null) {
            // Form has no sourceFormId - cannot check group rights
            return SecurityHelper::ACCESS_NONE;
        }

        $userId = (int)(SecurityHelper::getCurrentUserId());

        if ($userId <= 0) {
            return SecurityHelper::ACCESS_NONE;
        }

        // Check group-based access via SecurityHelper
        // This checks tblGroupRights for the user's group memberships
        // Return access level (defaults to NONE if no rights found)
        return SecurityHelper::checkFormRights($userId, $formId);
    }

    /**
     * Find menu item by form name (JSON filename without .json)
     *
     * @param string $formName
     * @return array|null
     */
    public static function findMenuItemByFormName(string $formName): ?array
    {
        self::loadMenuData();
        foreach (self::$menuData['menus'] ?? [] as $menu) {
            foreach ($menu['items'] ?? [] as $item) {
                // Check 'form' property (used in menu.json)
                if (($item['form'] ?? '') === $formName) {
                    return $item;
                }
                // Also check 'formName' for backward compatibility
                if (($item['formName'] ?? '') === $formName) {
                    return $item;
                }
            }
        }
        return null;
    }

    /**
     * Get menu item ID for a form name (for security checks)
     *
     * @param string $formName
     * @return int|null
     */
    public static function getMenuItemIdForForm(string $formName): ?int
    {
        $item = self::findMenuItemByFormName($formName);
        return $item ? ($item['id'] ?? null) : null;
    }

    /**
     * Get all menu items (flat list)
     *
     * @return array
     */
    public static function getAllItems(): array
    {
        self::loadMenuData();
        $items = [];
        foreach (self::$menuData['menus'] ?? [] as $menu) {
            foreach ($menu['items'] ?? [] as $item) {
                $item['menuId'] = $menu['id'] ?? 0;
                $item['menuName'] = $menu['name'] ?? '';
                $items[] = $item;
            }
        }
        return $items;
    }

    /**
     * Load menu data from JSON file
     */
    private static function loadMenuData(): void
    {
        if (self::$menuData !== null) {
            return;
        }

        // Try cache first
        $cacheKey = 'menu_config';
        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            self::$menuData = $cached;
            return;
        }

        // Load from file (external preferred, fallback to internal)
        $configPath = self::getConfigPath();
        if (!file_exists($configPath)) {
            self::$menuData = ['menus' => []];
            return;
        }

        $json = file_get_contents($configPath);
        if ($json === false) {
            self::$menuData = ['menus' => []];
            return;
        }

        $data = json_decode($json, true);
        if ($data === null) {
            self::$menuData = ['menus' => []];
            return;
        }

        self::$menuData = $data;

        // Cache for 1 hour
        Cache::set($cacheKey, self::$menuData, 3600);
    }

    /**
     * Clear cached menu data (call after menu.json is updated)
     */
    public static function clearCache(): void
    {
        self::$menuData = null;
        Cache::delete('menu_config');
    }

}
