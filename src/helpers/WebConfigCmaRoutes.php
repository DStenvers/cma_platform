<?php

declare(strict_types=1);

namespace App\Library;

/**
 * WebConfigCmaRoutes — shared, fail-safe injector for the CMA friendly-URL
 * rewrite rules into a site's *parent* web.config.
 *
 * The CMA rewrite rules (Dashboard, Preferences, Tools, Form) historically
 * lived in cma/web.config but don't apply reliably there because URL Rewrite
 * Module distributed-rule semantics + outbound-rule inheritance regularly
 * produce 500.50 / 404. They belong in the parent web.config, where IIS
 * always reaches them without inheritance complications.
 *
 * Two consumers share this logic:
 *   - migration 9.9.0_cma_routes_to_parent_webconfig.php (operator-run; ALSO
 *     runs an appcmd schema-check + a live HTTP smoke-test after the write —
 *     IIS-only steps that have no meaning at composer-CLI time)
 *   - Installer.php (composer install/update; file-level safeguards only)
 *
 * Safeguards applied here (the file-level ones — identical to the migration's
 * original STAP 0–6):
 *   0.  ext-simplexml present (else refuse — XML can't be validated)
 *   1.  current web.config is well-formed XML (else refuse — fix that first)
 *   1b. patched XML is well-formed (validated in memory, before any write)
 *   1c. no duplicate rule-names per collection (the IIS 500.50 trap)
 *   1d. our own CMA match-patterns compile as PCRE
 *   2.  backup before write
 *   3.  atomic temp-write + rename
 *   4.  read-back validation of the temp file
 *   5.  final read-back validation, rollback from backup on failure
 *
 * appcmd + the live HTTP smoke-test are intentionally NOT here: they need a
 * running IIS host and an HTTP request context, which the composer install
 * path does not have. The migration layers them on top, using the backup
 * path this class returns.
 *
 * No dependency on bootstrap, Application globals, or Cma\* classes, so the
 * Composer Installer (which runs before any bootstrap) can call it.
 */
class WebConfigCmaRoutes
{
    /** Idempotency marker written into the parent web.config. */
    public const MARKER = 'cma_platform: CMA rewrite rules applied (v1.20.12+)';

