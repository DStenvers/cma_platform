<?php

declare(strict_types=1);

namespace App\Library;

use PDO;
use PDOException;

/**
 * RecordSet - PDO Wrapper for ADO Recordset Compatibility
 *
 * This class wraps a PDOStatement to emulate ADO recordset behavior,
 * allowing converted ASP code to work with minimal changes.
 *
 * Usage:
 *   $rs = null;
 *   lib_openRS($rs, "SELECT * FROM users", $conn, PDO::CURSOR_FWDONLY);
 *
 *   while (!$rs->EOF) {
 *       echo $rs->Fields['name'];
 *       $rs->MoveNext();
 *   }
 *   $rs->Close();
 */

class RecordSet implements \ArrayAccess, \IteratorAggregate {
    /**
     * @var PDOStatement The underlying PDO statement
     */
    private $stmt;

    /**
     * @var array|false The current row data
     */
    private $current_row = null;

    /**
     * @var bool End of file flag
     */
    private $eof = true;

    /**
     * @var int Current row position (0-based)
     */
    private $position = -1;

    /**
     * @var array All rows (only loaded if needed for scrolling)
     */
    private $all_rows = null;

    /**
     * @var bool Whether this is a scrollable cursor
     */
    private $scrollable = false;

    /**
     * @var bool Whether data is from an array (ODBC mode)
     */
    private $arrayMode = false;

    /**
     * Constructor
     *
     * @param PDOStatement|ArrayIterator $stmt The PDO statement or ArrayIterator to wrap
     * @param bool $scrollable Whether this is a scrollable cursor
     * @param bool $arrayMode Whether data comes from an array (ODBC native mode)
     * @param int $offset Number of leading rows left out: record $offset+1 of the result is the first record (and where MoveFirst goes). Access has no OFFSET in SQL.
     */
    public function __construct($stmt = null, $scrollable = false, $arrayMode = false, int $offset = 0) {
        $this->stmt = $stmt;
        $this->scrollable = $scrollable;
        $this->arrayMode = $arrayMode;

        // `new RecordSet()` (no statement) — an empty disconnected recordset the
        // caller fills in later (ASP Server.CreateObject("ADODB.Recordset")).
        if ($stmt === null) {
            $this->arrayMode = true;
            $this->all_rows = [];
            $this->eof = true;
            return;
        }

        // Load first row immediately (ASP ADO compatibility).
        // All existing code expects $rs->EOF and $rs->fields to work right after openRS().
        if ($arrayMode) {
            $this->all_rows = array_map([$this, 'convertRowEncoding'], iterator_to_array($stmt));
            if ($offset > 0) {
                $this->all_rows = array_slice($this->all_rows, $offset);
            }
            $this->eof = (count($this->all_rows) == 0);
            if (!$this->eof) {
                $this->position = 0;
                $this->current_row = $this->all_rows[0];
            }
        } elseif ($scrollable) {
            // FETCH_ASSOC, niet FETCH_BOTH: BOTH bewaart élke waarde twee keer
            // (numerieke én naamsleutel) en dit pad haalt de complete uitkomst
            // in het geheugen — op een grote tabel is dat het verschil tussen
            // passen en een memory-fatal halverwege convertRowEncoding().
            // Forward-only (de gewone route) leest al jaren ASSOC, dus rijen
            // zonder numerieke sleutels zijn het bestaande contract; de losse
            // plekken die $rs->fields[0] als laatste redmiddel proberen lopen
            // via CaseArray, die numeriek nu zelf naar de n-de kolom vertaalt.
            $this->all_rows = array_map([$this, 'convertRowEncoding'], $this->stmt->fetchAll(PDO::FETCH_ASSOC));
            if ($offset > 0) {
                $this->all_rows = array_slice($this->all_rows, $offset);
            }
            $this->eof = (count($this->all_rows) == 0);
            if (!$this->eof) {
                $this->position = 0;
                $this->current_row = $this->all_rows[0];
            }
        } else {
            // Forward-only: leave out the first $offset rows, then fetch the first row now
            for ($skipped = 0; $skipped < $offset; $skipped++) {
                if ($this->stmt->fetch(PDO::FETCH_ASSOC) === false) {
                    break;
                }
            }
            $this->MoveNext();
        }
    }

