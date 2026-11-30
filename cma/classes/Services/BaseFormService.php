<?php

declare(strict_types=1);

namespace Cma\Services;

use App\Library\Application;
use App\Library\Arr;
use App\Library\Cache;
use App\Library\Cookie;
use App\Library\Database;
use App\Library\Server;
use Cma\CmaRepository;
use Cma\Context;
use Cma\FormDefinition;
use Cma\SecurityHelper;

/**
 * Base class for CMA Form Services
 *
 * Provides common functionality for form data operations:
 * - Form definition loading
 * - Database connection management
 * - Security checks
 * - Caching (both request-level and persistent cross-request)
 */
abstract class BaseFormService
{
    /**
     * Cache group name for form definitions
     */
    public const CACHE_GROUP_FORMDEFS = 'formdefs';

    /**
     * Cache TTL for form definitions (1 hour)
     */
    protected const FORMDEF_CACHE_TTL = 3600;

    public function __construct(protected Context $context)
    {
    }

    /**
     * The one instance of this service for the request: `ListService::forSite()->getListData(...)`. The services of one context share their state
     * (form definitions, access levels) through Context::memo().
     */
    public static function forSite(?Context $context = null): static
    {
        return ($context ?? Context::current())->service(static::class);
    }

    /** Request-level cache of form definitions (formId => arrRep), shared by all services of the context. */
    protected function formDefs(): \ArrayObject
    {
        return $this->context->memo('formDefCache');
    }

    /** Request-level cache of access levels ("formId_userId" => level), shared by all services of the context. */
    protected function accessLevels(): \ArrayObject
    {
        return $this->context->memo('accessLevelCache');
    }

    /**
     * Get form definition array
     *
     * Uses a two-level cache strategy:
     * 1. Request-level memory cache (fastest, no serialization)
     * 2. Persistent cache with cross-instance invalidation support
     *
     * @param int $formId Form ID
     * @return array|\ArrayAccess|null Form definition or null if not found
     */
    protected function getFormDef(int $formId): array|\ArrayAccess|null
    {
        // Level 1: Request-level memory cache (fastest)
        $defs = $this->formDefs();
        if (isset($defs[$formId])) {
            return $defs[$formId];
        }

        // Level 2: Persistent cache with invalidation support
        $cacheKey = 'formdef_' . $formId;
        $cached = Cache::getWithInvalidation($cacheKey, self::CACHE_GROUP_FORMDEFS);
        if ($cached !== null) {
            // Store in memory cache for subsequent calls in this request
            $defs[$formId] = $cached;
            return $cached;
        }

        // Cache miss: Load from database
        $arrRep = \GetFormDef($formId);
        if (!Arr::isArray($arrRep) && !($arrRep instanceof \ArrayAccess)) {
            return null;
        }

        // Store in persistent cache with invalidation support
        // Note: ColumnMajorArray implements ArrayAccess but serializes properly
        Cache::setWithInvalidation($cacheKey, $arrRep, self::CACHE_GROUP_FORMDEFS, self::FORMDEF_CACHE_TTL);

        // Store in memory cache
        $defs[$formId] = $arrRep;
        return $arrRep;
    }

    /**
     * Clear all form definition caches
     *
     * Call this to invalidate all cached form definitions across all PHP instances.
     */
    public static function clearAllFormDefCache(): void
    {
        // Clear memory cache
        Context::current()->memo('formDefCache')->exchangeArray([]);

        // Invalidate the entire formdefs group across all instances
        Cache::invalidateGroup(self::CACHE_GROUP_FORMDEFS);
    }

    /**
     * Get database connection for a form
     *
     * @param int $formId Form ID
     * @return mixed Database connection
     */
    protected function getConnection(int $formId)
    {
        $arrRep = $this->getFormDef($formId);
        if (!$arrRep) {
            return null;
        }

        $databaseId = $arrRep[\Q_FKDATABASE][0] ?? '';
        return CmaRepository::openConnectionById($databaseId);
    }

    /**
     * Get the current user ID
     *
     * @return int User ID or 0 if not logged in
     */
    protected function getUserId(): int
    {
        return (int) $this->context->userId();
    }

