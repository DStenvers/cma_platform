<?php

declare(strict_types=1);

namespace App\Library;

/**
 * SQL Helper Class
 *
 * Provides SQL data formatting and conversion utilities for preparing values
 * to be inserted into SQL statements. Handles differences between database
 * types (Access, SQL Server, MySQL) for dates, booleans, strings, etc.
 *
 */
class SQL
{
    /**
     * Detect if using SQL Server vs Access/MySQL
     *
     * @param string|null $connectionString Connection string to check, or null to use default
     * @return bool True if SQL Server, false if Access/MySQL
     */
    private static function isSQLServer(?string $connectionString = null): bool
    {
        return Database::isSQLServer($connectionString);
    }

    /**
     * Normalise a (possibly locale-formatted) number string to canonical
     * dot-decimal form for SQL binding / floatval.
     *
     * Rules:
     *  - Both '.' and ',' present: the RIGHTMOST separator is the decimal sign,
     *    the other is a thousands grouping that gets stripped
     *    ("1.234,56" -> "1234.56", "1,234.56" -> "1234.56").
     *  - Only ',' present: it is the decimal sign ("12,5" -> "12.5").
     *  - Only '.' present (or no separator): the '.' is already the decimal sign
     *    and is kept as-is ("12.5" -> "12.5"). Per the CMA convention a lone '.'
     *    is ALWAYS the decimal separator, never a thousands grouping — so a
     *    value typed with a dot (no comma) is interpreted as a decimal number.
     *
     * Non-numeric input is returned trimmed but otherwise unchanged so callers
     * can still validate with is_numeric().
     *
     * @param mixed $value
     * @return string
     */
    public static function normalizeDecimal($value): string
    {
        $s = trim((string)$value);
        if ($s === '') {
            return $s;
        }
        $hasComma = strpos($s, ',') !== false;
        $hasDot   = strpos($s, '.') !== false;

        if ($hasComma && $hasDot) {
            if (strrpos($s, ',') > strrpos($s, '.')) {
                // comma is the decimal sign; dots are thousands groupings
                $s = str_replace(['.', ','], ['', '.'], $s);
            } else {
                // dot is the decimal sign; commas are thousands groupings
                $s = str_replace(',', '', $s);
            }
        } elseif ($hasComma) {
            // lone comma -> decimal sign
            $s = str_replace(',', '.', $s);
        }
        // lone dot / no separator: already canonical
        return $s;
    }

    /**
     * Format a number for SQL insertion
     * Converts empty values to NULL, handles decimal separators
     *
     * @param mixed $value The value to format
     * @return string Formatted SQL value (e.g., "123.45" or "null")
     */
    public static function postNumber($value): string
    {
        $strRetval = trim($value . '');
        if ($strRetval == '' || is_null($strRetval)) {
            return 'null';
        }
        $normalized = self::normalizeDecimal($strRetval);
        // Injection guard: this value is inlined UNQUOTED into SQL, so it must be
        // a genuine numeric literal. A non-numeric value (e.g. an injection
        // attempt like "1 OR 1=1", or stray text) collapses to 0 rather than
        // being emitted raw. Callers wanting NULL for invalid input pass '' above.
        if (!is_numeric($normalized)) {
            return '0';
        }
        return $normalized;
    }

    /**
     * Format a string for SQL insertion
     * Handles NULL values, escapes quotes based on database type
     *
     * @param mixed $value The string value to format
     * @param string|null $connectionString Connection string to determine database type
     * @return string Formatted SQL string (e.g., "'value'" or "null")
     */
    public static function postString($value, ?string $connectionString = null): string
    {
        $isSQLServer = self::isSQLServer($connectionString);
        $strRetval = trim($value . '');

        // Strip C0 control characters (tab, CR and LF excepted). A NUL is the
        // dangerous one: it ends the C string that the ODBC driver hands to the
        // database, so everything after it is dropped and the literal is left
        // unterminated — the whole statement then fails with a syntax error that
        // points at the text where the NUL sits. The others are equally meaningless
        // in a text column. Text pasted from Word or a PDF carries them now and then.
        $strRetval = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $strRetval);

        if ($strRetval != '') {
            if ($isSQLServer) {
                // SQL Server: Replace ' with '+char(39)+'
                $strRetval = str_ireplace("'", "'+char(39)+'", $strRetval);
            } else {
                // Access/MySQL: Replace ' with ' & chr(39) & '
                $strRetval = str_ireplace("'", "' & chr(39) & '", $strRetval);
            }
        }