    /**
     * Convert Windows-1252 encoded strings in a fetched row to UTF-8.
     *
     * Access ODBC returns text in Windows-1252, which reaches the page as invalid
     * UTF-8 — htmlspecialchars(..., 'UTF-8') then returns '' and the value silently
     * disappears (e.g. a name with "ë"). RecordSet reads rows straight from the
     * PDO statement, so it must do the same conversion Database's own fetch helpers
     * already do. The mb_check_encoding guard makes this a no-op for values that are
     * already valid UTF-8 (MySQL/SQL Server, or Access text without high bytes), so
     * it is safe regardless of driver and never double-converts.
     *
     * @param array|false $row
     * @return array|false
     */
    private function convertRowEncoding($row) {
        if (!is_array($row)) {
            return $row;
        }
        foreach ($row as $key => &$value) {
            if (is_string($value)) {
                $value = Database::fromOdbc($value);
            }
        }
        unset($value);
        return $row;
    }

    /**
     * Move to the next record
     *
     * This is the primary method for iterating through results
     */
    public function MoveNext() {
        if ($this->arrayMode || $this->scrollable) {
            // Array mode (ODBC) or scrollable cursor - move through cached rows
            $this->position++;
            if ($this->all_rows !== null && $this->position < count($this->all_rows)) {
                $this->current_row = $this->all_rows[$this->position];
                $this->eof = false;
            } else {
                $this->current_row = false;
                $this->eof = true;
            }
        } else {
            // Forward-only cursor - fetch next row from PDO
            $this->current_row = $this->convertRowEncoding($this->stmt->fetch(PDO::FETCH_ASSOC));
            $this->eof = ($this->current_row === false);
            if (!$this->eof) {
                $this->position++;
            }
        }
    }

    /**
     * Move to the first record (scrollable cursors only)
     */
    public function MoveFirst() {
        if (!$this->scrollable) {
            throw new \Exception("MoveFirst() requires a scrollable cursor");
        }
        if (count($this->all_rows) > 0) {
            $this->position = 0;
            $this->current_row = $this->all_rows[0];
            $this->eof = false;
        }
    }

    /**
     * Move to the last record (scrollable cursors only)
     */
    public function MoveLast() {
        if (!$this->scrollable) {
            throw new \Exception("MoveLast() requires a scrollable cursor");
        }
        $count = count($this->all_rows);
        if ($count > 0) {
            $this->position = $count - 1;
            $this->current_row = $this->all_rows[$this->position];
            $this->eof = false;
        }
    }

    /**
     * Move to the previous record (scrollable cursors only)
     */
    public function MovePrevious() {
        if (!$this->scrollable) {
            throw new \Exception("MovePrevious() requires a scrollable cursor");
        }
        if ($this->position > 0) {
            $this->position--;
            $this->current_row = $this->all_rows[$this->position];
            $this->eof = false;
        } else {
            $this->eof = true;
        }
    }

    /**
     * Close the recordset and free resources
     */
    public function Close() {
        if ($this->stmt) {
            // Only call closeCursor on PDOStatement, not on ArrayIterator
            if (method_exists($this->stmt, 'closeCursor')) {
                $this->stmt->closeCursor();
            }
            $this->stmt = null;
        }
        $this->current_row = null;
        $this->all_rows = null;
        $this->eof = true;
    }

    /**
     * Magic getter for ADO recordset properties
     *
     * @param string $name Property name
     * @return mixed Property value
     */
    public function __get($name) {
        switch (strtoupper($name)) {
            case 'EOF':
                return $this->eof;

            case 'FIELDS':
                // Return a snapshot array of the current row.
                // Uses CaseArray for case-insensitive key access (Access ODBC returns varying case).
                // This is a copy, so $row = $rs->fields captures data before MoveNext().
                if (!$this->current_row) return [];
                return new CaseArray($this->current_row);

            case 'RECORDCOUNT':
                // Only available for scrollable cursors
                if ($this->scrollable) {
                    return count($this->all_rows);
                }
                return -1; // Unknown for forward-only cursors

            default:
                // For direct field access: $rs->fieldname
                if ($this->current_row && isset($this->current_row[$name])) {
                    return $this->current_row[$name];
                }
                return null;
        }
    }

    /**
     * Magic method call for compatibility with eof() and EOF() method calls
     *
     * Handles cases where code calls $rs->eof() or $rs->EOF() as a method
     * instead of accessing $rs->EOF as a property.
     *
     * @param string $name Method name
     * @param array $arguments Method arguments
     * @return mixed Method result
     * @throws \BadMethodCallException If method is not supported
     */
    public function __call($name, $arguments) {
        // Handle eof() and EOF() method calls as property access
        if (strtoupper($name) === 'EOF') {
            return $this->eof;
        }
        // ADO RecordCount is a property, but the ASP->PHP converter sometimes
        // emits it as a method call $rs->RecordCount(). Mirror the __get branch.
        if (strtoupper($name) === 'RECORDCOUNT') {
            return $this->scrollable ? count($this->all_rows) : -1;
        }
        throw new \BadMethodCallException("Method {$name} does not exist on RecordSet");
    }

