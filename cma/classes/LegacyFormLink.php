<?php

declare(strict_types=1);

namespace Cma;

/**
 * LegacyFormLink — the old link shape with a numeric form id, turned into the canonical form URL.
 *
 *     default.asp?FormID=64&ID=7&parentID=2   ->   /cma/form/<formname>/7?parentID=2
 *     details.php?ID=7&FormID=64              ->   /cma/form/<formname>/7
 *
 * The canonical shape is the one cma/assets/js/url-manager.js builds (`/cma/form/<form>[/<recordId>]`); IIS rewrites it to `main.php?page=form.php&form=…`.
 * Every other parameter of the old link (parentID, parentField, popup, New, copy, view, filter, …) is kept as the query string.
 *
 * Pure: the request parameters and a FormIdResolver go in, a status and a URL come out; the entrance (main.php, default.php) does the redirect.
 * The target is built only from the CMA base path, the form name from the registry (percent-encoded) and re-encoded parameters: there is no way to
 * point it at another host, so it is no open redirect.
 */
final class LegacyFormLink
{
    public const NONE = 'none';         // not a legacy link: handle the request as before
    public const REDIRECT = 'redirect'; // `url` is the canonical form URL
    public const UNKNOWN = 'unknown';   // a legacy link whose id no form has: answer 404

    /**
     * @param array<string,mixed> $query the query parameters ($_GET)
     * @return array{status:string,url:string,id:int}
     */
    public static function resolve(array $query, FormIdResolver $resolver, string $base = '/cma'): array
    {
        $none = ['status' => self::NONE, 'url' => '', 'id' => 0];

        $idRaw = self::value($query, 'formid');
        if ($idRaw === null) {
            return $none;
        }
        // A form name, a popup (then FormID is the parent record) or another page: FormID is not a form id here
        if ((string) (self::value($query, 'form') ?? '') !== '' || (string) (self::value($query, 'popup') ?? '') !== '') {
            return $none;
        }
        $page = self::value($query, 'page');
        if ($page !== null && !in_array(strtolower((string) $page), ['', 'form.php'], true)) {
            return $none;
        }
        $id = FormIdResolver::parseId($idRaw);
        if ($id === null) {
            return $none;
        }

        $name = $resolver->nameFor($id);
        if ($name === null) {
            return ['status' => self::UNKNOWN, 'url' => '', 'id' => $id];
        }

        $record = '';
        foreach (['id'] as $key) {
            $v = self::value($query, $key);
            if (is_string($v) && $v !== '') {
                $record = (string) preg_replace('/[^a-zA-Z0-9\-_{}]/', '', $v);
            }
        }

        $rest = [];
        foreach ($query as $k => $v) {
            $lower = strtolower((string) $k);
            if ($lower === 'formid' || $lower === 'id' || ($lower === 'page' && $page !== null)) {
                continue;
            }
            $rest[$k] = $v;
        }

        $url = rtrim($base, '/') . '/form/' . rawurlencode($name) . ($record !== '' ? '/' . rawurlencode($record) : '')
            . ($rest !== [] ? '?' . http_build_query($rest) : '');
        return ['status' => self::REDIRECT, 'url' => $url, 'id' => $id];
    }

    /**
     * The answer for a resolve() result: a 302 to the canonical URL, or a 404 with a reason. 302 and not 301: the mapping id -> name lives in the form
     * definitions (sourceFormId), and a form can be renamed; a browser or a bookmark manager must not cache the target for good.
     *
     * @param array{status:string,url:string,id:int} $result
     * @return array{code:int,location:string,message:string}|null null = not a legacy link
     */
    public static function response(array $result): ?array
    {
        if ($result['status'] === self::REDIRECT) {
            return ['code' => 302, 'location' => $result['url'], 'message' => ''];
        }
        if ($result['status'] === self::UNKNOWN) {
            return ['code' => 404, 'location' => '', 'message' => 'Het formulier met id ' . $result['id'] . ' bestaat niet (meer). De link is verouderd.'];
        }
        return null;
    }

    /**
     * The entrance (main.php, default.php): a legacy link with a numeric form id is answered here (redirect or 404) and the script ends; any other request
     * continues. Call it after the login check.
     */
    public static function redirectIfLegacy(): void
    {
        $result = self::resolve($_GET, FormIdResolver::forSite());
        $answer = self::response($result);
        if ($answer === null) {
            return;
        }
        if ($answer['code'] === 302) {
            header('Location: ' . $answer['location'], true, 302);
            exit;
        }
        FormIdResolver::logUnknown((string) $result['id']);
        http_response_code(404);
        header('Cache-Control: no-store');
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="nl"><head><meta charset="utf-8"><title>Formulier niet gevonden</title></head><body style="font-family:sans-serif;padding:40px">'
            . '<h1 style="font-size:20px">Formulier niet gevonden</h1><p>' . htmlspecialchars($answer['message'], ENT_QUOTES, 'UTF-8')
            . '</p><p><a href="/cma/">Naar de CMA</a></p></body></html>';
        exit;
    }

    /** The value of a parameter, whatever its case (the old links wrote FormID, formID and formid). */
    private static function value(array $query, string $key): mixed
    {
        foreach ($query as $k => $v) {
            if (strcasecmp((string) $k, $key) === 0) {
                return $v;
            }
        }
        return null;
    }
}