    /**
     * The CMA rewrite-rules block, inserted at the top of <rules>.
     * nowdoc ('EOT') so $-signs stay literal — they are regex anchors and
     * IIS back-reference tokens, not PHP variables.
     */
    private const RULES = <<<'EOT'
                <!-- ============================================================
                     CMA rewrite rules — applied by cma_platform
                     Marker: cma_platform: CMA rewrite rules applied (v1.20.12+)
                     ============================================================
                     Deze rules leefden historisch in cma/web.config maar werken
                     daar niet betrouwbaar wegens URL Rewrite Module distributed-
                     rule semantics. Hier in de parent worden ze direct geapplied
                     zonder inheritance-issues. Plaats vóór elke catch-all rule
                     die anders /cma/* zou opslokken. -->
                <rule name="CMA Root" stopProcessing="true">
                    <match url="^cma/?$" />
                    <action type="Redirect" url="/cma/dashboard" redirectType="Found" />
                </rule>
                <rule name="CMA Dashboard" stopProcessing="true">
                    <match url="^cma/dashboard/?$" />
                    <action type="Rewrite" url="/cma/main.php?page=dashboard.php" appendQueryString="true" />
                </rule>
                <rule name="CMA Preferences" stopProcessing="true">
                    <match url="^cma/preferences/?$" />
                    <action type="Rewrite" url="/cma/main.php?page=preferences.php" appendQueryString="true" />
                </rule>
                <rule name="CMA Tools" stopProcessing="true">
                    <match url="^cma/tools/?$" />
                    <action type="Rewrite" url="/cma/main.php?page=tools.php" appendQueryString="true" />
                </rule>
                <rule name="CMA Form list" stopProcessing="true">
                    <match url="^cma/form/([^/]+)/?$" />
                    <action type="Rewrite" url="/cma/main.php?page=form.php%3Fform%3D{R:1}" appendQueryString="true" />
                </rule>
                <rule name="CMA Form with record" stopProcessing="true">
                    <match url="^cma/form/([^/]+)/([^/]+)/?$" />
                    <action type="Rewrite" url="/cma/main.php?page=form.php%3Fform%3D{R:1}&amp;formID={R:2}" appendQueryString="true" />
                </rule>
                <rule name="CMA Form with subform list" stopProcessing="true">
                    <match url="^cma/form/([^/]+)/([^/]+)/([^/]+)/?$" />
                    <action type="Rewrite" url="/cma/main.php?page=form.php%3Fform%3D{R:1}&amp;formID={R:2}&amp;popup={R:3}" appendQueryString="true" />
                </rule>
                <rule name="CMA Form with subform record" stopProcessing="true">
                    <match url="^cma/form/([^/]+)/([^/]+)/([^/]+)/([^/]+)/?$" />
                    <action type="Rewrite" url="/cma/main.php?page=form.php%3Fform%3D{R:1}&amp;formID={R:2}&amp;popup={R:3}&amp;popupID={R:4}" appendQueryString="true" />
                </rule>
                <rule name="CMA Form with subsubform list" stopProcessing="true">
                    <match url="^cma/form/([^/]+)/([^/]+)/([^/]+)/([^/]+)/([^/]+)/?$" />
                    <action type="Rewrite" url="/cma/main.php?page=form.php%3Fform%3D{R:1}&amp;formID={R:2}&amp;popup={R:3}&amp;popupID={R:4}&amp;subpopup={R:5}" appendQueryString="true" />
                </rule>
                <rule name="CMA Form with subsubform record" stopProcessing="true">
                    <match url="^cma/form/([^/]+)/([^/]+)/([^/]+)/([^/]+)/([^/]+)/([^/]+)/?$" />
                    <action type="Rewrite" url="/cma/main.php?page=form.php%3Fform%3D{R:1}&amp;formID={R:2}&amp;popup={R:3}&amp;popupID={R:4}&amp;subpopup={R:5}&amp;subpopupID={R:6}" appendQueryString="true" />
                </rule>

EOT;

    /** Idempotency marker of the .well-known rule. */
    public const WELLKNOWN_MARKER = 'cma_platform: well-known rule applied';

    /** Rule name; a hand-written rule with this name counts as already applied. */
    public const WELLKNOWN_RULE = 'Well-known zonder bestand';

    /**
     * Answers requests under /.well-known/ that have no file with an empty 200.
     *
     * Browsers ask for /.well-known/passkey-endpoints, change-password and
     * similar paths all day. Without a file each one is a 404 that fills the
     * 404 log and, on a site with a hack guard, counts toward a block. Files
     * that do exist (acme-challenge, security.txt, assetlinks.json) are never
     * touched: the rule only fires when no file matches.
     */
    private const WELLKNOWN_RULES = <<<'EOT'
                <!-- cma_platform: well-known rule applied -->
                <rule name="Well-known zonder bestand" stopProcessing="true">
                    <match url="^\.well-known/.*" />
                    <conditions>
                        <add input="{REQUEST_FILENAME}" matchType="IsFile" negate="true" />
                    </conditions>
                    <action type="CustomResponse" statusCode="200" statusReason="OK" statusDescription="OK" />
                </rule>

EOT;