    /**
     * Check if recordset is at end of file
     *
     * @return bool True if at EOF
     */
    public function isEOF() {
        return $this->eof;
    }

    /**
     * EOF as an explicit method — ADO-style code (and the ASP→PHP converter)
     * sometimes writes $rs->EOF() with parentheses instead of the $rs->EOF
     * property. Return the same value so both forms work. PHP method names are
     * case-insensitive, so this also covers $rs->eof(). (Was previously only
     * handled by __call(); an explicit method is clearer and can't be missed.)
     *
     * @return bool True if at end of file
     */
    public function EOF() {
        return $this->eof;
    }

    /**
     * Get all remaining rows as array (PDO-friendly method), in the same fetch modes as PDOStatement::fetchAll():
     * FETCH_ASSOC (default), FETCH_NUM, FETCH_BOTH, FETCH_OBJ, FETCH_COLUMN (with column index, default 0) and
     * FETCH_KEY_PAIR. Any other mode throws: a RecordSet never returns something else than was asked for.
     *
     * @param int $fetchMode PDO::FETCH_* (default FETCH_ASSOC)
     * @param mixed ...$args FETCH_COLUMN: the column index
     * @return array All rows in the requested form
     * @throws \InvalidArgumentException Unsupported fetch mode
     */
    public function fetchAll($fetchMode = PDO::FETCH_ASSOC, ...$args) {
        $fetchMode = self::controleerFetchMode($fetchMode, true);
        $rows = $this->alleRijen();
        if ($fetchMode === PDO::FETCH_KEY_PAIR) {
            $paren = [];
            foreach ($rows as $row) {
                $waarden = array_values($row);
                if (count($waarden) !== 2) {
                    throw new \InvalidArgumentException('RecordSet::fetchAll(PDO::FETCH_KEY_PAIR) vraagt precies twee kolommen, deze query geeft er ' . count($waarden));
                }
                $paren[$waarden[0]] = $waarden[1];
            }
            return $paren;
        }
        $kolom = (int) ($args[0] ?? 0);
        return array_map(fn ($row) => $this->vormRij($row, $fetchMode, $kolom), $rows);
    }

    /**
     * The fetch mode as PDO constant; an unsupported one throws instead of silently returning associative rows.
     *
     * @param mixed $fetchMode PDO::FETCH_*
     * @param bool $alle fetchAll (FETCH_KEY_PAIR allowed)
     * @return int
     */
    private static function controleerFetchMode($fetchMode, bool $alle): int {
        $fetchMode = (int) $fetchMode;
        if ($fetchMode === 0) { // PDO::FETCH_DEFAULT: the connection default, FETCH_ASSOC (Database::createPDOConnection)
            return PDO::FETCH_ASSOC;
        }
        $toegestaan = [PDO::FETCH_ASSOC, PDO::FETCH_NUM, PDO::FETCH_BOTH, PDO::FETCH_OBJ, PDO::FETCH_COLUMN];
        if ($alle) {
            $toegestaan[] = PDO::FETCH_KEY_PAIR;
        }
        if (!in_array($fetchMode, $toegestaan, true)) {
            throw new \InvalidArgumentException('RecordSet ondersteunt fetch mode ' . $fetchMode . ' niet; wel FETCH_ASSOC, FETCH_NUM, FETCH_BOTH, FETCH_OBJ, FETCH_COLUMN' . ($alle ? ' en FETCH_KEY_PAIR' : ''));
        }
        return $fetchMode;
    }

    /**
     * One row (associative, as RecordSet keeps it) in the requested fetch mode.
     *
     * @param array $row
     * @param int $fetchMode checked by controleerFetchMode()
     * @param int $kolom FETCH_COLUMN: column index
     * @return mixed
     */
    private function vormRij(array $row, int $fetchMode, int $kolom = 0) {
        switch ($fetchMode) {
            case PDO::FETCH_NUM:
                return array_values($row);
            case PDO::FETCH_BOTH:
                $beide = [];
                $i = 0;
                foreach ($row as $naam => $waarde) {
                    $beide[$naam] = $waarde;
                    $beide[$i++] = $waarde;
                }
                return $beide;
            case PDO::FETCH_OBJ:
                return (object) $row;
            case PDO::FETCH_COLUMN:
                $waarden = array_values($row);
                if (!array_key_exists($kolom, $waarden)) {
                    throw new \InvalidArgumentException('RecordSet: kolom ' . $kolom . ' bestaat niet, de query geeft ' . count($waarden) . ' kolom(men)');
                }
                return $waarden[$kolom];
            default:
                return $row;
        }
    }

