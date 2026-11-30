<?php
/**
 * SQL tokenizer: cuts a SQL text into tokens (words, quoted names, strings, numbers, date literals, operators, punctuation).
 *
 * Part of the SQL processor (Cma\Sql): SqlTokenizer -> SqlSelectParser -> SqlSelect (the model) -> SqlRenderer (per dialect).
 * Comments are dropped. Text inside a string literal or a [bracketed name] is never mistaken for a keyword or an operator, which is
 * exactly what a regular expression over the raw text cannot guarantee.
 *
 * @package Cma\Sql
 */

declare(strict_types=1);

namespace Cma\Sql;

/** SQL that cannot be processed (syntax error, or a construct the processor does not support). */
class SqlParseException extends \RuntimeException
{
    /** Where in the SQL text (character position, 0-based) the problem was found; null when not known. */
    public ?int $position = null;

    /** What kind of problem: 'syntax', 'empty_operand' (a comparison with nothing to compare to), 'empty_in_list' (`IN ()`). */
    public string $reason = 'syntax';

    public function __construct(string $message, ?int $position = null, string $reason = 'syntax')
    {
        parent::__construct($message);
        $this->position = $position;
        $this->reason = $reason;
    }
}

final class SqlToken
{
    public const WORD = 'word';       // select, tblKlant, TOP, ...
    public const QIDENT = 'qident';   // [Order Details], "name", `name`
    public const STRING = 'string';   // 'text' (value without the quotes, '' unescaped)
    public const DQSTRING = 'dqstring'; // "text": a string in Access, a name in ANSI SQL; the parser decides by position
    public const NUMBER = 'number';
    public const DATE = 'date';       // #11/28/2026# (value as written, without #)
    public const PARAM = 'param';     // @name, :name, ?
    public const OP = 'op';           // = <> <= >= < > + - * / % & ||
    public const PUNCT = 'punct';     // ( ) , . ;
    public const EOF = 'eof';

    public string $type;
    public string $value;
    public int $pos;

    public function __construct(string $type, string $value, int $pos)
    {
        $this->type = $type;
        $this->value = $value;
        $this->pos = $pos;
    }

    /** Is this a word equal to $kw (case-insensitive)? */
    public function isWord(string $kw): bool
    {
        return $this->type === self::WORD && strcasecmp($this->value, $kw) === 0;
    }

    public function is(string $type, string $value): bool
    {
        return $this->type === $type && $this->value === $value;
    }
}

