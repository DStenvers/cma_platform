<?php

declare(strict_types=1);

namespace Cma\Services;

use Cma\ConfigLoader;

/**
 * Module settings: per-module key/value settings edited in the CMA (tool "Module-instellingen", form "modulesettings") and read by site
 * code — what the classic CMA kept in tblModuleParameters (mod_maint.asp) and lib_XMLSnippets handed to templates.
 *
 *   $intro = ModuleParameters::get('nieuws', 'intro', 'Welkom');
 *   foreach (ModuleParameters::all('nieuws') as $name => $value) { ... }
 *
 * The values live in data/module_settings.json (ConfigLoader name "module_settings"), one record per setting:
 *   {"settings": [{"id": 1, "moduleName": "nieuws", "name": "intro", "caption": "Introtekst", "paramType": "TEKST",
 *                  "value": "Welkom", "postCaption": "", "sortorder": 10}]}
 * Migration 9.27.0 (Cma\Services\ModuleSettingsMigrator) takes over the rows of the old module-parameters tables once. A missing or unreadable file gives the defaults, never an error page.
 *
 * Values are cached per module for the request; a save through ConfigLoader::save('module_settings') clears the cache (clearCache()).
 */
class ModuleParameters
{
    /** The ConfigLoader name of the file (data/module_settings.json). */
    public const CONFIG = 'module_settings';

    /** @var array<string,array<string,string>> */
    private static array $perModule = [];

    public static function get(string $module, string $name, string $default = ''): string
    {
        $all = self::all($module);
        foreach ($all as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                return $value;
            }
        }
        return $default;
    }

    /**
     * Every setting of a module: name => value (as stored: use (int)/(float) for NUMMER; the HTML of an HTML setting is stored as-is), in
     * the order of the screen (sortorder, then caption). A name that occurs twice takes the last value, as the old table query did.
     *
     * @return array<string,string>
     */
    public static function all(string $module): array
    {
        $key = strtolower($module);
        if (isset(self::$perModule[$key])) {
            return self::$perModule[$key];
        }
        $values = [];
        try {
            if (ConfigLoader::exists(self::CONFIG)) {
                $items = ConfigLoader::load(self::CONFIG)['settings'] ?? [];
                $mine = array_values(array_filter(
                    is_array($items) ? $items : [],
                    static fn($i) => is_array($i) && strcasecmp(trim((string) ($i['moduleName'] ?? '')), trim($module)) === 0
                ));
                usort($mine, static fn($a, $b) => [(int) ($a['sortorder'] ?? 10), (string) ($a['caption'] ?? '')]
                    <=> [(int) ($b['sortorder'] ?? 10), (string) ($b['caption'] ?? '')]);
                $byLower = [];
                foreach ($mine as $item) {
                    $name = (string) ($item['name'] ?? '');
                    if (isset($byLower[strtolower($name)])) {
                        unset($values[$byLower[strtolower($name)]]);   // the same name in another case: the last one wins
                    }
                    $byLower[strtolower($name)] = $name;
                    $values[$name] = (string) ($item['value'] ?? '');
                }
            }
        } catch (\Throwable $e) {
            // a missing or broken file gives defaults, never an error page
        }
        self::$perModule[$key] = $values;
        return $values;
    }

    public static function clearCache(): void
    {
        self::$perModule = [];
    }
}