    /**
     * All remaining rows, associative (scrollable: the whole set).
     *
     * @return array
     */
    private function alleRijen(): array {
        if ($this->scrollable) {
            return $this->all_rows;
        } else {
            // For forward-only, return remaining rows
            // If still in "before first row" state, advance to first row
            if ($this->position === -1 && !$this->eof) {
                $this->MoveNext();
            }
            $rows = array();
            while (!$this->eof) {
                $rows[] = $this->current_row;
                $this->MoveNext();
            }
            return $rows;
        }
    }

    /**
     * Get all remaining rows, ADO-style: indexed (field, row).
     *
     * ADO's rs.GetRows() returns array(field, row) and converted VBScript reads it
     * that way — arrBlokken(0, i) becomes $rows[0][$i]. This used to return
     * fetchAll() (row-major), so such code silently read fields as rows: no error,
     * just wrong values, and eventually a "Undefined array key"/type error deep in
     * the page. ColumnMajorArray is the same shape Cache::retrieve() hands back,
     * so both routes into converted code now agree.
     *
     * Row-major is still available: use fetchAll().
     *
     * @return ColumnMajorArray Columns keyed by name and by position, each holding a row-indexed array
     */
    public function GetRows() {
        return new ColumnMajorArray($this->fetchAll());
    }

    /**
     * Get current row as associative array (PDO-friendly method)
     *
     * @return array|false Current row or false if EOF
     */
    public function fetchAssoc() {
        return $this->current_row;
    }

    /**
     * IteratorAggregate: allow foreach iteration over current row fields.
     * Since $rs->fields returns $this for ArrayAccess chaining,
     * this makes foreach($rs->fields as $key => $value) work correctly.
     *
     * @return \ArrayIterator
     */
    public function getIterator(): \ArrayIterator {
        return new \ArrayIterator($this->current_row ?: []);
    }

    /**
     * Fetch the next row from the result set (PDO-compatible method)
     *
     * Returns the current row and then moves on (openRS already stands on row 1), in the fetch mode asked for:
     * FETCH_ASSOC (default), FETCH_NUM, FETCH_BOTH, FETCH_OBJ or FETCH_COLUMN (column 0). Any other mode throws.
     *
     * @param int $fetchMode The fetch mode (default: PDO::FETCH_ASSOC)
     * @return mixed Current row or false if EOF
     * @throws \InvalidArgumentException Unsupported fetch mode
     */
    public function fetch($fetchMode = PDO::FETCH_ASSOC) {
        $fetchMode = self::controleerFetchMode($fetchMode, false);
        if ($this->eof) {
            return false;
        }
        $row = $this->current_row;
        $this->MoveNext();
        return $this->vormRij($row, $fetchMode);
    }

    /**
     * One column of the current row, then moves on (as PDOStatement::fetchColumn()).
     *
     * @param int $column Column index (default 0)
     * @return mixed Value or false if EOF
     * @throws \InvalidArgumentException Column does not exist
     */
    public function fetchColumn($column = 0) {
        if ($this->eof) {
            return false;
        }
        $row = $this->current_row;
        $this->MoveNext();
        return $this->vormRij($row, PDO::FETCH_COLUMN, (int) $column);
    }

    // ArrayAccess implementation - allows $rs['fieldname'] syntax
    public function offsetExists($offset): bool {
        return $this->current_row && (isset($this->current_row[$offset]) || array_key_exists($offset, $this->current_row));
    }

    public function offsetGet($offset): mixed {
        if ($this->current_row) {
            // Try exact match first
            if (isset($this->current_row[$offset]) || array_key_exists($offset, $this->current_row)) {
                return $this->current_row[$offset];
            }
            // Case-insensitive fallback (Access ODBC returns field names in original case)
            if (is_string($offset)) {
                $lower = strtolower($offset);
                foreach ($this->current_row as $key => $value) {
                    if (strtolower((string) $key) === $lower) {
                        return $value;
                    }
                }
            }
        }
        return null;
    }

    public function offsetSet($offset, $value): void {
        // RecordSet is read-only
    }

    public function offsetUnset($offset): void {
        // RecordSet is read-only
    }

