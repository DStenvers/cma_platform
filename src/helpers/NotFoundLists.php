<?php

declare(strict_types=1);

namespace App\Library;

/**
 * The two beheerlijsten of the 404 overview: hack attempts and ignored 404s.
 *
 * The 404 log mixes three kinds of misses: real broken links (worth fixing),
 * scanners probing for /wp-login.php or /.env (hack attempts), and known misses
 * that are not worth chasing (an old link in an external newsletter). Only the
 * first kind belongs in "Meest gemiste URLs" and in the daily digest. A path
 * that matches a pattern on one of these lists is counted separately instead.
 *
 * Stored per site in data/notfound_lists.json (the Installer never touches
 * data/). A pattern is matched against the PATH of the requested URL, case-
 * insensitively and against the whole path; `*` matches any run of characters.
 * Without `*` a pattern is one exact path.
 */
final class NotFoundLists
{
    public const HACK = 'hack';
    public const IGNORE = 'genegeerd';

    /** Labels for the UI, in display order. */
    public const LABELS = [
        self::HACK   => 'Hackpogingen',
        self::IGNORE => "Genegeerde 404's",
    ];

    /**
     * Paths scanners ask for on any site; offered once, to an (almost) empty
     * hack list, and merged into an existing list by mergeDefaults().
     *
     * Only paths that never exist on a site of ours. A bare `*.php` is far too
     * broad (real pages end in .php); known script names are listed one by one.
     * `/.well-known` is deliberately absent: browsers ask for it all day.
     */
    public const DEFAULT_HACK = [
        // WordPress
        '/wp-*', '/xmlrpc.php', '/wordpress*', '/wp/*', '*/wp-includes/*', '*/wp-content/*', '*/wp-admin/*',
        // Environment files and dotfiles
        '*.env', '/.env*', '/.git*', '*/.git/*', '/.svn*', '*/.svn/*', '/.hg*', '/.aws*', '/.ssh*', '/.docker*',
        '/.vscode*', '/.idea*', '/.ds_store', '/.htaccess', '/.htpasswd', '/.npmrc', '/.bash_history',
        '/.kube*', '/id_rsa*', '/authorized_keys',
        // Backups and dumps
        '*.bak', '*.old', '*.orig', '*.swp', '*~', '*.sql', '*.sql.gz', '/backup/*', '/backup.*', '/dump.*',
        // Known scanner and web-shell scripts
        '/phpinfo.php', '/info.php', '/test.php', '/pi.php', '/shell.php', '/c99.php', '/r57.php',
        '/wso.php', '/cmd.php', '/eval.php', '/backdoor*', '/alfa*.php', '/adminfuns.php',
        '/wp_filemanager.php', '/this_is_a_new_hello_world*',
        // Configuration and secrets
        '/config.json', '/config.yml', '/config.yaml', '/secrets.*', '/credentials.*', '/appsettings*.json',
        '/composer.json', '/composer.lock', '/package.json',
        // Server scripts and traversal
        '/cgi-bin*', '*/../*', '*%2e%2e*', '*..%2f*',
        // Appliances, mail and VPN gateways
        '/owa/*', '/ecp/*', '/autodiscover*', '/remote/login*', '/+cscoe+*', '/global-protect*',
        '/dana-na*', '/sslvpn*', '/mgmt/*', '/vpn/*',
        // Java and devops endpoints
        '/actuator*', '/jolokia*', '/solr/*', '/struts/*', '/jenkins/*', '/manager/html*', '/console/*',
        '/druid/*', '/nacos/*', '/jmx-console*', '/web-console*', '/invoker*', '/server-status*',
        '/server-info*', '/telescope/*', '/_ignition*',
        // PHP frameworks and dependencies
        '/vendor/*', '/laravel*', '/storage/logs*', '/artisan', '/_profiler*',
        '/app_dev.php*', '/phpunit*',
        // Database tools
        '/phpmyadmin*', '/pma*', '/myadmin*', '/mysql/*', '/sqladmin*', '/adminer*', '/dbadmin*',
        // Other CMSs
        '/administrator/*', '/joomla*', '/drupal*', '/typo3*', '/sites/default/files*', '/magento*',
        '/bitrix*', '/changelog.txt', '/readme.html', '/license.txt',
        // Editors and uploaders
        '/fckeditor*', '/ckfinder*', '/elfinder*', '/filemanager*', '/kcfinder*', '/uploadify*',
        '/jquery-file-upload*',
        // Routers and IoT
        '/boaform*', '/gponform*', '/hnap1*', '/setup.cgi', '/login.cgi',
    ];

    /** The default list may be added while the hack list holds no more than this. */
    public const DEFAULTS_MAX_EXISTING = 2;

    private string $file;

    /** @var array<string, list<array{patroon:string, toegevoegd:string, door:string}>>|null */
    private ?array $lists = null;

    /** @var array<string, string> path => list, per instance (dashboard classifies thousands of lines) */
    private array $classified = [];