    /**
     * Add the .well-known rule to $webConfig with the same safeguards as
     * applyToParent(): XML validation before and after, no new duplicate rule
     * names, backup, atomic write, rollback. Idempotent.
     *
     * @return array{status:string,messages:string[],backup:?string,errors:string[]}
     *   status: 'patched', 'noop' (already there), 'skipped', 'manual' (no <rules>), 'error'
     */
    public static function applyWellKnown(string $webConfig): array
    {
        $messages = [];
        $errors   = [];

        if (!function_exists('simplexml_load_string')) {
            $messages[] = 'ext-simplexml niet geladen — .well-known-regel overgeslagen (kan XML niet valideren).';
            return self::result('skipped', $messages, null, $errors);
        }
        if (!is_file($webConfig)) {
            $messages[] = 'parent web.config niet gevonden (' . $webConfig . ') — overgeslagen.';
            return self::result('skipped', $messages, null, $errors);
        }
        $content = @file_get_contents($webConfig);
        if ($content === false) {
            $errors[] = 'kan parent web.config niet lezen: ' . $webConfig;
            return self::result('error', $messages, null, $errors);
        }
        if (strpos($content, self::WELLKNOWN_MARKER) !== false
            || strpos($content, 'name="' . self::WELLKNOWN_RULE . '"') !== false
            || strpos($content, '\\.well-known') !== false) {
            $messages[] = '.well-known-regel al aanwezig.';
            return self::result('noop', $messages, null, $errors);
        }
        if (@simplexml_load_string($content) === false) {
            $errors[] = 'parent web.config is GEEN valid XML — fix dat eerst handmatig. .well-known-regel niet toegepast.';
            return self::result('error', $messages, null, $errors);
        }
        if (!preg_match('|<rules>\s*\R|', $content, $m, PREG_OFFSET_CAPTURE)) {
            $messages[] = 'Kan <rules> opening-tag niet vinden — handmatige patch nodig (zie documentation.php?topic=iis_config).';
            return self::result('manual', $messages, null, $errors);
        }
        $patched = substr_replace($content, self::WELLKNOWN_RULES, $m[0][1] + strlen($m[0][0]), 0);

        $validation = self::validatePatched($patched, $content);
        foreach ($validation['warnings'] as $w) {
            $messages[] = $w;
        }
        if (!empty($validation['errors'])) {
            foreach ($validation['errors'] as $e) {
                $errors[] = $e;
            }
            return self::result('error', $messages, null, $errors);
        }
        $backup = self::safeWrite($webConfig, $patched, $errors);
        if ($backup === false) {
            return self::result('error', $messages, null, $errors);
        }
        $messages[] = '.well-known-regel toegevoegd (XML + duplicate-name gevalideerd, atomic write). Backup: ' . $backup;
        return self::result('patched', $messages, $backup, $errors);
    }