    /**
     * ADO-compatible `rs.Fields` collection for the CURRENT row.
     *
     * Converted VBScript iterates `foreach ($rs->Fields() as $fld) { $fld->name(); echo $fld; }`
     * (a Field collection), so each element is a RecordSetField exposing
     * `name()`/`value()`/`Name`/`Value` and stringifying to its value. Field
     * ACCESS by key (`$rs->Fields['col']`) keeps working via __get('FIELDS')
     * returning a CaseArray snapshot.
     *
     * @return RecordSetField[]
     */
    public function Fields() {
        $row = is_array($this->current_row) ? $this->current_row : [];
        $out = [];
        foreach ($row as $name => $value) {
            $out[] = new RecordSetField($name, $value);
        }
        return $out;
    }
}

/**
 * One column of the current row, as returned by RecordSet::Fields().
 * Mirrors an ADO Field object: `->name()` / `->Name` give the column name,
 * `->value()` / `->Value` the value, and string context (echo/concat) yields
 * the value — so converted `$fld->name()` and `echo $fld` both work.
 */
class RecordSetField {
    private $_name;
    private $_value;

    public function __construct($name, $value) {
        $this->_name = $name;
        $this->_value = $value;
    }

    public function name() { return $this->_name; }
    public function value() { return $this->_value; }

    public function __get($prop) {
        $u = strtoupper((string)$prop);
        if ($u === 'NAME') { return $this->_name; }
        if ($u === 'VALUE') { return $this->_value; }
        return null;
    }

    public function __toString() {
        return $this->_value === null ? '' : (string)$this->_value;
    }
}

/**
 * Open a recordset using PDO
 *
 * This function maintains compatibility with the ASP lib_openRS API
 * while using PDO underneath.
 *
 * @param RecordSet &$rs Reference to recordset variable (will be set)
 * @param string $sql SQL query to execute
 * @param PDO $conn PDO connection object
 * @param int $cursorType Cursor type (PDO::CURSOR_FWDONLY or PDO::CURSOR_SCROLL)
 * @return bool Success status
 */
function lib_openRS(&$rs, $sql, $conn, $cursorType = PDO::CURSOR_FWDONLY) {
    try {
        // Convert ADO cursor types to PDO if needed
        $scrollable = ($cursorType !== PDO::CURSOR_FWDONLY && $cursorType !== 0 && $cursorType !== 3);

        // Execute query (telt mee in de query-tellers van het request)
        $start = hrtime(true);
        $stmt = $conn->query($sql);
        \App\Library\Database::telQuery($start, (string) $sql);

        if ($stmt === false) {
            throw new \Exception("Query failed: " . implode(", ", $conn->errorInfo()));
        }

        // Wrap in RecordSet object
        $rs = new RecordSet($stmt, $scrollable);

        return true;

    } catch (\PDOException $e) {
        // Log error
        error_log("lib_openRS failed: " . $e->getMessage());
        error_log("SQL: " . $sql);

        // Re-throw for error handling
        throw $e;
    } catch (\Exception $e) {
        error_log("lib_openRS failed: " . $e->getMessage());
        throw $e;
    }
}

/**
 * Case-insensitive array snapshot for RecordSet fields.
 *
 * Behaves like a plain array (is_array, foreach, array_values, Str::toUtf8 all work)
 * but provides case-insensitive key access via ArrayAccess.
 */
class CaseArray extends \ArrayObject
{
    private array $lowerMap = [];

    public function __construct(array $data) {
        parent::__construct($data, \ArrayObject::ARRAY_AS_PROPS);
        foreach ($data as $k => $v) {
            $this->lowerMap[strtolower((string) $k)] = $k;
        }
    }

    public function offsetGet(mixed $offset): mixed {
        if (parent::offsetExists($offset)) {
            return parent::offsetGet($offset);
        }
        // ADO stond $rs->Fields(0) toe; rijen dragen alleen naamsleutels (ASSOC),
        // dus een numerieke index betekent hier "de n-de kolom". Dit gold al
        // voor forward-only recordsets en geldt nu overal, in plaats van alleen
        // op scrollbare sets die er FETCH_BOTH — en dus dubbel geheugen — voor
        // over hadden.
        if (is_int($offset) || (is_string($offset) && ctype_digit($offset))) {
            $values = array_values($this->getArrayCopy());
            return $values[(int) $offset] ?? null;
        }
        $real = $this->lowerMap[strtolower((string) $offset)] ?? null;
        return $real !== null ? parent::offsetGet($real) : null;
    }

    public function offsetExists(mixed $offset): bool {
        if (parent::offsetExists($offset) || isset($this->lowerMap[strtolower((string) $offset)])) {
            return true;
        }
        return (is_int($offset) || (is_string($offset) && ctype_digit($offset)))
            && (int) $offset < count($this->getArrayCopy());
    }
}
