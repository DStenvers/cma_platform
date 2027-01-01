<?php

declare(strict_types=1);

namespace Cma\Services;

use App\Library\Application;
use App\Library\Database;
use App\Library\SQL;

/**
 * An unknown URL may still lead somewhere: a marketing URL (form marketingurl,
 * tblCMAMarketingUrl: Dir -> Page) or the value of a "directory" field
 * (DirectoryUrlService), in that order. A site's 404.php asks this through
 * cma/notfound_lookup.inc before it shows the 404 page.
 */
class NotFoundLookup
{
    private const MAX_LENGTE = 200;

    /** @return array{redirect?:string, content?:string}|null null: nothing known, show the 404 page */
    public static function find(string $path): ?array
    {
        $path = trim(rawurldecode((string) strtok($path, '?')), '/ ');
        if ($path === '' || strlen($path) > self::MAX_LENGTE || preg_match('/[\x00-\x1f]/', $path)) {
            return null;
        }
        $page = self::marketingUrl($path);
        if ($page !== null) {
            return self::isSamePath($page, $path) ? null : ['redirect' => $page];
        }
        $content = DirectoryUrlService::resolve($path);
        if ($content === null || trim($content) === '') {
            return null;
        }
        $content = trim($content);
        if (!self::isUrl($content)) {
            return ['content' => $content];
        }
        return self::isSamePath($content, $path) ? null : ['redirect' => $content];
    }

    /** The address a marketing URL points to; the full path wins over its last segment. */
    private static function marketingUrl(string $path): ?string
    {
        foreach (array_unique([$path, basename($path)]) as $dir) {
            $varianten = implode(',', array_map(static fn(string $v): string => SQL::postString(strtolower($v)), [$dir, '/' . $dir, $dir . '/', '/' . $dir . '/']));
            $page = self::target((string) Database::getFieldValue('data', 'SELECT Page FROM tblCMAMarketingUrl WHERE LCASE(RTRIM(Dir)) IN (' . $varianten . ')', 'Page'));
            if ($page !== '') {
                return $page;
            }
        }
        return null;
    }

    /**
     * What the user typed as target, as a usable address: without a scheme it is a path on this site.
     * The site's own domain ($domein, default Application 'site_domein'; with or without www.) goes, so a
     * test copy of the site stays on itself. Other domains and subdomains are left alone.
     */
    public static function target(string $page, ?string $domein = null): string
    {
        $page = trim((string) preg_replace('/[\x00-\x1f]/', '', $page));
        $page = str_replace(' ', '%20', $page);
        $domein = (string) preg_replace('~^www\.~i', '', trim($domein ?? (string) Application::get('site_domein', '')));
        if ($domein !== '' && preg_match('~^(?:https?://)?(?:www\.)?' . preg_quote($domein, '~') . '(?=[/?#]|$)/*(.*)$~i', $page, $m)) {
            return '/' . $m[1];
        }
        if ($page === '' || self::isUrl($page)) {
            return $page;
        }
        return (preg_match('/^www\./i', $page) ? 'https://' : '/') . $page;
    }

    /** A template that is only an address is a redirect; anything else is a page. */
    public static function isUrl(string $s): bool
    {
        return preg_match('~^(https?://|/)\S*$~i', $s) === 1;
    }

    /** Would the redirect land on the same unknown address again? */
    public static function isSamePath(string $url, string $path, ?string $host = null): bool
    {
        $doel = parse_url($url);
        if ($doel === false || isset($doel['query'])) {
            return false;
        }
        $host = strtolower($host ?? (string) ($_SERVER['HTTP_HOST'] ?? ''));
        $doelHost = strtolower(($doel['host'] ?? '') . (isset($doel['port']) ? ':' . $doel['port'] : ''));
        return ($doelHost === '' || $doelHost === $host) && strcasecmp(trim(rawurldecode($doel['path'] ?? ''), '/ '), $path) === 0;
    }

    /** Sends the answer for $path; false when there is none. */
    public static function respond(string $path): bool
    {
        $hit = self::find($path);
        if ($hit === null) {
            return false;
        }
        if (isset($hit['redirect'])) {
            header('Location: ' . $hit['redirect'], true, 302);
            return true;
        }
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        echo $hit['content'];
        return true;
    }
}
