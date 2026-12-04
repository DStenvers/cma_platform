<?php

declare(strict_types=1);

namespace App\Library;

/**
 * Table Helper Class
 *
 * Provides utilities for rendering HTML tables from various data sources
 */
class Table
{
    /**
     * Display a RecordSet as an HTML table
     *
     * @param RecordSet $rs The recordset to display
     * @param array $options Optional display options:
     *                       - 'id' => string: Table ID attribute
     *                       - 'class' => string: Table CSS class(es)
     *                       - 'cellspacing' => int: Cell spacing
     *                       - 'cellpadding' => int: Cell padding
     *                       - 'headerClass' => string: CSS class for header row
     *                       - 'evenClass' => string: CSS class for even rows
     *                       - 'oddClass' => string: CSS class for odd rows
     * @return string HTML table markup
     */
    public static function fromRecordset(RecordSet $rs, array $options = []): string
    {
        // Default options
        $id = $options['id'] ?? 'resultaat';
        $class = $options['class'] ?? 'filtering';
        $cellspacing = $options['cellspacing'] ?? 2;
        $cellpadding = $options['cellpadding'] ?? 4;
        $headerClass = $options['headerClass'] ?? '';
        $evenClass = $options['evenClass'] ?? 'even';
        $oddClass = $options['oddClass'] ?? 'odd';

        // Always a standard <lib-table> (filter, sort, export, sticky header), like every list in the CMA
        $html = '<lib-table><TABLE CELLSPACING="' . $cellspacing . '" CELLPADDING="' . $cellpadding . '"';
        if ($id) {
            $html .= ' id="' . htmlspecialchars($id) . '"';
        }
        if ($class) {
            $html .= ' class="' . htmlspecialchars($class) . '"';
        }
        $html .= '>';

        // First, collect all rows into an array so we can get column names
        // and iterate multiple times if needed
        $rows = [];
        $columnNames = [];
        $useNumericKeys = false;

        $isDebug = Application::get('omgeving', 'P') !== 'P';

        // Debug: Check initial EOF state
        if ($isDebug) {
            $debugInfo = '<!-- Table Debug: EOF=' . ($rs->EOF ? 'true' : 'false') . ' -->';
        }

        $loopCount = 0;
        while (!$rs->EOF) {
            $loopCount++;
            $row = $rs->fields;  // Use fields property for current row data
            // RecordSet::$fields returns a CaseArray (extends ArrayObject) for
            // case-insensitive column access, which is NOT is_array(), so the
            // checks below would silently drop every row ("0 records"). Normalise
            // to a plain array so array_keys()/is_array() work.
            if ($row instanceof \ArrayObject) {
                $row = $row->getArrayCopy();
            } elseif (!is_array($row) && $row instanceof \Traversable) {
                $row = iterator_to_array($row);
            }

            // Debug first row
            if ($isDebug && $loopCount === 1) {
                $debugInfo .= PHP_EOL . '<!-- First row type: ' . gettype($row) . ' -->';
                if (is_array($row)) {
                    $debugInfo .= PHP_EOL . '<!-- First row keys: ' . implode(', ', array_map(function($k) {
                        return '(' . gettype($k) . ')' . $k;
                    }, array_keys($row))) . ' -->';
                    $debugInfo .= PHP_EOL . '<!-- First row empty: ' . (empty($row) ? 'yes' : 'no') . ' -->';
                }
            }

            if (is_array($row) && !empty($row)) {
                // Get column names from first row
                if (empty($columnNames)) {
                    foreach ($row as $key => $value) {
                        // Check for string keys (column names)
                        if (is_string($key)) {
                            $columnNames[] = $key;
                        }
                    }
                    // If no string keys found, use numeric indices
                    if (empty($columnNames)) {
                        $useNumericKeys = true;
                        $columnNames = array_keys($row);
                    }
                }
                $rows[] = $row;
            }
            $rs->MoveNext();
        }

        if ($isDebug) {
            $debugInfo .= '<!-- Loop count: ' . $loopCount . ', Rows collected: ' . count($rows) . ', Columns: ' . count($columnNames) . ' -->';
            $html .= $debugInfo;
        }

        $types = [];
        foreach ($columnNames as $colName) {
            $types[$colName] = self::columnType(array_map(static function ($row) use ($colName) {
                return $row[$colName] ?? null;
            }, $rows));
        }

        // Output header row
        $html .= '<thead><TR valign="top"';
        if ($headerClass) {
            $html .= ' class="' . htmlspecialchars($headerClass) . '"';
        }
        $html .= '>';
        foreach ($columnNames as $idx => $colName) {
            $displayName = $useNumericKeys ? 'Column ' . ($idx + 1) : $colName;
            $type = $types[$colName] !== '' ? ' data-type="' . $types[$colName] . '"' : '';
            $html .= '<TH' . $type . '>' . htmlspecialchars((string)$displayName) . '</TH>';
        }
        $html .= '</TR></thead>';

        // Output data rows
        $html .= '<tbody>';
        $rowCount = 0;
        foreach ($rows as $row) {
            $rowCount++;
            $rowClass = ($rowCount % 2 == 0) ? $evenClass : $oddClass;
            $html .= '<TR valign="top"';
            if ($rowClass) {
                $html .= ' class="' . htmlspecialchars($rowClass) . '"';
            }
            $html .= '>';

            foreach ($columnNames as $colName) {
                $value = $row[$colName] ?? null;
                if (is_null($value)) {
                    $html .= '<TD>&nbsp;</TD>';
                } else {
                    $html .= '<TD>' . htmlspecialchars(self::displayValue((string)$value)) . '</TD>';
                }
            }

            $html .= '</TR>';
        }
        $html .= '</tbody></TABLE></lib-table>';
        $html .= '<br>' . $rowCount . ' record' . ($rowCount != 1 ? 's' : '') . '<br>&nbsp;';

        return $html;
    }