        return $strRetval == '' ? 'null' : "'" . $strRetval . "'";
    }

    /**
     * Format a boolean for SQL insertion
     * SQL Server: 1/0, Access: True/False
     *
     * @param mixed $value The boolean value to format
     * @param string|null $connectionString Connection string to determine database type
     * @return string Formatted SQL boolean ("1"/"0" or "True"/"False")
     */
    public static function postBoolean($value, ?string $connectionString = null): string
    {
        $isSQLServer = self::isSQLServer($connectionString);

        // Check if it's a boolean type (VBScript type 11)
        if (is_bool($value)) {
            $bTmp = $value;
        } else {
            // Treat "0", "false", "no", "n" as falsy (not just empty string)
            $bTmp = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? ($value !== '' && $value !== null);
        }

        if ($isSQLServer) {
            return $bTmp ? '1' : '0';
        } else {
            return $bTmp ? 'True' : 'False';
        }
    }

    /**
     * Format a GUID for SQL insertion
     * SQL Server: strips braces and quotes. Access: plain quoted string.
     *
     * @param string $guid The GUID value to format
     * @param string|null $connectionString Connection string to determine database type
     * @return string Formatted SQL GUID
     */
    public static function postGuid(string $guid, ?string $connectionString = null): string
    {
        // Strip any existing braces
        $sTemp = str_replace('}', '', str_replace('{', '', $guid));
        // De waarde komt vaak uit een cookie of de querystring: een aanhalingsteken mag de tekst niet kunnen afsluiten.
        $sTemp = str_replace(["\0", "'"], ['', "''"], $sTemp);
        return "'" . $sTemp . "'";
    }

    /**
     * Build a GUID comparison clause for WHERE conditions.
     *
     * Access Replication ID (GUID) columns cannot be compared with = through ODBC.
     * The = operator fails silently (returns no rows). LIKE forces text comparison
     * and works correctly. SQL Server handles = normally.
     *
     * The value often comes from a link that works without a login. Anything that is not a complete GUID gives a
     * condition that is never true ("1=0"): it cannot change the SQL, and an empty or partial value does not match
     * other rows through the LIKE.
     *
     * Usage: $sql .= ' WHERE ' . SQL::guidEquals('Guid', $userGuid);
     *
     * @param string $column The column name
     * @param string $guid The GUID value to compare
     * @param string|null $connectionString Connection string to determine database type
     * @return string Complete comparison clause, e.g. "Guid LIKE '%...%'" or "Guid = '...'"; "1=0" for an invalid GUID
     */
    public static function guidEquals(string $column, string $guid, ?string $connectionString = null): string
    {
        $cleanGuid = trim(str_replace(['{', '}'], '', $guid));
        if (!preg_match('/\A[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $cleanGuid)) {
            return '1=0';
        }

        // Only Access needs the LIKE: it is a workaround for the Jet/ACE ODBC driver,
        // and everywhere else it costs a full table scan for a comparison '=' handles.
        if (self::dialect($connectionString) === self::DIALECT_ACCESS) {
            return $column . " LIKE '%" . $cleanGuid . "%'";
        }
        return $column . " = '" . $cleanGuid . "'";
    }

    /**
     * Access ODBC fix: `<col>guid = '<guid>'` becomes `LIKE` (see SqlTranslator::guidEqualsToLike()).
     */
    public static function guidEqualsToLike(string $sql): string
    {
        return SqlTranslator::guidEqualsToLike($sql);
    }

    /**
     * Strip self-referential column aliases (`Field AS FIELD`) that Access rejects (see SqlTranslator::stripSelfAlias()).
     */
    public static function stripSelfAlias(string $sql): string
    {
        return SqlTranslator::stripSelfAlias($sql);
    }

    /**
     * Format a date from day/month/year components
     *
     * @param mixed $dayValue Day component
     * @param mixed $monthValue Month component
     * @param mixed $yearValue Year component
     * @param string|null $connectionString Connection string to determine database type
     * @return string Formatted SQL date or "NULL"
     */
    public static function postDate($dayValue, $monthValue, $yearValue, ?string $connectionString = null): string
    {
        $isSQLServer = self::isSQLServer($connectionString);

        // Note: Original code has unreachable logic after return 'NULL'
        // Keeping this behavior for compatibility
        if ($dayValue == '' || $monthValue == '' || $yearValue == '') {
            return 'NULL';
        }

        $strTmp = $monthValue . '/' . $dayValue . '/' . $yearValue;
        if (strtotime($strTmp) !== false) {
            if ($isSQLServer) {
                return "CAST('" . str_ireplace('/', '-', $strTmp) . "' AS DATE)";
            } else {
                return '#' . $strTmp . '#';
            }
        }

        return 'NULL';
    }

    /**
     * Format a date value (date only, no time)
     *
     * @param mixed $dateValue The date value to format
     * @param string|null $connectionString Connection string to determine database type
     * @return string Formatted SQL date or "NULL"
     */
    public static function postDateOnly($dateValue, ?string $connectionString = null): string
    {
        $isSQLServer = self::isSQLServer($connectionString);

        // strtotime() alone accepts what is merely parseable, not what is a real date:
        // it happily reads a year 0001 or a value that only looks like a date. Let
        // Date::normalize() decide first, so an unusable value becomes NULL here rather
        // than a nonsense literal in the query.
        if (Date::normalize($dateValue) === null) {
            return 'NULL';
        }

        if (!is_null($dateValue) && strtotime((string) $dateValue) !== false) {
            if ($isSQLServer) {
                $strTmp = date('Y', strtotime((string) $dateValue)) . '/' .
                          date('n', strtotime((string) $dateValue)) . '/' .
                          date('j', strtotime((string) $dateValue));
                return "CAST('" . str_ireplace('/', '-', $strTmp) . "' AS DATE)";
            } else {
                $strTmp = date('n', strtotime((string) $dateValue)) . '/' .
                          date('j', strtotime((string) $dateValue)) . '/' .
                          date('Y', strtotime((string) $dateValue));
                $strTmp .= ' ' . date('G', strtotime((string) $dateValue)) . ':' .
                           intval(date('i', strtotime((string) $dateValue)));
                return '#' . $strTmp . '#';
            }
        }

        return 'NULL';
    }

    /**
     * Format a datetime value (date and time)
     *
     * @param mixed $dateValue The datetime value to format
     * @param string|null $connectionString Connection string to determine database type
     * @return string Formatted SQL datetime or "NULL"
     */
    public static function postDateTime($dateValue, ?string $connectionString = null): string
    {
        // Same gate as postDateOnly(): parseable is not the same as real. The time part
        // is kept as-is — normalize() only rules on the date.
        if (Date::normalize($dateValue) === null) {
            return 'NULL';
        }

        $ts = is_null($dateValue) ? false : strtotime((string) $dateValue);
        if ($ts !== false) {
            // ISO 8601 with seconds — unambiguous (no US m/d guesswork) and
            // never truncates to the minute. JET accepts #YYYY-MM-DD HH:MM:SS#
            // and SQL Server casts the same literal cleanly.
            $iso = date('Y-m-d H:i:s', $ts);
            return self::isSQLServer($connectionString)
                ? "CAST('" . $iso . "' AS DATETIME)"
                : '#' . $iso . '#';
        }

        return 'NULL';
    }

    /**
     * Parse a date string and format for SQL
     * Accepts DD-MM-YYYY / DD/MM/YYYY and YYYY-MM-DD.
     *
     * The ISO form is not a convenience: <lib-datepicker> submits its value as
     * YYYY-MM-DD (that is the component's documented value format), while every
     * converted page hands whatever it posted straight to this method. Parsed as
     * day-first, "2026-04-01" became day 2026 / year 01, postDate() could not make a
     * date of that and returned NULL — so the query read `datestamp >= NULL`, which
     * matches nothing. A report would then show zero rows without a single error.
     *
     * Date::normalize() decides what a date is: which written form, whether it exists at
     * all (31-02 does not) and whether the year is plausible. Anything it refuses becomes
     * the literal NULL here — the same outcome as before for garbage input, but now the
     * refusal is deliberate instead of an accident of string splitting.
     *
     * @param string $dateStr The date string to parse
     * @param string|null $connectionString Connection string to determine database type
     * @return string Formatted SQL date or "NULL"
     */
    public static function postDateStr(string $dateStr, ?string $connectionString = null): string
    {
        $iso = Date::normalize($dateStr);
        if ($iso === null) {
            return 'NULL';
        }

        [$year, $month, $day] = explode('-', $iso);

        return self::postDate($day, $month, $year, $connectionString);
    }

    /**
     * Parse a time string and format for SQL
     * Expects format: HH:MM, H:MM or HH/MM
     *
     * @param string $timeStr The time string to parse
     * @return string Formatted SQL time (Access format: #HH:MM#) or "NULL"
     */
    public static function postTimeStr(string $timeStr): string
    {
        if ($timeStr == '') {
            return 'NULL';
        }

        $timeStr = trim(str_replace('/', ':', $timeStr));

        // H:MM, H:M, HH:MM (also with seconds): a one-digit hour used to become '#9::0#' (the old code cut fixed positions), a syntax error in Access.
        if (preg_match('/^(\d{1,2}):(\d{1,2})(?::\d{1,2})?$/', $timeStr, $m)) {
            return '#' . str_pad($m[1], 2, '0', STR_PAD_LEFT) . ':' . str_pad($m[2], 2, '0', STR_PAD_LEFT) . '#';
        }

        // Extract hours and minutes
        if (strlen($timeStr) >= 4) {
            $hours = substr($timeStr, 0, 2);
            $minutes = substr($timeStr, 3, 2);
            return '#' . $hours . ':' . $minutes . '#';
        }

        return 'NULL';
    }

    /**
     * Convert SQL date format (MMDDYYYY) to real date
     *
     * @param string $sqlDate SQL date string in MMDDYYYY format
     * @return string Formatted date string (Y-m-d H:i:s)
     * @throws \Exception If date is invalid
     */
    public static function sqlDateToRealDate(string $sqlDate): string
    {
        // Extract month (first 2 chars), day (chars 3-4), year (last 4 chars)
        if (strlen($sqlDate) >= 8) {
            $month = substr($sqlDate, 0, 2);
            $day = substr($sqlDate, 2, 2);
            $year = substr($sqlDate, -4);

            $dateString = $month . '-' . $day . '-' . $year;

            if (is_null($dateString) || $dateString === '') {
                throw new \Exception('Type mismatch');
            }

            $timestamp = strtotime($dateString);
            if ($timestamp === false) {
                throw new \Exception('Type mismatch');
            }

            return date('Y-m-d H:i:s', $timestamp);
        }

        throw new \Exception('Type mismatch');
    }

    /**
     * Debug helper - output all POST data in a table
     * Calls lib_DebugPostContent() if available
     *
     * @return void
     */
    public static function debug(): void
    {
        if (function_exists('lib_DebugPostContent')) {
            echo lib_DebugPostContent();
        }
    }

    /** The dialect an unrecognised connection is assumed to speak. */
    public const DIALECT_ACCESS = 'access';
    public const DIALECT_SQLSERVER = 'sqlserver';
    public const DIALECT_SQLITE = 'sqlite';
    public const DIALECT_POSTGRES = 'postgres';

    /**
     * Which SQL dialect a connection speaks.
     *
     * The platform writes its SQL in the Access dialect it was converted from, and
     * every other backend is reached by translating that. Naming the dialect in one
     * place is what keeps the translation honest: the old boolean "SQL Server, or
     * else Access" put SQLite in the Access branch, where `DELETE FROM` was rewritten
     * to `DELETE * FROM` and `= True` to `= -1` — statements SQLite either rejects or,
     * worse, accepts while matching nothing.
     *
     * MySQL still resolves to `access`: nothing translates for it yet, and pretending
     * otherwise here would only move the surprise.
     *
     * @param \PDO|string|null $connection PDO instance, connection string, or null for the default.
     */
    public static function dialect($connection = null): string
    {
        if ($connection instanceof \PDO) {
            try {
                $driver = strtolower((string) $connection->getAttribute(\PDO::ATTR_DRIVER_NAME));
            } catch (\Throwable $e) {
                // Guessing Access here would send Access syntax to whatever this
                // really is; the resulting query error would name the wrong cause.
                throw new \RuntimeException('SQL-dialect niet te bepalen: ' . $e->getMessage(), 0, $e);
            }
            if ($driver === 'sqlite') {
                return self::DIALECT_SQLITE;
            }
            if ($driver === 'pgsql') {
                return self::DIALECT_POSTGRES;
            }
            if ($driver === 'sqlsrv' || $driver === 'mssql' || $driver === 'dblib') {
                return self::DIALECT_SQLSERVER;
            }
            // ODBC is Access here; a SQL Server reached over ODBC is configured
            // with a DSN= string and is caught by the string branch below.
            return self::DIALECT_ACCESS;
        }

        $connectionString = is_string($connection) ? $connection : Database::getConfiguredDsn('data');
        if (stripos($connectionString, 'sqlite:') === 0) {
            return self::DIALECT_SQLITE;
        }
        if (preg_match('/^(pgsql|postgres(ql)?):/i', $connectionString)) {
            return self::DIALECT_POSTGRES;
        }
        return Database::isSQLServer($connectionString) ? self::DIALECT_SQLSERVER : self::DIALECT_ACCESS;
    }

    /**
     * Zet de operators =< en => om naar <= en >=. Access (en VBScript) accepteert ze, andere databases niet, en in de SQL-tool worden ze vaak zo getypt.
     * Tekst tussen aanhalingstekens, [namen], "namen", opmerkingen en #datums# blijft ongemoeid.
     */
    public static function normalizeOperators(string $sql): string
    {
        if (strpos($sql, '=<') === false && strpos($sql, '=>') === false) {
            return $sql;
        }
        $uit = '';
        $n = strlen($sql);
        $i = 0;
        while ($i < $n) {
            $c = $sql[$i];
            $einde = null;
            if ($c === "'" || $c === '"') {
                // tot de sluitende quote; een verdubbelde quote hoort bij de tekst
                $j = $i + 1;
                while ($j < $n) {
                    if ($sql[$j] === $c) {
                        if ($j + 1 < $n && $sql[$j + 1] === $c) {
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    $j++;
                }
                $einde = min($j + 1, $n);
            } elseif ($c === '[') {
                $j = strpos($sql, ']', $i);
                $einde = $j === false ? $n : $j + 1;
            } elseif ($c === '-' && ($sql[$i + 1] ?? '') === '-') {
                $j = strpos($sql, "\n", $i);
                $einde = $j === false ? $n : $j;
            } elseif ($c === '/' && ($sql[$i + 1] ?? '') === '*') {
                $j = strpos($sql, '*/', $i + 2);
                $einde = $j === false ? $n : $j + 2;
            } elseif ($c === '#' && preg_match('/\G#[0-9\/\-.: ]+#/', $sql, $m, 0, $i) === 1) {
                $einde = $i + strlen($m[0]);
            }
            if ($einde !== null) {
                $uit .= substr($sql, $i, $einde - $i);
                $i = $einde;
                continue;
            }
            $twee = substr($sql, $i, 2);
            if ($twee === '=<') {
                $uit .= '<=';
                $i += 2;
            } elseif ($twee === '=>') {
                $uit .= '>=';
                $i += 2;
            } else {
                $uit .= $c;
                $i++;
            }
        }
        return $uit;
    }

    /**
     * Een vergelijking zonder waarde in een SELECT (`where id=` omdat de parameter in het adres ontbrak) wordt een vergelijking met null,
     * en `IN ()` wordt `IN (null)`: precies wat SQL::postNumber('') had gegeven. Zo'n query vindt niets, in plaats van een syntaxisfout
     * die de pagina laat vallen. Alleen in een SELECT: een UPDATE of INSERT met een lege waarde zou stil null wegschrijven en blijft een
     * fout. Tekst tussen aanhalingstekens, [namen], opmerkingen en #datums# blijven ongemoeid.
     */
    public static function emptyOperandAsNull(string $sql): string
    {
        if (!preg_match('/^\s*\(*\s*SELECT\b/i', $sql) || !preg_match('/(?:[=<>]\s*(?:$|[),;]|\b(?:AND|OR|ORDER|GROUP|HAVING|UNION|WHERE)\b))|\bIN\s*\(\s*\)/i', $sql)) {
            return $sql;
        }
        // Een kopie waarin alles tussen aanhalingstekens (en [namen], opmerkingen, #datums#) vervangen is door x'en van dezelfde lengte:
        // de posities kloppen met de SQL zelf, en wat erin staat telt niet mee.
        $masker = $sql;
        $n = strlen($sql);
        $i = 0;
        while ($i < $n) {
            $c = $sql[$i];
            $einde = null;
            if ($c === "'" || $c === '"') {
                $j = $i + 1;
                while ($j < $n) {
                    if ($sql[$j] === $c) {
                        if ($j + 1 < $n && $sql[$j + 1] === $c) {
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    $j++;
                }
                $einde = min($j + 1, $n);
            } elseif ($c === '[') {
                $j = strpos($sql, ']', $i);
                $einde = $j === false ? $n : $j + 1;
            } elseif ($c === '-' && ($sql[$i + 1] ?? '') === '-') {
                $j = strpos($sql, "\n", $i);
                $einde = $j === false ? $n : $j;
            } elseif ($c === '/' && ($sql[$i + 1] ?? '') === '*') {
                $j = strpos($sql, '*/', $i + 2);
                $einde = $j === false ? $n : $j + 2;
            } elseif ($c === '#' && preg_match('/\G#[0-9\/\-.: ]+#/', $sql, $m, 0, $i) === 1) {
                $einde = $i + strlen($m[0]);
            }
            if ($einde !== null) {
                $masker = substr_replace($masker, str_repeat('x', $einde - $i), $i, $einde - $i);
                $i = $einde;
                continue;
            }
            $i++;
        }
        $invoegen = [];
        if (preg_match_all('/(?:<>|!=|<=|>=|=|<|>)(?=\s*(?:$|[),;]|\b(?:AND|OR|ORDER|GROUP|HAVING|UNION|WHERE)\b))/i', $masker, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$op, $pos]) {
                $invoegen[$pos + strlen($op)] = ' null';
            }
        }
        if (preg_match_all('/\bIN\s*\((?=\s*\))/i', $masker, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$tekst, $pos]) {
                $invoegen[$pos + strlen($tekst)] = 'null';
            }
        }
        krsort($invoegen);
        foreach ($invoegen as $pos => $tekst) {
            $sql = substr_replace($sql, $tekst, $pos, 0);
        }
        return $sql;
    }

    /**
     * Process SQL for database compatibility
     *
     * The platform's SQL is written in the Access dialect; this makes it fit the database of the connection. The rules live in
     * SqlTranslator. An UPDATE with plain values also gets the check that the row really changes (see skipUnchangedUpdate()).
     * Equivalent to ASP's lib_SQL_Process function.
     *
     * @param mixed $connection Connection object or string (for SQL Server detection)
     * @param string $sql SQL query to process
     * @return string Processed SQL query
     */
    public static function processSQL($connection, ?string $sql): string
    {
        // Tolerate a null SQL accumulator (converted VBScript seeds it with an
        // uninitialised Empty variant -> null); treat it as an empty string.
        $sql = self::emptyOperandAsNull(self::normalizeOperators($sql ?? ''));
        // Get connection string for database type detection
        if (is_string($connection)) {
            $connectionString = $connection;
        } elseif ($connection instanceof \PDO) {
            // Extract driver from PDO object
            $driver = $connection->getAttribute(\PDO::ATTR_DRIVER_NAME);
            // ODBC to Access is not SQL Server
            if ($driver === 'odbc') {
                $connectionString = 'ACCESS_VIA_ODBC'; // Force Access mode
            } else {
                $connectionString = null; // Use default detection
            }
        } else {
            $connectionString = null;
        }

        $dialect = self::dialect($connection);
        $odbc = $dialect === self::DIALECT_ACCESS && ($connectionString === 'ACCESS_VIA_ODBC' || Database::isODBC($connectionString));

        $sql = self::skipUnchangedUpdate($sql, $dialect);

        // Access through ODBC: the processor reads SELECT, UPDATE and DELETE and writes them the way the ODBC driver accepts (one line, IIF,
        // = -1, LIKE for a GUID, no circular alias, ISO dates, DELETE *). Text between quotes is never touched, which the replace rules below
        // could not promise. A statement it does not read (INSERT, a vendor construct) goes through those rules, as before.
        if ($odbc && preg_match('/^\s*(SELECT|UPDATE|DELETE)\b/i', $sql) && self::loadSqlProcessor()) {
            try {
                return \Cma\SqlProcessor::render(\Cma\SqlProcessor::parseStatement($sql), self::DIALECT_ACCESS, true);
            } catch (\Cma\Sql\SqlParseException $e) {
                if ($e->reason === 'unsupported_offset') {
                    throw new UnsupportedSqlError($e->getMessage());   // geen soft error: niet doorgaan met mogelijk verkeerde gegevens
                }
                // not read: the rules below
            } catch (\Throwable $e) {
                // not read: the rules below
            }
        }

        // A SELECT for another database than Access is read by the SQL processor and written in the dialect of the connection: a parser
        // that knows what is text, a [name] and a date, not a set of patterns. A statement it cannot read is translated by the rules in
        // SqlTranslator, as before.
        if ($dialect !== self::DIALECT_ACCESS && preg_match('/^\s*SELECT\b/i', $sql) && self::loadSqlProcessor()) {
            try {
                return \Cma\SqlProcessor::render(\Cma\SqlProcessor::parse($sql), $dialect);
            } catch (\Throwable $e) {
                // not read: the rules below
            }
        }

        return SqlTranslator::translate($sql, $dialect, $odbc);
    }

    /**
     * Access kent geen OFFSET. Voor een SELECT die als RecordSet wordt geopend lost de RecordSet dat op: de query vraagt (offset + limit) rijen
     * met TOP, en de RecordSet laat de eerste $offset rijen weg, zodat record $offset+1 het eerste record is (en MoveFirst daarheen springt).
     *
     * @return array{0:string,1:int} de SQL zonder OFFSET en het aantal over te slaan rijen (0 = niets te doen)
     * @throws UnsupportedSqlError als het niet correct kan (een UNION, TOP n PERCENT): geen benadering
     */
    public static function splitAccessOffset(string $sql): array
    {
        if (!preg_match('/\bOFFSET\s+\d+/i', $sql) || !preg_match('/^\s*SELECT\b/i', $sql) || !self::loadSqlProcessor()) {
            return [$sql, 0];
        }
        try {
            $model = \Cma\SqlProcessor::parse($sql);
        } catch (\Throwable $e) {
            return [$sql, 0];   // niet te lezen: processSQL() en de database beslissen (een OFFSET blijft dan een harde syntaxisfout)
        }
        $inUnion = false;
        foreach ($model->unions as [, $volgende]) {
            $inUnion = $inUnion || $volgende->offset !== null;
        }
        if ($model->offset === null && !$inUnion) {
            return [$sql, 0];
        }
        if ($model->unions || $model->topPercent) {
            throw new UnsupportedSqlError('OFFSET in Access kan niet bij een UNION of TOP n PERCENT: pagineer met een sleutel (WHERE id > ...).');
        }
        $offset = (int) $model->offset;
        $limit = $model->limit !== null && $model->top !== null ? min($model->limit, $model->top) : ($model->limit ?? $model->top);
        $model->offset = null;
        $model->top = null;
        $model->limit = $limit !== null ? $limit + $offset : null;
        return [\Cma\SqlProcessor::render($model, self::DIALECT_ACCESS, true), $offset];
    }

    /**
     * `UPDATE t SET a = 1 WHERE id = 5` becomes `... AND (a <> 1 OR a IS NULL)`: a row that already has the value is not written (no write,
     * no lock, nothing for a trigger or an audit trail to see). Always on: the row ends up the same either way. What differs is the number of
     * rows the database reports as affected: the rows that CHANGED, not the rows that matched (Database::execute() makes up for the case
     * that nothing changed, see unchangedUpdateCountSql()). Only plain values are checked (number, date,
     * boolean, NULL, text); `SET a = a + 1`, `SET a = b` or a parameter leave the statement exactly as it was, as does anything the SQL
     * processor does not read. See Cma\Sql\SqlOptimizer::skipUnchangedRows() for the rules (NULL, case in text).
     */
    private static function skipUnchangedUpdate(string $sql, string $dialect): string
    {
        if (!preg_match('/^\s*UPDATE\b/i', $sql) || !self::loadSqlProcessor()) {
            return $sql;
        }
        try {
            $model = \Cma\SqlProcessor::parseStatement($sql);
            if ($model instanceof \Cma\Sql\SqlUpdate && \Cma\Sql\SqlOptimizer::skipUnchangedRows($model, $dialect)) {
                return \Cma\SqlProcessor::render($model, self::DIALECT_ACCESS);
            }
        } catch (\Throwable $e) {
            // not read: as it was
        }
        return $sql;
    }


    /**
     * For an UPDATE that processSQL() gives the "does the row really change" check: the query counting the rows it addresses. Null for any
     * other statement. With it, "saved without a change" can be told apart from "no such row".
     *
     * @param \PDO|string|null $connection
     */
    public static function unchangedUpdateCountSql($connection, string $sql): ?string
    {
        if (!preg_match('/^\s*UPDATE\b/i', $sql) || !self::loadSqlProcessor()) {
            return null;
        }
        try {
            $model = \Cma\SqlProcessor::parseStatement(self::normalizeOperators($sql));
            return $model instanceof \Cma\Sql\SqlUpdate ? \Cma\SqlProcessor::unchangedRowsCountSql($model, self::dialect($connection)) : null;
        } catch (\Throwable $e) {
            return null; // not read: processSQL() left it alone too
        }
    }


    /**
     * Translate a DDL statement (CREATE TABLE, ALTER TABLE, CREATE/DROP INDEX) from the platform's Access dialect to the dialect the
     * connection speaks (the rules are SqlTranslator::translateDdl()).
     *
     * @param \PDO|string|null $connection
     */
    public static function processDdl($connection, string $sql): string
    {
        return SqlTranslator::translateDdl(self::dialect($connection), $sql);
    }


    /** Is Cma\SqlProcessor available (it lives in cma/classes; a site without the CMA bootstrap loads it from there)? */
    private static function loadSqlProcessor(): bool
    {
        // Met autoloading: de CMA van de site (cma/autoload.php, de kopie in <site>/cma/) laadt dan zijn eigen kopie. Zonder autoload-argument
        // werd de processor uit vendor/stenversonline/platform/cma/ geladen terwijl de CMA van de site-kopie draaide: dezelfde klasse uit twee
        // bestanden ("Cannot declare class Cma\Sql\SqlParseException"), en report-query.php?action=getSql gaf 500.
        if (class_exists('\\Cma\\SqlProcessor')) {
            return true;
        }
        // Geen CMA-autoloader (een site zonder CMA-bootstrap): laad de processor van het platform zelf
        $file = dirname(__DIR__, 2) . '/cma/classes/SqlProcessor.php';
        if (!is_file($file)) {
            return false;
        }
        require_once $file;
        return class_exists('\\Cma\\SqlProcessor', false);
    }


    /**
     * Translate a fragment of Access SQL (an expression) with the rules of a dialect; see SqlTranslator::translateFragment().
     *
     * @param string $dialect one of the DIALECT_* constants
     */
    public static function translateFragment(string $dialect, string $sql): string
    {
        return SqlTranslator::translateFragment($dialect, $sql);
    }


    /**
     * Add WHERE clause to SQL query
     *
     * Equivalent to ASP's lib_SQL_AddWhere function
     *
     * @param string $sql Base SQL query
     * @param string $whereClause WHERE clause to add (without WHERE keyword)
     * @return string SQL with WHERE clause added
     */
    /**
     * The label column of a combo's list query — the column the user actually reads,
     * and therefore the column a type-ahead must search in.
     *
     * A combo list query is written as "SELECT <id>, <label> FROM ...", sometimes with
     * the label aliased ("... AS fkSomething"). Callers used to fall back on the
     * control's own field name when there was no alias; that name belongs to the PARENT
     * table, so the resulting WHERE hit a column the source table does not have and the
     * query failed outright.
     *
     * This is deliberately crude — it assumes "id first, label second" — so treat the
     * result as a guess and run it before showing it to anyone. Returns '' when there is
     * nothing sensible to extract, which callers should read as "do not filter".
     *
     * @param string $listSql     The combo's list query.
     * @param string $idField     Name of the id column, stripped from the select list.
     * @param string $sourceTable Table name, so qualified forms are stripped too.
     * @param string $alias       Optional alias to cut at instead of FROM.
     * @return string The label expression, or '' if it cannot be determined.
     */
    /**
     * Access SQL with double quotes turned into single quotes (see SqlTranslator::accessDoubleQuotesToSingle()).
     */
    public static function accessDoubleQuotesToSingle(string $sql): string
    {
        return SqlTranslator::accessDoubleQuotesToSingle($sql);
    }

    public static function labelColumn(string $listSql, string $idField, string $sourceTable = '', string $alias = ''): string
    {
        $eind = false;
        if ($alias !== '') {
            $eind = stripos($listSql, ' as ' . $alias);
        }
        if ($eind === false) {
            $eind = stripos($listSql, ' from ');
        }
        if ($eind === false) {
            return '';
        }

        $spec = trim(str_ireplace('SELECT ', '', substr($listSql, 0, $eind + 1)));
        foreach ([
            '[' . $sourceTable . '].[' . $idField . '],',
            '[' . $sourceTable . '].[' . $idField . '] ,',
            $sourceTable . '.' . $idField . ',',
            $sourceTable . '.' . $idField . ' ,',
            $idField . ',',
            $idField . ' ,',
        ] as $patroon) {
            $spec = str_ireplace($patroon, '', $spec);
        }

        return trim($spec);
    }

    public static function addWhere(?string $sql, ?string $whereClause): string
    {
        $sql = $sql ?? '';
        if (empty($whereClause)) {
            return $sql;
        }

        return self::addClause($sql, $whereClause, 'WHERE', 'AND');
    }

    /**
     * Add WHERE clause with OR to SQL query
     *
     * Equivalent to ASP's lib_SQL_AddWhereOR function
     *
     * @param string $sql Base SQL query
     * @param string $whereClause WHERE clause to add
     * @return string SQL with WHERE clause added
     */
    public static function addWhereOR(?string $sql, ?string $whereClause): string
    {
        $sql = $sql ?? '';
        if (empty($whereClause)) {
            return $sql;
        }

        return self::addClause($sql, $whereClause, 'WHERE', 'OR');
    }

    /**
     * Add HAVING clause to SQL query
     *
     * Equivalent to ASP's lib_SQL_AddHaving function
     *
     * @param string $sql Base SQL query
     * @param string $havingClause HAVING clause to add
     * @return string SQL with HAVING clause added
     */
    public static function addHaving(?string $sql, ?string $havingClause): string
    {
        $sql = $sql ?? '';
        if (empty($havingClause)) {
            return $sql;
        }

        return self::addClause($sql, $havingClause, 'HAVING', 'AND');
    }

    /**
     * Add IN clause to SQL query (optimizes for small value counts)
     *
     * Equivalent to ASP's lib_SQL_AddInClause function
     *
     * @param string $sql Base SQL query
     * @param string $field Field name
     * @param string $values Comma-separated values
     * @param int $minInValues Minimum values for IN clause (default: 5)
     * @return string SQL with IN or OR clause added
     */
    public static function addInClause(?string $sql, ?string $field, ?string $values, int $minInValues = 5): string
    {
        $sql = $sql ?? '';
        $field = $field ?? '';
        if (empty($values)) {
            return $sql;
        }

        // Check if multiple values
        if (strpos($values, ',') !== false) {
            $valuesArray = explode(',', $values);
            $count = count($valuesArray);

            // Use OR for small value counts (faster than IN for few values)
            if ($count <= $minInValues) {
                $conditions = [];
                foreach ($valuesArray as $value) {
                    $conditions[] = "$field=" . trim($value);
                }
                $whereClause = implode(' OR ', $conditions);
                return self::addWhere($sql, $whereClause);
            } else {
                // Use IN clause for many values
                return self::addWhere($sql, "$field IN ($values)");
            }
        } else {
            // Single value - use equality
            return self::addWhere($sql, "$field = $values");
        }
    }

    /**
     * Internal function to add WHERE/HAVING clause
     *
     * @param string $sql Base SQL query
     * @param string $clause Clause to add
     * @param string $clauseType 'WHERE' or 'HAVING'
     * @param string $operator 'AND' or 'OR'
     * @return string Modified SQL
     */
    private static function addClause(string $sql, string $clause, string $clauseType, string $operator): string
    {
        // Remove trailing semicolon
        $sql = rtrim($sql, ';');

        // Split ORDER BY / GROUP BY from main query
        $orderByClause = '';
        $pos = stripos($sql, 'GROUP BY');
        if ($pos === false) {
            $pos = stripos($sql, 'ORDER BY');
        }
        if ($pos !== false) {
            $orderByClause = substr($sql, $pos);
            $sql = substr($sql, 0, $pos);
        }

        // Check if clause already exists
        $clausePos = stripos($sql, $clauseType);
        if ($clausePos !== false) {
            // Check if this WHERE/HAVING is after the last FROM (not in subquery)
            $wherePos = strripos($sql, $clauseType);
            $fromPos = strripos($sql, 'FROM');

            if ($wherePos > $fromPos) {
                // Wrap existing and new clause with operator
                $existingClause = trim(substr($sql, $clausePos + strlen($clauseType)));
                $sql = substr($sql, 0, $clausePos) . "$clauseType (($existingClause) $operator ($clause))";
            } else {
                // Add new clause
                $sql .= " $clauseType $clause";
            }
        } else {
            // Add new clause
            $sql .= " $clauseType $clause";
        }

        return $sql . ' ' . $orderByClause;
    }

    /**
     * Build a complex WHERE clause for searching multiple fields
     *
     * Equivalent to ASP's lib_SQL_ComplicatedWhere function
     * Used for searching across multiple columns with text or number matching
     *
     * @param string $baseSQL Base SQL query
     * @param string $entry Search term entered by user
     * @param string $fieldNames Comma-separated list of field names to search
     * @param int $searchType Search type: 1 for text search (LIKE), 2 for number search (=). Default: 1
     * @return string SQL with WHERE clause added
     */
    public static function complicatedWhere(string $baseSQL, string $entry, string $fieldNames, int $searchType = 1): string
    {
        if (empty($entry)) {
            return $baseSQL;
        }

        $sql = $baseSQL;
        $entry = strtolower($entry);
        $tmpHolder = '^^^';

        // Build condition for each field
        $fieldList = explode(',', $fieldNames);
        $conditions = [];

        foreach ($fieldList as $field) {
            $field = trim($field);
            if (empty($field)) {
                continue;
            }

            // Add brackets if not present
            if (substr($field, 0, 1) !== '[') {
                $field = '[' . $field . ']';
            }

            if ($searchType == 1) { // CONST_LIB_SQL_SEARCH_TEXT
                $conditions[] = $field . ' LIKE ' . self::postString('%' . strtoupper($tmpHolder) . '%');
            } else { // CONST_LIB_SQL_SEARCH_NUMBER
                $conditions[] = $field . '=' . $tmpHolder;
            }
        }

        if (empty($conditions)) {
            return $sql;
        }

        $conditionStr = '(' . implode(' OR ', $conditions) . ')';

        // Handle "en" (Dutch for "and") in search terms
        $entry = str_ireplace(' and ', ' en ', $entry);
        if (stripos($entry, ' en ') !== false) {
            $items = explode(' en ', $entry);
            foreach ($items as $item) {
                $item = trim($item);
                $clause = str_replace($tmpHolder, str_replace("'", "''", $item), $conditionStr);
                $sql = self::addWhere($sql, $clause);
            }
        } else {
            $clause = str_replace($tmpHolder, str_replace("'", "''", $entry), $conditionStr);
            $sql = self::addWhere($sql, $clause);
        }

        return $sql;
    }

    /**
     * Add TOP clause to limit query results (Access/SQL Server syntax)
     *
     * @param string $sql The SQL query
     * @param int $limit Maximum number of rows to return
     * @return string Modified SQL with TOP clause
     */
    public static function addTop(string $sql, int $limit): string
    {
        // Check if TOP is already present
        if (preg_match('/^SELECT\s+(DISTINCT\s+)?TOP\s+/i', $sql)) {
            return $sql;
        }

        // Check if DISTINCT is present
        if (preg_match('/^SELECT\s+DISTINCT\s+/i', $sql)) {
            // Replace "SELECT DISTINCT " with "SELECT DISTINCT TOP n "
            return preg_replace('/^SELECT\s+DISTINCT\s+/i', "SELECT DISTINCT TOP $limit ", $sql);
        }

        // No DISTINCT, just add TOP after SELECT
        return preg_replace('/^SELECT\s+/i', "SELECT TOP $limit ", $sql);
    }

    /**
     * The column a query is sorted on, for showing that sorting in the interface.
     *
     * A list arrives in the order its ORDER BY dictates, but a table header cannot know
     * that by itself — the indicator would only appear once the user sorted manually.
     * `<th data-sorted="asc|desc">` closes that gap; this method supplies the value.
     *
     * Only the FIRST term is returned: that is the one a reader perceives as "the
     * sorting". Secondary terms merely break ties and marking them would suggest the
     * list is sorted on something it visibly is not.
     *
     * Returns null when there is nothing honest to show: no ORDER BY, a term that is an
     * expression or a column ordinal rather than a plain column, or a sort that only
     * exists to make paging deterministic. Callers must treat null as "show nothing" —
     * a wrong indicator is worse than none.
     *
     * @param string|null $sql The query the rows came from
     * @return array{field:string,direction:string}|null Column name (without table prefix
     *                                                   or brackets) and 'asc'|'desc'
     */
    public static function sortedColumn(?string $sql): ?array
    {
        if ($sql === null || $sql === '') {
            return null;
        }
        // Stop at the clauses that may follow ORDER BY, so their contents cannot be read
        // as sort terms.
        if (!preg_match('/\bORDER\s+BY\s+(.*?)(?:$|\bLIMIT\b|\bOFFSET\b|\bFOR\s+UPDATE\b|\)\s*$)/is', $sql, $m)) {
            return null;
        }
        // Only the first term; a comma inside brackets (a function call) is not a separator.
        $parts = preg_split('/,(?![^()]*\))/', trim($m[1]));
        $term = trim((string)($parts[0] ?? ''));
        if ($term === '') {
            return null;
        }

        $direction = 'asc';
        if (preg_match('/\bDESC\s*$/i', $term)) {
            $direction = 'desc';
            $term = trim((string)preg_replace('/\bDESC\s*$/i', '', $term));
        } elseif (preg_match('/\bASC\s*$/i', $term)) {
            $term = trim((string)preg_replace('/\bASC\s*$/i', '', $term));
        }

        // table.field, [table].[field] or a bare column. Anything else — IIf(), a
        // concatenation, "ORDER BY 2" — has no column to point at.
        if (preg_match('/^\[?([\w]+)\]?\.\[?([\w]+)\]?$/', $term, $mv)) {
            $field = $mv[2];
        } elseif (preg_match('/^\[?([A-Za-z_][\w]*)\]?$/', $term, $mv)) {
            $field = $mv[1];
        } else {
            return null;
        }

        // De ORDER BY noemt de bronkolom (tblOpleidingen.code), terwijl de lijst de alias
        // toont (AS Opleiding) — en onder die naam komt de kolom ook uit de recordset.
        // Zonder deze vertaling wijst de sortering naar een naam die in de kop niet bestaat.
        $alias = self::selectAliasFor($sql, $term, $field);

        return ['field' => $alias ?? $field, 'direction' => $direction];
    }

    /**
     * De alias waaronder $term in de SELECT-lijst staat, of null als die er niet is.
     *
     * @param string $sql   De volledige query
     * @param string $term  De sorteerterm zoals hij in de ORDER BY staat (evt. met tabelprefix)
     * @param string $field Diezelfde term zonder tabelprefix en haken
     */
    private static function selectAliasFor(string $sql, string $term, string $field): ?string
    {
        if (!preg_match('/^\s*SELECT\s+(?:DISTINCTROW\s+|DISTINCT\s+)?(?:TOP\s+\d+\s+(?:PERCENT\s+)?)?/is', $sql, $kop)) {
            return null;
        }
        $start = strlen($kop[0]);

        // Tot de FROM van dit SELECT-niveau: een FROM binnen haakjes hoort bij een subquery.
        $diepte = 0;
        $einde = null;
        for ($i = $start, $n = strlen($sql); $i < $n; $i++) {
            $c = $sql[$i];
            if ($c === '(') { $diepte++; continue; }
            if ($c === ')') { $diepte--; continue; }
            if ($diepte === 0 && ($c === 'f' || $c === 'F') && preg_match('/\GFROM\b/i', $sql, $x, 0, $i)) {
                $einde = $i;
                break;
            }
        }
        if ($einde === null) {
            return null;
        }

        // Splitsen op komma's buiten haakjes: left(veld, 80) is één kolom, geen twee.
        $items = [];
        $huidig = '';
        $diepte = 0;
        for ($i = $start; $i < $einde; $i++) {
            $c = $sql[$i];
            if ($c === '(') { $diepte++; }
            if ($c === ')') { $diepte--; }
            if ($c === ',' && $diepte === 0) { $items[] = $huidig; $huidig = ''; continue; }
            $huidig .= $c;
        }
        $items[] = $huidig;

        $normaliseer = static fn(string $s): string => strtolower(str_replace(['[', ']', ' '], '', trim($s)));
        $gezochtVol  = $normaliseer($term);
        $gezochtKaal = $normaliseer($field);

        $treffers = [];
        foreach ($items as $item) {
            if (!preg_match('/^(.*?)\s+AS\s+(\[[^\]]+\]|[\w]+)\s*$/is', trim($item), $m)) {
                continue;
            }
            $expressie = $normaliseer($m[1]);
            $alias = trim($m[2], '[] ');
            if ($expressie === $gezochtVol) {
                return $alias;
            }
            // Een kale sorteerterm mag alleen een tabelkolom aanwijzen als er precies
            // één kandidaat is; bij twee tabellen met dezelfde kolomnaam is het gokken.
            if ($expressie === $gezochtKaal || str_ends_with($expressie, '.' . $gezochtKaal)) {
                $treffers[] = $alias;
            }
        }
        return count($treffers) === 1 ? $treffers[0] : null;
    }
}