    /**
     * Apply the CMA routes to $webConfig, idempotently and fail-safe.
     *
     * Never throws and never leaves a half-written file: on any validation
     * or write failure the original is left untouched, or rolled back from
     * the backup.
     *
     * @param string $webConfig Absolute path to the parent web.config.
     * @return array{status:string,messages:string[],backup:?string,errors:string[]}
     *   status:
     *     'patched' — routes (or idempotency marker) written; 'backup' set
     *     'noop'    — marker already present; nothing to do
     *     'skipped' — precondition not met (no simplexml / file missing); not an error
     *     'manual'  — could not locate <rules>; needs a hand-patch
     *     'error'   — validation/write failed; see 'errors'
     */
    public static function applyToParent(string $webConfig): array
    {
        $messages = [];
        $errors   = [];
        $msg = static function (string $m) use (&$messages): void { $messages[] = $m; };

        if (!function_exists('simplexml_load_string')) {
            $msg('ext-simplexml niet geladen — CMA-routes overgeslagen (kan XML niet valideren).');
            return self::result('skipped', $messages, null, $errors);
        }
        if (!is_file($webConfig)) {
            $msg('parent web.config niet gevonden (' . $webConfig . ') — overgeslagen.');
            return self::result('skipped', $messages, null, $errors);
        }

        $content = @file_get_contents($webConfig);
        if ($content === false) {
            $errors[] = 'kan parent web.config niet lezen: ' . $webConfig;
            return self::result('error', $messages, null, $errors);
        }

        // Already applied — marker present. Aanwezig is niet hetzelfde als
        // bereikbaar: een regel ervóór die de verwerking stopt maakt het hele
        // blok dood. Dat is niet aan de rules te zien, alleen aan hun volgorde.
        if (strpos($content, self::MARKER) !== false) {
            $msg('Marker al aanwezig — CMA-routes reeds toegepast.');
            foreach (self::precedingBlockers($content) as $blocker) {
                $errors[] = self::blockerMessage($blocker);
            }
            return self::result('noop', $messages, null, $errors);
        }

        // Rules added by hand earlier (no marker): only stamp the marker so
        // future runs detect idempotency. No rule injection.
        if (strpos($content, 'name="CMA Dashboard"') !== false) {
            $patched = str_replace(
                '<rule name="CMA Dashboard"',
                '<!-- ' . self::MARKER . ' --><rule name="CMA Dashboard"',
                $content
            );
            $backup = self::safeWrite($webConfig, $patched, $errors);
            if ($backup === false) {
                return self::result('error', $messages, null, $errors);
            }
            $msg("Rule 'CMA Dashboard' al aanwezig (handmatige patch) — idempotency-marker toegevoegd. Backup: " . $backup);
            foreach (self::precedingBlockers($content) as $blocker) {
                $errors[] = self::blockerMessage($blocker);
            }
            return self::result('patched', $messages, $backup, $errors);
        }

        // The current config must itself be valid XML before we touch it —
        // writing into an already-broken file would only compound the damage.
        if (@simplexml_load_string($content) === false) {
            $errors[] = 'parent web.config is GEEN valid XML — fix dat eerst handmatig. CMA-routes niet toegepast.';
            return self::result('error', $messages, null, $errors);
        }

        // Locate the <rules> opening tag (flexible for whitespace variants).
        if (!preg_match('|<rules>\s*\R|', $content, $m, PREG_OFFSET_CAPTURE)) {
            $msg('Kan <rules> opening-tag niet vinden — handmatige patch nodig (zie documentation.php?topic=iis_config).');
            return self::result('manual', $messages, null, $errors);
        }
        $insertPos = $m[0][1] + strlen($m[0][0]);
        $patched   = substr_replace($content, self::RULES, $insertPos, 0);

        // Validate the patched content (well-formed + duplicate-name + regex)
        // entirely in memory — never write a file we have not validated. The
        // original ($content) is passed so the duplicate-name check can tell
        // a duplicate the patch INTRODUCED (a real abort) from one that was
        // already in the consumer's web.config (a pre-existing problem we
        // surface as a warning but don't let block the route injection).
        $validation = self::validatePatched($patched, $content);
        foreach ($validation['warnings'] as $w) {
            $msg($w);
        }
        if (!empty($validation['errors'])) {
            foreach ($validation['errors'] as $e) {
                $errors[] = $e;
            }
            return self::result('error', $messages, null, $errors);
        }

        $backup = self::safeWrite($webConfig, $patched, $errors);
        if ($backup === false) {
            return self::result('error', $messages, null, $errors);
        }
        $msg('Parent web.config gepatched met CMA-routes (XML + duplicate-name + regex gevalideerd, atomic write). Backup: ' . $backup);
        return self::result('patched', $messages, $backup, $errors);
    }

    /** CMA-paden zoals de rewrite-module ze aanbiedt: zonder leidende slash. */
    private const SAMPLE_PATHS = [
        'cma/dashboard'            => '/cma/dashboard',
        'cma/form/opleidingen/151' => '/cma/form/<form>/<id>',
        'cma/tools/documentation'  => '/cma/tools/<naam>',
    ];

