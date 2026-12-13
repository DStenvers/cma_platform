<?php

declare(strict_types=1);

namespace App\Library;

/**
 * Session Helper Class
 *
 * Provides safe session management with automatic initialization
 * and type-safe access methods. Maps VBScript Session object.
 *
 * Features:
 * - Auto-start sessions when needed
 * - Safe access with default values (no "Undefined index" warnings)
 * - Type-safe getters (int, bool, string, float)
 * - Session lifecycle management
 *
 * Schrijven werkt ook als de sessie alleen-lezen is gestart (read_and_close, zie Bootstrap::init() optie
 * 'session_alleen_lezen'): set(), remove(), clear(), flash(), getFlash(), destroy() en regenerate() openen de sessie dan even,
 * doen hun wijziging en sluiten hem weer. Zo houdt een verzoek het slot op het sessiebestand niet vast en wachten andere
 * verzoeken van dezelfde browser niet. Een rechtstreekse toewijzing aan $_SESSION blijft in die stand alleen binnen het verzoek.
 *
 * Usage:
 *   Session::set('user_id', 123);
 *   $userId = Session::int('user_id', 0);
 *   Session::remove('user_id');
 *   Session::destroy();
 */
class Session
{
    /**
     * @var bool Whether session has been started
     */
    private static $started = false;

    /**
     * Initialize/start session if not already started
     *
     * @return bool True on success
     */
    private static function init(): bool
    {
        if (self::$started) {
            return true;
        }

        // Check if session already started by other code
        if (session_status() === PHP_SESSION_ACTIVE) {
            self::$started = true;
            return true;
        }

        // The session cookie (name, path, samesite) is configured by
        // Bootstrap::initSession(), which has normally started the session
        // before any call lands here. This branch only runs standalone.

        // Start session - use read_and_close to avoid holding the session file lock
        // for the entire request duration, which blocks other requests from the same browser.
        if (@session_start(['read_and_close' => true])) {
            self::$started = true;
            return true;
        }

        return false;
    }

    /**
     * Get session value
     *
     * @param string $key Session key
     * @param mixed $default Default value if not found
     * @return mixed
     */
    public static function get(string $key, $default = null)
    {
        self::init();

        return $_SESSION[$key] ?? $default;
    }

    /**
     * Set session value
     *
     * @param string $key Session key
     * @param mixed $value Value to store
     * @return bool True on success
     */
    public static function set(string $key, $value): bool
    {
        return self::schrijf(static function () use ($key, $value): bool {
            $_SESSION[$key] = $value;
            return true;
        });
    }

    /**
     * Check if session key exists
     *
     * @param string $key Session key
     * @return bool
     */
    public static function has(string $key): bool
    {
        self::init();

        // array_key_exists (not isset) so a key explicitly stored as null still
        // reports present — isset() would wrongly say a null-valued key is absent.
        return array_key_exists($key, $_SESSION);
    }

    /**
     * Remove session value
     *
     * @param string $key Session key
     * @return bool True if key existed
     */
    public static function remove(string $key): bool
    {
        self::init();

        // array_key_exists (not isset) so a key explicitly stored as null can
        // still be removed — isset() would skip it, matching has()'s contract.
        if (!array_key_exists($key, $_SESSION ?? [])) {
            return false;
        }

        return self::schrijf(static function () use ($key): bool {
            unset($_SESSION[$key]);
            return true;
        });
    }

    /**
     * Get all session data
     *
     * @return array
     */
    public static function all(): array
    {
        self::init();

        return $_SESSION ?? [];
    }

    /**
     * Clear all session data (but keep session alive)
     *
     * @return bool
     */
    public static function clear(): bool
    {
        return self::schrijf(static function (): bool {
            $_SESSION = [];
            return true;
        });
    }

    /**
     * Destroy session completely
     *
     * @return bool
     */
    public static function destroy(): bool
    {
        return self::schrijf(static function (): bool {
            return self::vernietig();
        });
    }

    /** destroy() op een open sessie. */
    private static function vernietig(): bool
    {
        $_SESSION = [];

        // Delete session cookie
        if (ini_get('session.use_cookies') && !headers_sent()) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }

        // Destroy session (alleen een open sessie; op de opdrachtregel zonder sessie is er niets te vernietigen)
        return session_status() === PHP_SESSION_ACTIVE ? session_destroy() : true;
    }

    /**
     * Regenerate session ID (security best practice)
     *
     * @param bool $deleteOldSession Delete old session data
     * @return bool
     */
    public static function regenerate(bool $deleteOldSession = true): bool
    {
        return self::schrijf(static function () use ($deleteOldSession): bool {
            return session_status() === PHP_SESSION_ACTIVE ? session_regenerate_id($deleteOldSession) : false;
        });
    }

    /**
     * Get session ID
     *
     * @return string
     */
    public static function id(): string
    {
        self::init();

        return session_id();
    }

    /**
     * Get integer value from session
     *
     * @param string $key Session key
     * @param int $default Default value
     * @return int
     */
    public static function int(string $key, int $default = 0): int
    {
        $value = self::get($key, $default);

        return (int)$value;
    }

    /**
     * Get boolean value from session
     *
     * @param string $key Session key
     * @param bool $default Default value
     * @return bool
     */
    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key, $default);

        if (is_bool($value)) {
            return $value;
        }

        // Handle string boolean representations
        if (is_string($value)) {
            $value = strtolower($value);
            return in_array($value, ['1', 'true', 'yes', 'on'], true);
        }

        return (bool)$value;
    }

    /**
     * Get string value from session
     *
     * @param string $key Session key
     * @param string $default Default value
     * @return string
     */
    public static function string(string $key, string $default = ''): string
    {
        $value = self::get($key, $default);

        return (string)$value;
    }

    /**
     * Get float value from session
     *
     * @param string $key Session key
     * @param float $default Default value
     * @return float
     */
    public static function float(string $key, float $default = 0.0): float
    {
        $value = self::get($key, $default);

        return (float)$value;
    }

    /**
     * Flash message - set value for next request only
     *
     * @param string $key Flash key
     * @param mixed $value Value to flash
     * @return bool
     */
    public static function flash(string $key, $value): bool
    {
        return self::schrijf(static function () use ($key, $value): bool {
            if (!isset($_SESSION['__flash'])) {
                $_SESSION['__flash'] = [];
            }
            $_SESSION['__flash'][$key] = $value;
            return true;
        });
    }

    /**
     * Get flash message (available only once)
     *
     * @param string $key Flash key
     * @param mixed $default Default value
     * @return mixed
     */
    public static function getFlash(string $key, $default = null)
    {
        self::init();

        if (!isset($_SESSION['__flash'][$key])) {
            return $default;
        }
        $value = $_SESSION['__flash'][$key];
        self::schrijf(static function () use ($key): bool {
            unset($_SESSION['__flash'][$key]);
            return true;
        });
        return $value;
    }

    /**
     * Voer een wijziging aan de sessie uit zodat hij bewaard wordt, ook als de sessie alleen-lezen is gestart.
     *
     * Open sessie: gewoon uitvoeren. Dicht maar met een id (read_and_close, of eerder gesloten): even openen (dat leest ook wat
     * een ander verzoek intussen bewaarde), uitvoeren en weer sluiten. Is er al uitvoer verstuurd, dan weigert PHP de sessie
     * te openen (ook zonder cookie): dan een fout met de plek van die uitvoer, want de wijziging zou anders stil verloren gaan.
     * Geen sessie-id (de opdrachtregel zonder sessie): alleen in $_SESSION van dit proces.
     *
     * @param callable $wijzig function(): bool
     */
    private static function schrijf(callable $wijzig): bool
    {
        self::init();
        if (session_status() === PHP_SESSION_ACTIVE || session_id() === '') {
            if (!isset($_SESSION)) {
                $_SESSION = [];
            }
            return (bool) $wijzig();
        }
        if (headers_sent($bestand, $regel)) {
            throw new \RuntimeException("De sessie kan niet meer worden bijgewerkt: er is al uitvoer verstuurd (vanaf $bestand:$regel). "
                . 'Bewaar in de sessie vóór de eerste uitvoer.');
        }
        if (!session_start(['cache_limiter' => ''])) {
            throw new \RuntimeException('De sessie kon niet worden geopend om iets te bewaren.');
        }
        try {
            return (bool) $wijzig();
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
        }
    }

    /**
     * Check if session is started
     *
     * @return bool
     */
    public static function isStarted(): bool
    {
        return self::$started || session_status() === PHP_SESSION_ACTIVE;
    }
}