    /**
     * The parts of a date, time or date-time as a database returns it (2026-02-20, 09:30:00, 2026-02-20 09:30:00.000),
     * or null when the text is something else.
     *
     * @return array{date:string,time:string}|null date is '' for a bare time and for the year 1899 (Access stores a time
     *         without a date on 30-12-1899); time is '' for a bare date and for midnight behind a real date.
     */
    private static function dateParts(string $value): ?array
    {
        if (preg_match('/^(?:(\d{4})-(\d{2}-\d{2}))?(?:(?:^|[ T])(\d{2}:\d{2})(?::(\d{2})(?:\.\d+)?)?)?$/', $value, $m) !== 1 || $value === '') {
            return null;
        }
        $year = $m[1] ?? '';
        $time = $m[3] ?? '';
        $seconds = $m[4] ?? '';
        if ($time !== '' && $seconds !== '' && $seconds !== '00') {
            $time .= ':' . $seconds;
        }
        if ($year === '') {
            return ['date' => '', 'time' => $time];
        }
        if ($year === '1899') {
            return ['date' => '', 'time' => $time !== '' ? $time : '00:00'];
        }
        return ['date' => $year . '-' . $m[2], 'time' => $time === '00:00' ? '' : $time];
    }

    /** A cell as shown: a time without a date shows only the time, a date at midnight only the date. */
    private static function displayValue(string $value): string
    {
        $parts = self::dateParts($value);
        return $parts === null ? $value : trim($parts['date'] . ' ' . $parts['time']);
    }

    /**
     * The data-type of a column for lib-table, from its filled cells: date, time, datetime, number, or '' (text, or
     * nothing to judge by). A number with a leading zero (postcode, phone number) counts as text.
     *
     * @param list<mixed> $values
     */
    private static function columnType(array $values): string
    {
        $filled = 0;
        $dates = 0;
        $numbers = 0;
        $hasDate = false;
        $hasTime = false;
        $hasDateTime = false;
        foreach ($values as $value) {
            $value = $value === null ? '' : (string)$value;
            if ($value === '') {
                continue;
            }
            $filled++;
            $parts = self::dateParts($value);
            if ($parts !== null) {
                $dates++;
                $hasDate = $hasDate || $parts['date'] !== '';
                $hasTime = $hasTime || $parts['date'] === '';
                $hasDateTime = $hasDateTime || ($parts['date'] !== '' && $parts['time'] !== '');
            } elseif (preg_match('/^-?(?:0|[1-9]\d*)(?:\.\d+)?$/', $value) === 1) {
                $numbers++;
            }
        }
        if ($filled === 0) {
            return '';
        }
        if ($numbers === $filled) {
            return 'number';
        }
        if ($dates !== $filled) {
            return '';
        }
        if (!$hasDate) {
            return 'time';
        }
        return $hasDateTime || $hasTime ? 'datetime' : 'date';
    }

    /**
     * Display an array as an HTML table
     *
     * @param array $data Array of associative arrays (rows)
     * @param array $options Optional display options (same as fromRecordset)
     * @return string HTML table markup
     */
    public static function fromArray(array $data, array $options = []): string
    {
        // Default options
        $id = $options['id'] ?? 'resultaat';
        $class = $options['class'] ?? 'filtering';
        $cellspacing = $options['cellspacing'] ?? 2;
        $cellpadding = $options['cellpadding'] ?? 4;
        $headerClass = $options['headerClass'] ?? '';
        $evenClass = $options['evenClass'] ?? 'even';
        $oddClass = $options['oddClass'] ?? 'odd';

        $html = '<TABLE CELLSPACING="' . $cellspacing . '" CELLPADDING="' . $cellpadding . '"';
        if ($id) {
            $html .= ' id="' . htmlspecialchars($id) . '"';
        }
        if ($class) {
            $html .= ' class="' . htmlspecialchars($class) . '"';
        }
        $html .= '>';

        // Get column names from first row
        $columnNames = [];
        if (!empty($data) && is_array($data[0])) {
            foreach ($data[0] as $key => $value) {
                if (is_string($key)) {
                    $columnNames[] = $key;
                }
            }
        }

        // Output header row
        $html .= '<thead><TR valign="top"';
        if ($headerClass) {
            $html .= ' class="' . htmlspecialchars($headerClass) . '"';
        }
        $html .= '>';
        foreach ($columnNames as $colName) {
            $html .= '<TH>' . htmlspecialchars($colName) . '</TH>';
        }
        $html .= '</TR></thead>';

        // Output data rows
        $html .= '<tbody>';
        $rowCount = 0;
        foreach ($data as $row) {
            $rowCount++;
            $rowClass = ($rowCount % 2 == 0) ? $evenClass : $oddClass;
            $html .= '<TR valign="top"';
            if ($rowClass) {
                $html .= ' class="' . htmlspecialchars($rowClass) . '"';
            }
            $html .= '>';

            if (is_array($row)) {
                foreach ($columnNames as $colName) {
                    $value = $row[$colName] ?? null;
                    if (is_null($value)) {
                        $html .= '<TD>&nbsp;</TD>';
                    } else {
                        $html .= '<TD>' . htmlspecialchars((string)$value) . '</TD>';
                    }
                }
            }

            $html .= '</TR>';
        }
        $html .= '</tbody></TABLE></lib-table>';
        $html .= '<br>' . $rowCount . ' record' . ($rowCount != 1 ? 's' : '') . '<br>&nbsp;';

        return $html;
    }
}