    /**
     * Regels die een CMA-URL wegnemen voordat de bijbehorende CMA-route hem ziet.
     *
     * IIS loopt de rules op volgorde af; de eerste die matcht en
     * `stopProcessing="true"` heeft, wint. Wint daar een andere regel dan de
     * CMA-route, dan wordt die URL nooit herschreven en zoekt IIS letterlijk
     * naar een bestand `cma/form/opleidingen/151`: 404. Een `stopProcessing` in
     * de parent stopt ook de rules in cma/web.config, dus "we laten het aan de
     * child over" is geen uitweg — dat is precies hoe deze val ontstaat.
     *
     * Twee vormen komen voor, en ze vragen een andere reparatie:
     *  - de blokkerende regel staat voor het hele CMA-blok → verplaats die regel
     *    naar na het blok;
     *  - een losgeraakte CMA-route staat na de blokkade (`stranded`) →
     *    verplaats die route terug naar het blok.
     *
     * De volgorde is het enige wat telt; aan de rules zelf is niets te zien.
     * Daarom test deze controle de patronen tegen echte CMA-paden in plaats van
     * naar bekende regelnamen te zoeken.
     *
     * @return array<int,array{name:string,pattern:string,conditions:bool,url:string,stranded:?string}>
     */
    public static function precedingBlockers(string $content): array
    {
        libxml_use_internal_errors(true);
        $xml = @simplexml_load_string($content);
        libxml_clear_errors();
        if ($xml === false) {
            return [];
        }

        $rules = $xml->xpath('//rewrite/rules/rule');
        if (!$rules) {
            return [];
        }

        $blockers = [];
        foreach (self::SAMPLE_PATHS as $pad => $vorm) {
            foreach ($rules as $i => $rule) {
                if (!self::ruleMatches($rule, (string) $pad)) {
                    continue;
                }
                $naam = (string) $rule['name'];
                if (strncmp($naam, 'CMA ', 4) === 0) {
                    break;   // de CMA-route pakt hem als eerste: goed
                }
                if ((string) $rule['stopProcessing'] !== 'true') {
                    continue; // matcht wel, maar laat de keten doorlopen
                }
                $blockers[] = [
                    'name'       => $naam,
                    'pattern'    => (string) $rule->match['url'],
                    'conditions' => isset($rule->conditions),
                    'url'        => $vorm,
                    'stranded'   => self::strandedCmaRule($rules, $i, (string) $pad),
                ];
                break;
            }
        }

        return $blockers;
    }

    /** Matcht deze rule het pad, met de ignoreCase-default van IIS (true)? */
    private static function ruleMatches(\SimpleXMLElement $rule, string $pad): bool
    {
        $patroon = isset($rule->match['url']) ? (string) $rule->match['url'] : '';
        if ($patroon === '') {
            return false;
        }
        $hoofdletterOngevoelig = !isset($rule->match['ignoreCase'])
            || strtolower((string) $rule->match['ignoreCase']) !== 'false';
        $pcre = '#' . str_replace('#', '\#', $patroon) . '#' . ($hoofdletterOngevoelig ? 'i' : '');
        return @preg_match($pcre, $pad) === 1;
    }

    /**
     * De CMA-route die dit pad na de blokkade alsnog zou afhandelen, of null.
     * Die route is niet fout — hij staat alleen op de verkeerde plek.
     *
     * @param array<int,\SimpleXMLElement> $rules
     */
    private static function strandedCmaRule(array $rules, int $vanaf, string $pad): ?string
    {
        for ($i = $vanaf + 1, $n = count($rules); $i < $n; $i++) {
            $naam = (string) $rules[$i]['name'];
            if (strncmp($naam, 'CMA ', 4) === 0 && self::ruleMatches($rules[$i], $pad)) {
                return $naam;
            }
        }
        return null;
    }

    /** Een regel uitleg per blokkade, voor installer-output en de docs. */
    public static function blockerMessage(array $blocker): string
    {
        $twijfel = $blocker['conditions']
            ? ' (met conditions — controleer of die de regel echt laten vallen)'
            : '';

        if (($blocker['stranded'] ?? null) !== null) {
            return "rule '" . $blocker['stranded'] . "' staat NA '" . $blocker['name']
                . "' (match " . $blocker['pattern'] . ', stopProcessing="true"' . $twijfel . '): '
                . $blocker['url'] . ' wordt daar al opgeslokt en bereikt zijn route nooit — 404.'
                . " Verplaats '" . $blocker['stranded'] . "' terug naar het CMA-blok.";
        }

        return "rule '" . $blocker['name'] . "' (match " . $blocker['pattern'] . ') staat VOOR het CMA-blok'
            . ' en heeft stopProcessing="true"' . $twijfel . ': '
            . $blocker['url'] . ' bereikt de rewrite dan nooit en geeft 404.'
            . ' Verplaats de regel NA het CMA-blok.';
    }

