<?php

declare(strict_types=1);

namespace Cma;

use Cma\Services\Logger;

/**
 * FormIdResolver — the one place where a numeric (legacy) form id becomes a JSON form name.
 *
 * The CMA works with form NAMES. The numeric id (`sourceFormId`, the id the old ASP repository gave a form) still arrives from outside: external links
 * (`default.asp?FormID=64&ID=7` behind the "Wijzig in CMA" button of the public site, mails, CMA monitoring notifications, bookmarks) and clients of the
 * `api/form_*.php` endpoints. Everything that receives such an id turns it into a name here, once, at the entrance; from there the service code only
 * knows names, and the per-form rights check runs on the name.
 *
 * The source of the mapping is JsonFormLoader::getFormNameBySourceId() (which caches the registry); a test gives its own lookup.
 *
 * An unknown, empty, negative, zero, non-numeric or absurdly large id gives null here, never a guess: the caller answers 404 with a reason.
 */
final class FormIdResolver
{
    /** The biggest id accepted: a 32-bit signed integer. A form id has a handful of digits; anything longer is not an id. */
    public const MAX_ID = 2147483647;

    /** @var array<int,string|null> */
    private array $memo = [];

    /** @param \Closure(int):?string|null $lookup id => form name; null = the form registry (JsonFormLoader::getFormNameBySourceId) */
    public function __construct(private Context $context, private ?\Closure $lookup = null)
    {
    }

    /** The resolver of this request (one per context, so the registry is asked once per id). */
    public static function forSite(?Context $context = null): self
    {
        return ($context ?? Context::current())->service(self::class);
    }

    /**
     * The id in a raw request value: a positive whole number of at most 10 digits (surrounding spaces are ignored), or null. '12abc', '1.5', '-3', '0',
     * '', ' ', an array and 99999999999 are not ids.
     */
    public static function parseId(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw >= 1 && $raw <= self::MAX_ID ? $raw : null;
        }
        if (!is_string($raw)) {
            return null;
        }
        $raw = trim($raw);
        if ($raw === '' || !ctype_digit($raw) || strlen($raw) > 10) {
            return null;
        }
        $id = (int) $raw;
        return $id >= 1 && $id <= self::MAX_ID ? $id : null;
    }

    /** The JSON form name for a numeric id, or null when the value is no id or no form has that id. */
    public function nameFor(mixed $raw): ?string
    {
        $id = self::parseId($raw);
        if ($id === null) {
            return null;
        }
        if (!array_key_exists($id, $this->memo)) {
            $name = $this->lookup !== null ? ($this->lookup)($id) : JsonFormLoader::getFormNameBySourceId($id);
            $this->memo[$id] = is_string($name) && $name !== '' ? $name : null;
        }
        return $this->memo[$id];
    }

    /**
     * The form of an API request that may carry a numeric id (`formId=123`) or a name (`formName=...`). A name always wins and is returned as it is
     * (the caller checks it and the rights on it, as before). Without a name the id is translated.
     *
     * @return array{name:string,status:int,error:string} status 0 = ok; 400 = neither a name nor a (valid) id; 404 = a valid id that no form has
     */
    public function forApi(mixed $rawId, string $name): array
    {
        if ($name !== '') {
            return ['name' => $name, 'status' => 0, 'error' => ''];
        }
        if ($rawId === null || $rawId === '' || $rawId === 0 || $rawId === '0') {
            return ['name' => '', 'status' => 400, 'error' => 'formId of formName is verplicht'];
        }
        if (self::parseId($rawId) === null) {
            return ['name' => '', 'status' => 400, 'error' => 'Ongeldig formulier-id: een positief geheel getal is verplicht'];
        }
        $resolved = $this->nameFor($rawId);
        if ($resolved === null) {
            self::logUnknown((string) self::parseId($rawId));
            return ['name' => '', 'status' => 404, 'error' => 'Onbekend formulier-id ' . self::parseId($rawId)];
        }
        return ['name' => $resolved, 'status' => 0, 'error' => ''];
    }

    /**
     * The form name of an API request, or the request is answered here and ends: a name is returned as it is; a valid id is translated; an id no form
     * has gives 404 and a malformed id 400, both as JSON with a `code` ('unknown_form_id' / 'invalid_form_id') and a reason, and the script ends.
     * Without a name and without an id it returns '' (the caller has its own "form is required" message), or answers 400 when $required.
     */
    public function nameOrExit(mixed $rawId, string $name, bool $required = false): string
    {
        $idGiven = !($rawId === null || $rawId === '' || $rawId === 0 || $rawId === '0');
        if ($name === '' && !$idGiven && !$required) {
            return '';
        }
        $r = $this->forApi($rawId, $name);
        if ($r['status'] !== 0) {
            self::answer($r['status'], $r['error']);
        }
        return $r['name'];
    }

    /** @return never */
    private static function answer(int $status, string $error): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => $error, 'code' => $status === 404 ? 'unknown_form_id' : 'invalid_form_id'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /** One line in the CMA log for an id that no form has: external links to forms that were renamed or removed show up here. */
    public static function logUnknown(string $id): void
    {
        try {
            Logger::warning('Onbekend formulier-id', ['formId' => $id, 'uri' => (string) ($_SERVER['REQUEST_URI'] ?? '')]);
        } catch (\Throwable $e) {
            // logging must never break the answer
        }
    }
}