    public function __construct(string $file)
    {
        $this->file = $file;
    }

    /** The lists of the site in $siteRoot (data/notfound_lists.json). */
    public static function forSite(string $siteRoot): self
    {
        return new self(rtrim($siteRoot, '/\\') . '/data/notfound_lists.json');
    }

    /** @return array<string, list<array{patroon:string, toegevoegd:string, door:string}>> */
    public function all(): array
    {
        if ($this->lists !== null) {
            return $this->lists;
        }
        $lists = [self::HACK => [], self::IGNORE => []];
        if (is_file($this->file)) {
            $data = json_decode((string) file_get_contents($this->file), true);
            if (is_array($data)) {
                foreach (array_keys($lists) as $list) {
                    foreach ((array) ($data[$list] ?? []) as $entry) {
                        if (is_array($entry) && trim((string) ($entry['patroon'] ?? '')) !== '') {
                            $lists[$list][] = [
                                'patroon'    => (string) $entry['patroon'],
                                'toegevoegd' => (string) ($entry['toegevoegd'] ?? ''),
                                'door'       => (string) ($entry['door'] ?? ''),
                            ];
                        }
                    }
                }
            }
        }
        return $this->lists = $lists;
    }

    public static function isList(string $list): bool
    {
        return isset(self::LABELS[$list]);
    }