    /**
     * Validate patched content: well-formed XML, no NEWLY-introduced duplicate
     * rule-names, valid PCRE on our own CMA match-patterns.
     *
     * Duplicate handling is delta-based against the original: a name that was
     * ALREADY duplicated in the consumer's web.config (e.g. an earlier botched
     * patch that doubled a rule block, or rule names that legitimately repeat
     * across separate <location> collections that the flat xpath can't tell
     * apart) is a pre-existing condition the CMA injection didn't cause —
     * blocking on it would strand the operator on a problem unrelated to this
     * patch. Those become warnings; only a duplicate the patch itself
     * introduces is a hard error (the IIS 500.50 trap we actually guard).
     *
     * @return array{errors:string[],warnings:string[]} empty errors = safe to write.
     */
    private static function validatePatched(string $patched, string $original): array
    {
        $errors   = [];
        $warnings = [];

        libxml_use_internal_errors(true);
        libxml_clear_errors();
        $post = simplexml_load_string($patched);
        if ($post === false) {
            foreach (libxml_get_errors() as $err) {
                $errors[] = 'libxml: ' . trim($err->message) . ' (line ' . $err->line . ')';
            }
            libxml_clear_errors();
            $errors[] = 'gepatchte XML is niet valid — original NIET aangeraakt (platform-bug).';
            return ['errors' => $errors, 'warnings' => $warnings];
        }

        // Baseline: which (scope, name) pairs were ALREADY duplicated in the
        // original. A blank/unparseable original yields an empty baseline, so
        // every patched duplicate is treated as new — the safe default.
        $baselineDupes = self::duplicateRuleNames($original);

        // Duplicate rule-names: IIS marks <rule name=""> as uniqueId per
        // collection — duplicates give 500.50 "cannot add duplicate
        // collection entry". Only NEW duplicates abort; pre-existing ones warn.
        $collect = static function (array $nodes, string $scope) use (&$errors, &$warnings, $baselineDupes): void {
            $seen = [];
            foreach ($nodes as $node) {
                $name = (string)$node['name'];
                if ($name === '') {
                    continue;
                }
                if (isset($seen[$name])) {
                    if (isset($baselineDupes[$scope][$name])) {
                        $warnings[] = "pre-existing duplicate $scope rule name '" . $name
                            . "' in de consumer web.config (niet door deze patch veroorzaakt) — "
                            . "CMA-routes toch toegepast; ruim deze dubbele rule met de hand op.";
                    } else {
                        $errors[] = "duplicate $scope rule name: '" . $name . "'";
                    }
                }
                $seen[$name] = true;
            }
        };
        $collect($post->xpath('//rewrite/rules/rule'), 'inbound');
        $collect($post->xpath('//rewrite/outboundRules/rule'), 'outbound');
        $collect($post->xpath('//rewrite/outboundRules/preConditions/preCondition'), 'preCondition');

        // De-dupe repeated warnings (a name doubled 3× warns once).
        $warnings = array_values(array_unique($warnings));

        // PCRE check on ONLY our own patterns ("CMA " prefix). User rules may
        // be .NET-regex that isn't PCRE-compatible, so we skip those to avoid
        // false positives. A failure on our own pattern is a platform bug.
        foreach ($post->xpath('//rewrite/rules/rule[starts-with(@name, "CMA ")]/match') as $match) {
            $url = (string)$match['url'];
            if ($url === '') {
                continue;
            }
            if (@preg_match('~' . $url . '~', '') === false) {
                $err = error_get_last();
                $errors[] = "invalid regex in CMA rule match url '" . $url . "': " . ($err['message'] ?? 'unknown');
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Map of (scope => name => true) for rule names that appear more than once
     * within a given rewrite collection of $xml. Used as the baseline so the
     * patched-content check can subtract pre-existing duplicates.
     *
     * @return array<string,array<string,bool>>
     */
    private static function duplicateRuleNames(string $xml): array
    {
        $dupes = [];
        if ($xml === '') {
            return $dupes;
        }
        $prev = libxml_use_internal_errors(true);
        $doc  = simplexml_load_string($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($doc === false) {
            return $dupes;
        }

        $scan = static function (array $nodes, string $scope) use (&$dupes): void {
            $seen = [];
            foreach ($nodes as $node) {
                $name = (string)$node['name'];
                if ($name === '') {
                    continue;
                }
                if (isset($seen[$name])) {
                    $dupes[$scope][$name] = true;
                }
                $seen[$name] = true;
            }
        };
        $scan($doc->xpath('//rewrite/rules/rule'), 'inbound');
        $scan($doc->xpath('//rewrite/outboundRules/rule'), 'outbound');
        $scan($doc->xpath('//rewrite/outboundRules/preConditions/preCondition'), 'preCondition');

        return $dupes;
    }

    /**
     * Backup → atomic temp-write → read-back → rename → final read-back,
     * rolling back from the backup on a final-validation failure.
     *
     * @param string   $webConfig Path to overwrite.
     * @param string   $patched   New content (already validated by caller).
     * @param string[] $errors    Collected by reference on failure.
     * @return string|false Backup path on success, false on failure.
     */
    private static function safeWrite(string $webConfig, string $patched, array &$errors)
    {
        $stamp  = date('YmdHis');
        if (!class_exists(File::class)) {
            require_once __DIR__ . '/File.php';   // composer time: the package autoload may not be warm yet
        }
        $backup = File::bewaarKopie($webConfig, 'cma-routes-backup-' . $stamp, dirname($webConfig));
        if ($backup === null) {
            $errors[] = 'kan geen backup maken in ' . dirname($webConfig) . '/' . File::BACKUP_MAP . '/bestanden';
            return false;
        }

        $tmp = $webConfig . '.cma-routes-tmp-' . $stamp;
        if (@file_put_contents($tmp, $patched) === false) {
            @unlink($tmp);
            $errors[] = 'kan tmp-bestand niet schrijven: ' . $tmp;
            return false;
        }

        $readBack = @file_get_contents($tmp);
        if ($readBack === false || @simplexml_load_string($readBack) === false) {
            @unlink($tmp);
            $errors[] = 'tmp-bestand passeert validatie niet na read-back. Original NIET vervangen.';
            return false;
        }

        if (!@rename($tmp, $webConfig)) {
            @unlink($tmp);
            $errors[] = 'rename ' . $tmp . ' → ' . $webConfig . ' faalde.';
            return false;
        }

        $final = @file_get_contents($webConfig);
        if ($final === false || @simplexml_load_string($final) === false) {
            if (@copy($backup, $webConfig)) {
                $errors[] = 'finale validatie faalde — ROLLBACK uit backup voltooid.';
            } else {
                $errors[] = 'finale validatie faalde EN rollback faalde. HANDMATIG HERSTEL: kopieer '
                          . $backup . ' → ' . $webConfig;
            }
            return false;
        }

        return $backup;
    }

    /**
     * @param string[] $messages
     * @param string|null $backup
     * @param string[] $errors
     * @return array{status:string,messages:string[],backup:?string,errors:string[]}
     */
    private static function result(string $status, array $messages, $backup, array $errors): array
    {
        return [
            'status'   => $status,
            'messages' => $messages,
            'backup'   => $backup !== false ? $backup : null,
            'errors'   => $errors,
        ];
    }
}
