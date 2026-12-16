<?php

declare(strict_types=1);

namespace App\Library;

/**
 * The one size rule for every upload sink (LibUpload, the image wizard, the
 * crop handler, the file browser): UPLOAD_MAX_MB from the settings, never
 * above what php.ini allows (upload_max_filesize and post_max_size). A file
 * that exceeds it is refused with a message that names the limit.
 */
final class Upload
{
    /** Effective limit in bytes: the setting when it is set and lower than php.ini, else php.ini. */
    public static function maxBytes(): int
    {
        $ini = min(self::iniBytes((string) ini_get('upload_max_filesize')), self::iniBytes((string) ini_get('post_max_size')));
        $setting = (int) Settings::get('upload_max_mb') * 1024 * 1024;
        if ($setting > 0 && ($ini <= 0 || $setting < $ini)) {
            return $setting;
        }
        return $ini > 0 ? $ini : PHP_INT_MAX;
    }

    /** Extensions that are never accepted: code a web server would run, and executables. */
    public const BLOCKED_EXTENSIONS = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar', 'asp', 'aspx', 'asa', 'asax', 'ashx',
        'asmx', 'cer', 'cdx', 'config', 'cgi', 'pl', 'py', 'jsp', 'jspx', 'sh', 'inc', 'htaccess', 'htpasswd', 'exe', 'dll', 'bat', 'cmd', 'com', 'scr',
        'msi', 'vbs', 'vbe', 'wsf', 'ps1'];

    /**
     * The message for a file name that may not be stored, or null when it is fine.
     *
     * Never accepted: the extensions in BLOCKED_EXTENSIONS (also hidden behind a trailing dot or space, a ";" as in "x.asp;.jpg", or a stream
     * suffix "::$DATA"), and a name without a base name. When the setting upload_allowed_extensions is filled, the extension must be in that list
     * as well; empty means only the blocked list applies.
     */
    public static function extensionError(string $filename): ?string
    {
        $name = trim(str_replace('\\', '/', $filename));
        $name = basename($name);
        $name = preg_replace('/::\$\w+$/', '', $name) ?? $name;
        if ($name === '' || $name === '.' || $name === '..') {
            return 'Ongeldige bestandsnaam.';
        }
        // The extension is what follows the last dot, after trailing dots and spaces are cut off (Windows drops those). On IIS a ";" ends the
        // name as well: "x.asp;.jpg" runs as ASP, so with a ";" every part counts.
        $base = rtrim($name, '. ');
        $segments = preg_split('/[.;]/', $base) ?: [];
        array_shift($segments);   // the base name is not an extension
        $segments = array_map(static fn($p) => strtolower(trim((string) $p)), $segments);
        $checked = strpos($base, ';') !== false ? $segments : [(string) end($segments)];
        foreach ($checked as $part) {
            if ($part !== '' && in_array($part, self::BLOCKED_EXTENSIONS, true)) {
                return 'Bestandstype .' . $part . ' is niet toegestaan.';
            }
        }
        $allowed = array_values(array_filter(array_map('strtolower', array_map('trim', (array) Settings::get('upload_allowed_extensions')))));
        if ($allowed !== []) {
            $ext = strtolower((string) pathinfo(rtrim($name, '. '), PATHINFO_EXTENSION));
            if (!in_array($ext, $allowed, true)) {
                return 'Bestandstype .' . $ext . ' is niet toegestaan (toegestaan: ' . implode(', ', $allowed) . ').';
            }
        }
        return null;
    }

    /**
     * Store an uploaded file (from $_FILES) at $target: copy it and delete the temporary file, instead of move_uploaded_file().
     *
     * On Windows a move keeps the access rights of the temporary folder whenever it stays on the same disk. IUSR may not read
     * that folder, so IIS then answers 401 for the stored file, while a copy is a new file with the rights of its target folder.
     * Only a file PHP itself received through an HTTP upload qualifies (is_uploaded_file), as with move_uploaded_file().
     */
    public static function store(string $tmp, string $target): bool
    {
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return false;
        }
        if (!@copy($tmp, $target)) {
            return false;
        }
        @unlink($tmp);
        return true;
    }

    /** The message for a file that is too large, or null when it fits. */
    public static function sizeError(array $file): ?string
    {
        $size = (int) ($file['size'] ?? 0);
        $max = self::maxBytes();
        if ($size > $max) {
            return 'Bestand te groot (' . self::mb($size) . ' MB, maximaal ' . self::mb($max) . ' MB).';
        }
        return null;
    }

    /** "128M", "2G", "512K" or a plain byte count → bytes. */
    public static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return 0;
        }
        $unit = strtolower(substr($value, -1));
        $number = (float) $value;
        switch ($unit) {
            case 'g': return (int) ($number * 1024 * 1024 * 1024);
            case 'm': return (int) ($number * 1024 * 1024);
            case 'k': return (int) ($number * 1024);
            default:  return (int) $number;
        }
    }

    private static function mb(int $bytes): string
    {
        return rtrim(rtrim(number_format($bytes / 1048576, 1, '.', ''), '0'), '.');
    }
}