    /**
     * A pattern as it is stored: trimmed, a full URL reduced to its path (the
     * log holds full URLs, the lists match paths), repeated slashes collapsed as
     * in pathOf(), and with a leading slash. Every path starts with one, so
     * `wp-login.php` without it would never match anything.
     */
    public static function normalize(string $pattern): string
    {
        $pattern = trim($pattern);
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $pattern)) {
            return self::pathOf($pattern);
        }
        if ($pattern !== '' && $pattern[0] !== '/' && $pattern[0] !== '*') {
            $pattern = '/' . $pattern;
        }
        return (string) preg_replace('#/{2,}#', '/', $pattern);
    }

    /**
     * The path a log line is grouped and matched on: the requested URL without
     * host, query and fragment, '(onbekend)' when empty. Repeated slashes count as
     * one: scanners ask for `//wp-login.php`, which parse_url() reads as a host.
     */
    public static function pathOf(string $url): string
    {
        if ($url === '') {
            return '(onbekend)';
        }
        $path = (string) preg_replace(['#^[a-z][a-z0-9+.-]*://[^/?\#]*#i', '#[?\#].*$#s', '#/{2,}#'], ['', '', '/'], $url);
        return $path !== '' ? $path : '/';
    }

    /**
     * The paths in the log with their number of lines.
     *
     * @param iterable<string> $lines JSON lines of the 404 log
     * @return array<string,int> path => number of lines
     */
    public static function pathCounts(iterable $lines): array
    {
        $counts = [];
        foreach ($lines as $line) {
            $entry = json_decode(trim((string) $line), true);
            if (!is_array($entry)) {
                continue;
            }
            $path = self::pathOf((string) ($entry['url'] ?? ''));
            $counts[$path] = ($counts[$path] ?? 0) + 1;
        }
        return $counts;
    }

    /**
     * The real misses among $counts (pathCounts()): the paths on no list. Taken
     * before and after a change of the lists, the difference is what moved out of
     * or back to "Gemist".
     *
     * @param array<string,int> $counts
     * @return array<string,int>
     */
    public function missed(array $counts): array
    {
        return array_filter($counts, fn ($path): bool => $this->classify((string) $path) === null, ARRAY_FILTER_USE_KEY);
    }

    /** Does $pattern match $path? Whole path, case-insensitive, `*` = anything. */
    public static function matches(string $pattern, string $path): bool
    {
        $pattern = self::normalize($pattern);
        if ($pattern === '') {
            return false;
        }
        $regex = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . '$#is';
        return (bool) preg_match($regex, $path);
    }

    /**
     * Is $pattern already covered by one of $others (a different pattern that matches it as a whole)? `/wp-*` covers `/wp-login.php`
     * and `/wp-admin*`, so adding those would only clutter the list. Mutual cover (the same pattern in other spelling) is not "covered".
     *
     * @param list<string> $others
     */
    public static function isCovered(string $pattern, array $others): bool
    {
        foreach ($others as $other) {
            $other = (string) $other;   // een lijst uit JSON kan een getal bevatten
            if (strcasecmp($other, $pattern) !== 0 && self::matches($other, $pattern) && !self::matches($pattern, $other)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The default patterns that still have to be added to a list holding $existing: not there yet and not covered by anything on the list
     * (a pattern the site added itself, such as `/wp-*`, takes the narrower defaults with it). Defaults that cover each other inside
     * the default list are dropped as well.
     *
     * @param list<string> $existing
     * @return list<string>
     */
    public static function defaultsToAdd(array $existing): array
    {
        $known = array_map('strtolower', $existing);
        $out = [];
        foreach (self::DEFAULT_HACK as $pattern) {
            if (in_array(strtolower($pattern), $known, true) || self::isCovered($pattern, array_merge($existing, self::DEFAULT_HACK))) {
                continue;
            }
            $out[] = $pattern;
        }
        return $out;
    }

    /** Which list a path is on (hack wins over genegeerd), or null for a real miss. */
    public function classify(string $path): ?string
    {
        if (array_key_exists($path, $this->classified)) {
            return $this->classified[$path] === '' ? null : $this->classified[$path];
        }
        $found = '';
        foreach ($this->all() as $list => $entries) {
            foreach ($entries as $entry) {
                if (self::matches($entry['patroon'], $path)) {
                    $found = $list;
                    break 2;
                }
            }
        }
        $this->classified[$path] = $found;
        return $found === '' ? null : $found;
    }

    /**
     * Add a pattern. Returns false when the list is unknown, the pattern empty,
     * or the pattern is already on that list (case-insensitive).
     */
    public function add(string $list, string $pattern, string $by): bool
    {
        $pattern = self::normalize($pattern);
        if (!self::isList($list) || $pattern === '') {
            return false;
        }
        $lists = $this->all();
        foreach ($lists[$list] as $entry) {
            if (strcasecmp($entry['patroon'], $pattern) === 0) {
                return false;
            }
        }
        $lists[$list][] = ['patroon' => $pattern, 'toegevoegd' => date('Y-m-d H:i'), 'door' => $by];
        return $this->save($lists);
    }

    /**
     * Change a pattern on a list; its place, date and author stay. Returns false
     * when $old is not on the list, $new is empty or already on it as another entry.
     */
    public function update(string $list, string $old, string $new): bool
    {
        $new = self::normalize($new);
        if (!self::isList($list) || $new === '') {
            return false;
        }
        $lists = $this->all();
        $found = null;
        foreach ($lists[$list] as $index => $entry) {
            if (strcasecmp($entry['patroon'], trim($old)) === 0) {
                $found = $index;
            } elseif (strcasecmp($entry['patroon'], $new) === 0) {
                return false;
            }
        }
        if ($found === null) {
            return false;
        }
        $lists[$list][$found]['patroon'] = $new;
        return $this->save($lists);
    }

    /** May the default hack list still be added? Only while the list is (nearly) empty. */
    public function canAddDefaults(): bool
    {
        return count($this->all()[self::HACK]) <= self::DEFAULTS_MAX_EXISTING;
    }

    /**
     * Add the default hack patterns, once: refused (false) when the hack list
     * already holds more than DEFAULTS_MAX_EXISTING patterns.
     */
    public function addDefaults(string $by): bool
    {
        if (!$this->canAddDefaults()) {
            return false;
        }
        $lists = $this->all();
        foreach (self::defaultsToAdd(array_column($lists[self::HACK], 'patroon')) as $pattern) {
            $lists[self::HACK][] = ['patroon' => $pattern, 'toegevoegd' => date('Y-m-d H:i'), 'door' => $by];
        }
        return $this->save($lists);
    }

    /**
     * Add the default hack patterns that are not on the list yet, whatever the
     * list holds. Existing patterns, their dates and their authors stay
     * untouched, so running it again changes nothing.
     *
     * @return int|false number of patterns added (0 = nothing to do), false when saving failed
     */
    public function mergeDefaults(string $by)
    {
        $lists = $this->all();
        $added = 0;
        foreach (self::defaultsToAdd(array_column($lists[self::HACK], 'patroon')) as $pattern) {
            $lists[self::HACK][] = ['patroon' => $pattern, 'toegevoegd' => date('Y-m-d H:i'), 'door' => $by];
            $added++;
        }
        if ($added === 0) {
            return 0;
        }
        return $this->save($lists) ? $added : false;
    }

    /** Remove a pattern (exact, case-insensitive). False when it was not there. */
    public function remove(string $list, string $pattern): bool
    {
        if (!self::isList($list)) {
            return false;
        }
        $lists = $this->all();
        $before = count($lists[$list]);
        $lists[$list] = array_values(array_filter(
            $lists[$list],
            static fn (array $entry): bool => strcasecmp($entry['patroon'], trim($pattern)) !== 0
        ));
        return count($lists[$list]) < $before && $this->save($lists);
    }

    /** Write via a temp file + rename, so a reader never sees half a file. */
    private function save(array $lists): bool
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            return false;
        }
        $tmp = $this->file . '.' . getmypid() . '.tmp';
        $json = json_encode($lists, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || @file_put_contents($tmp, $json . "\n") === false) {
            return false;
        }
        if (!@rename($tmp, $this->file)) {
            // Windows: rename onto an existing file can fail while it is open; fall back.
            $ok = @copy($tmp, $this->file);
            @unlink($tmp);
            if (!$ok) {
                return false;
            }
        }
        $this->lists = $lists;
        $this->classified = [];
        return true;
    }
}
