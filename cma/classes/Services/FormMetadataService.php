<?php

declare(strict_types=1);

namespace Cma\Services;

use Cma\JsonFormLoader;

/**
 * Service for loading form metadata from JSON definitions
 * Used for security rights, form lists, etc.
 *
 * Searches both internal (/cma/assets/forms/definitions/) and
 * external (/site/config/forms/) directories.
 */
class FormMetadataService
{
    private static ?array $formsCache = null;

    /** @var string[]|null Testhaak: andere definitiemappen dan de interne en de externe (null = die twee). */
    private static ?array $directoriesOverride = null;

    /**
     * Alleen voor tests: laad de formulierdefinities uit deze mappen (null = de interne en externe map) en wis de cache.
     *
     * @param string[]|null $directories
     */
    public static function useDirectories(?array $directories): void
    {
        self::$directoriesOverride = $directories;
        self::$formsCache = null;
    }

    /**
     * Internal forms directory (inside CMA)
     */
    private const INTERNAL_DEFINITIONS_DIR = __DIR__ . '/../../assets/forms/definitions';

    /**
     * External forms directory (outside CMA)
     */
    private const EXTERNAL_DEFINITIONS_DIR = __DIR__ . '/../../../config/forms';

    /**
     * Get all form metadata from JSON definitions
     *
     * @param bool $visibleOnly Only return visible forms
     * @return array Array of form metadata indexed by form ID
     */
    public static function getAll(bool $visibleOnly = true): array
    {
        self::loadForms();

        if (!$visibleOnly) {
            return self::$formsCache;
        }

        return array_filter(self::$formsCache, fn($f) => $f['visible'] ?? true);
    }

    /**
     * Get form metadata by source form ID
     *
     * @param int $formId Original form ID from database
     * @return array|null
     */
    public static function getById(int $formId): ?array
    {
        self::loadForms();

        return self::$formsCache[$formId] ?? null;
    }

    /**
     * Clear cache
     */
    public static function clearCache(): void
    {
        self::$formsCache = null;
    }

    /**
     * Load all form definitions and extract metadata
     * Searches both internal and external directories
     */
    private static function loadForms(): void
    {
        if (self::$formsCache !== null) {
            return;
        }

        self::$formsCache = [];

        // Search both directories
        $directories = self::$directoriesOverride ?? [self::INTERNAL_DEFINITIONS_DIR, self::EXTERNAL_DEFINITIONS_DIR];

        foreach ($directories as $definitionsDir) {
            if (!is_dir($definitionsDir)) {
                continue;
            }

            $files = glob($definitionsDir . '/*.json');
            foreach ($files as $file) {
                $content = file_get_contents($file);
                if ($content === false) {
                    continue;
                }

                $json = json_decode($content, true);
                if ($json === null) {
                    continue;
                }

                $formId = (int)($json['sourceFormId'] ?? 0);
                if ($formId === 0) {
                    continue;
                }

                // Skip if already loaded (internal takes precedence)
                if (isset(self::$formsCache[$formId])) {
                    continue;
                }

                // Extract metadata (extra button titles per knopnummer/slot)
                $knoppen = \Cma\JsonFormLoader::extraButtonsBySlot($json['extraButtons'] ?? []);
                self::$formsCache[$formId] = [
                    'id' => $formId,
                    'name' => basename($file, '.json'),
                    'title' => $json['title'] ?? '',
                    'visible' => $json['visible'] ?? true,
                    'securityByUser' => $json['securityByUser'] ?? false,
                    'adminOnly' => $json['adminOnly'] ?? false,
                    'extraIconTitle' => $knoppen[1]['title'] ?? null,
                    'extraIcon2Title' => $knoppen[2]['title'] ?? null,
                    'extraIcon3Title' => $knoppen[3]['title'] ?? null,
                    'extraIcon4Title' => $knoppen[4]['title'] ?? null,
                    'extraIcon5Title' => $knoppen[5]['title'] ?? null,
                ];
            }
        }
    }
}
