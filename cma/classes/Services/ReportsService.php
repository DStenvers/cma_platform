<?php

declare(strict_types=1);

namespace Cma\Services;

/**
 * Service for loading report definitions from JSON configuration
 */
final class ReportsService
{
    private ?array $reports = null;

    /** @var self|null the instance of this site: one per request, so the JSON file is read once (see forSite()) */
    private static ?self $site = null;

    /** @param string|null $configPath the reports JSON file; null = the site's data/cma_reports.json (or the legacy data/reports.json) */
    public function __construct(private ?string $configPath = null)
    {
    }

    /** The reports of this site. The one place where the production wiring is made; one instance per request. */
    public static function forSite(): self
    {
        return self::$site ??= new self();
    }

    /**
     * Resolve the reports config path: prefer the renamed data/cma_reports.json, fall
     * back to the legacy data/reports.json, and default to the new name when neither
     * exists yet (so a fresh save writes cma_reports.json).
     */
    private function configPath(): string
    {
        if ($this->configPath !== null) {
            return $this->configPath;
        }
        $new = __DIR__ . '/../../../data/cma_reports.json';
        $old = __DIR__ . '/../../../data/reports.json';
        if (file_exists($new)) {
            return $new;
        }
        if (file_exists($old)) {
            return $old;
        }
        return $new;
    }

    /**
     * Get all reports from JSON config
     *
     * @param bool $visibleOnly Only return visible reports
     * @return array
     */
    public function getAll(bool $visibleOnly = true): array
    {
        $this->loadReports();

        if (!$visibleOnly) {
            return $this->reports;
        }

        return array_filter($this->reports, fn($r) => $r['visible'] ?? true);
    }

    /**
     * Get a report by ID
     *
     * @param int $id Report ID
     * @return array|null
     */
    public function getById(int $id): ?array
    {
        $this->loadReports();

        foreach ($this->reports as $report) {
            if ((int)$report['id'] === $id) {
                return $report;
            }
        }

        return null;
    }

    /**
     * Get reports grouped by module
     *
     * @param bool $visibleOnly Only return visible reports
     * @return array Grouped by module name
     */
    public function getGroupedByModule(bool $visibleOnly = true): array
    {
        $reports = $this->getAll($visibleOnly);
        $grouped = [];

        foreach ($reports as $report) {
            $module = $report['module'] ?? 'Overig';
            if (!isset($grouped[$module])) {
                $grouped[$module] = [];
            }
            $grouped[$module][] = $report;
        }

        // Sort modules alphabetically
        ksort($grouped);

        return $grouped;
    }

    /**
     * Get sub-reports for a parent report
     *
     * @param int $parentReportId Parent report ID
     * @return array
     */
    public function getSubReports(int $parentReportId): array
    {
        $this->loadReports();

        return array_filter($this->reports, function($r) use ($parentReportId) {
            return (int)($r['parentReportId'] ?? 0) === $parentReportId;
        });
    }

    /**
     * Get database ID for a report
     *
     * @param int $reportId Report ID
     * @return int|null
     */
    public function getDatabaseId(int $reportId): ?int
    {
        $report = $this->getById($reportId);
        if ($report === null) {
            return null;
        }
        return $report['databaseId'] ?? 6; // Default to database 6 (main)
    }

    /**
     * Update a report by ID in the JSON config file
     *
     * @param int $id Report ID
     * @param array $updates Fields to update (merged with existing)
     * @return bool True on success
     */
    public function updateById(int $id, array $updates): bool
    {
        $configPath = $this->configPath();
        if (!file_exists($configPath)) {
            return false;
        }

        $content = file_get_contents($configPath);
        if ($content === false) {
            return false;
        }

        $data = json_decode($content, true);
        if ($data === null || !isset($data['reports'])) {
            return false;
        }

        $found = false;
        foreach ($data['reports'] as &$report) {
            if ((int)$report['id'] === $id) {
                foreach ($updates as $key => $value) {
                    $report[$key] = $value;
                }
                $found = true;
                break;
            }
        }
        unset($report);

        if (!$found) {
            return false;
        }

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return false;
        }

        $result = file_put_contents($configPath, $json);
        if ($result === false) {
            return false;
        }

        // Clear cache so changes take effect immediately
        $this->clearCache();
        return true;
    }

    /**
     * Get the raw JSON content of the reports config file
     *
     * @return string|false
     */
    public function getRawJson()
    {
        if (!file_exists($this->configPath())) {
            return false;
        }
        return file_get_contents($this->configPath());
    }

    /**
     * Clear cached reports (for testing or after config changes)
     */
    public function clearCache(): void
    {
        $this->reports = null;
    }

    /**
     * Load reports from JSON file
     */
    private function loadReports(): void
    {
        if ($this->reports !== null) {
            return;
        }

        $this->reports = [];

        if (!file_exists($this->configPath())) {
            return;
        }

        $content = file_get_contents($this->configPath());
        if ($content === false) {
            return;
        }

        $data = json_decode($content, true);
        if ($data === null || !isset($data['reports'])) {
            return;
        }

        $this->reports = $data['reports'];
    }
}