final class SqlTokenizer
{
    /**
     * @param bool $ansiQuotes "double quotes" are names (SQLite, PostgreSQL, ANSI) instead of strings (Access)
     * @return SqlToken[] ends with an EOF token
     * @throws SqlParseException on an unterminated string, name or comment
     */
    public static function tokenize(string $sql, bool $ansiQuotes = false): array
    {
        $tokens = [];
        $n = strlen($sql);
        $i = 0;
        while ($i < $n) {
            $c = $sql[$i];

            if (ctype_space($c)) {
                $i++;
                continue;
            }
            // comments
            if ($c === '-' && ($sql[$i + 1] ?? '') === '-') {
                $e = strpos($sql, "\n", $i);
                $i = $e === false ? $n : $e + 1;
                continue;
            }
            if ($c === '/' && ($sql[$i + 1] ?? '') === '*') {
                $e = strpos($sql, '*/', $i + 2);
                if ($e === false) {
                    throw new SqlParseException('Opmerking /* is niet afgesloten', $i);
                }
                $i = $e + 2;
                continue;
            }
            // 'string' with '' as an escaped quote
            if ($c === "'") {
                [$val, $i2] = self::quoted($sql, $i, "'", 'Tekst tussen apostrofs is niet afgesloten');
                $tokens[] = new SqlToken(SqlToken::STRING, $val, $i);
                $i = $i2;
                continue;
            }
            if ($c === '"') {
                [$val, $i2] = self::quoted($sql, $i, '"', 'Tekst tussen aanhalingstekens is niet afgesloten');
                $tokens[] = new SqlToken($ansiQuotes ? SqlToken::QIDENT : SqlToken::DQSTRING, $val, $i);
                $i = $i2;
                continue;
            }
            if ($c === '`') {
                [$val, $i2] = self::quoted($sql, $i, '`', 'Naam tussen backticks is niet afgesloten');
                $tokens[] = new SqlToken(SqlToken::QIDENT, $val, $i);
                $i = $i2;
                continue;
            }
            // [bracketed name] ("]]" is a literal bracket)
            if ($c === '[') {
                $val = '';
                $j = $i + 1;
                while (true) {
                    if ($j >= $n) {
                        throw new SqlParseException('Naam tussen blokhaken is niet afgesloten', $i);
                    }
                    if ($sql[$j] === ']') {
                        if (($sql[$j + 1] ?? '') === ']') {
                            $val .= ']';
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    $val .= $sql[$j];
                    $j++;
                }
                $tokens[] = new SqlToken(SqlToken::QIDENT, $val, $i);
                $i = $j + 1;
                continue;
            }
            // #date# (Access)
            if ($c === '#') {
                $e = strpos($sql, '#', $i + 1);
                if ($e === false) {
                    throw new SqlParseException('Datum tussen # is niet afgesloten', $i);
                }
                $tokens[] = new SqlToken(SqlToken::DATE, trim(substr($sql, $i + 1, $e - $i - 1)), $i);
                $i = $e + 1;
                continue;
            }
            // numbers: 12, 12.5, .5, 1e3
            if (ctype_digit($c) || ($c === '.' && ctype_digit($sql[$i + 1] ?? ''))) {
                if (preg_match('/\G(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?/', $sql, $m, 0, $i)) {
                    $tokens[] = new SqlToken(SqlToken::NUMBER, $m[0], $i);
                    $i += strlen($m[0]);
                    continue;
                }
            }
            // words (also non-ASCII letters)
            if (preg_match('/\G[\p{L}_][\p{L}\p{N}_$]*/u', $sql, $m, 0, $i)) {
                $tokens[] = new SqlToken(SqlToken::WORD, $m[0], $i);
                $i += strlen($m[0]);
                continue;
            }
            // parameters
            if (($c === '@' || $c === ':') && preg_match('/\G[@:][\p{L}_][\p{L}\p{N}_]*/u', $sql, $m, 0, $i)) {
                $tokens[] = new SqlToken(SqlToken::PARAM, $m[0], $i);
                $i += strlen($m[0]);
                continue;
            }
            if ($c === '?') {
                $tokens[] = new SqlToken(SqlToken::PARAM, '?', $i);
                $i++;
                continue;
            }
            // operators
            $two = substr($sql, $i, 2);
            if (in_array($two, ['<=', '>=', '<>', '!=', '||', '=<', '=>'], true)) {
                // != is <>, and =< / => are <= / >= (Access and VBScript accept them, other databases do not)
                $tokens[] = new SqlToken(SqlToken::OP, ['!=' => '<>', '=<' => '<=', '=>' => '>='][$two] ?? $two, $i);
                $i += 2;
                continue;
            }
            if (strpos('=<>+-*/%&', $c) !== false) {
                $tokens[] = new SqlToken(SqlToken::OP, $c, $i);
                $i++;
                continue;
            }
            if (strpos('(),.;', $c) !== false) {
                $tokens[] = new SqlToken(SqlToken::PUNCT, $c, $i);
                $i++;
                continue;
            }
            throw new SqlParseException("Onverwacht teken '" . $c . "' op positie " . $i . ($c === '$' ? ' (een niet-ingevulde PHP-variabele?)' : ''), $i);
        }
        $tokens[] = new SqlToken(SqlToken::EOF, '', $n);
        return $tokens;
    }

    /** @return array{0:string,1:int} the text between the quotes (doubled quote unescaped) and the position after the closing quote */
    private static function quoted(string $sql, int $start, string $q, string $error): array
    {
        $n = strlen($sql);
        $val = '';
        $j = $start + 1;
        while (true) {
            if ($j >= $n) {
                throw new SqlParseException($error, $start);
            }
            if ($sql[$j] === $q) {
                if (($sql[$j + 1] ?? '') === $q) {
                    $val .= $q;
                    $j += 2;
                    continue;
                }
                return [$val, $j + 1];
            }
            $val .= $sql[$j];
            $j++;
        }
    }
}