    /**
     * Check if current user has access to form (with request-level caching)
     *
     * @param int $formId Form ID
     * @return int Access level (ACCESS_NONE, ACCESS_READ, etc.)
     */
    protected function getAccessLevel(int $formId): int
    {
        $userId = $this->getUserId();
        $cacheKey = "{$formId}_{$userId}";

        // Check request-level cache first
        $levels = $this->accessLevels();
        if (isset($levels[$cacheKey])) {
            return $levels[$cacheKey];
        }

        // Query and cache
        $accessLevel = SecurityHelper::checkFormRights($userId, $formId);
        $levels[$cacheKey] = $accessLevel;

        return $accessLevel;
    }

    /**
     * Check if user can read records
     *
     * @param int $formId Form ID
     * @return bool
     */
    protected function canRead(int $formId): bool
    {
        return $this->getAccessLevel($formId) >= SecurityHelper::ACCESS_READ;
    }

    /**
     * Check if user can write/modify records
     *
     * @param int $formId Form ID
     * @return bool
     */
    protected function canWrite(int $formId): bool
    {
        return $this->getAccessLevel($formId) >= SecurityHelper::ACCESS_FULL;
    }

    /**
     * Build error response
     *
     * @param string $message Error message
     * @return array
     */
    protected function error(string $message): array
    {
        return ['success' => false, 'error' => $message];
    }

    /**
     * Build success response
     *
     * @param array $data Additional data to include
     * @return array
     */
    protected function success(array $data = []): array
    {
        return array_merge(['success' => true], $data);
    }

    /**
     * Escape value for HTML output
     *
     * @param mixed $value Value to escape
     * @return string
     */
    protected function escape($value): string
    {
        return Server::htmlEncode((string) $value);
    }

    /**
     * Check form access and return error if no access
     *
     * Consolidates the common pattern:
     *   $userId = (int)SecurityHelper::getCurrentUserId();
     *   $rights = SecurityHelper::checkFormRights($userId, $formId);
     *   if ($rights == SecurityHelper::ACCESS_NONE) {
     *       return $this->error('Geen toegang tot dit formulier');
     *   }
     *
     * @param int $formId Form ID
     * @param int $requiredLevel Minimum access level required (default: ACCESS_READ)
     * @param string|null $errorMessage Custom error message (default: 'Geen toegang tot dit formulier')
     * @return array|null Error array if access denied, null if access granted
     */
    protected function checkFormAccess(int $formId, int $requiredLevel = SecurityHelper::ACCESS_READ, ?string $errorMessage = null): ?array
    {
        $accessLevel = $this->getAccessLevel($formId);

        if ($accessLevel < $requiredLevel) {
            return $this->error($errorMessage ?? 'Geen toegang tot dit formulier');
        }

        return null; // Access granted
    }

    /**
     * Load and validate form definition
     *
     * Consolidates the common pattern:
     *   $arrRep = \GetFormDef($formId);
     *   $formDef = FormDefinition::fromArray($arrRep);
     *   if (!$formDef->isValid()) {
     *       return $this->error('Formulier niet gevonden');
     *   }
     *
     * @param int $formId Form ID
     * @param string|null $errorMessage Custom error message (default: 'Formulier niet gevonden')
     * @return array ['formDef' => FormDefinition, 'arrRep' => array] on success, or error array on failure
     */
    protected function loadAndValidateForm(int $formId, ?string $errorMessage = null): array
    {
        $arrRep = $this->getFormDef($formId);

        if (!$arrRep) {
            return $this->error($errorMessage ?? 'Formulier niet gevonden');
        }

        $formDef = FormDefinition::fromArray($arrRep);

        if (!$formDef->isValid()) {
            return $this->error($errorMessage ?? 'Formulier niet gevonden');
        }

        return [
            'formDef' => $formDef,
            'arrRep' => $arrRep
        ];
    }

    /**
     * Check access and load form in one call
     *
     * Combines checkFormAccess() and loadAndValidateForm() for the most common pattern.
     *
     * @param int $formId Form ID
     * @param int $requiredLevel Minimum access level required (default: ACCESS_READ)
     * @return array ['formDef' => FormDefinition, 'arrRep' => array, 'accessLevel' => int] on success, or error array on failure
     */
    protected function requireForm(int $formId, int $requiredLevel = SecurityHelper::ACCESS_READ): array
    {
        // Check access first
        $accessError = $this->checkFormAccess($formId, $requiredLevel);
        if ($accessError !== null) {
            return $accessError;
        }

        // Load and validate form
        $result = $this->loadAndValidateForm($formId);
        if (isset($result['error'])) {
            return $result;
        }

        // Add access level to result for convenience
        $result['accessLevel'] = $this->getAccessLevel($formId);

        return $result;
    }

}
