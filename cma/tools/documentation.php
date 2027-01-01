<?php
/**
 * documentation.php — CMA developer + administrator documentation hub.
 *
 * Topic structure supports nested groups in the sidebar but a flat slug
 * namespace for routing. Each leaf entry registers either:
 *   - 'render' => '<function name>'  (internal topic, rendered inline)
 *   - 'href'   => '<url>'            (external link, opens directly)
 *
 * Adding a new topic:
 *   1. Add a leaf entry to $topics (slug, label, icon, render).
 *   2. Implement render_doc_<slug>() in this file.
 *   3. Mention the topic in the overview render (render_doc_overview).
 *   4. Cross-link from related topics with
 *      <a href="documentation.php?topic=<slug>">…</a>.
 *
 * Adding a new group (admin / dev / cross-cutting / external):
 *   Only when none of the existing groups fits. Don't pre-create empty
 *   groups for topics that don't yet exist — flat-until-it-hurts. See
 *   CLAUDE.md "Documentation maintenance".
 *
 * Reference content (markdown files in cma/docs/) is migrated INTO this
 * file's topics, not linked to. CLAUDE.md forbids creating new .md files
 * — single source of truth lives here.
 */

use App\Library\Request;
use App\Library\Response;
use Cma\SecurityHelper;
use Cma\ToolbarHelper;

require_once __DIR__ . '/../bootstrap.inc';

if (!SecurityHelper::isAdmin()) {
    echo '<lib-message type="error">Geen toegang — alleen beheerders</lib-message>';
    exit;
}

Response::noCache();

// Load the auto-fix module BEFORE anything that can render or exit early: the
// fragment branch and the search-index build below both run topic renderers,
// and the docfix endpoint answers, long before the bottom of this file is
// reached. A require further down is simply never executed on those paths.
//
// It is a separate file so it can be unit-tested without loading this
// admin-gated page (see cma/tests/DocFixWebConfigTest.php). That does mean a
// `composer update` writes TWO files, so a request landing mid-sync can see
// this page without its fixers — and this is the page an operator opens when
// a deploy went sideways. Hence: degrade with a visible notice, never fatal.
if (is_file(__DIR__ . '/documentation_fixes.inc')) {
    require_once __DIR__ . '/documentation_fixes.inc';
}

/** False when documentation_fixes.inc is missing or half-written (deploy in flight). */
function cma_doc_fixers_available(): bool {
    return function_exists('cma_doc_fixers');
}

// Auto-fix endpoint (POST only — it writes web.config). Sits before the topic
// registry because it answers in JSON and never renders page chrome. Admin-only
// is already enforced by the SecurityHelper gate above.
if (Request::server('REQUEST_METHOD', '') === 'POST' && Request::post('docfix', '') !== '') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!function_exists('cma_doc_apply_fix')) {
        echo json_encode(['ok' => false, 'message' => '<code>documentation_fixes.inc</code> ontbreekt op deze site — draai <code>composer update stenversonline/platform</code> opnieuw.']);
        exit;
    }
    echo json_encode(cma_doc_apply_fix((string) Request::post('docfix', '')));
    exit;
}

// =========================================================================
// Topic registry — single source of truth for sidebar AND router.
// Nested 'children' arrays render as cma-tree folders in the sidebar.
// External 'href' entries render as direct links (no internal routing).
// =========================================================================
$topics = [
    'overview' => [
        'label'  => 'Overzicht',
        'icon'   => 'lnr-book',
        'render' => 'render_doc_overview',
    ],
    'admin' => [
        'label' => 'Voor beheerders',
        'icon'  => 'lnr-user',
        'children' => [
            'installation' => ['label' => 'Installatie',           'icon' => 'lnr-download',    'render' => 'render_doc_installation'],
            'environment'  => ['label' => 'Omgeving & .env',       'icon' => 'lnr-cog',         'render' => 'render_doc_environment'],
            'deployment'   => ['label' => 'Deployment',            'icon' => 'lnr-rocket',      'render' => 'render_doc_deployment'],
            'backups'      => ['label' => 'Backups & herstel',     'icon' => 'lnr-database',    'render' => 'render_doc_backups'],
            'logs'         => ['label' => 'Logs & monitoring',     'icon' => 'lnr-list',        'render' => 'render_doc_logs'],
            'security'     => ['label' => 'Beveiliging',           'icon' => 'lnr-lock',        'render' => 'render_doc_security'],
            'hack_attempts' => ['label' => 'Hackpogingen & IP-blokkades', 'icon' => 'lnr-shield-alert', 'render' => 'render_doc_hack_attempts'],
            'cron'         => ['label' => 'Geplande taken',        'icon' => 'lnr-clock',       'render' => 'render_doc_cron'],
            'iis_config'   => ['label' => 'IIS-configuratie',      'icon' => 'lnr-server',      'render' => 'render_doc_iis_config'],
            'portability'  => ['label' => 'Portabiliteit (niet-IIS)', 'icon' => 'lnr-sync',    'render' => 'render_doc_portability'],
        ],
    ],
    'dev' => [
        'label' => 'Voor ontwikkelaars',
        'icon'  => 'lnr-code',
        'children' => [
            'architecture'  => ['label' => 'Architectuur',                'icon' => 'lnr-layers',     'render' => 'render_doc_architecture'],
            'routing'       => ['label' => 'URL-routing & deep links',    'icon' => 'lnr-link',       'render' => 'render_doc_routing'],
            'new_tool'      => ['label' => 'Een CMA-tool toevoegen',      'icon' => 'lnr-construction','render' => 'render_doc_new_tool'],
            'database'      => ['label' => 'Database & RecordSet',        'icon' => 'lnr-database',   'render' => 'render_doc_database'],
            'migrations'    => ['label' => 'Platform updates schrijven', 'icon' => 'lnr-arrow-right','render' => 'render_doc_migrations'],
            'json_forms'    => ['label' => 'JSON-gedreven formulieren',   'icon' => 'lnr-text-format','render' => 'render_doc_json_forms'],
            'formval'       => ['label' => 'Formuliervalidatie (front-end)', 'icon' => 'lnr-checkmark-circle','render' => 'render_doc_formval'],
            'json_config'   => ['label' => 'JSON-configuratie',           'icon' => 'lnr-papers',     'render' => 'render_doc_json_config'],
            'images'        => ['label' => 'WebP & afbeeldingen',         'icon' => 'lnr-picture',    'render' => 'render_doc_images'],
            'web_components'=> ['label' => 'Web components ontwikkelen',  'icon' => 'lnr-bubble',     'render' => 'render_doc_web_components'],
            'errors'        => ['label' => 'Logging & errors (dev)',      'icon' => 'lnr-bug',        'render' => 'render_doc_errors'],
            'testing'       => ['label' => 'Tests & coverage strategie',  'icon' => 'lnr-shield-check','render' => 'render_doc_testing'],
            'releasing'     => ['label' => 'Releasen & versies',          'icon' => 'lnr-tag',        'render' => 'render_doc_releasing'],
            'dashboard_cards' => ['label' => 'Dashboard-kaarten per site', 'icon' => 'lnr-chart-bars', 'render' => 'render_doc_dashboard_cards'],
        ],
    ],
    'reference' => [
        'label' => 'Troubleshooting & referentie',
        'icon'  => 'lnr-magnifier',
        'children' => [
            'troubleshooting' => ['label' => 'Troubleshooting',     'icon' => 'lnr-warning',  'render' => 'render_doc_troubleshooting'],
            'mail'            => ['label' => 'Mail-configuratie',   'icon' => 'lnr-envelope', 'render' => 'render_doc_mail'],
            'llm'             => ['label' => 'LLM-configuratie',    'icon' => 'lnr-brain',    'render' => 'render_doc_llm'],
            'sso'             => ['label' => 'SSO-configuratie',    'icon' => 'lnr-key',      'render' => 'render_doc_sso'],
        ],
    ],
    'storybook' => [
        'label' => 'Storybook',
        'icon'  => 'lnr-bubble',
        'href'  => 'storybook.php',
    ],
];

// Flatten registry into slug → render lookup. Recursive in case we ever
// add deeper nesting (we won't, per CLAUDE.md "flat-until-12" rule).
function flatten_topics(array $tree, array &$out = []): array
{
    foreach ($tree as $slug => $node) {
        if (isset($node['children'])) {
            flatten_topics($node['children'], $out);
        } else {
            $out[$slug] = $node;
        }
    }
    return $out;
}

/**
 * Split the tree into a CMA and a Front-end branch — but ONLY when the site
 * actually brings its own chapters. Without site documentation the tree stays
 * exactly as it was, so nothing changes for sites that don't use this.
 *
 * Pure function (no I/O) so it is unit-testable; see DocumentationSiteTopicsTest.
 */
function cma_doc_split_tree(array $topics, array $siteTopics): array
{
    if (!$siteTopics) {
        return $topics;
    }
    return [
        'cma' => [
            'label'    => 'CMA',
            'icon'     => 'lnr-cog',
            'children' => $topics,
        ],
        'frontend' => [
            'label'    => 'Front-end',
            'icon'     => 'lnr-screen',
            'children' => $siteTopics,
        ],
    ];
}

/**
 * Drop site topics whose slug is already taken by a platform topic. The slug
 * namespace is flat for routing, so a collision would silently shadow one of
 * the two — the platform topic always wins and the site gets a log line.
 */
function cma_doc_strip_reserved(array $tree, array $reserved): array
{
    foreach ($tree as $slug => $node) {
        if (isset($node['children'])) {
            $tree[$slug]['children'] = cma_doc_strip_reserved($node['children'], $reserved);
            if (!$tree[$slug]['children']) {
                unset($tree[$slug]);
            }
        } elseif (isset($reserved[$slug])) {
            error_log('[site_doc] hoofdstuk-slug "' . $slug . '" botst met een CMA-topic en is overgeslagen');
            unset($tree[$slug]);
        }
    }
    return $tree;
}

// =========================================================================
// Site-eigen documentatie (optioneel)
// -------------------------------------------------------------------------
// Een consumer-site levert zijn eigen hoofdstukken aan als DATA:
//   doc/documentation.json  — hoofdstukregistratie (per site verschillend)
//   doc/chapters/*.html     — de inhoud, als HTML-fragment
//   src/includes/site_documentation.inc — de lezer die dit platform aanroept
// Het platform kent die inhoud niet: het vraagt alleen de tree op en routeert
// ernaartoe. Ontbreekt de lezer, dan blijft deze tool exact zoals hij was.
// =========================================================================
$siteDocReader = cma_doc_site_root() . '/src/includes/site_documentation.inc';
$siteTopics    = [];
if (is_file($siteDocReader)) {
    require_once $siteDocReader;
    if (function_exists('site_doc_tree')) {
        // Hoofdstukken die de site bewust in een BESTAANDE platform-tak wil
        // hangen, daar tussen zetten. Die blijven dus onder CMA staan.
        if (function_exists('site_doc_chapters_for_parent')) {
            foreach (['admin', 'dev', 'reference'] as $__branch) {
                $__extra = site_doc_chapters_for_parent($__branch);
                if ($__extra) {
                    $topics[$__branch]['children'] = array_merge($topics[$__branch]['children'] ?? [], $__extra);
                }
            }
        }
        $siteTopics = cma_doc_strip_reserved(site_doc_tree(), flatten_topics($topics));
    }
}

$topics = cma_doc_split_tree($topics, $siteTopics);

$flat = flatten_topics($topics);

$selected = strtolower(trim((string)Request::query('topic', 'overview')));
if (!isset($flat[$selected]) || !isset($flat[$selected]['render'])) {
    $selected = 'overview';
}

// Fragment mode: emit only the rendered topic, no page chrome. The client-side
// topic router fetches this to swap the content area in place instead of a
// full page (re)load. Sits BEFORE the search-index build below, which renders
// every topic and would be pure waste on a fragment request.
if (Request::query('fragment', '') === '1') {
    call_user_func($flat[$selected]['render']);
    exit;
}

// =========================================================================
// Full-text search index — render every topic ONCE into plain text so the
// sidebar search box can match across ALL documents, not just the open one.
// The live self-checks self-skip while $_docs_indexing is set, so this stays
// cheap (no per-topic cURL probe, no status tables). Emitted as JSON below.
// =========================================================================
$GLOBALS['_docs_indexing'] = true;
$docs_search_index = [];
foreach ($flat as $slug => $node) {
    if (!isset($node['render']) || !function_exists($node['render'])) { continue; }
    ob_start();
    try { call_user_func($node['render']); } catch (\Throwable $e) { /* skip a broken topic, keep the rest searchable */ }
    $html = ob_get_clean();
    $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    $docs_search_index[] = [
        'label' => $node['label'],
        'href'  => slug_to_href($slug),
        'text'  => $text,
    ];
}
$GLOBALS['_docs_indexing'] = false;

cma_html_header('CMA - Documentatie');
echo '<body class="contentbody tools tool-docs">';
// cma-tree is not in the auto-load list (cma-fold is); load it explicitly
// for the sidebar. cma-fold is autoloaded by bootstrap but we re-state
// it here to make the dependency obvious to a future maintainer.
// NOTE: absolute path — cma_script emits the src verbatim, so a relative
// 'webcomponents/…' would resolve against /cma/tools/ (404) on this page.
cma_script('/cma/webcomponents/cma-tree.js');
ToolbarHelper::start(true);
ToolbarHelper::title('Documentatie');
ToolbarHelper::separator();
ToolbarHelper::status($flat[$selected]['label']);
ToolbarHelper::end();
// The wrapper deliberately does NOT carry the generic `tools` class: the
// documentation hub is not a tool page and inherited none of #c.tools's
// chrome (20px padding, h2 spacing) usefully — it brings its own layout.
// The tool-docs class sits on the #c wrapper (not only on <body>): inside the
// main.php shell this page is loadPage-injected into #contentArea and the
// <body> tag (with its classes) is stripped by the HTML parser — every
// .tool-docs-scoped rule in cma/assets/css/tools.css would silently stop matching there.
echo '<div id="c" class="documentatie tool-docs">';
?>

<div class="docs-layout">
    <nav class="docs-sidebar" id="docsSidebar">
        <div class="docs-search">
            <input type="search" id="docsSearch" class="docs-search__input" placeholder="Zoek in alle documentatie…" autocomplete="off" aria-label="Zoek in alle documentatie">
        </div>
        <ul class="docs-search__results" id="docsSearchResults" hidden></ul>
        <cma-tree id="docsNav" storage-key="docs_nav"></cma-tree>
    </nav>
    <cma-fold orientation="vertical" target="#docsSidebar" min-size="180" max-size="500" storage-key="docs_fold"></cma-fold>
    <div class="docs-content">
        <?php call_user_func($flat[$selected]['render']); ?>
    </div>
</div>

<script>
(function () {
    var nav = document.getElementById('docsNav');
    if (!nav) return;
    var data = <?= json_encode(build_sidebar_data($topics)) ?>;
    var topicLabels = <?= json_encode(array_map(static fn($n) => $n['label'], $flat), JSON_UNESCAPED_UNICODE) ?>;
    nav.setData(data);
    nav.expandAll();
    nav.selectByHref(<?= json_encode(slug_to_href($selected)) ?>);

    // Embedded in the main.php shell (loadPage-injected) or standalone page?
    var inShell = !!document.getElementById('contentArea');

    function topicFromHref(href) {
        var m = /[?&]topic=([^&#]+)/.exec(href);
        return m ? decodeURIComponent(m[1]) : 'overview';
    }

    // Topic navigation replaces ONLY the content area: fetch the topic as a
    // fragment (?fragment=1) and swap it in. The fetch URL is absolute — a
    // relative 'documentation.php' inside the shell would resolve against
    // /cma/main.php to the nonexistent /cma/documentation.php. Exposed on
    // window (and refreshed per docs render) for the once-bound document
    // click router below.
    window.cmaDocsNavigate = function (href, skipHistory) {
        var slug = topicFromHref(href);
        var hashPos = href.indexOf('#');
        var hash = hashPos === -1 ? '' : href.slice(hashPos);
        fetch('/cma/tools/documentation.php?fragment=1&topic=' + encodeURIComponent(slug), { credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
            .then(function (html) {
                var content = document.querySelector('.tool-docs .docs-content');
                if (!content) { window.location.href = href; return; }
                content.innerHTML = html;
                nav.selectByHref(slug === 'overview' ? 'documentation.php' : 'documentation.php?topic=' + slug);
                var status = document.querySelector('.toolbar-status');
                if (status && topicLabels[slug]) status.textContent = topicLabels[slug];
                // Leaving via a search result: restore the tree in the sidebar
                var si = document.getElementById('docsSearch');
                if (si) si.value = '';
                var sr = document.getElementById('docsSearchResults');
                if (sr) { sr.hidden = true; sr.innerHTML = ''; }
                var sb = document.getElementById('docsSidebar');
                if (sb) sb.classList.remove('is-searching');
                // Keep the URL addressable. Standalone gets a real history
                // entry so Back/Forward walk topics. In the shell only the
                // CURRENT entry is rewritten (replaceState): pushing would
                // fight main.js's history handling, whose popstate loadPage()s
                // e.state.page — the state keeps that shape so Forward/refresh
                // reopens this topic inside the shell.
                if (!skipHistory) {
                    if (inShell) {
                        var page = 'tools.php?tool=documentation' + (slug === 'overview' ? '' : '&topic=' + slug);
                        history.replaceState({ page: page }, '', '/cma/main.php?page=' + encodeURIComponent(page));
                    } else {
                        history.pushState({ cmaDocsTopic: slug }, '', (slug === 'overview' ? 'documentation.php' : 'documentation.php?topic=' + slug) + hash);
                    }
                }
                window.scrollTo(0, 0);
                content.scrollTop = 0;
                var ca = document.getElementById('contentArea');
                if (ca) ca.scrollTop = 0;
                docsInitCopyButtons();
                var qm = /[#&]q=([^&]+)/.exec(hash);
                if (qm) docsHighlightQuery(decodeURIComponent(qm[1].replace(/\+/g, ' ')).trim());
            })
            .catch(function () { window.location.href = href; });
    };

    // cma-tree calls e.preventDefault() on item clicks and only dispatches
    // an item-click event — the default anchor navigation never runs.
    nav.addEventListener('item-click', function (e) {
        var href = e.detail && e.detail.href;
        if (!href || href === '#') return;
        window.cmaDocsNavigate(href);
    });

    // Route every other topic link (in-content cross-links, search results)
    // through the fragment swap. Capture phase on document: inside the shell
    // this must outrun main.js's #contentArea link interceptor, which would
    // otherwise loadPage() the nonexistent /cma/documentation.php. Bound once
    // per browser session — it always calls the LATEST window.cmaDocsNavigate
    // and stands down when no docs content is on screen.
    if (!window._cmaDocsLinkRouterBound) {
        window._cmaDocsLinkRouterBound = true;
        document.addEventListener('click', function (e) {
            if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
            var a = e.target.closest ? e.target.closest('a[href^="documentation.php"]') : null;
            if (!a) return;
            if (!document.querySelector('.tool-docs .docs-content')) return;
            e.preventDefault();
            e.stopPropagation();
            window.cmaDocsNavigate(a.getAttribute('href'));
        }, true);
    }

    // "Los op"-buttons in a live-check table: POST the fix, then re-render the
    // topic so the table shows the new state (green instead of red) instead of
    // the operator having to trust a message. Bound once on document, same
    // reason as the link router: the content area gets replaced wholesale.
    if (!window._cmaDocsFixBound) {
        window._cmaDocsFixBound = true;
        document.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('.docs-fix-btn') : null;
            if (!btn || btn.disabled) return;
            e.preventDefault();
            var check = btn.getAttribute('data-fix');
            var original = btn.textContent;
            btn.disabled = true;
            btn.textContent = 'Bezig…';
            var body = new FormData();
            body.append('docfix', check);
            fetch('/cma/tools/documentation.php', { method: 'POST', body: body, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    // Refresh the topic: the checks re-run server-side, so a
                    // successful fix flips its own row to OK. Keep the message
                    // above the (new) table so the operator sees what happened.
                    var slug = /[?&]topic=([^&#]+)/.exec(window.location.search);
                    var href = 'documentation.php?topic=' + (slug ? slug[1] : 'iis_config');
                    var show = function () {
                        var content = document.querySelector('.tool-docs .docs-content');
                        if (!content) return;
                        var msg = document.createElement('lib-message');
                        msg.setAttribute('type', res.ok ? 'success' : 'error');
                        msg.setAttribute('closable', '');
                        msg.innerHTML = res.message || (res.ok ? 'Aangepast.' : 'Mislukt.');
                        content.insertBefore(msg, content.firstChild);
                    };
                    if (res.ok && window.cmaDocsNavigate) {
                        window.cmaDocsNavigate(href, true);
                        // cmaDocsNavigate swaps innerHTML asynchronously.
                        setTimeout(show, 350);
                    } else {
                        btn.disabled = false;
                        btn.textContent = original;
                        show();
                    }
                })
                .catch(function () {
                    btn.disabled = false;
                    btn.textContent = original;
                });
        });
    }

    // Standalone only: Back/Forward re-render the topic from the URL. In the
    // shell main.js owns popstate and reloads the docs page at e.state.page.
    if (!inShell && !window._cmaDocsPopstateBound) {
        window._cmaDocsPopstateBound = true;
        window.addEventListener('popstate', function () {
            window.cmaDocsNavigate(window.location.search + window.location.hash, true);
        });
    }
})();

// -----------------------------------------------------------------------
// Cross-document search. The index (every topic rendered to plain text) is
// emitted server-side. Typing filters topics by all query tokens (AND),
// shows a result list with a highlighted snippet, and hides the tree. An
// empty box restores the tree. Selecting a result jumps to that topic with
// #q=… so the destination highlights + scrolls to the first match.
// -----------------------------------------------------------------------
(function () {
    var input   = document.getElementById('docsSearch');
    var results = document.getElementById('docsSearchResults');
    var sidebar = document.getElementById('docsSidebar');
    if (!input || !results || !sidebar) return;
    var index = <?= json_encode($docs_search_index, JSON_UNESCAPED_UNICODE) ?> || [];

    function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]); }); }
    function reEsc(s) { return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }

    function snippet(text, tokens) {
        var lower = text.toLowerCase(), at = -1;
        tokens.forEach(function (t) { var p = lower.indexOf(t); if (p !== -1 && (at === -1 || p < at)) at = p; });
        if (at === -1) at = 0;
        var start = Math.max(0, at - 40);
        var slice = text.slice(start, start + 170);
        if (start > 0) slice = '… ' + slice;
        if (start + 170 < text.length) slice = slice + ' …';
        var html = esc(slice);
        tokens.forEach(function (t) {
            if (!t) return;
            html = html.replace(new RegExp('(' + reEsc(t) + ')', 'ig'), '<mark>$1</mark>');
        });
        return html;
    }

    function render(query) {
        var tokens = query.toLowerCase().split(/\s+/).filter(Boolean);
        if (tokens.length === 0) {
            sidebar.classList.remove('is-searching');
            results.hidden = true;
            results.innerHTML = '';
            return;
        }
        sidebar.classList.add('is-searching');
        results.hidden = false;
        var matches = [];
        index.forEach(function (doc) {
            var hayLabel = doc.label.toLowerCase(), hayText = doc.text.toLowerCase();
            var ok = tokens.every(function (t) { return hayLabel.indexOf(t) !== -1 || hayText.indexOf(t) !== -1; });
            if (!ok) return;
            var score = 0;
            tokens.forEach(function (t) {
                if (hayLabel.indexOf(t) !== -1) score += 10;
                var idx = hayText.indexOf(t); if (idx !== -1) score += Math.max(1, 5 - Math.floor(idx / 400));
            });
            matches.push({ doc: doc, score: score });
        });
        matches.sort(function (a, b) { return b.score - a.score; });
        if (matches.length === 0) {
            results.innerHTML = '<li class="docs-search__empty">Geen resultaten voor "' + esc(query) + '".</li>';
            return;
        }
        var html = '';
        matches.slice(0, 15).forEach(function (m) {
            var href = m.doc.href + '#q=' + encodeURIComponent(query);
            html += '<li><a href="' + esc(href) + '">' +
                    '<span class="docs-search__topic">' + esc(m.doc.label) + '</span>' +
                    '<span class="docs-search__snippet">' + snippet(m.doc.text, tokens) + '</span>' +
                    '</a></li>';
        });
        results.innerHTML = html;
    }

    var t;
    input.addEventListener('input', function () {
        clearTimeout(t);
        var q = input.value.trim();
        t = setTimeout(function () { render(q); }, 120);
    });
    input.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { input.value = ''; render(''); }
        if (e.key === 'Enter') { var a = results.querySelector('a'); if (a) a.click(); }
    });
})();

// Highlight + scroll to the search term in the current topic content.
// A hoisted function declaration: the topic router above re-runs it after
// swapping the content area (initial full-page load calls it below with the
// #q=… hash a search result appends).
function docsHighlightQuery(query) {
    var tokens = (query || '').toLowerCase().split(/\s+/).filter(Boolean);
    var root = document.querySelector('.docs-content');
    if (!tokens.length || !root) return;
    var reEsc = function (s) { return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); };
    var re = new RegExp('(' + tokens.map(reEsc).join('|') + ')', 'ig');
    var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
        acceptNode: function (n) {
            if (!n.nodeValue.trim()) return NodeFilter.FILTER_REJECT;
            var p = n.parentNode;
            if (p && (p.nodeName === 'SCRIPT' || p.nodeName === 'STYLE' || p.nodeName === 'MARK')) return NodeFilter.FILTER_REJECT;
            return NodeFilter.FILTER_ACCEPT;
        }
    });
    var nodes = [], n; while ((n = walker.nextNode())) nodes.push(n);
    var first = null;
    nodes.forEach(function (node) {
        re.lastIndex = 0;
        if (!re.test(node.nodeValue)) return;
        re.lastIndex = 0;
        var frag = document.createDocumentFragment(), last = 0, mm;
        while ((mm = re.exec(node.nodeValue))) {
            if (mm.index > last) frag.appendChild(document.createTextNode(node.nodeValue.slice(last, mm.index)));
            var mark = document.createElement('mark');
            mark.textContent = mm[0];
            frag.appendChild(mark);
            if (!first) first = mark;
            last = mm.index + mm[0].length;
        }
        if (last < node.nodeValue.length) frag.appendChild(document.createTextNode(node.nodeValue.slice(last)));
        node.parentNode.replaceChild(frag, node);
    });
    if (first) first.scrollIntoView({ block: 'center' });
}

(function () {
    var m = /[#&]q=([^&]+)/.exec(window.location.hash);
    if (m) docsHighlightQuery(decodeURIComponent(m[1].replace(/\+/g, ' ')).trim());
})();

// Generic copy button on every code block. Idempotent (skips a <pre> that
// already has one); the topic router re-runs it after each content swap.
function docsInitCopyButtons() {
    document.querySelectorAll('.docs-content pre').forEach(function (pre) {
        if (pre.querySelector('.docs-copy-btn')) return;
        // Capture the plain text from the <code> (or the <pre>) BEFORE the
        // button is appended, so the button's own label never leaks in.
        var src  = pre.querySelector('code') || pre;
        var text = src.innerText;
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'docs-copy-btn';
        btn.textContent = 'Kopiëren';
        btn.addEventListener('click', function () {
            var done = function () {
                btn.textContent = 'Gekopieerd';
                btn.classList.add('copied');
                setTimeout(function () {
                    btn.textContent = 'Kopiëren';
                    btn.classList.remove('copied');
                }, 1500);
            };
            // cmaCopyToClipboard (cma-utils.js) valt zelf terug op execCommand als de Clipboard API ontbreekt
            cmaCopyToClipboard(text).then(done).catch(function () {});
        });
        pre.appendChild(btn);
    });
}
docsInitCopyButtons();
</script>

<?php
echo '</div></body>';

// =========================================================================
// Sidebar tree builder — converts $topics registry into the data shape
// cma-tree expects (array of nodes with label/icon/href/children).
// =========================================================================
function build_sidebar_data(array $tree): array
{
    $out = [];
    foreach ($tree as $slug => $node) {
        $entry = [
            'label' => $node['label'],
            'icon'  => $node['icon'] ?? null,
        ];
        if (isset($node['children'])) {
            $entry['type']     = 'folder';
            $entry['children'] = build_sidebar_data($node['children']);
        } elseif (isset($node['href'])) {
            $entry['href'] = $node['href'];
        } else {
            $entry['href'] = slug_to_href($slug);
        }
        $out[] = $entry;
    }
    return $out;
}

function slug_to_href(string $slug): string
{
    return $slug === 'overview' ? 'documentation.php' : 'documentation.php?topic=' . $slug;
}

// =========================================================================
// === SELF-CHECK HELPERS =================================================
// Each cma_doc_check_<name>() function returns ['label','status','detail','fix']
// where status is one of 'pass'|'fail'|'warn'|'info'. Topics inline the
// results via cma_doc_render_check_table() so operators see at a glance
// whether the rule/file/setting being documented actually exists on this
// site. The checks are cheap (file-stat + simplexml parse) so they run on
// every doc page-load — no caching layer, no staleness risk.
//
// CMA layout invariant: cma/ is at the site root, so from cma/tools/
// documentation.php the site root is dirname(__DIR__, 2). Same anchor
// as deploy_status.php uses.
// =========================================================================

function cma_doc_site_root(): string {
    return dirname(__DIR__, 2);
}

function cma_doc_parent_webconfig(): ?\SimpleXMLElement {
    static $xml = null;
    static $loaded = false;
    if (!$loaded) {
        $loaded = true;
        $path = cma_doc_site_root() . '/web.config';
        if (is_file($path)) {
            $xml = @simplexml_load_file($path);
            if ($xml === false) { $xml = null; }
        }
    }
    return $xml;
}

function cma_doc_child_webconfig(): ?\SimpleXMLElement {
    static $xml = null;
    static $loaded = false;
    if (!$loaded) {
        $loaded = true;
        $path = cma_doc_site_root() . '/cma/web.config';
        if (is_file($path)) {
            $xml = @simplexml_load_file($path);
            if ($xml === false) { $xml = null; }
        }
    }
    return $xml;
}

function cma_doc_check_parent_skip_cma(): array {
    // Aanwezig zijn is niet hetzelfde als bereikbaar zijn. De CMA-routes staan
    // in de parent, dus een regel die ervóór staat en de verwerking stopt maakt
    // ze allemaal dood — ook de rules in cma/web.config, want een
    // stopProcessing in de parent stopt de hele keten. Aan de rules zelf is dat
    // niet te zien; alleen aan hun volgorde.
    $label = 'Parent web.config: volgorde — geen regel blokkeert de CMA-routes';
    $path = cma_doc_site_root() . '/web.config';
    if (!is_file($path)) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Parent <code>web.config</code> niet gevonden in site-root — site draait niet onder IIS of staat ergens anders.', 'fix' => ''];
    }
    $blockers = \App\Library\WebConfigCmaRoutes::precedingBlockers((string) file_get_contents($path));
    if (empty($blockers)) {
        return ['label' => $label, 'status' => 'pass', 'detail' => 'Geen enkele regel vóór het CMA-blok stopt de verwerking voor een <code>/cma/…</code>-pad.', 'fix' => ''];
    }
    $regels = [];
    foreach ($blockers as $blocker) {
        $regels[] = htmlspecialchars(\App\Library\WebConfigCmaRoutes::blockerMessage($blocker), ENT_QUOTES, 'UTF-8');
    }
    return [
        'label'  => $label,
        'status' => 'fail',
        'detail' => implode('<br>', $regels),
        'fix'    => 'Verplaats die regel(s) in <code>web.config</code> naar ná het CMA-blok. Een regel die alles onder <code>/cma</code> met rust wil laten hoort daar: de specifieke CMA-routes worden dan eerst afgehandeld, en al het andere (assets, <code>*.php</code>, <code>api/</code>) valt daarna alsnog buiten de front-end catch-alls.',
    ];
}

function cma_doc_check_parent_default_content_type(): array {
    $label = 'Parent web.config: outbound "Default Content-Type" rule';
    $xml = cma_doc_parent_webconfig();
    if ($xml === null) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Parent <code>web.config</code> niet gevonden.', 'fix' => ''];
    }
    $hit = $xml->xpath("//rewrite/outboundRules/rule[@name='Default Content-Type to text/html']");
    if (!empty($hit)) {
        return ['label' => $label, 'status' => 'pass', 'detail' => 'Aanwezig — mobile Safari download-prompt bij Content-Type-loze responses is afgevangen.', 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'fail', 'detail' => 'Regel ontbreekt — een PHP-response zonder Content-Type wordt door iOS Safari als download aangeboden.', 'fix' => 'Standaard in <code>templates/web.config.template</code>. Doe <code>composer update stenversonline/platform</code> en kopieer de outbound rule.'];
}

function cma_doc_check_parent_nosniff(): array {
    $label = 'Parent web.config: X-Content-Type-Options: nosniff';
    $xml = cma_doc_parent_webconfig();
    if ($xml === null) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Parent <code>web.config</code> niet gevonden.', 'fix' => ''];
    }
    $hit = $xml->xpath("//httpProtocol/customHeaders/add[@name='X-Content-Type-Options']");
    if (!empty($hit)) {
        return ['label' => $label, 'status' => 'pass', 'detail' => 'Aanwezig.', 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'warn', 'detail' => 'Header niet gezet — MIME-sniffing aanvallen mogelijk.', 'fix' => 'Voeg toe in <code>&lt;httpProtocol&gt;&lt;customHeaders&gt;</code>.'];
}

function cma_doc_check_parent_webfont_mime(): array {
    $label = 'Parent web.config: MIME-types voor webfonts';
    $xml = cma_doc_parent_webconfig();
    if ($xml === null) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Parent <code>web.config</code> niet gevonden.', 'fix' => ''];
    }
    $missing = [];
    foreach (['.woff', '.woff2', '.ttf'] as $ext) {
        if (empty($xml->xpath("//staticContent/mimeMap[@fileExtension='" . $ext . "']"))) {
            $missing[] = $ext;
        }
    }
    if (!$missing) {
        return ['label' => $label, 'status' => 'pass', 'detail' => 'Alle drie geregistreerd — het iconenfont wordt uitgeserveerd.', 'fix' => ''];
    }
    return [
        'label' => $label,
        'status' => 'fail',
        'detail' => 'Ontbreekt: <code>' . implode('</code>, <code>', $missing) . '</code>. IIS antwoordt met 404 op een extensie die '
            . 'het niet kent, dus het font komt nooit aan en elk icoon dat een glyph is blijft leeg. Dat ziet eruit als een '
            . 'stylingfout, niet als een ontbrekend bestand — controleer het netwerktabblad op een 404 voor het <code>.woff</code>.',
        'fix' => 'Voeg in <code>&lt;system.webServer&gt;&lt;staticContent&gt;</code> per extensie een <code>&lt;remove&gt;</code> plus '
            . '<code>&lt;mimeMap&gt;</code> toe (<code>font/woff</code>, <code>font/woff2</code>, <code>font/ttf</code>). '
            . 'De <code>&lt;remove&gt;</code> ervoor is nodig omdat IIS een dubbele registratie als fout afkeurt en dan de hele site '
            . 'op 500 zet. Staat standaard in <code>templates/web.config.template</code>, maar de Installer overschrijft een bestaande '
            . '<code>web.config</code> nooit.',
    ];
}

function cma_doc_check_parent_frame_options(): array {
    $label = 'Parent web.config: X-Frame-Options: SAMEORIGIN';
    $xml = cma_doc_parent_webconfig();
    if ($xml === null) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Parent <code>web.config</code> niet gevonden.', 'fix' => ''];
    }
    $hit = $xml->xpath("//httpProtocol/customHeaders/add[@name='X-Frame-Options']");
    if (!empty($hit)) {
        return ['label' => $label, 'status' => 'pass', 'detail' => 'Aanwezig.', 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'warn', 'detail' => 'Header niet gezet — clickjacking mogelijk.', 'fix' => 'Voeg toe in <code>&lt;httpProtocol&gt;&lt;customHeaders&gt;</code>.'];
}

function cma_doc_check_parent_hidden_segments(): array {
    $label = 'Parent web.config: hiddenSegments (.env / composer.json / composer.lock / .sessions)';
    $xml = cma_doc_parent_webconfig();
    if ($xml === null) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Parent <code>web.config</code> niet gevonden.', 'fix' => ''];
    }
    $required = ['.env', 'composer.json', 'composer.lock', '.sessions'];
    $present  = [];
    foreach ($xml->xpath("//security/requestFiltering/hiddenSegments/add") as $node) {
        $present[] = (string)$node['segment'];
    }
    $missing = array_diff($required, $present);
    if (empty($missing)) {
        // Count, geen vast getal in de tekst: dan blijft de melding kloppen als de lijst groeit.
        return ['label' => $label, 'status' => 'pass', 'detail' => 'Alle ' . count($required) . ' segmenten zijn verborgen.', 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'fail', 'detail' => 'Ontbreekt: <code>' . htmlspecialchars(implode('</code>, <code>', $missing)) . '</code> — publiek bereikbaar.', 'fix' => 'Voeg <code>&lt;add segment="…"/&gt;</code> toe in <code>&lt;hiddenSegments&gt;</code>.'];
}

function cma_doc_check_parent_cma_routes(): array {
    // De CMA friendly-URL rewrite-rules leven in het PARENT
    // web.config (migratie 9.9.0 / de Installer zetten ze daar neer). Daardoor
    // hoeft cma/ GEEN aparte IIS Application meer te zijn — een gewone Virtual
    // Directory volstaat, want de parent-rules matchen op de volledige URL
    // (`^cma/dashboard/?$`). De oude "cma moet een Application zijn"- en
    // "child cma/web.config Dashboard-rule"-checks zijn daarmee vervallen.
    $label = 'Parent web.config: CMA friendly-URL routes';
    $xml = cma_doc_parent_webconfig();
    if ($xml === null) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Parent <code>web.config</code> niet gevonden in site-root — site draait niet onder IIS of staat ergens anders.', 'fix' => ''];
    }
    $hit = $xml->xpath("//rewrite/rules/rule[@name='CMA Dashboard']");
    if (!empty($hit)) {
        return ['label' => $label, 'status' => 'pass', 'detail' => 'Aanwezig — de CMA-routes (<code>CMA Dashboard</code> e.a.) staan in de parent. <code>/cma/dashboard</code>, <code>/cma/preferences</code>, <code>/cma/tools</code> en de form-routes werken; <code>cma/</code> hoeft GEEN IIS Application te zijn.', 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'fail', 'detail' => 'De CMA-routes ontbreken in de parent <code>web.config</code> — extensionless URLs als <code>/cma/dashboard</code> eindigen in 404.', 'fix' => 'Doe <code>composer update stenversonline/platform</code> (past de routes automatisch + fail-safe toe), of draai update <code>9.9.0</code> via de tool <span class="cma-tool__strong">Platform updates</span>.'];
}

function cma_doc_check_url_rewrite_module_active(): array {
    // Self-test: do a tiny HTTP HEAD request to /cma/dashboard. If IIS URL
    // Rewrite Module is loaded AND the child cma/web.config rules are being
    // applied, the rewrite fires and dashboard.php answers (200, or 302 to
    // login if not logged in). If the module is missing or the child config
    // is blocked, IIS looks for a literal `cma/dashboard` file, finds none,
    // and returns 404. Discriminator: 404 = module/config inactive; anything
    // else = working.
    $label = 'IIS URL Rewrite Module — extensionless /cma/* paden werken';

    // Skip the live HTTP probe while the search index is being built — it would
    // fire one cURL HEAD per topic on every page load. The visible page render
    // (indexing flag off) still runs the real check.
    if (!empty($GLOBALS['_docs_indexing'])) {
        return ['label' => $label, 'status' => 'info', 'detail' => '', 'fix' => ''];
    }
    if (PHP_SAPI === 'cli') {
        return ['label' => $label, 'status' => 'info', 'detail' => 'CLI-context: zelf-test niet uitvoerbaar.', 'fix' => ''];
    }
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '') {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Host onbekend, zelf-test niet uitvoerbaar.', 'fix' => ''];
    }
    if (!function_exists('curl_init')) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'cURL niet geladen, zelf-test overgeslagen.', 'fix' => ''];
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $url    = $scheme . '://' . $host . '/cma/dashboard';

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_NOBODY         => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 3,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ]);
    curl_exec($ch);
    $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno = curl_errno($ch);
    $err   = curl_error($ch);
    // curl_close() is a no-op since PHP 8.0 and deprecated since 8.5 — the
    // handle is freed when $ch goes out of scope. Don't call it.

    if ($errno !== 0) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'cURL-fout bij zelf-test: ' . htmlspecialchars($err) . ' (errno ' . $errno . ').', 'fix' => ''];
    }
    if ($code === 200 || ($code >= 300 && $code < 400)) {
        return ['label' => $label, 'status' => 'pass', 'detail' => '<code>/cma/dashboard</code> antwoordt met HTTP <code>' . $code . '</code> — module en child-config werken samen.', 'fix' => ''];
    }
    if ($code === 404) {
        return [
            'label'  => $label,
            'status' => 'fail',
            'detail' => '<code>/cma/dashboard</code> geeft HTTP <code>404</code> terwijl <code>/cma/dashboard.php</code> (vermoedelijk) wel werkt. URL Rewrite Module is niet actief voor het <code>/cma</code>-pad óf de child <code>cma/web.config</code> wordt niet geapplied.',
            'fix'    => 'Stappen, in volgorde: (1) verifieer dat de IIS URL Rewrite Module geïnstalleerd is — Server Manager → Web Server (IIS) → Roles, of download van <a href="https://www.iis.net/downloads/microsoft/url-rewrite" target="_blank" rel="noopener">iis.net/downloads/microsoft/url-rewrite</a>. (2) Recycle de app-pool (touch <code>web.config</code>). (3) Check <code>%windir%\\system32\\inetsrv\\config\\applicationHost.config</code> op <code>&lt;section name="rewrite" overrideMode="Allow"/&gt;</code> en geen <code>inheritInChildApplications="false"</code> op een parent <code>&lt;location&gt;</code>.',
        ];
    }
    return ['label' => $label, 'status' => 'warn', 'detail' => '<code>/cma/dashboard</code> antwoordt met onverwachte HTTP <code>' . $code . '</code>.', 'fix' => 'Check de child-config Dashboard-rule en eventuele parent-rewrites die <code>/cma</code> niet doorlaten.'];
}

/**
 * The IIS major version this site runs on, from SERVER_SOFTWARE
 * ("Microsoft-IIS/10.0"). Null when it isn't IIS or the banner is suppressed.
 * Note this is the version IIS reports to PHP — independent of whether the
 * Server response header is stripped.
 */
function cma_doc_iis_version(): ?float {
    $software = (string)($_SERVER['SERVER_SOFTWARE'] ?? '');
    if (preg_match('~Microsoft-IIS/(\d+(?:\.\d+)?)~i', $software, $m)) {
        return (float)$m[1];
    }
    return null;
}

/**
 * removeServerHeader="true" only exists from IIS 10.0. On an older IIS the
 * config schema doesn't know the attribute and IIS rejects the WHOLE
 * web.config with a 500.19 — the site is down, not just the header showing.
 * So report what this machine actually is instead of leaving it to the reader.
 */
/**
 * What this site actually runs on. Pure fact, no verdict — the portability
 * topic needs it stated rather than assumed.
 */
function cma_doc_check_stack(): array {
    $software = (string)($_SERVER['SERVER_SOFTWARE'] ?? '(onbekend)');
    return ['label' => 'Draaiende stack', 'status' => 'info',
        'detail' => PHP_OS_FAMILY . ' &middot; <code>' . htmlspecialchars($software) . '</code> &middot; PHP ' . PHP_VERSION . ' (' . PHP_SAPI . ')',
        'fix' => ''];
}

/**
 * Which databases.json the runtime actually loaded. A site whose file is
 * missing, unreadable or invalid JSON degrades to the built-in Access paths
 * under /db, and the resulting connection error then names a database nobody
 * configured — so make the loaded source visible before that happens.
 */
function cma_doc_check_db_config_source(): array {
    $label = 'Welke <code>databases.json</code> is geladen?';
    \App\Library\Bootstrap::loadDatabasesConfig();
    $source = (string)($GLOBALS['_db_config_source'] ?? '');
    $root   = rtrim(str_replace('\\', '/', cma_doc_site_root()), '/');
    $shown  = str_replace('\\', '/', $source);
    if ($root !== '' && strpos($shown, $root) === 0) {
        $shown = ltrim(substr($shown, strlen($root)), '/');
    }

    if ($source === '') {
        return ['label' => $label, 'status' => 'fail',
            'detail' => 'Geen bruikbare <code>databases.json</code> gevonden. De site draait op de ingebouwde Access-paden <code>db/main.mdb</code> en <code>db/CMAUsers.mdb</code> (of op de legacy <code>conn_*</code>-globals uit <code>app.php</code>). Elke keuzelijst in de CMA is daarmee leeg, want <code>Cma\ConfigLoader</code> leest uitsluitend <code>data/databases.json</code>.',
            'fix' => 'Maak <code>data/databases.json</code> aan met een entry per connectie (<code>data</code>, <code>users</code>). Staat het bestand er wél, kijk dan in het PHP-errorlog: dat noemt of het onleesbaar was (rechten van de app-pool-identiteit) of geen geldige JSON (UTF-8 BOM, komma te veel).'];
    }
    if (strpos($shown, 'cma/config/') !== false) {
        return ['label' => $label, 'status' => 'warn',
            'detail' => '<code>' . htmlspecialchars($shown) . '</code> — een restant van vóór de verhuizing naar <code>data/</code>. De CMA-schermen lezen dit bestand niet, dus configuratie hier is half onzichtbaar.',
            'fix' => 'Verplaats de entries naar <code>data/databases.json</code> en verwijder <code>cma/config/databases.json</code>.'];
    }
    return ['label' => $label, 'status' => 'pass',
        'detail' => '<code>' . htmlspecialchars($shown) . '</code>',
        'fix' => ''];
}

/**
 * Access connections are the thing that pins this site to Windows — there is
 * no supported Access ODBC driver on Linux. Read the same config Bootstrap
 * reads, so the answer matches what the site really connects to.
 */
function cma_doc_check_db_portability(): array {
    $label = 'Databases: draaien ze ook buiten Windows?';
    try {
        $entries = \App\Library\Bootstrap::loadDatabasesConfig();
    } catch (\Throwable $e) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Kon <code>databases.json</code> niet lezen.', 'fix' => ''];
    }
    $access = [];
    $other  = [];
    foreach ($entries as $entry) {
        if (!empty($entry['deprecated'])) { continue; }
        $name = (string)($entry['name'] ?? '?');
        $blob = strtolower((string)($entry['type'] ?? '') . ' ' . (string)($entry['connectionString'] ?? ''));
        if (strpos($blob, 'access') !== false || strpos($blob, 'jet.oledb') !== false || strpos($blob, '.mdb') !== false || strpos($blob, '.accdb') !== false) {
            $access[] = $name;
        } else {
            $other[] = $name;
        }
    }
    if ($access === []) {
        return ['label' => $label, 'status' => 'pass',
            'detail' => 'Geen Access-verbindingen' . ($other === [] ? '.' : ' — alleen ' . htmlspecialchars(implode(', ', $other)) . '.'),
            'fix' => ''];
    }
    return ['label' => $label, 'status' => 'warn',
        'detail' => 'Access-verbinding(en): <code>' . htmlspecialchars(implode('</code>, <code>', $access)) . '</code>. Die werken alleen op Windows — er is geen ondersteunde Access-ODBC-driver op Linux.',
        'fix' => 'Wil je naar Linux, migreer deze databases eerst naar MySQL of SQL Server. De verbindingslaag ondersteunt die al.'];
}

function cma_doc_check_iis_version(): array {
    $label = 'IIS-versie — ondersteunt <code>removeServerHeader</code>?';
    $software = (string)($_SERVER['SERVER_SOFTWARE'] ?? '');
    $version  = cma_doc_iis_version();

    if ($version === null) {
        return ['label' => $label, 'status' => 'info',
            'detail' => $software === '' ? 'Serverversie onbekend (geen <code>SERVER_SOFTWARE</code>).' : 'Draait niet op IIS: <code>' . htmlspecialchars($software) . '</code>.',
            'fix' => ''];
    }
    if ($version >= 10) {
        return ['label' => $label, 'status' => 'pass',
            'detail' => '<code>' . htmlspecialchars($software) . '</code> — <code>removeServerHeader="true"</code> wordt hier ondersteund.',
            'fix' => ''];
    }
    return ['label' => $label, 'status' => 'fail',
        'detail' => '<code>' . htmlspecialchars($software) . '</code> — deze IIS kent <code>removeServerHeader</code> <span class="cma-tool__strong">niet</span>. Staat het attribuut in <code>web.config</code>, dan weigert IIS het hele bestand met <code>500.19</code> en is de site onbereikbaar.',
        'fix' => 'Haal <code>removeServerHeader</code> uit <code>&lt;requestFiltering&gt;</code> en gebruik de outbound rewrite of de registrykey — zie <a href="documentation.php?topic=security">Beveiliging</a>.'];
}

/**
 * PHP sets X-Powered-By itself when expose_php=On; the <remove> in web.config
 * only strips headers IIS adds, so it sails straight through and publishes the
 * exact PHP version.
 */
function cma_doc_check_powered_by(): array {
    $label = 'X-Powered-By wordt niet verstuurd';
    if (ini_get('expose_php')) {
        return ['label' => $label, 'status' => 'warn',
            'detail' => '<code>expose_php</code> staat aan — elke response draagt <code>X-Powered-By: PHP/' . htmlspecialchars(PHP_VERSION) . '</code>.',
            'fix' => 'Zet <code>expose_php = Off</code> in php.ini en recycle de app-pool. Het <code>&lt;remove name="X-Powered-By"/&gt;</code> in <code>web.config</code> haalt deze header niet weg — die komt van PHP, niet van IIS.'];
    }
    return ['label' => $label, 'status' => 'pass', 'detail' => '<code>expose_php</code> staat uit.', 'fix' => ''];
}

/**
 * Does this server actually strip the Server header? Both mechanisms the docs
 * describe are version-dependent, so ask the site instead of assuming:
 *   - removeServerHeader="true" needs IIS 10.0+; older IIS doesn't know the
 *     attribute at all.
 *   - the outbound rewrite of RESPONSE_Server needs URL Rewrite, and only
 *     reaches responses that pass through the managed pipeline.
 */
function cma_doc_check_server_header(): array {
    $label = 'Server-header wordt verwijderd (fingerprinting)';

    if (!empty($GLOBALS['_docs_indexing'])) {
        return ['label' => $label, 'status' => 'info', 'detail' => '', 'fix' => ''];
    }
    if (PHP_SAPI === 'cli') {
        return ['label' => $label, 'status' => 'info', 'detail' => 'CLI-context: zelf-test niet uitvoerbaar.', 'fix' => ''];
    }
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '' || !function_exists('curl_init')) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Host onbekend of cURL niet geladen — zelf-test overgeslagen.', 'fix' => ''];
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $ch = curl_init($scheme . '://' . $host . '/');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_NOBODY         => true,
        CURLOPT_HEADER         => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 3,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ]);
    $raw = curl_exec($ch);
    if (curl_errno($ch) !== 0) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'cURL-fout bij zelf-test: ' . htmlspecialchars(curl_error($ch)) . '.', 'fix' => ''];
    }

    $server = '';
    foreach (preg_split('/\r?\n/', (string)$raw) as $line) {
        if (stripos($line, 'Server:') === 0) { $server = trim(substr($line, 7)); break; }
    }

    if ($server === '') {
        return ['label' => $label, 'status' => 'pass', 'detail' => 'Geen <code>Server</code>-header in het antwoord op <code>/</code>.', 'fix' => ''];
    }
    if (stripos($server, 'Microsoft-IIS') === false) {
        return ['label' => $label, 'status' => 'pass', 'detail' => '<code>Server: ' . htmlspecialchars($server) . '</code> — geen IIS-versie zichtbaar.', 'fix' => ''];
    }
    return [
        'label'  => $label,
        'status' => 'warn',
        'detail' => 'De server verstuurt nog <code>Server: ' . htmlspecialchars($server) . '</code> — versie en webserver zijn dus af te lezen. <code>removeServerHeader</code> werkt hier niet (of ontbreekt).',
        'fix'    => 'Zie <a href="documentation.php?topic=security">Beveiliging → Server-header</a> voor het alternatief per IIS-versie.',
    ];
}

/**
 * The outbound Content-Type rule belongs in the PARENT config only. IIS merges
 * outboundRules from parent into child, and two rules sharing a name blow up
 * the whole /cma tree with a 500.50 — so the child carrying it is the defect,
 * not the child missing it.
 */
function cma_doc_check_child_default_content_type(): array {
    $label = 'Child cma/web.config: géén dubbele outbound "Default Content-Type" rule';
    $xml = cma_doc_child_webconfig();
    if ($xml === null) {
        return ['label' => $label, 'status' => 'fail', 'detail' => 'Child <code>cma/web.config</code> niet gevonden.', 'fix' => 'Doe <code>composer update stenversonline/platform</code>.'];
    }
    $inChild  = !empty($xml->xpath("//rewrite/outboundRules/rule[@name='Default Content-Type to text/html']"));
    $parent   = cma_doc_parent_webconfig();
    $inParent = $parent !== null && !empty($parent->xpath("//rewrite/outboundRules/rule[@name='Default Content-Type to text/html']"));

    if ($inChild && $inParent) {
        return ['label' => $label, 'status' => 'fail',
            'detail' => 'De regel staat in <span class="cma-tool__strong">beide</span> configs. IIS merget outbound rules van parent naar child; twee rules met dezelfde naam geven een <code>500.50 URL Rewrite Module Error</code> op de hele <code>/cma</code>-tree.',
            'fix' => 'Haal het <code>&lt;outboundRules&gt;</code>-blok uit <code>cma/web.config</code> — de parent hoort de enige plek te zijn.'];
    }
    if ($inChild) {
        return ['label' => $label, 'status' => 'warn',
            'detail' => 'De regel staat in de child-config maar niet in de parent. Dat werkt, maar zodra de parent hem ook krijgt (migratie 9.9.0, of de fix-knop op deze pagina) botsen de namen en volgt een 500.50.',
            'fix' => 'Verplaats de regel naar de site-root <code>web.config</code>.'];
    }
    if ($inParent) {
        return ['label' => $label, 'status' => 'pass', 'detail' => 'Correct: alleen in de parent, niet in de child.', 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'warn',
        'detail' => 'De regel staat nergens — een response zonder Content-Type wordt door iOS Safari als download aangeboden.',
        'fix' => 'Voeg hem toe aan de <span class="cma-tool__strong">parent</span> web.config (zie de knop bij de parent-check hierboven).'];
}

function cma_doc_check_child_404_handler(): array {
    $label = 'Child cma/web.config: 404 handler → /cma/404.php';
    $xml = cma_doc_child_webconfig();
    if ($xml === null) {
        return ['label' => $label, 'status' => 'fail', 'detail' => 'Child <code>cma/web.config</code> niet gevonden.', 'fix' => 'Doe <code>composer update stenversonline/platform</code>.'];
    }
    $hit = $xml->xpath("//httpErrors/error[@statusCode='404']");
    if (!empty($hit)) {
        return ['label' => $label, 'status' => 'pass', 'detail' => 'Geconfigureerd.', 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'warn', 'detail' => 'Geen custom 404-handler — IIS-default error-pagina verschijnt.', 'fix' => 'Voeg <code>&lt;httpErrors&gt;</code> blok toe.'];
}

function cma_doc_check_env_file(): array {
    $label = 'Actief .env-bestand';
    $root  = cma_doc_site_root();
    // Same order Bootstrap::detectAndLoadEnv() loops the legacy map (L→O→T→A→P).
    $legacy = ['.env.local', '.env.development', '.env.test', '.env.acceptance', '.env.production'];

    // Prefer the file the bootstrap actually loaded. If that global wasn't
    // exposed, re-derive it the SAME way Bootstrap::detectAndLoadEnv does in
    // the single-.env model: a plain .env wins; otherwise the first-existing
    // legacy per-environment file (kept only as fallback for un-migrated boxes).
    $envName = (string)($GLOBALS['_env_file'] ?? '');
    if ($envName === '') {
        if (is_file($root . '/.env')) {
            $envName = '.env';
        } else {
            foreach ($legacy as $cand) {
                if (is_file($root . '/' . $cand)) { $envName = $cand; break; }
            }
            if ($envName === '') { $envName = '.env'; } // genuine fallback
        }
    }

    $envPath = $root . '/' . $envName;
    if (is_file($envPath) && is_readable($envPath)) {
        return ['label' => $label, 'status' => 'pass', 'detail' => '<code>' . htmlspecialchars($envName) . '</code> aanwezig + leesbaar.', 'fix' => ''];
    }
    if (is_file($envPath)) {
        return ['label' => $label, 'status' => 'fail', 'detail' => '<code>' . htmlspecialchars($envName) . '</code> bestaat maar is niet leesbaar voor de IIS-user.', 'fix' => 'Geef leesrechten aan de application-pool identity.'];
    }
    // Geen env-bestand is géén fatale fout: EnvFile::load() geeft dan een lege
    // array terug en alles valt terug op defaults. Meld dus wat je kwijt bent,
    // niet dat de site stuk is — want dat is hij niet.
    return ['label' => $label, 'status' => 'warn',
        'detail' => 'Geen env-bestand op <code>' . htmlspecialchars($root) . '</code> (gezocht: <code>.env</code>, dan legacy <code>.env.local</code>/<code>.env.development</code>/<code>.env.test</code>/<code>.env.acceptance</code>/<code>.env.production</code>). De site draait door op defaults — databaseverbindingen komen uit <code>databases.json</code>, niet hieruit. Wat je wél mist: <code>APP_ENVIRONMENT</code> (dus stille productie-modus, zie de volgende regel), <code>DEPLOY_SECRET</code> (webhook antwoordt 503), en de sleutels voor LLM/OCR, SQL-logging en de profiler.',
        'fix' => 'Alleen nodig als je een van die functies gebruikt. Kopieer dan <code>.env.example</code> naar <code>.env</code> op de site-root.'];
}

function cma_doc_check_app_environment_match(): array {
    // Single-.env model: APP_ENVIRONMENT is a variable INSIDE the loaded file,
    // not a file selector — so there's no file to "match" anymore. Just report
    // the resolved value and which file it came from.
    $label = 'APP_ENVIRONMENT';
    $envName = (string)($GLOBALS['_env_file'] ?? '.env');
    $appEnv  = (string)($GLOBALS['_app_env'] ?? '');
    // $_env_file is de naam die Bootstrap KOOS, niet het bewijs dat hij bestaat.
    // Zonder die controle beweert deze regel "gelezen uit .env" terwijl de check
    // erboven meldt dat er geen env-bestand is.
    $envExists = is_file(cma_doc_site_root() . '/' . $envName);
    $bron = $envExists
        ? 'gelezen uit <code>' . htmlspecialchars($envName) . '</code>'
        : 'er is <span class="cma-tool__strong">geen</span> env-bestand, dus dit is de ingebouwde default';

    if ($appEnv === '' || $appEnv === 'P') {
        $shown = $appEnv === '' ? 'niet gezet → aangenomen P (productie)' : 'P (productie)';
        return ['label' => $label, 'status' => 'info', 'detail' => '<code>' . htmlspecialchars($shown) . '</code> — ' . $bron . '. Errors staan UIT op de pagina (wel gelogd; forceer met <code>FORCE_DEBUG=1</code>).', 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'info', 'detail' => '<code>APP_ENVIRONMENT=' . htmlspecialchars($appEnv) . '</code> — ' . $bron . ' → non-prod, verbose errors AAN.', 'fix' => ''];
}

/**
 * Sluit het onderhoudsscherm de beheerkant af tijdens een deploy?
 *
 * _bootstrap.php is copy-if-absent: een site houdt de versie van zijn eerste
 * installatie, dus een verbeterde gate komt daar nooit vanzelf aan. Vandaar
 * deze controle: hij leest het bestand op de site-root en herkent aan de
 * broncode welke generatie gate er staat. Oudere generaties lieten /cma/
 * ALTIJD door — ook achter een deploy-vlag, terwijl cma/ dan zelf half
 * verwisseld is en de beheerkant fatale fouten toont in plaats van "even
 * geduld".
 */
function cma_doc_check_bootstrap_maintenance_gate(): array {
    $label = 'Onderhoudsscherm dekt ook /cma/';
    $pad = cma_doc_site_root() . '/_bootstrap.php';
    if (!is_file($pad)) {
        return ['label' => $label, 'status' => 'warn',
            'detail' => '<code>_bootstrap.php</code> niet gevonden op de site-root.',
            'fix' => 'Ongebruikelijke opzet — het onderhoudsscherm werkt hier mogelijk helemaal niet. Vergelijk met <code>templates/_bootstrap.php.template</code>.'];
    }
    $bron = (string) @file_get_contents($pad);
    if (strpos($bron, "\$manual && strpos(\$uri, '/cma/')") !== false) {
        return ['label' => $label, 'status' => 'pass',
            'detail' => 'Alleen een handmatige vlag laat <code>/cma/</code> door; tijdens een deploy toont ook de beheerkant het onderhoudsscherm.', 'fix' => ''];
    }
    if (strpos($bron, "strpos(\$uri, '/cma/') === 0") !== false) {
        return ['label' => $label, 'status' => 'warn',
            'detail' => 'Dit <code>_bootstrap.php</code> laat <code>/cma/</code> altijd door — ook tijdens een deploy, terwijl <code>cma/</code> dan half verwisseld is en de beheerkant fatale fouten toont.',
            'fix' => 'Draai <code>composer update stenversonline/platform</code>: staat het oude blok er ongewijzigd in, dan werkt de Installer het vanzelf bij. Blijft deze melding staan, dan is het blok site-eigen aangepast — neem het dan met de hand over uit <code>templates/_bootstrap.php.template</code>.'];
    }
    if (strpos($bron, 'maintenance.flag') === false) {
        return ['label' => $label, 'status' => 'fail',
            'detail' => 'Dit <code>_bootstrap.php</code> kent geen onderhoudsvlag: bezoekers zien tijdens een update stapels fouten in plaats van "even geduld".',
            'fix' => 'Neem het onderhoudsblok over uit <code>templates/_bootstrap.php.template</code>.'];
    }
    return ['label' => $label, 'status' => 'info',
        'detail' => 'Er staat een onderhoudsblok, maar niet in een vorm die deze controle herkent — waarschijnlijk site-eigen aangepast.',
        'fix' => 'Vergelijk zelf met <code>templates/_bootstrap.php.template</code>: laat een deploy-vlag <code>/cma/</code> afsluiten en een handmatige vlag niet.'];
}

function cma_doc_check_deploy_secret(): array {
    // Read DEPLOY_SECRET length WITHOUT echoing the value. Privacy.
    $label = 'DEPLOY_SECRET';
    $secret = (string)(getenv('DEPLOY_SECRET') ?: ($_ENV['DEPLOY_SECRET'] ?? ''));
    if ($secret === '') {
        // Belt-and-braces: scan the .env directly in case the value wasn't exposed to getenv()
        $envFile = cma_doc_site_root() . '/' . ($GLOBALS['_env_file'] ?? '.env');
        if (is_file($envFile)) {
            foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if (preg_match('/^\s*DEPLOY_SECRET\s*=\s*["\']?([^"\'\r\n#]+)/', $line, $m)) {
                    $secret = trim($m[1]);
                    break;
                }
            }
        }
    }
    if ($secret === '') {
        return ['label' => $label, 'status' => 'warn', 'detail' => 'Niet gezet — deploy-webhook returnt 503. OK voor dev-machines zonder webhook.', 'fix' => 'Genereer met <code>openssl rand -hex 32</code> en zet in <code>.env</code>.'];
    }
    $len = strlen($secret);
    if ($len >= 32 && ctype_xdigit($secret)) {
        return ['label' => $label, 'status' => 'pass', 'detail' => 'Gezet, ' . $len . ' hex-chars.', 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'warn', 'detail' => 'Gezet, ' . $len . ' chars — niet hex of korter dan 32. Webhook werkt maar entropie is laag.', 'fix' => 'Roteer met <code>openssl rand -hex 32</code> + zelfde waarde in GitHub-webhook.'];
}

/**
 * Draait de deploy de migraties, en staat er nog werk open? Een site die op
 * DEPLOY_MIGRATE=0 staat én openstaande migraties heeft, draait nieuwe code op
 * een oud schema — dat is het geval dat je hier wilt zien staan.
 */
function cma_doc_check_deploy_migrations(): array {
    $label = 'Migraties bij deploy';
    $runner = cma_doc_site_root() . '/cma/migrate.php';
    if (!is_file($runner)) {
        return ['label' => $label, 'status' => 'fail', 'detail' => '<code>cma/migrate.php</code> ontbreekt — de deploy kan geen migraties draaien.', 'fix' => 'Draai een <code>composer update stenversonline/platform</code>; de Installer zet het bestand terug.'];
    }

    $setting = (string)(getenv('DEPLOY_MIGRATE') ?: ($_ENV['DEPLOY_MIGRATE'] ?? ''));
    $uit = ($setting === '0' || $setting === '-');

    $openstaand = null;
    try {
        $service = new \Cma\Services\MigrationService(false);
        $openstaand = count($service->getPendingMigrations());
    } catch (\Throwable $e) {
        $openstaand = null;
    }

    if ($uit) {
        $detail = 'Uitgeschakeld (<code>DEPLOY_MIGRATE=' . htmlspecialchars($setting) . '</code>) — migraties draai je zelf.';
        if ($openstaand !== null && $openstaand > 0) {
            return ['label' => $label, 'status' => 'fail', 'detail' => $detail . ' Er staan nu <span class="cma-tool__strong">' . $openstaand . '</span> migratie(s) open.', 'fix' => 'Draai ze via <a href="tools.php?tool=migrations" target="_top">Migraties</a> of <code>php cma/migrate.php</code>.'];
        }
        return ['label' => $label, 'status' => 'warn', 'detail' => $detail . ' Op dit moment staat er niets open.', 'fix' => 'Zet <code>DEPLOY_MIGRATE=1</code> om ze door de deploy te laten toepassen.'];
    }

    if ($openstaand === null) {
        return ['label' => $label, 'status' => 'warn', 'detail' => 'Aan (standaard), maar de openstaande migraties zijn niet op te vragen — database niet bereikbaar?', 'fix' => 'Controleer de <code>data</code>-verbinding.'];
    }
    if ($openstaand > 0) {
        return ['label' => $label, 'status' => 'warn', 'detail' => 'Aan, maar er staan <span class="cma-tool__strong">' . $openstaand . '</span> migratie(s) open — de laatste deploy heeft ze niet toegepast.', 'fix' => 'Bekijk de <a href="logreader.php?log=deploy">deploy-log</a>: draaide de stap, en met welke exitcode?'];
    }
    return ['label' => $label, 'status' => 'pass', 'detail' => 'Aan; niets openstaand.', 'fix' => ''];
}

function cma_doc_check_dir_writable(string $relPath, string $description, string $severityIfMissing = 'fail'): array {
    $label = $description;
    $path = cma_doc_site_root() . '/' . $relPath;
    if (!is_dir($path)) {
        return ['label' => $label, 'status' => $severityIfMissing, 'detail' => '<code>' . htmlspecialchars($relPath) . '/</code> bestaat niet.', 'fix' => 'Maak de directory aan en geef schrijfrechten aan de IIS-user.'];
    }
    if (!is_writable($path)) {
        return ['label' => $label, 'status' => 'fail', 'detail' => '<code>' . htmlspecialchars($relPath) . '/</code> bestaat maar is niet schrijfbaar voor de IIS-user.', 'fix' => 'Geef Modify-rechten aan de application-pool identity.'];
    }
    return ['label' => $label, 'status' => 'pass', 'detail' => '<code>' . htmlspecialchars($relPath) . '/</code> schrijfbaar.', 'fix' => ''];
}

function cma_doc_check_logs_dir(): array {
    return cma_doc_check_dir_writable('.logs', '.logs/ — deploy/, perf/, phperrors/');
}

function cma_doc_check_data_logs_dir(): array {
    return cma_doc_check_dir_writable('.logs', '.logs/ — app/performance/debug logs', 'warn');
}

function cma_doc_check_cache_dir(): array {
    return cma_doc_check_dir_writable('cache', 'cache/ — OpCache + form-cache', 'warn');
}

/**
 * Krijgt een bezoeker zijn CSS en JS gecomprimeerd?
 *
 * Zelf-test, want dit is niet aan de PHP-kant af te lezen: <urlCompression> in web.config
 * zet compressie alleen aan voor de URL-ruimte, terwijl de module die het werk doet een
 * Windows-onderdeel is dat los geïnstalleerd moet zijn. Staat dat onderdeel er niet, dan
 * ziet de configuratie er goed uit en gebeurt er niets — een site kan zo jarenlang alles
 * ongecomprimeerd uitserveren zonder één signaal.
 *
 * Vraagt tweemaal hetzelfde bestand op, en dat is geen slordigheid. IIS comprimeert een
 * statisch bestand pas als het "frequent" wordt opgevraagd (frequentHitThreshold, standaard
 * 2 hits binnen frequentHitTimePeriod van 10 seconden) en bewaart het resultaat dan in
 * zijn map met gecomprimeerde bestanden. Eén losse meting komt onder die drempel en geeft
 * dus altijd "niet gecomprimeerd" terug, ook op een server waar alles goed staat. Het
 * antwoord op de tweede vraag is het antwoord dat telt.
 */
function cma_doc_check_static_compression(): array {
    $label = 'Statische CSS/JS worden gecomprimeerd verstuurd';

    if (!empty($GLOBALS['_docs_indexing'])) {
        return ['label' => $label, 'status' => 'info', 'detail' => '', 'fix' => ''];
    }
    if (PHP_SAPI === 'cli') {
        return ['label' => $label, 'status' => 'info', 'detail' => 'CLI-context: zelf-test niet uitvoerbaar.', 'fix' => ''];
    }
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '' || !function_exists('curl_init')) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Host onbekend of cURL niet geladen, zelf-test overgeslagen.', 'fix' => ''];
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $url    = $scheme . '://' . $host . '/library/css/lib-variables.min.css';

    $vraag = static function (string $url): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_NOBODY         => true,
            CURLOPT_HTTPHEADER     => ['Accept-Encoding: gzip, deflate, br'],
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $kop  = (string) curl_exec($ch);
        return [$kop, (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), (string) curl_error($ch)];
    };
    $codering = static function (string $kop): string {
        return preg_match('/^content-encoding:\s*(\S+)/mi', $kop, $m) ? strtolower(trim($m[1])) : '';
    };

    [$kop1, $code, $fout] = $vraag($url);
    if ($kop1 === '' || $code === 0) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Zelf-test mislukte: ' . htmlspecialchars($fout ?: 'geen antwoord', ENT_QUOTES, 'UTF-8'), 'fix' => ''];
    }
    if ($code !== 200) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Testbestand gaf HTTP ' . $code . ' — controle niet uitgevoerd.', 'fix' => ''];
    }
    $eerste = $codering($kop1);
    [$kop2] = $vraag($url);
    $tweede = $codering($kop2);

    if ($tweede !== '') {
        $detail = 'Ja, als <code>' . htmlspecialchars($tweede, ENT_QUOTES, 'UTF-8') . '</code>.';
        if ($eerste === '') {
            $detail .= ' De eerste aanvraag kwam nog onverpakt terug: IIS comprimeert een statisch bestand pas vanaf de tweede hit '
                . 'binnen tien seconden (<code>frequentHitThreshold</code>). Voor druk bezochte bestanden maakt dat niets uit; '
                . 'wil je ook de allereerste bezoeker dekken, zet die drempel dan op 1.';
        }
        return ['label' => $label, 'status' => 'pass', 'detail' => $detail, 'fix' => ''];
    }

    return [
        'label'  => $label,
        'status' => 'fail',
        'detail' => 'Nee — <code>' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '</code> komt ook bij een tweede aanvraag zonder '
            . '<code>Content-Encoding</code> terug, dus CSS en JS gaan onverpakt over de lijn. Dat is ruwweg vier keer zoveel als nodig.',
        'fix'    => 'Dit is geen instelling in <code>web.config</code>: <code>&lt;urlCompression&gt;</code> zet het alleen aan, de module moet er zijn. '
            . 'Installeer in Serverbeheer → Webserver (IIS) → Prestaties het onderdeel <span class="cma-tool__strong">Statische inhoudscompressie</span> '
            . '(en Dynamische inhoudscompressie voor de HTML zelf) en herstart IIS. '
            . 'Let daarna op de mime-typen: <code>text/css</code> en <code>application/javascript</code> moeten in de <code>staticTypes</code> van '
            . '<code>httpCompression</code> staan (applicationHost.config).',
    ];
}

/**
 * Gaan er assets onverkleind de deur uit?
 *
 * De serveerlaag valt terug op de bron zodra de .min ontbreekt of ouder is. Dat is de
 * veilige keuze en een stille: niets zegt dat een site een stylesheet van 137 KB
 * uitserveert waar 118 KB volstaat. Vandaar deze regel in de doc.
 *
 * Splitst bewust naar eigenaar. Het platform bouwt zijn eigen mappen vóór een release
 * (MinifiedAssetsTest bewaakt dat), dus staat daar iets tussen, dan hoort de melding bij
 * het platform. assets/ is van de site zelf: die bouwt het platform niet en die heeft een
 * eigen buildstap in zijn eigen repo nodig.
 */
function cma_doc_check_assets_minified(): array {
    $label = 'CSS/JS worden verkleind geserveerd';
    $root = dirname(__DIR__, 2);
    $mappen = [
        'platform' => ['library', 'library/css', 'library/webcomponents', 'cma/assets/css', 'cma/assets/js'],
        'site'     => ['assets/css', 'assets/js'],
    ];

    $per = ['platform' => [], 'site' => []];
    foreach ($mappen as $eigenaar => $lijst) {
        foreach ($lijst as $dir) {
            $pad = $root . '/' . $dir;
            if (!is_dir($pad)) { continue; }
            foreach ((glob($pad . '/*.{css,js}', GLOB_BRACE) ?: []) as $src) {
                if (preg_match('/\.min\.(css|js)$/i', $src)) { continue; }
                $min = preg_replace('/\.(css|js)$/i', '.min.$1', $src);
                if (is_file($min) && filemtime($min) >= filemtime($src)) { continue; }
                $per[$eigenaar][$dir . '/' . basename($src)] = (int) filesize($src);
            }
        }
    }

    if ($per['platform'] === [] && $per['site'] === []) {
        return ['label' => $label, 'status' => 'pass', 'detail' => 'Elke bron heeft een actuele <code>.min</code>.', 'fix' => ''];
    }

    $noem = static function (array $lijst): string {
        arsort($lijst);
        $regels = [];
        foreach (array_slice($lijst, 0, 5, true) as $rel => $bytes) {
            $regels[] = '<code>' . htmlspecialchars($rel, ENT_QUOTES, 'UTF-8') . '</code> (' . cma_doc_format_bytes($bytes) . ')';
        }
        if (count($lijst) > 5) { $regels[] = 'en nog ' . (count($lijst) - 5); }
        return implode(', ', $regels);
    };

    $detail = [];
    if ($per['platform'] !== []) {
        $detail[] = '<span class="cma-tool__strong">Platform (' . count($per['platform']) . '):</span> ' . $noem($per['platform'])
            . ' — dit hoort niet te kunnen; meld het, want de site kan het zelf niet bouwen.';
    }
    if ($per['site'] !== []) {
        $detail[] = '<span class="cma-tool__strong">Site (' . count($per['site']) . ', '
            . cma_doc_format_bytes(array_sum($per['site'])) . '):</span> ' . $noem($per['site']);
    }

    return [
        'label'  => $label,
        'status' => $per['platform'] !== [] ? 'fail' : 'warn',
        'detail' => implode('<br>', $detail),
        'fix'    => 'De site bouwt zijn eigen <code>assets/</code>: voeg een buildstap toe aan de site-repo '
            . '(<code>terser</code> voor JS, <code>lightningcss</code> voor CSS) en commit de <code>.min</code>-bestanden ernaast. '
            . 'Bouwen tijdens <code>composer update</code> kan niet — die gereedschappen zitten niet in het pakket.',
    ];
}

/** Bytes leesbaar maken voor de check-tabellen. */
function cma_doc_format_bytes(int $bytes): string {
    $units = ['B', 'KB', 'MB', 'GB'];
    $i = 0;
    while ($bytes >= 1024 && $i < count($units) - 1) { $bytes = (int) round($bytes / 1024); $i++; }
    return $bytes . ' ' . $units[$i];
}

function cma_doc_check_error_mail(): array {
    $label = 'Foutmeldingen per mail';
    $on = \App\Library\EnvFile::flag('ERROR_MAIL_ENABLED');
    $to = trim((string) \App\Library\EnvFile::value('ERROR_MAIL_TO'));
    if (!$on) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Uit — fouten worden alleen gelogd.', 'fix' => 'Aanzetten via Beheerstools → Systeeminstellingen.'];
    }
    if ($to === '') {
        return ['label' => $label, 'status' => 'warn', 'detail' => 'Aan, maar <code>ERROR_MAIL_TO</code> is leeg — er wordt niets verstuurd.', 'fix' => 'Vul een ontvanger in bij Beheerstools → Systeeminstellingen.'];
    }
    return ['label' => $label, 'status' => 'pass', 'detail' => 'Aan, naar <code>' . htmlspecialchars($to) . '</code>.'];
}

function cma_doc_check_notfound_mail(): array {
    $label = '404-overzicht per mail';
    $on = \App\Library\EnvFile::flag('NOTFOUND_MAIL_ENABLED');
    $to = trim((string) \App\Library\EnvFile::value('NOTFOUND_MAIL_TO'));
    if (!$on) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Uit — 404\'s worden alleen gelogd.', 'fix' => 'Aanzetten via Beheerstools → Systeeminstellingen.'];
    }
    if ($to === '') {
        return ['label' => $label, 'status' => 'warn', 'detail' => 'Aan, maar <code>NOTFOUND_MAIL_TO</code> is leeg — er wordt niets verstuurd.', 'fix' => 'Vul een ontvanger in bij Beheerstools → Systeeminstellingen.'];
    }
    $yesterday = date('Y-m-d', strtotime('yesterday'));
    $sent = is_file(dirname(__DIR__, 2) . '/.logs/404/digest_' . $yesterday . '.sent');
    return ['label' => $label, 'status' => 'pass', 'detail' => 'Aan, naar <code>' . htmlspecialchars($to) . '</code>. Overzicht van ' . $yesterday . ($sent ? ' is verstuurd.' : ' is nog niet verstuurd (gaat bij het eerstvolgende request, als er een log van die dag is).')];
}

function cma_doc_check_hack_list(): array {
    $label = 'Hacklijst';
    $lijsten = \App\Library\NotFoundLists::forSite(dirname(__DIR__, 2))->all();
    $hack = count($lijsten[\App\Library\NotFoundLists::HACK]);
    $genegeerd = count($lijsten[\App\Library\NotFoundLists::IGNORE]);
    if ($hack === 0) {
        return ['label' => $label, 'status' => 'warn', 'detail' => 'De hacklijst is leeg: geen enkele 404 telt als hackpoging, dus er wordt ook niemand geblokkeerd. Genegeerd: ' . $genegeerd . ' patroon/patronen.', 'fix' => 'Zet patronen op de lijst via Logbestanden lezen → 404 → Patronen, of vanuit het detailvenster van een 404-regel.'];
    }
    return ['label' => $label, 'status' => 'pass', 'detail' => $hack . ' patroon/patronen op de hacklijst, ' . $genegeerd . ' genegeerd (<code>data/notfound_lists.json</code>).'];
}

function cma_doc_check_hack_files_writable(): array {
    $label = 'Schrijfrechten lijsten en blokkades';
    $root = dirname(__DIR__, 2);
    $nietSchrijfbaar = [];
    // Bestaat een map nog niet, dan maakt de code hem aan: dan telt de ouder.
    foreach (['data' => $root . '/data', '.logs/404' => $root . '/.logs/404'] as $naam => $map) {
        $test = $map;
        while (!is_dir($test) && dirname($test) !== $test) {
            $test = dirname($test);
        }
        if (!is_writable($test)) {
            $nietSchrijfbaar[] = $naam;
        }
    }
    if ($nietSchrijfbaar !== []) {
        return ['label' => $label, 'status' => 'fail', 'detail' => 'Niet schrijfbaar voor de app-pool: <code>' . implode('</code>, <code>', $nietSchrijfbaar) . '</code>. Patronen opslaan, hits tellen en blokkeren mislukken dan.', 'fix' => 'Geef de app-pool-identiteit schrijfrechten op die map(pen).'];
    }
    return ['label' => $label, 'status' => 'pass', 'detail' => '<code>data/</code> en <code>.logs/404/</code> zijn schrijfbaar.'];
}

function cma_doc_check_hackguard_404(): array {
    $label = 'Hackpogingen blokkeren';
    if (!\App\Library\Settings::get('hack_block_enabled')) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Uit — hackpogingen worden alleen apart geteld, niet geblokkeerd.', 'fix' => 'Aanzetten via Beheerstools → Systeeminstellingen → Beveiliging.'];
    }
    $handler = dirname(__DIR__, 2) . '/404.php';
    $source = is_file($handler) ? (string) file_get_contents($handler) : '';
    if (strpos($source, 'hackguard.inc') === false) {
        return ['label' => $label, 'status' => 'fail',
            'detail' => is_file($handler)
                ? 'Aan, maar <code>404.php</code> op de site-root roept <code>cma/hackguard.inc</code> niet aan. IIS stuurt een ontbrekend bestand rechtstreeks naar <code>404.php</code>, zonder bootstrap — dus daar wordt niets geteld en wordt niemand geblokkeerd.'
                : 'Aan, maar er staat geen <code>404.php</code> op de site-root.',
            'fix' => 'Zet bovenaan <code>404.php</code>, vóór het loggen: <code>require __DIR__ . \'/cma/hackguard.inc\';</code> — een ongewijzigd <code>404.php</code> werkt de Installer zelf bij met <code>composer update</code>.'];
    }
    $blocks = count((new \App\Library\HackBlocker(dirname(__DIR__, 2)))->blocks());
    return ['label' => $label, 'status' => 'pass', 'detail' => 'Aan: meer dan ' . (int) \App\Library\Settings::get('hack_block_threshold') . ' hackpogingen in ' . (int) \App\Library\Settings::get('hack_block_window_minutes') . ' minuten → ' . (int) \App\Library\Settings::get('hack_block_duration_minutes') . ' minuten 403. Nu ' . $blocks . ' IP(\'s) geblokkeerd.'];
}

/**
 * The registry as documentation: one table per group, straight from
 * App\Library\Settings::definitions(), so the topic cannot drift from the screen.
 */
function cma_doc_render_settings_tables(): void {
    $groups = \Cma\Services\SystemSettings::groupedDefinitions();
    foreach (\App\Library\Settings::definitions() as $key => $def) {
        if (!empty($def['hidden'])) {
            $slug = $def['group'];
            $groups[$slug]['rows'][$key] = $def;
            $groups[$slug]['caption'] = $groups[$slug]['caption'] ?? $slug;
        }
    }
    foreach ($groups as $group) {
        echo '<h4>' . htmlspecialchars($group['caption']) . '</h4>' . PHP_EOL;
        echo '<table class="listtable"><thead><tr class="listheader"><th class="docs-kol-220">Variabele</th><th class="docs-kol-110">Default</th><th class="docs-kol-180">Instelling</th><th>Gelezen door &amp; effect</th></tr></thead><tbody>' . PHP_EOL;
        foreach ($group['rows'] as $key => $def) {
            $default = $def['default'];
            if (is_bool($default)) {
                $default = $def['type'] === 'flag' ? ($default ? '1' : '0') : ($default ? 'true' : 'false');
            } elseif (is_array($default)) {
                $default = implode(',', $default);
            }
            $default = (string) $default === '' ? 'leeg' : '<code>' . htmlspecialchars((string) $default) . '</code>';
            $notes = [];
            if (!empty($def['app'])) {
                $notes[] = 'Terugval: <code>' . htmlspecialchars(implode('</code>, <code>', (array) $def['app'])) . '</code> uit app.php.';
            }
            if (!empty($def['client'])) {
                $notes[] = 'Ook in de browser als <code>window.CMA.settings.' . htmlspecialchars($def['client']) . '</code>.';
            }
            if ($def['type'] === 'secret') {
                $notes[] = 'Geheim: het scherm toont de waarde nooit terug.';
            }
            if (!empty($def['hidden'])) {
                $notes[] = 'Niet op het scherm; alleen via het env-bestand.';
            }
            echo '<tr><td><code>' . htmlspecialchars($def['env']) . '</code></td><td>' . $default . '</td><td>' . htmlspecialchars($def['label']) . '</td><td>'
                . htmlspecialchars((string) ($def['doc'] ?? $def['hint'] ?? '')) . ($notes !== [] ? ' ' . implode(' ', $notes) : '') . '</td></tr>' . PHP_EOL;
        }
        echo '</tbody></table>' . PHP_EOL;
    }
}

function cma_doc_check_settings_registry(): array {
    $label = 'Instellingenregister compleet';
    $problems = [];
    $clients = [];
    $groups = \App\Library\Settings::groups();
    foreach (\App\Library\Settings::definitions() as $key => $def) {
        foreach (['env', 'type', 'group', 'label', 'hint', 'doc'] as $field) {
            if (!isset($def[$field]) || $def[$field] === '') {
                $problems[] = "$key mist $field";
            }
        }
        if (isset($def['group']) && !isset($groups[$def['group']])) {
            $problems[] = "$key: onbekende groep " . $def['group'];
        }
        if (!empty($def['client'])) {
            if ($def['type'] === 'secret') {
                $problems[] = "$key: een secret hoort niet in de browser";
            }
            if (isset($clients[$def['client']])) {
                $problems[] = "$key: browsernaam " . $def['client'] . ' is al van ' . $clients[$def['client']];
            }
            $clients[$def['client']] = $key;
        }
    }
    if ($problems !== []) {
        return ['label' => $label, 'status' => 'fail', 'detail' => htmlspecialchars(implode('; ', $problems)), 'fix' => 'Vul de ontbrekende velden aan in App\\Library\\Settings (of in settings_extra van deze site).'];
    }
    return ['label' => $label, 'status' => 'pass', 'detail' => count(\App\Library\Settings::definitions()) . ' instellingen, elk met groep, label, hint en documentatie.'];
}

function cma_doc_check_settings_extra(): array {
    $label = 'settings_extra: eigen instellingen van deze site';
    $config = \App\Library\Application::get('settings_extra', []);
    $rejected = \App\Library\Settings::rejectedExtra();
    if ((!is_array($config) || $config === []) && $rejected === []) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Geen eigen instellingen geregistreerd. Dat is een keuze, geen fout.', 'fix' => ''];
    }
    $accepted = array_diff(array_keys(is_array($config) ? $config : []), array_keys($rejected));
    if ($rejected !== []) {
        $lines = [];
        foreach ($rejected as $key => $reason) {
            $lines[] = htmlspecialchars((string) $key) . ': ' . htmlspecialchars($reason);
        }
        return ['label' => $label, 'status' => 'fail', 'detail' => 'Overgeslagen: ' . implode('; ', $lines) . ($accepted !== [] ? '. Geaccepteerd: ' . htmlspecialchars(implode(', ', $accepted)) : ''), 'fix' => 'Pas de definitie in app.php aan; het register noemt per sleutel wat er mist.'];
    }
    return ['label' => $label, 'status' => 'pass', 'detail' => 'Geaccepteerd: ' . htmlspecialchars(implode(', ', $accepted)) . '.'];
}

function cma_doc_check_settings_env_documented(): array {
    // The registry renders its own tables; a hand-written row for the same
    // variable would be a second, drifting description.
    $label = 'Env-documentatie zonder dubbelingen';
    $src = (string) file_get_contents(__FILE__);
    // Leading newline: this very function mentions the name in a string.
    $start = strpos($src, "\nfunction render_doc_environment(): void");
    $end = strpos($src, "\nfunction ", $start + 10);
    $hand = substr($src, $start, $end - $start);
    $hand = preg_replace('/cma_doc_render_settings_tables\(\);/', '', $hand);
    preg_match_all('/<tr><td><code>([A-Z][A-Z0-9_]+)<\/code><\/td>/', $hand, $m);
    $registry = array_map(static fn ($d) => $d['env'], \App\Library\Settings::definitions());
    $dupes = array_values(array_intersect(array_unique($m[1]), $registry));
    if ($dupes !== []) {
        return ['label' => $label, 'status' => 'warn', 'detail' => 'Handgeschreven rij voor een registervariabele: <code>' . implode('</code>, <code>', $dupes) . '</code>.', 'fix' => 'Verwijder de handgeschreven rij; de gegenereerde tabel beschrijft de variabele al.'];
    }
    return ['label' => $label, 'status' => 'pass', 'detail' => 'Elke registervariabele staat één keer op de pagina.'];
}

function cma_doc_check_mail_sender(): array {
    $label = 'Afzenderadres van deze site';
    $s = \App\Library\Email::resolveSender();
    if (!$s['configured']) {
        return ['label' => $label, 'status' => 'warn', 'detail' => 'Niet ingesteld — mail gaat vanaf het terugvaladres <code>' . htmlspecialchars($s['email']) . '</code> met een melding bovenaan de mail.', 'fix' => 'Vul het afzenderadres in bij Beheerstools → Systeeminstellingen → Mailserver (of email_from in app.php).'];
    }
    $bron = ['env' => 'MAIL_FROM', 'app' => 'email_from in app.php', 'legacy' => 'het adres in email_fromname (app.php)'][$s['source']] ?? $s['source'];
    return ['label' => $label, 'status' => 'pass', 'detail' => '<code>' . htmlspecialchars($s['email']) . '</code> (' . htmlspecialchars($s['name']) . '), uit ' . htmlspecialchars($bron) . '.'];
}

function cma_doc_check_php_error_log(): array {
    $label = 'php.ini error_log destination';
    $cfg = ini_get('error_log');
    if ($cfg === '' || $cfg === false) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Niet expliciet geconfigureerd — gaat naar webserver default (IIS event log of stderr).', 'fix' => 'Stel in <code>php.ini</code> in: <code>error_log = "C:\\…\\logs\\php_errors.log"</code>.'];
    }
    if (!file_exists($cfg) && !is_writable(dirname($cfg))) {
        return ['label' => $label, 'status' => 'fail', 'detail' => 'Geconfigureerd op <code>' . htmlspecialchars($cfg) . '</code> maar pad niet bestaande + dir niet schrijfbaar.', 'fix' => 'Maak het pad aan en geef rechten.'];
    }
    if (file_exists($cfg) && !is_writable($cfg)) {
        return ['label' => $label, 'status' => 'fail', 'detail' => '<code>' . htmlspecialchars($cfg) . '</code> bestaat maar is niet schrijfbaar.', 'fix' => 'Geef Modify-rechten.'];
    }
    $detail = '<code>' . htmlspecialchars($cfg) . '</code> schrijfbaar.';
    // Dagbestanden erbij: dan zie je meteen of de rotatie loopt en hoeveel er ligt.
    $daily = glob(dirname($cfg) . '/php_errors_*.log') ?: [];
    if ($daily !== []) {
        $bytes = 0;
        foreach ($daily as $file) { $bytes += (int) @filesize($file); }
        $detail .= ' Rotatie actief: ' . count($daily) . ' dagbestand(en), samen ' . cma_doc_format_bytes($bytes) . '.';
    }
    $legacy = dirname($cfg) . '/php_errors.log';
    if (is_file($legacy) && @filesize($legacy) > 50 * 1024 * 1024) {
        $omvang = cma_doc_format_bytes((int) @filesize($legacy));
        // Onderscheid het geval waarin dit bestand nog de LEVENDE bestemming is: dan
        // is de omvang geen restant maar een lopend probleem. Elke notice is een
        // schrijfactie, dus een pagina die er duizenden per render produceert betaalt
        // dat in schijf-I/O — dat is een prestatieprobleem, niet alleen rommel.
        $live = @realpath($cfg) === @realpath($legacy);
        if ($live) {
            return ['label' => $label, 'status' => 'warn',
                'detail' => $detail . ' Dit bestand is ' . $omvang . ' groot en is de actieve bestemming: er is geen dagrotatie, dus het blijft groeien.',
                'fix' => 'Zet dagrotatie aan (dan schrijft het platform naar <code>php_errors_&lt;datum&gt;.log</code>) en archiveer dit bestand. '
                    . 'Groeit het snel, kijk dan eerst WAT er in staat: een herhaalde notice (bijvoorbeeld "Undefined property") '
                    . 'kost bij elke request schijf-I/O en maakt de pagina traag.'];
        }
        return ['label' => $label, 'status' => 'warn',
            'detail' => $detail . ' Daarnaast ligt er nog een ongeroteerd <code>php_errors.log</code> van ' . $omvang . '.',
            'fix' => 'De rotatie schrijft er niet meer naartoe; verwijder of archiveer het handmatig.'];
    }
    return ['label' => $label, 'status' => 'pass', 'detail' => $detail, 'fix' => ''];
}

function cma_doc_check_vendor_in_sync(): array {
    $label = 'Platform versie (uit composer.json)';
    if (!class_exists('\\App\\Library\\Bootstrap')) {
        return ['label' => $label, 'status' => 'warn', 'detail' => 'Bootstrap-class niet geladen.', 'fix' => ''];
    }
    // getPlatformVersion() leest het "version"-veld uit de eigen
    // composer.json van het pakket (gecached), dus er is niets meer om te laten
    // afwijken. We tonen de gedetecteerde versie en waarschuwen alleen als de
    // fallback-constante gebruikt wordt (composer.json onleesbaar).
    $detected = \App\Library\Bootstrap::getPlatformVersion();
    $pkgComposer = \App\Library\Bootstrap::getRootDir() . '/vendor/stenversonline/platform/composer.json';
    $composerVer = '';
    if (is_file($pkgComposer)) {
        $data = json_decode((string)file_get_contents($pkgComposer), true);
        $composerVer = is_array($data) ? (string)($data['version'] ?? '') : '';
    }
    if ($composerVer === '' && $detected === \App\Library\Bootstrap::VERSION) {
        return ['label' => $label, 'status' => 'warn', 'detail' => 'composer.json onleesbaar; fallback-constante <code>' . htmlspecialchars($detected) . '</code> in gebruik.', 'fix' => 'Controleer <code>vendor/stenversonline/platform/composer.json</code>.'];
    }
    return ['label' => $label, 'status' => 'pass', 'detail' => 'Versie: <code>' . htmlspecialchars($detected) . '</code> (uit composer.json).', 'fix' => ''];
}

/**
 * Every `$schema` reference in the site's JSON config must resolve.
 *
 * A JSON `$schema` value is relative to the referencing file's own directory,
 * so a definition that moves between assets/forms/ and cma/assets/forms/
 * definitions/ needs a different number of ../ steps. When it is wrong the
 * editor silently drops validation and IntelliSense — nothing warns, so this
 * is exactly the kind of drift that only a live check surfaces.
 */
function cma_doc_check_json_schema_refs(): array {
    $label = '$schema-verwijzingen in JSON-config';
    $root = cma_doc_site_root();
    $schemaDir = $root . '/cma/config/schema';
    if (!is_dir($schemaDir)) {
        return ['label' => $label, 'status' => 'warn', 'detail' => '<code>cma/config/schema/</code> ontbreekt.', 'fix' => 'Draai <code>composer update stenversonline/platform</code>.'];
    }

    $broken = [];
    $checked = 0;
    foreach (['data', 'assets/forms', 'assets/datastores', 'assets/contentblocks', 'cma', 'cma/config', 'cma/assets/forms/definitions', 'cma/assets/contentblocks'] as $relDir) {
        foreach (glob($root . '/' . $relDir . '/*.json') ?: [] as $path) {
            $src = (string)file_get_contents($path);
            if (!preg_match('/"\$schema"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $src, $m)) {
                continue;
            }
            if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $m[1])) {
                continue;
            }
            $checked++;
            // The reference must land ON a schema, not merely on a file that
            // happens to exist: a `$schema` pointing at an ordinary JSON
            // document resolves fine and validates nothing.
            $target = realpath(dirname($path) . '/' . $m[1]);
            if ($target === false || dirname($target) !== realpath($schemaDir)) {
                $broken[] = $relDir . '/' . basename($path);
            }
        }
    }

    if ($checked === 0) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Geen JSON-bestanden met een lokale <code>$schema</code> gevonden.', 'fix' => ''];
    }
    if ($broken === []) {
        return ['label' => $label, 'status' => 'pass', 'detail' => $checked . ' verwijzing(en) gecontroleerd, alle oplosbaar.', 'fix' => ''];
    }

    $sample = array_slice($broken, 0, 5);
    $rest = count($broken) - count($sample);
    return [
        'label' => $label,
        'status' => 'fail',
        'detail' => count($broken) . ' van ' . $checked . ' verwijzing(en) wijzen naar een niet-bestaand schema: <code>'
            . implode('</code>, <code>', array_map('htmlspecialchars', $sample)) . '</code>'
            . ($rest > 0 ? ' (+' . $rest . ' meer)' : '') . '.',
        'fix' => 'Draai de openstaande <a href="tools_migrations.php">migraties</a> — die herberekenen elke verwijzing vanuit de map van het bestand zelf.',
    ];
}

/**
 * Staan de per-site configs in data/ er, en de pagina's die het platform bij een
 * release neerzet?
 *
 * De Installer maakt ze aan als ze ontbreken, dus een gat hier betekent dat er sinds
 * die release geen `composer update` meer gedraaid heeft — of dat de map niet
 * beschrijfbaar is. Een legacy-naam telt mee: op een site die nog `data/menu.json`
 * gebruikt hoort er géén lege `data/cma_menu.json` naast te staan, want die zou het
 * echte menu overschaduwen.
 */
function cma_doc_check_site_defaults(): array {
    $label = 'Standaardbestanden van een installatie';
    $root  = cma_doc_site_root();

    // config => legacy-naam die net zo goed is (null = geen)
    $configs = [
        'cma_menu.json'       => 'menu.json',
        'cma_reports.json'    => 'reports.json',
        'cma_tools.json'      => 'tools.json',
        'cma_branding.json'   => 'app.json',
        'databases.json'      => null,
        'image-profiles.json' => null,
    ];

    $missing = [];
    foreach ($configs as $naam => $legacy) {
        if (is_file($root . '/data/' . $naam)) {
            continue;
        }
        if ($legacy !== null && is_file($root . '/data/' . $legacy)) {
            continue;
        }
        $missing[] = 'data/' . $naam;
    }
    foreach (['404.php', 'src/pages/maintenance.php'] as $pagina) {
        if (!is_file($root . '/' . $pagina)) {
            $missing[] = $pagina;
        }
    }

    if ($missing === []) {
        return ['label' => $label, 'status' => 'pass', 'detail' => 'Alle per-site configs en de onderhouds-/404-pagina staan er.', 'fix' => ''];
    }
    return [
        'label'  => $label,
        'status' => 'warn',
        'detail' => 'Ontbreekt: <code>' . implode('</code>, <code>', array_map('htmlspecialchars', $missing)) . '</code>.',
        'fix'    => 'Draai <code>composer update stenversonline/platform</code> — de Installer maakt ontbrekende bestanden aan (en raakt bestaande nooit aan). Blijft er iets ontbreken, controleer dan de schrijfrechten op <code>data/</code> en de site-root.',
    ];
}

/**
 * Elke Installer-handler in composer.json moet in de GEÏNSTALLEERDE vendor bestaan.
 *
 * De `pre-*-cmd`-scripts draaien vóór de update, dus tegen de code die er nu staat — niet
 * tegen de versie die de update zou binnenhalen. Verwijst composer.json naar een methode
 * die de geïnstalleerde versie nog niet kent, dan weigert Composer met "Method … is not
 * callable, can not call pre-update-cmd script" en kán de update die de methode meebrengt
 * dus nooit draaien. Zonder deze controle merk je dat pas op het moment dat je wilt
 * bijwerken.
 */
function cma_doc_check_composer_script_handlers(): array {
    $label = 'composer.json: Installer-handlers bestaan';
    $root = cma_doc_site_root();
    $composer = $root . '/composer.json';
    if (!is_file($composer)) {
        return ['label' => $label, 'status' => 'warn', 'detail' => 'composer.json niet gevonden.', 'fix' => ''];
    }
    $data = json_decode((string)file_get_contents($composer), true);
    $scripts = is_array($data) ? ($data['scripts'] ?? []) : [];
    if (!is_array($scripts) || $scripts === []) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Geen scripts in composer.json.', 'fix' => ''];
    }

    $ontbreekt = [];
    $gezien = 0;
    foreach ($scripts as $hook => $handlers) {
        foreach ((array)$handlers as $handler) {
            if (!is_string($handler) || strpos($handler, 'App\\Library\\Installer::') !== 0) {
                continue;
            }
            $gezien++;
            $methode = substr($handler, strlen('App\\Library\\Installer::'));
            if (!method_exists('\\App\\Library\\Installer', $methode)) {
                $ontbreekt[] = $hook . ' → ' . $methode . '()';
            }
        }
    }

    if ($gezien === 0) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'composer.json verwijst niet naar de Installer.', 'fix' => ''];
    }
    if ($ontbreekt === []) {
        return ['label' => $label, 'status' => 'pass',
            'detail' => $gezien . ' handler(s) gecontroleerd, alle aanwezig in de geïnstalleerde versie ('
                . htmlspecialchars(\App\Library\Bootstrap::getPlatformVersion()) . ').', 'fix' => ''];
    }
    return [
        'label' => $label,
        'status' => 'fail',
        'detail' => 'Onbekend in de geïnstalleerde versie ('
            . htmlspecialchars(\App\Library\Bootstrap::getPlatformVersion()) . '): <code>'
            . implode('</code>, <code>', array_map('htmlspecialchars', $ontbreekt)) . '</code>.',
        'fix' => 'Een <code>pre-*-cmd</code> hiervan blokkeert <code>composer update</code> volledig. '
            . 'Haal die regel tijdelijk uit <code>composer.json</code>, draai de update, en zet hem terug '
            . '— daarna kent de vendor de methode wel.',
    ];
}

function cma_doc_check_deploy_log(): array {
    $label = '.logs/deploy/deploy.log';
    $path = cma_doc_site_root() . '/.logs/deploy/deploy.log';
    if (!file_exists($path)) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Nog niet aangemaakt — webhook is op deze site nog niet gevuurd.', 'fix' => ''];
    }
    $age = time() - filemtime($path);
    $ageStr = $age < 3600 ? round($age / 60) . ' min' : ($age < 86400 ? round($age / 3600) . ' uur' : round($age / 86400) . ' dagen');
    if (!is_readable($path)) {
        return ['label' => $label, 'status' => 'fail', 'detail' => 'Bestaat maar niet leesbaar voor de IIS-user.', 'fix' => 'Geef Read-rechten.'];
    }
    return ['label' => $label, 'status' => 'pass', 'detail' => 'Laatst gewijzigd: ' . $ageStr . ' geleden, ' . number_format(filesize($path)) . ' bytes.', 'fix' => ''];
}

function cma_doc_run_checks(array $checks): array {
    $results = [];
    foreach ($checks as $fn) {
        try {
            $r = $fn();
        } catch (\Throwable $e) {
            $r = ['label' => '(check ' . $fn . ')', 'status' => 'warn', 'detail' => 'Check threw: ' . htmlspecialchars($e->getMessage()), 'fix' => ''];
        }
        if (is_array($r) && isset($r['label'], $r['status'], $r['detail'])) {
            if (!isset($r['fix'])) { $r['fix'] = ''; }
            // Carry the check's own name so the renderer can pair it with a
            // fixer (see cma_doc_fixers) and draw a "Los op"-button.
            $r['check'] = $fn;
            $results[] = $r;
        }
    }
    return $results;
}


function cma_doc_render_check_table(string $title, array $results): void {
    // During search indexing we don't want the live-status table in the index —
    // only the section title (so the heading stays findable). The cheap checks
    // already ran as args; the expensive cURL probe self-skips (see above).
    if (!empty($GLOBALS['_docs_indexing'])) {
        echo ' ' . htmlspecialchars($title) . ' ';
        return;
    }
    $labelType = ['pass' => 'success', 'fail' => 'error', 'warn' => 'warning', 'info' => 'information'];
    $statusText = ['pass' => 'OK', 'fail' => 'FOUT', 'warn' => 'LET OP', 'info' => 'INFO'];
    $counts = ['pass' => 0, 'fail' => 0, 'warn' => 0, 'info' => 0];
    foreach ($results as $r) { $counts[$r['status']] = ($counts[$r['status']] ?? 0) + 1; }
    ?>
    <h2><?= htmlspecialchars($title) ?></h2>
    <p class="docs-meta">
        Live check op deze site —
        <lib-label type="success"><?= $counts['pass'] ?> OK</lib-label>
        <?php if ($counts['fail'] > 0): ?> <lib-label type="error"><?= $counts['fail'] ?> fout</lib-label><?php endif; ?>
        <?php if ($counts['warn'] > 0): ?> <lib-label type="warning"><?= $counts['warn'] ?> waarschuwing</lib-label><?php endif; ?>
        <?php if ($counts['info'] > 0): ?> <lib-label type="information"><?= $counts['info'] ?> info</lib-label><?php endif; ?>
    </p>
    <?php if (!cma_doc_fixers_available()): ?>
        <lib-message type="warning">
            <code>cma/tools/documentation_fixes.inc</code> is niet geladen — de "Los op"-knoppen ontbreken hieronder.
            Dit betekent dat de platformbestanden op deze site niet bij elkaar horen: draai
            <code>composer update stenversonline/platform</code> opnieuw en herlaad deze pagina.
            De checks zelf kloppen wel; je kunt de fixes handmatig doorvoeren.
        </lib-message>
    <?php endif; ?>
    <table class="listtable">
        <thead><tr class="listheader"><th>Check</th><th class="docs-kol-110">Status</th><th>Detail</th><th>Fix</th></tr></thead>
        <tbody>
            <?php $fixers = cma_doc_fixers_available() ? cma_doc_fixers() : []; ?>
            <?php foreach ($results as $r): ?>
                <?php $fixer = ($r['status'] === 'fail' || $r['status'] === 'warn') ? ($fixers[$r['check'] ?? ''] ?? null) : null; ?>
                <tr>
                    <td><?= $r['label'] ?></td>
                    <td><lib-label type="<?= $labelType[$r['status']] ?? 'information' ?>"><?= $statusText[$r['status']] ?? '?' ?></lib-label></td>
                    <td><?= $r['detail'] ?></td>
                    <td>
                        <?= $r['fix'] !== '' ? $r['fix'] : '—' ?>
                        <?php if ($fixer !== null): ?>
                            <button type="button" class="btn btn-primary docs-fix-btn" data-fix="<?= htmlspecialchars($r['check']) ?>"><?= htmlspecialchars($fixer['label']) ?></button>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php
}

function cma_doc_check_php_version(): array {
    $label = 'PHP-versie';
    if (version_compare(PHP_VERSION, '8.4', '>=')) {
        return ['label' => $label, 'status' => 'pass', 'detail' => 'PHP ' . PHP_VERSION . '.', 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'fail', 'detail' => 'PHP ' . PHP_VERSION . ' — het platform vereist 8.4 of hoger.', 'fix' => 'Upgrade de FastCGI-handler naar PHP 8.4+.'];
}

/**
 * OPcache aan, JIT uit. opcache.jit=tracing gaf op deze sites zwarte schermen en andere
 * moeilijk te herleiden fouten, dus de check raadt de JIT juist af. De instellingen zijn
 * PHP_INI_SYSTEM: alleen php.ini van de FastCGI-handler zet ze, niet .user.ini, niet
 * ini_set(), niet een migratie; daarna is een app-pool-recycle nodig.
 */
function cma_doc_check_opcache_jit(): array {
    $label = 'OPcache (JIT uit)';
    if (!function_exists('opcache_get_status') || !filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN)) {
        return ['label' => $label, 'status' => 'fail', 'detail' => 'OPcache staat uit: elke request compileert alle PHP-bestanden opnieuw.',
            'fix' => 'Zet in php.ini <code>opcache.enable=1</code> en recycle de app-pool.'];
    }
    $jit = (string) ini_get('opcache.jit');
    $buffer = \App\Library\Upload::iniBytes((string) ini_get('opcache.jit_buffer_size'));
    $jitOn = $buffer > 0 && $jit !== '' && $jit !== '0' && !in_array(strtolower($jit), ['off', 'disable', 'no', 'false'], true);
    if (!$jitOn) {
        return ['label' => $label, 'status' => 'pass', 'detail' => 'OPcache aan, de JIT staat uit.', 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'warn', 'detail' => 'De JIT staat aan (<code>opcache.jit=' . htmlspecialchars($jit) . '</code>, <code>opcache.jit_buffer_size=' . htmlspecialchars((string) ini_get('opcache.jit_buffer_size')) . '</code>). Dat gaf op deze sites zwarte schermen.',
        'fix' => 'Zet in php.ini (niet in <code>.user.ini</code>: de instelling is PHP_INI_SYSTEM) <code>opcache.jit=disable</code> en <code>opcache.jit_buffer_size=0</code>, en recycle de app-pool. OPcache zelf blijft aan.'];
}

/**
 * Levensduur van PHP-processen onder Windows IIS FastCGI (zonder adminrechten of appcmd):
 * meet via PerformanceLogger::phaseCache() hoeveel requests per uniek PHP-proces lopen.
 * Als processen telkens opnieuw starten (bijv. standaard idleTimeout van 300 s), gaan
 * blijvende databaseverbindingen (zoals een externe Postgres/realtime-db) en APCu per proces
 * verloren.
 */
function cma_doc_check_fastcgi_idle(): array {
    $label = 'FastCGI-proceshergebruik';
    if (stripos(PHP_OS, 'WIN') !== 0 || PHP_SAPI !== 'cgi-fcgi') {
        return ['label' => $label, 'status' => 'info',
            'detail' => 'Draait niet onder Windows IIS FastCGI (<code>' . htmlspecialchars(PHP_SAPI) . '</code>).',
            'fix' => ''];
    }
    $fix = 'Controleer op serverniveau: <code>%windir%\\system32\\inetsrv\\appcmd.exe list config -section:system.webServer/fastCgi</code>. '
         . 'Zie <span class="cma-tool__strong">IIS FastCGI: idleTimeout</span> hieronder (ook App Pool Idle Time-out gelijk of hoger zetten).';
    if (!class_exists('\Cma\Services\PhpAdvice')) {
        require_once __DIR__ . '/../classes/Services/PhpAdvice.php';
    }
    $best = \Cma\Services\PhpAdvice::fastcgiSample();
    $datum = $best['datum'];
    if ($best['requests'] < \Cma\Services\PhpAdvice::MIN_FASTCGI_REQUESTS || $best['processen'] <= 0) {
        return ['label' => $label, 'status' => 'info',
            'detail' => 'Nog te weinig fase-logs (minder dan 20 requests op vandaag/gisteren) om hergebruik van PHP-processen te meten.',
            'fix' => $fix];
    }
    $ratio = $best['requests'] / $best['processen'];
    $ratioTxt = number_format($ratio, 1, ',', '.');
    $detail = $best['requests'] . ' requests over ' . $best['processen'] . ' PHP-processen op ' . $datum . ' (gem. ' . $ratioTxt . ' per proces).';
    if ($ratio < \Cma\Services\PhpAdvice::MIN_REQUESTS_PER_PROCESS) {
        return ['label' => $label, 'status' => 'warn',
            'detail' => $detail . ' Processen leven kort: blijvende databaseverbindingen en APCu worden nauwelijks hergebruikt.',
            'fix' => $fix];
    }
    return ['label' => $label, 'status' => 'pass', 'detail' => $detail, 'fix' => ''];
}

/**
 * The extensions the platform actually calls into. mbstring is hard-required
 * (App\Library\Str is mb_* end to end); the rest degrade a feature, not the app.
 */
function cma_doc_check_php_extensions(): array {
    $label = 'PHP-extensies';
    $required = ['mbstring'];
    $optional = ['gd' => 'beeldbewerking/WebP', 'openssl' => 'encryptie + secrets', 'curl' => 'externe HTTP-calls', 'fileinfo' => 'MIME-detectie bij downloads; zonder deze extensie valt het platform terug op een extensie-tabel'];

    $missingRequired = array_values(array_filter($required, fn($e) => !extension_loaded($e)));
    if ($missingRequired !== []) {
        return ['label' => $label, 'status' => 'fail',
            'detail' => 'Ontbreekt: <code>' . implode('</code>, <code>', $missingRequired) . '</code>. Zonder <code>mbstring</code> faalt elke <code>App\Library\Str</code>-aanroep met <code>Call to undefined function mb_*</code>.',
            'fix' => 'Activeer <code>extension=mbstring</code> in php.ini en recycle de app-pool.'];
    }
    // Access needs one of the two ODBC drivers, not both.
    if (!extension_loaded('odbc') && !extension_loaded('pdo_odbc')) {
        return ['label' => $label, 'status' => 'fail',
            'detail' => 'Geen ODBC-driver: noch <code>odbc</code> noch <code>pdo_odbc</code> is geladen — Access-databases zijn onbereikbaar.',
            'fix' => 'Activeer <code>extension=odbc</code> (of <code>pdo_odbc</code>) in php.ini.'];
    }
    $missingOptional = [];
    foreach ($optional as $ext => $why) {
        if (!extension_loaded($ext)) { $missingOptional[] = '<code>' . $ext . '</code> (' . $why . ')'; }
    }
    if ($missingOptional !== []) {
        return ['label' => $label, 'status' => 'warn',
            'detail' => 'Verplichte extensies aanwezig; optioneel ontbreekt: ' . implode(', ', $missingOptional) . '.',
            'fix' => 'Activeer de betreffende <code>extension=</code>-regels in php.ini als je die functionaliteit gebruikt.'];
    }
    return ['label' => $label, 'status' => 'pass', 'detail' => 'mbstring, ODBC, gd, openssl en curl zijn geladen.', 'fix' => ''];
}

function cma_doc_check_webp_gd(): array {
    $label = 'GD WebP-ondersteuning';
    if (!extension_loaded('gd')) {
        return ['label' => $label, 'status' => 'fail', 'detail' => 'PHP <code>gd</code>-extensie niet geladen — geen beeldbewerking mogelijk.', 'fix' => 'Activeer <code>extension=gd</code> in php.ini.'];
    }
    $ok = class_exists('\\App\\Library\\Image') ? \App\Library\Image::isWebPSupported() : function_exists('imagewebp');
    if ($ok) {
        return ['label' => $label, 'status' => 'pass', 'detail' => 'GD kan WebP schrijven (<code>imagewebp()</code> beschikbaar).', 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'warn', 'detail' => 'GD mist WebP-ondersteuning — uploads vallen terug op JPEG.', 'fix' => 'Installeer een GD-build met WebP (libwebp).'];
}

function cma_doc_check_cwebp(): array {
    $label = 'cwebp CLI (optioneel)';
    $ok = class_exists('\\App\\Library\\Image') ? \App\Library\Image::isCwebpAvailable() : false;
    if ($ok) {
        return ['label' => $label, 'status' => 'pass', 'detail' => '<code>cwebp</code> gevonden — conversies behouden ICC-kleurprofielen.', 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'info', 'detail' => '<code>cwebp</code> niet gevonden — GD doet de conversie (ICC-profielen worden gestript; klein kleurverschil mogelijk).', 'fix' => 'Optioneel: installeer libwebp/<code>cwebp</code> voor kleur-accurate conversie.'];
}

// =========================================================================
/**
 * Can the deploy reach the repository without a human at the keyboard?
 *
 * Reports the remote's authentication style rather than pretending to test it —
 * probing would mean a network call on a documentation page. An https remote
 * with no credential in it is the configuration that hangs: git asks, nobody
 * answers, the app pool blocks until the FastCGI timeout.
 */
function cma_doc_check_git_noninteractive(): array
{
    $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2);
    $config = $root . '/.git/config';
    if (!is_file($config)) {
        return ['label' => 'Git-remote', 'status' => 'info',
            'detail' => 'Geen .git/config gevonden onder ' . $root . ' — deze site wordt niet via git uitgerold.',
            'fix' => ''];
    }
    $text = (string) @file_get_contents($config);
    if (!preg_match('~url\s*=\s*(\S+)~i', $text, $m)) {
        return ['label' => 'Git-remote', 'status' => 'warn',
            'detail' => 'Geen remote-URL in .git/config.',
            'fix' => 'git remote add origin <url>'];
    }
    $url = $m[1];
    if (str_starts_with($url, 'git@') || str_starts_with($url, 'ssh://')) {
        $key = trim((string) \App\Library\EnvFile::value('GIT_SSH_COMMAND'));
        return ['label' => 'Git-remote', 'status' => 'pass',
            'detail' => 'SSH-remote (deploy key). GIT_SSH_COMMAND: '
                . ($key !== '' ? 'ingesteld.' : 'niet ingesteld — deploy.php zet zelf BatchMode.'),
            'fix' => ''];
    }
    if (preg_match('~^https?://[^/@]+@~i', $url)) {
        return ['label' => 'Git-remote', 'status' => 'pass',
            'detail' => 'HTTPS-remote met een credential in de URL — de deploy hoeft niets te vragen.',
            'fix' => ''];
    }
    return ['label' => 'Git-remote', 'status' => 'warn',
        'detail' => 'HTTPS-remote zonder credential. Is de repo privé, dan wil git een wachtwoord '
            . 'vragen; deploy.php weigert dat en de deploy faalt met "could not read Username".',
        'fix' => 'Zet een fine-grained PAT in de remote-URL of stap over op een deploy key — zie hierboven.'];
}

/**
 * Is the shared LLM helper present? Consumer sites call App\Library\Llm for
 * every model call; without it each site grows its own client and they drift.
 */
function cma_doc_check_llm_class(): array {
    $label = 'LLM-helper (App\Library\Llm)';
    if (class_exists(\App\Library\Llm::class)) {
        return ['label' => $label, 'status' => 'pass',
                'detail' => 'Aanwezig — alle sites gebruiken dezelfde client.', 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'fail',
            'detail' => 'Niet gevonden.',
            'fix' => 'Werk het platform bij (composer update stenversonline/platform).'];
}

/** Is er een LLM geconfigureerd, en welke provider volgt daaruit? */
function cma_doc_check_llm_configured(): array {
    $label = 'LLM geconfigureerd';
    if (!class_exists(\App\Library\Llm::class)) {
        return ['label' => $label, 'status' => 'warn',
                'detail' => 'Kan niet bepaald worden zonder de LLM-helper.', 'fix' => ''];
    }
    if (\App\Library\Llm::isConfigured()) {
        // The configured name, not resolveModel(): a doc check must stay
        // read-only and fast, and resolving probes the engine over HTTP.
        $model = (string) \App\Library\Settings::get('llm_model');
        if ($model === '') { $model = \App\Library\Llm::defaultModel(); }
        return ['label' => $label, 'status' => 'pass',
                'detail' => 'Provider <code>' . htmlspecialchars(\App\Library\Llm::provider())
                    . '</code>' . ($model !== '' ? ', model <code>' . htmlspecialchars($model) . '</code>' : '')
                    . '.', 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'info',
            'detail' => 'Geen LLM ingesteld — functies die een model gebruiken slaan zichzelf over.',
            'fix' => 'Zet <code>LLM_URL</code> (lokale engine) of <code>LLM_KEY</code> (Anthropic) in .env.'];
}

/** Is de Anthropic-fallback bruikbaar? Dat is puur een sleutelvraag. */
function cma_doc_check_llm_fallback_key(): array {
    $label = 'Anthropic-fallback sleutel';
    if (!class_exists(\App\Library\Llm::class)) {
        return ['label' => $label, 'status' => 'warn', 'detail' => 'Kan niet bepaald worden.', 'fix' => ''];
    }
    $key = \App\Library\Llm::anthropicFallbackKey();
    if ($key !== '') {
        return ['label' => $label, 'status' => 'pass',
                'detail' => 'Sleutel gevonden (' . htmlspecialchars(substr($key, 0, 10)) . '…).', 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'info',
            'detail' => 'Geen sleutel — valt een lokale engine weg, dan is er geen terugval.',
            'fix' => 'Zet <code>LLM_KEY</code>, of <code>OCR_VISION_KEY</code> met <code>OCR_VISION_PROVIDER=anthropic</code>.'];
}

/** Geplande taken: tikt de klok (cma/cron.php in de Taakplanner of cron)? */
function cma_doc_check_cron_clock(): array {
    $label = 'De klok (cma/cron.php elke minuut)';
    $planner = \Cma\Cron\Scheduler::forSite();
    $klok = $planner->clock();
    if ($planner->clockTicking()) {
        return ['label' => $label, 'status' => 'pass', 'detail' => 'Laatste tik ' . date('H:i', $klok['time']) . ($klok['maintenance'] ? ', tijdens onderhoud (er start niets)' : '') . '.', 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'fail',
        'detail' => $klok === null ? 'cma/cron.php is op deze server nog nooit gestart.' : 'Laatste tik ' . date('Y-m-d H:i', $klok['time']) . ': langer dan ' . \Cma\Cron\Scheduler::CLOCK_STALE_MINUTES . ' minuten geleden.',
        'fix' => 'Zet cma/cron.php in de Taakplanner met de opdracht onder <span class="cma-tool__strong">De klok instellen</span>; staat hij er al, kijk dan in de Taakplanner naar het laatste resultaat.'];
}

/** Geplande taken: laden alle taakbestanden? */
function cma_doc_check_cron_tasks(): array {
    $label = 'Taken in ' . (string) \App\Library\Settings::get('cron_tasks_dir');
    $planner = \Cma\Cron\Scheduler::forSite();
    $taken = $planner->tasks();
    if ($planner->loadErrors() !== []) {
        return ['label' => $label, 'status' => 'fail', 'detail' => htmlspecialchars(implode('; ', $planner->loadErrors())),
            'fix' => 'Herstel het bestand; zie <span class="cma-tool__strong">Een taak toevoegen</span>.'];
    }
    if ($taken === []) {
        return ['label' => $label, 'status' => 'info', 'detail' => 'Geen taken' . (is_dir($planner->tasksDir()) ? '.' : ': de map bestaat niet.'), 'fix' => ''];
    }
    return ['label' => $label, 'status' => 'pass', 'detail' => htmlspecialchars(implode(', ', array_map(static fn($t) => $t->name() . ' (' . $planner->schedule($t) . ')', $taken))) . '.', 'fix' => ''];
}

/** Geplande taken: kan deze webserver de toestand schrijven (Nu uitvoeren, Aanzetten, Uitzetten)? */
function cma_doc_check_cron_writable(): array {
    $label = 'Schrijfrecht op .cache/cron';
    $map = \App\Library\DatabaseRelease::root() . '/.cache/cron';
    if (!is_dir($map)) {
        $ouder = dirname($map);
        return is_dir($ouder) && is_writable($ouder)
            ? ['label' => $label, 'status' => 'info', 'detail' => 'De map ontstaat bij de eerste tik.', 'fix' => '']
            : ['label' => $label, 'status' => 'fail', 'detail' => '.cache bestaat niet of is niet beschrijfbaar.', 'fix' => 'Geef het account van de webserver en dat van de Taakplanner schrijfrecht op .cache.'];
    }
    return is_writable($map)
        ? ['label' => $label, 'status' => 'pass', 'detail' => 'Beschrijfbaar voor deze webserver.', 'fix' => '']
        : ['label' => $label, 'status' => 'fail', 'detail' => 'Niet beschrijfbaar voor deze webserver: de knoppen van Geplande taken werken niet.', 'fix' => 'Geef het account van de webserver schrijfrecht op .cache/cron; de Taakplanner maakt de bestanden aan als zijn eigen account.'];
}

// === TOPIC RENDERERS ====================================================
// One render_doc_<slug>() function per leaf topic. Output goes into the
// right pane. Use the standard tools-page classes (cma-tool__strong,
// docs-callout, code, lib-message, listtable). NO <strong>/<em>/<b>/<i>.
// =========================================================================

function render_doc_overview(): void
{
    ?>
    <h1>Documentatie</h1>
    <p class="docs-meta">Onderwerpen voor ontwikkelaars en beheerders die werken met het <code>stenversonline/platform</code> package.</p>

    <div class="docs-callout">
        Deze documentatie leeft naast de code. Bij elke PR die een hier beschreven gebied raakt, hoort het bijbehorende topic ook bijgewerkt te worden. Zie de "Documentation maintenance" sectie in <code>CLAUDE.md</code> voor de workflow.
    </div>

    <h2>Voor beheerders</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-220">Onderwerp</th><th>Inhoud</th></tr></thead>
        <tbody>
            <tr><td><a href="documentation.php?topic=installation"><span class="lnr lnr-download"></span> Installatie</a></td><td>Nieuwe site opzetten: composer, file-rechten, _bootstrap.php template chain.</td></tr>
            <tr><td><a href="documentation.php?topic=environment"><span class="lnr lnr-cog"></span> Omgeving &amp; .env</a></td><td>APP_ENVIRONMENT, file-pick volgorde, omgeving-codes en de env-wissel knop.</td></tr>
            <tr><td><a href="documentation.php?topic=deployment"><span class="lnr lnr-rocket"></span> Deployment</a></td><td>Hoe <code>/deploy.php</code> werkt, alle DEPLOY_* env-vars, link naar deploy-log.</td></tr>
            <tr><td><a href="documentation.php?topic=backups"><span class="lnr lnr-database"></span> Backups &amp; herstel</a></td><td>BackupService, waar backups leven, SQLite emergency-recovery.</td></tr>
            <tr><td><a href="documentation.php?topic=logs"><span class="lnr lnr-list"></span> Logs &amp; monitoring</a></td><td>Welke log waar ligt, logreader, cmamonitoring, retentie.</td></tr>
            <tr><td><a href="documentation.php?topic=security"><span class="lnr lnr-lock"></span> Beveiliging</a></td><td>Secrets, sessie-cookies, geblokkeerde extensies, hiddenSegments.</td></tr>
            <tr><td><a href="documentation.php?topic=iis_config"><span class="lnr lnr-server"></span> IIS-configuratie</a></td><td>web.config layering, URL Rewrite Module, app-pool recycle.</td></tr>
            <tr><td><a href="documentation.php?topic=portability"><span class="lnr lnr-sync"></span> Portabiliteit (niet-IIS)</a></td><td>Wat er vastzit aan IIS en Windows, en wat het kost om naar Apache of Linux te gaan.</td></tr>
        </tbody>
    </table>

    <h2>Voor ontwikkelaars</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-220">Onderwerp</th><th>Inhoud</th></tr></thead>
        <tbody>
            <tr><td><a href="documentation.php?topic=architecture"><span class="lnr lnr-layers"></span> Architectuur</a></td><td>Layer-map, namespace-conventies, boot sequence, legacy ASP-erfenis.</td></tr>
            <tr><td><a href="documentation.php?topic=new_tool"><span class="lnr lnr-construction"></span> Een CMA-tool toevoegen</a></td><td>File-skeleton, registratie in tools.php tile-grid, URL-aliassen, isAdmin/isDeveloper.</td></tr>
            <tr><td><a href="documentation.php?topic=database"><span class="lnr lnr-database"></span> Database &amp; RecordSet</a></td><td>Database::executeQuery PDO, RecordSet ADO-emulatie, connectie-namen, SQL-helpers.</td></tr>
            <tr><td><a href="documentation.php?topic=migrations"><span class="lnr lnr-arrow-right"></span> Platform updates schrijven</a></td><td>Bestandsnaam, MigrationService flow, change-types, idempotente-invariant.</td></tr>
            <tr><td><a href="documentation.php?topic=json_forms"><span class="lnr lnr-text-format"></span> JSON-gedreven formulieren</a></td><td>JsonFormLoader + JsonFormRenderer, schema basics, form.php entry point, extraButtons placeholders.</td></tr>
            <tr><td><a href="documentation.php?topic=formval"><span class="lnr lnr-checkmark-circle"></span> Formuliervalidatie (front-end)</a></td><td>form_valid(), de foutensamenvatting bovenaan het formulier, data-attributen per veld, de min-bundel die de site laadt.</td></tr>
            <tr><td><a href="documentation.php?topic=web_components"><span class="lnr lnr-bubble"></span> Web components ontwikkelen</a></td><td>lib- vs cma- prefix, shadow DOM, minified counterpart, Storybook-integratie, icon-conventies.</td></tr>
            <tr><td><a href="documentation.php?topic=errors"><span class="lnr lnr-bug"></span> Logging &amp; errors (dev)</a></td><td>libLog en CmaErrorHandler interna, error-flow, sensitive-data scrubbing in code.</td></tr>
            <tr><td><a href="documentation.php?topic=releasing"><span class="lnr lnr-tag"></span> Releasen &amp; versies</a></td><td>composer.json version bump, git tag, semver, REMOVED_PATHS voor retired bestanden.</td></tr>
            <tr><td><a href="documentation.php?topic=dashboard_cards"><span class="lnr lnr-chart-bars"></span> Dashboard-kaarten per site</a></td><td>Een site injecteert een statuskaart in het dashboard: dashboard_cards_extra, payloadcontract, lib-statusbars.</td></tr>
        </tbody>
    </table>

    <h2>Troubleshooting &amp; referentie</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-220">Onderwerp</th><th>Inhoud</th></tr></thead>
        <tbody>
            <tr><td><a href="documentation.php?topic=troubleshooting"><span class="lnr lnr-warning"></span> Troubleshooting</a></td><td>Catalog van bekende symptomen + root cause + fix-versie.</td></tr>
            <tr><td><a href="documentation.php?topic=mail"><span class="lnr lnr-envelope"></span> Mail-configuratie</a></td><td>Email API, SMTP config-keys, test/local-mode, EmailLogService afterSend hook.</td></tr>
            <tr><td><a href="documentation.php?topic=llm"><span class="lnr lnr-brain"></span> LLM-configuratie</a></td><td>Engines, env-vars, curated modellenlijst, Anthropic-fallback.</td></tr>
        </tbody>
    </table>

    <h2>Site-eigen documentatie</h2>
    <p>Een consumer-site kan zijn eigen hoofdstukken meeleveren. Zijn die
       aanwezig, dan splitst de boom hierboven in twee takken: <span class="cma-page__strong">CMA</span>
       (deze documentatie) en <span class="cma-page__strong">Front-end</span> (de site). Zonder
       site-documentatie blijft de boom ongewijzigd.</p>
    <p>De site levert het aan als data, niet als code — dit platform kent de inhoud niet:</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-280">Bestand in de site</th><th>Functie</th></tr></thead>
        <tbody>
            <tr><td><code>doc/documentation.json</code></td><td>Hoofdstukregistratie: <code>slug</code>, <code>label</code>, <code>icon</code>, <code>parent</code>, <code>file</code>, <code>order</code>. Per site verschillend.</td></tr>
            <tr><td><code>doc/chapters/*.html</code></td><td>De inhoud, als HTML-<span class="cma-page__em">fragment</span> (geen <code>&lt;html&gt;</code>/<code>&lt;body&gt;</code>). Dezelfde opmaakregels gelden: geen <code>&lt;strong&gt;</code>/<code>&lt;em&gt;</code>, wel <code>cma-page__strong</code> / <code>cma-page__em</code>.</td></tr>
            <tr><td><code>src/includes/site_documentation.inc</code></td><td>De lezer die dit platform aanroept: <code>site_doc_tree()</code>, <code>site_doc_chapters_for_parent()</code>, <code>site_doc_render()</code>.</td></tr>
        </tbody>
    </table>
    <p>Een hoofdstuk kan met <code>parent</code> ook in een bestaande CMA-tak gehangen
       worden (<code>admin</code>, <code>dev</code>, <code>reference</code>). De slug-namespace is
       vlak: botst een site-slug met een CMA-topic, dan wint het CMA-topic en wordt het
       site-hoofdstuk overgeslagen met een regel in het errorlog.</p>

    <h2>Andere bronnen</h2>
    <ul>
        <li><a href="storybook.php"><span class="lnr lnr-bubble"></span> Storybook</a> — levende voorbeelden van alle <code>lib-*</code> en <code>cma-*</code> web components, plus JS-helpers (libAlert, libConfirm, libToast, libLog). <code>libAlert</code>, <code>libConfirm</code>, <code>libPrompt</code>, <code>libChoice</code> en <code>libToast</code> bestaan op elke pagina met <code>library.js</code>: de eerste aanroep laadt <code>lib-dialog.js</code> of <code>lib-toaster.js</code> uit <code>/library/webcomponents/</code> (ook als <code>library.js</code> in een bundel zit). Grootte van een melding: <code>{size, width, maxHeight}</code>.</li>
        <li>Package repository: <a href="https://github.com/DStenvers/cma_platform" target="_blank" rel="noopener">github.com/DStenvers/cma_platform</a></li>
        <li><code>CLAUDE.md</code> (in repo root) — werkprincipes, hard rules, documentation-maintenance workflow.</li>
    </ul>
    <?php
}

// -------------------------------------------------------------------------
// VOOR BEHEERDERS
// -------------------------------------------------------------------------

function render_doc_installation(): void
{
    ?>
    <h1>Installatie</h1>
    <p class="docs-meta">Van leeg directory tot werkende CMA op een Windows-IIS-host.</p>
    <?php
    cma_doc_render_check_table('Vereisten — live check op deze site', cma_doc_run_checks([
        'cma_doc_check_php_version',
        'cma_doc_check_php_extensions',
        'cma_doc_check_opcache_jit',
        'cma_doc_check_fastcgi_idle',
        'cma_doc_check_composer_script_handlers',
    ]));
    ?>

    <h2>Vereisten</h2>
    <ul>
        <li>Windows Server (of Windows 10/11) met IIS geïnstalleerd.</li>
        <li><span class="cma-tool__strong">IIS URL Rewrite Module</span> — download van <a href="https://www.iis.net/downloads/microsoft/url-rewrite" target="_blank" rel="noopener">iis.net</a>. Zonder deze module worden alle friendly-URL rewrites in <code>web.config</code> stilzwijgend genegeerd.</li>
        <li>PHP 8.4+ via FastCGI handler (PHP 8.5 wordt ondersteund maar test consumer-code op nieuwe deprecaties).</li>
        <li>PHP-extensies: <code>mbstring</code> (verplicht — <code>App\Library\Str</code> draait volledig op <code>mb_*</code>), <code>gd</code> (beeldbewerking/WebP), <code>odbc</code> of <code>pdo_odbc</code> (Access), <code>openssl</code>, <code>curl</code>, <code>fileinfo</code> (MIME-detectie bij downloads). Controleer met <code>php -m</code>, of lees de check-tabel bovenaan deze pagina.</li>
        <li>Composer 2.x in het <code>PATH</code> van de IIS app-pool user (anders faalt <code>DEPLOY_COMPOSER_UPDATE</code> stilzwijgend tijdens deploys).</li>
        <li><span class="cma-tool__strong">php.ini</span>: <code>opcache.enable=1</code> (verplicht in de praktijk), en de JIT <span class="cma-tool__strong">uit</span> (<code>opcache.jit=disable</code>, <code>opcache.jit_buffer_size=0</code>): de JIT gaf zwarte schermen. Die drie zijn PHP_INI_SYSTEM: alleen php.ini van de FastCGI-handler telt, niet <code>.user.ini</code> en niet <code>ini_set()</code>, dus ook geen migratie of deploy-stap kan ze zetten; na de wijziging is een app-pool-recycle nodig. De check-tabel bovenaan laat zien wat deze site heeft, en het dashboard toont beheerders en ontwikkelaars dezelfde adviezen als kaart (<code>Cma\Services\PhpAdvice</code>): PHP ouder dan 8.3.14 (PDO_ODBC verminkt daar lange tekstwaarden bij het schrijven), OPcache uit, APCu ontbreekt, kleine realpath-cache. Het dashboard raadt de JIT bewust niet aan.</li>
        <li>Git voor pull-deploys.</li>
    </ul>

    <h2>Server-level: PHP-processen tegelijk (FastCGI)</h2>
    <p>IIS start voor PHP hoogstens <code>maxInstances</code> processen van <code>php-cgi.exe</code>; elk proces verwerkt één verzoek tegelijk en de rest wacht in de rij. Zonder instelling is dat 4: bij een paar trage pagina's tegelijk wacht dan iedereen. Zet hem op 32, in PowerShell als administrator (pas het pad aan naar de eigen <code>php-cgi.exe</code>):</p>
    <pre><code>Import-Module WebAdministration; Set-WebConfigurationProperty -PSPath 'MACHINE/WEBROOT/APPHOST' -Filter "system.webServer/fastCgi/application[@fullPath='C:\Program Files\php\php-cgi.exe']" -Name maxInstances -Value 32; iisreset</code></pre>
    <p>Het dashboard (kaart <span class="cma-tool__strong">PHP-versie en prestatie-instellingen</span>) en <span class="cma-tool__strong">Server informatie</span> (Omgeving, tabel Server) tonen de waarde die IIS gebruikt, met dit commando als hij lager is: PHP leest hem uit de configuratie van de eigen applicatiegroep in <code>inetpub\temp\appPools</code> (<code>PhpAdvice::fastCgi()</code>). Het geldt voor de hele server, dus voor alle sites op die PHP. IIS op Windows zonder Server (10/11) verwerkt daarnaast hoogstens 3 (Home) of 10 (Pro) verzoeken tegelijk, wat <code>maxInstances</code> ook zegt: daar meet je geen belasting.</p>

    <h2>IIS FastCGI: idleTimeout en levensduur van PHP-processen</h2>
    <p>Standaard stopt IIS een idle <code>php-cgi.exe</code>-proces na <span class="cma-tool__strong">300 seconden</span> (5 minuten) via <code>idleTimeout</code> in <code>applicationHost.config</code>. Op rustige omgevingen of met meerdere FastCGI-processen start daardoor bijna elk verzoek in een nieuw PHP-proces: blijvende databaseverbindingen (zoals een externe Postgres/realtime-database via <code>PDO::ATTR_PERSISTENT</code>) en APCu (dat per proces leeft) worden dan nauwelijks hergebruikt. De check-tabel hierboven meet dit op basis van de fase-logs, zonder de geplande taken (die starten per keer een eigen proces). Het dashboard meldt het niet: het kost weinig en heeft geen haast.</p>
    <p>Instellen gebeurt op <span class="cma-tool__strong">serverniveau</span> (niet in <code>web.config</code>) en per exact PHP-pad (bij een PHP-update naar een nieuwe map opnieuw zetten):</p>
    <ul>
        <li><span class="cma-tool__strong">IIS Manager:</span> servernaam → FastCGI Settings → dubbelklik op <code>php-cgi.exe</code> → Idle Timeout verhogen (bijv. <code>1800</code> voor 30 min of <code>3600</code> voor 1 uur).</li>
        <li><span class="cma-tool__strong">Via <code>appcmd</code> (Administrator):</span>
            <pre><code>%windir%\system32\inetsrv\appcmd.exe list config -section:system.webServer/fastCgi
%windir%\system32\inetsrv\appcmd.exe set config -section:system.webServer/fastCgi /"[fullPath='C:\Program Files\PHP\8.5.14\php-cgi.exe'].idleTimeout:1800" /commit:apphost</code></pre>
        </li>
        <li><span class="cma-tool__strong">App Pool Idle Time-out:</span> zet in Application Pools → Advanced Settings → Idle Time-out (minutes) (standaard <code>20</code>) een waarde die gelijk is aan of hoger ligt dan FastCGI <code>idleTimeout</code> (of <code>0</code> om niet te stoppen). Anders beëindigt IIS alsnog de hele worker en daarmee de PHP-processen.</li>
    </ul>

    <h2>Server-level: server variables ontgrendelen</h2>
    <p>De <span class="cma-tool__strong">site-root</span> <code>web.config</code> (uit <code>web.config.template</code>) zet custom server variables (<code>HTTP_X_ORIGINAL_FILE</code>, <code>HTTP_X_TOOL_NAME</code>) in z'n friendly-URL rewrites — die rewrites routen via <code>_bootstrap_wrapper.php</code> dat de variabele weer uitleest. IIS lockt de <code>allowedServerVariables</code>-sectie standaard op server-niveau af, dus eenmalig als Administrator uitvoeren:</p>
    <p class="docs-meta"><code>cma/web.config</code> zelf gebruikt deze variabelen <span class="cma-tool__strong">niet</span> (meer) — die rewrites gaan rechtstreeks naar <code>cma/main.php?page=…</code> zonder server-variabelen, zodat <code>/cma</code>-routing werkt zonder deze unlock. De unlock is dus alleen nodig voor de routing van de consumer-app zelf in de parent <code>web.config</code>.</p>
    <pre><code>%windir%\system32\inetsrv\appcmd.exe unlock config -section:system.webServer/rewrite/allowedServerVariables</code></pre>
    <p>Symptoom als dit niet gebeurd is:</p>
    <pre><code>Deze configuratiesectie kan niet worden gebruikt voor dit pad.
Dit gebeurt wanneer de sectie is vergrendeld op bovenliggend niveau.</code></pre>

    <h2>Project opzetten</h2>
    <ol>
        <li>Maak een lege site-folder, typisch <code>C:\wwwroot\&lt;site&gt;</code>.</li>
        <li>Clone de consumer-repo erin (de site-specifieke code, niet dit platform-package).</li>
        <li>Voeg het platform toe aan de consumer's <code>composer.json</code>:
            <pre><code>{
    "require": {
        "stenversonline/platform": "^1.0"
    },
    "scripts": {
        "pre-install-cmd":  "App\\Library\\Installer::preOperation",
        "pre-update-cmd":   "App\\Library\\Installer::preOperation",
        "post-install-cmd": "App\\Library\\Installer::postInstall",
        "post-update-cmd":  "App\\Library\\Installer::postUpdate"
    }
}</code></pre>
            De <code>scripts</code> sectie is cruciaal — zonder die hooks draait de Installer niet en blijven <code>cma/</code>, <code>library/</code> bestanden achter in <code>vendor/</code> in plaats van naar de project-root gesynct te worden. De twee <code>pre-</code>hooks zetten de <a href="documentation.php?topic=deploy">onderhoudspagina</a> aan zolang de bestanden verwisseld worden.
        </li>
        <li>
            <div class="docs-callout docs-callout--warn">
                <span class="cma-tool__strong">Voeg een <code>pre-*-cmd</code> pas toe als de geïnstalleerde versie die methode kent.</span>
                Een <code>pre-</code>hook draait vóór de update, dus tegen de code die er op dat moment staat — niet tegen de versie die de update zou binnenhalen. Verwijst <code>composer.json</code> naar een methode die de huidige vendor nog niet heeft, dan stopt Composer met:
                <pre><code>Method App\Library\Installer::preOperation is not callable,
can not call pre-update-cmd script</code></pre>
                en kan juist de update die de methode meebrengt niet draaien. Eruit komen: haal die ene regel weg, draai <code>composer update</code>, zet hem terug. De check-tabel bovenaan deze pagina controleert dit vooraf.
            </div>
        </li>
        <li><code>composer install</code> uitvoeren. De Installer runt automatisch en kopieert <code>library/</code>, <code>cma/</code> en <code>module/</code> naar de project-root.</li>
        <li>Diezelfde run zet de site-eigen bestanden neer die er nog niet zijn — bestaande worden <span class="cma-tool__strong">nooit</span> overschreven, dus dit gebeurt bij elke release opnieuw en raakt alleen wat ontbreekt:
            <ul>
                <li>Uit <code>templates/</code>: <code>_bootstrap.php</code>, <code>_bootstrap_wrapper.php</code>, <code>web.config</code>, <code>app.php</code>, <code>global.asa.php</code>, <code>.env.example</code> en <code>assets/css/cma.css</code>. <code>_bootstrap_constants.inc</code> wordt apart gekopieerd.</li>
                <li><code>404.php</code> en <code>src/pages/maintenance.php</code> — de twee pagina's die een bezoeker te zien krijgt als er iets mis is. Beide zijn een dun scriptje op de site-root dat de opmaak uit het platform haalt (<code>cma/notfound_page.inc</code> en <code>cma/maintenance_page.inc</code>), met een ingebouwde terugval voor het moment dat <code>cma/</code> er nog niet staat. Ze zijn van jou om aan te passen: site-eigen gedrag (vanity-URL's, een ander logpad) hoort daar, de vormgeving in het platform. Het routeren van 404's naar <code>/404.php</code> staat in <code>web.config</code> (<code>httpErrors</code>); <code>_bootstrap_wrapper.php</code> gebruikt hetzelfde bestand voor een route die nergens op uitkomt.</li>
                <li>De per-site configs in <code>data/</code> — zie <a href="documentation.php?topic=json_config">JSON-configuratie</a> voor welke, en waarom een legacy-naam met rust gelaten wordt.</li>
            </ul>
        </li>
        <li><code>.env</code> aanmaken op basis van <code>.env.example</code> met minimaal:
            <pre><code>APP_ENVIRONMENT=T
DEPLOY_SECRET=&lt;64-char hex via openssl rand -hex 32&gt;</code></pre>
            Project-specifiek aanvullen met SMTP, DB-paden, LLM-config, etc.
        </li>
        <li>De configs in <code>data/</code> vullen: minimaal <code>data/databases.json</code> (zonder werkende connectie komt de CMA niet verder). Het platform leest <code>data/</code> EERST en valt terug op de defaults in <code>cma/config/&lt;naam&gt;.json</code> — die laatste worden door composer update overschreven, dus niet bewerken.</li>
    </ol>

    <h2>File-rechten checklist</h2>
    <p>De IIS app-pool user (typisch <code>IIS APPPOOL\&lt;sitename&gt;</code>) heeft schrijfrechten nodig op:</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-240">Pad</th><th>Waarom</th></tr></thead>
        <tbody>
            <tr><td><code>vendor/</code></td><td><code>composer update</code> tijdens deploys.</td></tr>
            <tr><td><code>logs/</code></td><td>deploy.log, php_errors.log (mits <code>php.ini</code> daar wijst).</td></tr>
            <tr><td><code>.logs/</code></td><td>app-log, performance-log (in <code>.logs/perf/</code>), debug-log. Wordt door Logger/PerformanceLogger/api-log.php gecreëerd indien afwezig, maar de IIS-user heeft schrijfrechten op de parent <code>data/</code> nodig.</td></tr>
            <tr><td><code>cache/</code></td><td>cache.log, OpCache-files, form-definition cache, perf-log oude locatie waar logreader nog naar zoekt.</td></tr>
            <tr><td><code>.logs/404/</code></td><td>404 log; oude locatie waar logreader nog naar debug-logs zoekt.</td></tr>
            <tr><td><code>cma/</code></td><td>Installer kopieert hier nieuwe bestanden naartoe.</td></tr>
            <tr><td><code>library/</code></td><td>Installer-sync target.</td></tr>
            <tr><td><code>module/</code></td><td>Installer-sync target.</td></tr>
            <tr><td><code>web.config</code></td><td>App-pool recycle via touch tijdens deploys.</td></tr>
            <tr><td><code>db/</code> (bij SQLite)</td><td>SQLite database write, WAL/SHM files.</td></tr>
            <tr><td><code>.sessions/</code></td><td>PHP-session files (een dot-map; een bestaande <code>sessions/</code>-map wordt bij de eerste bootstrap automatisch hernoemd). Opschoning: PHP's eigen GC draait gegarandeerd 1-op-100 per <code>session_start</code> en verwijdert files ouder dan <code>session.gc_maxlifetime</code>. De map hoort in <code>hiddenSegments</code> (zie de check hierboven). Een open sessie houdt een exclusieve lock op haar bestand tot het einde van het verzoek; <code>form_api.php</code> geeft die direct na de bootstrap vrij (<code>session_write_close</code>), omdat een formulier via meerdere gelijktijdige aanroepen laadt (init, keuzelijsten, boom; record en subformulieren) die anders achter elkaar in de rij stonden — gemeten: acht gelijktijdige aanroepen 185-337 ms elk mét lock, 119 ms zonder. Het endpoint leest de sessie alleen; wie er in een API wél iets in wil schrijven, gebruikt <code>Session::set()</code>. Voor de hele site kan hetzelfde met de optie <code>session_alleen_lezen</code> van <code>Bootstrap::init()</code> (standaard uit): de sessie start dan alleen-lezen (<code>read_and_close</code>), behalve onder de padvoorvoegsels in <code>session_open_paden</code>. <code>Session::set()</code>, <code>remove()</code>, <code>clear()</code>, <code>flash()</code>, <code>getFlash()</code>, <code>destroy()</code> en <code>regenerate()</code> openen de sessie dan zelf even en sluiten hem weer; is er al uitvoer verstuurd, dan geven ze een fout (PHP kan de sessie dan niet meer openen). Een rechtstreekse toewijzing aan <code>$_SESSION</code> gaat in die stand stil verloren: zet de optie pas aan als de site buiten de CMA alleen via <code>Session</code> schrijft, en zet paden die dat niet doen in <code>session_open_paden</code>. Het platform zelf schrijft alleen via <code>Session</code> (<code>SessieStartOptiesTest</code>); een site met een eigen bootstrap gebruikt <code>Bootstrap::sessieStartOpties()</code> voor dezelfde regel. Test van het schrijven: <code>SessionTest</code>.</td></tr>
            <tr><td><code>backup/</code></td><td>Database backups door <code>BackupService</code>.</td></tr>
            <tr><td>Site-root <code>.env</code></td><td>Env-switch UI op de Omgeving-tab schrijft hierheen.</td></tr>
        </tbody>
    </table>

    <h2>De _bootstrap.php template chain</h2>
    <p>De Installer plaatst drie samenwerkende bestanden in de site-root als ze nog niet bestaan:</p>
    <ul>
        <li><code>_bootstrap.php</code> — auto-prepended door IIS via <code>web.config</code>. Roept het platform's <code>App\Library\Bootstrap::init()</code> aan en laadt project-specifieke globals.</li>
        <li><code>_bootstrap_wrapper.php</code> — wordt aangeroepen door URL Rewrite rules; include't <code>_bootstrap.php</code> + het target-script.</li>
        <li><code>_bootstrap_constants.inc</code> — bevat <code>STRCHARSET</code>, <code>PROJECTNAAM</code> en andere site-constanten die door legacy code gelezen worden.</li>
    </ul>
    <p>Deze bestanden zijn templates: ze worden eenmalig gekopieerd bij eerste install en daarna NOOIT overschreven door composer update. Wijzigingen in jouw site-specifieke <code>_bootstrap.php</code> overleven dus elke upgrade.</p>

    <h2>Eerste deploy + voorts</h2>
    <p>Zie <a href="documentation.php?topic=deployment">Deployment</a> voor webhook-setup en de DEPLOY_* env-vars.</p>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=iis_config">IIS-configuratie</a>, <a href="documentation.php?topic=environment">Omgeving &amp; .env</a>, <a href="documentation.php?topic=security">Beveiliging</a>.
    </div>
    <?php
}

function render_doc_environment(): void
{
    $activeEnv = (string)($GLOBALS['_env_file'] ?? '.env');
    ?>
    <h1>Omgeving &amp; .env</h1>
    <p class="docs-meta">Hoe het platform bepaalt welke <code>.env</code> wordt geladen en wat <code>APP_ENVIRONMENT</code> precies betekent.</p>

    <?php
    cma_doc_render_check_table('Omgeving — live check op deze site', cma_doc_run_checks([
        'cma_doc_check_settings_registry',
        'cma_doc_check_settings_extra',
        'cma_doc_check_settings_env_documented',
        'cma_doc_check_env_file',
        'cma_doc_check_app_environment_match',
        'cma_doc_check_vendor_in_sync',
    ]));
    ?>

    <h2>Omgeving-codes</h2>
    <p>Alle omgeving-bewuste code leest <code>Application::get('omgeving')</code> dat een ééncijferige code teruggeeft:</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-80">Code</th><th>Naam</th><th>Gebruik</th></tr></thead>
        <tbody>
            <tr><td><code>O</code></td><td>Ontwikkeling</td><td>Lokale dev-omgeving van de developer.</td></tr>
            <tr><td><code>L</code></td><td>Lokaal</td><td>Lokale acceptatie-clone met productie-achtige data.</td></tr>
            <tr><td><code>T</code></td><td>Test</td><td>Shared test-omgeving voor de hele organisatie.</td></tr>
            <tr><td><code>A</code></td><td>Acceptatie</td><td>Pre-production staging.</td></tr>
            <tr><td><code>P</code></td><td>Productie</td><td>Live.</td></tr>
        </tbody>
    </table>
    <h2>Error-weergave</h2>
    <p><code>Bootstrap::configureErrorDisplay()</code> draait twee keer:</p>
    <ul>
        <li><span class="cma-tool__strong">Tijdens bootstrap</span> (vóór <code>.env</code> geladen is): errors staan <span class="cma-tool__strong">AAN</span> + verbose (<code>error_reporting=E_ALL</code>, <code>display_errors</code>, <code>display_startup_errors</code>, <code>html_errors</code>). Zo is een crash vóór <code>.env</code> nooit een stille witte pagina.</li>
        <li><span class="cma-tool__strong">Na het laden van <code>.env</code></span>: opnieuw toegepast met de échte <code>APP_ENVIRONMENT</code>. Alles wat niet <code>P</code> is, of <code>FORCE_DEBUG=1</code>, houdt verbose errors aan. <code>P</code> (productie) zet <code>display_errors</code> UIT — errors gaan nog wél naar de log; forceer per request met <code>FORCE_DEBUG=1</code>.</li>
    </ul>

    <h2>Bestandskeuze: één <code>.env</code> per machine</h2>
    <p>Het platform gebruikt het <span class="cma-tool__strong">single-<code>.env</code> model</span>: elke machine heeft één <code>.env</code> op de site-root met àlle config, inclusief <code>APP_ENVIRONMENT</code>. <code>APP_ENVIRONMENT</code> is nu enkel een <span class="cma-tool__strong">variabele ín dat bestand</span> — het bepaalt niet langer wélk bestand geladen wordt. Dat haalt de "in welke <code>.env.&lt;x&gt;</code> staat mijn secret?"-verwarring weg: app én <code>deploy.php</code> lezen hetzelfde <code>.env</code>.</p>
    <p><code>Bootstrap::detectAndLoadEnv()</code> kiest in deze volgorde:</p>
    <ol>
        <li>Een expliciete <code>env_file</code> meegegeven aan <code>Bootstrap::init()</code> — gebruik die.</li>
        <li>Bestaat er een <code>.env</code> op de site-root? — gebruik die. <span class="cma-tool__strong">(de normale weg)</span></li>
        <li>Anders (legacy fallback, voor nog-niet-gemigreerde sites): is er een OS-level <code>APP_ENVIRONMENT</code> gezet, dan het bijbehorende bestand (<code>L→.env.local</code>, <code>O→.env.development</code>, <code>T→.env.test</code>, <code>A→.env.acceptance</code>, <code>P→.env.production</code>); anders het éérste bestaande bestand in de volgorde <code>.env.local</code> → <code>.env.development</code> → <code>.env.test</code> → <code>.env.acceptance</code> → <code>.env.production</code>.</li>
    </ol>
    <p>Het gekozen bestand staat in <code>$GLOBALS['_env_file']</code> en is zichtbaar op de <a href="tools_serverinfo.php" target="_top">Omgeving-tab</a> als "Actief .env bestand".</p>

    <div class="docs-callout">
        <span class="cma-tool__strong">Migreren:</span> hernoem op elke box <code>.env.production</code> (of <code>.env.local</code>) naar <code>.env</code>. Backward-compatible — een box op de oude per-omgeving bestanden blijft werken tot je migreert.
    </div>

    <div class="docs-callout docs-callout--warn">
        <span class="cma-tool__strong">Let op:</span> <code>APP_ENVIRONMENT</code> in <code>.env</code> wordt pas gelezen <span class="cma-tool__em">nadat</span> de ingebouwde <code>EnvFile</code>-parser het bestand laadt. Vóór dat moment gaat de bootstrap uit van <code>P</code> voor gedrag, maar errors staan tijdens de bootstrap juist AAN zodat een opstartfout zichtbaar is (zie "Error-weergave" hierboven).
    </div>

    <h2>Een waarde lezen: <code>EnvFile::value()</code></h2>
    <p>De waarden uit <code>.env</code> staan in <code>$_ENV</code>. Lees ze met <code>EnvFile::value('SLEUTEL')</code> (eerst <code>$_ENV</code>, dan de omgeving van de webserver), of met <code>$_ENV</code> voorop, nooit alleen met <code>getenv()</code>: een site hoeft ze niet ook met <code>putenv()</code> in de procesomgeving te zetten. Dat kost per verzoek ~10 µs per sleutel (bij 170 sleutels 1,6 ms, gemeten op Windows), en PHP zet de omgeving na elk verzoek terug. Alleen op de opdrachtregel (taken, kindprocessen) is <code>putenv()</code> nodig. <code>getenv()</code> rechtstreeks alleen voor variabelen van het besturingssysteem (<code>SystemRoot</code>, <code>PATH</code> …) en voor de <code>GIT_*</code>-variabelen die een deploy aan git doorgeeft. <code>EnvFileTest</code> faalt op elke andere <code>getenv()</code> zonder <code>$_ENV</code> voorop.</p>

    <h2>Actief .env bestand op deze site</h2>
    <p>Op de huidige site is dat: <code><?= htmlspecialchars($activeEnv) ?></code></p>

    <h2>De env-wissel knop</h2>
    <p>Op de Omgeving-tab van <a href="tools_serverinfo.php" target="_top">Server informatie</a> staat een "Wissel naar T/P" knop naast het omgeving-label. Die schrijft <code>APP_ENVIRONMENT=&lt;target&gt;</code> naar het <span class="cma-tool__strong">actieve</span> env-bestand (niet hardcoded <code>.env</code>; het juiste bestand wordt gepakt). Na refresh leest bootstrap de nieuwe waarde.</p>
    <p>Toggle-doel: <code>P</code> → <code>T</code>; alles anders → <code>P</code>. Een bevestigingsdialoog meldt dat de wijziging in <code>.env</code> wordt weggeschreven en geldt voor alle gebruikers van de site.</p>

    <h2>Welke env-vars zijn er?</h2>
    <p>Er is geen <code>.env.template</code> en geen centrale lijst in code: elke variabele wordt gelezen op de plek die hem nodig heeft, met een eigen default. Hieronder staat per variabele wat hem leest en wat er gebeurt als je hem weglaat. Alles is optioneel tenzij anders vermeld.</p>
    <p>De variabelen die een beheerder zonder bestandstoegang moet kunnen zetten — meldingen, logging, foutweergave — staan in het register <code>Settings::definitions()</code> en zijn omschakelbaar via <span class="cma-tool__strong">Beheerstools → Systeeminstellingen</span>. Dat scherm schrijft naar hetzelfde env-bestand dat de bootstrap laadt, en alleen wat je verandert (<code>Settings::isUnchanged()</code>): een instelling die je niet aanpast, houdt haar regel (of blijft zonder regel), een gewijzigde waarde wordt weggeschreven, en een veld dat je leegmaakt verliest zijn regel. Het scherm vergelijkt niet met de standaard: veel instellingen leest <code>app.php</code> uit diezelfde <code>.env</code>, zodat een ingevulde waarde daar altijd gelijk is aan de standaard; vergelijken met de standaard zou zo’n regel weghalen (<code>SSO_CLIENT_ID</code> bijvoorbeeld, en dan staat SSO uit).</p>

    <h3>Omgeving</h3>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-220">Variabele</th><th class="docs-kol-150">Default</th><th>Gelezen door &amp; effect</th></tr></thead>
        <tbody>
            <tr><td><code>APP_ENVIRONMENT</code></td><td><code>P</code></td><td><code>Bootstrap</code> — de omgevingscode (<code>O</code>/<code>L</code>/<code>T</code>/<code>A</code>/<code>P</code>) uit de tabel bovenaan. Bepaalt debug-gedrag, niet welk bestand geladen wordt. Een OS-level waarde in de app-pool overrulet het bestand.</td></tr>
        </tbody>
    </table>

    <h3>Instelbaar via Systeeminstellingen</h3>
    <p>De tabellen hieronder komen uit het register <code>App\Library\Settings::definitions()</code> — dezelfde lijst die Beheerstools → Systeeminstellingen toont en die <code>window.CMA.settings</code> vult. Een variabele die hier staat, staat dus ook op het scherm; een site kan de lijst uitbreiden via <code>settings_extra</code> in <code>app.php</code> (zie onder).</p>
    <?php cma_doc_render_settings_tables(); ?>

    <h3>Eigen instellingen van een site</h3>
    <p>Een site registreert eigen instellingen in <code>app.php</code>; ze verschijnen in het scherm, in deze tabellen en — met een <code>client</code>-naam — in <code>window.CMA.settings</code>. Platformsleutels en al gebruikte variabelen winnen; wat niet past wordt overgeslagen en staat in de check bovenaan deze pagina.</p>
    <pre><code>$GLOBALS['Application']['settings_groups_extra'] = ['shop' =&gt; ['caption' =&gt; 'Webshop', 'order' =&gt; 500]];
$GLOBALS['Application']['settings_extra'] = [
    'shop_min_order' =&gt; [
        'env' =&gt; 'SHOP_MIN_ORDER', 'type' =&gt; 'float', 'default' =&gt; 25.0, 'min' =&gt; 0, 'max' =&gt; 10000,
        'group' =&gt; 'shop', 'label' =&gt; 'Minimum bestelbedrag',
        'hint' =&gt; 'Onder dit bedrag kan niet worden afgerekend.', 'client' =&gt; 'shopMinOrder',
    ],
];</code></pre>
    <p>Lezen gaat overal met <code>Settings::get('shop_min_order')</code>. Types: <code>bool</code>, <code>flag</code>, <code>int</code>, <code>float</code>, <code>text</code>, <code>secret</code>, <code>email</code>, <code>list</code>, <code>select</code> (met <code>options</code>); <code>app</code> noemt een oudere Application-key als terugval, <code>requires</code> een sleutel die gevuld moet zijn als de schakelaar aan staat, <code>hidden</code> houdt een instelling van het scherm. Registratie gebeurt in de bootstrap direct na <code>app.php</code>; code die eerder draait ziet alleen de platforminstellingen.</p>

    <h3>Elders gedocumenteerd</h3>
    <ul>
        <li><span class="cma-tool__strong">Deploy</span>: <code>DEPLOY_SECRET</code>, <code>DEPLOY_BRANCH</code>, <code>DEPLOY_SITE_ROOT</code>, <code>DEPLOY_PIPELINE</code>, <code>DEPLOY_COMPOSER_UPDATE</code>, <code>DEPLOY_COMPOSER_CLEAR_CACHE</code>, <code>DEPLOY_RUN_TESTS</code>, <code>DEPLOY_MIGRATE</code>, <code>DEPLOY_MIGRATE_BACKUP</code>, <code>DEPLOY_RECYCLE_TOUCH</code>, <code>DEPLOY_LOG_FILE</code>, <code>DEPLOY_POST_HOOK</code> — zie <a href="documentation.php?topic=deployment">Deployment</a>.</li>
        <li><span class="cma-tool__strong">LLM</span>: <code>LLM_PROVIDER</code>, <code>LLM_URL</code>, <code>LLM_MODEL</code>, <code>LLM_KEY</code>, <code>LLM_FALLBACK_MODEL</code>, <code>OCR_VISION_KEY</code>, <code>OCR_VISION_PROVIDER</code>, <code>LLM_MODELS_DIR</code> — zie <a href="documentation.php?topic=llm">LLM-configuratie</a>.</li>
    </ul>

    <h3>Wat NIET uit .env komt</h3>
    <p>Twee valkuilen, omdat de naam anders suggereert:</p>
    <ul>
        <li><span class="cma-tool__strong">Mail</span>: <code>mail_server</code>, <code>mail_server_port</code>, <code>mail_username</code>, <code>mail_password</code> lopen via <code>Application::get</code> en komen dus uit <code>app.php</code> / <code>global.asa.php</code>.</li>
        <li><span class="cma-tool__strong">Database-verbindingen</span>: die staan in <code>data/databases.json</code>. Wil je een wachtwoord tóch in <code>.env</code> houden, gebruik dan de <code>[env:NAAM]</code>-placeholder ín de connectionString — zie <a href="documentation.php?topic=json_config">JSON-configuratie</a>. De legacy <code>CONN_USERS_PATH</code>/<code>CONN_USERS_DRIVER</code> worden niet door de bootstrap gelezen; alleen <code>tools/reload_env.php</code> zet ze door naar <code>Application</code>.</li>
    </ul>

    <h2>Project-specifieke configs</h2>
    <p>Naast <code>.env</code> heeft het platform een twee-lagen JSON-config (platform-defaults in <code>cma/config/</code>, per-site overrides in <code>data/</code>) voor o.a. <code>app.json</code>, <code>menu.json</code> en <code>reports.json</code>. Dat staat volledig beschreven in <a href="documentation.php?topic=json_config">JSON-configuratie</a>.</p>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=installation">Installatie</a>, <a href="documentation.php?topic=deployment">Deployment</a>, <a href="documentation.php?topic=security">Beveiliging</a>.
    </div>
    <?php
}

function render_doc_images(): void
{
    ?>
    <h1>WebP &amp; responsive afbeeldingen</h1>
    <p class="docs-meta">Hoe het platform geüploade afbeeldingen naar WebP converteert en responsive varianten genereert — plus de batch-tool voor bestaande beelden.</p>

    <?php cma_doc_render_check_table('Beeldconversie — live check op deze site', cma_doc_run_checks([
        'cma_doc_check_webp_gd',
        'cma_doc_check_cwebp',
    ])); ?>

    <h2>Twee helper-classes</h2>
    <ul>
        <li><code>App\Library\Image</code> — laag-niveau GD/cwebp bewerkingen: <code>convertToWebP()</code>, <code>resize()</code>, <code>crop()</code>, <code>cropAndResize()</code>, <code>rotate()</code> (corrigeert EXIF-oriëntatie), <code>thumbnail()</code>, <code>optimize()</code>, plus detectie <code>isWebPSupported()</code> / <code>isCwebpAvailable()</code>.</li>
        <li><code>App\Library\ResponsiveImage</code> — variant-generatie en front-end output: <code>generate()</code>, <code>imgTag()</code> (bouwt een <code>&lt;img srcset&gt;</code>), <code>hasVariants()</code>, <code>deleteVariants()</code>, <code>batchGenerate()</code>, <code>scan()</code>, <code>cleanup()</code>.</li>
    </ul>

    <h2>Wat er bij een upload gebeurt</h2>
    <p>De upload-handler (<code>form_api.php?action=uploadImage</code>) detecteert WebP-support, schaalt de afbeelding terug binnen <code>maxWidth</code>×<code>maxHeight</code> (standaard <code>EDITOR_IMAGE_MAX_WIDTH</code>×<code>EDITOR_IMAGE_MAX_HEIGHT</code>, 800×600), weigert bestanden boven <code>UPLOAD_MAX_MB</code> en buiten <code>UPLOAD_IMAGE_MIME_TYPES</code>, schrijft het resultaat als <code>.webp</code> (kwaliteit <code>IMAGE_WEBP_QUALITY</code>, 85) en roept dan <code>ResponsiveImage::generate()</code> aan. Zonder GD-WebP-support valt de upload terug op JPEG.</p>
    <p><span class="cma-tool__strong">Bestandstypen en namen (<code>LibUpload::Save()</code>, <code>Upload::extensionError()</code>).</span> Uitvoerbare typen worden altijd geweigerd: <code>php</code>, <code>phtml</code>, <code>phar</code>, <code>asp</code>, <code>aspx</code>, <code>config</code>, <code>cgi</code>, <code>exe</code>, <code>bat</code>, <code>ps1</code> en vergelijkbare (<code>Upload::BLOCKED_EXTENSIONS</code>), ook achter een punt of spatie (<code>x.php.</code>) of een puntkomma (<code>x.asp;.jpg</code>). Een vooraf ingestelde <code>Filename</code> krijgt nooit een pad: <code>../map/naam.txt</code> wordt <code>naam.txt</code> in het uploadpad. Met <code>UPLOAD_ALLOWED_EXTENSIONS</code> (kommagescheiden, zonder punt) beperk je de rest tot een lijst; leeg betekent elk type behalve de geblokkeerde.</p>
    <p><span class="cma-tool__strong">CSV-injectie (<code>ReportExporter::neutralizeFormula()</code>).</span> In een CSV- of Excel-export krijgt een tekstcel die met <code>=</code>, <code>+</code>, <code>-</code>, <code>@</code>, een tab of een regeleinde begint een apostrof ervoor, zodat Excel hem niet als formule uitvoert. Getallen (<code>-5</code>, <code>+31612345678</code>, <code>1,5</code>) blijven zoals ze zijn. Ook de kolomnamen krijgen die behandeling.</p>
    <p>Het origineel blijft staan; de varianten komen in een <code>.responsive/</code>-submap naast het bestand:</p>
    <pre><code>/images/foto.jpg                      &larr; origineel (blijft staan)
/images/.responsive/foto-300w.webp    &larr; 300px variant
/images/.responsive/foto-400w.webp    &larr; 400px variant
/images/.responsive/foto-800w.webp    &larr; 800px variant
/images/.responsive/foto-1200w.webp   &larr; 1200px variant
/images/.responsive/foto.webp         &larr; volledige WebP</code></pre>
    <p>Breedtes en kwaliteit zijn instellingen (Beheerstools → Systeeminstellingen, groep Uploads &amp; afbeeldingen): <code>ResponsiveImage::sizes()</code> leest <code>RESPONSIVE_IMAGE_SIZES</code> (300, 400, 800, 1200), <code>ResponsiveImage::defaultQuality()</code> leest <code>IMAGE_WEBP_QUALITY</code> (85). De map <code>RESPONSIVE_DIR = '.responsive'</code> is een constante: wijzigen maakt elke bestaande variant onvindbaar. Varianten groter dan het origineel worden overgeslagen; een gewijzigde breedtelijst geldt voor nieuwe uploads en de batch-conversie, bestaande varianten blijven staan.</p>

    <h2>Crop / roteren / schalen</h2>
    <p>In de file-browser (<code>cma/wizards/file-browser.php</code>) werken crop, rotate en resize <span class="cma-tool__em">in-place</span> op het bestand. Na elke bewerking worden de oude varianten verwijderd (<code>deleteVariants()</code>) en opnieuw gegenereerd (<code>generate()</code>), zodat de <code>.responsive/</code>-set altijd klopt met de huidige inhoud. Deze bewerk-acties (<code>rotate</code>/<code>filter</code>/<code>crop</code>/<code>autocrop</code>/<code>restore</code>/<code>resize</code>) vereisen een ingelogde CMA-gebruiker.</p>

    <h2>Losse afbeeldingseditor (<code>image-editor.php</code>)</h2>
    <p>Dezelfde bewerkingen zijn los bruikbaar via <code>/cma/image-editor.php</code> &mdash; een schermvullende editor die een <span class="cma-tool__em">bestaande</span> afbeelding op het pad bewerkt. Hij wordt geopend vanaf drie plekken: (1) de knop <span class="cma-tool__strong">Open volledige editor</span> (icoon <code>lnr-picture</code>) in het rechterpaneel van de file-browser; (2) het <span class="cma-tool__strong">bewerk-icoon</span> (<code>lnr-crop</code>) naast een <span class="cma-tool__em">image</span>-veld op een CMA-formulier &mdash; dat opent de editor op het huidige beeld en neemt bij Klaar de (mogelijk hernoemde) bestandsnaam over als veldwaarde; en (3) vanaf de front-end van een consumer-site (zie <a href="https://www.karaatedelstenen.nl/tools/quick_add_stone.php">quick_add_stone.php</a>). Hij draait geen eigen beeldbewerking maar delegeert elke actie naar het bestaande endpoint in <code>file-browser.php</code>, zodat er niets wordt gedupliceerd.</p>
    <p><span class="cma-tool__strong">Login-guard:</span> bovenaan controleert de pagina <code>SecurityHelper::isLoggedIn()</code>. Een niet-ingelogde bezoeker krijgt een inline <code>&lt;lib-message type="error"&gt;</code> (&ldquo;Geen toegang&rdquo;) i.p.v. een redirect, zodat het in een ingebedde dialog leesbaar blijft.</p>
    <p><span class="cma-tool__strong">Query-parameters:</span> <code>basepath</code> (verplicht), <code>file</code> (verplicht), <code>path</code> (submap), en de veldregel <code>resizetype</code>/<code>resizewidth</code>/<code>resizeheight</code>.</p>
    <p><span class="cma-tool__strong">Veld-definitieregels</span> (<code>FormControlHelper::IMG_*</code>) worden afgedwongen:</p>
    <table class="listtable">
        <thead><tr class="listheader"><th><code>resizetype</code></th><th>Gedrag</th></tr></thead>
        <tbody>
            <tr><td>0 — vrij</td><td>Crop zonder verhoudingsslot, geen vaste uitvoermaat.</td></tr>
            <tr><td>1 — maximum</td><td>Crop vrij; bij <span class="cma-tool__strong">Klaar</span> wordt de afbeelding zo nodig teruggeschaald binnen <code>W×H</code> (verhouding behouden).</td></tr>
            <tr><td>2 — vast</td><td>Crop-selectie zit vast op de verhouding <code>W/H</code> en de uitvoer is exact <code>W×H</code> (<code>Image::cropAndResize</code>).</td></tr>
        </tbody>
    </table>
    <p><span class="cma-tool__strong">Retour-contract:</span> bij Klaar post de editor <code>{type:'image-editor-complete', file, width, height}</code> naar <code>window.parent</code> én <code>window.opener</code>; bij annuleren <code>{type:'image-editor-cancel'}</code>. De file-browser luistert hierop en ververst de details; het CMA-image-veld (<code>FormController.openImageEditor</code>) opent de editor als popup en zet bij Klaar via de <code>message</code>-listener de nieuwe <code>file</code>/afmetingen terug in het veld; een front-end opslaglistener gebruikt <code>file</code> als de opgeslagen bestandsnaam.</p>

    <h2>Front-end gebruik</h2>
    <p><code>ResponsiveImage::imgTag($url, $alt, $sizes, $class, $attrs)</code> bouwt een compleet <code>&lt;img&gt;</code> met <code>srcset</code> over de beschikbare breedtes. Ontbreken er varianten, dan valt de tag netjes terug op de originele URL.</p>

    <h2>cwebp vs GD</h2>
    <p><code>convertToWebP()</code> gebruikt bij voorkeur de <code>cwebp</code> CLI (behoudt ICC-kleurprofielen) en valt terug op GD als die ontbreekt (GD stript ICC → klein kleurverschil mogelijk). Zonder beide is conversie niet mogelijk. De live-check bovenaan toont wat deze site heeft.</p>

    <h2>Batch-tool voor bestaande afbeeldingen</h2>
    <p><span class="cma-tool__strong">Alle beheerstools → WebP beeld-conversie</span> (<code>tools/tools_webp_convert.php</code>) scant een map, toont per afbeelding of er varianten zijn, en genereert/hergenereert of ruimt op (<code>cleanup()</code> verwijdert alle <code>.responsive/</code>-mappen). De tool verwerkt tot 20 bestanden per request en toont GD/cwebp-diagnostiek.</p>
    <p><span class="cma-tool__strong">Geheugen &amp; foutrapportage:</span> een te grote afbeelding laat GD het <code>memory_limit</code> (512&nbsp;MB tijdens conversie) overschrijden — een <span class="cma-tool__em">niet-vangbare</span> fatal die de hele batch met een lege HTTP 500 zou afbreken. De tool schat daarom vooraf het benodigde geheugen (~5&nbsp;bytes/pixel) en slaat een te groot beeld over met een concrete reden in de foutenlijst, zodat de rest van de batch doorloopt. Breekt er tóch een fatal door (bv. een time-out), dan vangt een <code>register_shutdown_function</code> die op en stuurt JSON terug met de <span class="cma-tool__em">naam van het bestand</span> waarop het stukliep, de foutmelding en het geheugenpiekgebruik — die verschijnen op het scherm i.p.v. een generieke 500. De client parseert dat JSON-antwoord ook bij een 500-status en strip HTML uit een eventuele foutpagina.</p>

    <h2>Configuratie</h2>
    <p>Er zijn <span class="cma-tool__strong">geen env-vars</span> voor beeldconversie. Alles zit in de constanten op <code>ResponsiveImage</code> en de <code>maxWidth</code>/<code>maxHeight</code> POST-parameters van de upload-handler.</p>

    <h2>Troubleshooting</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th>Symptoom</th><th>Oorzaak</th><th>Oplossing</th></tr></thead>
        <tbody>
            <tr><td>Uploads worden JPEG i.p.v. WebP</td><td>GD mist WebP-support</td><td>GD-build met libwebp installeren (zie live-check).</td></tr>
            <tr><td>Klein kleurverschil na conversie</td><td>GD stript het ICC-profiel</td><td><code>cwebp</code> installeren — dan blijven kleurprofielen behouden.</td></tr>
            <tr><td>Oude variant blijft zichtbaar na crop</td><td>Varianten niet vernieuwd</td><td>De file-browser doet <code>deleteVariants()</code>+<code>generate()</code>; bij handmatige edits idem aanroepen.</td></tr>
            <tr><td>Geen <code>srcset</code> in de output</td><td>Geen varianten aanwezig</td><td>Draai de batch-tool of <code>ResponsiveImage::generate()</code> op de map.</td></tr>
            <tr><td>Batch-conversie stopt na een paar beelden met HTTP 500</td><td>Grote afbeelding put GD-geheugen uit → niet-vangbare fatal breekt de request af</td><td>De tool slaat te grote beelden over met reden en meldt het bestand waarop een fatal stukliep op het scherm. Verhoog <code>memory_limit</code> of verklein het bronbeeld.</td></tr>
            <tr><td><code>image-editor.php</code> toont &ldquo;Geen toegang&rdquo;</td><td>Geen geldige CMA-sessie (<code>CMAU</code>-cookie)</td><td>Log in op de CMA; de editor en zijn bewerk-acties vereisen een ingelogde gebruiker.</td></tr>
            <tr><td>Na de update moet iedereen opnieuw inloggen, of een script/test met alleen <code>CMAU</code> komt de CMA niet meer in</td><td>Een sessie is <code>CMAU</code> + <code>CMAG</code>: <code>SecurityHelper::isLoggedIn()</code> eist dat <code>CMAG</code> gelijk is aan <code>tblUsers.userGUID</code> (<code>guidKlopt()</code>). Alleen <code>CMAU=&lt;id&gt;</code> geeft geen toegang.</td><td>Gewoon inloggen (login.php en sso_callback.php zetten beide cookies). Een test zet <code>CMAG</code> met de userGUID uit tblUsers. Ontbreekt de kolom userGUID helemaal (oude, gekopieerde gebruikersdatabase), dan valt er niets te vergelijken en blijft alleen <code>CMAU</code> gelden &mdash; draai dan de migraties.</td></tr>
            <tr><td>Editor slaat op maar de maat klopt niet met het veld</td><td><code>resizetype/-width/-height</code> niet meegegeven aan de URL</td><td>Open via een image-veld (form-controller geeft de veldregel mee) of zet de params expliciet in de URL.</td></tr>
        </tbody>
    </table>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=json_config">JSON-configuratie</a>, <a href="documentation.php?topic=architecture">Architectuur</a>.
    </div>
    <?php
}

function render_doc_json_config(): void
{
    ?>
    <h1>JSON-configuratie</h1>
    <p class="docs-meta">De twee-lagen JSON-config (platform-defaults + per-site overrides), welke bestanden er zijn, wie ze leest en welke laag wint. Niet te verwarren met <a href="documentation.php?topic=json_forms">JSON-gedreven formulieren</a>.</p>

    <h2>Twee lagen</h2>
    <ul>
        <li><code>cma/config/&lt;naam&gt;.json</code> — platform-defaults, gebundeld met het pakket. <span class="cma-tool__strong">Worden door <code>composer update</code> overschreven</span> — niet bewerken voor site-specifieke waarden.</li>
        <li><code>data/&lt;naam&gt;.json</code> op de site-root — per-site overrides. De Installer raakt <code>data/</code> nooit aan, dus deze blijven over een update heen staan.</li>
    </ul>
    <div class="docs-callout">
        <span class="cma-tool__strong">Regel:</span> wil je iets site-specifieks aanpassen, zet het in <code>data/</code>. Een wijziging in <code>cma/config/</code> verdwijnt bij de eerstvolgende <code>composer update</code>.
    </div>

    <h2>De configbestanden</h2>
    <p>In <code>cma/config/</code> zitten: <code>cma_branding.json</code>, <code>menu.json</code>, <code>cma_reports.json</code> en <code>migrations.json</code>; <code>control-types.json</code> staat direct in <code>cma/</code>. Wie wat leest en welke laag wint:</p>
    <table class="listtable">
        <thead><tr class="listheader"><th>Bestand</th><th>Inhoud</th><th>Lezer</th><th>Welke laag wint</th></tr></thead>
        <tbody>
            <tr><td><code>cma_branding.json</code></td><td>Branding: logo, kleuren, bedrijfs-URL</td><td><code>cma_get_app_logo()</code> (bootstrap.inc)</td><td><code>data/cma_branding.json</code> → legacy <code>data/app.json</code> → <code>cma/config/cma_branding.json</code> → legacy <code>cma/config/app.json</code></td></tr>
            <tr><td><code>cma_menu.json</code></td><td>Navigatiestructuur, menu-items</td><td><code>MenuService::CONFIG_PATH</code></td><td>Bij voorkeur <code>data/cma_menu.json</code>, met legacy-terugval naar <code>data/menu.json</code> (géén terugval naar <code>cma/config/</code>)</td></tr>
            <tr><td><code>cma_reports.json</code></td><td>SQL-rapportdefinities</td><td><code>ReportsService::configPath()</code></td><td>Bij voorkeur <code>data/cma_reports.json</code>, met legacy-terugval naar <code>data/reports.json</code> (géén terugval naar <code>cma/config/</code>)</td></tr>
            <tr><td><code>databases.json</code></td><td>DB-connecties (single source of truth)</td><td><code>Bootstrap::initDatabaseConnections()</code> + <code>Cma\ConfigLoader</code></td><td>alleen <code>data/databases.json</code> — het platform levert geen default-connecties</td></tr>
            <tr><td><code>control-types.json</code></td><td>Legacy Access-besturingstype-mapping</td><td><code>Cma\ConfigLoader</code> (alias)</td><td><code>/cma/control-types.json</code> (systeem-eigen)</td></tr>
            <tr><td><code>migrations.json</code></td><td>Schema-versie + migratiestappen</td><td><code>MigrationService</code> + <code>Bootstrap</code> + <code>ConfigLoader</code></td><td><code>/cma/config/migrations.json</code> (systeem-eigen, enige bron; <code>targetVersion</code> stuurt de migratiecheck)</td></tr>
        </tbody>
    </table>
    <p><span class="cma-tool__em">Let op de asymmetrie:</span> <code>cma_branding.json</code> kent een terugval van <code>data/</code> naar <code>cma/config/</code>; <code>cma_menu.json</code> en <code>cma_reports.json</code> wijzen rechtstreeks naar <code>data/</code> zonder terugval naar <code>cma/config/</code>. Voor <code>databases.json</code> is <code>data/</code> in de praktijk ook de enige laag: <code>Cma\ConfigLoader</code> — en dus elk CMA-scherm — leest niets anders, en het platform levert geen <code>cma/config/databases.json</code> meer. <code>Bootstrap</code> leest dat pad nog wél als tweede kandidaat, puur voor een site die zijn connecties daar had staan voordat ze naar <code>data/</code> verhuisden. <code>MenuService</code> leest bij voorkeur <code>data/cma_menu.json</code> en valt alleen terug op de legacy <code>data/menu.json</code>. Ontbreken beide, dan is het menu leeg.</p>

    <h2><code>$schema</code>-verwijzingen</h2>
    <p>De JSON Schema's staan in <code>cma/config/schema/</code> en worden met het pakket meegeleverd. Een configbestand verwijst ernaar met een <code>$schema</code>-regel bovenaan; editors gebruiken die voor validatie en IntelliSense.</p>
    <p>Die verwijzing is <span class="cma-tool__strong">relatief aan de map van het bestand zelf</span> — dus het aantal <code>../</code>-stappen verschilt per locatie: <code>data/</code> zit één niveau van de site-root, <code>assets/forms/</code> twee. Klopt het pad niet, dan valt de editor stil terug op géén validatie: er komt geen waarschuwing, het bestand ziet er gewoon goed uit. Vandaar de controle hieronder.</p>
    <table class="listtable">
        <thead><tr class="listheader"><th>Config staat in</th><th>Correcte <code>$schema</code></th></tr></thead>
        <tbody>
            <tr><td><code>cma/config/</code></td><td><code>./schema/&lt;naam&gt;.schema.json</code></td></tr>
            <tr><td><code>cma/</code></td><td><code>./config/schema/&lt;naam&gt;.schema.json</code></td></tr>
            <tr><td><code>data/</code></td><td><code>../cma/config/schema/&lt;naam&gt;.schema.json</code></td></tr>
            <tr><td><code>assets/forms/</code>, <code>assets/datastores/</code>, <code>assets/contentblocks/</code></td><td><code>../../cma/config/schema/&lt;naam&gt;.schema.json</code></td></tr>
            <tr><td><code>cma/assets/contentblocks/</code></td><td><code>../../config/schema/&lt;naam&gt;.schema.json</code></td></tr>
        </tbody>
    </table>
    <p><code>cma/config/schema/</code> is de enige schemamap. Verwijst iets naar een schema elders, of naar een gewoon JSON-bestand dat toevallig bestaat, dan valt de validatie stil weg — de controle hieronder eist daarom dat elke verwijzing in <code>cma/config/schema/</code> uitkomt.</p>
    <p>Genereer je zelf JSON, bereken het pad dan uit de doelmap met <code>App\Library\File::relativePath()</code> in plaats van het in te typen.</p>
    <?php cma_doc_render_check_table('Controle op deze site', cma_doc_run_checks(['cma_doc_check_json_schema_refs'])); ?>

    <h2>Welk schema hoort bij welk bestand</h2>
    <p>Elk schema in <code>cma/config/schema/</code> hoort bij precies één configbestand (of, bij formulierdefinities, bij een hele map). De verplichte top-level keys komen uit het <code>required</code>-veld van het schema zelf:</p>
    <table class="listtable">
        <thead><tr class="listheader"><th>Configbestand</th><th>Schema</th><th>Verplichte keys</th><th>Te bewerken via</th></tr></thead>
        <tbody>
            <tr><td><code>data/databases.json</code></td><td><code>databases.schema.json</code></td><td><code>databases[]</code></td><td>Alleen met de hand (geen onderhoudsformulier)</td></tr>
            <tr><td><code>data/cma_menu.json</code></td><td><code>menu.schema.json</code></td><td><code>menus[]</code></td><td>CMA-formulieren <code>_menus</code> en <code>_menu_items</code></td></tr>
            <tr><td><code>data/cma_branding.json</code></td><td><code>cma_branding.schema.json</code></td><td><code>company</code></td><td>Alleen met de hand</td></tr>
            <tr><td><code>data/cma_reports.json</code></td><td><code>cma_reports.schema.json</code></td><td><code>reports[]</code></td><td>Rapportontwerper</td></tr>
            <tr><td><code>data/cma_tools.json</code></td><td><code>cma_tools.schema.json</code></td><td><code>groups[]</code></td><td>Alleen met de hand. Gelezen door <code>tools_catalog.inc</code>, met legacy-terugval op <code>data/tools.json</code>. Per item optioneel <code>"target": "R"</code>: een site-root <code>href</code> laadt dan in het tools-venster in plaats van in een nieuw tabblad. En <code>"replaces": ["tools/tools_phpunit.php"]</code>: hulpmiddelen van het platform die dit item overneemt; die staan dan niet ook nog in het menu (alleen voor wie dit item ziet), hun pagina blijft werken. <code>"snel": true</code> (of een kortere naam): ook een tegel in Snelle toegang op het dashboard. Een groep met de naam van een map van het platform (<code>Site gezondheid</code>) komt in die map, onder de eigen hulpmiddelen.</td></tr>
            <tr><td><code>data/bestandsmappen.xml</code></td><td><span class="cma-tool__em">geen schema</span></td><td><code>&lt;bestandsmappen&gt;</code></td><td>Eén keer opgebouwd uit de oude repository (<code>BestandsMappen::uitRepository()</code>), daarna met de hand. Gelezen door <code>App\Library\BestandsMappen</code>; zie <span class="cma-tool__em">Bestandsmappen</span> hieronder.</td></tr>
            <tr><td><code>data/image-profiles.json</code></td><td><span class="cma-tool__em">geen schema</span></td><td>—</td><td>Alleen met de hand. Gelezen door <code>App\Library\ImageProfiles</code>; zie <a href="documentation.php?topic=images">WebP &amp; afbeeldingen</a>.</td></tr>
            <tr><td><code>cma/control-types.json</code></td><td><code>control-types.schema.json</code></td><td><code>controlTypes[]</code></td><td>Alleen met de hand</td></tr>
            <tr><td><code>cma/config/migrations.json</code></td><td><code>migrations.schema.json</code></td><td><code>schemaVersion</code>, <code>targetVersion</code>, <code>migrations[]</code></td><td>Alleen met de hand — zie <a href="documentation.php?topic=migrations">Platform updates schrijven</a></td></tr>
            <tr><td><code>assets/datastores/data-sources.json</code></td><td><code>data-sources.schema.json</code></td><td><code>dataSources[]</code></td><td>Alleen met de hand</td></tr>
            <tr><td><code>cma/assets/contentblocks/contentblocks.json</code></td><td><code>contentblocks.schema.json</code></td><td>geen (<code>templates[]</code> is de inhoud)</td><td>CMA-formulier <code>contentblocks</code></td></tr>
            <tr><td><code>assets/forms/*.json</code> en <code>cma/assets/forms/definitions/*.json</code></td><td><code>form-definition.schema.json</code></td><td><code>name</code>, <code>table</code>, <code>fields[]</code></td><td>CMA-formulier <code>formdefinitions</code></td></tr>
        </tbody>
    </table>
    <h3>Wat een verse installatie zelf krijgt</h3>
    <p>De Installer maakt bij elke <code>composer install/update</code> de per-site configs aan die er nog niet zijn: <code>cma_menu.json</code>, <code>cma_reports.json</code>, <code>cma_tools.json</code>, <code>databases.json</code> en <code>image-profiles.json</code> — leeg, met de juiste <code>$schema</code>-verwijzing erin. Voor elk van die vijf betekent "leeg" precies hetzelfde als "afwezig" voor de lezer, dus er verandert niets aan een draaiende site; wat je wint is een bestand om te bewerken in plaats van een map die er niet is. <code>cma_branding.json</code> is de uitzondering en wordt gevuld met de meegeleverde standaarden, omdat <code>cma_get_app_logo()</code> het eerste bestand pakt dat bestaat en een leeg bestand het CMA-logo dus zou verbergen.</p>
    <div class="docs-callout docs-callout--warn"><span class="cma-tool__strong">Een legacy-naam wordt nooit overschaduwd.</span> Gebruikt de site nog <code>data/menu.json</code>, <code>reports.json</code>, <code>tools.json</code> of <code>app.json</code>, dan maakt de Installer de <code>cma_</code>-tweeling níet aan. De lezers pakken namelijk het <code>cma_</code>-bestand als het bestaat en vallen alleen anders terug op de oude naam — een lege <code>cma_menu.json</code> ernaast zou dus geen standaard toevoegen maar het echte menu wegdrukken, en dat merk je pas als de zijbalk leeg blijft.</div>
    <p>Bestaande bestanden worden nooit aangeraakt; het geldt alleen voor wat ontbreekt. Naast de configs zet dezelfde stap ook <code>404.php</code> en <code>src/pages/maintenance.php</code> neer als de site die nog niet heeft — zie <a href="documentation.php?topic=installation">Installatie</a>.</p>
    <?php cma_doc_render_check_table('Controle op deze site', cma_doc_run_checks(['cma_doc_check_site_defaults'])); ?>

    <p><code>modules.schema.json</code> hoort bij een <code>modules.json</code> die het platform niet meelevert en die geen migratie aanmaakt. <code>CmaRepository</code> vraagt er nog naar met <code>ConfigLoader::exists('modules')</code> en slaat dat pad over als het bestand er niet is — het schema is dus een overblijfsel, geen contract.</p>

    <div class="docs-callout docs-callout--warn">
        <span class="cma-tool__strong">Een schema wordt gecontroleerd bij het schrijven, niet bij het lezen.</span> <code>ConfigLoader::save()</code> valideert het hele document tegen het schema en weigert te schrijven als de wijziging een overtreding introduceert; <code>load()</code> controleert niets. Een bestand dat je met de hand kapot maakt wordt dus nog steeds ingelezen — wat er misgaat merk je pas bij de eerste lezer die een key mist. Voor een controle vooraf: <a href="tools_validate_config.php" target="_top">Config valideren</a>.
    </div>

    <h2>Valideren bij opslaan</h2>
    <p>Elke schrijfactie via <code>ConfigLoader::save()</code> — dus ook alles wat de CMA-onderhoudsformulieren en <code>api/config_post.php</code> doen — loopt langs <code>App\Library\JsonSchema</code>. Weigert de validator, dan komt er geen byte op schijf en zegt <code>ConfigLoader::lastErrors()</code> per fout wélke key het is: <code>databases[2].id: moet integer zijn, is string</code>. Die tekst komt terug in het formulier.</p>
    <p>Eén regel is belangrijk om te snappen: geweigerd worden alleen overtredingen die <span class="cma-tool__strong">deze wijziging introduceert</span>. Stond er al iets in het bestand dat het schema schendt, dan blijft dat bestand bewerkbaar — anders zou het aanzetten van validatie precies de schermen blokkeren waarmee je het zou moeten repareren. Wat er al fout stond zie je in <a href="tools_validate_config.php" target="_top">Config valideren</a>.</p>
    <p>Schrijven gaat via een tijdelijk bestand plus <code>rename()</code>, met de vorige versie als <code>data/.backup/bestanden/&lt;bestand&gt;.bak</code>. Een mislukte schrijfactie kan dus geen half bestand achterlaten, en een verkeerde wijziging is terug te zetten door die <code>.bak</code> over het origineel te kopiëren. Lukt de rename niet (een vergrendeld doelbestand), dan valt <code>save()</code> terug op in-place schrijven — de wijziging kwijtraken is erger dan atomiciteit kwijtraken.</p>
    <p>De validator dekt de keywords die deze schema's gebruiken: <code>type</code> (ook als union, bv. <code>["string","null"]</code>), <code>required</code>, <code>properties</code>, <code>additionalProperties</code> (als schema of <code>false</code>), <code>items</code>, <code>enum</code>, <code>oneOf</code>, <code>$ref</code> (lokaal, <code>#/definitions/…</code>), <code>minimum</code>, <code>maximum</code>, <code>pattern</code>, <code>minItems</code>, <code>maxItems</code> en <code>contains</code> met <code>minContains</code>/<code>maxContains</code>. Andere keywords worden genegeerd, zoals de spec voorschrijft — <code>title</code>, <code>description</code> en <code>default</code> zijn dus vrij te gebruiken. Gebruik je in een nieuw schema iets zwaarders (<code>allOf</code>, <code>if/then</code>, remote <code>$ref</code>), dan wordt dat stil overgeslagen: dan hoort de validator uitgebreid te worden, niet het schema versimpeld.</p>
    <h3>Extra controle voor databases.json</h3>
    <p><code>databases.json</code> is het enige configbestand waarvan de inhoud de hele site kan platleggen, en een structureel correcte entry kan nog steeds naar een database wijzen die niet te openen is. Daarom opent <code>save()</code> elke connectie die <span class="cma-tool__strong">deze wijziging aanraakt</span> één keer, via <code>Database::probeDsn()</code>, vóórdat het bestand geschreven wordt. Lukt dat niet, dan gaat de wijziging niet door:</p>
    <pre><code>Verbinding data kan niet worden geopend: bestand bestaat niet: D:\wwwroot\site\data\db\pdodomain.mdb</code></pre>
    <p>Ontbreekt het databasebestand, dan noemt de melding dat pad — de Access-driver zelf zegt dat namelijk vrijwel nooit. Alleen gewijzigde connecties worden getest: een site waarvan de afgedankte <code>rep</code>-database al jaren niet te openen is, moet <code>data</code> nog steeds kunnen bijwerken. Een entry met <code>"deprecated": true</code> of een lege <code>connectionString</code> wordt niet getest — niet-geconfigureerd is een geldige toestand, geen fout.</p>
    <p>Welk schema bij welke config hoort, beantwoordt <code>ConfigLoader::schemaPath()</code> — één resolver, die de renames volgt (<code>app</code> → <code>cma_branding.schema.json</code>) én weet dat <code>menu</code> zijn eigen <code>menu.schema.json</code> hield. Dat is ook wat <code>api/config_api.php?action=schema</code> teruggeeft, zodat een editor en de save-check nooit een ander schema kunnen pakken. Een config zonder schema (<code>cma_tools.json</code>) wordt zonder controle opgeslagen.</p>
    <p>Omdat de schema's nu meebeslissen over wat opgeslagen kan worden, moeten ze de werkelijkheid beschrijven en geen ideaalbeeld. Twee testen bewaken dat: <code>JsonSchemaTest</code> valideert elke meegeleverde config en elke meegeleverde formulierdefinitie tegen zijn eigen schema.</p>

    <h2>Runtime DB-connecties (single source of truth)</h2>
    <p><code>Bootstrap::initDatabaseConnections()</code> bouwt de logische connecties <code>data</code>, <code>rep</code> en <code>users</code> rechtstreeks uit <code>databases.json</code> — er worden géén <code>conn_data</code>/<code>conn_rep</code>/<code>conn_users</code> meer uit <code>app.php</code> of <code>global.asa.php</code> gelezen. Noem de entries <code>data</code>, <code>rep</code> en <code>users</code>; de legacy-namen <code>Database</code>, <code>Repository</code> en <code>CMAUsers</code> worden nog herkend zodat bestaande sites blijven werken.</p>
    <p>In de <code>connectionString</code> kun je twee placeholders gebruiken:</p>
    <ul>
        <li><code>[db/bestand.mdb]</code> → absoluut pad onder de site-root (bv. een Access-bestand). Een kale <code>[path]</code> is de site-root zelf.</li>
        <li><code>[env:NAAM]</code> → waarde uit de omgeving (<code>.env</code>) — zo blijven wachtwoorden buiten het bestand terwijl de <span class="cma-tool__em">definitie</span> in databases.json staat.</li>
    </ul>
    <p>OLEDB-strings voor Access worden automatisch naar een ODBC-DSN omgezet; een kant-en-klare PDO-DSN (<code>sqlite:</code>/<code>odbc:</code>/<code>mysql:</code>/<code>sqlsrv:</code>) wordt ongewijzigd gebruikt.</p>
    <?php cma_doc_render_check_table('Controle op deze site', cma_doc_run_checks(['cma_doc_check_db_config_source'])); ?>

    <h3>Welke database staat voorgeselecteerd</h3>
    <h3>Rapportontwerper: hoe de SQL ontstaat</h3>
    <p><code>Cma\QueryBuilder</code> bouwt de SQL uit de definitie. Wat hij niet kan omzetten in geldige SQL, meldt hij in <code>getErrors()</code> in plaats van SQL door te geven die de database weigert: een tabel die in velden, voorwaarden of sortering voorkomt maar geen relatie met de andere tabellen heeft, een tabel die twee keer in de FROM staat, een getal of datum die er niet uitziet als getal of datum (de voorwaarde vervalt). Haakjes bij een voorwaarde mogen alleen <code>(</code> en <code>)</code> zijn. "Is leeg" op een getal-, datum- of ja/nee-veld controleert alleen op NULL. De periodes vandaag, deze week en deze maand lopen tot het begin van de volgende dag, week of maand. Nog niet ondersteund: aggregaties bij groeperen, tabelaliassen (zelfkoppeling), geneste voorwaardegroepen, HAVING en berekende velden. <h3>SQL-processor (<code>Cma\SqlProcessor</code>)</h3>
    <p>Een object dat SQL in onderdelen knipt en er per dialect weer SQL van maakt. Onderdelen: <code>SqlTokenizer</code> (tokens: woorden, [namen], 'tekst', getallen, #datums#, parameters; tekst en namen zijn nooit trefwoorden), <code>SqlSelectParser</code> (recursive descent, levert een <code>SqlSelect</code>), het model (<code>SqlSelect</code>, <code>SqlColumn</code>, <code>SqlTable</code>, <code>SqlJoin</code>, <code>SqlExpr</code> voor elke uitdrukking: kolom, tekst, getal, datum, functie, AND/OR, BETWEEN, IN, CASE, subquery) en <code>SqlRenderer</code> met een <code>SqlDialect</code>: <code>access</code> (<code>[namen]</code>, <code>TOP n</code>, <code>#m/d/Y#</code>, geneste haakjes bij joins, <code>IIf</code>, <code>&amp;</code>), <code>sqlserver</code>, <code>sqlite</code> en <code>postgres</code> (<code>"namen"</code>, <code>LIMIT</code>, <code>CASE</code>, <code>||</code>). Wat een dialect niet kent wordt in de dichtstbijzijnde geldige vorm geschreven en gemeld (<code>renderWithWarnings()</code>): een FULL JOIN in Access wordt LEFT JOIN, een <code>LIMIT</code> in Access wordt <code>TOP</code>. <span class="cma-tool__strong">Een <code>OFFSET</code> kent Access niet en kan in een SQL-tekst niet</span>: <code>SQL::processSQL()</code> stopt er hard op (<code>SqlParseException</code> met reden <code>unsupported_offset</code>, en <code>App\Library\UnsupportedSqlError</code>, een <code>\Error</code> die geen <code>catch (\Exception)</code> opvangt), geen benadering met verkeerde rijen. De <code>Database</code>-klasse lost het overal op met <code>SQL::splitAccessOffset()</code>: de query vraagt <code>TOP offset+limit</code> en de eerste rijen worden weggelaten, zodat de aanroeper precies <code>LIMIT n OFFSET m</code> krijgt. Dat geldt voor <code>openRS()</code> (de <code>RecordSet</code> krijgt een offset: record offset+1 is het eerste record, <code>MoveFirst()</code> springt daarheen en de telling klopt) en voor <code>query()</code>, <code>fetchAll()</code>, <code>fetchOne()</code>, <code>getFieldValue()</code>, <code>getIds()</code> en <code>Cache::retrieve()</code> (<code>Database::splitOffset()</code> en <code>Database::skipRows()</code>). Alleen wie zelf <code>SQL::processSQL()</code> aanroept en dan uitvoert, moet <code>splitOffset()</code> zelf toepassen, anders volgt de harde stop. Een <code>UNION</code> of <code>TOP n PERCENT</code> met <code>OFFSET</code> kan niet en stopt ook hard; pagineer dan met een sleutel (<code>WHERE id &gt; …</code>). <code>TOP</code> en <code>LIMIT</code> in één query gaan nooit verloren: de kleinste telt, in elk dialect (Access en SQL Server <code>TOP n</code>, SQLite en PostgreSQL <code>LIMIT n</code>); SQL Server krijgt nooit <code>TOP</code> naast <code>OFFSET … FETCH</code>.
    <pre><code>$select = SqlProcessor::parse($sql);                       // knippen (gooit SqlParseException)
$select->top = 10;                                       // bekijken en wijzigen
$sql = SqlProcessor::render($select, 'sqlite');          // samenstellen per dialect
$sql = SqlProcessor::translate($accessSql, 'postgres');  // parseren en schrijven in één keer
$ontwerp = SqlProcessor::toDesigner($select);            // structuur voor de rapportontwerper (of null)</code></pre>
    <p>Je hoeft geen SQL-tekst te parsen om een statement te maken: het object is ook los te bouwen en aan te passen. Elke methode geeft het object terug (ketenen), <code>copy()</code> maakt een diepe kopie en schrijven per dialect laat het object ongemoeid.</p>
    <pre><code>use Cma\Sql\SqlSelect; use Cma\Sql\SqlExpr;

$s = SqlSelect::from('tblKlant')
    -&gt;column('tblKlant.Naam')-&gt;column('tblOrder.Totaal', 'Bedrag')
    -&gt;joinTable('LEFT', 'tblOrder', 'tblKlant.ID', 'tblOrder.fkKlant')
    -&gt;where(SqlExpr::all(SqlExpr::like('tblKlant.Naam', '%a%'), SqlExpr::between('tblOrder.Totaal', 10, 90)))
    -&gt;orderByColumn('tblOrder.Totaal', 'DESC')-&gt;top(10);

$s-&gt;andWhere(SqlExpr::eq('tblKlant.Plaats', 'Utrecht'));   // een OR die er al staat krijgt haakjes
$s-&gt;removeColumn('Bedrag'); $s-&gt;removeJoin('tblOrder');   // op alias of kolomnaam, op tabel
$s-&gt;from-&gt;alias = 'k';                                   // alles is een gewone eigenschap
$sql = SqlProcessor::render($s, 'sqlserver');</code></pre>
    <p>Hulpfuncties voor uitdrukkingen: <code>SqlExpr::col('tabel.kolom')</code>, <code>value($phpWaarde)</code> (getal, tekst, bool, null, <code>DateTime</code> als datum), <code>compare</code>, <code>eq</code>, <code>like</code>, <code>between</code>, <code>in</code>, <code>isNull</code>, <code>all(...)</code> (AND, slaat <code>null</code> over), <code>any(...)</code> (OR), <code>func</code>, <code>bracketed()</code>, <code>walk()</code> en <code>tableRefs()</code>. <code>SqlExpr::raw($sql)</code> schrijft SQL-tekst ongewijzigd, met <code>[namen]</code> herquote naar het dialect. Op termijn vervangt dit object de tekstbouw in <code>QueryBuilder</code>.</p>
        <p><span class="cma-tool__strong">Vervanging van de oude regels.</span> <code>SQL::processSQL()</code> laat een <code>SELECT</code> voor een andere database dan Access altijd eerst door de processor lezen en schrijven. Voor <span class="cma-tool__strong">Access via ODBC</span> (de driver van de site) geldt hetzelfde voor <code>SELECT</code>, <code>UPDATE</code> en <code>DELETE</code>, met de ODBC-eigenaardigheden als regels van de renderer (<code>new SqlRenderer('access', true)</code> of <code>SqlProcessor::render($m, 'access', true)</code>): één regel tekst, <code>IIF</code> in hoofdletters, <code>= True</code> als <code>= -1</code>, <code>guid = '...'</code> als <code>LIKE</code> (een Replication-ID-kolom vindt de driver niet met <code>=</code>), een kolom met een alias van dezelfde naam zonder die alias (de driver ziet een kringverwijzing), datums als <code>#jjjj-mm-dd#</code>, <code>DELETE *</code>, en de SQL Server-namen (<code>concat</code>, <code>getdate</code>, <code>lower</code>, <code>upper</code>, <code>substring</code>, <code>dbo.instr</code>, <code>dateadd(day, ...)</code>) als Access-functies. Een datum met streepjes (<code>#01-02-2030#</code>) leest de processor zoals Access: maand eerst, en alleen dag eerst als het eerste getal boven 12 ligt. Wat de processor niet leest (INSERT, een constructie van een leverancier) gaat door de regels in <code>App\Library\SqlTranslator</code> (de oude regels, verhuisd uit <code>SQL.php</code>, ook voor DDL en functiefragmenten). Het grote verschil met die regels: tekst tussen quotes blijft heel (<code>'x = true'</code>, <code>'upper('</code> en <code>'Jansen &amp; Zn'</code> werden door de vervangregels aangepast). Elke regel heeft een geval in <code>SqlTranslatorRulesTest</code> (uitkomst van vóór de verhuizing, <code>tests/fixtures/sql_rules.json</code>, gemaakt met <code>tests/legacy/SqlLegacyOracle.php</code>) en in <code>SqlProcessorOdbcTest</code>; op echte Access zijn 485 queries (de echte van de site en 33 per regel) met de oude regels en de processor uitgevoerd: 475 geven dezelfde rijen (32.573 rijen), bij de andere 10 faalt beide kanten. Een <code>UPDATE</code> met gewone waarden krijgt altijd de controle <code>AND (kolom &lt;&gt; nieuw OR kolom IS NULL)</code>; het aantal getroffen rijen is daarmee het aantal rijen dat echt veranderde. Er is geen instelling meer voor.</p>
        <p>Gebruik in het platform: <code>SqlParser::parse()</code> (SQL naar de rapportontwerper) loopt erdoorheen en geeft nu ook de voorwaarden (WHERE) terug, met haakjes en AND/OR; <code>QueryBuilder</code> schrijft voor een niet-Access-verbinding de SQL in het dialect van die verbinding. De ontwerper-koppeling is <span class="cma-page__em">zonder verlies of niet</span>: tabelaliassen worden de echte tabelnaam (een zelfkoppeling kan niet), <code>IN (1,2)</code> wordt <code>= 1 OR = 2</code>, <code>(x IS NULL OR x = '')</code> wordt "is leeg" op tekst. Wat het ontwerp niet kan tonen (afgeleide tabel, komma- of CROSS JOIN, HAVING, functie of subquery in de WHERE, kolom vergeleken met kolom, een datum met tijd) geeft <code>null</code> en blijft SQL-modus. De processor leest ook wat Access zelf schrijft: joins met een tabelgroep aan de rechterkant (<code>a LEFT JOIN (b INNER JOIN c ON ..) ON ..</code>), <code>EXISTS</code> / <code>NOT EXISTS</code> en <code>UNION [ALL]</code> (die blijven in het ontwerp SQL-modus). In Access schrijft hij bij elke join een haakjespaar om alles ervoor, dus <code>((a JOIN b ON ..) JOIN c ON ..)</code>; de andere dialecten schrijven de joins achter elkaar. De Access-functies die elke Access-toepassing gebruikt worden per dialect vertaald: <code>IIf</code>, <code>Now()</code>, <code>Date()</code>, <code>Year/Month/Day</code>, <code>Nz</code> / <code>COALESCE</code>, <code>UCase</code> / <code>UPPER</code>, <code>LCase</code> / <code>LOWER</code>, <code>Left</code> / <code>Right</code>, <code>Len</code>, <code>Mid</code> en <code>Chr</code>; functies zonder vaste vertaling (<code>Format</code>, <code>DateAdd</code>, <code>DateDiff</code>) blijven staan. SQLite kent RIGHT en FULL JOIN pas vanaf versie 3.39. <span class="cma-page__strong">UPDATE en DELETE:</span> <code>SqlProcessor::parseStatement()</code> leest ook <code>UPDATE ... SET ... WHERE</code> (met een join in Access) en <code>DELETE [*] FROM ... WHERE</code>, en schrijft ze per dialect; <code>SqlUpdate::table('t')-&gt;set('a', 1)-&gt;where(...)</code> bouwt ze zonder tekst. <span class="cma-page__strong">Lege waarden worden geweigerd:</span> <code>WHERE id = </code> (een lege PHP-variabele die in de SQL is geplakt), <code>SET a = WHERE</code>, <code>IN ()</code>, <code>LIKE </code> en <code>BETWEEN 1 AND </code> geven de fout <code>empty_operand</code> of <code>empty_in_list</code> met de kolomnaam en de positie, en een niet-ingevulde <code>$variabele</code> wordt als zodanig genoemd. Een uitdrukkelijke lege tekst (<code>= ''</code>), <code>NULL</code> en <code>0</code> zijn wel waarden. <code>SqlProcessor::validate($sql, $dialect, $pdo, $vanDialect)</code> controleert zonder uit te voeren: syntaxis met positie, onbekende tabel of alias, dezelfde tabel twee keer, aggregaat in WHERE, GROUP BY, UNION-kolommen, en bij UPDATE/DELETE: geen WHERE, een WHERE die altijd waar is, <code>= NULL</code> en een dubbele SET; met een PDO-verbinding wordt de uitgeschreven SQL ook voorbereid (SQLite 3.45 kan crashen op diep geneste tabelgroepen, gebruik dat daar niet). <span class="cma-page__strong">UPDATE alleen als de waarde verandert:</span> <code>SQL::processSQL()</code> geeft <code>UPDATE t SET a = 1 WHERE id = 5</code> altijd de controle <code>AND (a &lt;&gt; 1 OR a IS NULL)</code>; de NULL-tak is nodig omdat <code>a &lt;&gt; 1</code> voor een lege kolom onbekend is. Tekst vergelijkt Access altijd met <code>StrComp(a, '...', 0)</code>: hoofdlettergevoelig, en een tekstwaarde op een getal- of datumkolom (<code>SET id = '91'</code>, wat Access in de SET zelf omzet) geeft zo geen typefout -3030 in de WHERE. Een waarde die geen gewone waarde is (<code>a = a + 1</code>, een kolom, een parameter) laat de opdracht ongemoeid. Het aantal bijgewerkte rijen is dan het aantal dat veranderde; <code>Database::execute()</code> telt een opslag zonder wijziging toch als gelukt (<code>SQL::unchangedUpdateCountSql()</code>). Op SQLite scheelde het 22% bij 90% al goede rijen; op Access is het niet gemeten. Een <code>IN</code>-lijst herschrijven naar <code>OR</code> bleek op Access niets te winnen (1 tot 5 waarden gelijk) en is daarom niet ingebouwd. Niet ondersteund door de processor zelf: WITH, INTERSECT, EXCEPT en SELECT ... INTO. De processor hergebruikt de vertaalregels van <code>SQL::processSQL()</code> (<code>SQL::translateFragment()</code>) voor <code>DateAdd</code>, <code>DateDiff</code>, <code>Format</code>, <code>InStr</code>, de datumdelen en de conversiefuncties, en neemt de rest over: PostgreSQL-namen in kleine letters, <code>LIKE</code> wordt <code>ILIKE</code>, <code>= -1</code> wordt <code>= 1</code> (SQL Server, SQLite) of <code>= TRUE</code> (PostgreSQL), <code>Now()</code> en <code>Date()</code> met <code>localtime</code> in SQLite, en een SQL Server-datum als <code>CAST('..' AS DATETIME)</code>. SQLite krijgt <code>[namen]</code> in plaats van <code>"namen"</code>: SQLite leest een <code>"naam"</code> die niet bestaat stilletjes als tekst, een <code>[naam]</code> niet. <span class="cma-page__strong">Aanzetten voor de dialectvertaling:</span> <code>SQL_PROCESSOR=processor</code> in <code>.env</code> (standaard <code>legacy</code>): een SELECT voor SQL Server, SQLite of PostgreSQL gaat dan door de processor, met terugval op de oude regels als hij de query niet leest; Access en alles wat geen SELECT is verandert niet. <code>SqlProcessorLegacyParityTest</code> draait 36 queries op een SQLite-database met de oude regels en met de processor en eist dezelfde rijen. Op een echte Access-database gaven 452 queries uit de SQL-log (<code>sql_queries.log</code>) bij de herschreven Access-SQL dezelfde rijen en inhoud als het origineel. Tegen de echte SQL-logs van een draaiende site (<code>.logs/sql_queries.log</code>) leest de processor alle volledige SELECT's; <code>SqlProcessorRealWorldTest</code> draait dat als er een log is (<code>CMA_SQL_LOG_DIR</code>). Dubbele aanhalingstekens zijn tekst in Access en SQL Server en namen in SQLite en PostgreSQL (<code>parse($sql, 'sqlite')</code>).</p>
    Een <code>FULL JOIN</code> kent Access niet: de builder maakt er een <code>LEFT JOIN</code> van en meldt dat. Rapporten worden atomair opgeslagen (tijdelijk bestand en rename) en het rapport-ID in de bestandsnaam bevat alleen letters, cijfers, <code>-</code> en <code>_</code>. De controle "alleen één SELECT" zit in <code>QueryBuilder::toSql()</code>, zodat preview, tellen en export haar allemaal hebben; een rapportdefinitie met <code>"mode":"sql"</code> kon voorheen via preview of export elke opdracht laten draaien. De parser leest SQL zoals Access hem schrijft (geneste haakjes zonder blokhaken, met de basistabel erbij); een komma-join of een afgeleide tabel (<code>FROM (SELECT …)</code>) kan het ontwerp niet tonen en blijft SQL-modus. In de SQL-modus mag alleen één <code>SELECT</code> draaien (geen <code>INTO</code>, geen wijzigende opdrachten, geen tweede query na een puntkomma) en komt <code>TOP</code> na <code>DISTINCT</code>. Voorwaarden (WHERE) worden bij het terugschakelen van SQL naar het ontwerp nog niet teruggelezen; tabellen, koppelingen, velden, sortering, groepering, DISTINCT en TOP wel. De tests (<code>ReportSqlGenerationTest</code>) laten elke definitie op een SQLite-database draaien en controleren de rijen.</p>
    <p>Zet <code>"default": true</code> op één entry in <code>data/databases.json</code> en elke databasekeuzelijst in de CMA — SQL uitvoeren, Databasestructuur, de rapportontwerper — start daarop. Let op dat de keuzelijsten via <code>Cma\ConfigLoader</code> lopen en dus <span class="cma-tool__em">alleen</span> <code>data/databases.json</code> lezen.</p>
    <pre><code>{ "id": 6, "name": "data", "type": "access", "default": true,
  "connectionString": "Provider=Microsoft.Jet.OLEDB.4.0;Data Source=[data/db/pdodomain.mdb]" }</code></pre>
    <p>Zonder die vlag raadt <code>CmaRepository::getDefaultDatabaseId()</code>: eerst een entry met de naam <code>data</code>, anders een connectionString die <code>main.mdb</code>, <code>webdata.mdb</code>, <code>pdodomain.mdb</code> of <code>pdodomein.mdb</code> bevat, anders gewoon de eerste entry. Heet de hoofddatabase van de site anders, dan valt de keuzelijst dus op de verkeerde database open.</p>
    <p>Er mag <span class="cma-tool__strong">maximaal één</span> entry de vlag hebben, en dat staat in het schema — met <code>contains</code> + <code>maxContains: 1</code>, de enige manier om een regel over de hele array uit te drukken. Een tweede <code>"default": true</code> wordt bij opslaan geweigerd met <code>databases: mag maximaal 1 item(s) hebben (één entry met "default": true), heeft 2</code>. Zet je ze met de hand in het bestand, dan wint de eerste in bestandsvolgorde — validatie loopt bij schrijven, niet bij lezen. Omdat <code>maxContains</code> een keyword uit draft 2019-09 is, verwijst <code>databases.schema.json</code> naar dat meta-schema; een editor die alleen draft-07 kent negeert de regel en laat de rest gewoon werken.</p>
    <p>De vlag stuurt alleen de <span class="cma-tool__em">voorselectie</span> in schermen. Welke database de code als <code>data</code>, <code>rep</code> of <code>users</code> opent, blijft de <code>name</code> van de entry bepalen.</p>
    <div class="docs-callout docs-callout--warn">
        <span class="cma-tool__strong">Waarom dit belangrijk is:</span> een <code>global.asa.php</code> die de connecties forkt op <code>omgeving</code> kiest bij een verkeerd gedetecteerde productie-box stilletjes een lege lokale SQLite users-DB → <code>no such table: tblUsers</code> en niemand kan meer inloggen. Eén bron (databases.json) maakt die drift onmogelijk.
    </div>

    <h2>ConfigLoader &amp; aliassen</h2>
    <p><code>Cma\ConfigLoader</code> lost configbestanden standaard op naar de <code>/data/</code>-map. Drie namen zijn gealiast naar een vaste, systeem-eigen locatie (niet <code>data/</code>):</p>
    <pre><code>'data-sources'  &rarr; /assets/datastores/data-sources.json
'control-types' &rarr; /cma/control-types.json
'migrations'    &rarr; /cma/config/migrations.json</code></pre>

    <div class="docs-callout docs-callout--warn">
        <span class="cma-tool__strong">Elke store in data-sources.json moet een gevulde <code>query</code> hebben.</span> De XML-snippets (front-end markers <code>[[Gegevensbron:store{param}]]</code>) draaien via <code>HandleXMLSnippets</code> → <code>XMLStore_XMLRetrieve</code>: is <code>query</code> leeg, dan wordt er geen XML gebouwd en rendert de snippet <span class="cma-tool__em">stil naar niets</span> — de pagina blijft leeg zonder foutmelding. De queries komen uit de legacy-tabel <code>tblXMLStore.Query</code> (repository-DB) en worden geëxporteerd door de migratie <code>3.1.0_export_datastores.php</code>. Controleer bij lege opleiding-/deelnemer-/contactpagina's eerst of de stores een <code>query</code> hebben.
    </div>
    <p>Rendert een site een store zelf (bijvoorbeeld met een Twig-sjabloon), dan roept hij <code>XMLStore_XMLRetrieve($store, $param, $datum, true)</code> aan: dat vult alleen <code>$strXMLSQL</code> en <code>$dictParams</code> en bouwt geen XML. Zonder die vlag bouwt hij de XML: dat voert de query een extra keer uit en zet bij elk bestandsveld van de hoofdtabel van de store de map voor de waarde, uit <code>data/bestandsmappen.xml</code>. Een sjabloon schrijft die map zelf.</p>
    <p><span class="cma-tool__strong">Bestandsmappen.</span> De map van een bestandsveld (bestand, afbeelding, miniatuur) staat per tabel en veld in <code>data/bestandsmappen.xml</code> van de site (<code>&lt;bestandsmappen&gt;&lt;tabel naam="…"&gt;&lt;veld naam="…" map="downloads/…/"/&gt;</code>), gelezen door <code>App\Library\BestandsMappen</code>: één keer per request en in APCu, met de wijzigingstijd van het bestand in de sleutel (een release leest het nieuwe bestand; de recycle van de deploy leegt APCu). Zonder bestand zijn er geen mappen; een kapot bestand geeft een fout. De oude repository (<code>tblControls.ImgPath</code> via <code>tblSqlStatements</code>) wordt hiervoor niet meer gelezen; <code>BestandsMappen::uitRepository($pdo)</code> bouwt het bestand er één keer uit op. Heeft een CMA-formulier een bestandsveld, dan hoort zijn <code>path</code> dezelfde map te zijn. Test: <code>BestandsMappenTest</code>.</p>

    <h2>Bescherming door de Installer</h2>
    <p><code>src/Installer.php</code> synct alleen <code>cma/</code>, <code>library/</code> en <code>module/</code> — nooit <code>data/</code>. De lijst <code>PROTECTED_PATHS</code> bevat <code>data/app.json</code>, <code>data/databases.json</code>, <code>data/menu.json</code> en <code>data/reports.json</code> als belt-and-braces: de check is feitelijk nooit triggerbaar (de Installer raakt <code>data/</code> toch niet aan) maar maakt expliciet welke paden per ontwerp project-bezit zijn.</p>

    <div class="docs-callout docs-callout--warn">
        <span class="cma-tool__strong">Niet hetzelfde als JSON-formulieren:</span> formulier-<span class="cma-tool__em">definities</span> staan in <code>cma/assets/forms/definitions/</code> (intern) en <code>assets/forms/</code> (app-specifiek) en worden door <code>JsonFormLoader</code> geladen — dat is een aparte pijplijn. Zie <a href="documentation.php?topic=json_forms">JSON-gedreven formulieren</a>.
    </div>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=json_forms">JSON-gedreven formulieren</a>, <a href="documentation.php?topic=environment">Omgeving &amp; .env</a>, <a href="documentation.php?topic=installation">Installatie</a>.
    </div>
    <?php
}

function render_doc_deployment(): void
{
    $deployLogHref = 'logreader.php?log=deploy';
    $logFile       = dirname(__DIR__, 2) . '/.logs/deploy/deploy.log';
    ?>
    <h1>Deployment</h1>
    <p class="docs-meta">Hoe code op een consumer-site terechtkomt en welke instellingen daarvoor nodig zijn.</p>

    <?php
    cma_doc_render_check_table('Deployment — live check op deze site', cma_doc_run_checks([
        'cma_doc_check_deploy_secret',
        'cma_doc_check_bootstrap_maintenance_gate',
        'cma_doc_check_deploy_migrations',
        'cma_doc_check_logs_dir',
        'cma_doc_check_deploy_log',
        'cma_doc_check_assets_minified',
        'cma_doc_check_static_compression',
    ]));
    ?>

    <h2>Overzicht</h2>
    <p>Deploys verlopen via één GitHub push-webhook: <code>/deploy.php</code> in de site-root. Dit is het <span class="cma-tool__strong">enige</span> endpoint — de oude framework-webhook (<code>cma/tools/deploy_webhook.php</code>) en de standalone (<code>cma/tools/deploy_webhook_standalone.php</code>) zijn vervallen; hun volledige feature-set zit nu hier.</p>
    <p>Waarom een root-bestand: <code>/deploy.php</code> is git-tracked, staat in de site-root en hangt van NIETS in <code>vendor/</code>, <code>/cma/</code> of URL Rewrite af. Een kapotte <code>composer install</code> (die alles onder <code>/cma/</code> 404't) legt 'm dus niet plat — de volgende push landt en repareert. De Installer overschrijft 'm bij elke <code>composer update</code> (bron: <code>templates/deploy.php.template</code>); commit 'm in je consumer-repo zodat een kale <code>git pull</code> 'm in leven houdt.</p>
    <p>De stappen:</p>
    <ol>
        <li><span class="cma-tool__strong">Verificatie</span> — HMAC-SHA256 signature (<code>X-Hub-Signature-256</code>) getoetst tegen <code>DEPLOY_SECRET</code>; alleen POST; alleen de geconfigureerde <code>DEPLOY_BRANCH</code>.</li>
        <li><span class="cma-tool__strong">Vroege response</span> — 202 Accepted en de verbinding losgekoppeld (<code>fastcgi_finish_request</code>); de rest draait async.</li>
        <li><span class="cma-tool__strong">Los proces</span> — (Windows) de webhook start de deploy als <code>php deploy.php --uitvoeren=&lt;aanvraagbestand&gt;</code>, via WMI en dus buiten de worker van IIS. De deploy herstart zelf de app-pool; in een webverzoek zou die herstart (<code>shutdownTimeLimit</code>) of de <code>requestTimeout</code> van FastCGI hem afbreken zodra hij langer duurt dan anderhalve minuut. Het aanvraagbestand geeft de omgevingsvariabelen van de webserver mee (<code>APPDATA</code>, <code>PATH</code> …), want zonder <code>APPDATA</code> of <code>COMPOSER_HOME</code> weigert composer. Het proces pakt dat bestand in de logmap; gebeurt dat niet binnen 15 seconden, dan draait de deploy alsnog in het verzoek, met een <code>WARN</code> en de reden in het log. Het log zegt per run <code>runs as a separate process</code> of <code>runs in the web request</code>. OPcache ververst de webserver zelf, op een ondertekend verzoek van het proces aan <code>/deploy.php</code>.</li>
        <li><span class="cma-tool__strong">Onderhoudsscherm aan</span> — vóór de muterende stappen zet de deploy een <code>maintenance.flag</code> in de site-root. <code>_bootstrap.php</code> (auto-prepend, draait vóór de Composer-autoloader) serveert dan voor élke bezoeker een schone <code>503</code> "even onderhoud" (die pagina ververst zichzelf elke minuut, zodat een bezoeker na afloop vanzelf de site ziet) i.p.v. de fatale fouten die je krijgt terwijl <code>vendor/</code> en de platform-tree half verwisseld zijn. <code>deploy.php</code> / <code>deploy_status.php</code> blijven bereikbaar. De vlag wordt aan het eind via een shutdown-hook weer weggehaald (dus ook bij een crash/abort), en <code>_bootstrap.php</code> negeert een vlag ouder dan 20 min als laatste vangnet tegen een vastgelopen deploy. De pagina zelf komt uit het platform: <code>cma/maintenance_page.inc</code>, een dependency-vrij scriptje (géén autoload — de platform-tree wisselt immers om). De site-eigen pagina (<code>maintenance.php</code> in de site-root, of <code>src/pages/maintenance.php</code>) is een include van dat bestand, met een ingebouwde terugval voor het moment dat <code>cma/</code> er nog niet staat. Branding leest hij — op volgorde — uit <code>data/maintenance.json</code> (een apart, alleen-branding bestand; veilig voor sites zónder <code>data/app.json</code>, want <code>ConfigLoader</code> vervangt i.p.v. merget), dan <code>data/app.json</code> → <code>maintenance</code>, dan de <code>company</code>-blok van <code>data/cma_branding.json</code> of de legacy <code>data/app.json</code>. Velden: <code>{ logo, name, message, whatsapp, email, accent }</code>. Een logo uit <code>maintenance</code> staat op de lichte kaart (zo is het getekend); valt hij terug op <code>company.logo</code>, dan komt die op een balk in <code>backgroundColor</code> — precies zoals de CMA-header, want een wit logo is op een lichte achtergrond onzichtbaar. Ship je <code>assets/images/maintenance.svg</code>, dan staat die illustratie boven de tekst. Het logo wordt per URL geladen; IIS serveert statische bestanden buiten de auto-prepend om, dus dat werkt terwijl de app plat ligt. Ontbreekt <code>maintenance.php</code>, dan valt <code>_bootstrap.php</code> terug op een ingebouwde standaardpagina. <span class="cma-tool__strong">Handmatig aan/uit</span>: <a href="tools.php?tool=maintenance" target="_top">Alle beheertools → Onderhoudsscherm</a> zet de vlag zelf met een <code>"manual"</code>-markering (verdwijnt niet na 20 min én blijft staan als er ondertussen een deploy draait — die raakt alleen z'n eigen vlag aan) en een optioneel bericht op maat (in de vlag-JSON, overschrijft de config-tekst). De gate laat <code>/cma/</code> alleen bij een <span class="cma-tool__strong">handmatige</span> vlag door — daar staat de uitknop, dus daar kun je jezelf nooit buitensluiten. Achter een deploy-vlag toont óók de beheerkant het onderhoudsscherm: tijdens de update wordt <code>cma/</code> zelf verwisseld en is de beheerkant precies zo stuk als de voorkant. Wie de CMA al open had, ziet bij de volgende pagina in het content-gebied een wachtscherm (<code>cmaToonOnderhoud()</code> in <code>cma/assets/js/main.js</code>) in plaats van een foutmelding: bij een <code>503</code> met <code>Retry-After</code> "De website wordt bijgewerkt", bij <code>502</code>/<code>504</code> (IIS terwijl de app-pool herstart) "De server is even niet bereikbaar". Het vraagt elke 10 seconden <code>/cma/blank.php</code> op en laadt de gevraagde pagina zodra de server weer gewoon antwoordt; een opslaan dat in dat venster viel, wordt niet opnieuw gepost (de pagina gaat opnieuw open). Zo'n antwoord komt niet in het foutenpaneel. De deploy heeft daar geen last van — de migratieloper is CLI (en CLI slaat de gate over), en <code>deploy.php</code>/<code>deploy_status.php</code> hebben hun eigen uitzondering. Uitschakelen tijdens deploy: <code>DEPLOY_NO_MAINTENANCE=1</code>.</li>
        <li><span class="cma-tool__strong">Pre-pull recycle</span> — (Windows) touch op het recycle-bestand zodat de app-pool z'n file-locks op <code>vendor/</code> / bootstrap loslaat vóór git/composer draaien. Skip met <code>DEPLOY_NO_PRE_PULL_TOUCH=1</code>.</li>
        <li><span class="cma-tool__strong">Reset + pipeline</span> — <code>git checkout -- .</code> (tenzij <code>DEPLOY_NO_RESET=1</code>) gevolgd door de <code>;</code>-gescheiden <code>DEPLOY_PIPELINE</code> (default: <code>git pull --ff-only origin {branch}</code>; <code>{branch}</code> wordt ingevuld).</li>
        <li><span class="cma-tool__strong">Composer update</span> — <code>composer update &lt;DEPLOY_COMPOSER_UPDATE&gt; --no-dev --optimize-autoloader</code> zodat het platform-package mee-loopt. Composer-binary wordt over meerdere bekende paden geprobeerd (app-pool-identity heeft het zelden op PATH). Als <code>DEPLOY_COMPOSER_CLEAR_CACHE=1</code> staat (of de deploy-URL <code>?forcerefresh=Y</code> bevat) draait er eerst een <code>composer clear-cache</code>, zodat een net-gepushte platform-tag niet wordt gemist door een stale VCS-clone-cache. Andersom: een deploy die alleen consumer-/front-end-bestanden raakt (geen platform-update nodig) kan de héle composer-stap overslaan met <code>?nocomposer=Y</code> op de deploy-URL — git pull, test-gate, asset-build en recycle draaien gewoon door, dus zo'n deploy is in seconden klaar i.p.v. wachten op <code>composer update</code>. <span class="cma-tool__strong">De draaiende platformversie staat altijd in het log</span> — vóór de stap (<code>platform vooraf:</code>), erna (<code>platform na:</code>, met <code>(ONGEWIJZIGD)</code> als er niets bewoog) én in de footer van elke run. Dat staat er ook als de composer-stap wordt overgeslagen, zodat "welk platform draait hier" een kwestie van kijken is — van buitenaf via <code>deploy_status.php</code>, zonder servertoegang. Na afloop vergelijkt <code>DeployHealth::platformVersionCheck()</code> de commit uit <code>composer.lock</code> met die in <code>vendor/composer/installed.json</code>; lopen ze uiteen, dan heeft de composer-stap niet gedaan wat de deploy aannam en volgt er een <code>LOOPT ACHTER</code>-regel plus een best-effort alert-mail. Let op wat die controle niet kan zien: staan lock én vendor allebei op een oude release, dan kloppen ze met elkaar en zwijgt hij — dáárvoor is die <code>platform:</code>-regel.</li>
        <li><span class="cma-tool__strong">Test-gate</span> — als <code>DEPLOY_RUN_TESTS</code> gezet is draait dat NA pull/composer en VÓÓR recycle. Non-zero exit → deploy <code>FAILED</code>, geen recycle, geen post-hook: productie blijft op de oude code.</li>
        <li><span class="cma-tool__strong">Migraties</span> — daarna draait <code>php cma/migrate.php</code> en past openstaande migraties toe (aan/uit met <code>DEPLOY_MIGRATE</code>, standaard aan; back-up vooraf met <code>DEPLOY_MIGRATE_BACKUP</code>, standaard aan). Ná composer, want de nieuwe migratiescripts moeten op schijf staan; vóór de recycle, zodat het schema klaar is als de pool de nieuwe code gaat serveren. Mislukt een migratie, dan faalt de deploy: geen recycle, dus productie blijft draaien op de code die bij de huidige database hoort. Een eigen proces (niet in <code>deploy.php</code> zelf) omdat dat een schone exitcode geeft én het net geïnstalleerde platform laadt — dit lopende verzoek draait nog op de oude code. Draait de app-pool-identity zonder <code>php</code> op PATH, dan zoekt de deployer hem naast de FastCGI-binary (<code>PHP_BINDIR</code>); vindt hij niets, dan faalt de deploy in plaats van de migraties stil over te slaan.</li>
        <li><span class="cma-tool__strong">Recycle</span> — touch op <code>DEPLOY_RECYCLE_TOUCH</code> (default <code>web.config</code>) om de IIS app-pool te recyclen.</li>
        <li><span class="cma-tool__strong">Health-check + post-hook</span> — best-effort <code>/cma/</code>-sync-check (<code>DeployHealth</code>) en het project-side <code>deploy_post.php</code> (cache-flushes, migraties) — alleen bij succes en alleen als <code>vendor/autoload.php</code> bestaat, zodat de hatch zelfstandig blijft.</li>
        <li><span class="cma-tool__strong">Logging + scream-loud</span> — alle output landt in <code>logs/deploy.log</code> (banner per run). Bij <code>FAILED</code> schreeuwt 'ie via álle dependency-vrije kanalen: <code>FAILED</code>-banner (zichtbaar via <code>deploy_status.php</code>), <code>error_log()</code>, een <code>logs/deploy.failed</code> marker-bestand, en — als <code>DEPLOY_ALERT_EMAIL</code> gezet is (ook instelbaar via Beheerstools → Systeeminstellingen) — een best-effort <code>mail()</code>. De marker wordt bij de eerstvolgende groene deploy gewist.</li>
    </ol>

    <h2>Deployment forceren</h2>
    <p>Zonder git push start je een deploy met <a href="tools.php?tool=deploy_force" target="_top">Alle beheertools → Standaard → Deployment forceren</a> (alleen developers). De tool leest <code>DEPLOY_SECRET</code> server-side uit het actieve env-bestand en stuurt dezelfde ondertekende push-payload als GitHub naar <code>/deploy.php</code> van de eigen site, voor de geconfigureerde <code>DEPLOY_BRANCH</code>. Alle stappen hierboven draaien dus ongewijzigd. Twee vinkjes zetten <code>?forcerefresh=Y</code> (Composer-cache eerst legen) en <code>?nocomposer=Y</code> (composer-stap overslaan) op die aanroep. De voortgang komt uit <code>/deploy_status.php</code>; onder de status staat de uitvoer van de laatste deployment als console (vanaf de streep boven de laatste <code>deploy started:</code> in <code>.logs/deploy/deploy.log</code>, geheimen weggelaten zoals in <code>deploy_status.php</code>; <code>Cma\Services\DeployLog</code>), die tijdens een lopende deploy elke 3 seconden bijwerkt. Is <code>DEPLOY_SECRET</code> niet ingesteld, dan meldt de tool dat en verwijst naar Deploy setup.</p>

    <h2>Handmatig onderhoudsscherm</h2>
    <p>Buiten een deploy zet je de site in onderhoud met de tool <span class="cma-tool__strong">Onderhoudsscherm</span> (<code>/cma/tools/onderhoud</code>, alleen beheerders). Die schrijft dezelfde <code>maintenance.flag</code> als de deploy, met <code>"manual": true</code>, het tijdstip en jouw bericht:</p>
    <ul>
        <li>Een <span class="cma-tool__strong">bericht</span> is verplicht; het staat op het onderhoudsscherm in plaats van de standaardtekst.</li>
        <li>Het vinkje <span class="cma-tool__strong">Toon 'Zie je deze melding langer dan 10 minuten?'</span> bepaalt de tekst boven het contactadres: met het vinkje die vraag (<code>"retry"</code> in de vlag, de standaard bij een deploy), zonder het vinkje "Vragen?". De regel "Probeer het over een paar minuten opnieuw" bestaat niet meer: "Deze pagina ververst vanzelf als de site weer online is" zegt hetzelfde.</li>
        <li>Een nieuwe regel in het bericht (of een letterlijke <code>&lt;br&gt;</code> in de standaardtekst) wordt op het scherm een regelafbreking; andere HTML wordt getoond als tekst. Onder het bericht staat "Deze pagina ververst vanzelf als de site weer online is.": de pagina ververst zichzelf elke 60 seconden, een knop "Vernieuwen" is er niet meer.</li>
        <li>Een handmatige vlag blijft staan tot je hem uitzet; een deploy-vlag verdwijnt na twintig minuten vanzelf.</li>
        <li><code>/cma/</code> blijft achter een handmatige vlag bereikbaar, zodat je het onderhoud ook weer kunt uitzetten. Achter een deploy-vlag niet: dan is <code>cma/</code> zelf half bijgewerkt.</li>
    </ul>

    <h2>Een verzoek tijdens een update</h2>
    <p>Een gewone pagina toont de onderhoudspagina zelf. Een ajax-aanroep, een <code>fetch</code> of een upload in een verborgen iframe krijgt
    hem terug zonder dat iemand het ziet, en de actie is dan niet uitgevoerd. Daarvoor is er een wachter in <code>library/assets/js/error-handler.js</code>,
    die op elke pagina laadt (front-end en CMA):</p>
    <ul>
        <li>Hij herkent het antwoord van de poort: <code>503</code> met <code>Retry-After</code>, bij <code>fetch</code>, bij <code>XMLHttpRequest</code>
        (dus ook jQuery en de uploader) en bij een verborgen iframe waarin de onderhoudspagina laadt (<code>&lt;meta name="onderhoud"&gt;</code>, niet in
        het voorbeeld van de tool). Een 503 zonder <code>Retry-After</code>, of een 502 of 504, is de server zelf en geen update.</li>
        <li>Dan staat er één melding: <span class="cma-page__em">De website wordt bijgewerkt. Wat je net deed, is niet verwerkt. Probeer het over een paar
        minuten opnieuw.</span> (<code>libToast</code> met <code>id: 'onderhoud'</code>; in een popup in het bovenste venster). Elke tien seconden vraagt hij
        <code>/cma/blank.php?onderhoudsvlag=1</code> op; die geeft <code>503</code> zolang de vlag er staat, ook bij een handmatige vlag waarbij de poort
        <code>/cma/</code> doorlaat. Antwoordt die gewoon, dan vervangt <span class="cma-page__em">De website is weer beschikbaar.</span> de melding.</li>
        <li>Er wordt niets opnieuw verstuurd: dan kon een actie dubbel gebeuren. Een verborgen iframe met de onderhoudspagina gaat daarom naar
        <code>about:blank</code>, anders ververst die pagina zichzelf en loopt een upload na de update verder zonder bestand. Verborgen is: van binnen
        hooguit 1 pixel breed of hoog (een rand telt niet mee), of <code>visibility: hidden</code>. Een zichtbaar frame (een popup) toont de onderhoudspagina
        zelf en krijgt geen melding.</li>
        <li>Een aanroep met een eigen wachtscherm geeft <code>fetch</code> de optie <code>onderhoudZelf: true</code> mee (<code>fetch</code> negeert die); zo
        doet <code>loadPage</code> in de CMA dat, met het wachtscherm in het inhoudsvak.</li>
    </ul>
    <p>Test: <code>cma/tests/js/onderhoud-wachtscherm.test.js</code> (de wachter en het wachtscherm) en <code>MaintenancePageBerichtTest</code>
    (de meta en <code>blank.php</code>).</p>

    <h2>Deploy-log bekijken</h2>
    <p>
        <a class="btn btn-primary" href="<?= htmlspecialchars($deployLogHref) ?>" target="_top">
            <span class="lnr lnr-list"></span> Open deploy-log in logreader
        </a>
    </p>
    <p class="docs-meta">
        Pad op de schijf: <code><?= htmlspecialchars($logFile) ?></code> (override via <code>DEPLOY_LOG_FILE</code>). Elke run heeft een banner met branch + commit; <code>OK: deploy &lt;sha&gt;</code> betekent succes, <code>FAILED: deploy &lt;sha&gt;</code> betekent een breek in de pipeline.
    </p>

    <h2>Git-authenticatie: de deploy heeft geen toetsenbord</h2>
    <p>Een private repository over HTTPS vraagt om een gebruikersnaam en wachtwoord. In een terminal typ je die; in een deploy is er niemand. Git probeert het dan tóch — op stdin, of door een credential-manager-venster te openen op een desktop die niet bestaat — en het verzoek blijft hangen tot de FastCGI-timeout, met de app-pool erbij. <code>deploy.php</code> zet daarom <code>GIT_TERMINAL_PROMPT=0</code>, <code>GIT_ASKPASS</code> en <code>SSH_ASKPASS</code> vóór het eerste commando: git weigert dan te vragen en faalt meteen met <code>could not read Username</code> in het deploy-log. Dat is geen oplossing van het auth-probleem — het maakt het alleen zichtbaar in plaats van dodelijk. De credential zelf regel je op één van deze twee manieren.</p>

    <h3>Optie 1 — fine-grained PAT in de remote-URL (eenvoudigst op IIS)</h3>
    <p>De app-pool-identity heeft zelden een bruikbaar gebruikersprofiel, dus een credential-helper die in <code>%USERPROFILE%</code> schrijft werkt vaak niet. Een token ín de remote-URL heeft dat probleem niet.</p>
    <ol>
        <li>GitHub → <span class="cma-tool__strong">Settings → Developer settings → Personal access tokens → Fine-grained tokens</span> → <span class="cma-tool__strong">Generate new token</span>.</li>
        <li>Beperk hem: <span class="cma-tool__strong">Only select repositories</span> → alleen deze repo. Permissions: <span class="cma-tool__strong">Contents: Read-only</span>. Meer heeft een deploy niet nodig — dit token kan niets pushen en niets verwijderen.</li>
        <li>Zet een verloopdatum die je haalt, en noteer hem: bij verlopen faalt de deploy met een 403 in het log.</li>
        <li>Zet de remote om, als de gebruiker die de app-pool draait:
            <pre><code>git remote set-url origin https://x-access-token:&lt;TOKEN&gt;@github.com/&lt;owner&gt;/&lt;repo&gt;.git</code></pre>
            <code>x-access-token</code> is een vaste plaatshouder; het token is het wachtwoord.</li>
        <li>Controleer zonder webhook: <code>git -c credential.helper= fetch --dry-run origin</code>.</li>
    </ol>
    <p>Het token staat nu in <code>.git/config</code> — leesbaar voor wie op de server kan komen, maar niet in git-history en niet publiek. <code>deploy.php</code> en <code>deploy_status.php</code> maskeren <code>ghp_…</code>/<code>github_pat_…</code> en <code>user:pass@host</code>-URL's in het log, dus een <code>git remote -v</code> in je pipeline lekt hem niet.</p>

    <h3>Optie 2 — deploy key over SSH (repo-gebonden, read-only)</h3>
    <p>Een deploy key hoort bij één repository in plaats van bij jouw account, dus het lek-oppervlak is kleiner. Prijs: je moet een sleutel op de juiste plek krijgen voor een service-account.</p>
    <ol>
        <li>Genereer een sleutel zónder passphrase (er is niemand om hem in te typen):
            <pre><code>ssh-keygen -t ed25519 -f C:\deploykeys\casa_deploy -N "" -C "casa deploy"</code></pre></li>
        <li>Plak de inhoud van <code>casa_deploy.pub</code> in GitHub → repo → <span class="cma-tool__strong">Settings → Deploy keys → Add deploy key</span>. <span class="cma-tool__strong">Laat "Allow write access" uit.</span></li>
        <li>Geef de app-pool-identity leesrecht op de private key en verder niemand (<code>icacls C:\deploykeys\casa_deploy /inheritance:r /grant "IIS AppPool\&lt;pool&gt;:R"</code>). OpenSSH weigert een sleutel die te ruim staat.</li>
        <li>Wijs git de sleutel aan met <code>GIT_SSH_COMMAND</code> in <code>.env</code>:
            <pre><code>GIT_SSH_COMMAND=ssh -i C:/deploykeys/casa_deploy -o BatchMode=yes -o StrictHostKeyChecking=accept-new</code></pre>
            Staat die variabele niet, dan zet <code>deploy.php</code> zelf een variant zonder <code>-i</code>, zodat een ontbrekende host-key of passphrase alsnog meteen faalt in plaats van te blijven wachten.</li>
        <li>Zet de remote om: <code>git remote set-url origin git@github.com:&lt;owner&gt;/&lt;repo&gt;.git</code>.</li>
    </ol>

    <?= cma_doc_render_check_table('Git-authenticatie op deze site', cma_doc_run_checks(['cma_doc_check_git_noninteractive'])) ?>

    <h2>Remote deploy-status check</h2>
    <p>Publiek read-only endpoint dat de laatste run uit <code>logs/deploy.log</code> als JSON teruggeeft. Geen auth — status / commit-SHA / branch / timestamp zijn niet gevoelig (commit-SHAs staan al in de public git history, branch-namen ook). Credentials die een <code>DEPLOY_PIPELINE</code> kan echoën (een PAT in een <code>git remote set-url https://user:TOKEN@host</code>-stap, of een kale <code>github_pat_…</code>/<code>ghp_…</code>-token) zowel bij het schrijven (<code>deploy.php</code>) als bij het serveren (<code>deploy_status.php</code>) gemaskeerd — vertrouw dus niet meer op "de pipeline echoot toevallig geen secret". Volledig standalone: geen Composer autoload, geen platform-bootstrap, geen <code>.env</code>-reader — werkt dus ook als <code>vendor/</code> of <code>.env</code> stuk is.</p>
    <p>Het endpoint is de <span class="cma-tool__strong">site-root</span> <code>/deploy_status.php</code> (git-tracked, gesynct door de Installer net als <code>/deploy.php</code>) — die overleeft een kapotte <code>/cma/</code>, precies het scenario waarin je de status wilt checken. (De oude <code>/cma/tools/deploy_status.php</code> zat ónder <code>/cma/</code> — 404 als dat stuk is — en is vervallen; de Installer ruimt 'm op.)</p>
    <pre><code>curl 'https://&lt;host&gt;/deploy_status.php'</code></pre>
    <p>Success-respons:</p>
    <pre><code>{
    "ok":               true,
    "status":           "OK",            // of "FAILED" of "RUNNING"
    "branch":           "main",
    "commit":           "c4ed4d5",
    "ended_at":         "2026-05-30 14:23:14",
    "duration_seconds": 13,
    "age_seconds":      312,
    "running":          false,
    "log_tail":         "...laatste 40 regels van deploy.log..."
}
</code></pre>
    <p><code>ok</code> weerspiegelt de deploy-<span class="cma-tool__strong">gezondheid</span>, niet alleen "log geparsed": een mislukte deploy geeft <code>{"ok": false, "status": "FAILED", …}</code> <span class="cma-tool__strong">zonder</span> <code>error</code>-veld. Transport-problemen geven óók <code>ok:false</code> maar mét een <code>error</code>-veld. Onderscheid dus: <code>error</code> aanwezig = endpoint-probleem; <code>status: "FAILED"</code> = de deploy zelf is mislukt.</p>
    <p>Foutgevallen:</p>
    <ul>
        <li>HTTP <code>200</code> met <code>{"ok": false, "status": "FAILED", …}</code> — de laatste deploy is mislukt; <code>log_tail</code> toont de omgevallen stap (geen <code>error</code>-veld — dat is voor endpoint-problemen).</li>
        <li>HTTP <code>200</code> met <code>status: "FAILED"</code> en een <code>reason</code> — de deploy begon, maar na 30 minuten staat er geen einde in het log: het proces is van buitenaf beëindigd.</li>
        <li>HTTP <code>404</code> met <code>{"ok": false, "error": "deploy.log not found", "path": "..."}</code> — de webhook heeft nog nooit op deze site gedraaid, of de <code>logs/</code> directory bestaat niet.</li>
        <li>HTTP <code>500</code> met <code>{"ok": false, "error": "log file unreadable", "path": "..."}</code> — bestand bestaat maar is niet leesbaar (permissies of lock).</li>
        <li>HTTP <code>200</code> met <code>{"ok": false, "error": "no completed deploy in log"}</code> — log-bestand bestaat wel maar er staat nog geen banner-bracketed run in.</li>
    </ul>

    <h3>Config self-check</h3>
    <p><code>?config=1</code> geeft een read-only diagnose van de deploy-configuratie terug — <span class="cma-tool__strong">wat</span> ontbreekt, nooit de waardes (<code>DEPLOY_SECRET</code> is enkel ja/nee) en zonder iets te schrijven. Handig vóór de eerste deploy, ook als <code>logs/deploy.log</code> nog niet bestaat.</p>
    <pre><code>curl 'https://&lt;host&gt;/deploy_status.php?config=1'
{
    "ok": true,
    "config": {
        "env_file":      ".env",         // welk .env-bestand is gelezen (null = geen)
        "deploy_secret": true,           // alleen aanwezig-ja/nee, nooit de waarde
        "deploy_branch": "main",
        "alert_email":   false,
        "logs_writable": true,
        "git":           true,
        "composer":      true,
        "missing":       [],             // ontbrekende verplichte items
        "ok":            true
    }
}</code></pre>
    <p>De waardes invullen doe je via de developer-only tool <span class="cma-tool__strong">Tools → Developer → Deploy setup</span> (<code>tools/tools_deploy_setup.php</code>): die toont dezelfde status, genereert een <code>DEPLOY_SECRET</code>-suggestie als er nog geen is, en schrijft de ingevulde <code>DEPLOY_*</code>-keys naar het actieve <code>.env</code>-bestand (eerst-bestaande, <code>.env</code> eerst, dan de legacy <code>.env.production</code>…). Bewust gescheiden: het publieke status-endpoint mag geen secrets innemen of config schrijven; dat hoort achter authenticatie.</p>

    <h3>Triage-flow</h3>
    <ol>
        <li>Curl het endpoint. Krijg je een netwerkfout of HTML in plaats van JSON, dan is de site down of <code>web.config</code> stuk — fix dat eerst.</li>
        <li><code>status: "OK"</code> + lage <code>age_seconds</code> → deploy is geslaagd.</li>
        <li><code>status: "FAILED"</code> → lees <code>log_tail</code> om te zien welke stap omviel. Usual suspects: <code>git pull</code>, <code>composer update</code>, de post-deploy hook.</li>
        <li><code>status: "RUNNING"</code> waarbij <code>age_seconds</code> blijft groeien voorbij een paar minuten → de deploy hangt. Kijk direct in <code>logs/deploy.log</code> op de server.</li>
        <li><code>404 "deploy.log not found"</code> → de webhook heeft nog niet gevuurd op deze site. Check de GitHub webhook delivery log en <code>DEPLOY_SECRET</code>.</li>
    </ol>

    <h2>Vereiste .env instellingen</h2>
    <table class="listtable">
        <thead>
            <tr class="listheader">
                <th class="docs-kol-230">Variabele</th>
                <th class="docs-kol-90">Verplicht</th>
                <th>Default</th>
                <th>Doel</th>
            </tr>
        </thead>
        <tbody>
            <tr><td><code>DEPLOY_SECRET</code></td><td><lib-label type="error">ja</lib-label></td><td>—</td><td>Shared secret tussen GitHub-webhook en de server. HMAC-validatie. Genereer met <code>openssl rand -hex 32</code>.</td></tr>
            <tr><td><code>DEPLOY_BRANCH</code></td><td><lib-label type="information">nee</lib-label></td><td><code>main</code></td><td>Welke branch deployen. Push-events op andere branches worden genegeerd.</td></tr>
            <tr><td><code>DEPLOY_SITE_ROOT</code></td><td><lib-label type="information">nee</lib-label></td><td>auto</td><td>Pad naar de git working tree. Auto via <code>__DIR__</code>; override nodig als het webhook-script elders draait.</td></tr>
            <tr><td><code>DEPLOY_PIPELINE</code></td><td><lib-label type="information">nee</lib-label></td><td><code>git pull --ff-only origin {branch}</code></td><td><code>;</code>-gescheiden commando's. <code>{branch}</code> wordt vervangen.</td></tr>
            <tr><td><code>DEPLOY_COMPOSER_UPDATE</code></td><td><lib-label type="information">nee</lib-label></td><td><code>stenversonline/platform</code></td><td>Pakketten om na de pipeline te updaten. Comma-separated. Set <code>-</code> om over te slaan.</td></tr>
            <tr><td><code>DEPLOY_COMPOSER_CLEAR_CACHE</code></td><td><lib-label type="information">nee</lib-label></td><td><code>(uit)</code></td><td><code>1</code> = draai <code>composer clear-cache</code> VÓÓR de update. Nodig wanneer een net-gepushte platform-tag niet wordt opgepikt omdat Composer's VCS-clone-cache een oude ref vasthoudt (&ldquo;Nothing to modify&rdquo;). Uit by default (re-clone is trager); zet aan als een deploy een gloednieuwe release moet trekken. Best-effort: een falende clear-cache breekt de deploy niet af. <span class="cma-tool__strong">Eenmalig zonder <code>.env</code> te wijzigen</span>: voeg <code>?forcerefresh=Y</code> toe aan de deploy-URL (bijv. de GitHub-webhook Payload URL) — dezelfde cache-clear, gegate door dezelfde HMAC + branch-check.</td></tr>
            <tr><td><code>DEPLOY_RUN_TESTS</code></td><td><lib-label type="information">nee</lib-label></td><td><code>(leeg)</code></td><td>Commando dat NA <code>composer update</code> en VÓÓR recycle draait. Non-zero exit → deploy FAILED, geen recycle, geen post-hook (productie blijft op oude code). Voorbeeld: <code>php cma/tests/TestRunner.php</code>. Leeg / <code>-</code> = geen gate.</td></tr>
            <tr><td><code>DEPLOY_MIGRATE</code></td><td><lib-label type="information">nee</lib-label></td><td><code>1</code> (aan)</td><td>Draait <code>php cma/migrate.php</code> NA de test-gate en VÓÓR de recycle, en past openstaande migraties toe. Mislukt er één → deploy FAILED, geen recycle: productie blijft op de code die bij de huidige database hoort. <code>0</code> of <code>-</code> = niet migreren (dan zelf via <a href="tools.php?tool=migrations" target="_top">Migraties</a>).</td></tr>
            <tr><td><code>DEPLOY_MIGRATE_BACKUP</code></td><td><lib-label type="information">nee</lib-label></td><td><code>1</code> (aan)</td><td>Back-up van de databases vóór het migreren. <code>0</code> slaat de back-up over — sneller, geen vangnet.</td></tr>
            <tr><td><code>DEPLOY_RECYCLE_TOUCH</code></td><td><lib-label type="information">nee</lib-label></td><td><code>web.config</code></td><td>Bestand om te touch'en na succes (IIS app-pool recycle). Set <code>-</code> om over te slaan.</td></tr>
            <tr><td><code>DEPLOY_NO_MAINTENANCE</code></td><td><lib-label type="information">nee</lib-label></td><td><code>(uit)</code></td><td><code>1</code> = zet géén onderhoudsscherm tijdens de deploy. Default aan: <code>deploy.php</code> zet een <code>maintenance.flag</code> in de site-root voor de muterende stappen; <code>_bootstrap.php</code> serveert dan een <code>503</code> "even onderhoud" tot de deploy klaar is (of de vlag ouder is dan 20 min). De pagina (<code>cma/maintenance_page.inc</code>) leest logo/naam/contact uit <code>data/maintenance.json</code> of <code>data/app.json</code> → sectie <code>maintenance</code>.</td></tr>
            <tr><td><code>DEPLOY_LOG_FILE</code></td><td><lib-label type="information">nee</lib-label></td><td><code>logs/deploy.log</code></td><td>Locatie van de deploy-log voor de webhook-writer. <span class="cma-tool__strong">Let op</span>: <code>deploy_status.php</code> leest alleen het default pad <code>logs/deploy.log</code> — een override hier wordt door de reader genegeerd.</td></tr>
            <tr><td><code>DEPLOY_POST_HOOK</code></td><td><lib-label type="information">nee</lib-label></td><td><code>deploy_post.php</code></td><td>Project-side PHP-script NA recycle. Cache-flushes, image-profile backfills, en wat verder site-eigen is. Schema-migraties horen hier niet meer thuis: die draait <code>DEPLOY_MIGRATE</code> al, vóór de recycle. Set <code>-</code> om over te slaan.</td></tr>
        </tbody>
    </table>
    <p>Actief env-bestand op deze site: <code><?= htmlspecialchars((string)($GLOBALS['_env_file'] ?? '.env')) ?></code>.</p>
    <p class="docs-meta">Alle bovenstaande variabelen worden door <code>/deploy.php</code> gelezen uit het eerst-bestaande <code>.env.production</code> / <code>.env.acceptance</code> / <code>.env.test</code> / <code>.env.local</code> / <code>.env</code> naast het bestand (inline-parser, geen phpdotenv). Extra schakelaars: <code>DEPLOY_NO_RESET=1</code> (sla de pre-pull <code>git checkout -- .</code> over), <code>DEPLOY_NO_PRE_PULL_TOUCH=1</code> (sla de pre-pull recycle over), <code>DEPLOY_SITE_ROOT</code> (git working tree), <code>DEPLOY_ALERT_EMAIL</code> (best-effort <code>mail()</code> bij FAILED). Ze staan ook op Beheerstools → Systeeminstellingen, groep Deploy, dat hetzelfde bestand schrijft. Twee waarden blijven bewust letterlijk in <code>_bootstrap.php</code> (het vervalmoment van de onderhoudsvlag, 20 minuten, en de <code>Retry-After</code> van 120 seconden): dat bestand draait vóór de autoloader en kan het register niet lezen.</p>

    <div class="docs-callout docs-callout--warn">
        <span class="cma-tool__strong">Migratie:</span> <code>/deploy.php</code> is nu het enige webhook-endpoint. De oude <code>cma/tools/deploy_webhook.php</code> (framework) én <code>cma/tools/deploy_webhook_standalone.php</code> zijn vervallen; de Installer verwijdert ze bij <code>composer update</code> (<code>REMOVED_PATHS</code>). <span class="cma-tool__strong">Her-richt elke GitHub-webhook die nog op één van die oude URLs staat naar <code>/deploy.php</code></span> — anders krijgt die 404 na de update.
    </div>

    <h2>GitHub-webhook instellen</h2>
    <ol>
        <li>GitHub repo → Settings → Webhooks → Add webhook.</li>
        <li>Payload URL: <code>https://&lt;host&gt;/deploy.php</code></li>
        <li>Content type: <code>application/json</code> — <code>deploy.php</code> accepteert ook
            <code>application/x-www-form-urlencoded</code>, maar kies JSON: de form-variant stuurt
            het bericht als <code>payload=&lt;urlencoded json&gt;</code>.</li>
        <li>Secret: zelfde waarde als <code>DEPLOY_SECRET</code> in <code>.env</code>.</li>
        <li>Events: alleen "Push" events.</li>
    </ol>
    <p class="docs-meta">Response-codes van <code>/deploy.php</code>: <code>202</code> = geaccepteerd (async) — een push op een andere branch geeft óók <code>202</code> (Skipped, met reden in de log). <code>403</code> = ongeldige HMAC-signature (<code>DEPLOY_SECRET</code> mismatch met GitHub). <code>405</code> = geen POST. <code>503</code> = <code>DEPLOY_SECRET</code> niet geconfigureerd in de <code>.env</code>.</p>

    <p class="docs-meta"><span class="cma-tool__strong">Log toont steeds <code>SKIP:  != refs/heads/main</code> met een lege ref?</span>
    Dan staat de webhook op <code>application/x-www-form-urlencoded</code>. De HMAC wordt over de rúwe body
    berekend, dus de handtekening klopt en het verzoek komt langs de poort — waarna de body niet als JSON
    parset en de branch leeg blijft. <code>deploy.php</code> vangt dat tegenwoordig op en logt een NOTE,
    maar zet de webhook op <code>application/json</code>: dat is één instelling minder om te onthouden.</p>

    <h2>Eerste deploy</h2>
    <ol>
        <li>Repo gecloned in <code>$siteRoot</code> (typisch <code>C:\wwwroot\&lt;site&gt;</code>).</li>
        <li>Eenmalig handmatig <code>composer install</code> om <code>vendor/</code> op te bouwen.</li>
        <li><code>.env</code> aangemaakt met <code>DEPLOY_SECRET</code> + project-specifieke env vars.</li>
        <li>Schrijfrechten voor de IIS-user — zie <a href="documentation.php?topic=installation">Installatie</a>.</li>
        <li>Composer in <code>PATH</code> van de IIS-user — anders faalt de auto-update-stap (WARN, geen breek).</li>
    </ol>

    <h2>Troubleshooting</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-300">Symptoom</th><th>Oorzaak / Fix</th></tr></thead>
        <tbody>
            <tr><td>Webhook delivery faalt met 401</td><td><code>DEPLOY_SECRET</code> op de server stemt niet overeen met GitHub. Roteer beide tegelijk.</td></tr>
            <tr><td>Webhook accepteert (202) maar niks gebeurt</td><td>Pipeline-fout. Kijk in <code>logs/deploy.log</code> onder de <code>RUN:</code> / <code>EXIT: 1</code> regels, of check <code>logs/deploy.failed</code> (de marker die <code>/deploy.php</code> bij een FAILED-deploy achterlaat). <code>deploy_status.php</code> geeft <code>status: FAILED</code> + <code>log_tail</code>.</td></tr>
            <tr><td>Webhook geeft "Parse error" / "Unsupported declare 'strict_types'"</td><td><code>/deploy.php</code> vereist PHP 7.1+ (gebruikt <code>declare(strict_types=1)</code> en list-assignment). Het draait op de site-root, dus onder de hoofd-PHP-handler van de site — zorg dat die een moderne PHP-versie is. (De oude PHP-5.6-compatibele <code>cma/tools/deploy_webhook_standalone.php</code> is vervallen.)</td></tr>
            <tr><td><code>git pull</code> of de deploy faalt met <code>remote: Write access to repository not granted</code> / <code>HTTP 403</code></td><td>Misleidende melding: bij een read-only <code>pull</code> gaat het niet om schrijfrechten maar om repository-toegang. Een fine-grained PAT ziet alléén de repo's die je expliciet aanvinkt, dus een token dat voor een ándere repo is gemaakt (of dat verlopen of ingetrokken is) geeft precies deze 403. Test wat het token wél kan zien: <code>curl -H "Authorization: Bearer &lt;TOKEN&gt;" https://api.github.com/repos/&lt;owner&gt;/&lt;repo&gt;</code> — <code>404</code> = het token kent deze repo niet (dit is de oorzaak), <code>200</code> = het token is in orde en het probleem zit elders. Fix: token bewerken → <span class="cma-tool__strong">Repository access → Only select repositories</span> → deze repo toevoegen → <span class="cma-tool__strong">Permissions → Contents: Read-only</span>. Zie de sectie <span class="cma-tool__strong">Git-authenticatie</span> hierboven.</td></tr>
            <tr><td><code>vdev-main</code> in profielmenu i.p.v. versienummer</td><td><code>vendor/</code> niet ververst. Fix: <code>composer update stenversonline/platform</code>; webhook doet dit automatisch.</td></tr>
            <tr><td>Class "App\Library\Email" not found</td><td>Zelfde oorzaak — stale vendor. De bootstrap heeft een class_exists-guard zodat CMA niet crash't.</td></tr>
            <tr><td><code>/cma/dashboard</code> geeft 404, <code>/cma/dashboard.php</code> wel 200</td><td>CMA-routes ontbreken in de parent web.config (de bron van waarheid). Run <code>composer update stenversonline/platform</code> (past ze automatisch toe) of migratie <code>9.9.0</code> — zie <a href="documentation.php?topic=iis_config">IIS-configuratie</a>.</td></tr>
        </tbody>
    </table>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=installation">Installatie</a>, <a href="documentation.php?topic=environment">Omgeving &amp; .env</a>, <a href="documentation.php?topic=iis_config">IIS-configuratie</a>.
    </div>
    <?php
}

function render_doc_backups(): void
{
    ?>
    <h1>Backups &amp; herstel</h1>
    <p class="docs-meta">Wat het backup-systeem doet, waar bestanden landen, en hoe je SQLite-corruptie herstelt.</p>

    <h2>Backup-systeem in een notendop</h2>
    <p><a href="tools.php?tool=backup" target="_top">Tools → Database beheer</a> draait op <code>Cma\Services\BackupService</code>. Per geconfigureerde database maakt het een backup op de juiste manier:</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-160">DB-type</th><th>Backup-strategie</th><th>Bestand</th></tr></thead>
        <tbody>
            <tr><td>SQLite</td><td>File copy (atomic via temp + rename)</td><td><code>backup/&lt;yyyy-mm-dd-hh-mm&gt;_&lt;name&gt;_backup.sqlite</code></td></tr>
            <tr><td>MS Access (.mdb)</td><td>File copy</td><td><code>backup/&lt;…&gt;_backup.mdb</code></td></tr>
            <tr><td>MySQL / MariaDB</td><td><code>mysqldump</code> stream</td><td><code>backup/&lt;…&gt;_backup.sql</code></td></tr>
            <tr><td>PostgreSQL</td><td><code>pg_dump</code> stream</td><td><code>backup/&lt;…&gt;_backup.sql</code></td></tr>
            <tr><td>SQL Server</td><td>SQL Server bulk-export</td><td><code>backup/&lt;…&gt;_backup.sql</code></td></tr>
        </tbody>
    </table>
    <p>Beschrijvingen per backup leven in <code>backup/backups.json</code>; <code>BackupService::syncIndex()</code> reconciliert dat bestand met wat er op schijf staat.</p>

    <h2>Welke databases verschijnen in de lijst</h2>
    <p>De lijst komt uit <code>Bootstrap::loadDatabasesConfig()</code>, dus uit <code>data/databases.json</code>. Daarnaast vult de tool de logische connecties <code>data</code>/<code>users</code>/<code>rep</code> aan die <span class="cma-tool__em">niet</span> in databases.json staan maar wél door de runtime geconfigureerd zijn — via de legacy <code>conn_*</code>-globals of de standaard Access-bestanden (<code>db/main.mdb</code>, <code>db/CMAUsers.mdb</code>). Zo matcht de backuplijst exact de connecties die <code>Bootstrap::initDatabaseConnections()</code> opbouwt.</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-280">Symptoom</th><th>Oorzaak &amp; oplossing</th></tr></thead>
        <tbody>
            <tr><td><code>Geen databases gevonden</code> terwijl de app wél een <code>data</code>-connectie heeft</td><td>De backup-tool moet meer lezen dan alléén databases.json, anders mist hij de <code>conn_*</code>/Access-default-laag die de runtime óók gebruikt. Sinds de fix worden geconfigureerde <code>data</code>/<code>users</code>/<code>rep</code>-connecties altijd aangevuld via <code>Database::isConfigured()</code>. Blijft de lijst leeg, dan is er écht geen connectie geregistreerd — controleer <code>data/databases.json</code> of de <code>conn_*</code>-globals in <code>app.php</code>.</td></tr>
        </tbody>
    </table>

    <h2>Pre-migration backups</h2>
    <p>Voordat <code>MigrationService</code> een database-wijzigende migration uitvoert, roept hij <code>BackupService::createMigrationBackup()</code> aan met de migration-versie als label. Die backups krijgen een vaste prefix zodat je in <a href="tools.php?tool=backup&tab=manage" target="_top">Backups beheren</a> snel de pre-migration snapshots terugvindt.</p>
    <p>Auto-backup is toggle-able op de pagina <span class="cma-tool__strong">Platform updates</span>; uit-zetten voor migration-runs die geen schema-impact hebben (b.v. data-only export-runs) bespaart schijfruimte op grote DB's.</p>

    <h2>Restore</h2>
    <p>Selecteer een backup in de "Backups beheren" tab; de tool valideert dat de file leesbaar is en biedt een restore-knop. SQLite/Access restores zijn file-replacements (DB moet niet in gebruik zijn — IIS app-pool recyclen ervoor). MySQL/PG/MSSQL restores draaien het SQL-bestand via de DB-client.</p>
    <div class="docs-callout docs-callout--warn">
        Restore overschrijft de bestaande database zonder rollback-pad. Maak eerst een fresh backup van de huidige staat als die nog niet recent is.
    </div>

    <h2>SQLite emergency-recovery</h2>
    <p>Bij SQLite kan een crash mid-write een corrupte database achterlaten met dangling <code>-wal</code> / <code>-shm</code> sidecars. Het platform heeft een emergency-recovery flag:</p>
    <ul>
        <li>Plaats een leeg bestand <code>db/sqlite_emergency_recovery.flag</code>.</li>
        <li>Bij de volgende request voert <code>Bootstrap::sqliteEmergencyRecovery()</code> uit: verwijder <code>cmausers.sqlite-wal</code> en <code>-shm</code>, log naar <code>db/sqlite_recovery.log</code>, en verwijder de flag.</li>
        <li>Zet <code>$GLOBALS['_sqlite_recovery_performed'] = true</code> zodat downstream code weet dat er net iets gebeurd is.</li>
    </ul>
    <p>Voor diepere corruptie: <code>tools/tools_sqlite_repair.php</code> draait <code>sqlite3 .dump</code> + her-import. Use sparingly — eerst backup, dan repair.</p>
    <p>De menu-tegel <span class="cma-tool__strong">Database → SQLite reparatie</span> verschijnt <span class="cma-tool__em">alleen</span> als er daadwerkelijk een SQLite-connectie in <code>databases.json</code> staat (type <code>sqlite</code> of een <code>sqlite:</code>/<code>.sqlite</code>/<code>.db</code>-connectionString; deprecated connecties tellen niet mee). Op Access/SQL Server/MySQL-sites is de tool verborgen — daar was hij zinloos en meldde hij altijd "alles goed" op een database die niet eens SQLite is. De gate zit in <code>cma_db_uses_sqlite()</code> in <code>tools_catalog.inc</code>.</p>
    <p>De tegels van <span class="cma-tool__strong">Snelle toegang</span> op het dashboard (alleen voor beheerders) komen uit dezelfde catalogus: een item met <code>'snel' => true</code> in <code>buildToolsTreeData()</code> krijgt een tegel, met de naam, het icoon en de rechten van het item (<code>cmaSnelleToegang()</code> in <code>tools_catalog.inc</code>). Zegt de naam alleen in zijn map iets (Documentatie → Overzicht), dan geeft <code>'snel'</code> de naam van de tegel. Een tool opent via <code>tools.php?tool=&lt;naam&gt;</code>; een tegel met badge D, op het item of zijn map, staat alleen bij een ontwikkelaar. De kaarten met statistieken staan in rijen van twee en lopen vanaf 1600px door in één raster met drie kolommen (<code>.stats-raster</code>). Het menuraster eronder heeft vier kolommen, vijf vanaf 1900px; wat als tegel in de snelle toegang staat (en <code>tools.php</code>), herhaalt de kaart Systeem niet, en een lege kaart vervalt. <code>cma/tests/SnelleToegangTest.php</code> controleert dat elke tegel een tool opent die <code>tools.php</code> kent. Een item van de site (<code>data/cma_tools.json</code>) krijgt een tegel met <code>"snel"</code>.</p>
    <p>Elke kaart van het dashboard klapt in en uit met een klik op de titelbalk (niet op een actie-icoon of link erin; ook met Enter of spatie), met op desktop een chevron helemaal rechts. De stand blijft per kaart bewaard in <code>localStorage</code> (<code>cma_dashboard_ingeklapt</code>, sleutel: het id van de kaart, anders de titel). Een kaart met <code>data-standaard-ingeklapt</code> begint ingeklapt tot iemand hem openklapt: <span class="cma-tool__strong">Meest gebruikte formulieren</span> en <span class="cma-tool__strong">Alle formulieren</span> (het menuraster). Wat nog laadt, staat als grijs vlak met de standaardspinner (<code>.stats-loading</code> in <code>assets/css/style.css</code> met <code>&lt;lib-loader active delay="0" size="small"&gt;</code>), zodat de kaart niet verspringt. Een waarschuwingskaart <span class="cma-tool__strong">Geplande taken</span> staat er alleen als er iets mis is: de klok tikt niet terwijl er taken aan staan, of de laatste run van een taak is mislukt. Mislukt het laden van een kaart, dan meldt de kaart dat en gaat de fout naar het JavaScript-log.</p>

    <h2>MS Access compaction</h2>
    <p>Access (<code>.mdb</code>) DB's groeien onbegrensd na veel writes. Comprimeren (Access's "Compact &amp; Repair Database") kan <span class="cma-tool__strong">niet</span> via de ODBC-driver waarmee het platform draait — ODBC kent geen compact-commando, en de JRO/DAO-COM-route is niet beschikbaar in de PHP-omgeving. Comprimeer daarom periodiek (bij actieve sites ± eens per maand) <span class="cma-tool__strong">handmatig in Microsoft Access</span>: open de <code>.mdb</code> en kies <span class="cma-tool__em">Database Tools → Compact and Repair Database</span>. De losse "Database compacteren"-tool is verwijderd omdat hij niets deed (een stub die alleen het pad toonde).</p>

    <h2>Backup-retentie</h2>
    <p>Het platform verwijdert niks automatisch. Stel een Windows Task Scheduler taak in voor <code>logs/</code>-style cleanup (b.v. delete files older than 60 days in <code>backup/</code>) als je schijfruimte een bottleneck is.</p>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=installation">Installatie</a> (file-rechten op <code>backup/</code>), <a href="documentation.php?topic=logs">Logs &amp; monitoring</a> (waar je backup-fouten terugziet).
    </div>
    <?php
}

function render_doc_logs(): void
{
    ?>
    <h1>Logs &amp; monitoring</h1>
    <p class="docs-meta">Wat elke log-bron bevat, waar hij ligt, en hoe je hem leest.</p>

    <?php
    cma_doc_render_check_table('Logs — live check op deze site', cma_doc_run_checks([
        'cma_doc_check_logs_dir',
        'cma_doc_check_data_logs_dir',
        'cma_doc_check_cache_dir',
        'cma_doc_check_php_error_log',
        'cma_doc_check_error_mail',
        'cma_doc_check_notfound_mail',
    ]));
    ?>

    <h2>Welke log waar?</h2>
    <p>Alle paden relatief aan de site-root (typisch <code>C:\wwwroot\&lt;site&gt;\</code>).</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-160">Naam</th><th class="docs-kol-280">Schrijflocatie</th><th>Inhoud</th></tr></thead>
        <tbody>
            <tr><td>PHP error log</td><td><code>.logs/phperrors/php_errors_&lt;datum&gt;.log</code></td><td>Alle uncaught exceptions, fatal errors, warnings (in dev), en <code>error_log()</code>-output. <span class="cma-tool__strong">Eén bestand per dag; bewaartermijn <code>ERROR_LOG_RETENTION_DAYS</code> (default 7), instelbaar via Beheerstools → Systeeminstellingen.</span> De opruiming draait bij de eerste fout van een nieuwe dag, niet bij elke schrijfactie, en bepaalt de leeftijd aan de datum in de bestandsnaam — niet aan mtime, want een tool die het bestand opent zou het anders eeuwig levend houden.</td></tr>
            <tr><td>Deploy log</td><td><code>logs/deploy.log</code></td><td>Output van elke deploy-pipeline; banner per run. Override via <code>DEPLOY_LOG_FILE</code>.</td></tr>
            <tr><td>Application log</td><td><code>.logs/app/app_YYYY-MM-DD.log</code></td><td>Structured JSON-per-regel logs van <code>Cma\Services\Logger</code>. Productie: WARNING+; dev/test: DEBUG+. <code>$logDir</code> gezet door <code>Logger.php</code> line 88.</td></tr>
            <tr><td>Performance log</td><td><code>.logs/perf/perf_YYYY-MM-DD.log</code></td><td>Timing metrics van <code>PerformanceLogger</code> (queries, API-calls, memory). Aan via <code>PERF_LOG_ENABLED=true</code>. Locatie gezet door <code>PerformanceLogger.php</code> line 75.</td></tr>
            <tr><td>Debug log</td><td><code>.logs/debug/debug_YYYY-MM-DD.log</code></td><td>Verbose debug van <code>cma/api/log.php</code> wanneer browser-side <code>libLog</code> debug-mode aan zet. <code>$logsDir</code> gezet door <code>api/log.php</code> line 44.</td></tr>
            <tr><td>404 log</td><td><code>.logs/404/404_YYYY-MM-DD.log</code></td><td>Niet-gevonden URLs gevangen door de 404-handler van de site (<code>404.php</code> op de site-root, of <code>cma/404.php</code>). Een dagelijks overzicht per mail staat hieronder bij <span class="cma-tool__strong">Meldingen per e-mail</span>. Welke paden hackpogingen zijn en welke genegeerd worden staat apart in <code>data/notfound_lists.json</code> — zie <a href="documentation.php?topic=hack_attempts">Hackpogingen &amp; IP-blokkades</a>.</td></tr>
            <tr><td>Cache log</td><td><code>cache/cache.log</code></td><td>Cache-hit/-miss events. Aan via <code>CACHE_LOG_ENABLED=true</code>.</td></tr>
            <tr><td>JS errors (DB)</td><td>Tabel <code>tblCMAJavascriptErrors</code></td><td>Client-side errors gevangen door <code>CmaErrorHandler</code>. Rate-limited tot 100 per IP per uur.</td></tr>
        </tbody>
    </table>

    <div class="docs-callout docs-callout--warn">
        <span class="cma-tool__strong">Log-locaties (gesynchroniseerd):</span> alle logs staan onder de site-root <code>.logs/</code> met een submap per type — <code>.logs/perf/</code>, <code>.logs/debug/</code>, <code>.logs/404/</code>, <code>.logs/cache/</code>, <code>.logs/deploy/</code>, <code>.logs/app/</code>, <code>.logs/phperrors/</code> en <code>.logs/access/</code>. Writers én de logreader-UI lezen/schrijven dezelfde paden; de discrepantie (writers naar <code>data/logs</code>, reader naar <code>cache/perf_logs</code>/<code>cma/logs</code>) is opgelost.
    </div>

    <h2>Logreader</h2>
    <p>Alle file-based logs hebben een UI: <a href="logreader.php" target="_top">Tools → Logbestanden lezen</a>. Per log-type:</p>
    <ul>
        <li><span class="cma-tool__strong">PHP errors / Deploy / Cache</span> — plain text view. De PHP-error view kleurt per foutregel: entries met <code>[SQL ERROR]</code> (mislukte database-query, geschreven door <code>Database::logError()</code>), <code>PHP Fatal/Parse error</code> of <code>Uncaught</code> krijgen een rode rij; <code>[SQL WARN]</code> en <code>PHP Warning/Deprecated</code> een oranje rij. Typ <code>SQL ERROR</code> of <code>SQL WARN</code> in het filterveld om alleen die te tonen.</li>
        <li><span class="cma-tool__strong">Performance</span> — JSON-rendered table, klikbare detail-rows, SQL-threshold filter op de toolbar.</li>
        <li><span class="cma-tool__strong">404</span> — tabbladen <span class="cma-tool__strong">Gemist</span>, <span class="cma-tool__strong">Hackpogingen</span>, <span class="cma-tool__strong">Genegeerd</span>, <span class="cma-tool__strong">Patronen</span> en <span class="cma-tool__strong">Blokkades</span>; klik een regel aan voor de details. Zie <a href="documentation.php?topic=hack_attempts">Hackpogingen &amp; IP-blokkades</a>.</li>
        <li><span class="cma-tool__strong">Debug</span> — date-picker bovenaan voor historische dagen.</li>
        <li><span class="cma-tool__strong">JS errors</span> — leest van de database; leegmaken verwijdert alle entries.</li>
    </ul>
    <p>Leegmaken kan bij elke soort met <span class="cma-tool__em">Alles leegmaken</span>: alle bestanden van die soort, dus alle dagen (bij de PHP-log ook). Een soort met een datumkeuze (Performance, Debug, 404) heeft daarnaast <span class="cma-tool__em">Deze dag leegmaken</span>. Een bestand met een datum in de naam verdwijnt, de andere blijven leeg staan (<code>cma_logreader_bestanden()</code> en <code>cma_logreader_leegmaken()</code> in <code>logreader_bronnen.inc</code>).</p>

    <h2>Een bestand lezen waar tegelijk in geschreven wordt</h2>
    <p>De logs, de schrijfstempel van een Access-bestand, de historie van de geplande taken, de migratievlag en de bestanden van de cache worden geschreven met <code>LOCK_EX</code>. Op Windows is dat een harde vergrendeling van het hele bestand: zolang een ander request schrijft, mislukt elke lezing (<code>fgets(): Read of 8192 bytes failed with errno=13 Permission denied</code>), een leeslus stopt dan stil halverwege en <code>file_get_contents()</code> geeft <code>false</code>. Lees zo'n bestand daarom met <code>App\Library\GedeeldBestand</code>: <code>lees($pad)</code> voor de hele inhoud (<code>false</code> als het er niet is), <code>regels($pad, $vanaf)</code> voor de regels één voor één (vanaf een positie zonder de aangesneden eerste regel). Die leest onder een gedeelde vergrendeling, steeds één blok van 256 KB, zodat een lange lezing de schrijvers niet ophoudt. Test: <code>GedeeldBestandTest</code> (met een tweede proces dat het bestand vasthoudt).</p>

    <h2>404: hackpogingen en genegeerde paden</h2>
    <p>Welke 404's hackpogingen zijn, welke genegeerd worden en welke IP's daardoor tijdelijk geblokkeerd zijn, staat in een eigen hoofdstuk: <a href="documentation.php?topic=hack_attempts">Hackpogingen &amp; IP-blokkades</a>.</p>

    <h2>Logger API (PHP)</h2>
    <p><code>Cma\Services\Logger</code> is PSR-3 compatible:</p>
    <pre><code>use Cma\Services\Logger;

Logger::info('User logged in', ['userId' =&gt; 123]);
Logger::warning('Slow query', ['ms' =&gt; 500, 'sql' =&gt; $sql]);
Logger::error('Save failed', ['formId' =&gt; 45, 'error' =&gt; $e-&gt;getMessage()]);
Logger::exception($e, 'Database error', ['query' =&gt; $sql]);</code></pre>
    <p>Levels: EMERGENCY, ALERT, CRITICAL, ERROR, WARNING, NOTICE, INFO, DEBUG. ERROR+ gaat ALTIJD ook naar PHP's <code>error_log()</code> zodat productie-errors nooit verloren gaan, ongeacht of de Logger-config draait.</p>

    <h2>Sensitive-data scrubbing</h2>
    <p>De Logger verwijdert automatisch keys die matchen op <code>password</code>, <code>token</code>, <code>secret</code>, <code>api_key</code>, <code>credentials</code> uit context-arrays voordat het bestand wordt geschreven.</p>

    <h2>PerformanceLogger</h2>
    <pre><code>use Cma\Services\PerformanceLogger;

PerformanceLogger::startTimer('complex_query');
$result = $db-&gt;query($sql);
$ms = PerformanceLogger::endTimer('complex_query', ['rows' =&gt; $result-&gt;rowCount()]);

PerformanceLogger::logQuery($sql, $durationMs, ['table' =&gt; 'users']);
PerformanceLogger::logApi('form_list', $durationMs, ['formName' =&gt; 'users']);
PerformanceLogger::logMemory('after_query');</code></pre>

    <h2>Asset-versie en de lichte JS-bundel</h2>
    <p><span class="cma-tool__strong">Versie.</span> Het <code>?v=…</code> achter de CSS- en JS-bundels is geen vaste tekst meer: <code>Cma\AssetVersion</code> maakt er een hash van (pad, mtime en grootte van elk bundelbestand, in bundelvolgorde, plus het "Cache legen"-getal uit <code>.cache/cma/asset_version</code>). Een gewijzigd of vervangen bestand (deploy, <code>composer update</code>) geeft dus vanzelf een nieuwe versie en een onveranderde set houdt de browsercache. Kosten: één <code>stat()</code> per bestand, de uitkomst staat 30 seconden in APCu (zonder APCu eenmaal per request). De formuliersjabloon-cache volgt die versie al.</p>
    <p><span class="cma-tool__strong">Ongewijzigd blijft ongewijzigd.</span> De Installer schrijft bij een <code>composer update</code> alleen bestanden opnieuw waarvan de inhoud anders is (<code>copyFile()</code> vergelijkt grootte en md5). Een bestand dat hetzelfde bleef, houdt zijn wijzigingstijd, en daarmee zijn <code>?v=</code> in de kop van de site en zijn plek in de browsercache; anders haalde elke browser na elke deploy alle platformbestanden opnieuw op.</p>
    <p><span class="cma-tool__strong">Wat JavaScript zelf laadt.</span> Een bestand dat pas geladen wordt als het nodig is (<code>lib-toaster</code> en <code>lib-dialog</code> uit <code>library.js</code>, <code>lib-switch</code>, <code>lib-timepicker</code> en <code>lib-radio-group</code> uit <code>lib-table</code>, <code>table_functions</code>, <code>form-controller.js</code>, een webcomponent van de site) gaat via <code>lib_AssetUrl(pad)</code> in <code>library.js</code>. Die zet de platformversie erachter: <code>window.libAssetVersie</code>, de commit van het geïnstalleerde platform (<code>App\Library\AssetVersie</code>). Een site zet hem met <code>AssetVersie::script()</code> in zijn kop; <code>minify.php</code> zet hem bovenaan elke JS-bundel, en <code>cma_asset_version()</code> neemt hem mee, zodat een nieuwe platformversie ook een nieuwe bundel-URL geeft. Zonder die waarde gebruikt <code>lib_AssetUrl</code> de <code>?v=</code> van <code>library.js</code> zelf. Laad zo'n bestand dus nooit met een kaal pad: met een jaar <code>max-age</code> bleef een oude versie anders een jaar staan.</p>
    <p><span class="cma-tool__strong">Lichte bundel.</span> De volledige bundel (50 bestanden, ~794 KB geminificeerd, ~215 KB gzip) blijft de standaard. Een pagina die aantoonbaar <code>select2</code>, de blockeditor, <code>inline-edit</code> en de tours niet gebruikt, kiest met <code>define('CMA_JS_PROFILE', 'light');</code> (na <code>require_once bootstrap.inc</code>, vóór <code>cma_html_header()</code>) de lichte bundel: dezelfde bestanden zonder die zes (<code>cma_js_light_omitted()</code>), 44 bestanden, ~604 KB, ~164 KB gzip (ongeveer 51 KB minder). Nu licht: <code>tools_serverinfo</code>, <code>tools_backup</code>, <code>tools_maintenance</code>, <code>logreader</code>, <code>tools_deploy_setup</code>, <code>tools_db_sync</code>, <code>tools_endpoint_tester</code>, <code>llm_analyse</code>, <code>tools_blockedips</code> en <code>tools_db_consistency</code>.</p>
    <p><span class="cma-tool__strong">Vangnet.</span> Een lichte pagina krijgt direct na de bundel een klein inline script: <code>cmaResetInlineEditState</code> als lege functie (<code>main.js</code> roept die aan), <code>CMA.loadExtras()</code> (laadt de zes weggelaten bestanden als één extra bundel, in dezelfde volgorde) en een controle bij <code>DOMContentLoaded</code>: staat er toch een <code>select.select2</code>, <code>table.inline-editable</code>, <code>cma-blockeditor</code>, een tour of een blockedit-veld op de pagina, dan worden ze alsnog geladen en staat er een waarschuwing in de console. <code>AssetVersionTest</code> controleert dat de lichte pagina's de weggelaten onderdelen niet noemen; een pagina die er later een nodig heeft, haalt de <code>define</code> weg.</p>

    <h2>Statische analyse en CI</h2>
    <p>PHPStan (niveau 3) draait over <code>src</code>, <code>cma/classes</code>, <code>cma/api</code> en <code>scripts</code> (<code>phpstan.neon</code>; de <code>Cma\</code>-klassen worden met <code>scanDirectories</code> gevonden omdat ze met <code>require_once</code> geladen worden). De <span class="cma-tool__strong">baseline</span> <code>phpstan-baseline.neon</code> legt de bestaande meldingen vast (205): nieuwe fouten laten de run falen, oude staan er nog in. Een melding oplossen? Draai <code>composer stan:baseline</code> opnieuw; het bestand wordt dan kleiner. Lokaal: <code>composer stan</code> (ongeveer 12 s), <code>composer lint</code> (<code>php -l</code> over src, cma en library) en <code>composer test</code> / <code>composer test:sql</code>.</p>
    <p>De GitHub Action <code>.github/workflows/ci.yml</code> draait bij elke push naar <code>main</code> en bij elke pull request op PHP 8.1 en 8.3: <code>composer lint</code>, de PHP-testrunner, de SQL-parsertests, PHPStan en de JS-tests (<code>node cma/tests/js/run.js</code>). De Cypress-specs draaien niet in CI: die hebben een draaiende site met Access nodig.</p>

    <h2>Fase-timing: waar gaat de tijd van een request heen?</h2>
    <p>Elk CMA-request schrijft (als <code>PERF_PHASE_LOG</code> aan staat, standaard; los van de rest van de performance logging, <code>PERF_LOG_ENABLED</code>) aan het eind één regel van type <code>phase</code> in <code>.logs/perf/</code>. Het totaal loopt vanaf <code>REQUEST_TIME_FLOAT</code> en bestaat uit opeenvolgende fasen: <code>startup</code> (webserver, PHP en de site-<code>_bootstrap.php</code>, tot de eerste regel van <code>cma/bootstrap.inc</code>), <code>bootstrap</code> (de CMA-klassen laden en inrichten), <code>login</code> (cookies en de users-database), <code>migrations</code> (de melding voor beheerders, uit APCu) en <code>handler</code> (de pagina of API zelf). Daarnaast staan er twee tellers die <span class="cma-tool__strong">binnen</span> die fasen vallen: <code>db</code> (<code>connects</code> en <code>connect_ms</code>: verbindingen openen; <code>queries</code> en <code>query_ms</code>: prepare + execute) en <code>rights</code> (aantal en tijd van de formulierrechtencontrole). Kosten: een paar <code>hrtime()</code>-aanroepen per request en één regel in het logbestand. De eerste regel van een nieuwe dag ruimt de logbestanden op die ouder zijn dan <code>PERF_LOG_RETENTION_DAYS</code> (standaard 7 dagen).</p>
    <p>Wat er in de performancelog komt, staat in <code>PERF_LOG_MIN_MS</code> (Systeeminstellingen &gt; Logging &gt; <span class="cma-tool__em">Performancelog: wat komt erin</span>): alles (<code>0</code>), of alleen wat langer duurt dan 0,2 seconde (<code>200</code>, standaard), 0,5 seconde (<code>500</code>) of 1 seconde (<code>1000</code>). De drempel geldt per regel, voor de fase-timing, de API-aanroepen, de queries en de metingen uit de browser; een regel zonder duur (geheugen, cachetreffers) komt er alleen bij <code>0</code> in. Het dashboard meldt dat de performance logging aan staat alleen als die op alles staat. Met een drempel gaan de aantallen en medianen hieronder alleen over de trage requests: zet hem voor een meting over alle requests tijdelijk op alles.</p>
    <p>Een site met eigen routes zet met <code>PerformanceLogger::phaseLabel('index.php?pageaction=…')</code> de naam van de regel (anders script en <code>?action=</code>), en met <code>PerformanceLogger::phaseContext([…])</code> extra velden, zoals de rol of de meetpunten van de eigen bootstrap; <code>phases</code>, <code>db</code>, <code>status</code> en <code>mem_mb</code> (piekgeheugen in MB) zet de logger zelf. Begint de site de fasen al in zijn eigen bootstrap (<code>beginPhases()</code> met het moment van de eerste regel), dan telt <code>startup</code> alleen de webserver en PHP, en doet de latere aanroep in <code>cma/bootstrap.inc</code> niets.</p>
    <p>Externe aanroepen: <code>PerformanceLogger::curl($ch)</code> direct na <code>curl_exec()</code> (of <code>extern($host, $ms)</code>) telt per host het aantal en de tijd in <code>extern</code> van de faseregel; <code>HttpClient</code> en de SSO doen dat zelf, een site roept het aan bij zijn eigen curl-aanroepen. Zo is te zien welk deel van <code>handler</code> op een andere server wacht (<code>extern_ms</code> in <code>phaseSummary()</code>).</p>
    <p>Query's per request: zolang de fase-timing loopt, houdt <code>Database</code> per query de tijd bij (<code>Database::queryDetailAan()</code>); dat geldt voor elke leesfunctie, ook <code>getFieldValue()</code> en <code>getIds()</code>, en de query's die buiten <code>Database</code> om lopen (<code>Cache::retrieve()</code>, <code>lib_openRS()</code>) tellen mee via <code>Database::telQuery()</code>. Een controle op het schema (<code>fieldExists()</code>, <code>tableExistsPDO()</code>) telt niet mee. De faseregel krijgt dan <code>sql</code>: de vijf traagste (<code>ms</code> de langste keer, <code>totaal</code> alle keren) en wat minstens vijf keer liep (<code>herhaald</code>, een teken van een query per rij). De SQL staat er zonder waarden in (<code>Database::queryVorm()</code>: tekst, datums, getallen en lijsten worden <code>?</code>), dus zonder persoonsgegevens; ook de url van het request staat niet in de samenvattingen. Per dag: <code>phaseSummary($datum, true)</code> telt per pagina én rol, <code>phaseSlowest($datum, 25)</code> geeft de traagste requests en <code>phaseQueries($datum, 25)</code> de query's die over alle requests samen het meest kostten. Op afstand, met de sleutel van het SQL-leeseindpunt: POST <code>snelheid=JJJJ-MM-DD</code> naar <code>cma/api/sql-lezen.php</code> geeft die vier samen, met de dagen waarvan een log is en of de meting aan staat. Ze lezen het log van de dag regel voor regel (<code>PerformanceLogger::eachLog()</code>) en bewaren alleen de getallen, dus ook een dag met honderdduizenden requests telt helemaal mee en past in het geheugen.</p>
    <p>De kaart <span class="cma-tool__em">Cache prestaties</span> op het dashboard toont de tellers van APCu zelf (<code>Cache::getStatus()</code>, <code>apcu</code>: treffers, missers en sinds wanneer), van het php-proces dat de kaart vulde. Ze beginnen opnieuw als dat proces herstart of de cache geleegd wordt. <code>Cache::getStats()</code> telt alleen het lopende request. Rechts staan de vijf soorten die het vaakst niet in APCu stonden (<code>Cache::apcuMissers()</code>), met het aantal keer lezen erbij: veel misses op weinig keer lezen hoort bij een sleutel die steeds verandert of te kort bewaard wordt. Een soort is het begin van de sleutel (<code>Cache::sleutelVoorvoegsel()</code>), met alle formulieren samen: <code>CMA_form_template</code> is het bewaarde formulierscherm, <code>jfl_raw</code> en <code>jfl_legacy</code> de formulierdefinitie. Elk request telt zijn aantallen aan het eind op bij de tellers in APCu. Tests: <code>CacheTest</code>, <code>dashboard-cachemissers.test.js</code>.</p>
    <p>Cache per request: heeft het request de cache gebruikt, dan krijgt de faseregel <code>cache</code> met de opslag (<code>apcu</code>, <code>file</code>, <code>redis</code>, of <code>uit</code>), het aantal treffers en missers en het php-proces (<code>pid</code>), uit <code>Cache::requestStats()</code>. Wat uit het geheugen kwam (<code>Cache::snel()</code>, <code>geheugenLees()</code>), staat apart in <code>cache.geheugen</code> (treffers en missers) en heeft in <code>phaseCache()</code> een eigen regel <code>geheugen</code>. <code>PerformanceLogger::phaseCache($datum)</code> telt per opslag de requests, treffers, missers en het aantal verschillende processen, zonder de opdrachtregel (geplande taken); <code>phaseSummary()</code> geeft per pagina <code>cache_hits</code> en <code>cache_misses</code>. APCu is per proces: met veel processen (IIS FastCGI) en weinig treffers bewaart de cache niets tussen requests, en is de bestandsopslag (<code>CACHE_BACKEND=file</code>) beter.</p>
    <p>Uitrekenen: <code>php vendor/stenversonline/platform/scripts/perf_phases.php [JJJJ-MM-DD] [min-aantal]</code> (vanuit de siteroot) toont per pagina of actie het aantal, de mediaan en p90 van het totaal, de mediaan per fase en van <code>connect</code>, <code>query</code> en aantal queries. In code: <code>PerformanceLogger::phaseSummary($datum)</code>. Per pagina staat daarin ook <code>extern</code>: per host (of per naam die de site aan <code>extern()</code> geeft) in hoeveel requests hij voorkwam, het aantal aanroepen en de mediaan en p90 van de tijd per request, de host met de meeste tijd samen eerst. Zo is een vaste kost per request (bijvoorbeeld het openen van een Access-verbinding, zie <code>DB_PERSISTENT</code>) in <code>connect_ms</code> of in de fase <code>login</code> terug te vinden. Test: <code>PerformanceLoggerPhasesTest</code>.</p>

    <h2>Openstaande migraties: geteld bij het inloggen</h2>
    <p>De melding voor beheerders (<code>cma/bootstrap.inc</code>: de werkbalk, de kaart op het dashboard en het doorsturen hieronder) leest alleen het vlagbestand <code>migrations_pending.flag</code> (<code>App\Library\MigrationFlag</code>, met het aantal openstaande en het aantal nodige migraties): een bestandscontrole, geen database. Echt geteld wordt met <code>MigrationService::syncFlag()</code>, dat ook de schema-drift ziet (een kolom van een afgeronde <code>addColumn</code>-migratie die ontbreekt, een tabel- en kolomlookup per migratie): bij het inloggen (<code>SecurityHelper::startSession()</code>, dus met wachtwoord, e-mailcode, SSO en <span class="cma-tool__em">Inloggen als</span>), na elke uitvoer, op het migratiescherm en door de deploy (<code>cma/migrate.php</code>). Elke telling noteert het moment (<code>.cache/migraties_geteld</code>, <code>MigrationFlag::geteldOp()</code>), ook als er niets openstaat en de vlag weg is. Een pagina telt zelf alleen opnieuw als een migratieregister (dat van het platform of van de site) nieuwer is dan die telling, na een composer update of een nieuwe sitemigratie (<code>MigrationService::registersNieuwerDanTelling()</code>), of als de vlag onleesbaar is. Een database die buiten de CMA om wordt teruggezet, is dus pas bij de volgende login als drift zichtbaar; het migratiescherm toont het meteen. Tests: <code>MigratieTellingTest</code>, <code>MigrationFlagTest</code>.</p>
    <p>Staat er een <span class="cma-tool__strong">nodige</span> migratie open, dan gaat een beheerder die een gewoon CMA-scherm opent (GET, geen popup) eerst naar <span class="cma-tool__strong">Platform updates</span> (<code>MigrationService::doorverwijzingNaarMigraties()</code>): een database zonder de nieuwe kolommen of tabellen laat schermen anders halverwege falen (het dashboard meldt dan alleen <span class="cma-tool__em">Kan activiteit niet laden</span>), en de melding in de werkbalk ontbreekt op schermen zonder werkbalk, zoals het dashboard. Hij komt in de schil met de bovenbalk en een leeg menu (<code>main.php?page=tools.php&amp;tool=migrations&amp;bijwerken=1</code>; ook zonder <span class="cma-tool__em">Alle tools</span>); bovenaan zegt het scherm waarom, en als er niets nodigs meer openstaat, brengt <span class="cma-tool__em">Naar het dashboard</span> hem terug naar de CMA met menu. Staat het scherm in een iframe van de schil (kop <code>Sec-Fetch-Dest: iframe</code>), dan alleen de pagina zelf in dat iframe. Dat gebeurt één keer per sessie (cookie <code>CMA_MIGRATIES_GETOOND</code>), zodat een migratie die niet kan draaien de CMA niet blokkeert; daarna blijft de melding in de werkbalk. Niet doorgestuurd: de migratiepagina zelf, inloggen en uitloggen, <code>api/</code> en <code>*_api.php</code>, statische bestanden, wat de schil zelf ophaalt (<code>nomenu</code>, fetch), POST en popups. Test: <code>MigrationDoorverwijzingTest</code>.</p>
    <p><span class="cma-tool__strong">Nodig of kan wachten</span> (<code>MigrationService::isNodig()</code>): een migratie is nodig als de code van deze versie erop rekent. Dat zijn de wijzigingen die de opbouw van de database veranderen (<code>addColumn</code>, <code>dropColumn</code>, <code>renameTable</code>, <code>dropTable</code>, <code>createVersionTable</code>), en SQL of een script (<code>runSql</code>, <code>runSqlScript</code>, <code>runPhp</code>) waarin buiten het commentaar <code>CREATE</code>, <code>ALTER</code> of <code>DROP TABLE</code> staat, of een helper als <code>Database::addColumnPDO()</code>. Een kolom die na een eerdere uitvoer weer ontbreekt, en een script dat er niet is, tellen ook als nodig. Een index, gegevens, teksten of instellingen kunnen wachten: dan geen doorsturing, het dashboard zegt <span class="cma-tool__em">Platform update klaar</span> (in plaats van <span class="cma-tool__em">vereist</span>) en Platform updates toont <span class="cma-tool__em">Kan wachten</span> in plaats van <span class="cma-tool__em">Nodig</span>. Ook de banner op de front-end van een site (<code>App\Library\MigrationFlag::bannerHtml()</code>, uit het vlagbestand <code>migrations_pending.flag</code>, dat het aantal open en het aantal nodige migraties bewaart) zegt dan <span class="cma-tool__em">Er staan migraties klaar</span> in plaats van <span class="cma-tool__em">Er zijn migraties vereist</span>. Een optionele wijziging telt niet mee. Mist de herkenning iets, bijvoorbeeld een configbestand dat de code leest zonder terugval, zet dan <code>"nodig": true</code> bij de migratie in het register; <code>"nodig": false</code> zegt het omgekeerde.</p>

    <h2>Migratie-controle banner</h2>
    <p><code>cma/bootstrap.inc</code> doet bij elke admin-request een check op pending migrations. Resultaat surfacet boven de toolbar als rode banner als de check fataalde. PHP-error-log levert dan de details onder <code>[MigrationService]</code>.</p>

    <h2>Retentie</h2>
    <ul>
        <li>Application log: <code>APP_LOG_RETENTION_DAYS</code> dagen (default 30), performance log <code>PERF_LOG_RETENTION_DAYS</code> (7), debug-/browserlog <code>DEBUG_LOG_RETENTION_DAYS</code> (7) — alle drie opgeruimd door "Logs opruimen" in de logreader (<code>api/log.php?action=cleanup</code>); een expliciete <code>?days=</code> geldt dan voor alle drie. Lezen en opruimen via <code>api/log.php</code> (<code>action=summary</code>, <code>read</code>, <code>debug</code>, <code>cleanup</code>) mag alleen een beheerder van de CMA; regels schrijven (POST) kan elke pagina van de site, zonder CORS voor een andere herkomst.</li>
        <li>404-log: <code>NOTFOUND_LOG_RETENTION_DAYS</code> dagen (60), opgeruimd na het dagelijkse 404-overzicht — dus alleen met <code>NOTFOUND_MAIL_ENABLED</code> aan. E-mail log: <code>EMAIL_LOG_RETENTION_DAYS</code> (30), bij elke tiende insert.</li>
        <li>PHP error log: <code>ERROR_LOG_RETENTION_DAYS</code> dagen (default 7), instelbaar via Beheerstools → Systeeminstellingen.</li>
        <li>Deploy-log: het platform doet niks automatisch. Alle termijnen staan op Beheerstools → Systeeminstellingen, groep Logs &amp; retentie.</li>
    </ul>
    <p>Wijst <code>php.ini</code>'s <code>error_log</code> rechtstreeks naar één vast bestand, dan geldt de dagrotatie hierboven daar
       niet voor: dat bestand groeit onbeperkt door. De check bovenaan deze pagina meldt dat apart.</p>

    <h2>Meldingen per e-mail</h2>
    <p>Twee logs kunnen zichzelf melden. Beide staan standaard uit en worden aangezet via <a href="tools_settings.php" target="_top">Beheerstools → Systeeminstellingen</a>, groep <span class="cma-tool__strong">Meldingen per e-mail</span>; de check bovenaan deze pagina laat zien wat er op deze site actief is.</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-200">Melding</th><th class="docs-kol-260">Instelling</th><th>Wanneer en wat</th></tr></thead>
        <tbody>
            <tr><td>Fout (500)</td><td><code>ERROR_MAIL_ENABLED</code> + <code>ERROR_MAIL_TO</code></td><td><code>ErrorHandler</code> mailt direct bij elke niet-afgevangen exception of fatal error: melding, bestand en regel, URL, verwijzing, IP, browser en stack trace. Dezelfde fout (klasse, melding, bestand, regel) gaat hoogstens één keer per uur de deur uit — het markerbestand per fout staat in <code>.logs/phperrors/mailed/</code>. Een mailfout vervangt nooit de foutpagina; die landt als regel in de PHP error log. Met <code>ERROR_MAIL_BUNDEL</code> aan gaat deze mail niet meer (zie de volgende regel).</td></tr>
            <tr><td>Foutenoverzicht per dag</td><td><code>ERROR_MAIL_BUNDEL</code> + <code>ERROR_MAIL_TO</code>, bcc <code>ERROR_MAIL_BCC</code></td><td><code>App\Library\ErrorDigest</code>: geen mail per fout (ook niet de meldingen van <code>Error::report()</code>, die schrijft dan een regel <code>[FOUTMELDING]</code> in de PHP error log), maar één mail per dag met de PHP error log en de JavaScript-fouten (<code>tblCMAJavascriptErrors</code>) van die dag, per melding geteld (cijfers in de melding tellen niet: dezelfde notice met een ander id is één regel), met de eerste en laatste tijd, ingedeeld in fouten, waarschuwingen, verouderd/notice en logregels van de site, hoogstens 40 per soort. Verstuurd door <code>cma/foutenoverzicht.php</code> (alleen de opdrachtregel; <code>--dag=JJJJ-MM-DD</code>, <code>--opnieuw</code>), dat een site als geplande taak om 23:59 draait. Het markerbestand <code>foutenoverzicht_&lt;dag&gt;.sent</code> naast de foutlog claimt de dag vóór het versturen; mislukt het versturen, dan gaat het weg. Vangnet: tikt de klok niet, dan verstuurt de eerste aanvraag na middernacht het overzicht van gisteren (bij shutdown).</td></tr>
            <tr><td>404-overzicht</td><td><code>NOTFOUND_MAIL_ENABLED</code> + <code>NOTFOUND_MAIL_TO</code></td><td><code>NotFoundDigest</code> mailt één keer per dag, bij het eerste gebootstrapte request na middernacht, de 404-log van gisteren: totaal, hoeveel daarvan hackpogingen en genegeerde paden waren (volgens <code>data/notfound_lists.json</code>), het aandeel zoekmachines en scanners (op user-agent), en de dertig meest gemiste paden met een verwijzende pagina. Het markerbestand <code>.logs/404/digest_&lt;datum&gt;.sent</code> claimt de dag vóór het versturen, zodat gelijktijdige requests niet dubbel mailen. De mail zelf gaat bij shutdown de deur uit, dus de pagina die hem triggert wacht niet op SMTP.</td></tr>
        </tbody>
    </table>
    <p>Beide gebruiken de gewone <code>Email</code>-klasse en dus de SMTP-instellingen van de site (<a href="documentation.php?topic=mail">Mail-configuratie</a>). In de O-omgeving simuleert die klasse en gaat er niets de deur uit.</p>
    <p>De foutmail dekt ook mislukte queries: een <code>Database</code>-helper die faalt gooit een <code>DatabaseException</code> (zie <a href="documentation.php?topic=database">Database &amp; RecordSet</a>), en een gevangen bijzaak-fout die via <code>ErrorHandler::report()</code> loopt wordt op dezelfde manier gelogd en gemaild. Een ingelogde beheerder ziet beide bovendien als toast op elke CMA-pagina en, na een save, als waarschuwing naast "Record opgeslagen".</p>

    <h2>Een groeiende error-log is een prestatieprobleem</h2>
    <p>Elke notice is een schrijfactie naar schijf. Een pagina die er per render honderden produceert &mdash; een lus over
       records waarin één veldnaam niet klopt, bijvoorbeeld &mdash; betaalt dat in I/O, en onder gelijktijdige requests loopt
       dat op tot time-outs en 500's. De inhoud is dus geen ruis maar de aanwijzing.</p>
    <table class="listtable">
        <tr><th>Symptoom</th><th>Oorzaak</th><th>Oplossing</th></tr>
        <tr>
            <td>Eén pagina is traag of geeft wisselend een 500, terwijl de query's snel zijn</td>
            <td>Herhaalde <code>Undefined property</code>- of <code>Undefined array key</code>-notices per record. In PHP zijn
                property-namen en array-sleutels <span class="cma-tool__strong">hoofdlettergevoelig</span> (methodenamen niet),
                dus <code>$obj-&gt;FooId</code> en <code>$obj-&gt;FooID</code> zijn twee verschillende velden. Uit een
                case-insensitive taal overgezette code raakt zo stil ontkoppeld: de lezer krijgt <code>null</code> en de
                bijbehorende functionaliteit valt uit.</td>
            <td>Meet de groei van de log over één request (<code>filesize</code> ervoor en erna). Staat er dezelfde notice
                honderden keren in, breng dan schrijver en lezers op één schrijfwijze en declareer de property op de klasse.
                Let op de cascade: hernoemen breekt lezers die de oude schrijfwijze gebruikten &mdash; controleer de log
                opnieuw ná de wijziging.</td>
        </tr>
    </table>

    <h2>Debug-mode aan/uit</h2>
    <p>Per gebruiker via <a href="tools_settings.php" target="_top">Beheerstools → Systeeminstellingen</a>, groep <span class="cma-tool__strong">Ontwikkelaar (alleen voor jou)</span> → Console logging (naast de debug-overlay en de SQL-drempelwaarde voor de logreader). Schrijft cookie <code>cma_debug_mode</code> (<code>J</code>/<code>N</code>). Beïnvloedt libLog's console-output en server-logging-niveau. De voorkeurenpagina kent geen opslaan-knop: elke wijziging wordt meteen weggeschreven, de spinner in de werkbalk draait zolang dat loopt. Voor de hele site tegelijk (<code>CMA_DEBUG</code>, <code>FORCE_DEBUG</code>) is er Beheerstools → Systeeminstellingen, groep <span class="cma-tool__strong">Foutweergave</span>.</p>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=deployment">Deployment</a> (deploy.log specifiek), <a href="documentation.php?topic=backups">Backups</a> (backup-failures landen in php_errors.log).
    </div>
    <?php
}

function render_doc_security(): void
{
    ?>
    <h1>Beveiliging</h1>
    <p class="docs-meta">Wat het platform afdwingt en waar jij als beheerder op moet letten.</p>
    <p>Scanners die naar <code>/wp-login.php</code> of <code>/.env</code> zoeken, tel je als hackpoging en het IP wordt boven een drempel tijdelijk geblokkeerd: zie <a href="documentation.php?topic=hack_attempts">Hackpogingen &amp; IP-blokkades</a>.</p>
    <p>Cookie- en sessiebeleid staat op Beheerstools → Systeeminstellingen, groep <span class="cma-tool__strong">Sessie &amp; login</span>: levensduur, secure-vlag en SameSite van de sessiecookie, hoe lang de inlogcookies geldig blijven, de secure-vlag van alle cookies die het CMA zet (<code>COOKIE_SECURE</code> — zet aan op https), en de IP-controle bij inloggen. De namen van de inlogcookies (<code>CMAU</code>, <code>CMAG</code>, …) zijn constanten in <code>SecurityHelper</code>; twee CMA's op één domein delen ze, dus draai die op verschillende domeinen.</p>
    <p><span class="cma-tool__strong">IP-adres van de bezoeker.</span> Achter Cloudflare lezen <code>Request::ip()</code> en de IP-controle bij inloggen (<code>login.php</code>) de header <code>CF-Connecting-IP</code>, mits die een geldig IP-adres bevat. Zonder die header geldt de gewone methode (<code>REMOTE_HOST</code> bij het inloggen). Zet het op de server alleen verkeer van de Cloudflare-adressen open: wie de server rechtstreeks bereikt, kan de header zelf meesturen en zo de IP-controle ontlopen. Het hackblokkeren en de 404-log blijven <code>REMOTE_ADDR</code> gebruiken.</p>
    <p><span class="cma-tool__strong">Ingelogd of niet</span> bepaalt alleen <code>SecurityHelper</code>: <code>isLoggedIn()</code> (CMAU + CMAG tegen de database) en <code>getCurrentUserId()</code>, dat zonder geldige sessie <code>''</code> geeft. De inlogcookies worden nergens anders gelezen of gezet: <code>startSession()</code> / <code>endSession()</code> voor in- en uitloggen, <code>hasSessionCookie()</code> alleen om op de inlogpagina een verlopen cookie op te ruimen, <code>getOriginalUserId()</code> / <code>setOriginalUserId()</code> voor &ldquo;Inloggen als&rdquo;. De poort in <code>bootstrap.inc</code> vraagt <code>isLoggedIn()</code>; <code>details_getdata.php</code> (keuzelijsten) controleert het ook zelf en geeft zonder sessie JSON met 401. Bewaakt door <code>tests/CmaLoginControleTest.php</code>, dat ook faalt zodra ergens buiten <code>SecurityHelper</code> een inlogcookie wordt gelezen.</p>

    <h2>Secrets management</h2>
    <ul>
        <li><span class="cma-tool__strong">DEPLOY_SECRET</span> — leeft alleen in <code>.env</code>. Webhook-validatie via HMAC-SHA256; bytestream-vergelijking via <code>hash_equals()</code> (timing-safe). Roteer eens per kwartaal of bij staff-wissel.</li>
        <li><span class="cma-tool__strong">LLM_KEY / OCR_VISION_KEY</span> — Anthropic-API keys. <code>App\Library\Llm::anthropicFallbackKey()</code> leest in volgorde: <code>LLM_KEY</code> → <code>OCR_VISION_KEY</code> (als <code>OCR_VISION_PROVIDER=anthropic</code> of unset). Op de LLM-status pagina worden ze gemaskeerd weergegeven (<code>sk-ant-…XyZ</code>).</li>
        <li><span class="cma-tool__strong">Mail credentials</span> — <code>mail_password</code> in <code>app.php</code> (NIET in git: <code>app.php</code> is een template-bestand dat per-site bestaat).</li>
        <li><span class="cma-tool__strong">global.asa.php</span> — legacy locatie voor secrets; ook template-bestand, ook NIET in git.</li>
    </ul>
    <p>Het platform's repo zelf bevat geen secrets — alleen <code>.env.example</code> en <code>app.php.template</code> als skeleton.</p>

    <h2>web.config: hidden segments</h2>
    <p>De site-root <code>web.config</code> blokkeert direct-access op gevoelige bestanden via <code>&lt;hiddenSegments&gt;</code>:</p>
    <ul>
        <li><code>.env</code> — alle environment files.</li>
        <li><code>.app_started</code> — vlag dat <code>Application_OnStart()</code> heeft gedraaid (op T/A/P één keer per applicatieleven; met APCu staat de vlag ook daar). Verwijder het bestand om de cache te legen en de start opnieuw te laten draaien. Kan het niet worden geschreven (siteroot alleen-lezen), dan houdt APCu de vlag alleen en werkt die reset niet.</li>
        <li><code>composer.json</code> — voorkomt lekken van dependency-config.</li>
        <li><code>composer.lock</code> — zelfde reden.</li>
    </ul>
    <p>Voeg toe als je andere paden ook wilt afschermen (b.v. <code>.git/</code> als die per ongeluk in webroot landde).</p>

    <h2>Gemaskeerde geheimen op de diagnostiek-schermen</h2>
    <p>De <span class="cma-tool__strong">Applicatie instellingen</span>-tab op <a href="tools_serverinfo.php" target="_top">Server informatie</a> maskeert gevoelige waarden — dat geldt voor <span class="cma-tool__strong">zowel</span> de Applicatie- als de Server-instellingen (<code>$_SERVER</code>) tabel. Instellingen waarvan de naam matcht op <code>password</code>, <code>secret</code>, <code>token</code>, <code>api_key</code>/<code>apikey</code>, <code>access_key</code>, <code>*_key</code>, <code>credential</code>, <code>client_id</code>, <code>oauth</code>, <code>pipeline</code>, <code>authorization</code>, <code>php_auth</code>, <code>cookie</code> e.d. — óf waarvan de <span class="cma-tool__strong">waarde</span> eruitziet als een token/PAT (GitHub <code>ghp_…</code>/<code>github_pat_…</code>, <code>sk-…</code>, AWS <code>AKIA…</code>, Google <code>AIza…</code>, of een <code>user:pass@host</code>-URL) — tonen alleen de eerste 3 tekens gevolgd door sterretjes, met een slot-icoon (<span class="lnr lnr-lock"></span>) en het label &laquo;verborgen&raquo;. Zo is <span class="cma-tool__strong">verborgen-om-veiligheidsredenen</span> zichtbaar anders dan <code>(niet ingesteld)</code> (waarde daadwerkelijk leeg). De maskering gebeurt bij het renderen; de volledige waarde verlaat de server niet.</p>

    <h2>Herkomstcontrole op schrijvende requests (CSRF)</h2>
    <p>Naast <code>SameSite=Lax</code> controleert <code>Cma\OriginGuard</code> (aangeroepen in <code>cma/bootstrap.inc</code>, vóór de login-controle) dat een <code>POST</code>, <code>PUT</code>, <code>PATCH</code> of <code>DELETE</code> van de eigen site komt. Een browser stuurt bij een cross-site POST altijd een <code>Origin</code> mee en een aanvaller kan die niet weglaten of vervalsen. De regels:</p>
    <ul>
        <li><code>GET</code>, <code>HEAD</code> en <code>OPTIONS</code> worden nooit gecontroleerd.</li>
        <li><code>Origin</code> (of zonder Origin de <code>Referer</code>) moet dezelfde host en poort zijn als het request, of in <code>CSRF_TRUSTED_ORIGINS</code> staan. <code>Origin: null</code> en <code>Sec-Fetch-Site: cross-site</code> zijn een schending.</li>
        <li><span class="cma-tool__strong">Geen Origin en geen Referer: toegestaan.</span> Dat is geen browser-CSRF (een browser laat bij een POST nooit allebei weg); curl, Cypress <code>cy.request</code>, de endpoint-tester en server-naar-server sturen ze niet. Een aanvaller kan een browser niet dwingen ze allebei weg te laten.</li>
        <li><code>sso_callback.php</code> (de IdP stuurt de gebruiker terug) en <code>minify.php</code> zijn uitgezonderd.</li>
    </ul>
    <p>Instelling <code>CSRF_ORIGIN_CHECK</code> (Systeeminstellingen, groep Sessie &amp; login): <code>off</code>, <code>report</code> (<span class="cma-tool__strong">standaard</span>: het request gaat door, de schending komt als <code>[OriginGuard]</code> in de PHP-errorlog) of <code>on</code> (403, JSON voor <code>/api/</code>). Zet een site eerst een tijd op <code>report</code> en kijk of er schendingen van eigen pagina's in staan (bv. een proxy die de host herschrijft: zet die dan in <code>CSRF_TRUSTED_ORIGINS</code>) voor je <code>on</code> kiest. Test: <code>OriginGuardTest</code>.</p>

    <h2>Pagina's zonder inloggen en de testsleutel</h2>
    <p><code>cma/bootstrap.inc</code> laat elke pagina van de CMA eerst langs de logincontrole (<code>SecurityHelper::isLoggedIn()</code>). Zonder inloggen zijn alleen bereikbaar: het inloggen zelf (<code>login.php</code>, <code>default.php</code>, <code>logout.php</code>, <code>blank.php</code>, <code>sso_login.php</code>, <code>sso_callback.php</code>), <code>minify.php</code> en de opdrachtregel (migraties). De uitzondering gaat op het pad van het verzoek (<code>LoginUitzondering</code>), nooit op de querystring of op een woord in de naam.</p>
    <ul>
        <li><span class="cma-tool__strong">De testsleutel</span> (header <code>X-CMA-Test-Token</code>) laat de endpoint-tester als beheerder binnen. Hij bestaat alleen op ontwikkeling, lokaal en test, en alleen als <code>CMA_TEST_TOKEN</code> in de <code>.env</code> een eigen waarde heeft; er is geen standaardwaarde in de broncode. Zonder gebruiker in <code>tblUsers</code> gaat het verzoek gewoon langs de logincontrole.</li>
        <li><span class="cma-tool__strong">De lijst met URL's van de endpoint-tester</span> (<code>?llm=Y</code>) is voor een beheerder; de tester zelf voor een developer.</li>
        <li><span class="cma-tool__strong"><code>api/log.php</code></span>: regels schrijven kan elke pagina, lezen en opruimen alleen een beheerder (zie Logging).</li>
    </ul>

    <h2>Wachtwoorden</h2>
    <p>Een wachtwoord van de CMA (<code>tblUsers.userPassword</code>) staat nooit als tekst in de database. Alles wat een wachtwoord maakt of controleert, gaat via <code>Cma\Wachtwoord</code>: inloggen, <span class="cma-tool__em">Wachtwoord wijzigen</span> (<code>api/change-password.php</code>), <span class="cma-tool__em">Wachtwoord resetten</span> (<code>api/user_actions.php</code>) en het gebruikersformulier.</p>
    <ul>
        <li><span class="cma-tool__strong">Hash met een sleutel.</span> Eerst een HMAC-SHA256 met <code>CMA_WACHTWOORD_SLEUTEL</code> uit de <code>.env</code>, daarna <code>password_hash()</code>. Wie alleen de database heeft (een kopie, een back-up), kan zonder die sleutel niets uitproberen. Migratie 9.31.0 maakt de sleutel per site aan (willekeurig) en laat een bestaande sleutel altijd staan. <span class="cma-tool__strong">Niet wijzigen of kwijtraken</span>: met een andere sleutel klopt geen enkel wachtwoord meer. Een users-database van een andere omgeving werkt daarom alleen met de sleutel van die omgeving.</li>
        <li><span class="cma-tool__strong">Hoofdlettergevoelig.</span> Een wachtwoord in tekst van vóór de migratie werd hoofdletterongevoelig vergeleken; de migratie maakt er een hash van de kleine letters van (<code>k1$</code>). Bij de eerstvolgende goede login wordt dat een hash van precies wat er getypt is (<code>h1$</code>), en vanaf dan telt de hoofdletter.</li>
        <li><span class="cma-tool__strong">Geen wachtwoord, geen login.</span> Een gebruiker zonder wachtwoord (SSO, inlogcode) kan niet met een leeg wachtwoord inloggen.</li>
        <li><span class="cma-tool__strong">Inloggegevens vergeten</span> stuurt een inlogcode naar het e-mailadres van de gebruiker (<code>LoginCodeService</code>, dezelfde code als bij een SSO die down is). Eerst het e-mailadres (<code>type=email</code>; een ongeldig adres houden <code>form_valid()</code> en de server tegen), daarna staat alleen de code in beeld: zes vakjes (<code>lib-code</code>) en <span class="cma-tool__em">Inloggen met code</span>, ook na een foute code. <span class="cma-tool__em">Nieuwe code aanvragen</span> gaat terug naar het e-mailadres, ingevuld met het adres van de aanvraag. Na inloggen met de code komt de gebruiker op <span class="cma-tool__em">Wachtwoord instellen</span> (<code>password.php</code>): zonder het oude wachtwoord, want dat kent hij niet; het venster <span class="cma-tool__em">Wachtwoord wijzigen</span> onder de naam doet dan hetzelfde. Dat mag tot <code>GELDIG_MIN</code> minuten na de code, één keer; daarna vervalt de code. Het scherm zegt nooit of een adres bekend is. Bij verplichte SSO is er geen "vergeten".</li>
        <li><span class="cma-tool__strong">Inloggen met naam of e-mailadres.</span> Het veld heet <span class="cma-tool__em">E-mailadres</span>; de login zoekt eerst op de gebruikersnaam (<code>userLogin</code>), en bij een adres met een @ daarna op <code>userEMail</code>, met dezelfde opzoeking als de inlogcode (<code>LoginCodeService::zoekGebruiker</code>).</li>
        <li><span class="cma-tool__strong">Sterkte van een nieuw wachtwoord.</span> Een nieuw wachtwoord (<code>password.php</code>, het venster <span class="cma-tool__em">Wachtwoord wijzigen</span>, het gebruikersformulier) moet minstens de instelling <span class="cma-tool__em">Minimale sterkte wachtwoord</span> halen (<code>password_min_strength</code>, standaard matig; zwak = geen eis). In het scherm toont <code>lib-password-strength</code> de sterkte onder het veld en houdt een te zwak wachtwoord tegen; de server controleert hetzelfde met <code>App\Library\WachtwoordSterkte::haalt()</code> (<code>api/change-password.php</code>, <code>form_api.php</code>). De regels staan in de storybook; <code>cma/tests/fixtures/wachtwoordsterkte.json</code> houdt de browser en de server gelijk. Een bestaand wachtwoord blijft werken, ook als het zwakker is; een site gebruikt dezelfde component en klasse voor zijn eigen wachtwoordschermen.</li>
        <li><span class="cma-tool__strong">Inlogcodes voor eigen accounts van een site</span> (bijvoorbeeld deelnemers): <code>LoginCodeService::geefCode($rij, 'data', 'tblDeelnemers')</code> legt een code vast en geeft hem terug om te mailen (<code>null</code> als de vorige korter dan <code>HERZEND_SEC</code> geleden is), <code>verbruikCode($rij, $code, $reden, 'data', 'tblDeelnemers')</code> controleert hem. Geldigheid en aantal pogingen zijn dezelfde als bij het CMA. De tabel heeft de kolommen <code>ID</code>, <code>login_code_hash</code>, <code>login_code_verstuurd</code>, <code>login_code_gebruikt</code> en <code>login_code_fout</code>; het account opzoeken en mailen doet de site.</li>
        <li><span class="cma-tool__strong">Wachtwoord resetten</span> (beheerder) geeft een tijdelijk wachtwoord van 12 willekeurige tekens, één keer in beeld.</li>
        <li><span class="cma-tool__strong">Geen accounts met een bekend wachtwoord.</span> De laatste administrator of developer kan niet verwijderd of omlaag gezet worden; het inlogscherm en het gebruikersformulier maken zelf nooit een account aan. Een IP-beperking (<code>cma_ip_protect</code>) geldt voor elke naam.</li>
        <li><span class="cma-tool__strong">De eerste beheerder van een nieuwe site</span> maak je op de server, na de migraties:
            <pre>php cma/eerste_beheerder.php &lt;inlognaam&gt; &lt;e-mailadres&gt;</pre>
            Dat maakt een developer met dit e-mailadres en een willekeurig wachtwoord dat niemand kent. Hij logt in via <span class="cma-tool__em">Inloggegevens vergeten?</span> (inlogcode per e-mail), stelt zijn wachtwoord in en maakt daarna de andere gebruikers aan in het formulier Gebruikers. Met SSO logt hij in met een account met hetzelfde e-mailadres of dezelfde inlognaam. De opdracht werkt alleen op de opdrachtregel (via de webserver een 404), weigert een inlognaam of e-mailadres dat al bestaat en een waarde die niet in de kolom past (Access kapt anders stil af; <code>userLogin</code> is vaak 20 tekens).</li>
        <li>De sessie-GUID (<code>userGUID</code>) komt uit <code>random_bytes()</code> (<code>App\Library\Str::guid()</code>).</li>
    </ul>
    <p>Test: <code>WachtwoordTest</code>, <code>LoginCodeServiceTest</code>.</p>

    <h2>Sessie-cookies</h2>
    <p>Productie hoort <code>session.cookie_secure = 1</code> te hebben in <code>php.ini</code> (cookies alleen over HTTPS verzonden). De <a href="tools_serverinfo.php" target="_top">Omgeving-tab</a> toont de huidige waarde — als die op productie <code>Uit</code> staat, fix dat eerst.</p>
    <p>Andere session-hardening:</p>
    <ul>
        <li><code>session.cookie_httponly = 1</code> — JS kan de cookie niet lezen.</li>
        <li><code>session.cookie_samesite = Lax</code> — CSRF mitigatie zonder same-origin requests te breken.</li>
        <li><code>session.use_strict_mode = 1</code> — voorkomt session-fixation.</li>
    </ul>

    <h2>File-upload restricties</h2>
    <p>De file-browser wizard (<code>cma/wizards/file-browser.php</code>) blokkeert uploads met deze extensies:</p>
    <p><code>php, phtml, phar, php3, php4, php5, php7, asp, aspx, jsp, sh, cgi, pl, exe, bat, cmd, com, htaccess, htpasswd</code></p>
    <p>De check draait op de FINAL filename (na sanitization + na een eventuele <code>targetName</code>-redirect), zodat een client-side "overschrijf het geselecteerde bestand met deze upload" actie niet om de check heen kan.</p>
    <p>Bij het opschonen van de bestandsnaam worden twee of meer punten na elkaar één punt (<code>verslag_def..docx</code> → <code>verslag_def.docx</code>): zo'n naam gaf bij openen een ongeldig-pad-fout. Dat geldt voor de file-browser, de uploadhandler voor bijsnijden (<code>imageupload_crop_upload_handler.php</code>) en <code>LibUpload</code>.</p>
    <p>Een geüpload bestand komt op zijn plek met <code>App\Library\Upload::store($tmp, $doel)</code>, niet met <code>move_uploaded_file()</code>. Onder Windows houdt een verplaatst bestand de rechten van de tijdelijke map van PHP; mag IUSR die niet lezen, dan geeft IIS een 401 op het bestand. <code>store()</code> kopieert (het bestand krijgt de rechten van de doelmap) en wist daarna het tijdelijke bestand; net als <code>move_uploaded_file()</code> neemt hij alleen een bestand dat PHP zelf via een HTTP-upload kreeg.</p>

    <p>De wizard <span class="cma-tool__em">Afbeelding invoegen</span> en het beeldveld (<code>cma/imageupload_crop.php</code>) plaatsen met <code>&lt;lib-uploader&gt;</code> naar <code>imageupload_crop_upload_handler.php</code>. Die handler laadt <code>bootstrap.inc</code> met <code>CMA_JSON_ENDPOINT</code>: alleen voor wie is ingelogd, en zonder login een 401 met JSON (geen doorverwijzing naar het inlogscherm). Een andere JSON-route buiten <code>/api/</code> doet hetzelfde. Het werkbeeld (stap 2) en de uitsnede (stap 3) maakt <code>App\Library\Image</code> (<code>resize()</code>, <code>cropAndResize()</code>), met de kwaliteit uit de instelling <code>image_crop_quality</code>.</p>

    <h2>Gebruikersniveau's</h2>
    <p><code>Cma\SecurityHelper</code> kent drie levels:</p>
    <table class="listtable">
        <thead><tr class="listheader"><th>Level</th><th>Constant</th><th>Toegang</th></tr></thead>
        <tbody>
            <tr><td>Gebruiker</td><td><code>LEVEL_USER</code> (0)</td><td>Reguliere CMA-functionaliteit conform menu-toegang.</td></tr>
            <tr><td>Administrator</td><td><code>LEVEL_ADMIN</code></td><td>Beheerstools, migrations, backup, alle tools die data raken.</td></tr>
            <tr><td>Developer</td><td><code>LEVEL_DEVELOPER</code></td><td>Alles + storybook, formulier-editor, dev-tools, env-switch, test-email.</td></tr>
        </tbody>
    </table>
    <p>Op het gebruikersformulier staan de groepen als vinkjes. Een groep zonder naam wordt daar niet getoond, tenzij de gebruiker er lid van is: dan staat hij er als <code>(naamloos, groep &lt;id&gt;)</code>. Alleen zichtbare vinkjes worden opgeslagen, dus een verborgen lidmaatschap zou bij opslaan stil verdwijnen. Geef de groep een naam of haal het lidmaatschap bewust weg.</p>
    <p>Gates: <code>SecurityHelper::isAdmin()</code> en <code>SecurityHelper::isDeveloper()</code>. Tools-pagina's beginnen typisch met:</p>
    <pre><code>if (!SecurityHelper::isAdmin()) {
    echo '&lt;lib-message type="error"&gt;Geen toegang&lt;/lib-message&gt;';
    exit;
}</code></pre>

    <h2>Autorisatie per formulier (API-endpoints)</h2>
    <p>Naast de globale login-gate (bootstrap geeft een 401 voor API's zonder sessie) dwingen de
    formulier-endpoints per-formulier autorisatie af via
    <code>SecurityHelper::currentUserFormRights($formId, $formName)</code> (menu-/groepsrechten,
    subforms vallen terug op het parent-formulier; admins krijgen <code>ACCESS_FULL_BEHEER</code>):</p>
    <table class="listtable">
        <thead><tr class="listheader"><th>Endpoint</th><th>Lezen</th><th>Schrijven/verwijderen</th></tr></thead>
        <tbody>
            <tr><td><code>cma/api/form_list.php</code></td><td>&ge; <code>ACCESS_READ</code></td><td>—</td></tr>
            <tr><td><code>cma/api/form_subform.php</code></td><td>&ge; <code>ACCESS_READ</code></td><td>—</td></tr>
            <tr><td><code>cma/api/form_record.php</code></td><td>&ge; <code>ACCESS_READ</code> (GET)</td><td>&ge; <code>ACCESS_FULL</code> (POST/DELETE)</td></tr>
        </tbody>
    </table>
    <p>Onvoldoende rechten geeft een HTTP 403 met <code>{"success": false, "error": "Geen toegang tot dit formulier"}</code>.
    Leesrechten (readonly) volstaan dus voor lijst- en record-GETs; mutaties vereisen volledige toegang.</p>
    <p>Ook de bewerk-affordances volgen (add/edit/delete-knoppen en inline switches) op
    JSON-formulierlijsten en config-subforms dezelfde rechten (&ge; <code>ACCESS_FULL</code>) in plaats van
    admin-only, en geldt voor formulieren zónder <code>sourceFormId</code> (config-/systeemformulieren)
    een rechten-check op de formuliernaam in plaats van een harde admin-eis.</p>

    <h2>CSRF</h2>
    <p>POST-endpoints in <code>cma/api/*</code> en <code>cma/form_api.php</code> krijgen automatisch een CSRF-token via de form-controller (verzonden in een hidden field). Custom POST-handlers moeten het token valideren met de form-helper voordat ze een mutation uitvoeren.</p>

    <h2>SQL-injection</h2>
    <p>Twee patronen:</p>
    <ul>
        <li><span class="cma-tool__strong">Prepared statements</span> — <code>Database::executeQuery($sql, ['param' =&gt; $value])</code>. PDO bindt de waardes. Voorkeur voor alles wat user-input bevat.</li>
        <li><span class="cma-tool__strong">SQL-helpers</span> — <code>SQL::postString($v)</code>, <code>SQL::postNumber($v)</code> escapen oude ASP-stijl. Acceptabel in legacy code; nieuw werk gebruikt prepared statements.</li>
    </ul>

    <h2>Audit-trail</h2>
    <p>Mutaties door beheerders (formulier-saves, deletes) loggen naar <code>tblCMAMonitoring</code> via <code>FormDataProvider::logMonitoring()</code>, alleen als <code>cma_monitoring</code> aanstaat. Zichtbaar in het <a href="form.php?form=cmamonitoring" target="_top">CMA Monitoring</a>-formulier en in "Recente activiteit" op het dashboard — wie deed wat wanneer.</p>
    <p>Onder de changelog zet <code>logMonitoring()</code> een <code>&lt;div&gt;</code> met een deep link naar het record zelf, in de schone vorm die de CMA vandaag routeert: <code>&lt;domein&gt;&lt;base_path&gt;cma/form/&lt;form&gt;/&lt;id&gt;</code>. Bij een <code>delete</code> blijft de link weg &mdash; er valt niets meer te openen. Zie <a href="documentation.php?topic=routing">URL-routing</a> voor het contract en voor wat er met oudere links in bestaande regels gebeurt.</p>
    <p>Elke regel bewaart het formulier twee keer: <code>Form</code> is de handle waarmee het wordt aangeroepen (<code>_menus</code>), <code>Formname</code> de titel zoals die bij het schrijven gold (<code>Menu's</code>). <span class="cma-tool__strong">Toon de titel</span>, niet de handle — die laatste komt nergens in de interface voor en zegt een lezer niets. Het dashboard doet dat via <code>monitoringFormTitle()</code> in <code>cma/api/dashboard_stats.php</code> (opgeslagen titel &rarr; titel uit de definitie &rarr; handle); de lijstkolom "Formulier" van het monitoring-formulier staat om dezelfde reden op <code>Formname</code>.</p>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=installation">Installatie</a> (file-rechten), <a href="documentation.php?topic=environment">Omgeving &amp; .env</a> (waar secrets leven), <a href="documentation.php?topic=iis_config">IIS-configuratie</a> (hiddenSegments + securityheaders).
    </div>
    <?php
}

function render_doc_hack_attempts(): void
{
    ?>
    <h1>Hackpogingen &amp; IP-blokkades</h1>
    <p class="docs-meta">Scanners en bekende misses apart houden van echte kapotte links, en een IP dat blijft scannen tijdelijk buitensluiten.</p>

    <?php
    cma_doc_render_check_table('Hackpogingen — live check op deze site', cma_doc_run_checks([
        'cma_doc_check_hackguard_404',
        'cma_doc_check_hack_list',
        'cma_doc_check_hack_files_writable',
    ]));
    ?>

    <h2>Waarom</h2>
    <p>De 404-log mengt drie soorten misses:</p>
    <ul>
        <li><span class="cma-tool__strong">Kapotte links</span>: een pagina of bestand dat er hoort te zijn. Die wil je repareren.</li>
        <li><span class="cma-tool__strong">Hackpogingen</span>: scanners die naar <code>/wp-login.php</code>, <code>/.env</code> of <code>/phpmyadmin/</code> zoeken. Niets aan te repareren; wel een reden om dat IP buiten te sluiten.</li>
        <li><span class="cma-tool__strong">Bekende misses</span>: een oude link in een externe nieuwsbrief, een bestand dat bewust weg is. Het najagen niet waard.</li>
    </ul>
    <p>Alleen de eerste soort hoort in <span class="cma-tool__strong">Meest gemiste URLs</span> op het dashboard en in het dagelijkse 404-overzicht. Daarvoor heeft elke site twee lijsten met patronen: de <span class="cma-tool__strong">hacklijst</span> en de lijst <span class="cma-tool__strong">genegeerde 404's</span>.</p>

    <h2>Patronen</h2>
    <ul>
        <li>Een patroon wordt vergeleken met het <span class="cma-tool__strong">pad</span> van de gevraagde URL: zonder querystring, zonder op hoofdletters te letten, en over het hele pad.</li>
        <li><code>*</code> staat voor willekeurige tekens. Zonder <code>*</code> is het één exact pad.</li>
        <li>Een volledige URL (<code>https://site.nl/xmlrpc.php</code>) wordt bij het opslaan teruggebracht tot zijn pad; een patroon zonder <code>/</code> of <code>*</code> vooraan krijgt een <code>/</code>.</li>
        <li>Dubbele schuine strepen tellen als één: <code>//wp-login.php</code> past bij <code>/wp-*</code>.</li>
        <li>Staat een pad op beide lijsten, dan telt het als hackpoging.</li>
        <li>De indeling gebeurt bij het lezen van de log, niet bij het loggen. Een patroon dat je vandaag toevoegt, deelt dus ook de regels van eerdere dagen opnieuw in.</li>
    </ul>
    <table class="listtable">
        <thead><tr class="listheader"><th>Patroon</th><th>Raakt</th><th>Raakt niet</th></tr></thead>
        <tbody>
            <tr><td><code>/wp-login.php</code></td><td><code>/wp-login.php</code>, <code>/WP-Login.php?x=1</code></td><td><code>/blog/wp-login.php</code></td></tr>
            <tr><td><code>/wp-*</code></td><td><code>/wp-admin/setup-config.php</code>, <code>/wp-content/x.php</code></td><td><code>/blog/wp-admin/</code></td></tr>
            <tr><td><code>*/wp-*</code></td><td><code>/wp-login.php</code>, <code>/blog/wp-admin/</code></td><td><code>/nieuws/wordpress.html</code></td></tr>
            <tr><td><code>*.env</code></td><td><code>/.env</code>, <code>/api/.env</code></td><td><code>/.env.bak</code></td></tr>
        </tbody>
    </table>
    <p>Een patroon dat al onder een breder patroon valt is overbodig: <code>/wp-*</code> dekt ook <code>/wp-login.php</code> en <code>/wp-admin*</code>. De standaardlijst en de migratie voegen zulke patronen daarom niet toe, ook niet als jouw eigen lijst het brede patroon al bevat.</p>
    <p>Houd patronen op de hacklijst nauw. Een te ruim patroon (<code>/admin*</code> op een site met een echte <code>/administratie</code>) telt gewone bezoekers die een kapotte link volgen als hackpoging, en blokkeert ze ook.</p>

    <h2>Werken in de logreader</h2>
    <p>Beheerstools → <span class="cma-tool__strong">Logbestanden lezen</span> → <span class="cma-tool__strong">404 Errors</span> (alleen voor developers). De log van de gekozen dag staat verdeeld over tabbladen:</p>
    <table class="listtable">
        <thead><tr class="listheader"><th>Tabblad</th><th>Inhoud</th></tr></thead>
        <tbody>
            <tr><td>Gemist</td><td>Echte misses: wat op geen van beide lijsten staat.</td></tr>
            <tr><td>Hackpogingen</td><td>Regels op de hacklijst, met een kolom IP.</td></tr>
            <tr><td>Genegeerd</td><td>Regels op de lijst genegeerde 404's.</td></tr>
            <tr><td>Patronen</td><td>Beide lijsten: patroon, wanneer en door wie toegevoegd. Hier voeg je patronen toe, wijzig je ze (potlood) en haal je ze weg (prullenbak).</td></tr>
            <tr><td>Blokkades</td><td>De IP's die nu een 403 krijgen: sinds, tot, aantal pogingen en de laatste URL. <span class="cma-tool__strong">Opheffen</span> beëindigt een blokkade direct.</td></tr>
        </tbody>
    </table>
    <p>Een gemiste URL zet je op een lijst vanuit het detailvenster (klik de regel aan): <span class="cma-tool__strong">Markeer als hackpoging</span> of <span class="cma-tool__strong">Negeren</span>. Het pad staat al ingevuld; maak er eerst een patroon van als dat beter past (<code>/wp-login.php</code> → <code>/wp-*</code>). Na opslaan laadt de pagina opnieuw, want de nieuwe regel kan elke regel van de dag van tabblad laten wisselen; een melding zegt hoeveel regels uit het hele 404-log van Gemist naar de lijst gaan (of terug, na wijzigen of verwijderen). Staat een regel al op een lijst, dan brengt <span class="cma-tool__strong">Patronen beheren</span> je naar het tabblad Patronen.</p>
    <p>Zonder de logreader kun je de lijsten ook beheren onder Beheerstools → <span class="cma-tool__strong">Beveiliging</span>: <span class="cma-tool__strong">Hack-URL's</span> (patronen toevoegen, wijzigen en weghalen; op een lege lijst ook <span class="cma-tool__strong">Standaardlijst toevoegen</span>, zie hieronder) en <span class="cma-tool__strong">Geblokkeerde IP's</span> (blokkade opheffen, of een IP handmatig voor een aantal minuten blokkeren). Beide gebruiken dezelfde API en dezelfde bestanden als de tabbladen Patronen en Blokkades.</p>
    <p>De hacklijst is standaard leeg, en zolang er geen patronen op staan wordt niemand automatisch geblokkeerd. <span class="cma-tool__strong">Standaardlijst toevoegen</span> zet gangbare aanvalspaden op de lijst (<code>NotFoundLists::DEFAULT_HACK</code>: WordPress, <code>*.env</code>, <code>/.git*</code>, phpMyAdmin en dergelijke). De knop is er alleen zolang de hacklijst twee patronen of minder bevat; bij meer geldt de lijst als gevuld en weigert ook de API (<code>action: defaults</code>) het. Migratie <code>9.9.1</code> voegt daarnaast de ontbrekende standaardpatronen toe aan een lijst die al gevuld is, zonder bestaande patronen, data of auteurs te wijzigen; opnieuw draaien voegt niets toe. De lijst bevat bewust geen losse <code>*.php</code> en geen <code>/.well-known*</code>. Controleer de lijst op paden die op jouw site wél bestaan, bijvoorbeeld <code>/wp-*</code> op een WordPress-site.</p>
    <p><span class="cma-tool__strong">404-analyse met AI.</span> Is er een LLM ingesteld (<a href="documentation.php?topic=llm">LLM</a>), dan staat op het scherm Hack-URL's de knop <span class="cma-tool__strong">Analyseer 404-log</span>. Die leest de laatste zeven dagen 404-log, laat de LLM de paden beoordelen die op geen enkele lijst staan, en toont voorstellen met reden, aantal en voorbeeldpaden. Alleen paden en aantallen gaan naar de LLM, zonder query, IP's of user agents; bij een gehoste provider verlaten ze dus wel de server. Een voorstel wordt pas een patroon als je op <span class="cma-tool__strong">Toevoegen</span> klikt. Voorstellen die niet een pad uit het log raken, al op de lijst staan, of vrijwel alles zouden vangen (minder dan vier tekens zonder <code>*</code>), worden weggefilterd (<code>App\Library\NotFoundAnalyzer</code>). De datum van de laatste geslaagde analyse staat in <code>data/notfound_analysis.json</code>; is die langer dan drie maanden geleden, of is er nog nooit een analyse gedraaid, dan toont het dashboard beheerders en developers een herinnering (alleen als een LLM is ingesteld en hackblokkade aan staat).</p>
    <p>Direct naar een tabblad: <code>tools.php?tool=logs&amp;log=404&amp;tab=hack</code> (ook <code>genegeerd</code>, <code>patronen</code> en <code>blokkades</code>).</p>

    <h2>Dashboard en dagelijks overzicht</h2>
    <ul>
        <li><span class="cma-tool__strong">Dashboard</span>, kaart "Pagina niet gevonden": de grafiek, de tellers <span class="cma-tool__strong">Vandaag</span> en <span class="cma-tool__strong">14 dagen</span> en de lijst Meest gemiste URLs tellen alleen echte misses. <span class="cma-tool__strong">Hackpogingen</span> staat als aparte teller ernaast en opent het tabblad Hackpogingen. Genegeerde 404's tellen nergens mee.</li>
        <li><span class="cma-tool__strong">Dagelijks 404-overzicht per mail</span> (<code>NOTFOUND_MAIL_ENABLED</code>, zie <a href="documentation.php?topic=logs">Logs &amp; monitoring</a>): het totaal blijft alles wat niet gevonden is, met "waarvan 12 hackpogingen en 3 genegeerd". Alleen de echte misses worden als pad opgesomd.</li>
    </ul>

    <h2>IP-blokkades</h2>
    <p>Een IP dat meer hackpogingen doet dan de drempel binnen het tijdvenster, krijgt op elke PHP-pagina een kale <code>403</code> met de tekst "Toegang tijdelijk geblokkeerd." en een <code>Retry-After</code>-header. Dat geldt voor de hele site, ook de CMA. De teller staat op de hit die de drempel overschrijdt: bij een drempel van 10 is de elfde poging binnen het venster de eerste 403. Een geblokkeerd verzoek komt niet meer in de 404-log.</p>
    <p>De server zelf wordt nooit geblokkeerd en zijn hits tellen niet mee: <code>127.0.0.1</code>, <code>::1</code> en het adres waarop de site antwoordt (<code>SERVER_ADDR</code>, op IIS <code>LOCAL_ADDR</code>). Zo blijven aanroepen vanaf de server zelf (deploy, health-checks) en een security-scan die op de server draait buiten de blokkade. Handmatig blokkeren van dat adres wordt geweigerd. Het adres is wat de server als eigen adres meldt: staat de site achter NAT of een proxy, dan is het publieke adres een ander en valt dat er niet onder.</p>
    <p>Verzoeken met een User-Agent die past bij een patroon van de instelling <code>HACK_BLOCK_EXEMPT_USER_AGENTS</code> (Systeeminstellingen → Beveiliging, komma-gescheiden, <code>*</code> = elke tekst, bijvoorbeeld <code>sec-audit*</code>) worden ook niet geteld of geblokkeerd, bedoeld voor een security-audit. De instelling is standaard leeg. Een User-Agent stelt de bezoeker zelf in: wie het patroon kent, kan de blokkade omzeilen. Houd het patroon geheim en maak de instelling weer leeg als de audit voorbij is.</p>
    <p>De blokkadeduur is oplopend: de eerste blokkade duurt de ingestelde blokkadeduur, en elke eerdere automatische blokkade van hetzelfde IP in de afgelopen zeven dagen verdubbelt dat (60, 120, 240, … minuten), tot maximaal zeven dagen. Een handmatige blokkade duurt precies het opgegeven aantal minuten en telt niet mee.</p>
    <p>Instellen via Beheerstools → Systeeminstellingen, groep <span class="cma-tool__strong">Beveiliging</span>:</p>
    <table class="listtable">
        <thead><tr class="listheader"><th>Variabele</th><th>Standaard</th><th>Nu op deze site</th><th>Betekenis</th></tr></thead>
        <tbody>
        <?php foreach (\App\Library\Settings::definitions() as $key => $def):
            if (strncmp($key, 'hack_block_', 11) !== 0) continue;
            $nu = \App\Library\Settings::get($key);
            $toon = static fn ($v): string => is_bool($v) ? ($v ? 'aan' : 'uit') : (string) $v;
        ?>
            <tr>
                <td><code><?= htmlspecialchars($def['env']) ?></code></td>
                <td><?= htmlspecialchars($toon($def['default'])) ?></td>
                <td><?= htmlspecialchars($toon($nu)) ?></td>
                <td><?= htmlspecialchars($def['hint'] ?? $def['label']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <ul>
        <li><span class="cma-tool__strong">Het IP is <code>REMOTE_ADDR</code></span>, hetzelfde adres als in de 404-log. Nooit <code>X-Forwarded-For</code>: die header zet de client zelf, dus daarmee zou een scanner de blokkade ontlopen of een ander laten blokkeren.</li>
        <li><span class="cma-tool__strong">Achter een proxy of load balancer</span> is <code>REMOTE_ADDR</code> voor alle bezoekers het adres van de proxy. Eén blokkade sluit dan iedereen buiten. Zet blokkeren op zo'n site uit.</li>
        <li>Er is geen witte lijst: alleen paden op de hacklijst tellen mee, en een gewone bezoeker vraagt die niet op. Sluit je jezelf buiten (bijvoorbeeld door zelf de lijst te testen), hef de blokkade dan op vanaf een ander IP of wacht de blokkadeduur af.</li>
    </ul>

    <h2>Hoe het werkt</h2>
    <p>Blokkeren gebeurt op twee plekken, omdat IIS een ontbrekend bestand of een onbekende URL rechtstreeks naar <code>404.php</code> stuurt, <span class="cma-tool__strong">zonder</span> <code>_bootstrap_wrapper.php</code> en zonder bootstrap. De regel "Bootstrap PHP Files" in <code>web.config</code> heeft een <code>IsFile</code>-voorwaarde, dus een ontbrekende <code>/wp-login.php</code> komt nooit langs de wrapper.</p>
    <table class="listtable">
        <thead><tr class="listheader"><th>Waar</th><th>Wat</th></tr></thead>
        <tbody>
            <tr><td><code>Bootstrap::init</code> → <code>HackBlocker::guard()</code></td><td>Elke gebootstrapte pagina: een geblokkeerd IP stopt hier met de 403. Voor alle anderen één bestandscontrole.</td></tr>
            <tr><td><code>404.php</code> (site-root) en <code>cma/404.php</code> → <code>cma/hackguard.inc</code> → <code>HackBlocker::guardNotFound()</code></td><td>Elke 404: ook hier de 403 voor een geblokkeerd IP, en een hit als het pad op de hacklijst staat. <code>hackguard.inc</code> laadt alleen de Composer-autoloader en leest de <code>HACK_BLOCK_*</code>-waarden zelf uit <code>.env</code>: geen sessie, geen app. De 404-afhandeling blijft zo licht als hij was.</td></tr>
        </tbody>
    </table>
    <p><code>hackguard.inc</code> leest alleen <code>.env</code> op de site-root. Een site die zijn instellingen nog in een los <code>.env.&lt;omgeving&gt;</code> heeft, telt in de 404-afhandeling met de standaardwaarden.</p>

    <h3>Bestanden</h3>
    <table class="listtable">
        <thead><tr class="listheader"><th>Bestand</th><th>Inhoud</th></tr></thead>
        <tbody>
            <tr><td><code>data/notfound_lists.json</code></td><td>De twee lijsten (<code>hack</code>, <code>genegeerd</code>), per patroon met <code>toegevoegd</code> en <code>door</code>. De Installer blijft van <code>data/</code> af. Klasse: <code>App\Library\NotFoundLists</code>.</td></tr>
            <tr><td><code>data/ip_blocks.json</code></td><td>Actieve blokkades per IP: <code>sinds</code>, <code>tot</code> (unix-tijd), <code>pogingen</code>, <code>laatste</code>. Verlopen blokkades tellen niet meer mee en verdwijnen bij de volgende schrijfactie. Klasse: <code>App\Library\HackBlocker</code>.</td></tr>
            <tr><td><code>data/ip_block_history.json</code></td><td>Tijdstippen van de automatische blokkades per IP van de laatste zeven dagen; daaruit volgt hoe vaak de duur is verdubbeld.</td></tr>
            <tr><td><code>.logs/404/hackhits.json</code></td><td>Hits per IP binnen het tijdvenster. Ouder dan het venster valt er bij elke schrijfactie uit, dus het bestand blijft klein.</td></tr>
        </tbody>
    </table>
    <p>Beide schrijvers zijn veilig bij gelijktijdige verzoeken: de hits gaan onder een bestandsvergrendeling, de lijsten en blokkades via een tijdelijk bestand en een rename, zodat een lezer nooit een half bestand ziet.</p>

    <h3>API</h3>
    <p><code>cma/api/notfound_lists.php</code>, voor beheerders en hoger (<code>SecurityHelper::isAdmin()</code>):</p>
    <table class="listtable">
        <thead><tr class="listheader"><th>Verzoek</th><th>Doet</th></tr></thead>
        <tbody>
            <tr><td><code>GET ?action=list</code></td><td>Beide lijsten en hun labels.</td></tr>
            <tr><td><code>POST {"action":"add","lijst":"hack","patroon":"/wp-*"}</code></td><td>Patroon toevoegen (<code>lijst</code> is <code>hack</code> of <code>genegeerd</code>). Weigert een patroon dat al op die lijst staat.</td></tr>
            <tr><td><code>POST {"action":"remove","lijst":"hack","patroon":"/wp-*"}</code></td><td>Patroon weghalen.</td></tr>
            <tr><td><code>POST {"action":"unblock","ip":"185.1.2.3"}</code></td><td>Blokkade opheffen.</td></tr>
            <tr><td><code>POST {"action":"block","ip":"185.1.2.3","minuten":60}</code></td><td>IP handmatig blokkeren. Weigert iets dat geen IP-adres is en het IP van de aanroeper zelf.</td></tr>
        </tbody>
    </table>

    <h2>De 404.php van de site</h2>
    <p><code>404.php</code> op de site-root is van de site: de Installer maakt hem alleen aan als hij ontbreekt en overschrijft hem daarna niet. Het sjabloon (<code>templates/404.php.template</code>) roept <code>cma/hackguard.inc</code> als eerste aan. Voor een bestaande site:</p>
    <ul>
        <li>Is <code>404.php</code> nog precies een eerder sjabloon, dan werkt de Installer hem bij met <code>composer update</code>.</li>
        <li>Is hij aangepast, dan moet er één regel bij, bovenaan, vóór het loggen en vóór elke <code>exit</code>:
            <pre><code>require __DIR__ . '/cma/hackguard.inc';</code></pre>
            De live check bovenaan dit hoofdstuk meldt het zolang die regel ontbreekt.</li>
    </ul>

    <h2>Troubleshooting</h2>
    <table class="listtable">
        <tr><th>Symptoom</th><th>Oorzaak</th><th>Oplossing</th></tr>
        <tr>
            <td>Hackpogingen staan in de log, maar niemand wordt geblokkeerd</td>
            <td><code>404.php</code> op de site-root roept <code>cma/hackguard.inc</code> niet aan; de bootstrap draait voor die 404's niet, dus er wordt niets geteld.</td>
            <td>Zet <code>require __DIR__ . '/cma/hackguard.inc';</code> bovenaan <code>404.php</code>. De live check "Hackpogingen blokkeren" toont het.</td>
        </tr>
        <tr>
            <td>Tabblad Hackpogingen blijft leeg, terwijl de log vol scanners staat</td>
            <td>De hacklijst is leeg of de patronen raken niet: een patroon zonder <code>*</code> is één exact pad, en een patroon geldt voor het hele pad.</td>
            <td>Voeg patronen toe op het tabblad Patronen; gebruik <code>*</code> voor varianten (<code>/wp-*</code>, <code>*.env</code>).</td>
        </tr>
        <tr>
            <td>Een bezoeker (of jijzelf) krijgt overal alleen "Toegang tijdelijk geblokkeerd."</td>
            <td>Dat IP deed meer hackpogingen dan de drempel binnen het tijdvenster, of een patroon op de hacklijst is te ruim en raakt ook gewone ontbrekende pagina's.</td>
            <td>Hef de blokkade op (tabblad Blokkades; vanaf een ander IP als je zelf geblokkeerd bent, of wacht de blokkadeduur af). Maak het patroon nauwer op het tabblad Patronen.</td>
        </tr>
        <tr>
            <td>Ineens krijgt iedereen een 403</td>
            <td>De site staat achter een proxy of load balancer: <code>REMOTE_ADDR</code> is voor alle bezoekers hetzelfde adres, en dat is geblokkeerd.</td>
            <td>Zet <code>HACK_BLOCK_ENABLED</code> uit en verwijder <code>data/ip_blocks.json</code>.</td>
        </tr>
        <tr>
            <td>Patroon toevoegen geeft "Lijst niet bijgewerkt"</td>
            <td><code>data/</code> is niet schrijfbaar voor de app-pool, of het patroon staat al op die lijst.</td>
            <td>Zie de live check "Schrijfrechten lijsten en blokkades" bovenaan; een dubbel patroon hoeft er niet nog eens op.</td>
        </tr>
        <tr>
            <td>Drempel aangepast in Systeeminstellingen, maar de 404-afhandeling telt met de oude waarde</td>
            <td>De site heeft zijn instellingen in een los <code>.env.&lt;omgeving&gt;</code>; <code>hackguard.inc</code> leest alleen <code>.env</code>.</td>
            <td>Zet de <code>HACK_BLOCK_*</code>-waarden in <code>.env</code> op de site-root.</td>
        </tr>
    </table>
    <?php
}

function render_doc_portability(): void
{
    ?>
    <h1>Portabiliteit (niet-IIS)</h1>
    <p class="docs-meta">Wat er vastzit aan IIS en aan Windows, en wat het kost om daar vanaf te komen.</p>

    <?php
    cma_doc_render_check_table('Deze site — live check', cma_doc_run_checks([
        'cma_doc_check_stack',
        'cma_doc_check_db_portability',
    ]));
    ?>

    <p>De rest van de documentatie gaat uit van IIS, omdat elke site daar vandaag op draait. Dat roept de vraag op wat er breekt bij een overstap naar Apache of Linux. Het korte antwoord: <span class="cma-tool__strong">de webserver is het makkelijke deel, de database is de blokkade</span>. Die twee lopen niet gelijk op en het loont om ze los te bekijken.</p>

    <h2>Drie lagen, drie verschillende antwoorden</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-150">Laag</th><th>Gebonden aan</th><th>Kosten van de overstap</th></tr></thead>
        <tbody>
            <tr>
                <td><span class="cma-tool__strong">PHP-code</span></td>
                <td>Niets specifieks.</td>
                <td>Vrijwel nul. De plekken die het OS aangaan vertakken al expliciet — zie "Wat al portabel is" hieronder.</td>
            </tr>
            <tr>
                <td><span class="cma-tool__strong">Webserver</span></td>
                <td>IIS: <code>web.config</code>-rewriteregels, app-pool recycle, <code>auto_prepend</code>.</td>
                <td>Overzichtelijk. Alles heeft een Apache-equivalent; het is opnieuw opschrijven, niet herontwerpen.</td>
            </tr>
            <tr>
                <td><span class="cma-tool__strong">Database</span></td>
                <td><span class="cma-tool__strong">Windows</span>, niet IIS: Access via de ODBC-driver.</td>
                <td>Dit is het echte werk. Naar Linux betekent: eerst de data migreren.</td>
            </tr>
        </tbody>
    </table>

    <h2>De blokkade: Access, niet IIS</h2>
    <p><code>App\Library\Database</code> bouwt voor Access-verbindingen een DSN met <code>odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)}</code>. Die driver bestaat alleen op Windows. Op Linux is er geen ondersteund alternatief — mdbtools leest wel iets, maar niet betrouwbaar genoeg voor een applicatie die ook schrijft.</p>
    <p>Merk op waar de grens precies ligt: dit hangt aan <span class="cma-tool__em">Windows</span>, niet aan IIS. Apache op Windows draaien kan zonder één regel databasecode aan te raken. Naar Linux gaan kan niet zonder de <code>.mdb</code>-bestanden eerst naar MySQL of SQL Server te brengen.</p>
    <div class="docs-callout">
        Goed nieuws: de abstractie is er al. De verbindingslaag kent <code>mysql</code>, <code>sqlsrv</code>, <code>sqlite</code> en <code>odbc</code> naast elkaar, en welke een site gebruikt staat per verbinding in <a href="documentation.php?topic=json_config"><code>databases.json</code></a>. Het is dus een datamigratie plus het herschrijven van Access-specifieke SQL, niet het ombouwen van de laag zelf. Let daarbij op de Access-eigenaardigheden die het platform nu omzeilt: <code>TOP</code> in plaats van <code>LIMIT</code>, MEMO-kolommen die als laatste in een <code>SELECT</code> moeten staan, en <code>#</code>-datumliterals.
    </div>

    <h2>Wat je op de webserverlaag opnieuw moet maken</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-230">Op IIS</th><th>Op Apache / nginx</th></tr></thead>
        <tbody>
            <tr>
                <td>Rewriteregels in <code>web.config</code> (friendly URLs, <code>/cma/dashboard</code>, formulier-deeplinks)</td>
                <td><code>.htaccess</code> of een vhost-blok met <code>mod_rewrite</code>. De PHP-kant verandert niet: <code>Cma\FormRoute</code> leest gewoon queryparameters, de rewrite levert die aan. Zie <a href="documentation.php?topic=routing">URL-routing</a> voor het contract dat je moet reproduceren.</td>
            </tr>
            <tr>
                <td><code>_bootstrap.php</code> als <code>auto_prepend</code></td>
                <td><code>auto_prepend_file</code> in <code>php.ini</code> of een <code>php_value</code>. Werkt hetzelfde, maar is dragend: valt de prepend weg, dan faalt élke pagina. Test dit als eerste na de overstap.</td>
            </tr>
            <tr>
                <td>App-pool recycle door <code>web.config</code> aan te raken — dat leegt OPcache en APCu na een deploy</td>
                <td>Bestaat niet. <code>deploy.php</code> ververst na de pipeline zelf de scripts die veranderd zijn (<code>Opcache::ververs()</code>, zie <span class="cma-tool__strong">OPcache verversen zonder herstart</span> bij <a href="documentation.php?topic=iis_config">IIS-configuratie</a>); verder kan een <code>php-fpm</code>-reload. <span class="cma-tool__strong">Vergeet je dit, dan draait de site na een deploy stilletjes op de oude code</span> — zonder foutmelding. Zie <a href="documentation.php?topic=deployment">Deployment</a>.</td>
            </tr>
            <tr>
                <td>De web.config-checks in <a href="documentation.php?topic=iis_config">IIS-configuratie</a></td>
                <td>Die melden zich netjes af met <code>INFO</code> ("draait niet onder IIS") in plaats van een valse fout. Er staan alleen nog geen Apache-equivalenten tegenover — die checks moet je schrijven als je overstapt.</td>
            </tr>
            <tr>
                <td>Toegangsbeperking via <code>hiddenSegments</code> (<code>.env</code>, <code>composer.json</code>, <code>.sessions</code>)</td>
                <td><code>&lt;FilesMatch&gt;</code>/<code>Require all denied</code> in Apache, of een <code>location</code>-blok in nginx. Vergeet dit niet: dit is het enige dat je secrets buiten de browser houdt.</td>
            </tr>
        </tbody>
    </table>

    <h2>Wat al portabel is</h2>
    <ul>
        <li>Shell-aanroepen vertakken al op OS: <code>where</code> op Windows, <code>which</code> daarbuiten, en <code>cmd /c</code> alleen op Windows. Dat geldt voor de <code>cwebp</code>-detectie in <code>App\Library\Image</code> en voor de node/terser-lookup van de minify-stap.</li>
        <li><code>App\Library\Server</code>, <code>ErrorHandler</code> en <code>Database</code> checken <code>PHP_OS_FAMILY</code> respectievelijk <code>DIRECTORY_SEPARATOR</code> waar het uitmaakt — de hardgecodeerde <code>C:\...\cwebp.exe</code>-paden staan achter zo'n check en worden op Linux niet eens geprobeerd.</li>
        <li>Padopbouw gaat via <code>__DIR__</code> en <code>DIRECTORY_SEPARATOR</code>, niet via letterlijke backslashes.</li>
    </ul>

    <div class="docs-callout docs-callout--warn">
        <span class="cma-tool__strong">Let op bij Linux: het bestandssysteem is hoofdlettergevoelig.</span> Een <code>require</code> die qua schrijfwijze afwijkt van de bestandsnaam werkt op Windows en faalt op Linux. In een uit ASP geconverteerde codebase is dat een reëel risico, en je ziet het op Windows nooit aankomen. Hetzelfde geldt voor <code>.inc</code>-includes en voor asset-URL's die vanuit de browser komen. Controleer dit vóór de overstap, niet erna.
    </div>

    <h2>Volgorde als je het echt doet</h2>
    <ol>
        <li>Eerst de databases: Access → MySQL of SQL Server, inclusief het herschrijven van Access-specifieke SQL. Zolang dit niet klaar is, is Linux geen optie.</li>
        <li>Dan Apache <span class="cma-tool__em">op Windows</span> als tussenstap: dat isoleert de rewrite- en prepend-problemen van de databasemigratie, zodat je niet twee onbekenden tegelijk debugt.</li>
        <li>Pas daarna naar Linux, met de hoofdlettergevoeligheid als eerste controlepunt.</li>
        <li>Tot slot de deploy-pijplijn: de cache-flush moet mee, anders lijkt alles te werken tot iemand merkt dat een wijziging niet landt.</li>
    </ol>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=iis_config">IIS-configuratie</a> (wat er nu in web.config staat), <a href="documentation.php?topic=database">Database &amp; RecordSet</a> (de verbindingslaag), <a href="documentation.php?topic=deployment">Deployment</a> (recycle + cache-flush), <a href="documentation.php?topic=routing">URL-routing</a> (het contract dat rewrites moeten leveren).
    </div>
    <?php
}

function render_doc_cron(): void
{
    $planner = \Cma\Cron\Scheduler::forSite();
    ?>
    <h1>Geplande taken</h1>
    <p class="docs-meta">Taken die op vaste tijden draaien (een import, een controle, een mail), met één klok, één scherm en één manier van loggen.</p>

    <?php
    cma_doc_render_check_table('Geplande taken — live check op deze site', cma_doc_run_checks([
        'cma_doc_check_cron_clock',
        'cma_doc_check_cron_tasks',
        'cma_doc_check_cron_writable',
    ]));
    ?>

    <h2>Hoe het werkt</h2>
    <ul>
        <li><span class="cma-tool__strong">De klok</span> is de Windows Taakplanner (of cron op Linux): die start <code>cma/cron.php</code> elke minuut, via de opdrachtregel.</li>
        <li>Elke tik kijkt welke taken aan de beurt zijn en draait ze, elk in een <span class="cma-tool__strong">eigen PHP-proces</span> met een eigen slot en een maximale looptijd. Een taak die nog loopt, start niet opnieuw. De Taakplanner start elke minuut een nieuwe tik, ook als de vorige nog bezig is, dus een lange taak houdt de andere niet op. Een fout in één taak stopt de rest niet.</li>
        <li>Elke taak is een eigen klasse in één map van de site (instelling <code>cron_tasks_dir</code>, standaard <code>src/admin/tasks</code>). Het platform kent geen bestandsnamen van een site: het leest alleen die map.</li>
        <li>Het scherm is <a href="tools.php?tool=cron" target="_top">Geplande taken</a> (beheerders): per taak een schakelaar voor aan of uit met wat er nu gebeurt, de planning in cron-notatie, de volgende en de laatste run met de uitkomst, en de bewaartermijn van de logs. De naam van een taak (of het potlood) opent zijn details in een zijpaneel, opgebouwd als een record in een formulier: de werkbalk (Opslaan, Opslaan &amp; sluiten, Annuleren, Standaard invullen), de velden, en onderaan, onder de sleepbalk, het tabblad <span class="cma-tool__strong">Historie</span> met het aantal runs; zonder runs geen Historie. <span class="cma-tool__strong">Toevoegen</span> legt uit hoe een taak erbij komt: als klasse in de code (zie <a href="#cron-toevoegen">Een taak toevoegen</a>).</li>
    </ul>

    <h2>De klok instellen</h2>
    <p>Eén keer per server. Op deze server<?= PHP_OS_FAMILY === 'Windows' ? ', in PowerShell als beheerder' : ', in crontab' ?>:</p>
    <pre><code><?= htmlspecialchars($planner->registerCommand()) ?></code></pre>
    <?php if (PHP_OS_FAMILY === 'Windows'): ?>
    <ul>
        <li><code>-MultipleInstances Parallel</code>: een nieuwe tik start ook als de vorige nog loopt. Zonder dat wacht de Taakplanner tot een lange taak klaar is, en tikt de klok zo lang niet.</li>
        <li><code>-User SYSTEM</code>: draaien zonder dat er iemand is aangemeld. Een ander account kan ook; het heeft schrijfrecht nodig op de site (de database, <code>.cache</code> en <code>.logs</code>).</li>
        <li>Controleer daarna in de Taakplanner: <span class="cma-tool__strong">Herhalen: elke 1 minuut, voor onbepaalde tijd</span>, en na een minuut <span class="cma-tool__strong">Laatste resultaat</span> 0x0. Het scherm Geplande taken toont dan de laatste tik.</li>
    </ul>
    <?php endif; ?>

    <h2>Wanneer een taak loopt</h2>
    <ul>
        <li>Aan de beurt is een taak als het laatste geplande moment ná zijn laatste start ligt. Stond de klok stil (de server was uit), dan loopt een gemiste run één keer bij de volgende tik, niet voor elke gemiste keer.</li>
        <li>Een nieuwe taak loopt pas op zijn eerste geplande moment na de tik die hem voor het eerst zag.</li>
        <li><span class="cma-tool__strong">Aan of uit</span>: de taak zegt per omgeving (O, L, T, A, P) of hij aan staat. In het scherm is dat per server om te zetten met de schakelaar (uitzetten vraagt eerst bevestiging); terugzetten naar de stand van de taak haalt de keuze weer weg. Aanzetten haalt de runs van toen hij uit stond niet in.</li>
        <li><span class="cma-tool__strong">De velden van een taak</span>: wat de taak doet, de opdracht, aan of uit (met wie hem aan- of uitzette), en per server de planning, maximale looptijd (in minuten) en bewaartermijn van de logs; wie het laatst iets wijzigde staat erboven. Opslaan en Annuleren werken pas als er iets veranderd is; Opslaan houdt het paneel open, Opslaan &amp; sluiten sluit het, en de lijst vernieuwt zodra het paneel dicht is. De klasse blijft de standaard: een waarde gelijk aan de standaard wordt niet bewaard, dus <span class="cma-tool__strong">Standaard invullen</span> en Opslaan zet de taak terug en een latere wijziging van de klasse geldt dan weer. Een nieuwe planning telt vanaf dat moment: een moment dat al voorbij is, loopt niet meer. In de lijst staat <span class="cma-tool__em">gewijzigd</span> achter de planning, met de standaard in de tooltip; bij elk veld staat de standaard erachter.</li>
        <li><span class="cma-tool__strong">Nu uitvoeren</span> (alleen als hij aan staat) start de taak bij de volgende tik, binnen een minuut. Het scherm start zelf geen proces: een proces vanuit IIS stopt met het verzoek of met de FastCGI-time-out.</li>
        <li>Staat er bij een taak <span class="cma-tool__em">Start bij de volgende tik</span> of <span class="cma-tool__em">Bezig</span>, dan werkt het scherm de lijst elke 10 seconden bij: de status, de volgende en de laatste run en het resultaat, in de rij zelf, zodat sortering, filter en een open zijpaneel blijven staan. Is de taak klaar, dan meldt een toast de uitkomst; loopt en wacht er niets meer, dan stopt het bijwerken.</li>
        <li>Tijdens <span class="cma-tool__strong">onderhoud</span> (<code>maintenance.flag</code>, een deploy) tikt de klok wel, maar start er niets; daarna loopt wat gemist is.</li>
    </ul>

    <h2>Logs en historie</h2>
    <ul>
        <li>Per taak één log per dag: <code>.logs/cron/&lt;sleutel&gt;/&lt;sleutel&gt;_&lt;datum&gt;.log</code>, met alle uitvoer van het script en per run een kop- en slotregel (start, aanleiding, uitkomst, exitcode, duur). In <a href="tools.php?tool=logs" target="_top">Logbestanden lezen</a> als <span class="cma-tool__strong">Taak: &lt;naam&gt;</span>, met een datumkeuze.</li>
        <li>Per run één regel in <code>.logs/cron/&lt;sleutel&gt;/history.jsonl</code>: start, einde, duur, status, samenvatting, exitcode en aanleiding (gepland, Nu uitvoeren met de naam van wie, of de opdrachtregel). Daaruit komt het tabblad <span class="cma-tool__strong">Historie</span>: de laatste 100 runs; voor ontwikkelaars met per run een link naar de log van die dag in Logbestanden lezen.</li>
        <li>Na de bewaartermijn van de taak (standaard 30 dagen) gaan logs en historie weg; de laatste 10 runs blijven altijd, ook van een taak die zelden loopt.</li>
        <li>De toestand (aan of uit, de gewijzigde instellingen, een verzoek, de laatste run) staat in <code>.cache/cron/&lt;sleutel&gt;.json</code>, het slot van een lopende taak in <code>.cache/cron/&lt;sleutel&gt;.run.lock</code>, de laatste tik in <code>.cache/cron/clock.json</code>. Cache leegmaken raakt die niet.</li>
    </ul>

    <h2 id="cron-toevoegen">Een taak toevoegen</h2>
    <p>Eén bestand in <code><?= htmlspecialchars((string) \App\Library\Settings::get('cron_tasks_dir')) ?></code>, met dezelfde naam als de klasse, zonder namespace; de naam eindigt op <code>Task</code>. Het script van de taak mag in dezelfde map staan: de planner laadt alleen de bestanden <code>*Task.php</code>, want een script laden zou het uitvoeren.</p>
    <pre><code><?= htmlspecialchars(<<<'PHP'
<?php
declare(strict_types=1);

final class VoorbeeldTask extends \Cma\Cron\Task
{
    public function key(): string { return 'voorbeeld'; }
    public function name(): string { return 'Voorbeeld'; }
    public function description(): string { return 'Wat de taak doet, in één zin.'; }
    public function schedule(): string { return '0 6 * * *'; }            // elke dag om 6:00
    public function command(): array { return ['src/admin/tasks/task_voorbeeld.php', 'optie=1']; }
    public function maxRuntime(): int { return 3600; }                    // seconden
    public function logRetentionDays(): int { return 30; }
    public function enabledOn(string $environment): bool { return $environment === 'P'; }
}
PHP) ?></code></pre>
    <table class="listtable">
        <thead><tr class="listheader"><th>Methode</th><th>Betekenis</th></tr></thead>
        <tbody>
            <tr><td><code>key()</code></td><td>Unieke sleutel: kleine letters, cijfers en <code>_</code>. De map van de logs en de bron <code>taak_&lt;sleutel&gt;</code> in Logbestanden lezen.</td></tr>
            <tr><td><code>name()</code>, <code>description()</code></td><td>Naam en omschrijving in het scherm.</td></tr>
            <tr><td><code>schedule()</code></td><td>De standaardplanning (Wijzigen past hem per server aan). Cron-notatie: minuut uur dag maand weekdag. Per veld <code>*</code>, een getal, een reeks (<code>1-5</code>), een stap (<code>*/15</code>) en lijsten (<code>0,30</code>); weekdag 0 en 7 zijn zondag. Zijn dag én weekdag beperkt, dan loopt de taak als één van beide klopt. Een tijd die door de zomertijd niet bestaat (2:30 eind maart), slaat die dag over.</td></tr>
            <tr><td><code>command()</code></td><td>Het PHP-script (vanaf de root van de site) en zijn argumenten, elk los. Het draait met <code>php.exe</code> vanuit de root, zonder shell en zonder webverzoek: het script laadt zelf de bootstrap.</td></tr>
            <tr><td><code>maxRuntime()</code></td><td>In seconden; daarna wordt het proces gestopt en is de run een fout. Standaard 3600.</td></tr>
            <tr><td><code>logRetentionDays()</code></td><td>Bewaartermijn van logs en historie, in dagen. Standaard 30.</td></tr>
            <tr><td colspan="2">Planning, looptijd en bewaartermijn zijn de standaard; wat het scherm per server wijzigt, gaat voor. Lees ze in code daarom via de planner (<code>Scheduler::schedule()</code>, <code>maxRuntime()</code>, <code>logRetentionDays()</code>), niet van de taak.</td></tr>
            <tr><td><code>enabledOn()</code></td><td>Aan op deze omgeving, zolang niemand hem in het scherm omzette. Standaard overal.</td></tr>
            <tr><td><code>result()</code></td><td>Van exitcode en uitvoer naar een status (<code>self::OK</code>, <code>self::WARNING</code>, <code>self::ERROR</code>) en een samenvatting van één regel. Standaard: exitcode 0 is ok, en de eerste regel van de uitvoer is de samenvatting; geeft het script een webpagina, dan de tekst van de body (past die niet, dan begin en eind). <code>self::lines($output)</code> geeft de niet-lege regels, van een webpagina zonder tags.</td></tr>
        </tbody>
    </table>
    <p>Een fout bestand (geen klasse met die naam, een ongeldige planning, een script dat niet bestaat, een sleutel die al bestaat) staat bovenaan het scherm en in de live check hierboven; de andere taken lopen gewoon.</p>

    <h2>Opdrachtregel</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th>Opdracht</th><th>Wat</th></tr></thead>
        <tbody>
            <tr><td><code>php cma/cron.php</code></td><td>Eén tik: draai wat aan de beurt is (dit start de Taakplanner).</td></tr>
            <tr><td><code>php cma/cron.php --taak=&lt;sleutel&gt;</code></td><td>Draai die taak nu en toon zijn uitvoer, ook als hij uit staat of niet gepland is.</td></tr>
            <tr><td><code>php cma/cron.php --lijst</code></td><td>De taken met hun planning, aan of uit, de volgende run en de laatste uitkomst.</td></tr>
        </tbody>
    </table>
    <p>Exitcode 0: in orde; 1: een taak eindigde met een fout, liep nog (bij <code>--taak</code>) of is niet te laden; 2: verkeerd aangeroepen. Via de webserver geeft <code>cma/cron.php</code> een 404.</p>

    <h2>Problemen</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th>Wat je ziet</th><th>Oorzaak</th><th>Oplossing</th></tr></thead>
        <tbody>
            <tr><td>De klok tikt niet</td><td><code>cma/cron.php</code> staat niet in de Taakplanner, of de taak daar faalt (verkeerd pad naar <code>php.exe</code>, een account zonder rechten).</td><td>De opdracht onder <span class="cma-tool__strong">De klok instellen</span>; in de Taakplanner het laatste resultaat en de geschiedenis van de taak bekijken.</td></tr>
            <tr><td>De klok tikt alleen tussen lange taken door</td><td>De taak in de Taakplanner start geen nieuw exemplaar zolang het vorige loopt.</td><td>Instellingen van de taak: <span class="cma-tool__strong">Een nieuw exemplaar parallel uitvoeren</span>, of de opdracht opnieuw uitvoeren.</td></tr>
            <tr><td>Een taak start niet</td><td>Hij staat uit op deze omgeving, het bestand is niet te laden (bovenaan het scherm), of er is onderhoud.</td><td>Aanzetten in het scherm, het bestand herstellen, of wachten tot het onderhoud voorbij is.</td></tr>
            <tr><td>Resultaat: <span class="cma-tool__strong">Gestopt na … s</span></td><td>De taak duurde langer dan zijn maximale looptijd.</td><td>De oorzaak in de log van die dag; zo nodig <code>maxRuntime()</code> ruimer.</td></tr>
            <tr><td>De knoppen melden dat de toestand niet te schrijven is</td><td>Het account van de webserver mag niet schrijven in <code>.cache/cron</code>, waar de Taakplanner de bestanden als zijn eigen account aanmaakt.</td><td>Schrijfrecht voor beide accounts op <code>.cache</code> en <code>.logs</code>.</td></tr>
        </tbody>
    </table>
    <?php
}

function render_doc_iis_config(): void
{
    ?>
    <h1>IIS-configuratie</h1>
    <p class="docs-meta">Hoe het platform IIS gebruikt — URL Rewrite, web.config layering, app-pool recycle.</p>

    <?php
    cma_doc_render_check_table('web.config — live check op deze site', cma_doc_run_checks([
        'cma_doc_check_parent_cma_routes',
        'cma_doc_check_url_rewrite_module_active',
        'cma_doc_check_parent_skip_cma',
        'cma_doc_check_parent_default_content_type',
        'cma_doc_check_parent_nosniff',
        'cma_doc_check_parent_frame_options',
        'cma_doc_check_parent_hidden_segments',
        'cma_doc_check_parent_webfont_mime',
        'cma_doc_check_iis_version',
        'cma_doc_check_server_header',
        'cma_doc_check_powered_by',
        'cma_doc_check_child_default_content_type',
        'cma_doc_check_child_404_handler',
    ]));
    ?>

    <h2>De "Los op"-knoppen</h2>
    <p>Een deel van de checks hierboven heeft een knop die de wijziging meteen doorvoert in de <span class="cma-tool__strong">site-root</span> <code>web.config</code>. Daarna wordt de pagina ververst, zodat je de regel van rood naar groen ziet gaan in plaats van op een melding te moeten vertrouwen. Dat kan alleen voor dat bestand: het is PROJECT-owned — de Installer schrijft er nooit in — dus het drift, en de alternatieve route is met de hand XML uit een doc-snippet overtikken.</p>
    <table class="listtable">
        <thead><tr class="listheader"><th>Wel met een knop</th><th>Niet — en waarom</th></tr></thead>
        <tbody>
            <tr>
                <td>
                    <ul>
                        <li>Een regel die de CMA-routes blokkeert (zoals <code>Skip /cma to child config</code>) verplaatsen naar ná het CMA-blok</li>
                        <li>Outbound rule <code>Default Content-Type to text/html</code> + bijbehorende <code>preCondition</code></li>
                        <li><code>X-Content-Type-Options: nosniff</code> en <code>X-Frame-Options: SAMEORIGIN</code></li>
                        <li>Ontbrekende <code>hiddenSegments</code> (<code>.env</code>, <code>composer.json</code>, <code>composer.lock</code>, <code>.sessions</code>)</li>
                    </ul>
                </td>
                <td>
                    <ul>
                        <li><span class="cma-tool__strong">IIS URL Rewrite Module</span> — dat is een MSI-installatie op de server, geen configuratie.</li>
                        <li><span class="cma-tool__strong">CMA-routes</span> in de parent config — die komen uit <code>composer update</code> / migratie 9.9.0. Hier schrijven zou met de Installer vechten.</li>
                        <li><span class="cma-tool__strong">De <code>.well-known</code>-regel</span> (<code>Well-known zonder bestand</code>) — die komt uit <code>composer update</code> / migratie 9.9.1. Verzoeken onder <code>/.well-known/</code> waarvoor geen bestand bestaat (passkey-endpoints, change-password) krijgen een lege 200 in plaats van een 404 in de 404-log; bestaande bestanden zoals <code>acme-challenge</code> en <code>security.txt</code> blijven bereikbaar. Heb je zelf al een regel voor <code>.well-known</code>, dan laat de patch die met rust.</li>
                        <li><span class="cma-tool__strong">Child <code>cma/web.config</code></span> — platform-owned; de Installer overschrijft je wijziging bij de eerstvolgende update. Doe <code>composer update</code>.</li>
                    </ul>
                </td>
            </tr>
        </tbody>
    </table>
    <div class="docs-callout docs-callout--warn">
        Elke fix maakt eerst een backup in <code>data/.backup/bestanden</code> (<code>web.config.bak-&lt;datum&gt;-&lt;tijd&gt;</code>), is idempotent (nog eens klikken doet niets), en zet de backup terug als het resultaat geen geldige XML zou zijn. Een bestaande waarde wordt <span class="cma-tool__strong">nooit</span> overschreven — staat er al <code>X-Frame-Options: DENY</code>, dan blijft die staan. Let op: het schrijven van <code>web.config</code> recyclet de app-pool; de eerstvolgende request is daardoor traag. Gedrag is afgedekt door <code>cma/tests/DocFixWebConfigTest.php</code>.
    </div>

    <h2>Vereisten</h2>
    <ul>
        <li><span class="cma-tool__strong">IIS URL Rewrite Module</span> — installer downloadbaar van <a href="https://www.iis.net/downloads/microsoft/url-rewrite" target="_blank" rel="noopener">iis.net/downloads/microsoft/url-rewrite</a>. Zonder deze module worden ALLE <code>&lt;rewrite&gt;</code> regels in <code>web.config</code> stilzwijgend genegeerd.</li>
        <li><span class="cma-tool__strong">FastCGI handler</span> voor PHP — met <code>fastcgi_finish_request</code> support zodat de deploy-webhook async kan flushen.</li>
        <li>Eenmalig server-level: allowed server variables ontgrendelen (zie <a href="documentation.php?topic=installation">Installatie</a>).</li>
    </ul>

    <h2>web.config layering</h2>
    <p>Een typische consumer-site heeft TWEE web.configs:</p>
    <ul>
        <li><code>&lt;site-root&gt;/web.config</code> — de eigen routing van de consumer (friendly URLs, HTTPS-redirect, www-redirect). PROJECT-protected.</li>
        <li><code>&lt;site-root&gt;/cma/web.config</code> — PLATFORM-owned, gesynct door de Installer. Bevat de rewrite-rules voor extensionless URLs <code>/cma/dashboard</code>, <code>/cma/preferences</code>, <code>/cma/form/&lt;…&gt;</code>, etc.</li>
    </ul>
    <p>IIS evalueert parent-rules eerst. Als een parent-rule met <code>stopProcessing="true"</code> matcht op een URL, krijgt de child <code>web.config</code> niks meer te doen. Dat is precies waar je tegenaan loopt bij sites met catch-all "alle .php door <code>_bootstrap_wrapper.php</code>" rules.</p>

    <div class="docs-callout docs-callout--danger">
        <span class="cma-tool__strong">De volgorde van de regels is het hele verhaal</span> — een regel die alles onder <code>/cma</code> met rust laat is nuttig, maar alleen op de juiste plek:
        <pre><code>&lt;rule name="Skip /cma to child config" stopProcessing="true"&gt;
    &lt;match url="^cma($|/)" /&gt;
    &lt;action type="None" /&gt;
&lt;/rule&gt;</code></pre>
        Hij houdt de catch-all regels van de site weg bij de assets en <code>*.php</code> onder <code>/cma</code>. Maar <code>stopProcessing</code> stopt de <span class="cma-page__strong">hele</span> keten — ook de rules in <code>cma/web.config</code>. Staat hij vóór het CMA-blok, dan bereikt geen enkele schone CMA-URL zijn rewrite en zoekt IIS letterlijk naar een bestand <code>cma/form/opleidingen/151</code>. Symptoom: <code>/cma/dashboard</code>, <code>/cma/tools/…</code> en élke <code>/cma/form/…</code> geven 404, terwijl <code>/cma/dashboard.php</code> gewoon 200 geeft. Plaats hem dus <span class="cma-page__strong">ná</span> het CMA-blok en vóór de eigen friendly-URL-regels van de site. De live-check bovenaan deze pagina meet die volgorde en heeft er een knop bij.
    </div>

    <div class="docs-callout docs-callout--danger">
        <p><span class="cma-tool__strong">CMA-routes leven in het parent web.config</span>, niet in <code>cma/web.config</code>. Distributed rules in de child-config lopen vast op (1) inheritance-issues bij een Virtual Directory, (2) outbound-rule duplicate-name conflicts (500.50) en (3) patterns die niet matchen wanneer <code>cma/</code> geen IIS Application is. Migratie <code>9.9.0_cma_routes_to_parent_webconfig.php</code> zet de rewrite-rules daarom direct in de parent, waar IIS er altijd bij kan. Idempotent via marker-comment, backup wordt automatisch gemaakt. De migratie valideert de gepatchte config vóór én na de write — XML well-formedness, duplicate rule-names (het 500.50-symptoom), PCRE-syntax van de eigen patterns, read-back, en tenslotte een live HTTP smoke-test op <code>/cma/dashboard</code>; bij een 5xx rolt hij automatisch terug uit de backup. (De <code>appcmd</code> schema-check is advisory: draait de migratie als de app-pool-identity dan mag appcmd de centrale IIS-config vaak niet lezen — exit 5 "insufficient permissions" — wat géén afkeuring van de patch is en dus NIET terugrolt.) Run via de tool <span class="cma-tool__strong">Platform updates</span> (Alle beheertools → Platform updates).</p>
        <p class="docs-vervolg">De Composer <code>Installer</code> past diezelfde routes óók automatisch toe bij elke <code>composer update stenversonline/platform</code> — bestaande sites krijgen de fix dus zonder de migratie handmatig te draaien. De file-level safeguards (simplexml-check, XML well-formedness, duplicate-name, PCRE-regex, backup, atomic write, read-back, rollback) zitten in de gedeelde helper <code>App\Library\WebConfigCmaRoutes</code> die migratie én Installer delen; de <code>appcmd</code>- en live-smoke-test-stappen blijven migration-only (de composer-CLI heeft geen draaiende IIS + HTTP-context). Idempotent via dezelfde marker, dus veilig om elke update te draaien.</p>
    </div>

    <h2>cma/web.config in detail</h2>
    <p>De platform-side web.config doet drie dingen:</p>
    <ol>
        <li><span class="cma-tool__strong">Friendly-URL rewrites</span>: <code>^dashboard/?$</code>, <code>^preferences/?$</code>, <code>^tools/?$</code>, <code>^form/&lt;...&gt;</code> → <code>cma/main.php?page=&lt;target&gt;.php</code> (met <code>appendQueryString="true"</code>). <code>main.php</code> bootstrapt zichzelf. Bewust <span class="cma-tool__strong">geen</span> <code>HTTP_X_ORIGINAL_FILE</code>/server-variabele meer: een rewrite die een niet-toegestane server-variabele zet faalt stil → 404, dus zonder die variabele werkt <code>/cma</code>-routing op elke server zonder <code>allowedServerVariables</code>-unlock.</li>
        <li><span class="cma-tool__strong">Default document</span>: <code>default.php</code> en <code>index.php</code>.</li>
        <li><span class="cma-tool__strong">404 handler</span>: <code>/cma/404.php</code> via <code>responseMode="ExecuteURL"</code>. Dat script logt de miss en redirect verplaatste iconen; de pagina zelf komt uit <code>cma/notfound_page.inc</code>, zodat de CMA en de eigen 404-handler van een site hetzelfde scherm tonen. Die laatste zet <code>$notFoundHomeUrl</code>/<code>$notFoundHomeLabel</code> en, voor een ontbrekend bestand i.p.v. een pagina, <code>$kind = 'file'</code>. <code>existingResponse="Auto"</code> — alleen het custom 404-pagina laden als de app niks gerendered heeft. NOOIT <code>existingResponse="Replace"</code> gebruiken — dat triggert een infinite-loop wanneer 404.php zelf een 404-status terugstuurt.</li>
    </ol>

    <h2>Friendly URLs voor CMA-tools</h2>
    <p>De rewrite-regel <code>CMA Tools Friendly URL</code> (in de site-root <code>web.config</code>, niet in <code>cma/web.config</code>) maakt korte URLs voor veelgebruikte tools:</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-230">Friendly URL</th><th>Maps naar</th></tr></thead>
        <tbody>
            <tr><td><code>/cma/tools/clearcache</code></td><td><code>tools/tools_clearcache.php</code></td></tr>
            <tr><td><code>/cma/tools/migrations</code></td><td><code>tools/tools_migrations.php</code></td></tr>
            <tr><td><code>/cma/tools/query</code></td><td><code>tools/tools_query.php</code></td></tr>
            <tr><td><code>/cma/tools/dbsummary</code></td><td><code>tools/tools_dbsummary.php</code></td></tr>
            <tr><td><code>/cma/tools/logs</code></td><td><code>tools/logreader.php</code></td></tr>
            <tr><td><code>/cma/tools/serverinfo</code></td><td><code>tools/tools_serverinfo.php</code></td></tr>
            <tr><td><code>/cma/tools/llm</code></td><td><code>tools/tools_llm.php</code></td></tr>
            <tr><td><code>/cma/tools/docs</code></td><td><code>tools/documentation.php</code></td></tr>
        </tbody>
    </table>
    <p>De full lijst staat in <code>$toolNameMap</code> in <code>cma/tools.php</code>. Voeg een entry toe om een eigen tool een korte URL te geven.</p>

    <h2>Security-headers</h2>
    <p>De standaard <code>web.config.template</code> stuurt:</p>
    <ul>
        <li><code>X-Content-Type-Options: nosniff</code> — voorkomt MIME-type-sniffing aanvallen.</li>
        <li><code>X-Frame-Options: SAMEORIGIN</code> — voorkomt clickjacking.</li>
        <li><code>removeServerHeader="true"</code> op <code>&lt;requestFiltering&gt;</code> — bedoeld om de <code>Server</code>-header te onderdrukken. <span class="cma-tool__strong">Werkt niet overal</span>, zie hieronder.</li>
    </ul>

    <h3>Server-header: werkt niet op elke IIS-versie</h3>
    <?php
    $iisVersion = cma_doc_iis_version();
    if ($iisVersion !== null && $iisVersion >= 10):
    ?>
        <lib-message type="success">
            Deze server draait <code><?= htmlspecialchars((string)($_SERVER['SERVER_SOFTWARE'] ?? '')) ?></code>, dus
            <code>removeServerHeader="true"</code> werkt hier gewoon. Het stuk hieronder gaat over oudere servers —
            relevant als je deze <code>web.config</code> naar zo'n machine kopieert.
        </lib-message>
    <?php elseif ($iisVersion !== null): ?>
        <lib-message type="error">
            Deze server draait <code><?= htmlspecialchars((string)($_SERVER['SERVER_SOFTWARE'] ?? '')) ?></code>.
            Daar bestaat <code>removeServerHeader</code> <span class="cma-tool__strong">niet</span>: staat het in je
            <code>web.config</code>, dan is de site nu of straks onbereikbaar met een <code>500.19</code>.
            Gebruik een van de twee alternatieven hieronder.
        </lib-message>
    <?php else: ?>
        <lib-message type="information">
            Serverversie niet vast te stellen vanuit PHP (<code>SERVER_SOFTWARE</code> ontbreekt of dit is geen IIS).
            Lees hieronder welke aanpak bij jouw versie hoort.
        </lib-message>
    <?php endif; ?>
    <p>De <code>removeServerHeader</code>-optie bestaat pas vanaf <span class="cma-tool__strong">IIS 10.0</span> (Windows Server 2016 / Windows 10). Op oudere IIS-versies kent het configuratieschema dat attribuut niet, en dan gaat het niet stilletjes mis: IIS weigert de hele <code>web.config</code> met een <code>500.19 — Unrecognized attribute 'removeServerHeader'</code>. De site is dan dus <span class="cma-tool__strong">volledig onbereikbaar</span>, niet alleen de header staat er nog.</p>
    <p>Wat je op een oudere server in plaats daarvan doet — beide werken ook naast elkaar:</p>
    <ul>
        <li><span class="cma-tool__strong">Outbound rewrite</span> (vereist de URL Rewrite Module). Zet <code>rewriteBeforeCache="true"</code> op <code>&lt;outboundRules&gt;</code>, anders mist de regel responses die uit de kernel-cache komen:
            <pre><code>&lt;outboundRules rewriteBeforeCache="true"&gt;
    &lt;rule name="Remove Server header"&gt;
        &lt;match serverVariable="RESPONSE_Server" pattern=".+" /&gt;
        &lt;action type="Rewrite" value="" /&gt;
    &lt;/rule&gt;
&lt;/outboundRules&gt;</code></pre>
            Let op: dit raakt alleen responses die door de managed pipeline gaan. Antwoorden die http.sys zelf genereert (sommige 400-fouten, request-filtering afwijzingen) dragen de header alsnog.</li>
        <li><span class="cma-tool__strong">Registry</span>, server-breed en dus wél voor http.sys-antwoorden: <code>HKLM\SYSTEM\CurrentControlSet\Services\HTTP\Parameters</code> → DWORD <code>DisableServerHeader = 1</code>, daarna reboot of <code>net stop http /y &amp;&amp; net start w3svc</code>. Dit is een servergerelateerde ingreep, geen site-instelling — overleg met de beheerder van de machine.</li>
    </ul>
    <h3>X-Powered-By verdwijnt niet via web.config</h3>
    <p>In <code>&lt;customHeaders&gt;</code> staat <code>&lt;remove name="X-Powered-By" /&gt;</code>, maar dat haalt alleen weg wat <span class="cma-tool__em">IIS</span> toevoegt. Staat <code>expose_php</code> aan, dan zet PHP zelf een <code>X-Powered-By: PHP/8.4.5</code> op elke response en die glipt er dwars doorheen — je hebt de webserverversie verborgen en de PHP-versie alsnog gepubliceerd. Zet daarom <code>expose_php = Off</code> in <code>php.ini</code> en recycle de app-pool. De check-tabel op <a href="documentation.php?topic=iis_config">IIS-configuratie</a> laat zien of deze site hem nog verstuurt.</p>

    <p>Omdat dit per server verschilt, staat er in de check-tabel op <a href="documentation.php?topic=iis_config">IIS-configuratie</a> een live meting: die doet een request op de eigen site en laat zien of er nog een <code>Server</code>-header meekomt. Vertrouw die meting, niet de aanwezigheid van het attribuut in <code>web.config</code>.</p>

    <h2>Belt-and-suspenders: default Content-Type</h2>
    <p>In <code>templates/web.config.template</code> — en uitsluitend daar, niet in <code>cma/web.config</code> — staat een outbound-rewrite die een lege <code>Content-Type</code> respons-header overschrijft naar <code>text/html; charset=UTF-8</code>:</p>
    <pre><code>&lt;outboundRules&gt;
    &lt;rule name="Default Content-Type to text/html" preCondition="ContentTypeMissing"&gt;
        &lt;match serverVariable="RESPONSE_Content-Type" pattern=".*" /&gt;
        &lt;action type="Rewrite" value="text/html; charset=UTF-8" /&gt;
    &lt;/rule&gt;
    &lt;preConditions&gt;
        &lt;preCondition name="ContentTypeMissing"&gt;
            &lt;add input="{RESPONSE_Content-Type}" pattern="^$" /&gt;
        &lt;/preCondition&gt;
    &lt;/preConditions&gt;
&lt;/outboundRules&gt;</code></pre>
    <p>Waarom: als PHP doodgaat vóór een header gezet is (fatal error, lege <code>default_mimetype</code>, output-buffer breuk), gaat de response zonder Content-Type de deur uit. Mobile Safari — vooral als geïnstalleerde PWA — combineert dit met onze <code>X-Content-Type-Options: nosniff</code> en weigert MIME-sniffing, met als gevolg dat de pagina als <span class="cma-tool__strong">download</span> wordt aangeboden ("Download logreader.php?"). De regel vuurt alleen als de header echt leeg is — door PHP gezette Content-Types blijven onaangeroerd.</p>

    <h2>App-pool recycle</h2>
    <p>Touch op <code>web.config</code> triggert een app-pool recycle in IIS. Het deploy-webhook script doet dit standaard na een succesvolle pipeline; je kan het handmatig forceren met:</p>
    <pre><code>copy /b web.config +,, </code></pre>
    <p>Een recycle is niet nodig om nieuwe code te laten draaien: de deploy en <a href="tools.php?tool=clearcache" target="_top">Cache leegmaken</a> verversen de scripts die op schijf veranderd zijn (zie hieronder); de tool <a href="tools/opcache_reset.php" target="_top">OPcache reset</a> doet hetzelfde.</p>
    <h2>OPcache verversen zonder herstart</h2>
    <p><code>opcache_reset()</code> leegt OPcache niet meteen: het plant een herstart, en die gaat pas door als geen enkel php-proces nog een verzoek afhandelt. Zolang hij wacht, staat OPcache uit en compileert elk verzoek alle PHP opnieuw. Op een server met verkeer, of met een proces dat vastzit, kan dat uren duren; dan helpt alleen een herstart van IIS. Daarom roept het platform <code>opcache_reset()</code> nergens aan (<code>OpcacheTest</code> faalt erop).</p>
    <p><code>Opcache::ververs()</code> maakt alleen de scripts ongeldig waarvan het bestand een andere wijzigingstijd heeft dan bij het compileren (<code>opcache_invalidate()</code>): gecompileerde code hangt alleen af van het bestand, dus dat is precies wat niet meer klopt. Het werkt meteen, voor alle php-processen (ze delen het geheugen van OPcache), en OPcache blijft aan. <code>deploy.php</code> doet dit na een geslaagde pipeline (stap 4e2), <a href="tools.php?tool=clearcache" target="_top">Cache leegmaken</a> en <code>Cache::clearAll()</code> ook. Het scherm <a href="tools.php?tool=cache" target="_top">Cache</a> meldt een wachtende herstart (<code>restart_pending</code>).</p>
    <p>Hoe vaak OPcache zelf kijkt of een bestand veranderd is (<code>opcache.revalidate_freq</code>) zet <code>Opcache::stelControleIn()</code> per verzoek, met de instelling <span class="cma-tool__strong">Controle op gewijzigde PHP</span> (<code>OPCACHE_REVALIDATE_FREQ</code>). Automatisch (-1) is dat 60 seconden op acceptatie en productie, en elders de waarde van <code>php.ini</code>: een ontwikkelmachine staat vaak op test (T), en daar moet een bewerkt bestand meteen gelden. Op test kan de instelling zelf op 60. Elke controle is een <code>stat()</code> per geladen bestand, onder Windows ongeveer 20 µs: bij 100 tot 450 bestanden per verzoek 2 tot 9 ms. Een site met een eigen <code>_bootstrap.php</code> (zonder <code>Bootstrap::init()</code>) roept <code>stelControleIn()</code> zelf aan zodra de omgeving bekend is.</p>
    <h2>Cache bekijken en legen</h2>
    <p>Het scherm <a href="tools.php?tool=cache" target="_top">Cache</a> laat zien wat er in de cache staat, per soort
    (<code>Cache::inventaris()</code>): de cache-items van <code>Cache::set()</code>/<code>retrieve()</code> per begin van de sleutel, de
    bestanden van <code>Cache::saveFile()</code> per begin van de naam, de mappen en losse bestanden in de cachemap, met aantal, grootte,
    verlopen, oudste en nieuwste. Verder welke achterkant de site kiest en waarom, APCu (het php-proces dat de pagina toont) en OPcache
    met de instellingen die bepalen of legen werkt (<code>restrict_api</code>, <code>file_cache</code>, <code>validate_timestamps</code>,
    <code>enable_cli</code>). Per soort legen gaat met <code>Cache::legenSoort()</code>, verlopen items opruimen met
    <code>Cache::verlopenOpruimen()</code>; dat gebeurt ook vanzelf, eens per etmaal na een verzoek dat iets bewaart (het moment staat als
    tijdstempel van <code>.verlopen_opgeruimd</code> in de cachemap). Mappen van de site in de cachemap (sync-hashes, slotbestanden, metingen, pdf's) staan er ter
    informatie en zijn niet te legen; alleen <code>cma</code>, <code>twig</code> en <code>htmlpurifier</code> zijn van de cache zelf.
    <a href="tools.php?tool=clearcache" target="_top">Cache leegmaken</a> legt alles in één keer leeg; van de cachemap alleen de
    cache-items (<code>Cache::itemBestandenLegen()</code>) en de <code>saveFile()</code>-bestanden, nooit de mappen van de site. Met
    <code>?api=1</code> (Cypress) legt hij dezelfde cachemap leeg en antwoordt hij met JSON.</p>
    <p><span class="cma-tool__strong">Een stand in plaats van het uur in de naam.</span> <code>Cache::saveFile($naam, $inhoud, $stand)</code>
    zet de stand (het uur, een codeversie) als eerste regel in het bestand; <code>Cache::loadFile($naam, $stand)</code> geeft bij een
    andere stand <code>null</code>. Zo blijft er één bestand dat wordt overschreven, in plaats van elk uur een nieuw dat niemand opruimt.</p>
    <p><span class="cma-tool__strong">Gecompileerde Twig-templates</span>: leegt <a href="tools.php?tool=clearcache" target="_top">Cache leegmaken</a> ook <code>.cache/twig</code> (recursief) en toont het die als eigen regel <span class="cma-tool__strong">Twig</span> — maar alléén op sites waar die map bestaat. Twig's <code>auto_reload</code> hercompileert normaal vanzelf bij een gewijzigde <code>.twig</code>-mtime; je hebt de handmatige clear nodig na een deploy die templates met een óudere mtime terugzet, of na een wijziging in de Twig-opties, filters of globals — die worden namelijk in de gecompileerde PHP-klasse gebakken.</p>
    <p><span class="cma-tool__strong">Let op — een recycle flusht OPcache niet altijd.</span> Onder PHP-FastCGI worden de <code>php-cgi.exe</code>-processen (en dus de OPcache-SHM) alleen herstart als IIS ze echt recyclet. Twee veelvoorkomende oorzaken dat dat níét gebeurt: (1) de FastCGI-instelling <code>monitorChangesTo</code> in <code>applicationHost.config</code> wijst naar <code>php.ini</code> i.p.v. het getouchte <code>web.config</code>, dus een touch op web.config herstart PHP niet; (2) <code>opcache.file_cache</code> staat aan, waardoor OPcache zich na een herstart meteen weer vanaf schijf vult. Los daarvan kan <a href="tools.php?tool=clearcache" target="_top">Cache leegmaken</a> OPcache niet verversen als <code>opcache.restrict_api</code> is gezet op een pad buiten de CMA, of als OPcache uit staat tot een geplande herstart; dan raakt het <code>web.config</code> aan en krijgt OPcache in de statusrij een ⚠ in plaats van een groen vinkje. Het scherm <a href="tools.php?tool=cache" target="_top">Cache</a> leest en markeert de instellingen die dat bepalen. <code>.user.ini</code> kan deze <code>PHP_INI_SYSTEM</code>-instellingen niet overschrijven — alleen <code>opcache.validate_timestamps</code>/<code>revalidate_freq</code> zijn daar te zetten (zet <code>validate_timestamps=1</code> zodat gewijzigde bestanden vanzelf worden opgepikt).</p>

    <h2>Troubleshooting</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-340">Symptoom</th><th>Oorzaak / Fix</th></tr></thead>
        <tbody>
            <tr><td><code>/cma/dashboard</code> → 404, <code>/cma/dashboard.php</code> werkt wél</td><td>De CMA-routes leven in het <span class="cma-tool__strong">parent</span> web.config (zie callout boven). Meest voorkomende oorzaken: (0) <span class="cma-tool__strong">de routes staan er wel, maar worden nooit bereikt</span> — een regel met <code>stopProcessing="true"</code> die op <code>/cma/…</code> matcht staat ervóór en stopt de keten (ook die van <code>cma/web.config</code>); de live-check "volgorde" bovenaan wijst hem aan en verplaatst hem met één knop. (1) <span class="cma-tool__strong">CMA-routes ontbreken in de parent web.config</span> — run <code>composer update stenversonline/platform</code> (past ze automatisch + fail-safe toe) of migratie <code>9.9.0</code>; de live-check "Parent web.config: CMA friendly-URL routes" bovenaan toont dit direct. (2) <span class="cma-tool__strong">URL Rewrite Module is niet geïnstalleerd</span> (een Windows-update kan hem verwijderen) — herinstalleer van <a href="https://www.iis.net/downloads/microsoft/url-rewrite" target="_blank" rel="noopener">iis.net/downloads/microsoft/url-rewrite</a>. (3) <span class="cma-tool__strong"><code>applicationHost.config</code> heeft <code>&lt;section name="rewrite" overrideMode="Deny"/&gt;</code></span> waardoor web.config-rewrites genegeerd worden — zet om naar <code>Allow</code>. <span class="cma-tool__strong">Niet nodig:</span> cma/ als IIS Application inrichten — de parent-routes werken ongeacht of cma/ een Application of Virtual Directory is.</td></tr>
            <tr><td><code>/cma/preferences</code> → 404 (en <code>/cma/dashboard</code> ook)</td><td>Zelfde diagnose als hierboven — alle extensionless URLs in de child-config falen samen.</td></tr>
            <tr><td>Alle schone <code>/cma/…</code>-URLs → 404, <code>*.php</code> wel 200</td><td>Een regel met <code>stopProcessing</code> staat vóór het CMA-blok en stopt de keten. Zie callout hierboven en de <a href="documentation.php?topic=iis_config">live-check</a> bovenaan deze pagina.</td></tr>
            <tr><td><code>/cma/dashboard.php</code> → 500 Server Error</td><td>Allowed server variables niet ontgrendeld. Zie <a href="documentation.php?topic=installation">Installatie</a>.</td></tr>
            <tr><td><code>/cma/tools/&lt;naam&gt;</code> → 404 maar <code>?tool=&lt;naam&gt;</code> werkt wel</td><td>URL Rewrite Module ontbreekt of de "CMA Tools Friendly URL" regel staat niet in de site-root web.config.</td></tr>
            <tr><td><code>/cma/tools?tool=X</code> verliest de <code>?tool=X</code></td><td>De Tools Directory rewrite-rule in <code>cma/web.config</code> mist <code>appendQueryString="true"</code>. Dit staat standaard aan — run <code>composer update stenversonline/platform</code>.</td></tr>
            <tr><td>Site geeft IIS default 404, niet cma/404.php</td><td><code>cma/404.php</code> bestaat niet op disk (Installer-sync incompleet). Run <code>composer update stenversonline/platform</code>.</td></tr>
            <tr><td>Mobile Safari prompts "Download logreader.php?"</td><td>Gefixed via @-suppress op file_put_contents in delete-handler zodat warnings niet de Location-redirect breken.</td></tr>
            <tr><td>Alle iconen zijn onzichtbaar — de tekst ernaast staat er wel, alleen het symbooltje ontbreekt</td><td>IIS antwoordt met <span class="cma-tool__strong">404</span> op elke extensie die niet in <code>&lt;staticContent&gt;</code> staat, en <code>.woff</code>, <code>.woff2</code> en <code>.ttf</code> staan er van huis uit niet bij. Het iconenfont komt dan nooit aan, de <code>::before</code>-glyphs vallen terug op niets, en dat leest als een stylingfout terwijl er gewoon een bestand ontbreekt. <span class="cma-tool__strong">Herkennen:</span> netwerktabblad van de browser → een 404 op het <code>.woff</code>; of <code>document.fonts.check('16px &lt;fontnaam&gt;')</code> in de console, die geeft dan <code>false</code>. <span class="cma-tool__strong">Fix:</span> registreer de drie extensies in <code>&lt;system.webServer&gt;&lt;staticContent&gt;</code>, elk met een <code>&lt;remove&gt;</code> ervóór — zonder die remove weigert IIS een dubbele registratie en zet de hele site op <code>500.19</code>. De live-check "MIME-types voor webfonts" bovenaan deze pagina meet het. Nieuwe installaties krijgen het uit <code>templates/web.config.template</code>, maar een bestaande <code>web.config</code> wordt door de Installer nooit overschreven, dus daar voeg je het met de hand toe.</td></tr>
            <tr><td>Een endpoint dat JSON teruggeeft (<code>deploy_status.php</code>, een eigen cron-URL) wordt in de browser als <span class="cma-tool__strong">download</span> aangeboden</td><td>Derde variant van dezelfde familie, en deze is zelf-toegebracht: <code>Content-Type: application/json</code> sámen met onze <code>X-Content-Type-Options: nosniff</code> laat Safari — de geïnstalleerde PWA op iOS voorop — weigeren te raden, dus biedt hij het antwoord aan als bestand. Vervelend precies wanneer het pijn doet: zo'n endpoint open je met een browser omdat de site stuk is. <span class="cma-tool__strong">Fix:</span> antwoord in de vorm waar om gevraagd is — <code>text/html</code> in <code>Accept</code> (een browser die navigeert) krijgt een pagina met dezelfde inhoud erin, al het andere (expliciete <code>application/json</code>, <code>*/*</code> van curl, helemaal geen <code>Accept</code>, of <code>?format=json</code>) krijgt JSON. <code>deploy_status.php</code> doet dat.</td></tr>
            <tr><td>Een pagina die lang werk doet (crawl, import, batch) biedt zichzelf aan als <span class="cma-tool__strong">download</span> zodra je hem start</td><td>Zelfde eindsymptoom, andere oorzaak: niet een ontbrekende header maar een <span class="cma-tool__strong">afgekapt antwoord</span>. IIS kent FastCGI twee limieten toe — <code>activityTimeout</code> (standaard 30 s zónder uitvoer) en <code>requestTimeout</code> (standaard 90 s tótaal, hoeveel er ook gestuurd wordt). Loopt het verzoek daaroverheen, dan breekt IIS het af; de browser houdt een half antwoord over zonder bruikbare <code>Content-Type</code>, en met <code>nosniff</code> erbij weigert hij te raden en biedt het bestand aan om te bewaren. Progressieve uitvoer (<code>flush()</code> per stap) helpt tegen <code>activityTimeout</code> maar niet tegen <code>requestTimeout</code>. <span class="cma-tool__strong">Fix:</span> laat zo'n pagina het werk niet zélf doen maar inplannen — een vlag of een klok zetten die een geplande taak oppakt. Timeouts ophogen verplaatst de grens alleen; een taak die minuten duurt hoort niet in een webverzoek.</td></tr>
            <tr><td>Vier <code>session_*</code>-waarschuwingen ("headers have already been sent", <code>_bootstrap.php</code> regel 172 t/m 195) boven aan het scherm <span class="cma-tool__strong">Cache leegmaken</span></td><td>De tool schrijft eerst een "even geduld"-melding weg en sluit daarvoor élke output-buffer (<code>ob_end_flush</code> + <code>flush</code>), zodat je meteen iets ziet bij een grote cache. Vanaf dat moment zijn de headers verstuurd. Werd de bootstrap dáárna pas geladen, dan kwam het sessieblok in <code>_bootstrap.php</code> aan de beurt terwijl dat niet meer kon: vier waarschuwingen op een rij, en — vervelender dan de melding — de sessie van dat verzoek belandde op het standaardpad in plaats van de sessiemap van de site, waardoor de tool ook de verkeerde map telde en opruimde. De bootstrap wordt nu vóór de eerste uitvoer geladen. <code>ClearCacheBootstrapVolgordeTest</code> bewaakt die volgorde. Zie je dit tóch nog: kijk of er iets ánders vóór de bootstrap uitvoer doet — de eerste regels van de paginabron wijzen de bron aan.</td></tr>
            <tr><td>OPcache/APCu lijkt nooit leeg — "Gecachte scripts" (of het APCu/App-cache aantal) blijft na Cache leegmaken op hetzelfde aantal staan</td><td>Dat is normaal. OPcache wordt niet geleegd maar ververst: alleen de scripts die op schijf veranderd zijn, worden ongeldig (<span class="cma-tool__em">Ververst</span> onder "Toon details"); de rest is gelijk aan het bestand en blijft staan. <code>_bootstrap.php</code> draait bij élk request en vult APCu en de App-cache meteen weer met de kern-werkset; de regel <span class="cma-tool__em">Direct na legen</span> van APCu staat dan op 0. APCu is per php-proces: de andere processen vinden hun oude waarden niet meer doordat <code>Cache::geheugenLegen()</code> een nieuwe generatie schrijft. Staat OPcache op een ⚠ of ✗, dan kon hij vanaf hier niet ververst worden: <code>opcache.restrict_api</code> buiten de CMA, of OPcache staat uit tot een geplande herstart (het scherm <a href="tools.php?tool=cache" target="_top">Cache</a> meldt dat; een herstart van IIS helpt). Zie de secties <span class="cma-tool__strong">App-pool recycle</span> en <span class="cma-tool__strong">OPcache verversen zonder herstart</span> hierboven.</td></tr>
        </tbody>
    </table>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=installation">Installatie</a>, <a href="documentation.php?topic=deployment">Deployment</a> (web.config touch voor recycle), <a href="documentation.php?topic=security">Beveiliging</a> (security-headers).
    </div>
    <?php
}

// -------------------------------------------------------------------------
// VOOR ONTWIKKELAARS
// -------------------------------------------------------------------------

function render_doc_architecture(): void
{
    ?>
    <h1>Architectuur</h1>
    <p class="docs-meta">Hoe het platform is opgebouwd: lagen, namespaces, boot sequence, en wat van legacy ASP komt.</p>

    <h2>Lagen</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-170">Map</th><th>Namespace</th><th>Inhoud</th></tr></thead>
        <tbody>
            <tr><td><code>src/helpers/</code></td><td><code>App\Library\*</code> (PSR-4, Composer-autoloaded)</td><td>Stateless static-method helpers: Database, Application, Bootstrap, Request, Response, RecordSet, SQL, Session, Email, etc. Worden door alle consumer-sites geconsumeerd via composer.</td></tr>
            <tr><td><code>library/</code></td><td>—</td><td>Gedeelde frontend: jQuery, CSS, JS, plus legacy <code>lib_*.inc</code> include files met procedurele helpers. <code>library/webcomponents/</code> bevat alle <code>lib-*</code> web components.</td></tr>
            <tr><td><code>cma/</code></td><td><code>Cma\*</code> (eigen autoloader <code>cma/autoload.php</code>)</td><td>CMA admin-applicatie. Entry: <code>bootstrap.inc</code>. <code>cma/classes/Services/</code> bevat service-classes (BackupService, MigrationService, MenuService, JsonFormService, etc.). <code>cma/webcomponents/</code> bevat <code>cma-*</code> componenten.</td></tr>
            <tr><td><code>templates/</code></td><td>—</td><td>Project-level templates (<code>.template</code> extensie). Eenmalig gekopieerd bij de eerste install van een consumer-site; daarna nooit overschreven.</td></tr>
        </tbody>
    </table>

    <h2>Namespace conventies</h2>
    <ul>
        <li><span class="cma-tool__strong"><code>App\Library\*</code></span> — PSR-4 mapping naar <code>src/helpers/</code> via composer.json. Wordt door Composer's autoloader gevonden zonder require's.</li>
        <li><span class="cma-tool__strong"><code>Cma\*</code></span> — laadt zichzelf via <code>cma/autoload.php</code> (geladen door <code>bootstrap.inc</code>): <code>Cma\Foo</code> is <code>classes/Foo.php</code>, <code>Cma\Services\Foo</code> is <code>classes/Services/Foo.php</code>. Een bestand met meer dan één klasse (<code>SqlModel.php</code>, <code>FormDataProvider.php</code>, &hellip;) staat in <code>CMA_CLASSMAP</code>; <code>CmaAutoloaderTest</code> controleert dat die lijst klopt en dat elke klasse zonder bootstrap te laden is. Een request laadt daardoor alleen de klassen die hij gebruikt (een log-POST 4 bestanden in plaats van 61). Bewust niet de Composer-autoloader: de <code>cma/</code>-map wordt naar de site gekopieerd en Composer zou de kopie in <code>vendor/</code> laden. Een nieuwe klasse hoeft nergens meer te worden aangemeld.</li>
        <li><span class="cma-tool__strong">Formulierservices zijn objecten op een <code>Context</code>.</span> <code>BaseFormService</code> en zijn erfgenamen (<code>ListService</code>, <code>OptionsService</code>, <code>RecordService</code>, <code>JsonFormService</code>, <code>TreeService</code>, <code>SubformService</code>, <code>TableService</code>) hebben een constructor met een <code>Cma\Context</code> (verbinding, instellingen, gebruiker, klok). Aanroepen doe je met <code>ListService::forSite()-&gt;getListData(...)</code>: één instantie per context, dus per request. Services van dezelfde context delen hun request-geheugen (formulierdefinities, toegangsniveaus) via <code>Context::memo()</code>. Een test gebruikt een eigen <code>Context::forTest(...)</code> of laat <code>TestHarness::reset()</code> een verse context maken; <code>TestHarness::setFormDefs([...])</code> zet formulierdefinities in de cache. <code>BaseFormService::clearAllFormDefCache()</code> blijft statisch (leegt de cache van de huidige context en de gedeelde cachegroep).</li>
    </ul>
    <p>De reden voor het splits: <code>App\Library\</code> moet ook werken in standalone contexten (CLI-scripts, deploy webhooks) waar <code>cma/bootstrap.inc</code> mogelijk niet draait. Composer autoload is genoeg om die te bereiken.</p>

    <h2>strict_types</h2>
    <p>Nieuwe PHP-bestanden beginnen met <code>declare(strict_types=1);</code> (als eerste statement, na het kopcommentaar). Bestanden worden per map omgezet; welke map strikt is staat in <code>StrictTypesTest::STRICT</code>, en die test faalt als een bestand in zo'n map de declaratie mist. Strict types geldt voor aanroepen <span class="cma-tool__em">vanuit</span> het bestand met de declaratie: een helper die een int of <code>null</code> van een niet-strikte aanroeper doorgeeft aan een interne functie (<code>strtotime($dateValue)</code>, <code>strtolower($key)</code> met een numerieke arraysleutel, <code>trim(null)</code>), krijgt dan een <code>TypeError</code>. Operatoren (<code>.</code>, <code>+</code>) en <code>(string)</code>-casts zijn niet strikt. Bij het omzetten van een map: cast expliciet op de plek waar het type onzeker is (Access en PDO leveren alles als string), laat een <code>preg_replace()</code> met <code>?? $origineel</code> terugvallen, en draai <code>scripts/strict_types_fuzz.php</code> op de boom vóór en na de omzetting en vergelijk: elke aanroep die eerst werkte en nu <code>ex:TypeError</code> geeft, is een gat dat de tests niet raken.</p>

    <p><span class="cma-tool__strong">Stand van de omzetting:</span> strikt zijn <code>src/helpers</code> (behalve <code>ErrorHandler</code>, dat fouten rendert terwijl het systeem faalt), <code>cma/classes</code> en <code>cma/classes/Services</code> (tijdelijk behalve de lijstrenderaars <code>JsonFormService</code>, <code>TableService</code>, <code>SubformService</code>, <code>TreeService</code> en <code>FormDataProvider</code>, die nog worden opgedeeld; ze geven <code>htmlspecialchars()</code> ints uit niet-Access-kolommen), <code>cma/classes/Sql</code> en <code>cma/api</code>. Niet omgezet: de pagina's in <code>cma/*.php</code>, <code>cma/tools</code>, <code>cma/wizards</code> en <code>cma/migrations</code> (HTML met ingebakken PHP en zonder unittests: de winst is klein en een TypeError op een beheerpagina is hier niet te toetsen), en <code>src/ajax</code> en <code>src/library</code> (de ASP-compatibiliteitslaag: Cdate, Dictionary en FileSystemObject leunen bewust op losse typering zoals VBScript die had). <code>cma/api</code> is alleen statisch gecontroleerd (PHPStan niveau 9 op scalaire aanroepen); draai de Cypress-API-specs na een omzetting op een testsite.</p>

    <h2>Boot sequence</h2>
    <ol>
        <li><span class="cma-tool__strong">IIS request komt binnen</span> — web.config rewrites routen naar <code>_bootstrap_wrapper.php</code> of een specifiek PHP-bestand.</li>
        <li><span class="cma-tool__strong">_bootstrap.php</span> (auto-prepended) draait — laadt <code>vendor/autoload.php</code>, registreert <code>App\Library\</code> autoload, en roept <code>App\Library\Bootstrap::init()</code> aan.</li>
        <li><span class="cma-tool__strong">Bootstrap::init()</span> draait in volgorde: <code>initEncoding</code>, <code>initSession</code>, <code>loadConstants</code>, <code>detectAndLoadEnv</code> (kiest welke .env), <code>configureErrorDisplay</code> (op basis van omgeving), <code>sqliteEmergencyRecovery</code> (als de flag staat), <code>loadDotenv</code> (ingebouwde <code>EnvFile</code>-parser, geen phpdotenv), <code>initApplication</code> (zet <code>$GLOBALS['Application']</code> op), <code>registerErrorHandler</code>, en de loadLegacy* steps.</li>
        <li><span class="cma-tool__strong">cma/bootstrap.inc</span> wordt door tools/admin-pagina's met <code>require_once __DIR__ . '/../bootstrap.inc'</code> geladen — definieert <code>CMA_APP_VERSION</code>, laadt alle <code>Cma\</code> classes via require_once, registreert <code>EmailLogService</code> afterSend hook (met <code>class_exists</code> guard), doet migratie-controle voor admins.</li>
        <li><span class="cma-tool__strong">Het target script</span> (de tool / form.php / main.php) draait. Na een succesvolle login landt de gebruiker op <code>/cma/main.php</code> (niet op de <code>/cma/dashboard</code> friendly-URL). Gebruikers- en groepenbeheer staat onder <span class="cma-tool__strong">Alle beheerstools → Beveiliging</span>.</li>
    </ol>

    <h2>Legacy ASP-erfenis</h2>
    <p>De codebase is een conversie van een originele Classic ASP applicatie. Veel patronen weerspiegelen dat:</p>
    <ul>
        <li><span class="cma-tool__strong">RecordSet</span> — ADO-cursor emulatie boven PDOStatement. <code>$rs-&gt;EOF</code>, <code>$rs-&gt;Fields['kolom']</code>, <code>$rs-&gt;MoveNext()</code> komen letterlijk uit het ASP-tijdperk. Zie <a href="documentation.php?topic=database">Database &amp; RecordSet</a>.</li>
        <li><span class="cma-tool__strong">SQL::postString / SQL::postNumber</span> — escaping-helpers met "post" in de naam (ASP-jargon voor "form post variable"). Acceptabel in legacy code; nieuw werk gebruikt prepared statements.</li>
        <li><span class="cma-tool__strong">global.asa.php</span> — legacy locatie voor app-bootstrapping en secrets. In ASP was <code>global.asa</code> het standaard application-onload script.</li>
        <li><span class="cma-tool__strong">Application::get/set</span> — wrapper rond <code>$GLOBALS['Application']</code>, geïnspireerd op ASP's <code>Application</code> object.</li>
        <li><span class="cma-tool__strong">Herhaalde formuliervelden</span> — meerdere velden met dezelfde naam zonder <code>[]</code> (checkboxen <code>name=deelnemers</code>, een <code>&lt;select multiple name=personen&gt;</code>) geven in <code>$_POST</code>/<code>$_GET</code> de waarden samengevoegd als <code>"a, b"</code>, zoals ASP's <code>Request.Form</code>. PHP zelf houdt alleen de laatste waarde; <code>Request::joinRepeatedFields()</code> (aan het begin van <code>Bootstrap::init()</code>) herstelt dat uit de ruwe querystring en de urlencoded body. Zijn alle waarden gelijk, dan blijft het één waarde. Namen met <code>[]</code> blijven PHP-arrays. Een multipart-formulier (met bestandsupload) valt erbuiten: die body is niet leesbaar.</li>
        <li><span class="cma-tool__strong">Veel <code>.inc</code> files</span> in <code>library/</code> — ASP gebruikte <code>.inc</code> voor include-bestanden; PHP-conversies behielden de extensie.</li>
        <li><span class="cma-tool__strong">ODBC-driver standaard</span> — historische binding aan MS Access (<code>.mdb</code>) databases. PDO ODBC is daarbovenop gebouwd; SQL Server en MySQL zijn ook ondersteund maar minder uitgewerkt.</li>
    </ul>

    <h2>Service classes</h2>
    <p>Hoger-niveau orkestratie zit in <code>cma/classes/Services/</code>. Belangrijkste:</p>
    <ul>
        <li><code>BackupService</code> — DB-backup workflow, zie <a href="documentation.php?topic=backups">Backups</a>.</li>
        <li><code>MigrationService</code> — migration runner, zie <a href="documentation.php?topic=migrations">Platform updates schrijven</a>.</li>
        <li><code>JsonFormService</code> + <code>JsonFormLoader</code> + <code>JsonFormRenderer</code> — JSON form pipeline, zie <a href="documentation.php?topic=json_forms">JSON-gedreven formulieren</a>.</li>
        <li><code>ListService</code>, <code>TableService</code>, <code>TreeService</code> — list / detail rendering en navigatie.</li>
        <li><code>Logger</code> + <code>PerformanceLogger</code> — server-side logging, zie <a href="documentation.php?topic=logs">Logs &amp; monitoring</a>.</li>
        <li><code>MenuService</code> — leest bij voorkeur <code>data/cma_menu.json</code> via <code>CONFIG_PATH</code>, met legacy-terugval naar <code>data/menu.json</code> (géén fallback naar <code>cma/config/</code>; ontbreken beide, dan is het menu leeg). Zie <a href="documentation.php?topic=json_config">JSON-configuratie</a>.</li>
        <li><code>SystemSettings</code> — leest env-vars zoals <code>PERF_LOG_ENABLED</code> / <code>CACHE_LOG_ENABLED</code> + persisted UI-settings.</li>
    </ul>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=new_tool">Een CMA-tool toevoegen</a>, <a href="documentation.php?topic=database">Database &amp; RecordSet</a>.
    </div>
    <?php
}

function render_doc_routing(): void
{
    ?>
    <h1>URL-routing &amp; deep links</h1>
    <p class="docs-meta">Hoe een schone URL als <code>/cma/form/&lt;form&gt;/&lt;id&gt;</code> de lijst (de actieve view) én het record opent — en waar dat kan misgaan.</p>

    <p>Er is <span class="cma-page__strong">één canoniek URL-contract</span> met twee helften die elkaar spiegelen:</p>
    <ul>
        <li><span class="cma-page__strong">Server</span> — <code>Cma\FormRoute</code> (<code>cma/classes/FormRoute.php</code>) normaliseert <span class="cma-page__strong">elke</span> parameter-spelling die de rewrite-rules of legacy-links kunnen sturen naar één route-state. <code>form.php</code> leest routing <span class="cma-page__strong">alleen</span> hieruit.</li>
        <li><span class="cma-page__strong">Client</span> — <code>cma/assets/js/url-manager.js</code> (<code>window.CMA.url</code>) is de enige plek die schone URL's parseert (<code>parse</code>) en bouwt (<code>build</code> voor de browser-URL, <code>toPageUrl</code> voor de interne <code>form.php</code>-fetch).</li>
    </ul>

    <h2>De keten</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-230">Stap</th><th>Wat er gebeurt</th></tr></thead>
        <tbody>
            <tr><td><code>cma/web.config</code> (IIS rewrite)</td><td><code>/cma/form/opleidingen/4984</code> → <code>main.php?page=form.php?form=opleidingen&amp;formID=4984</code>. De record-id komt binnen als <code>formID</code>; subforms als <code>popup</code>/<code>popupID</code>.</td></tr>
            <tr><td><code>main.php</code> (nomenu)</td><td>Splitst de <code>page</code>-querystring, zet de params in <code>$_GET</code>, en <code>include</code>t <code>form.php</code>.</td></tr>
            <tr><td><code>Cma\FormRoute::fromRequest()</code></td><td>Leest <code>form</code>, en de record-id uit (in volgorde) <code>ID</code> → <code>id</code> → <code>formID</code>; <code>new</code> → nieuw record; <code>popup</code>/<code>popupID</code> → subform met parent-id uit <code>formID</code>; <code>New=Y</code>, <code>copy=Y</code>, <code>parentID</code>, <code>parentField</code>, <code>view</code>.</td></tr>
            <tr><td><code>form.php</code></td><td>Zet <code>data-record-id</code> + body-classes (<code>has-record</code>, <code>mode-tree/table</code>) op basis van de route. De controller laadt het record náást de lijst. In nomenu-modus gaat alleen de body-inhoud naar de shell, voorafgegaan door de config-scripts uit de <code>&lt;head&gt;</code> (<code>FormTemplate::headScriptsForShell</code>); het init-script aan het eind van de body zit al in die inhoud en mag niet ook vooraf worden uitgestuurd, anders ontstaan twee controllers die elk de lijst, de boom en de keuzelijsten ophalen.</td></tr>
        </tbody>
    </table>

    <h2>De root-cause die dit oploste</h2>
    <p>De rewrite-rules stuurden de record-id als <code>formID</code>, maar <code>form.php</code> las een record-id alleen uit <code>id</code>/<code>ID</code> — en <code>formID</code> alléén binnen de popup-tak (als parent-id). Een top-level deep link <code>/cma/form/&lt;form&gt;/&lt;id&gt;</code> liet daardoor wél de lijst zien maar opende het record nooit; het werkte alleen toevallig als de client de URL eerst herschreef. Door <code>FormRoute</code> <code>formID</code> als eersteklas record-id te laten lezen, opent de deep link nu server-side — ongeacht welke JS-bundle een consumer-site draait.</p>

    <h2>Legacy deep links</h2>
    <p>Aan de oude vorm <code>/cma/default.asp?FormID=&lt;n&gt;&amp;ID=&lt;x&gt;</code> (en de <code>.php</code>-variant, en <code>details.php</code>) hangen bestaande CMA-monitoring-regels, verstuurde mails en bookmarks. Die blijven werken: <code>Cma\LegacyFormLink</code> (aangeroepen door <code>default.php</code> en <code>main.php</code>) zet het id met <code>Cma\FormIdResolver</code> om naar de formuliernaam en stuurt met een 302 door naar <code>/cma/form/&lt;naam&gt;[/&lt;id&gt;]</code>; overige querystring-parameters blijven behouden. Het doel is altijd een relatief pad onder <code>/cma/</code> (geen open redirect). Een onbekend id geeft een 404 met melding en een regel in het log, nooit een leeg of verkeerd formulier.</p>
    <p>Dezelfde omzetting geldt voor de API-ingangen (<code>form_api.php</code>, <code>api/form_list.php</code>, <code>api/form_subform.php</code>, <code>api/form_record.php</code>): een numerieke <code>formId</code> wordt eerst naar de naam vertaald (onbekend: 404 JSON <code>unknown_form_id</code>, ongeldig: 400 <code>invalid_form_id</code>). De rechtencontrole blijft op de naam; de omzetting verleent geen toegang. Intern bestaan er geen numerieke formulierpaden meer: services en <code>FormDataProvider</code> werken op de formuliernaam. Een formulier zonder <code>sourceFormId</code> is langs deze weg niet bereikbaar &mdash; dat is geen legacy-formulier.</p>

    <h2>Actieve view, geen geforceerde tree</h2>
    <p><code>toPageUrl()</code> forceert bewust <span class="cma-page__strong">geen</span> <code>view=tree</code> meer. Zonder expliciete <code>?view=</code> kiest <code>form.php</code> de persisted lijst-modus (cookie <code>cma_listMode_&lt;form&gt;</code>, fallback <code>cma_lastViewMode</code>) — dus de deep link opent de lijst in de view die de gebruiker laatst gebruikte.</p>

    <h2>Formulieren in het tools-venster</h2>
    <p>Een paar beheerformulieren (<code>users</code>, <code>groups</code>, <code>contentblocks</code>, <code>_menus</code>, <code>cmamonitoring</code>, <code>marketingurl</code>, <code>modulesettings</code>, <code>emaillog</code>) staan ook in Alle tools. De namen en hun aliassen staan op één plek, <code>$formBackedTools</code> in <code>tools.php</code>. Zo'n formulier is op twee manieren te openen: <code>/cma/form/&lt;form&gt;</code> als gewoon formulier, en <code>/cma/tools?form=&lt;form&gt;</code> (of met een alias: <code>/cma/tools/users</code>, <code>?tool=users</code>) in het tools-venster, met Alle tools erboven. Een item in het tools-menu laadt <code>form.php?form=&lt;form&gt;</code> in dat venster, met <code>/cma/tools?form=&lt;form&gt;</code> als deeplink; de header toont de titel van het formulier (<code>data-form-title</code>). Zet je een formulier in het tools-menu, dan alleen in <code>$formBackedTools</code> (niet in <code>$toolNameMap</code>).</p>

    <h2>Een derde schrijver: het sidepanel</h2>
    <p><code>FormRoute</code> en <code>url-manager.js</code> zijn de twee helften van het contract, maar ze zijn niet de enige die aan de adresbalk komen. <code>lib_sidepanel_syncUrl()</code> (<code>library/library.js</code>) schrijft het adres bij zodra er een paneel opent, en dat gebeurt tijdens het laden van de pagina.</p>
    <p>Dat maakt de <span class="cma-page__strong">volgorde</span> onderdeel van het contract. Een genest adres als <code>/cma/form/opleidingen/5/opleidingen_deelnemers/87</code> wordt pas een halve seconde na het laden teruggelezen, door <code>checkForPendingSidepanel()</code> in <code>cma/assets/js/main.js</code>. Binnen die halve seconde opent het hoofdrecord als paneel, ziet <code>lib_sidepanel_syncUrl()</code> één paneel zonder ouder, concludeert niveau 1 en schrijft <code>/form/opleidingen/5</code> — precies de segmenten weg die de lezer nog nodig had. Het subformulier ging daardoor niet open.</p>
    <p><code>loadInitialPage()</code> legt het adres daarom vóór het laden vast (<code>window.CMA.url.parse()</code>) en geeft die momentopname mee aan <code>checkForPendingSidepanel()</code>. Wie daar iets aan verandert: lees het adres nooit opnieuw uit de balk nadat er een paneel geopend kan zijn — dan lees je wat de synchronisatie er net overheen heeft geschreven.</p>

    <lib-message type="info">
        <span class="cma-page__strong">Wijzig je het contract?</span> Houd <code>Cma\FormRoute</code> en <code>url-manager.js</code> (<code>parseUrl</code>/<code>toPageUrl</code>) in lock-step — het zijn de twee helften van één contract. Voeg een nieuwe parameter aan <span class="cma-page__strong">beide</span> kanten toe, en dek 'm af in <code>cma/tests/FormRouteTest.php</code>.
    </lib-message>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=architecture">Architectuur</a>, <a href="documentation.php?topic=json_forms">JSON-gedreven formulieren</a>, <a href="documentation.php?topic=iis_config">IIS-configuratie</a>.
    </div>
    <?php
}

function render_doc_new_tool(): void
{
    ?>
    <h1>Een CMA-tool toevoegen</h1>
    <p class="docs-meta">Wat het skeleton is, hoe je 'm registreert, en welke gates de juiste zijn.</p>

    <h2>File-skeleton</h2>
    <p>Plaats het bestand in <code>cma/tools/&lt;name&gt;.php</code>. Minimaal:</p>
    <pre><code>&lt;?php
use App\Library\Request;
use App\Library\Response;
use Cma\SecurityHelper;
use Cma\ToolbarHelper;

require_once __DIR__ . '/../bootstrap.inc';

if (!SecurityHelper::isAdmin()) {        // of isDeveloper(), afhankelijk van scope
    echo '&lt;lib-message type="error"&gt;Geen toegang&lt;/lib-message&gt;';
    exit;
}

Response::noCache();

// POST-handlers HIER, vóór HTML output, zodat header()/Location kan vuren.
if (Request::post('action') === 'do_something') {
    // doe iets; sla resultaat op in een var voor de render
}

cma_html_header('&lt;Titel&gt;');
echo '&lt;body class="contentbody tools tool-&lt;naam&gt;"&gt;';
ob_start();                              // de acties van de pagina, achter de beschrijving
ToolbarHelper::button('javascript:doeIets()', 'lnr-play', true, 'Uitvoeren', 'Uitvoeren');
$acties = ob_get_clean();
ToolbarHelper::tool('&lt;Titel&gt;', '&lt;Korte beschrijving&gt;', $acties);
echo '&lt;div id="c" class="tools"&gt;';

// content rendering hier

echo '&lt;/div&gt;&lt;/body&gt;';
</code></pre>

    <h2>Opbouw: elke tool hetzelfde</h2>
    <p>Een toolpagina is opgebouwd uit de standaardonderdelen, zodat alle tools er hetzelfde uitzien en een tool zelf weinig of geen opmaak heeft. Het voorbeeld met alle onderdelen staat in de storybook onder <span class="cma-tool__em">Ontwerpsysteem → Toolpagina</span>.</p>
    <ul>
        <li><span class="cma-tool__strong">Toolbar</span>: <code>ToolbarHelper::tool($titel, $beschrijving, $acties, $rechts, $helpDialoogId)</code>: titel, beschrijving en de acties van de hele pagina (<code>ToolbarHelper::button()</code>, opgevangen met <code>ob_start()</code>); rechts eventueel een keuze (database) en de helpknop. Geen Print en geen datum: een tool is een werkscherm, geen rapport. Geen eigen toolbar en geen rij actieknoppen bovenaan de inhoud.</li>
        <li><span class="cma-tool__strong">Marges</span>: komen uit <code>style.css</code>. De inhoud staat 14px van de rand en 20px onder de toolbar; een tabstrip (<code>cma-tabs</code>) of tabel (<code>lib-table</code>) als eerste element van <code>#c</code> loopt over de volle breedte en sluit direct aan op de toolbar. In een tabblad (<code>slot="tab-…"</code>) geldt hetzelfde: tekst op 14px, een tabel over de volle breedte. Zet zelf geen padding op <code>#c</code>.</li>
        <li><span class="cma-tool__strong">Koppen</span>: <code>&lt;h2&gt;</code> per sectie, met een <code>lnr</code>-icoon ervoor en eventueel een teller erachter (<code>&lt;span class="cma-tool__teller"&gt;(279)&lt;/span&gt;</code>); <code>&lt;h3&gt;</code> alleen binnen een sectie.</li>
        <li><span class="cma-tool__strong">Formulier</span>: <code>.cma-tool__formulier</code> met rijen <code>.cma-tool__velden</code>; elk veld een <code>lib-field</code> met het label op de rand en een hint via <code>helper</code> (breedte <code>cma-tool__veld--smal</code>, standaard, <code>--breed</code> of <code>--vol</code>). Een keuze krijgt de lib-field eromheen: <code>&lt;lib-field label="Tabel"&gt;&lt;lib-combo id="tabel" …&gt;&lt;/lib-combo&gt;&lt;/lib-field&gt;</code>, net zo om een <code>select</code>, of om een bestaand <code>input</code>/<code>textarea</code> waarvan het script het id gebruikt. Een lange lijst om uit te kiezen (tabellen, velden) is een <code>lib-combo</code>; die is een formulierveld, dus de waarde gaat mee met het formulier en <code>form_valid()</code> controleert hem. Ja/nee is een <code>lib-switch</code> met de tekst ernaast: <code>&lt;label class="lib-switch-label"&gt;&lt;lib-switch id="…"&gt;&lt;/lib-switch&gt; Tekst&lt;/label&gt;</code> (de standaardklasse uit <code>lib-components.css</code>, op de front-end dezelfde: geen eigen schakelknop per scherm) in <code>.cma-tool__opties</code>. Knoppen in <code>.cma-tool__acties</code>. Controls in een werkbalk (een zoekveld, een keuze naast de knoppen) blijven compact, zonder lib-field.</li>
        <li><span class="cma-tool__strong">Lijsten</span>: <code>&lt;lib-table&gt;</code> om <code>table.listtable</code>, met <code>lib-label</code> voor een status in een cel. Heeft een rij een bijbehorende rij eronder (uitvoer, details), zet dan <code>data-no-sort data-no-filter</code> op de koppen, zodat ze bij elkaar blijven. Regels die onder een hoofdregel horen en in- en uitklappen: <code>data-group="x"</code> op de hoofdregel (<code>data-group-open</code> om open te beginnen) en <code>data-group-parent="x"</code> op de onderliggende; sorteren en filteren houden ze bij elkaar, de totalen tellen ze niet mee (storybook: <span class="cma-tool__em">lib-table: onderliggende regels</span>).</li>
        <li><span class="cma-tool__strong">Meldingen en vragen</span>: <code>lib-message</code> op de pagina, <code>libToast()</code> voor een korte bevestiging, <code>libConfirm()</code>/<code>libChoice()</code> voor een vraag.</li>
        <li><span class="cma-tool__strong">Laden</span>: <code>lib-loader</code>; in een tabelcel <code>&lt;lib-loader active size="small" delay="0"&gt;</code>. Geen eigen spinner.</li>
        <li><span class="cma-tool__strong">Groepen</span>: <code>cma-groupbox</code> voor een inklapbare groep met een teller.</li>
    </ul>
    <p>De algemene klassen (<code>cma-tool__formulier</code> en verder) staan bovenaan <code>tools.css</code>, in de sectie <span class="cma-tool__em">Standaardonderdelen van een toolpagina</span>. Wat een tool daarnaast echt zelf nodig heeft, komt in zijn eigen sectie (zie <span class="cma-tool__em">Opmaak</span> hieronder).</p>

    <h2>Klassen voor de chrome</h2>
    <ul>
        <li><span class="cma-tool__strong"><code>contentbody tools</code></span> op het body-element — gebruikt door de basis CSS voor padding, font, etc.</li>
        <li><span class="cma-tool__strong"><code>tool-&lt;name&gt;</code></span> als derde class — de scope van de opmaak van deze tool in <code>tools.css</code> (zie hieronder).</li>
        <li><span class="cma-tool__strong"><code>&lt;div id="c" class="tools"&gt;</code></span> als content-wrapper — vereist door layout JS dat scroll-behavior, sticky elements en form-state hierin verwacht.</li>
    </ul>

    <h2>Opmaak: in <code>cma/assets/css/tools.css</code>, niet in de pagina</h2>
    <p>Een toolpagina heeft geen <code>&lt;style&gt;</code>-blok, geen <code>style="…"</code> en geen opmaak via <code>el.style</code>. Alle opmaak van de tools staat in <code>cma/assets/css/tools.css</code>, dat in de CMA-bundel zit (direct na <code>main.css</code>): zo gaat hij geminified en gecachet mee, en staat hij op één plek.</p>
    <ul>
        <li><span class="cma-tool__strong">Eén sectie per tool</span>, met bovenaan de naam en het pad (<code>/* LLM: /cma/tools/tools_llm.php */</code>), en elke regel gescoped op <code>body.tool-&lt;name&gt;</code>: <code>body.tool-llm .llm-grid { … }</code>.</li>
        <li><span class="cma-tool__strong">Let op het gewicht.</span> <code>body.tool-&lt;name&gt;</code> maakt een regel zwaarder dan hij in een <code>&lt;style&gt;</code>-blok was. Wint hij daardoor van een regel die hij niet hoort te raken (bv. de labels in een <code>lib-table</code>), sluit die elementen dan uit met <code>:where(:not(…))</code>, dat zelf geen gewicht toevoegt. Andersom: een vervangen <code>style="…"</code> won van alles; tegen <code>body.tools #c &gt; h2</code> heeft de klasse ook <code>#c &gt;</code> nodig.</li>
        <li><span class="cma-tool__strong">Tonen en verbergen</span> met het attribuut <code>hidden</code> (<code>el.hidden = true</code>), niet met <code>style.display</code>. Bovenaan <code>tools.css</code> staat <code>body.tools [hidden] { display: none !important; }</code>, zodat <code>hidden</code> ook wint van een regel die het element <code>display: flex</code> of <code>block</code> geeft. Een toestand (opslaan nodig, mislukt, ingesprongen) wordt een klasse via <code>classList</code>.</li>
        <li><span class="cma-tool__strong">Wat wél inline mag</span>: een waarde die pas in de browser bekend is, op één element dat beweegt of meegroeit (een voortgangsbalk, een schuif, een meegroeiend tekstvak, een afbeelding als achtergrond), en CSS-variabelen die een webcomponent zo verwacht (<code>style="--lib-pagination-accent: …"</code>). Een lange lijst regels uit JavaScript (zoals de iconen in de storybook) gaat in een eigen stylesheet: <code>new CSSStyleSheet()</code> + <code>document.adoptedStyleSheets</code>.</li>
    </ul>
    <p><code>cma/tests/js/tools-opmaak.test.js</code> scant <code>cma/tools/</code> en faalt op elk <code>&lt;style&gt;</code>, <code>style="…"</code> of toewijzing aan <code>el.style</code> buiten die uitzonderingen, en op een regel in <code>tools.css</code> die niet gescoped is. Alleen <code>opcache_reset.php</code> houdt zijn eigen opmaak: die pagina laadt de bundel niet, zodat hij ook werkt als de rest van de CMA niet laadt.</p>

    <h2>Toolbar helpers</h2>
    <p>Gebruik <code>Cma\ToolbarHelper</code> in plaats van zelf HTML te bouwen:</p>
    <pre><code>ToolbarHelper::start(true);
ToolbarHelper::title('Title');
ToolbarHelper::separator();
ToolbarHelper::status('Subtitle / status text');
ToolbarHelper::button('javascript:doSomething()', 'lnr-cog', true, 'Doe X', 'Tooltip');
ToolbarHelper::startRight();                 // rechter-uitlijning vanaf hier
ToolbarHelper::button('?reset=1', 'lnr-sync', true, 'Reset');
ToolbarHelper::end();
</code></pre>
    <p>Op een telefoon toont een werkbalkknop alleen zijn icoon (<code>form.css</code>, "Knopteksten op een telefoon"). De tekst blijft staan bij een knop zonder icoon en bij een knop waarvan het icoon niet genoeg zegt: <code>ToolbarHelper::button(…, keepText: true)</code>, of de klasse <code>tb-btn--tekst</code> in eigen HTML. Voorbeelden: <span class="cma-tool__em">Deze dag leegmaken</span> en <span class="cma-tool__em">Alles leegmaken</span> (twee keer dezelfde prullenbak). De instelling <code>KNOPTEKST_MOBIEL</code> zet de tekst aan voor de eigen knoppen van formulieren (<code>eigen</code>) of overal (<code>alles</code>). In een venster staat op een telefoon alleen <span class="cma-tool__em">Opslaan &amp; sluiten</span>, zonder losse <span class="cma-tool__em">Opslaan</span>.</p>
    <p>Een knop die een download start — een antwoord met <code>Content-Disposition: attachment</code> — krijgt een nieuw venster via de laatste parameter: <code>ToolbarHelper::button('?export=word', 'filetype_doc', true, 'Word', 'Word export', '', '', true)</code>. Dat venster schildert nooit: de browser geeft het bestand aan Word of Excel en de pagina eronder blijft ongemoeid staan.</p>
    <p>Een toolpagina gebruikt <code>ToolbarHelper::tool()</code> (zie <span class="cma-tool__em">Opbouw</span>). Voor een rapport met een title-block kun je <code>ToolbarHelper::report('Title', false, false, false, false, 'subtitle', $extraButtonHtml)</code> in één call doen. De volgorde is: titel links, omschrijving, exportknoppen (Excel, CSV, Word), een scheiding en dan de printknop; rechts de extra knoppen en de datum.</p>

    <h2>Registreren in de catalogus</h2>
    <p>Voeg een entry toe aan <code>buildToolsTreeData()</code> in <code>cma/tools_catalog.inc</code> (de gedeelde bron voor de launcher):</p>
    <pre><code>['type' =&gt; 'item', 'label' =&gt; 'Mijn Tool', 'href' =&gt; 'tools/my_tool.php',
 'target' =&gt; 'R', 'icon' =&gt; 'lnr-cog', 'badge' =&gt; 'A']
</code></pre>
    <p>Plaats in de juiste folder-array (<code>$standardFolder</code>, <code>$healthFolder</code>, <code>$dbFolder</code>, <code>$docsFolder</code>, <code>$devFolder</code>, etc.) zodat hij in de logische groep verschijnt.</p>

    <h2>Friendly URL alias</h2>
    <p>Optioneel: voeg een entry toe aan <code>$toolNameMap</code> bovenaan <code>cma/tools.php</code> om een korte URL te krijgen:</p>
    <pre><code>$toolNameMap = [
    // …
    'mijntool' =&gt; 'tools/my_tool.php',
];
</code></pre>
    <p>De URL <code>/cma/tools/mijntool</code> wordt dan door IIS URL Rewrite + de wrapper afgehandeld als <code>tools/my_tool.php</code>. Vereist dat de "CMA Tools Friendly URL" regel in de site-root web.config aanwezig is.</p>

    <h2>Welke access-gate?</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-200">Wanneer</th><th>Gate</th></tr></thead>
        <tbody>
            <tr><td>Tool muteert site-data of triggert side-effects (deploy, migration, backup, cache clear).</td><td><code>SecurityHelper::isAdmin()</code></td></tr>
            <tr><td>Tool toont alleen platform-internals of code-reflectie (storybook, formulier-editor, env-switch, test-mail).</td><td><code>SecurityHelper::isDeveloper()</code></td></tr>
            <tr><td>Tool is een raw diagnose-endpoint die ook moet werken als CMA stuk is.</td><td><code>DEPLOY_SECRET</code> via <code>?key=</code> (zoals <code>diag.php</code>). Zelden de juiste keuze — eerst <code>isAdmin()</code> proberen.</td></tr>
        </tbody>
    </table>

    <h2>Teksten op het scherm</h2>
    <ul>
        <li><span class="cma-tool__strong">Nederlands, eerste woord met een hoofdletter</span>: <span class="cma-tool__em">Lengte in de database</span>, niet <span class="cma-tool__em">DB Len</span> of <span class="cma-tool__em">Content Management Applicatie</span>. Titel van het scherm gelijk aan het label in <code>tools_catalog.inc</code>.</li>
        <li><span class="cma-tool__strong">Datums als tekst</span> via <code>\App\Library\Date::displayDate($datum)</code>: <span class="cma-tool__em">12 november 2026</span>, met <code>displayDate($datum, true)</code> de tijd erachter (<span class="cma-tool__em">12 november 2026 14:05</span>). Geen <code>date('d-m-Y')</code>, <code>mediumDate()</code> of een woord als <span class="cma-tool__em">vandaag</span>. Een invoerveld en data (SQL, JSON, URL) houden het technische formaat. <code>lib-table</code> sorteert een kolom met zulke datums op de datum zelf.</li>
        <li><span class="cma-tool__strong">Meldingen</span> met <code>libAlert</code>/<code>libToast</code>, vragen met <code>libConfirm</code> en een knop die de actie noemt (zie <a href="documentation.php?topic=web_components">Web components</a>); geen <code>alert()</code>/<code>confirm()</code>. Een waarde die het systeem zelf kan rechtzetten (een RGB-waarde boven 255) wordt stil rechtgezet, zonder melding.</li>
        <li><span class="cma-tool__strong">Nadruk</span> met een klasse (<code>cma-tool__strong</code>, <code>cma-tool__em</code>), nooit <code>&lt;b&gt;</code>, <code>&lt;strong&gt;</code>, <code>&lt;i&gt;</code> of <code>&lt;em&gt;</code>; ook een icoon is een <code>&lt;span class="lnr …"&gt;</code>.</li>
    </ul>

    <h2>POST-Redirect-GET</h2>
    <p>Voor formulier-acties: handle de POST <span class="cma-tool__em">vóór</span> <code>cma_html_header</code> aangeroepen wordt. Bij succes <code>header('Location: ...')</code> + <code>exit</code>. Belangrijk: <code>file_put_contents</code>, <code>error_log</code>, <code>echo</code> in je handler-pad voorkomen het redirect (één ongeguarde <code>error_log</code> is genoeg: de Location-header wordt dan niet verstuurd en mobile Safari biedt de pagina als download aan).</p>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=architecture">Architectuur</a>, <a href="documentation.php?topic=security">Beveiliging</a> (toegangsniveaus).
    </div>
    <?php
}

function render_doc_database(): void
{
    ?>
    <h1>Database &amp; RecordSet</h1>
    <p class="docs-meta">PDO-laag + ADO-cursor emulatie. Welke API voor welk patroon.</p>

    <h2>Connectie-namen</h2>
    <p>Databases zijn benoemd in <code>data/databases.json</code> — connecties zijn per-site data, het platform levert er geen defaults voor. Standaard-namen:</p>
    <ul>
        <li><code>data</code> — de primaire applicatie-database (default voor <code>Database::getConnection()</code>).</li>
        <li><code>platform</code> — alias / fallback voor <code>data</code> in migration-context.</li>
        <li><code>users</code> — CMA-gebruikers DB (typisch <code>CMAusers.mdb</code>).</li>
        <li><code>rep</code> — DEPRECATED repository DB (formulier-definities zijn naar JSON gemigreerd).</li>
    </ul>
    <p><code>Database::getConnection($name = 'data')</code> retourneert een <code>PDO</code> object. <code>$conn === null</code> betekent dat de connectie niet gemaakt kon worden — handle dat expliciet.</p>

    <h2>Prepared statements (voorkeur)</h2>
    <pre><code>use App\Library\Database;

// Single row
$row = Database::executeSingleRecord(
    'SELECT * FROM tblUsers WHERE userID = :id',
    ['id' =&gt; $userId]
);
// $row is een associative array of null.

// Multiple rows
$rows = Database::executeQuery(
    'SELECT * FROM tblOrders WHERE status = :status',
    ['status' =&gt; 'pending']
);
// $rows is een array van associative arrays.

// Mutation (geen result expected)
$rowsAffected = Database::execute(
    'UPDATE tblUsers SET lastLogin = NOW() WHERE userID = :id',
    ['id' =&gt; $userId]
);

// Single value
$count = Database::fetchOne(
    'SELECT COUNT(*) FROM tblOrders WHERE userID = :id',
    ['id' =&gt; $userId]
);
</code></pre>
    <p>Voor een specifieke connectie: <code>Database::query($sql, $params, $connectionName)</code>. <code>fetchOne</code> en <code>fetchAll</code> hebben ook een optionele <code>$connection</code> derde parameter.</p>

    <h2>Een mislukte query gooit</h2>
    <p>Elke lees- en schrijfhelper van <code>Database</code> (<code>query</code>, <code>execute</code>, <code>executeOn</code>, <code>executeQuery</code>, <code>executeSingleRecord</code>, <code>executeStatement</code>, <code>fetchOne</code>, <code>fetchAll</code>, <code>openRS</code>, <code>getFieldValue</code>, <code>getIds</code>, <code>executeWithRetry</code>, de transactiehelpers, en de query van <code>Cache::retrieve()</code>) gooit bij een fout een <code>App\Library\DatabaseException</code> — met de SQL en de parameters erin (<code>getSql()</code>, <code>getParams()</code>) en de driver-exceptie als <code>previous</code>. Er komt dus nooit <code>null</code>, <code>[]</code> of <code>0</code> terug voor een query die niet liep: dat las als "geen records" en verborg kapotte SQL wekenlang. De exceptie bereikt de <a href="documentation.php?topic=errors">ErrorHandler</a>: foutpagina of JSON-fout, regel in de PHP error log met <code>[SQL ERROR]</code>, mail als de site dat vraagt, en een toast voor de ingelogde beheerder.</p>
    <p>Een vergelijking zonder waarde in een SELECT (<code>where id=</code>, omdat een pagina zonder zijn parameter geopend is) is geen fout: <code>SQL::processSQL()</code> maakt er een vergelijking met <code>null</code> van, en van <code>IN ()</code> <code>IN (null)</code> (<code>SQL::emptyOperandAsNull()</code>), precies wat <code>SQL::postNumber('')</code> had gegeven. De query vindt dan niets en de pagina toont wat ze zonder record toont. Tekst tussen aanhalingstekens en [namen] tellen niet mee. Een UPDATE, INSERT of DELETE met een lege waarde blijft een fout: die zou stil <code>null</code> wegschrijven.</p>
    <p>Verwacht je een fout — een schema-probe, een kolom die er op oudere sites niet is — vang dan <code>DatabaseException</code> zelf en beslis wat de fout betekent. Moet de bewerking dóórgaan maar moet een beheerder het wél zien (een audit-regel na een geslaagde save), meld hem dan met <code>ErrorHandler::report($e, 'context')</code>: log, mail, toast en bij form-saves een <code>warnings</code>-lijst in het antwoord. Een lege <code>catch</code> of een <code>Logger::debug</code> in een catch is geen afhandeling: op productie logt <code>Logger</code> pas vanaf WARNING, dus dat is stilte.</p>
    <p>De <code>safe*</code>-helpers (<code>safeQuery</code>, <code>safeScalar</code>, <code>safeExec</code>, <code>recordExists</code>) houden hun niet-gooiende vorm voor code die een lege uitkomst aankan, maar loggen elke fout — ook zonder context-tag. <code>Database::getErrors()</code> geeft alle fouten van dit request.</p>

    <h2>RecordSet (ADO-emulatie)</h2>
    <p>Voor legacy-stijl iteratie (vooral handig in oude form-callbacks):</p>
    <pre><code>$rs = Database::openRS('SELECT * FROM tblUsers ORDER BY userName');
while (!$rs-&gt;EOF) {
    echo $rs-&gt;Fields['userName'];
    $rs-&gt;MoveNext();
}
$rs-&gt;Close();
</code></pre>
    <p><code>RecordSet</code> wraps een <code>PDOStatement</code> en implementeert <code>ArrayAccess</code> + <code>IteratorAggregate</code>, dus je kan ook gewoon <code>foreach</code> gebruiken:</p>
    <pre><code>foreach ($rs as $row) {
    echo $row['userName'];
}
</code></pre>
    <p>Andere methodes: <code>MoveNext</code>, <code>MoveFirst</code>, <code>MoveLast</code>, <code>MovePrevious</code>, <code>Close</code>, <code>isEOF</code>, <code>fetchAll</code>, <code>GetRows</code>, <code>fetchAssoc</code>, <code>fetch</code>, <code>fetchColumn</code>. <code>__get</code> handelt de <code>EOF</code> en <code>Fields</code> properties af.</p>
    <p><code>fetchAll($mode, $kolom)</code>, <code>fetch($mode)</code> en <code>fetchColumn($kolom)</code> kennen dezelfde fetch modes als een <code>PDOStatement</code>: <code>FETCH_ASSOC</code> (standaard), <code>FETCH_NUM</code>, <code>FETCH_BOTH</code>, <code>FETCH_OBJ</code>, <code>FETCH_COLUMN</code> (met kolomindex, standaard 0) en bij <code>fetchAll</code> ook <code>FETCH_KEY_PAIR</code> (precies twee kolommen). Een andere mode, een kolom die niet bestaat of <code>FETCH_KEY_PAIR</code> met meer kolommen geeft een <code>InvalidArgumentException</code>: een RecordSet geeft nooit stil iets anders terug dan gevraagd. <code>fetch()</code> en <code>fetchColumn()</code> geven de huidige rij en schuiven dan op (<code>openRS</code> staat al op rij 1). Test: <code>cma/tests/RecordSetTest.php</code>.</p>

    <p><code>Database::getRecordArray($verbinding, $sql)</code> geeft alle rijen in de volgorde van ASP's <code>GetRows</code>: eerst de kolom, dan de rij (<code>$a[0][0]</code> is de eerste kolom van de eerste rij, <code>$a[1][0]</code> de tweede kolom daarvan), op de opgegeven verbinding (<code>'data'</code>, <code>'users'</code> of een PDO). Zonder rijen een lege array; een mislukte query geeft een fout. Voor nieuwe code: <code>fetchAll()</code>, per rij met kolomnamen. Test: <code>DatabaseRecordArrayTest</code>.</p>

    <h2>SQL-helpers (legacy)</h2>
    <p>Voor escaping in legacy code waar prepared statements niet handig zijn:</p>
    <pre><code>use App\Library\SQL;

$sql = "SELECT * FROM tblUsers WHERE userName = " . SQL::postString($_POST['username'])
     . " AND age &gt; " . SQL::postNumber($_POST['minAge']);
</code></pre>
    <p>Helpers per type: <code>postString</code>, <code>postNumber</code>, <code>postDate</code>, <code>postBool</code>. De "post" prefix komt uit het ASP-tijdperk ("form post variable"). <span class="cma-tool__strong">Nieuw werk gebruikt prepared statements</span>; SQL-helpers blijven voor de tienduizenden legacy-regels die er al zijn.</p>

    <h2>Transacties: een eigen verbinding</h2>
    <p><code>Database::getConnection()</code> deelt per naam één PDO-handle (zie <span class="cma-tool__em">Persistente verbindingen</span> hieronder); alle helpers en recordsets van het request lopen erover. De Access-ODBC-driver weigert <code>beginTransaction()</code> op een handle waarop nog een recordset openstaat: <code>SQLSTATE[HY011] Attribute cannot be set now … (SQLSetConnectAttr AUTOCOMMIT = OFF)</code>. Op de gedeelde handle staat er in een gewone pagina vrijwel altijd wel een open. Voor een transactie open je daarom een eigen verbinding:</p>
    <pre><code>$tx = Database::newConnection('data');   // of 'users' / 'rep'
$tx-&gt;beginTransaction();
try {
    Database::executeOn($tx, $sqlEen);
    Database::executeOn($tx, $sqlTwee);
    $tx-&gt;commit();
} catch (\Throwable $e) {
    $tx-&gt;rollBack();
    throw $e;
}
</code></pre>
    <p><code>Database::newConnection($name = 'data')</code> opent een nieuwe, <span class="cma-tool__strong">niet-persistente</span> PDO met dezelfde DSN (uit <code>databases.json</code>, aliassen en de <code>rep</code>&rarr;<code>data</code>-terugval inbegrepen) en dezelfde attributen als <code>getConnection()</code> (exceptions, <code>FETCH_ASSOC</code>, timeouts). Hij komt niet in de pool: elke aanroep geeft een nieuwe handle, die sluit zodra de laatste verwijzing weg is. Na de commit ziet de gedeelde verbinding de wijzigingen. Een niet-geconfigureerde naam gooit een <code>PDOException</code>.</p>

    <h2>Persistente verbindingen</h2>
    <p>De pool van <code>getConnection()</code> geeft binnen één request per naam altijd dezelfde handle; er wordt niet per query opnieuw verbonden. Of die handle <span class="cma-tool__strong">persistent</span> is (<code>PDO::ATTR_PERSISTENT</code>, hergebruikt door volgende requests in hetzelfde php-cgi-proces), bepaalt <code>Database::usePersistentConnection()</code>; dat is geen instelling (altijd persistent las bij Access oude waarden, nooit persistent kostte ~150 ms per request).</p>
    <p>Altijd persistent. Voor MS Access alleen als er de laatste <code>db_persistent_write_pause</code> seconden (<code>DB_PERSISTENT_WRITE_PAUSE</code>, standaard 15) niet naar dat bestand is geschreven; anders opent het request een verse verbinding, zoals zonder persistentie. Zo leest een request nooit een oude waarde (zie hieronder). Access wordt herkend aan een <code>odbc:</code>-DSN met de Access-driver (<code>Microsoft Access Driver</code>, Jet/ACE) of een <code>Dbq=</code> naar een <code>.mdb</code>/<code>.accdb</code> (<code>Database::isAccessDsn()</code>). Een benoemde systeem-DSN (<code>odbc:MijnDsn</code>) is niet te herkennen: die blijft persistent zonder schrijfpauze. Geef een Access-database daarom op met de driver of <code>Dbq=</code>, niet als systeem-DSN.</p>
    <p>Bij Access houdt de Jet/ACE-driver per verbinding een leescache vast, en ververst die pas na ongeveer vijf seconden (gemeten 4,5 tot 7,7 s). Een persistente verbinding in een ander php-cgi-proces las daardoor direct na een schrijfactie de oude waarde: 41 van 60 verzoeken in een proef met vier processen. <code>PageTimeout</code>, <code>ImplicitCommitSync</code>, <code>UserCommitSync</code> en <code>SafeTransactions</code> in de connection string veranderen daar niets aan. Daarom:</p>
    <ul>
        <li>Een Access-verbinding is een <code>App\Library\AccessPdo</code> (een PDO-subklasse). Elke schrijfactie (<code>INSERT</code>, <code>UPDATE</code>, <code>DELETE</code>, <code>CREATE</code>, <code>ALTER</code>, <code>DROP</code>, <code>SELECT … INTO</code>; via <code>exec()</code>, <code>query()</code> of <code>prepare()</code>) zet de <span class="cma-tool__strong">schrijfstempel</span> van het bestand: <code>Database::noteWrite()</code>, een bestand in <code>.cache/db</code> van de site (<code>Database::writeStampFile()</code>), gedeeld door alle PHP-processen van de site.</li>
        <li><code>Database::usePersistentConnection($dsn)</code> kiest een verse verbinding zolang de stempel jonger is dan de pauze. Na de pauze heeft ook een persistente verbinding die vlak vóór de schrijfactie las, zijn cache ververst.</li>
        <li>Een persistente verbinding schrijft een losse statement niet meteen naar het bestand. <code>AccessPdo::legVast()</code> doet daarom aan het eind van het request een lege transactie (een commit is synchroon) en zet de stempel opnieuw: hetzelfde moment waarop een verse verbinding sluit en wegschrijft. Niet direct na de statement, zodat <code>SELECT @@IDENTITY</code> na een <code>INSERT</code> ongemoeid blijft. De lege transactie zet de autocommit uit, en dat weigert de ODBC-driver zolang er een resultaat openstaat (HY011, <span class="cma-page__em">Attribute cannot be set now</span>): een recordset die niet tot het eind gelezen is. Bij de Access-driver staat elk uitgevoerd SELECT-resultaat open tot <code>closeCursor()</code>, ook als het helemaal gelezen is. En een tweede <code>AccessPdo</code> op dezelfde DSN (na <code>Database::closeAll()</code> midden in het request maakt de volgende query een nieuwe) deelt de blijvende handle: een resultaat van het eerste object blokkeert dan ook het tweede. Aan het eind van het request (<code>legAllesVastAanHetEind()</code>, de shutdown-functie) gaan de open resultaten van elk object op die DSN daarom eerst dicht; midden in het request (<code>Database::closeAll()</code>, <code>nativeOdbc()</code>) niet, want daar kan code een resultaat nog doorlopen. Lukt het vastleggen niet, dan staat in het log <code>[AccessPdo] vastleggen aan het eind van het request</code> of <code>… midden in het request</code>. Test: <code>AccessSchrijfpauzeTest</code> (met <code>CMA_TEST_ACCESS_MDB</code> ook tegen de echte driver).</li>
        <li>Gemeten met de echte Database-laag: 0 van 60 oude waarden direct na een schrijfactie, en 0 van 40 over de pauze heen. Een record openen in de CMA: <code>action=record</code> ~30 in plaats van ~310 ms, <code>action=subforms</code> ~45 in plaats van ~340 ms, verbinden 0,1 in plaats van ~150 ms per request (gebruikers- en gegevensdatabase).</li>
        <li>Wat buiten de PHP-Database-laag om schrijft (een Access-programma, een ander systeem op hetzelfde bestand), zet geen stempel; dat ziet een persistente verbinding na hoogstens een paar seconden.</li>
        <li>Elk schrijfmoment komt ook in een dagbestand naast de stempel (<code>Database::writeMomentsFile()</code>, hooguit één regel per seconde, 14 dagen bewaard). <code>Database::persistentPauseShare($dsn, $dag)</code> rekent daaruit welk deel van de werktijd (8-18 uur) de vaste verbinding uitstond: elk request opende dan een verse verbinding (tientallen milliseconden meer, en een koude leescache). De CMA-tool <span class="cma-page__em">Serverinfo</span> (tab <span class="cma-page__em">Omgeving</span>, kop <span class="cma-page__em">Vaste databaseverbinding</span>) toont dat per dag en per Access-bestand (<code>Database::writeMomentDays()</code>).</li>
    </ul>
    <p>Onder CLI (taken, tests: <code>PHP_SAPI</code> <code>cli</code>) is een verbinding nooit persistent: één proces heeft er niets aan, en een persistente handle laat zijn bestand pas los als het proces eindigt. <code>Database::closeAll()</code> legt eerst vast wat <code>AccessPdo</code> nog moet wegschrijven (<code>AccessPdo::legAllesVast()</code>) en laat ook de engine-hulpverbinding los; daarna is een databasekopie van een test te verwijderen (<code>DatabaseKopieLoslatenTest</code>). <code>AccessPdo</code> onthoudt de verbindingen die nog vast te leggen zijn zwak (<code>WeakReference</code>), zodat loslaten ook echt sluit. <code>newConnection()</code> is altijd niet-persistent; tijdens onderhoud (<code>maintenance.flag</code>) is een Access-verbinding nooit persistent. Mislukt het vastleggen midden in het request omdat er nog een resultaat gelezen wordt, dan is dat geen fout: het wordt aan het eind van het request herhaald en nog eens als de verbinding verdwijnt. Alleen als ook dat mislukt staat er een regel <code>[AccessPdo]</code> in het log. Tests: <code>AccessSchrijfpauzeTest</code>, <code>DatabasePersistentAccessTest</code>.</p>
    <p>Open een Access-database daarom altijd via <code>Database</code> (<code>getConnection()</code>, <code>newConnection()</code>, de query-methodes): een eigen <code>new PDO('odbc:…')</code> of <code>odbc_connect()</code> die schrijft, zet geen stempel, en de andere processen lezen dan seconden lang de oude waarde.</p>
    <p>Native ODBC (<code>odbc_*</code>): <code>openRS()</code> leest op Access via native ODBC als <code>odbc_mode</code> <code>native</code> is (de standaard) en de site de DSN in de Application-globals zet (<code>conn_data</code>, <code>conn_users</code>, <code>conn_rep</code> of <code>conn_*_path</code>); zonder die DSN gaat hij meteen via PDO. <code>SchemaHelper</code> leest tabellen en kolommen ook native. Zijn alleen de kolomnamen nodig en welke kolommen lang zijn (memo), gebruik dan <code>SchemaHelper::queryColumns()</code>: die leest ze uit de verbinding zelf (<code>SELECT * … WHERE 1=0</code>), zonder tweede verbinding, en bewaart ze per request (gemeten 0,2 tot 1,5 ms tegen 50 tot 80 ms voor <code>getColumns()</code>). Zo zoeken een subformulier en een bijgewerkte lijstregel hun memokolommen. Beide delen per database één verbinding per request (<code>Database::nativeOdbc()</code>): een verbinding openen kost op een grote database ~30 ms, een kolomopvraging op een open verbinding een paar ms. Heeft het request via PDO geschreven, dan legt <code>nativeOdbc()</code> dat eerst vast en opent de native verbinding opnieuw: een native verbinding ziet een schrijfactie van een andere verbinding anders pas na ~5 seconden, ook een kolom die net is toegevoegd. <code>closeAll()</code> sluit de native verbindingen. Test: <code>DatabaseNativeOdbcTest</code>.</p>

    <h3>Niet persistent: de engine geladen houden</h3>
    <p>Zonder persistente verbinding (vlak na een schrijfactie, of tijdens onderhoud) betaalde elk request bij Access het starten van de engine bij het openen (~200 ms) en het stoppen bij het sluiten van de laatste verbinding (~600 ms): ~800 ms per request onder IIS, ook voor een kale <code>action=ping</code>. Daarom houdt <code>Database::holdAccessEngine()</code> de engine geladen met één persistente verbinding naar een eigen, leeg bestand in de tijdelijke map van het systeem (<code>Database::engineHoldFile()</code>, per site een eigen naam; een kopie van <code>src/resources/access-engine.mdb</code> uit het platform, bij de eerste keer gemaakt). Niet in de siteroot: een <code>.mdb</code> daar is via het web op te vragen. Gemeten: openen ~75 ms, sluiten enkele ms.</p>
    <ul>
        <li>De leescache hoort bij een verbinding, niet bij de engine: de hulpverbinding laat een verse verbinding geen oude waarde lezen.</li>
        <li>Het hulpbestand heeft zijn eigen vergrendelingsbestand (<code>.ldb</code> ernaast); dat staat er zolang een php-cgi-proces leeft.</li>
        <li>Instelling <code>db_engine_hold</code> (<code>DB_ENGINE_HOLD</code>, standaard aan). Tijdens onderhoud (<code>maintenance.flag</code>) en bij een persistente verbinding (dan houdt die zelf de engine al geladen) wordt er geen hulpverbinding gemaakt. Lukt het kopiëren of openen niet, dan werkt alles gewoon, alleen trager.</li>
    </ul>
    <p>Test: <code>cma/tests/DatabaseEngineHoldTest.php</code>.</p>

    <h3>Persistent aan: de database vrijgeven</h3>
    <p>Met een persistente verbinding houdt elk php-cgi-proces zijn verbinding en dus het <code>.mdb</code>-bestand open, ook zonder bezoekers. Een backup (kopiëren) gaat dan goed: gemeten, de kopie is te openen en bevat wat een seconde eerder via de site was opgeslagen, want <code>AccessPdo</code> legt de schrijfacties aan het eind van elk request vast. Comprimeren kan niet. Terugzetten is gevaarlijk: een bestand overschrijven dat een ander proces open heeft, lukt zonder melding, en dat proces leest daarna een <span class="cma-tool__em">onbekende database-indeling</span> of schrijft in de teruggezette database. Terugzetten weigert daarom een Access-database die in gebruik is (<code>DatabaseRelease::inUse()</code>: het vergrendelingsbestand bestaat en is niet te verwijderen; een achtergebleven vergrendelingsbestand wordt opgeruimd). Vrijgeven gaat via <span class="cma-tool__strong">Beheerstools &rarr; Database backup &rarr; Database vrijgeven</span> (bovenaan, boven de tabbladen Backup maken en Backups beheren, omdat zowel een backup als een herstel het bestand nodig heeft) (<code>App\Library\DatabaseRelease</code>):</p>
    <ol>
        <li><span class="cma-tool__strong">Vrijgeven</span> (een knop per database in de lijst) zet de handmatige onderhoudsvlag aan (bezoekers komen niet meer bij de database) en raakt <code>web.config</code> aan, waarop IIS de app-pool herstart en de open verbindingen sluit. Zonder <code>web.config</code> of schrijfrechten meldt de pagina dat je de app-pool of php-cgi zelf moet herstarten.</li>
        <li>De lijst op het tabblad Backup maken toont per Access-database of het vergrendelingsbestand (<code>.ldb</code>, bij <code>.accdb</code> <code>.laccdb</code>) er nog is: <span class="cma-tool__strong">In gebruik</span> of <span class="cma-tool__strong">Vrij</span>. Ververs met <span class="cma-tool__strong">Opnieuw controleren</span> tot alles vrij is. De users-database staat zolang je dit scherm bekijkt zelf in gebruik (inloggen en rechten); die telt niet mee.</li>
        <li>Zolang de onderhoudsvlag staat opent <code>Database::usePersistentConnection()</code> een Access-verbinding niet persistent, dus ook de CMA houdt de database na elk request niet vast. <span class="cma-tool__strong">Weer starten</span> haalt de vlag weg; daarna is de verbinding weer persistent.</li>
    </ol>
    <p>Een deploy of <code>composer update</code> zet dezelfde vlag en recyclet ook; ook dan zijn de databases dus vrij tijdens de update.</p>

    <h2>Lange teksten in Access</h2>
    <p>De ODBC-driver van PHP bewaart een gebonden tekst (<code>?</code> of <code>:naam</code>) van meer dan 4000 tekens beschadigd in Access: er komen precies 8000 tekens in de database, afgekapt of aangevuld met andere inhoud uit het geheugen, zonder foutmelding. De Database-class zet zo'n tekst daarom zelf als letterlijke waarde in de SQL; de andere parameters blijven gebonden. Dat geldt voor alle helpers (<code>query()</code>, <code>execute()</code>, <code>executeOn()</code>, <code>fetchOne()</code>, <code>safe*</code>, …).</p>
    <ul>
        <li><span class="cma-tool__strong">Niet zelf <code>$pdo-&gt;prepare()</code> gebruiken</span> voor een memoveld op Access: dan geldt deze bescherming niet. Gebruik <code>Database::executeOn($conn, $sql, $params)</code>; die neemt ook een PDO-verbinding aan.</li>
        <li><span class="cma-tool__strong">Beschadigde teksten herkennen:</span> een memoveld van precies 8000 tekens (<code>LEN([veld]) = 8000</code>), vaak met een nulteken erin (<code>INSTR([veld], CHR(0)) &gt; 0</code>). Wat ontbreekt staat niet meer in de database en is alleen uit de bron te halen.</li>
        <li><span class="cma-tool__strong">Grens:</span> een tekst van 600.000 tekens gaat goed; bij enkele miljoenen weigert Access de query met een foutmelding.</li>
    </ul>
    <p>Test: <code>DatabaseLangeTekstTest</code>; met <code>CMA_TEST_ACCESS_MDB=&lt;pad naar een .mdb&gt;</code> op Windows ook het rondje door Access, op een kopie van dat bestand.</p>

    <h2>Vergrendelde database: opnieuw proberen</h2>
    <p>Access is soms even niet te openen: hij wordt gecomprimeerd of gekopieerd (back-up), of een ander proces heeft hem exclusief open. De melding is dan bijvoorbeeld <span class="cma-tool__em">"The database has been placed in a state by user 'Admin' on machine … that prevents it from being opened or locked"</span>. Dat duurt meestal kort, dus de Database-class wacht en probeert het opnieuw in plaats van de request te laten falen:</p>
    <ul>
        <li><span class="cma-tool__strong">Wanneer:</span> bij het openen van een verbinding (PDO en native <code>odbc_connect</code>), en bij elke query: de query-methodes (<code>query()</code>, <code>fetchOne()</code>, <code>fetchAll()</code>, <code>execute()</code>, <code>executeOn()</code>, <code>executeSingleRecord()</code>, <code>executeQuery()</code> en de <code>safe*</code>-helpers) en <code>openRS()</code> in beide ODBC-modes.</li>
        <li><span class="cma-tool__strong">Hoe vaak:</span> tot 5 pogingen, met 250, 500, 750 en 1000 ms ertussen (samen hooguit 2,5 s). Elke herhaling komt in de PHP-errorlog (<code>[Database] vergrendeld, poging …</code>).</li>
        <li><span class="cma-tool__strong">Welke fouten:</span> alleen vergrendelingen, herkend door <code>Database::isLockError($melding)</code>: <span class="cma-tool__em">placed in a state by user</span>, <span class="cma-tool__em">could not lock file</span>, <span class="cma-tool__em">file already in use</span>, <span class="cma-tool__em">could not use</span>, <span class="cma-tool__em">currently locked</span>, <span class="cma-tool__em">cannot open database</span> (SQLite) <span class="cma-tool__em">database is locked</span>, de Nederlandse meldingen en Jet-foutcodes daarvan, en bij het openen <span class="cma-tool__em">Temporary (volatile) Ace DSN</span> (ACE kan bij gelijktijdig openen soms zijn tijdelijke registersleutel niet openen; een tel later lukt het wel). Een fout in de SQL gaat meteen door. Blijft de database vergrendeld, dan komt na de laatste poging de oorspronkelijke fout door.</li>
    </ul>
    <p>Opnieuw uitvoeren is veilig: een statement dat op een vergrendeling stuit, is niet uitgevoerd. De ASP-versie van een site doet hetzelfde met <code>lib_db_IsLockFout</code> en <code>lib_db_OpenConnectie</code> in <code>library/lib_db.inc</code>.</p>

    <h2>Dialecten: Access, SQL Server, SQLite, PostgreSQL</h2>
    <p>Het platform is uit Classic ASP omgezet en zijn SQL is dus in het <span class="cma-page__strong">Access-dialect</span> geschreven. Draaien op een ander backend is daarom een vertaling, geen modus — en die vertaling zit in de klasse, zodat een aanroeper niets over de driver hoeft te weten.</p>
    <pre><code>use App\Library\SQL;

SQL::dialect($conn);              // 'access' | 'sqlserver' | 'sqlite' | 'postgres'
SQL::processSQL($conn, $sql);     // queries — draait al vanuit élke Database-ingang
SQL::processDdl($conn, $sql);     // schema-statements
</code></pre>
    <p><code>processSQL()</code> hoef je niet zelf aan te roepen: <code>query()</code>, <code>fetchOne()</code>, <code>fetchAll()</code>, <code>execute()</code>, <code>executeOn()</code>, <code>openRS()</code>, <code>getFieldValue()</code>, <code>getIds()</code> en de <code>safe*</code>-helpers doen dat allemaal. Voor schema-wijzigingen is <code>Database::executeDdl($conn, $sql)</code> de ingang. Wat er per dialect vertaald wordt (en wat bewust níet), staat in <a href="documentation.php?topic=migrations">Platform updates schrijven</a>.</p>
    <p>MySQL valt op dit moment terug op het Access-pad: er wordt voor MySQL niets vertaald. Dat is expliciet zo gelaten — doen alsof het eigen behandeling krijgt zou de verrassing alleen verplaatsen. Wat PostgreSQL krijgt staat onder <a href="#doc-postgres">PostgreSQL</a>.</p>

    <h2>ODBC-modes</h2>
    <p>De Database-class ondersteunt twee ODBC-backends:</p>
    <ul>
        <li><span class="cma-tool__strong"><code>odbc</code></span> (default) — native PHP <code>odbc_*</code> functies. Stabiel voor MS Access.</li>
        <li><span class="cma-tool__strong"><code>pdo</code></span> — PDO ODBC. Modernere syntax, ondersteunt prepared statements direct.</li>
    </ul>
    <p>Schakelen met <code>Database::setOdbcMode('pdo')</code> tijdens bootstrap. De instelling geldt voor het hele proces: er is geen per-connectie variant, en een <code>odbcMode</code>-property in <code>databases.json</code> wordt door niets gelezen.</p>

    <h2>Connection-strings</h2>
    <p>Zoals gebruikt in <code>databases.json</code>:</p>
    <table class="listtable">
        <thead><tr class="listheader"><th>DB-type</th><th>Connection-string voorbeeld</th></tr></thead>
        <tbody>
            <tr><td>MS Access (Jet)</td><td><code>Provider=Microsoft.Jet.OLEDB.4.0;Locale Identifier=1043;Data Source=[db/mydata.mdb]</code></td></tr>
            <tr><td>MS Access ODBC</td><td><code>Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=[db/mydata.mdb]</code></td></tr>
            <tr><td>SQLite (PDO)</td><td><code>sqlite:[db/mydata.sqlite]</code></td></tr>
            <tr><td>MySQL (PDO)</td><td><code>mysql:host=localhost;dbname=mydata;charset=utf8mb4</code></td></tr>
            <tr><td>SQL Server</td><td><code>sqlsrv:Server=localhost;Database=mydata</code></td></tr>
            <tr><td>PostgreSQL (PDO)</td><td><code>pgsql:host=localhost;port=5432;dbname=mydata</code> (vereist <code>pdo_pgsql</code>)</td></tr>
        </tbody>
    </table>
    <p>Paden tussen <code>[...]</code> worden opgelost relatief aan de site-root. Auth-credentials komen meestal uit env-vars (<code>DB_USER</code>, <code>DB_PASSWORD</code>) of uit <code>app.php</code>.</p>

    <h2>Queryresultaten cachen: Cache::retrieve() en Cache::clearPrefix()</h2>
    <p><code>Cache::retrieve($identifier, 'data', $sql)</code> voert de query één keer uit en bewaart de rijen onder de sleutel <code>cache_</code> + identifier, tot de TTL (<code>CACHE_DEFAULT_TTL</code>, standaard een dag) verloopt. De SQL telt niet mee in de sleutel: wie de query verandert, verandert de identifier mee.</p>
    <p>Na een wijziging wis je de bijbehorende resultaten met <code>Cache::clearPrefix($prefix)</code>: alle identifiers die met die tekst beginnen, ongeacht hoofdletters, zoals <code>Cache_Clear</code> in de ASP. Een lege prefix wist de hele cache. <code>Cache::delete()</code> werkt op één exacte sleutel en mist het <code>cache_</code>-voorvoegsel, dus die raakt een <code>retrieve()</code>-resultaat niet.</p>
    <p>Opslag (<code>CACHE_BACKEND</code>): <code>auto</code> kiest Redis, anders APCu, anders bestanden. APCu is per php-proces: onder IIS FastCGI met meer processen heeft elk zijn eigen cache, dus een treffer in het ene proces is een misser in het andere (zichtbaar in de fase-timing, <code>PerformanceLogger::phaseCache()</code>). De bestandsopslag (<code>file</code>, in <code>CACHE_DIRECTORY</code>, anders de tijdelijke map van het systeem) delen alle processen; <code>clearPrefix()</code> leest daar per bestand alleen het begin, waar de sleutel staat.</p>
    <pre><code>$arr = Cache::retrieve('PDO_pauze_' . $deelnemerId, 'data', $sql);
// na het wijzigen van de pauze:
Cache::clearPrefix('PDO_pauze_' . $deelnemerId);</code></pre>

    <h2>De snelste opslag die er is: Cache::snel()</h2>
    <p><code>Cache::snel($sleutel, $maak, $ttl, $bestand = true)</code> geeft de bewaarde uitkomst, en roept <code>$maak()</code> alleen aan als die er niet is. Lezen gaat van snel naar langzaam: APCu (het geheugen van het php-proces, ook als de site voor <code>CACHE_BACKEND=file</code> koos), dan de gedeelde opslag (Redis of bestanden), en pas dan rekenen. Wat uit de gedeelde opslag komt, gaat ook in het geheugen (voor de tijd die het daar nog geldt), en een nieuwe uitkomst komt in allebei: onder IIS FastCGI heeft elk proces een eigen APCu, en een proces waarvan het geheugen nog leeg is, hoeft dan niet opnieuw te rekenen. Met <code>$bestand = false</code> alleen het geheugen: voor iets dat goedkoper is dan een cachebestand lezen (één <code>is_dir()</code>, een klein JSON-bestand). Een bewaarde <code>null</code>, <code>false</code> of <code>[]</code> is ook een treffer; met de cache uit (<code>CACHE_ENABLED</code>) rekent het altijd. De sleutel krijgt de map van de installatie erbij, want een FastCGI-pool en de tijdelijke map kunnen door meer sites gedeeld worden.</p>
    <p>Alleen voor een sleutel die zelf verandert als de bron verandert (wijzigingstijd, generatie, de query zelf), of die na de bewaartijd mag verlopen: het geheugen is per proces, dus <code>Cache::snelWeg()</code> haalt een uitkomst alleen uit dit proces en uit de gedeelde opslag. <a href="tools.php?tool=clearcache" target="_top">Cache leegmaken</a> (<code>Cache::geheugenLegen()</code>) bereikt wel alle processen: elke sleutel in het geheugen bevat een generatie uit een bestand dat alle processen delen (<code>.cache/geheugen_generatie</code>, één keer per request gelezen), en legen schrijft een nieuwe, zodat geen proces zijn oude kopie nog vindt. Wie zelf een terugval heeft (een eigen cachebestand, zoals de formulierdefinities), gebruikt alleen het geheugen: <code>Cache::geheugenLees($sleutel, $gevonden)</code>, <code>geheugenBewaar()</code>, <code>geheugenWeg()</code>. Die starten de cache niet op en kijken niet naar <code>CACHE_ENABLED</code>, zodat de opstart (de sessiemap) ze al vóór de instellingen kan gebruiken.</p>
    <p>APCu telt alleen als het aanstaat (<code>Cache::apcuAan()</code>): geladen maar uitgezet (<code>apc.enabled=0</code>, op de opdrachtregel <code>apc.enable_cli=0</code>) zou elke vraag laten missen, en <code>CACHE_BACKEND=apcu</code> valt dan terug op bestanden. Code roept APCu nooit rechtstreeks aan: zonder APCu viel die cache stil weg. <code>ApcuAlleenViaCacheTest</code> faalt op een <code>apcu_fetch()</code> of <code>apcu_store()</code> buiten <code>Cache.php</code>; de uitzonderingen staan daar bij naam.</p>
    <pre><code>// de versie van composer.json, opnieuw gelezen zodra het bestand verandert
$versie = Cache::snel('platformversie_' . filemtime($pad), fn() => lees($pad), 86400, false);</code></pre>

    <h2>VBScript-shims: RecordSet, ScriptingDictionary, Regexp</h2>
    <p>ASP&rarr;PHP geconverteerde code verwacht een paar VBScript-objecten die letterlijk in de code blijven staan. Het platform levert ze zodat de converter-output zonder handwerk draait:</p>
    <ul>
        <li><code>RecordSet</code> &mdash; ADO-cursor (zie boven).</li>
        <li><span class="cma-tool__strong"><code>Regexp</code></span> (<code>App\Library\Regexp</code>, globaal gealiast) &mdash; de VBScript <code>RegExp</code>: properties <code>Pattern</code>, <code>IgnoreCase</code>, <code>Global</code>, <code>MultiLine</code> en methods <code>Test()</code>, <code>Replace()</code>, <code>Execute()</code>. Intern PCRE. VBScript-regex is vrijwel een subset van PCRE; de shim overbrugt alleen de echte verschillen: flags-als-properties &rarr; inline modifiers, <code>Global</code> &rarr; replace-all-vs-first, <code>&#92;uFFFF</code> &rarr; <code>&#92;x{FFFF}</code>, en delimiter-keuze. Byte-semantiek (geen <code>/u</code>), passend bij de ISO-8859-1 codebase. <span class="cma-tool__strong">Converter mag <code>new Regexp()</code> gewoon emitten</span> &mdash; herschrijven naar <code>preg_*</code> per geval is niet nodig.</li>
    </ul>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=migrations">Platform updates schrijven</a>, <a href="documentation.php?topic=architecture">Architectuur</a>.
    </div>
    <?php
}

function render_doc_migrations(): void
{
    ?>
    <h1>Migraties schrijven</h1>
    <p class="docs-meta">Hoe je een database-wijziging laat uitvoeren via <code>MigrationService</code>.</p>

    <h2>File-naming en plaatsing</h2>
    <ul>
        <li>Platform-migrations leven in <code>cma/migrations/</code>.</li>
        <li>Site-eigen migrations leven in een eigen map op de site-root (b.v. <code>migrations/</code>) mét een eigen manifest, en worden geregistreerd via <code>migration_sources_extra</code> — zie <a href="#multisource">Multi-source migrations</a>. Zet ze buiten <code>cma/</code>, want die map wordt door <code>composer update</code> overschreven.</li>
        <li>Bestandsnaam-conventie: <code>&lt;X.Y.Z&gt;_&lt;slug&gt;.php</code> — bijvoorbeeld <code>2.6.0_export_menu.php</code>.</li>
        <li>De versie in de bestandsnaam wordt vergeleken met de huidige tracking-versie in de DB. Alleen migrations met versie &gt; current draaien.</li>
    </ul>

    <h2>migrations.json</h2>
    <p>Naast het PHP-bestand registreer je elke migratie in <code>cma/config/migrations.json</code> (platform) of <code>config/migrations.json</code> (project). Voorbeeld-entry:</p>
    <pre><code>{
    "version": "2.6.0",
    "description": "Menu structuur naar JSON exporteren",
    "changes": [
        {
            "type": "runPhp",
            "script": "migrations/2.6.0_export_menu.php",
            "note": "Genereert config/menu.json uit tblMenu"
        }
    ]
}
</code></pre>
    <p>De <code>migrations</code> array moet op versie-volgorde gesorteerd zijn; <code>targetVersion</code> bovenaan zegt waar de current versie naartoe moet.</p>

    <h2>Change-types in <code>changes[]</code></h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-180">Type</th><th>Doel</th></tr></thead>
        <tbody>
            <tr><td><code>createVersionTable</code></td><td>Eerste keer-setup van het tracking-table.</td></tr>
            <tr><td><code>addColumn</code> / <code>dropColumn</code></td><td>Schema-wijziging op een bestaande tabel.</td></tr>
            <tr><td><code>addIndex</code> / <code>dropIndex</code></td><td>Index management.</td></tr>
            <tr><td><code>renameTable</code> / <code>dropTable</code></td><td>Tabel-niveau structuur-wijziging.</td></tr>
            <tr><td><code>runSql</code></td><td>Voer een inline SQL-statement uit.</td></tr>
            <tr><td><code>runSqlScript</code></td><td>Voer een SQL-bestand uit.</td></tr>
            <tr><td><code>runPhp</code></td><td>Voer een PHP-script uit — meest flexibele optie voor data-migrations.</td></tr>
        </tbody>
    </table>

    <h2>Eén dialect schrijven, alle backends bedienen</h2>
    <p>Schrijf de SQL in een migratie in het <span class="cma-page__strong">Access-dialect</span> waarin het platform is geschreven, en voer hem uit via de <code>Database</code>-klasse. Die vertaalt naar wat de aangesloten backend accepteert. Een migratie die zelf op de driver vertakt, of die rechtstreeks <code>$conn-&gt;exec()</code> aanroept, draagt zijn eigen dialect mee en werkt dan per definitie maar op één soort database.</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-300">Gebruik</th><th>Waarvoor</th></tr></thead>
        <tbody>
            <tr><td><code>Database::executeDdl($conn, $sql)</code></td><td>Elke <code>CREATE TABLE</code>, <code>ALTER TABLE</code>, <code>CREATE/DROP INDEX</code>. Gooit bij een fout, net als de <code>PDO::exec()</code> die het vervangt.</td></tr>
            <tr><td><code>Database::executeOn($conn, $sql)</code></td><td><code>UPDATE</code>/<code>DELETE</code>/<code>INSERT</code>. Ook <code>query()</code>, <code>fetchAll()</code>, <code>openRS()</code> en de <code>safe*</code>-helpers vertalen mee.</td></tr>
            <tr><td><code>Database::tableExistsPDO($conn, $tabel)</code><br><code>Database::columnExistsPDO($conn, $tabel, $kolom)</code></td><td>Bestaanschecks. Zelf een <code>SELECT TOP 1</code> afvuren werkt niet op SQLite, en de Access-driver meldt een ontbrekende tabel pas bij het ophalen van de rijen — beide zitten hierin verwerkt.</td></tr>
        </tbody>
    </table>
    <p>Wat de vertaling doet, per dialect:</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-220">Access schrijft</th><th class="docs-kol-220">SQLite krijgt</th><th>SQL Server krijgt</th></tr></thead>
        <tbody>
            <tr><td><code>ID AUTOINCREMENT PRIMARY KEY</code></td><td><code>ID INTEGER PRIMARY KEY AUTOINCREMENT</code></td><td><code>ID INT IDENTITY(1,1) PRIMARY KEY</code></td></tr>
            <tr><td><code>MEMO</code></td><td><code>TEXT</code></td><td><code>NVARCHAR(MAX)</code></td></tr>
            <tr><td><code>LONG</code> / <code>YESNO</code></td><td><code>INTEGER</code></td><td><code>INT</code> / <code>BIT</code></td></tr>
            <tr><td><code>SELECT TOP 1 …</code></td><td><code>SELECT … LIMIT 1</code></td><td>ongewijzigd</td></tr>
            <tr><td><code>WHERE actief = True</code></td><td><code>WHERE actief = 1</code></td><td><code>WHERE actief =1</code></td></tr>
            <tr><td><code>DROP INDEX ix ON tbl</code></td><td><code>DROP INDEX ix</code></td><td>ongewijzigd</td></tr>
            <tr><td><code>#2026-08-13#</code></td><td><code>'2026-08-13'</code></td><td><code>CAST('…' AS DATETIME)</code></td></tr>
            <tr><td><code>a &amp; b</code>, <code>ucase()</code>, <code>mid()</code>, <code>nz()</code></td><td><code>a || b</code>, <code>upper()</code>, <code>substr()</code>, <code>ifnull()</code></td><td><code>a + b</code>, <code>upper()</code>, <code>SUBSTRING()</code></td></tr>
        </tbody>
    </table>
    <p>Alleen buiten stringliterals: <code>'Jansen &amp; Zn'</code> blijft staan zoals het er staat. <code>VARCHAR(n)</code>, <code>INTEGER</code> en <code>DATETIME</code> betekenen overal hetzelfde en gaan ongewijzigd door. <code>IIF(a,b,c)</code> blijft ook staan; SQLite kent dat sinds 3.32.</p>

    <h3>De drie Access-datumfuncties</h3>
    <p><code>DateAdd</code>, <code>DateDiff</code> en <code>Format</code> hebben hun eigen vertaler, omdat ze een interval- of formaatstring als argument nemen — precies de literal die je bij een vertaling buiten literals om zou willen laten. Ze worden daarom met een eigen scanner uit de SQL gehaald: die telt haakjes en slaat stringliterals over, zodat <code>Format([Datum], 'dd, mmm')</code> twee argumenten heeft en niet drie, en <code>'Format(x)'</code> in een tekstveld gegevens blijft.</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-300">Access</th><th>SQLite</th></tr></thead>
        <tbody>
            <tr><td><code>DateAdd('d', -30, Now())</code></td><td><code>datetime(…, (-30) || ' days')</code> — intervallen <code>yyyy q m y d w ww h n s</code>. Het aantal mag een expressie of een kolom zijn.</td></tr>
            <tr><td><code>DateDiff('m', a, b)</code></td><td>Het aantal <span class="cma-tool__strong">grenzen</span> tussen a en b, zoals Access telt — niet de verstreken tijd. Van 09:50 naar 10:10 is <code>DateDiff("h")</code> in Access 1 en niet 0, dus beide kanten worden eerst op de eenheid afgekapt. Intervallen <code>yyyy q m y d w h n s</code>.</td></tr>
            <tr><td><code>Format([Datum],'dd mmm yyyy')</code></td><td><code>strftime()</code>, met een <code>CASE</code> voor maand- en dagnamen (die kent SQLite niet). Tokens: <code>yyyy yy mmmm mmm mm m dddd ddd dd d hh h nn n ss s</code>, de Access-namen (<code>Short Date</code>, <code>Long Date</code>, …) en de getalformaten <code>0</code> en <code>0.00</code>.</td></tr>
        </tbody>
    </table>
    <p>In een Access-formaat betekent <code>m</code> de maand, <span class="cma-tool__strong">behalve</span> direct na een uur-token of vlak vóór seconden — dan is het de minuut. <code>'dd mmm yyyy HH:mm'</code>, het meest gebruikte formaat in de rapportqueries, hangt daar volledig van af; zonder die regel leest de tijd als een maand. Maand- en dagnamen zijn Nederlands (<code>SQL::SQLITE_MONTHS_SHORT</code> en verwanten), want dat is de locale waarop de sites draaien.</p>
    <div class="docs-callout docs-callout--warn"><span class="cma-tool__strong">Een formaat dat niet te vertalen is, stopt de query.</span> SQLite heeft namelijk zijn eigen <code>format()</code> — een alias van <code>printf</code> sinds 3.38 — dus een onaangeraakte Access-aanroep geeft géén "no such function" maar bij elke rij letterlijk de formaatstring terug. Onvertaalbare formaten worden daarom herschreven naar <code>access_format_niet_vertaald(<span class="cma-tool__em">waarde</span>, '<span class="cma-tool__em">formaat</span>')</code>, wat SQLite weigert en het formaat in de foutmelding noemt. Aan de vorm van de aanroep wordt gezien welke <code>format()</code> bedoeld is: Access zet de formaatstring op de tweede plaats, SQLite op de eerste — <code>format('%d', x)</code> blijft dus gewoon werken.</div>
    <p>Een onbekend interval in <code>DateAdd</code>/<code>DateDiff</code> blijft staan; SQLite heeft die functies niet, dus "no such function: dateadd" wijst daar vanzelf de weg.</p>
    <div class="docs-callout"><span class="cma-tool__strong">Datum versus datum-met-tijd.</span> <code>DateAdd</code> levert een volledige tijdstempel op, net als in Access. SQLite vergelijkt datums echter als tekst, dus <code>datum &gt;= DateAdd('d',-30,Now())</code> tegen een kolom die alleen <code>'2026-08-13'</code> bevat laat de grensdag vallen: <code>'2026-07-14'</code> is als tekst kleiner dan <code>'2026-07-14 00:00:00'</code>. Bewaar datumkolommen op een SQLite-site dus met tijd (dat doen de migraties zelf ook), of vergelijk met <code>date(…)</code> om beide kanten op dagniveau te brengen.</div>

    <h3 id="doc-postgres">PostgreSQL</h3>
    <p>Dezelfde aanpak als bij SQLite: de SQL blijft in het Access-dialect staan en <code>SQL::processSQL()</code> / <code>SQL::processDdl()</code> vertalen op de weg naar de driver. Dat gebeurt alleen buiten stringliterals, met dezelfde scanner voor <code>DateAdd</code>, <code>DateDiff</code>, <code>Format</code> en <code>InStr</code> (haakjes en komma's in een literal tellen niet mee).</p>
    <table class="listtable">
        <thead><tr class="listheader"><th>Access schrijft</th><th>PostgreSQL krijgt</th></tr></thead>
        <tbody>
            <tr><td><code>[Naam]</code>, <code>[tblKlant].[ID]</code>, <code>[User]</code></td><td><code>"naam"</code>, <code>"tblklant"."id"</code>, <code>"user"</code> — kleine letters én tussen aanhalingstekens. PostgreSQL vouwt namen zonder aanhalingstekens naar kleine letters, dus <code>[Naam]</code>, <code>Naam</code> en <code>NAAM</code> blijven dezelfde kolom (zoals in Access) en gereserveerde woorden als <code>user</code> en <code>order</code> zijn veilig. <code>processDdl()</code> volgt dezelfde regel, dus de tabel die een migratie aanmaakt is de tabel die een query vindt.</td></tr>
            <tr><td><code>"KBA"</code></td><td><code>'KBA'</code> — in PostgreSQL is <code>"x"</code> een identifier</td></tr>
            <tr><td><code>SELECT TOP 5 …</code></td><td><code>SELECT … LIMIT 5</code></td></tr>
            <tr><td><code>DELETE * FROM</code></td><td><code>DELETE FROM</code></td></tr>
            <tr><td><code>= True</code>, <code>= -1</code>, <code>= False</code></td><td><code>= TRUE</code>, <code>= TRUE</code>, <code>= FALSE</code> (een echt booleantype; <code>= 1</code> is er een fout)</td></tr>
            <tr><td><code>a LIKE 'x%'</code></td><td><code>a ILIKE 'x%'</code> — Access negeert hoofdletters, het PostgreSQL-<code>LIKE</code> niet</td></tr>
            <tr><td><code>a &amp; b</code></td><td><code>a || b</code></td></tr>
            <tr><td><code>Now()</code>, <code>Date()</code>, <code>GetDate()</code></td><td><code>LOCALTIMESTAMP</code>, <code>CURRENT_DATE</code>, <code>LOCALTIMESTAMP</code></td></tr>
            <tr><td><code>#2026-08-13#</code></td><td><code>'2026-08-13'</code> — PostgreSQL zet de tekst om naar het type van de kolom</td></tr>
            <tr><td><code>IIf(a,b,c)</code> (ook genest)</td><td><code>(CASE WHEN a THEN b ELSE c END)</code> — PostgreSQL kent geen IIF</td></tr>
            <tr><td><code>Nz(a,b)</code>, <code>IsNull(a)</code>, <code>Int(a)</code></td><td><code>COALESCE(a,b)</code>, <code>(a IS NULL)</code>, <code>FLOOR(a)</code></td></tr>
            <tr><td><code>ucase</code> <code>lcase</code> <code>len</code> <code>mid</code> <code>a MOD b</code></td><td><code>upper</code> <code>lower</code> <code>length</code> <code>substr</code> <code>a % b</code></td></tr>
            <tr><td><code>InStr(s, x)</code> / <code>InStr(start, s, x)</code></td><td><code>strpos(s, x)</code> / de zoekactie op het staartstuk, teruggerekend naar de oorspronkelijke positie</td></tr>
            <tr><td><code>Year(d)</code> <code>Month</code> <code>Day</code> <code>Hour</code> <code>Minute</code> <code>Second</code> <code>Weekday</code></td><td><code>EXTRACT(… FROM CAST(d AS timestamp))</code>; <code>Weekday</code> telt vanaf zondag = 1 zoals Access</td></tr>
            <tr><td><code>CInt</code> <code>CLng</code> <code>CDbl</code> <code>CStr</code> <code>CDate</code> <code>CBool</code> …</td><td><code>CAST(x AS integer | double precision | text | timestamp | boolean)</code></td></tr>
            <tr><td><code>DateAdd('d', -30, Now())</code></td><td><code>(CAST(… AS timestamp) + (-30) * INTERVAL '1 day')</code>; zelfde intervallen en dezelfde <code>m</code> = maanden, <code>n</code> = minuten als bij SQLite</td></tr>
            <tr><td><code>DateDiff('h', a, b)</code></td><td>Het aantal <span class="cma-tool__strong">grenzen</span> (zoals Access), via <code>date_trunc</code> / datumverschil; niet de verstreken tijd</td></tr>
            <tr><td><code>Format([Datum],'dd mmm yyyy')</code></td><td><code>to_char()</code> met een <code>CASE</code> voor de Nederlandse maand- en dagnamen (<code>to_char</code> gebruikt anders de serverlocale). Dezelfde tokens, benoemde formaten en <code>m</code>-versus-minuut-regel als bij SQLite; <code>0</code> en <code>0.00</code> werken ook.</td></tr>
            <tr><td><code>SELECT @@IDENTITY</code></td><td><code>SELECT lastval()</code> — per verbinding, net als <code>@@IDENTITY</code></td></tr>
        </tbody>
    </table>
    <table class="listtable">
        <thead><tr class="listheader"><th>Schema (Access)</th><th>PostgreSQL</th></tr></thead>
        <tbody>
            <tr><td><code>ID AUTOINCREMENT PRIMARY KEY</code></td><td><code>ID INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY</code></td></tr>
            <tr><td><code>MEMO</code> / <code>LONGTEXT</code> / <code>NVARCHAR(MAX)</code> / <code>TEXT(50)</code></td><td><code>TEXT</code> / <code>TEXT</code> / <code>TEXT</code> / <code>VARCHAR(50)</code></td></tr>
            <tr><td><code>YESNO</code> / <code>BIT</code>, met <code>DEFAULT -1|0|True|False</code></td><td><code>BOOLEAN DEFAULT TRUE|FALSE</code></td></tr>
            <tr><td><code>LONG</code> / <code>BYTE</code> / <code>CURRENCY</code> / <code>DOUBLE</code> / <code>SINGLE</code></td><td><code>INTEGER</code> / <code>SMALLINT</code> / <code>NUMERIC(19,4)</code> / <code>DOUBLE PRECISION</code> / <code>REAL</code></td></tr>
            <tr><td><code>DATETIME</code> / <code>GUID</code></td><td><code>TIMESTAMP</code> / <code>UUID</code></td></tr>
            <tr><td><code>ALTER COLUMN [x] VARCHAR(30) WITH COMPRESSION</code></td><td><code>ALTER COLUMN "x" TYPE VARCHAR(30)</code></td></tr>
            <tr><td><code>DROP INDEX ix ON tbl</code></td><td><code>DROP INDEX ix</code></td></tr>
        </tbody>
    </table>

    <h4>Wat bewust niet wordt vertaald</h4>
    <p>Deze verschillen zijn niet met een patroon veilig te herschrijven; ze moeten bij de overstap in de data of de query worden opgelost.</p>
    <ul>
        <li><span class="cma-tool__strong">Hoofdletters in <code>=</code>.</span> Access vergelijkt tekst zonder hoofdlettergevoeligheid, PostgreSQL met. <code>WHERE naam = 'jansen'</code> vindt 'Jansen' dus niet meer. <code>LIKE</code> wordt wel <code>ILIKE</code>; voor <code>=</code> kies je per kolom: <code>lower(kolom) = lower(waarde)</code> in de query, of een <code>citext</code>-kolom.</li>
        <li><span class="cma-tool__strong">Boolean <code>= 1</code> / <code>= 0</code>.</span> Een <code>BOOLEAN</code>-kolom vergelijk je met <code>TRUE</code>/<code>FALSE</code>. Alleen <code>-1</code> en <code>True</code>/<code>False</code> worden herkend; <code>= 0</code> en <code>= 1</code> kunnen ook een gewoon getal zijn en blijven staan, waarna PostgreSQL ze met <code>operator does not exist: boolean = integer</code> afwijst. En omgekeerd: <code>= -1</code> wordt <code>= TRUE</code>, ook op een kolom waar -1 een echte waarde is.</li>
        <li><span class="cma-tool__strong">Booleans in PHP.</span> <code>pdo_pgsql</code> levert een boolean als <code>true</code>/<code>false</code>; Access leverde <code>-1</code>/<code>0</code>. Code die op <code>== -1</code> test, moet daarop nagekeken worden.</li>
        <li><span class="cma-tool__strong">Delen.</span> <code>/</code> op twee integers kapt in PostgreSQL af (<code>5 / 2 = 2</code>), in Access levert het <code>2.5</code>. Cast een van beide naar <code>numeric</code>.</li>
        <li><span class="cma-tool__strong">NULL in een samenstelling.</span> <code>'a' &amp; NULL</code> gaf in Access <code>'a'</code>; <code>'a' || NULL</code> geeft <code>NULL</code>. Gebruik <code>COALESCE(kolom, '')</code> of <code>concat_ws</code> waar een kolom leeg kan zijn.</li>
        <li><span class="cma-tool__strong">Alleen die functies.</span> <code>Nz(x)</code> met één argument, <code>InStr</code> met vergelijkingsmodus, <code>First()</code>, <code>Round(x, n)</code> op een <code>double precision</code> en subquery's met <code>TOP</code> worden niet vertaald en geven een duidelijke PostgreSQL-fout (<code>function nz(…) does not exist</code>) in plaats van een stil verkeerd antwoord.</li>
        <li><span class="cma-tool__strong">GROUP BY.</span> PostgreSQL eist dat elke niet-geaggregeerde kolom in de <code>GROUP BY</code> staat; Access was daar slapper in.</li>
        <li><span class="cma-tool__strong">Kolomnamen in het resultaat</span> komen in kleine letters terug. <code>RecordSet</code> zoekt velden hoofdletterongevoelig, dus <code>$rs-&gt;Fields['Naam']</code> blijft werken; code die de ruwe PDO-rij als array leest, moet <code>naam</code> gebruiken.</li>
    </ul>
    <p>Controleer een nieuwe vertaalregel altijd één keer tegen een echte PostgreSQL-server: <code>PostgresDialectTest</code> bewijst welke tekst er naar de driver gaat, niet dat de server die accepteert.</p>

    <h2>Idempotent &amp; rerunnable</h2>
    <p>Een migratie kan opnieuw uitgevoerd worden via de "Rerun migration" knop op de Migraties-tool. Schrijf je migratie zó dat dat veilig is:</p>
    <pre><code>// In je migration PHP:
$conn = Database::getConnection('data');   // of welke databases.json-entry je ook target

if (!Database::tableExistsPDO($conn, 'tblNewThing')) {
    Database::executeDdl($conn, 'CREATE TABLE tblNewThing (
        ID AUTOINCREMENT PRIMARY KEY,
        Notitie MEMO
    )');
}

// addColumnPDO checkt zelf of de kolom er al is en vertaalt het type mee.
Database::addColumnPDO($conn, 'tblOrders', 'discountCode', 'VARCHAR(50)');
</code></pre>
    <p>Met een connection-string in plaats van een PDO-handle: <code>Database::tableExists($connString, $tabel)</code> (connection eerst) en <code>MigrationService::columnExists($tabel, $kolom, $connString)</code> (tabel eerst). <code>Database::tableExists()</code>, <code>Database::fieldExists($conn, $tabel, $kolom)</code> en <code>Database::addField()</code> werken op de meegegeven PDO-handle; met een string of <code>null</code> op de standaardverbinding <code>data</code>.</p>
    <p>De if-check voorkomt dat een rerun een fout geeft op "tabel bestaat al" / "kolom bestaat al". Voor data-migrations: check eerst of de target-rows al de gewenste staat hebben en sla over.</p>
    <p><span class="cma-tool__strong">Alle migraties in één keer.</span> Op een nieuwe of nog niet gemigreerde database (een site die live gaat) draaien alle migraties achter elkaar in één proces. Haal daarom geen kolom weg die een andere migratie toevoegt: de loper ziet de eerste dan als openstaand (schema drift) en de volgende deploy zet de kolom terug; <code>MigrationSchemaDriftTest</code> bewaakt dat. Houd ook geen resultaat vast (<code>$rs = $conn-&gt;query(…)</code>) als daarna een transactie begint: het Access-stuurprogramma weigert die zolang een statement openstaat (HY011, <span class="cma-tool__em">Het kenmerk kan nu niet worden ingesteld</span>). Haal de rijen op met <code>-&gt;fetchAll()</code> zonder het statement te bewaren, of sluit het met <code>closeCursor()</code>. En declareer geen functie die de site ook heeft: een latere migratie in hetzelfde proces laadt die en dan volgt <span class="cma-tool__em">Cannot redeclare</span>.</p>

    <h2>MIGRATION_RUNNING constant</h2>
    <p>Sommige migration-scripts hebben volledige bootstrap niet nodig en willen 'm zelfs vermijden (b.v. omdat een migration een tabel wijzigt die bootstrap zelf leest). Definieer aan het begin:</p>
    <pre><code>define('MIGRATION_RUNNING', true);
</code></pre>
    <p>Bootstrap-paden die deze constant zien skippen niet-essentiële initialisatie.</p>

    <h2>Pre-migration backup</h2>
    <p>De Migraties-tool heeft een toggle "Auto-backup voor migratie". Aan: <code>BackupService::createMigrationBackup()</code> draait per affected database voordat de migratie start, met de migratie-versie als label. Uit: skip — zinvol voor data-only migrations die geen schema raken.</p>

    <h2 id="multisource">Multi-source migrations</h2>
    <p><code>MigrationService</code> draait altijd de platform-source (<code>cma/config/migrations.json</code>, tracking-table <code>_cma_version</code>) en daarnaast elke <span class="cma-page__strong">extra source</span> die de site registreert. Elke source heeft een eigen manifest én een eigen tracking-table, zodat de high-water-mark per source apart bijgehouden wordt.</p>
    <p>Registreren doe je in <code>app.php</code> (vóór de CMA draait):</p>
    <pre><code>$GLOBALS['Application']['migration_sources_extra'] = [
    [
        'name'          =&gt; 'karaat',                           // uniek; niet 'platform'
        'file'          =&gt; __DIR__ . '/migrations/site_migrations.json',
        'trackingDb'    =&gt; 'data',                             // databases.json-entry
        'trackingTable' =&gt; '_cma_karaat_version',              // optioneel, default _cma_&lt;name&gt;_version
    ],
];</code></pre>
    <p>Het manifest heeft dezelfde vorm als <code>migrations.json</code> (een <code>migrations[]</code> array met <code>version</code> / <code>description</code> / <code>changes[]</code>). De tracking-table wordt automatisch aangemaakt bij de eerste run.</p>
    <div class="docs-callout"><span class="cma-page__strong">Script-paden in een extra source.</span> Voor <code>runPhp</code> / <code>runSqlScript</code> wordt <code>script</code> zó opgelost: (1) een absoluut pad wordt letterlijk gebruikt; (2) anders wint een pad dat bestaat <span class="cma-page__strong">relatief aan de map van het manifest</span> — dáár zet je het script van een site-eigen migratie, naast zijn manifest, buiten <code>cma/</code>; (3) anders valt het terug op <code>cma/</code>-relatief (waar de platform-scripts staan). Dus <code>"script": "1.0.0_fix.php"</code> in <code>migrations/site_migrations.json</code> laadt <code>migrations/1.0.0_fix.php</code>.</div>
    <p>Volgorde: platform-migrations eerst, dan de extra sources in registratie-volgorde. Versie-volgorde is gegarandeerd binnen een source; een site-migratie die van een platform-tabel afhangt draait sowieso ná de platform-source.</p>

    <div class="docs-callout"><span class="cma-page__strong">Versie-nummering voor site-migraties.</span> Geef site-eigen migraties een versie in het <span class="cma-page__strong">0.x.x-bereik</span> (begin bij <code>0.1.0</code>). Het platform gebruikt <code>1.0.0</code> en hoger (en groeit daar over releases naartoe), dus een site-migratie op bijv. <code>1.0.0</code> botst met de platform-versie <code>1.0.0</code>. Elke source heeft weliswaar een eigen tracking-tabel — apply-all voert beide uit — maar bij een gedeeld versienummer is "opnieuw uitvoeren" op alleen dat nummer dubbelzinnig. De <a href="tools.php?tool=migrations" target="_top">Migraties-tool</a> meldt het nu expliciet ("Let op…") wanneer een site-source een versie ≥ 1.0.0 gebruikt of wanneer twee sources hetzelfde versienummer definiëren. (Het platform heeft zelf één historische <code>0.0.1</code>-bootstrap; daarom start je site-migraties bij <code>0.1.0</code>.)</div>

    <h2>Test &amp; deploy workflow</h2>
    <ol>
        <li>Schrijf de migratie + registreer in <code>migrations.json</code>.</li>
        <li>Run op je dev-omgeving via <a href="tools.php?tool=migrations" target="_top">Tools → Migraties</a>. Auto-backup aan voor dev-safety.</li>
        <li>Voer Rerun uit om idempotentie te valideren — moet "geen wijzigingen" rapporteren.</li>
        <li>Commit + push. De deploy past openstaande migraties zelf toe (zie hieronder); zet je <code>DEPLOY_MIGRATE=0</code>, dan doe je het na de deploy met de Migraties-tool.</li>
    </ol>

    <h2>Vanaf de opdrachtregel</h2>
    <p><code>cma/migrate.php</code> is dezelfde <code>MigrationService</code> zonder scherm: één proces, één exitcode. Dit is wat de deployer aanroept, en wat je zelf draait als je geen browser bij de hand hebt.</p>
    <pre><code>php cma/migrate.php              # openstaande migraties toepassen (met back-up)
php cma/migrate.php --check      # alleen tonen; exit 1 als er werk openstaat
php cma/migrate.php --no-backup  # zonder back-up vooraf
</code></pre>
    <p>Exitcodes: <code>0</code> = niets te doen of alles toegepast, <code>1</code> = mislukt, <code>2</code> = verkeerd aangeroepen. Alleen CLI — via de webserver geeft het script een <code>404</code>, want het kent geen inlog en zou anders een ongeauthenticeerde schrijfactie op de database zijn; de browserroute is de <a href="tools.php?tool=migrations" target="_top">Migraties-tool</a>.</p>
    <p>Twee dingen die stille mislukkingen voorkomen, en waarom ze er staan: de loper zet <code>REQUEST_URI</code> op <code>/cma/migrate.php</code> vóór de bootstrap (het onderhoudsscherm van <code>_bootstrap.php</code> slaat CLI over, maar een ouder <code>_bootstrap.php</code> kent die uitzondering niet en kijkt alleen naar het pad — zonder deze regel brak het script daar midden in het onderhoudsvenster van de deploy met een 503 af, precies wanneer het moet draaien), en een shutdown-wachter maakt van een bootstrap die halverwege stopt een exit&nbsp;1. Zonder die twee eindigt zo'n afbreking met exitcode 0 en leest de deployer dat als "migraties gedaan".</p>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=database">Database &amp; RecordSet</a>, <a href="documentation.php?topic=backups">Backups</a>, <a href="documentation.php?topic=deployment">Deployment</a> (deploy_post.php).
    </div>
    <?php
}

function render_doc_json_forms(): void
{
    ?>
    <h1>JSON-gedreven formulieren</h1>
    <p class="docs-meta">Hoe het formulier-systeem werkt: definitie → loader → renderer → form.php entry point.</p>

    <h2>Definitie-bestanden</h2>
    <p>Form-definities zijn JSON-bestanden die de oude MS Access repository hebben vervangen. Locaties:</p>
    <ul>
        <li><code>cma/assets/forms/definitions/&lt;form_name&gt;.json</code> — platform-bundled forms (CMA-internal: gebruikers, groepen, etc.). Worden door composer update overschreven.</li>
        <li><code>assets/forms/&lt;form_name&gt;.json</code> op site-root — project-eigen forms. Niet door Installer aangeraakt.</li>
    </ul>
    <p>Schema-validatie: <code>cma/config/schema/&lt;naam&gt;.schema.json</code> bevat de JSON Schema's. Editors lezen deze in voor IntelliSense.</p>

    <h2>JsonFormLoader</h2>
    <p>De loader leest het JSON-bestand, cached het in memory + op disk, en lost <code>includes</code> / inherited fields op. Belangrijkste API:</p>
    <pre><code>use Cma\Services\JsonFormLoader; // namespace, NIET autoloaded — require_once in bootstrap.inc

$def = JsonFormLoader::load('opleidingen');
//   Returns ?array (null als form niet bestaat). Hierarchical, met
//   inherited definities reeds gemerged.

$raw = JsonFormLoader::loadRaw('opleidingen');
//   Zelfde maar zonder inheritance — voor formulier-editor gebruik.

JsonFormLoader::exists('opleidingen');                    // bool
JsonFormLoader::listForms();                              // array van slugs
JsonFormLoader::getSubforms('opleidingen');               // array van subform-defs
JsonFormLoader::clearCache('opleidingen');                // invalidate cache
JsonFormLoader::setFileCacheEnabled(false);               // disable disk-cache
</code></pre>
    <p>Caching is automatisch on: in-memory per request, APCu (een uur) en disk in <code>.cache/cma/forms/</code> (een week). APCu en disk onthouden allebei de wijzigingstijd van het JSON-bestand waaruit ze gemaakt zijn; heeft het bestand nu een andere tijd (nieuwer of ouder, zoals na FTP of een back-up), dan telt de cache niet en wordt de definitie opnieuw ingelezen. Het bewaarde formulierscherm draagt om dezelfde reden zijn cachesleutel. Een aanpassing in <code>assets/forms/&lt;naam&gt;.json</code> is dus bij het volgende verzoek zichtbaar, zonder cache te legen. In de browser bewaart <code>sw.js</code> het lege scherm: na F5 komt elk formulier van de server, zonder F5 staat een wijziging er bij de tweede keer openen. Editor-tools roepen daarnaast <code>clearCache</code> aan na een save.</p>

    <h2>Definitie-schema</h2>
    <p>Het volledige schema staat in <code>cma/config/schema/form-definition.schema.json</code> (titel <span class="cma-tool__em">CMA Form Definition</span>). Zet die als <code>$schema</code> bovenaan je definitie zodat editors IntelliSense + validatie geven. Een minimale, schema-geldige definitie:</p>

    <p><span class="cma-tool__em">Let op het aantal <code>../</code>-stappen.</span> Een <code>$schema</code>-verwijzing wordt opgelost ten opzichte van de map van het bestand zélf, en de twee definitie-mappen liggen niet even diep. Klopt het pad niet, dan valt de editor stil terug op géén validatie en géén IntelliSense — er verschijnt geen waarschuwing, de definitie ziet er gewoon goed uit.</p>
    <table class="listtable">
        <thead><tr><th>Definitie staat in</th><th>Correcte <code>$schema</code></th></tr></thead>
        <tbody>
            <tr><td><code>cma/assets/forms/definitions/</code> (intern)</td><td><code>../../../config/schema/form-definition.schema.json</code></td></tr>
            <tr><td><code>assets/forms/</code> (app-specifiek)</td><td><code>../../cma/config/schema/form-definition.schema.json</code></td></tr>
        </tbody>
    </table>
    <p>Schrijf je zelf een generator, bereken het pad dan uit de doelmap in plaats van het in te typen: <code>JsonFormLoader::schemaRef($doelmap)</code> doet dat (bovenop <code>App\Library\File::relativePath()</code>). De ingebouwde generatoren — de formulier-wizard en <span class="cma-tool__em">Genereer form definities</span> — gebruiken die al.</p>
    <pre><code>{
    "$schema": "../../../config/schema/form-definition.schema.json",
    "name": "opleidingen",
    "title": "Opleidingen",
    "table": "tblOpleidingen",
    "database": "data",
    "idField": "ID",
    "allowAdd": true,
    "allowDelete": true,
    "listColumns": ["naam", "startDatum", "actief"],
    "fields": [
        {"name": "naam",       "type": "textbox",  "caption": "Naam", "required": true, "maxLength": 100},
        {"name": "startDatum", "type": "date",     "caption": "Startdatum", "format": "date"},
        {"name": "actief",     "type": "checkbox", "caption": "Actief"}
    ]
}
</code></pre>

    <h3>Top-level opties</h3>
    <p>(<span class="cma-tool__strong">*</span> = verplicht)</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-190">Key</th><th>Betekenis</th></tr></thead>
        <tbody>
            <tr><td><code>name</code> <span class="cma-tool__strong">*</span></td><td>Unieke form-identifier (lowercase, underscores toegestaan).</td></tr>
            <tr><td><code>table</code> <span class="cma-tool__strong">*</span></td><td>Database-tabel waar records in staan.</td></tr>
            <tr><td><code>fields</code> <span class="cma-tool__strong">*</span></td><td>Array van velddefinities (zie hieronder).</td></tr>
            <tr><td><code>title</code> / <code>titleEnglish</code></td><td>Weergavetitel (NL / EN).</td></tr>
            <tr><td><code>database</code></td><td>Connectienaam uit <code>databases.json</code> (default <code>data</code>).</td></tr>
            <tr><td><code>idField</code></td><td>Naam van het primary-key veld.</td></tr>
            <tr><td><code>listColumns</code></td><td>Kolommen in de list/tree-weergave. Ontbreekt dit, dan toont de tabelweergave standaard de eerste <code>LIST_DEFAULT_COLUMNS</code> velden (Systeeminstellingen → Lijsten, standaard 6) in de volgorde van het detailformulier, zonder groepen, memo's, bestanden en het verplichte filterveld; <code>skipInTableView: true</code> op een veld slaat het over, <code>showInTableView: true</code> haalt een normaal overgeslagen type (afbeelding) er juist bij. Een kolomkeuze die de gebruiker zelf opslaat (kolomkiezer) gaat vóór en kent geen grens.</td></tr>
            <tr><td><code>listQuery</code></td><td>Eigen SQL voor de list/tree (overschrijft de standaard SELECT).</td></tr>
            <tr><td><code>quickSearchFields</code></td><td>Comma-gescheiden veldnamen voor het snelzoek-veld. Leeg: het snelzoeken doorzoekt de lijstkolommen, alle tekstachtige velden van het formulier en alle keuzelijsten; een getal vindt ook het record-id. Een <span class="cma-tool__strong">keuzelijst</span> (<code>combobox</code>/<code>select</code>) zoekt op de tekst die je ziet, niet op de opgeslagen sleutel: zoeken op een docentnaam vindt de records met die docent in <code>fkDocent</code>, via <code>[fkDocent] IN (SELECT [idField] FROM [sourceTable] WHERE [displayField] LIKE '%term%')</code>. Is <code>displayField</code> een alias van een expressie in de <code>sql</code> van het veld (<code>[VolledigeNaam] &amp; ' (' &amp; [code] &amp; ')' AS Descr</code>), dan wordt die <code>sql</code> zonder <code>ORDER BY</code> een afgeleide tabel. Een keuzelijst wordt overgeslagen als dat niet veilig kan: geen <code>idField</code>/<code>displayField</code>, een andere <code>database</code> dan het formulier, een <code>sql</code> met recordparameters (<code>[fkOpleiding]</code>, Access zou om een parameterwaarde vragen en de hele lijst laten mislukken) of met <code>GROUP BY</code>. Staat een keuzelijst in <code>quickSearchFields</code>, dan zoekt hij op dezelfde manier op zijn weergavetekst. Het snelzoekveld werkt tijdens het typen: het filtert direct de geladen rijen en zoekt na 300 ms (vanaf 2 tekens) ook op de server, zodat een record dat niet in de geladen rijen zit zonder Enter verschijnt; een leeg veld haalt de volledige lijst terug. Dat serverzoeken geldt ook in de boomweergave (en bij Enter): de boom laadt maar een deel van de records (de lijstlimiet), dus een record in een groep die niet is geladen (bij Logins: Docenten, die na Deelnemers komt) staat alleen in het serverresultaat; de server geeft dezelfde boom terug met alleen de treffers. Het filter blijft staan als je een record kiest.</td></tr>
            <tr><td><code>activeField</code></td><td>Veld dat actief (1=groen) / inactief (0) markeert in de list.</td></tr>
            <tr><td><code>allowAdd</code> / <code>allowDelete</code> / <code>allowCopy</code></td><td>Toolbar-acties aan/uit.</td></tr>
            <tr><td><code>recurseField</code></td><td>Zelfverwijzende boom: kolom met het id van het ouderrecord. Records zonder ouder zijn de wortels; een record met kinderen wordt een aanklikbare map (de <code>recurseTree</code> van list.asp).</td></tr>
            <tr><td><code>securityByUser</code></td><td>Rij-niveau autorisatie: in de rechtenmatrix wordt de kolom <span class="cma-tool__strong">Eigen</span> (niveau 20, "alleen eigen records") voor dit formulier toekenbaar. Gebruikers met dat niveau zien in boom en tabel alleen rijen waarvan de kolom <code>userid</code> (zo nodig via <code>AS userid</code> in de <code>listQuery</code>) hun CMA-gebruikers-id is, mogen toevoegen en hun eigen records wijzigen/verwijderen; records van anderen zijn alleen-lezen.</td></tr>
            <tr><td><code>storeLastModified</code></td><td>Houd bij wie het record het laatst wijzigde en wanneer (<code>LastModifiedUser</code>, <code>LastModifiedDate</code>); de kop toont <span class="cma-page__em">Laatst gewijzigd</span> met de naam. Staat het nummer niet meer in <code>tblUsers</code>: <span class="cma-page__em">gebruiker 86 (waarschijnlijk verwijderd)</span>; zonder nummer: <span class="cma-page__em">onbekend</span>.</td></tr>
            <tr><td><code>protectedRecords</code></td><td>Record-IDs die niet verwijderd mogen worden. Bij de groepen is dat nummer 0, "Iedereen": die rechten gelden voor elke gebruiker die inlogt, zonder lidmaatschap. Hij wordt bij het inloggen aangemaakt als hij ontbreekt.</td></tr>
            <tr><td><code>filter</code></td><td>Configuratie van de filter-dropdown.</td></tr>
            <tr><td><code>extraButtons</code></td><td>Custom toolbar-knoppen (<code>slot</code>, <code>icon</code>, <code>title</code>, <code>url</code>, <code>target</code>, <code>openInNewWindow</code>, <code>mobileText</code>, <code>condition</code>). Op een telefoon toont een knop alleen zijn icoon; met <code>mobileText</code> (<span class="cma-tool__em">Tekst op mobiel</span> in de formuliereditor), of zonder eigen <code>icon</code>, blijft de titel staan. Ondersteunt placeholders zoals <code>[slug]</code>. <code>icon</code> kent drie vormen: een <code>lnr …</code> CSS-class, een platform-icoonnaam (genormaliseerd naar <code>/cma/assets/icons/</code>, met automatische <code>.png</code>→<code>.svg</code>-swap — de gebundelde set is SVG-only), of een <span class="cma-tool__strong">absoluut site-pad</span> zoals <code>/assets/icons/ico-moodle.png</code> dat exact zo wordt gebruikt. Site-eigen iconen horen in <code>/assets/icons/</code> op de site-root (Installer blijft er vanaf); in <code>/cma/assets/icons/</code> worden ze door composer update overschreven en door de svg-swap ge-404't.</td></tr>
            <tr><td><code>tips</code></td><td>Helptips in de zijbalk.</td></tr>
            <tr><td><code>postHandler</code> / <code>afterPostUrl</code> / <code>previewUrl</code> / <code>onLoadJs</code></td><td>Hooks: eigen POST-handler PHP-bestand; <code>afterPostUrl</code> = pagina die na elke save én delete gePOST wordt met alle velden, hun <code>_old_*</code>-waarden, de changelog met <code>_changelog_flds</code> (komma-lijst van gewijzigde veldnamen, keuzelijsten, datum-/tijdkiezers en radiogroepen inbegrepen). Keuzelijsten, datum-/tijdkiezers en radiogroepen komen met dezelfde waarde mee als bij het opslaan (een checklist als komma-lijst), naast het <code>&lt;veld&gt;__label</code> van een keuzelijst; bij delete zijn het de waarden van vlak vóór het verwijderen en <code>_changelog_type</code> (add/edit/delete), <code>formid</code>, <code>recid</code>, <code>table</code> &mdash; de database-trigger die Access niet kent (<code>../cma_afterpost.asp</code> wordt <code>/cma_afterpost.php</code>). Een bestaand record waarin niets gewijzigd is, wordt niet opgeslagen en krijgt dus ook geen afterPostUrl-post; preview-URL-template (de knop heet <span class="cma-tool__em">Voorbeeld</span>, of de tekst in <code>previewLabel</code>); on-load JavaScript. Een relatieve URL in <code>afterPostUrl</code>, <code>previewUrl</code> en de <code>url</code> van een <code>extraButtons</code>-knop geldt vanaf <code>/cma/</code>, zoals in de klassieke CMA: <code>../eval_voorbeeld.php</code> is <code>/eval_voorbeeld.php</code>, <code>tools.php</code> is <code>/cma/tools.php</code>, en <code>.asp</code> wordt <code>.php</code> (<code>FormTemplate::resolveDefinitionUrl</code>). De server zet ze om: de browser zou ze vanaf <code>/cma/form/&lt;naam&gt;/&lt;id&gt;</code> een map te diep opzoeken. Een externe URL, <code>//[domein]/…</code>, <code>javascript:</code>, <code>mailto:</code> en <code>#</code> blijven zoals ze zijn.</td></tr>
            <tr><td><code>notificaties</code> (gebruikers)</td><td>Wie op het gebruikersformulier bij <span class="cma-tool__em">Notificaties</span> een formulier aanvinkt, krijgt na elke toevoeging, wijziging of verwijdering in dat formulier een e-mail met de wijzigingen (los van de monitoring-instelling); met <span class="cma-tool__em">Geen notificaties eigen wijzigingen</span> niet voor eigen acties. De oude <span class="cma-tool__em">Data meldingen</span> (verlopen XML-gegevensbronnen, <code>tblUserDataNotifications</code>, dagelijkse taak) zijn vervallen: het platform heeft geen XML-store-runtime, dus de conditie "bron raakt over N dagen leeg" is niet te bepalen; <code>task.php</code> mailt daar niet meer voor.</td></tr>
            <tr><td><code>allowDelete</code></td><td>Verwijderen is definitief (<code>DELETE</code>). Er is geen soft delete: het klassieke <code>DeletedField</code> is nooit gebruikt en niet overgenomen; wie een record wil bewaren markeert het via een eigen veld (bijv. <code>actief</code>) en filtert daarop.</td></tr>
            <tr><td><code>clearCache</code></td><td>Lijst glob-patronen (relatief aan de site-<code>cache/</code>-map) die na elke geslaagde save gewist worden &mdash; de moderne opvolger van <code>cma_afterpost.asp</code>. <code>{ID}</code>/<code>{id}</code> wordt vervangen door het record-id, bijv. <code>["prod_detail_v8_{ID}.html", "stenen_*.html"]</code>. Wist ook de data-cachelaag (<code>App\Library\Cache</code>) zodat afgeleide lijsten/carousels niet verouderen. Best-effort en gesandboxed tot <code>cache/</code>.</td></tr>
            <tr><td><code>title</code> / <code>titleSingular</code></td><td>Weergavetitel (meervoud, voor lijst-koppen en tab-titels) en het enkelvoud (voor "X toevoegen/wijzigen"-titels). Ontbreekt <code>titleSingular</code>, dan wordt het Nederlandse enkelvoud automatisch afgeleid van <code>title</code> — dat werkt alleen op het láátste woord, dus zet bij meerwoordige titels als "Resultaten per deelnemer" een expliciete <code>titleSingular</code> ("Resultaat per deelnemer"). Ook de subform-add-popup gebruikt deze titels (via <code>CMA.formConfig.subforms</code>); voordien viel die terug op de rauwe form-naam ("Toetsen_per_deelnemer toevoegen").</td></tr>
            <tr><td><code>parentForm</code></td><td>Naam van het parent-form (alleen voor subforms).</td></tr>
            <tr><td><code>subforms</code></td><td>Geneste subform-definities (zie hieronder).</td></tr>
        </tbody>
    </table>

    <h3>Veld-opties (<code>fields[]</code>)</h3>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-190">Key</th><th>Betekenis</th></tr></thead>
        <tbody>
            <tr><td><code>name</code> <span class="cma-tool__strong">*</span></td><td>Kolomnaam in de tabel.</td></tr>
            <tr><td><code>type</code> <span class="cma-tool__strong">*</span></td><td>Control-type — zie de lijst hieronder.</td></tr>
            <tr><td><code>caption</code> / <code>captionEnglish</code></td><td>Label (NL / EN). Ontbreekt de caption, dan valt de weergave terug op de ruwe veldnaam; bekende afkortingen uit geconverteerde databases worden daarbij vertaald (<code>JsonFormService::fieldNameCaption</code>, o.a. <code>descr</code> → "Omschrijving") — breid die map uit als er meer opduiken. Als kolomkop in de lijst en in subformulieren telt alleen het deel vóór een <code>&lt;br&gt;</code>, zonder tags (<code>JsonFormService::columnTitle</code>): een meerregelige caption boven een invoerveld blijft dan een korte kop boven een kolom.</td></tr>
            <tr><td><code>hint</code> / <code>hintEnglish</code></td><td>Tooltip-tekst.</td></tr>
            <tr><td><code>required</code> / <code>readonly</code></td><td>Verplicht / alleen-lezen. <code>readOnly</code> (met hoofdletter, zoals de platformformulieren het schrijven) betekent hetzelfde; elke lezer gaat via <code>JsonFormLoader::isReadonly()</code>. Een alleen-lezen veld wordt getoond maar nooit opgeslagen: wat de browser ervoor post, slaat de server over (bij een nieuw record geldt wel een <code>defaultValue</code>). Een alleen-lezen keuzelijst heeft geen wis-kruisje en geen verwijderknopjes.</td></tr>
            <tr><td><code>maxLength</code> / <code>height</code></td><td>Max. aantal tekens / hoogte (memo-velden).</td></tr>
            <tr><td><code>numericPrecision</code></td><td>Numeriek veld: aantal cijfers (<code>"10"</code> of <code>"10,2"</code>). Bepaalt de invoerlengte en -breedte (precisie + teken, + 1 bij decimalen; zonder precisie 8 tekens, maximaal 20).</td></tr>
            <tr><td><code>useContentBlocks</code></td><td>Gebruik de blockedit content-block-editor i.p.v. een gewone richttext (zie <a href="documentation.php?topic=iis_config">…</a> / blockedit).</td></tr>
            <tr><td><code>source</code> / <code>sql</code> / <code>database</code> / <code>filterByField</code></td><td>Opties-bron voor <code>combobox</code>/<code>dropdown</code>/<code>checklist</code>: een data-source, een SQL-query, en optioneel afhankelijk van een ander veld.</td></tr>
            <tr><td><code>sourceTable</code></td><td>De tabel waaruit een <code>combobox</code>/<code>userlist</code> kiest. Is er een formulier met die <code>table</code> dat toevoegen toestaat (<code>allowAdd</code>, standaard aan) en heeft de gebruiker er rechten op, dan staat er een + achter de keuzelijst: die opent dat formulier voor een nieuw record en zet het daarna in het veld. Het formulier wordt op naam gevonden (<code>JsonFormLoader::getTableToFormMap()</code>, <code>CmaRepository::getAddFormForSourceTable()</code>), dus ook zonder <code>sourceFormId</code>; zijn er meer formulieren voor dezelfde tabel, dan gaat een formulier met <code>sourceFormId</code> voor, daarna het eerste (platform, dan site, op bestandsnaam).</td></tr>
            <tr><td><code>options</code></td><td>Inline keuze-opties (i.p.v. een query).</td></tr>
            <tr><td><code>format</code></td><td>Weergave-formaat: <code>date</code>, <code>datetime</code>, <code>currency</code>, <code>percentage</code>.</td></tr>
            <tr><td><code>validation</code></td><td>Array van extra validatieregels. <code>ip-address-list</code>: ;-gescheiden IP-adressen of CIDR-bereiken (komma's worden ;), zoals <code>userIPAddresses</code> / <code>groupIPAddresses</code> waarop <code>login.php</code> de toegang beperkt.</td></tr>
            <tr><td><code>dependencies</code> / <code>hiddenWhen</code></td><td>Toon/verberg dit veld afhankelijk van de waarde van een ander veld. <code>hiddenWhen</code> is een expressie (<code>FormExpressionEvaluator</code>) met <code>app.&lt;sleutel&gt;</code> (<code>Application</code>) en <code>setting.&lt;sleutel&gt;</code> (een systeeminstelling, <code>Settings::get</code>), bijvoorbeeld <code>setting.sso_force == true</code>.</td></tr>
            <tr><td><code>image</code> / <code>file</code></td><td>Upload-configuratie (max afmetingen, pad) voor <code>image</code>/<code>file</code>-types.</td></tr>
            <tr><td><code>renderer</code></td><td>Naam van een custom renderer (voor <code>type: custom</code>).</td></tr>
        </tbody>
    </table>

    <h3>Field-types</h3>
    <p>De toegestane <code>type</code>-waarden (enum in <code>form-definition.schema.json</code>):</p>
    <p>
        <code>textbox</code>, <code>memo</code>, <code>checkbox</code>, <code>combobox</code>, <code>dropdown</code>,
        <code>date</code>, <code>time</code>, <code>datetime</code>, <code>email</code>, <code>password</code>,
        <code>url</code>, <code>file</code>, <code>image</code>, <code>checklist</code>, <code>checklisttree</code>,
        <code>checklistinline</code>, <code>sortlist</code>, <code>radiogroup</code>, <code>userlist</code>,
        <code>directory</code>, <code>xmlstore</code>, <code>label</code>, <code>groupseparator</code>,
        <code>readonly</code>, <code>custom</code>.
    </p>
    <p class="docs-meta"><span class="cma-tool__strong">Module-instellingen</span> (Beheerstools &rarr; Front-end &rarr; Module-instellingen, formulier <code>modulesettings</code>, bestand <code>data/module_settings.json</code>, migratie 9.27.0): per module een sleutel/waarde met type (tekst, HTML, getal, datum, URL, afbeelding), omschrijving, toelichting en volgorde &mdash; de <code>tblModuleParameters</code> van de oude <code>mod_maint.asp</code>. Sitecode leest ze met <code>\Cma\Services\ModuleParameters::get('module', 'sleutel', 'standaard')</code> of <code>::all('module')</code> (hoofdletters tellen niet mee; een ontbrekend bestand geeft de standaardwaarde, nooit een fout). Een module + sleutel is uniek (het scherm weigert een tweede); staat er toch een dubbele in het bestand, dan telt de laatste, zoals de oude tabelquery. De lijst staat gesorteerd op module. Opslaan leegt de cache van <code>ModuleParameters</code> direct.</p>
    <p class="docs-meta"><span class="cma-tool__strong">Van de tabel naar het bestand (migratie 9.27.0).</span> Voorheen stonden de waarden in de tabel <code>tblCMAModuleParameters</code> (formulier <code>moduleparameters</code>, migratie 9.25.0) en bij de klassieke CMA in <code>tblModuleParameters</code>. De migratie neemt de rijen van de eerste tabel die rijen heeft eenmalig over in <code>data/module_settings.json</code> (<code>Cma\Services\ModuleSettingsMigrator</code>): een instelling die al in het bestand staat (zelfde module + sleutel) wordt nooit overschreven, een rij zonder module of sleutel wordt overgeslagen en geteld, alle dubbele namen uit de tabel gaan mee, en de MEMO-kolom <code>Waarde</code> wordt als laatste kolom gelezen zodat Access hem heel teruggeeft. <span class="cma-tool__strong">Er wordt niets verwijderd:</span> de tabellen blijven staan, een tweede run doet niets, en lukt het schrijven niet (rechten op <code>data/</code>, of een <code>module_settings.json</code> die geen geldige JSON is) dan faalt de migratie met de reden en blijft de versie ongewijzigd, zodat je het na een herstel opnieuw kunt proberen. Een nieuwe installatie maakt de tabel niet meer aan (9.25.0 doet niets meer). <span class="cma-tool__strong">Opruimen na de overstap:</span> controleer in Module-instellingen dat alle waarden er staan; daarna kan een site de oude tabel zelf weghalen (<code>DROP TABLE tblCMAModuleParameters</code> in de data-database; een klassieke <code>tblModuleParameters</code> alleen als niets anders hem nog leest). <code>library/lib_xmlsnippets.inc</code> zet bij de instelling <code>cma_show_module_settings</code> de instellingen van een module in de XML van de pagina (<code>lib_XMLModuleParams()</code>): eerst uit <code>data/module_settings.json</code> (het scherm Module-instellingen), en alleen als het bestand niets voor die module heeft uit de klassieke <code>tblModuleParameters</code>, zodat een pagina tijdens de overstap geen instellingen kwijtraakt. De lus die ze in de XML zet liep eerst over het aantal kolommen (twee) en miste daarom alle instellingen na de tweede. Het scherm Module-instellingen is alleen voor beheerders (<code>SecurityHelper::ADMIN_ONLY_FORMS</code>): de groepsrechten van een gewone gebruiker geven er nooit toegang toe. Een oude bladwijzer <code>?tool=moduleparameters</code> opent het nieuwe scherm.</p>
    <p class="docs-meta"><code>directory</code>: de waarde (hoofdletters, geen vreemde tekens, uniek) maakt het record bereikbaar als <code>/&lt;waarde&gt;/</code>. De <code>404.php</code> van de site laadt daarvoor <code>cma/notfound_lookup.inc</code> (<code>Cma\Services\NotFoundLookup</code>), dat eerst de Marketing URLs (<code>tblCMAMarketingUrl</code>) en daarna de <code>directory</code>-velden doorzoekt. Staat het eigen domein in <code>app.php</code> (<code>$GLOBALS['Application']['site_domein'] = 'voorbeeld.nl'</code>), dan blijft een Marketing URL naar <code>https://www.voorbeeld.nl/…</code> op de site waar de bezoeker is, dus ook op test en lokaal; andere domeinen en subdomeinen blijven staan. In de <code>dirTemplate</code> van het veld worden <code>[ID]</code> en <code>[veldnaam]</code> ingevuld: is het alleen een adres (<code>/opleiding/[ID]</code>), dan wordt de bezoeker doorgestuurd, anders is het de HTML van de pagina. <code>dirFilename</code> is informatief.</p>
    <p class="docs-meta"><code>cma/control-types.json</code> is iets ánders: dat is de legacy <code>pctControlType</code>-id-mapping (pctTextbox, pctMemo, …) uit de Access-tijd, niet de field-types hierboven.</p>
    <p class="docs-meta">Nu rendert <code>sortlist</code> als de <code>&lt;cma-sortlist&gt;</code> web component (drag-and-drop). De items komen record-specifiek mee in de record-data (sleutel <code>srtlst_{controlId}</code>, gesorteerd op <code>SortOrder</code>); de gekozen volgorde reist terug via het verborgen veld <code>srtlst_{controlId}_info</code> en wordt als <code>SortOrder</code>-update in de brontabel opgeslagen.</p>

    <h2>Subforms</h2>
    <p>Een subform koppelt records aan een parent-record via een foreign key. Subforms staan in de <code>subforms</code>-array van de parent-definitie:</p>
    <pre><code>"subforms": [
    {
        "title": "Modules",
        "form": "modules",
        "parentField": "opleidingID",
        "linkField": "ID",
        "order": 1
    }
]
</code></pre>
    <p>Keys: <code>form</code> (naam van de te embedden definitie) of <code>file</code>, <code>parentField</code> (FK in het kind dat naar de parent wijst), <code>linkField</code> (veld in de parent, default de <code>idField</code>), <code>title</code>/<code>titleEnglish</code> en <code>order</code>. De URL <code>form.php?form=opleidingen/&lt;ID&gt;/modules</code> rendert dan de modules-list onder het opleiding-detail.</p>

    <h3>Verversen na een wijziging</h3>
    <p>Een record uit een subform-lijst opent <span class="cma-tool__strong">met de parent-context erbij</span>: <code>parentID</code>/<code>parentField</code> in de popup-URL, en als <code>data-parent-id</code> op de <code>.form-layout</code>. Daar hangt het verversen aan. Na een save vraagt het venster waarin je bewerkt aan het bovenliggende formulier om precies dát tabblad opnieuw op te halen — <code>refreshSubformList('&lt;form-id&gt;')</code>, één <code>action=subform</code>-call, geen herlaad van het hele parent-record (dat zou de openstaande detailvelden erboven overschrijven). Het tabblad wordt op form-id gezocht, niet op positie.</p>
    <p>Eén subformulier draagt <span class="cma-tool__strong">twee namen</span>, en daar loopt het verversen op stuk als je er één van kent. Het tabblad krijgt in <code>data-id</code> het form-id dat het bovenliggende formulier gebruikt — een nummer bij een database-subformulier, de formuliernaam bij een JSON-subformulier — terwijl de subform-API en het opslaande venster allebei de <span class="cma-tool__strong">JSON-formuliernaam</span> terugmelden. Daarom draagt het tabblad ook <code>data-json-form</code> en zoekt <code>findSubformIndex()</code> op beide. Zoekt hij alleen op <code>data-id</code>, dan vindt hij precies bij de database-subformulieren niets, valt hij stil terug en blijft de lijst na een save de oude tonen.</p>
    <p>Een toevoegvenster dat met <code>parentID</code>/<code>parentField</code> opengaat, vult dat koppelveld zelf in zodra de combo's geladen zijn. Dat is geen gemak maar noodzaak: het veld is meestal verplicht, dus zonder die invulling weigert het opslaan met "Vul alle verplichte velden in".</p>
    <p>De rij-klik in een subform-tabel loopt daarom via de eigenaar van de tabel (<code>onRowClick</code> in de <code>CmaInlineEdit</code>-config, afgehandeld door <code>openSubformRecord()</code>). De hoofdlijst laat die callback weg en gebruikt de eigen popup van <code>CmaInlineEdit</code>. Verdwijnt die callback, dan opent de rij zonder parent-context, en verversen raakt de <span class="cma-tool__strong">hoofdlijst</span> van de parent in plaats van het subformulier — zichtbaar als "ik sla op, maar de lijst blijft de oude waarde tonen".</p>

    <h2>Eén eigenaar van de hoogte onder het formulier</h2>
    <p>Het detailpaneel is verdeeld tussen het formulier en de <code>.subform-section</code> eronder, met een <code>&lt;cma-fold&gt;</code>-sleepbalk ertussen. Precies één partij bepaalt de verdeling: <span class="cma-page__strong">de balk meet de subform-sectie op</span>. Vandaar het <code>reverse</code>-attribuut in <code>FormTemplate</code> — de sectie staat ónder de balk, dus slepen werkt de andere kant op:</p>
    <pre><code>&lt;cma-fold class="fold-horizontal" orientation="horizontal" target=".subform-section"
          reverse min-size="100" max-size="800" default-size="250"
          storage-key="form_foldH"&gt;&lt;/cma-fold&gt;</code></pre>
    <p>Het formulier erboven krijgt wat overblijft, via flex. Er wordt niets aan uitgerekend — niet aan het aantal velden, niet aan of er gegevens zijn. De maat wordt op precies één plek bewaard, onder de <code>storage-key</code> hierboven.</p>
    <div class="docs-callout docs-callout--warn">
        <span class="cma-tool__strong">Geef die ruimte nooit een tweede eigenaar.</span> Dit is geen opmaakvoorkeur: heeft <code>.subform-section</code> tegelijk een eigen hoogte, een <code>flex</code>-opdracht om te groeien én een <code>min-height</code>, terwijl <code>.detail-content</code> óók meegroeit en de sleepbalk daar een inline hoogte op zet, dan krijgt de sectie niet de hoogte die haar paneel wel heeft. Records vallen dan buiten het zichtbare deel en zijn niet te bereiken. Voeg daarom geen <code>height</code>, <code>flex-grow</code> of <code>min-height</code> toe aan <code>.subform-section</code> of <code>.detail-content</code>.
    </div>
    <p>Wie nog nooit gesleept heeft krijgt <code>default-size</code>, zodat de sectie altijd een maat <span class="cma-page__strong">heeft</span> en niet terugvalt op haar eigen inhoud.</p>
    <p>Die maat komt pas als de balk er is. Zolang er geen record is, staat hij verborgen: op de lijstpagina tot je in de boom een record kiest, op de toevoegpagina tot het opslaan. Op een verborgen balk zet <code>cma-fold</code> niets (zie hieronder); hij houdt zichzelf met een <code>ResizeObserver</code> in de gaten en zet de bewaarde of standaardmaat zodra hij zichtbaar wordt. Zonder die stap heeft de sectie in de boomweergave geen maat, wordt ze zo hoog als de lijst in het actieve tabblad, verandert ze bij elke tabwissel van hoogte en drukt ze het formulier erboven weg.</p>
    <p>De sectie wordt nooit zo hoog dat de balk tegen de bovenkant komt: boven de balk blijft altijd <code>min-voor</code> (standaard 50px) over voor het formulier. Dat geldt bij slepen, bij de pijl om te maximaliseren, bij een bewaarde maat van een groter scherm en als het paneel kleiner wordt. In dat laatste geval wordt de sectie alleen op het scherm kleiner gemaakt; de bewaarde maat blijft staan voor een groter scherm. <code>max-size="800"</code> alleen was niet genoeg: op een paneel lager dan 800px bleef van het formulier niets over en zag je alleen de tabs.</p>

    <h2>Een record openen: in één keer in beeld</h2>
    <p>Een bestaand record staat niet in de HTML van <code>form.php</code>: de pagina komt met <code>body.has-record data-loading</code> en haalt daarna het record op (<code>form_api.php?action=record</code>, met de combo's ernaast). Om niet eerst een leeg formulier en daarna de inhoud te tonen:</p>
    <ul>
        <li><code>#mainForm</code> is onzichtbaar (<code>visibility: hidden</code>, de opmaak blijft staan) en neemt geen invoer aan zolang <code>body.data-loading</code> staat, behalve in toevoegmodus (<code>form.css</code>). <code>applyRecordData()</code> haalt <code>data-loading</code> weg in het frame waarin de gevulde velden verschijnen, dus niet pas als de deelformulieren en checklists binnen zijn. Opslaan wacht wel op het hele laden (<code>isRecordLoading()</code> kijkt ook naar <code>_loadingRecordPromise</code>).</li>
        <li>In een zijpaneel blijft het iframe onzichtbaar tot de pagina erin klaar is én <code>data-loading</code> weg is (<code>lib_sidepanel_toonAlsKlaar()</code> in <code>library.js</code>), hoogstens <code>lib_sidepanel_wachtOpGegevens</code> ms (3000). Een pagina zonder <code>data-loading</code> verschijnt zodra hij geparsed is. De spinner <span class="cma-tool__em">Laden...</span> komt pas na een seconde.</li>
        <li>Het eerste deelformulier komt met het record mee (<code>firstSubform</code>). De overige tabbladen vraagt <code>_subformsVooraf()</code> op in hetzelfde moment als het record (<code>action=subforms&amp;indices=1,2,…</code>), en <code>loadSubformsBatch()</code> neemt dat antwoord over als het om hetzelfde record gaat. Het tabblad dat bij het openen actief is (onthouden in <code>cma_subformTab_&lt;form&gt;</code>) komt uit hetzelfde antwoord.</li>
        <li>Op test en lokaal (<code>Application</code> <code>test</code> of <code>local</code>) zet <code>form.php</code> de klasse <code>toont-laadtijd</code> op body; linksonder staat dan de laadtijd in milliseconden (<code>.cma-laadtijd</code>, <code>FormController.toonLaadtijd()</code>), gemeten in de browser: bij het eerste record of de lijst vanaf het openen van de pagina, bij een volgend record vanaf het aanklikken tot en met de deelformulieren. Een klik op het vak haalt het weg. In productie staat het er niet.</li>
        <li>In een zijpaneel of popup start <code>form.php</code> het record- en het deelformulierverzoek al vóór de scriptbundel (<code>cma_vooraf_script()</code> in <code>bootstrap.inc</code>, vóór de eerste <code>&lt;script src=</code>; <code>window.cmaVooraf</code>). Ze lopen dan terwijl de browser de bundel inleest (~40 ms). <code>loadRecord()</code> en <code>_subformsVooraf()</code> nemen ze over met <code>cmaNeemVooraf(url)</code>, eenmalig en alleen bij precies dezelfde URL (formulier, record, deelformulieren 1..n-1 uit <code>#subformTabs</code>); anders vragen ze zelf op. In het inhoudsframe van de shell (<code>frmContent</code>), bij kopiëren en bij een nieuw record start er niets.</li>
        <li>De keuzelijsten van het zoekvak komen in één verzoek (<code>action=combos</code>, <code>loadSearchCombos()</code>), niet één per keuzelijst.</li>
        <li>Een lijst haalt na de eerste 200 rijen de rest op de achtergrond op (tot <code>LIST_PREFETCH_MAX_ROWS</code>). De volgende portie wacht tot de browser niets te doen heeft (<code>requestIdleCallback</code>, hoogstens 200 ms), zodat klikken en scrollen voorgaan; na een fout 500 ms.</li>
        <li>Een record-URL in tabelweergave opent het record in een zijpaneel. De pagina eronder vraagt het record dan niet in haar eigen <code>action=init</code> op (<code>_initZonderRecord</code>): dat zou een verborgen detailpaneel vullen, met alle deelformulieren erbij.</li>
    </ul>
    <p>Wat een request zelf kost, hangt bij MS Access vooral af van het openen van de database: zie <a href="documentation.php?topic=database">Database &amp; RecordSet</a>, <span class="cma-tool__em">Persistente verbindingen</span>. Tests: <code>cma/tests/js/formulier-in-een-keer.test.js</code>, <code>cma/tests/js/vooraf-en-bundelen.test.js</code>, <code>cma/tests/VoorafScriptTest.php</code>.</p>

    <h2>Toevoegen: wat een leeg formulier toont</h2>
    <p>Een nieuw record heeft nog geen id, dus er is niets om subform-records aan te hangen. De <code>is-creating</code>-body-class houdt daarom zowel de <code>.subform-section</code> als de <code>&lt;cma-fold&gt;</code>-sleepbalk ertussen verborgen: het detailformulier is in die toestand het enige kind van het detailpaneel en vult de volle hoogte. De tabbladen verschijnen pas na het opslaan, wanneer het scherm naar <code>has-record</code> overgaat. Een show-regel voor die twee elementen hoort dus altijd de guard <code>:not(.is-creating)</code> te dragen — zonder die guard wint hij van de hide-regel, want die staat eerder in <code>form.css</code>. </p>
    <p>Een groep (<code>groupseparator</code>) die de gebruiker heeft dichtgeklapt, gaat bij het toevoegen tóch open zodra er een verplicht veld in zit dat nog leeg is — anders sta je een formulier in te vullen met eisen die je niet ziet. Dat openklappen is geen voorkeur maar een eigenschap van dit lege record, dus het wordt niet bewaard: <code>expandGroupboxesWithRequiredFields()</code> gebruikt <code>cma-groupbox.open(false)</code>, dat de stand in <code>localStorage</code> ongemoeid laat. Een verplicht veld dat een standaardwaarde meekrijgt, telt niet mee — de controle draait pas als <code>formInit()</code> klaar is en de combo's hun waarde hebben.</p>

    <p>Startwaarden komen uit de definitie: een veld met <code>"defaultValue"</code> krijgt van de renderer een <code>data-default</code>-attribuut, en <code>applyDefaultValues()</code> zet dat op de besturing zodra het lege formulier klaarstaat. Bij een schakelaar is dat de enige manier waarop hij aan opent — de server rendert een <code>&lt;lib-switch&gt;</code> nooit met <code>checked</code>. Er lopen <span class="cma-page__strong">twee</span> wegen naar een leeg formulier en ze hebben die aanroep allebei nodig: <code>newRecord()</code> (de knop Toevoegen in een al geladen formulier) en de init-tak voor <code>is-creating</code> — een server-gerenderd nieuw record, dus <code>/cma/form/&lt;form&gt;/new</code> en het zijpaneel dat die URL opent. Ontbreekt hij op één van beide, dan opent hetzelfde formulier langs de ene weg mét en langs de andere zónder zijn startwaarden. De toepassing gaat vóór <code>setParentFieldValue()</code> en <code>setFilterFieldValue()</code>, zodat een parent- of filterwaarde een startwaarde overschrijft en niet andersom. <code>cma/tests/js/nieuwrecord-startwaarden.test.js</code> houdt beide wegen vast.</p>

    <h2>form.php entry point</h2>
    <p>Alle form-views lopen door <code>cma/form.php</code>. Belangrijke URL-parameters:</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-160">Parameter</th><th>Effect</th></tr></thead>
        <tbody>
            <tr><td><code>form=&lt;name&gt;</code></td><td>Welk form laden (verplicht).</td></tr>
            <tr><td><code>ID=&lt;n&gt;</code></td><td>Detail-view voor record <code>n</code>.</td></tr>
            <tr><td><code>New=Y</code></td><td>Nieuw-record formulier.</td></tr>
            <tr><td><code>view=list</code> / <code>view=table</code> / <code>view=tree</code></td><td>Forceer een view-type voor lists.</td></tr>
            <tr><td><code>filter=&lt;json&gt;</code></td><td>Pre-applied filter op de list.</td></tr>
        </tbody>
    </table>

    <h2>extraButtons + placeholder substitution</h2>
    <p>Een form-definitie kan extra knoppen toevoegen aan het detail-view:</p>
    <pre><code>"extraButtons": [
    {
        "label": "Bekijk online",
        "icon": "lnr-eye",
        "url": "https://www.[domein]/r/[slug]"
    }
]
</code></pre>
    <p>Placeholders worden vervangen door waardes uit het huidige record. Het platform substitueert hardgecodeerd: <code>[id]</code>, <code>[guid]</code>, <code>[guid2]</code>, <code>[domein]</code>. <span class="cma-tool__em">Alle</span> overige <code>[fieldname]</code> placeholders worden ook geresolveerd door naar het form-veld met die naam te kijken — zo werkt <code>[slug]</code> automatisch als er een veld <code>slug</code> bestaat.</p>
    <h3>Knopnummer (<code>slot</code>) en knoprechten</h3>
    <p>Elke extra knop heeft een knopnummer 1 t/m 5, zoals in de klassieke CMA (<code>extraIconURL</code> = knop 1, <code>extraIcon2URL</code>..<code>extraIcon5URL</code> = knop 2..5). Zet het met <code>"slot": N</code>; zonder <code>slot</code> geldt de positie in de lijst + 1 (bestaande definities blijven zo werken). Het nummer is ook het recht: de kolom "Knop N" in de groepsrechten is <code>tblGroupRights.secButtonN</code>. Voeg je vooraan een knop toe, geef de bestaande knoppen dan hun eigen <code>slot</code>, anders schuift hun recht door naar een andere knop. Twee knoppen op hetzelfde nummer of een nummer buiten 1..5 blokkeert het formulier (definitie-validatie). In de formuliereditor staat het nummer in de kolom <span class="cma-tool__em">Knop</span>.</p>
    <p>De toolbar toont knop N alleen als <code>SecurityHelper::checkFormButtonRights(gebruiker, formulier, N) &gt; 0</code>: beheerders zien alles; voor anderen beslist <span class="cma-tool__strong">het vinkje "Knop N"</span> (<code>secButtonN</code>) bij een van hun groepen. Een hoofdformulier gaat via zijn menu-item, een subformulier via zijn eigen formulierrechten (zonder eigen rechten: die van het hoofdformulier). Toegang tot het formulier alleen is niet genoeg. De klassieke CMA gaf <code>max(secAccessType, secButtonN ? 30 : 0)</code> terug, waardoor iedereen met toegang alle knoppen zag en het vinkje niets uitmaakte; dat is bewust verlaten. <span class="cma-tool__strong">Na een update:</span> controleer per groep de vinkjes, anders verdwijnen knoppen die gebruikers tot nu toe zagen.</p>
    <p>Omdat de zichtbare knoppen per gebruiker verschillen, draagt het gecachete formuliersjabloon een knopmasker (<code>SecurityHelper::currentUserExtraButtonMask()</code>, bit N-1 = knop N) in zijn APCu-sleutel, bestandsnaam (<code>form_json_&lt;naam&gt;_&lt;niveau&gt;_b&lt;masker&gt;.html</code>) en ETag. Het contextmenu in de lijst neemt de knoppen uit de toolbar over, dus volgt dezelfde rechten. Test: <code>cma/tests/ExtraButtonRightsTest.php</code>.</p>
    <p><code>https://[domein]</code> en <code>http://[domein]</code> worden samen vervangen door protocol + host + poort van het huidige verzoek (<code>Request::currentDomain()</code>), zodat een knop ook op een niet-standaard poort werkt, bijvoorbeeld lokaal op <code>http://localhost:52779</code>. Een kale <code>[domein]</code> zonder protocol wordt alleen de hostnaam.</p>

    <h2>JsonFormRenderer</h2>
    <p>Server-side rendering gebeurt door <code>Cma\Services\JsonFormRenderer</code>. Die produceert de HTML; het form-controller.js framework in de browser handelt validatie, AJAX-save, subform navigation, etc. af. Custom render-overrides plaats je in <code>cma/classes/Services/</code> met eigen subclassen — zelden nodig, meestal volstaat een nieuwe field-type via <code>control-types.json</code>.</p>

    <h2>Form_api.php</h2>
    <p>AJAX-endpoint <code>cma/form_api.php</code> handelt alle save/load/list/delete operaties af. Common parameters:</p>
    <ul>
        <li><code>jsonForm=&lt;name&gt;</code> of <code>form=&lt;name&gt;</code> — het form (verplicht).</li>
        <li><code>action=&lt;actie&gt;</code> — operatie (load, save, list, delete, getOptions, etc.).</li>
    </ul>
    <p>Response is altijd JSON: <code>{"success": true|false, "error": "...", ...action-specific fields}</code>. In dev mode (omgeving ≠ P) bevat de response ook <code>_debugPath</code>, <code>_exception</code>, <code>_badFields</code> velden voor debugging.</p>

    <h2>Definitie-validatie (guardrails)</h2>
    <p>Voordat <code>form.php</code> een formulier rendert (na de toegangscontrole) roept het <code>Cma\JsonFormLoader::validateDefinition($formName)</code> aan. Die geeft een lijst van problemen terug; is die niet leeg, dan wordt het formulier <span class="cma-page__strong">geblokkeerd</span> met de volledige lijst op het scherm (via <code>showFormError</code>, HTTP 500) in plaats van stilletjes half te werken. Doel: een definitie die cruciale informatie mist faalt zichtbaar, niet stil — een checklist zonder koppeltabel slaat anders niets op zonder enige melding.</p>
    <p>Gecontroleerd wordt (bewust krap, zodat een correct geconfigureerd form nooit afgaat):</p>
    <table class="doc-table">
        <thead><tr><th>Check</th><th>Probleem</th></tr></thead>
        <tbody>
            <tr><td>Structuur</td><td>Definitie leeg/onleesbaar, of géén <code>fields</code> én géén <code>table</code>.</td></tr>
            <tr><td>Veldnaam</td><td>Een veld zonder <code>name</code> (behalve presentatie-velden: label, groupseparator, tip).</td></tr>
            <tr><td>Checklist</td><td>Type <code>checklist</code> mist <code>sourceTable</code>, <code>idField</code> of <code>displayField</code> — de relatiekolommen die de save nodig heeft.</td></tr>
            <tr><td>Extra knoppen</td><td>Een <code>extraButtons</code>-knop met een <code>slot</code> buiten 1..5, of twee knoppen op hetzelfde knopnummer (ook een knop zonder <code>slot</code> wiens positie al bezet is) — die zou het recht van een andere knop krijgen.</td></tr>
            <tr><td>Image / File</td><td>Type <code>image</code>/<code>file</code> zonder pad (<code>imagePath</code>/<code>filePath</code>), of een pad dat onder de webroot niet naar een bestaande map verwijst (absolute URLs en een onbekende webroot worden overgeslagen).</td></tr>
        </tbody>
    </table>
    <p>De pure kern <code>validateDefinitionData(?array $data, string $formName)</code> draait zonder cache/filesystem en is gedekt door <code>cma/tests/JsonFormValidationTest.php</code>. Voeg bij een nieuw field-type met verplichte configuratie hier een check toe, zodat een ontbrekende sleutel zichtbaar faalt in plaats van stil te degraderen.</p>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=architecture">Architectuur</a> (waar Services in <code>Cma\</code> namespace leven), <a href="documentation.php?topic=database">Database &amp; RecordSet</a>.
    </div>
    <?php
}

function render_doc_formval(): void
{
    ?>
    <h1>Formuliervalidatie (front-end)</h1>
    <p class="docs-meta">Hoe <code>library/formval_nl.js</code> een formulier valideert, waar de foutmelding terechtkomt, en welke <code>data-</code>attributen een veld sturen.</p>

    <h2>Aanroep</h2>
    <p>Een formulier hangt de validatie aan zijn eigen submit: <code>onsubmit="return form_valid(this)"</code>. <code>form_valid()</code> initialiseert het formulier als dat nog niet gebeurd is, loopt alle velden langs, en geeft <code>true</code> terug als er niets te melden is. Bij fouten geeft hij <code>false</code> terug en verschijnt de samenvatting.</p>

    <h2>Waar de fout terechtkomt</h2>
    <p>In een vlak (<code>div.form_errors</code>) dat de validatie zelf aanmaakt en weer weghaalt: er staat niets voor klaar in de pagina, ook niet in de header. <code>form_errors_plaats()</code> zet het <span class="cma-page__strong">boven de rij van het eerste invoerveld</span>, over de volle breedte van het formulier: onder de uitleg en kopjes, boven label en veld. Het eerste invoerveld is het eerste zichtbare (in tabbladen: van het tabblad dat open staat) dat geen verborgen veld, knop of uitgeschakeld veld is. Staat het in een tabelrij, dan krijgt het vlak een eigen rij ervoor (<code>tr.form_errors__rij</code>, één cel over alle kolommen); anders komt het vóór het grootste blok rond het veld zonder andere invoervelden, of vóór het label van een los veld. Staat het veld buiten zijn formulier (<code>form="…"</code>, zoals op het inlogscherm), dan telt elk ander bedieningselement als grens, en onthoudt het formulier zijn vlak, zodat opnieuw versturen geen tweede maakt. Is alles in orde, dan gaat het vlak (met zijn rij) weg. Eén regel per melding, elke regel een knop naar zijn veld; een veld met meer meldingen (verplicht én een eigen controle, of twee van de server) krijgt een regel per melding. Het veld zelf krijgt de klasse <code>invalid</code> (alleen een rode rand, geen icoon; <code>library/library.css</code>) en <code>aria-invalid</code>. Voorbeelden met alle varianten: storybook, <span class="cma-page__em">Formuliervalidatie</span>.</p>
    <p><span class="cma-tool__strong">Een knop, geen link.</span> De regel navigeert niet — hij opent het tabblad waarin het veld staat en zet de focus erop (<code>form_field_reveal()</code>). Als <code>&lt;a href="#"&gt;</code> kondigde een schermlezer een rij links aan die nergens heen gaan (de box draagt <code>role=alert</code>, dus de hele lijst wordt voorgelezen), en elk pad dat <code>preventDefault()</code> misloopt schrijft een <code>#</code> in de URL — waar deze applicatie state in bewaart. De knop draagt <code>type="button"</code>: de samenvatting staat BINNEN het formulier en een knop zonder type verstuurt het. Opmaak via <code>.form_errors__veld</code> in <code>library/library.css</code>, die de browserstijl afpelt zodat de regel als tekst leest.</p>
    <p><span class="cma-tool__strong">Er staat geen melding naast het veld.</span> Dat was er wel — een klein vlaggetje, gepositioneerd met <code>lib_getAbsoluteOffsetLeft/Top()</code>. Die berekening klopt niet zodra het veld in een tab zit, in een container die scrollt, of in een element waarvan <code>offsetWidth</code> 0 is; het vlaggetje stond dan bij een ander veld. En het toonde er één, terwijl je wilt weten wat er in totaal nog moet.</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-230">Functie</th><th>Doet</th></tr></thead>
        <tbody>
            <tr><td><code>form_errors_render(form)</code></td><td>Maakt het vlak (boven de rij van het eerste invoerveld) of werkt het bij; geeft <code>null</code> terug en haalt het weg als er niets te melden is</td></tr>
            <tr><td><code>form_errors_clear(form)</code></td><td>Formulier is in orde: haalt het vlak weg</td></tr>
            <tr><td><code>form_errors_show(form, fouten)</code></td><td>Fouten van de server in dezelfde opsomming, voor een formulier dat met <code>fetch</code>/<code>$.ajax</code> bewaart: <code>{ veldnaam: 'melding' }</code>, of <code>{ veldnaam: ['melding 1', 'melding 2'] }</code> voor meer meldingen bij één veld (elk een regel); de melding is tekst, een sleutel die geen veld is wordt een regel zonder veld. De regel wordt <span class="cma-page__em">Naam: melding</span>, behalve als de melding al met de naam begint (de standaardtekst <span class="cma-page__em">Naam is niet ingevuld.</span>, zo ook vanaf de server). Markeert de velden en zet de focus op het eerste. <code>{}</code> haalt het vlak weer weg.</td></tr>
            <tr><td><code>form_field_melding(fld, melding)</code></td><td>Een veld meldt zelf ongeldige invoer, buiten <code>form_valid()</code> om: <code>lib-datepicker</code> (<span class="cma-page__em">Begindatum: ongeldige dag 32</span>) en <code>lib-timepicker</code> (<span class="cma-page__em">'25:00' is geen geldige tijd</span>) doen dat na het verlaten van het veld, in plaats van een ballon van de browser. De regel komt meteen in het vlak; zolang hij staat, houdt <code>form_valid()</code> het versturen tegen, zodat de vorige waarde niet stilletjes meegaat (en een verplicht veld krijgt niet ook nog <span class="cma-page__em">niet ingevuld</span>). <code>''</code> = hersteld: de regel verdwijnt. Geeft <code>false</code> als het veld niet in een formulier staat; de kiezer valt dan terug op de browsermelding.</td></tr>
            <tr><td><code>form_field_reveal(fld)</code></td><td>Activeert de tab waarin het veld zit en zet de focus erop — gebruikt door de regels in de samenvatting én door de eerste fout na een submit</td></tr>
            <tr><td><code>form_field_show_error(fld)</code></td><td>Markeert alleen het veld. Overschrijfbaar.</td></tr>
            <tr><td><code>form_valid_report(fouten, knop, form)</code></td><td>Rendert de samenvatting. Overschrijfbaar. Zonder <code>form</code> valt hij terug op een dialoog, zodat een oudere aanroeper geen melding verliest.</td></tr>
        </tbody>
    </table>
    <p><span class="cma-tool__strong">Meldingen: standaard, tenzij een eigen tekst iets toevoegt.</span> Een leeg verplicht veld krijgt de standaardtekst (<span class="cma-page__em">Naam is niet ingevuld</span>, <span class="cma-page__em">… is niet geselecteerd</span>, <span class="cma-page__em">… is niet aangevinkt</span>). Een eigen tekst (via <code>form_valid_add_error()</code>, of van de server via <code>form_errors_show()</code>) alleen als hij specifieke informatie geeft: <span class="cma-page__em">Een BIG-nummer heeft 11 cijfers</span>, <span class="cma-page__em">De einddatum ligt vóór de begindatum</span>. Een tekst als <span class="cma-page__em">Vul dit in</span> of <span class="cma-page__em">Dit hebben we nodig</span> zegt niets meer dan de standaard en hoort er dus niet.</p>
    <p>Een uitgeschakeld veld, ook in een <code>fieldset[disabled]</code> (een sectie die niet van toepassing is), gaat niet mee met het formulier en wordt dus niet gecontroleerd.</p>
    <p>Herstelt iemand een veld, dan verdwijnt zijn regel bij het verlaten van het veld, en bij een keuze (rondje, vinkje, keuzelijst, datumkiezer) meteen; met de laatste regel gaat het hele vlak weg. Verlaat iemand het veld door ergens te klikken, dan verdwijnt de regel direct na de klik: het vlak staat boven de velden, en zou het tijdens de klik krimpen, dan mist die klik de knop. Is het veld nog fout om een andere reden, dan toont zijn regel de nieuwe melding. Een nieuwe fout in een veld zonder regel maakt het veld rood en komt pas bij het versturen in de lijst. Bij versturen wordt de lijst opnieuw opgebouwd. Tijdens het invullen van een leeg formulier verschijnt er niets; de melding komt pas als je op de knop drukt.</p>
    <p>Een regel die naar een veld wijst dat zelf niet te zien is (een verborgen veld dat een upload bijhoudt) brengt het label of het blok eromheen in beeld. Een webcomponent als <code>lib-datepicker</code> hoort bij zijn formulier via <code>form</code> (of het dichtstbijzijnde <code>&lt;form&gt;</code>, <code>form_field_form()</code>).</p>

    <h2>Attributen op een veld</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-230">Attribuut</th><th>Betekenis</th></tr></thead>
        <tbody>
            <tr><td><code>data-required</code></td><td>Verplicht. <code>N</code>/<code>false</code>/<code>0</code>/<code>no</code> zetten het uit. In de CMA (<code>form.css</code>) krijgt een leeg verplicht veld links een rode streep van 3px zonder dat de maat of de tekst verschuift: de rand blijft 1px (rood) met <code>box-shadow: inset 2px 0 0</code> erbinnen; groepen, <code>lib-switch</code> en CKEditor krijgen een <code>::before</code> naast de inhoud. Geen <code>border-left: 3px</code> gebruiken voor deze markering.</td></tr>
            <tr><td><code>required</code> (HTML)</td><td>Ook verplicht. Een formulier met zulke velden krijgt <code>novalidate</code> (geen ballonnetje van de browser) en bij versturen loopt <code>form_valid()</code> vanzelf, met de opsomming; een knop met <code>formnovalidate</code> verstuurt zonder controle (zoals in de browser). Handig als de CSS de verplichte velden wil tonen (<code>:required</code>, <code>:invalid</code>). Een formulier zonder <code>required</code> valideert alleen via zijn eigen <code>onsubmit</code>.</td></tr>
            <tr><td><code>data-label</code></td><td>Naam in de foutmelding. Ontbreekt hij, dan uit de pagina: bij een keuzegroep de kop van de groep (<code>aria-labelledby</code> van de <code>role=radiogroup</code>/<code>group</code> eromheen, of de <code>legend</code>), anders <code>&lt;label for&gt;</code>, <code>aria-labelledby</code>, een label om het veld heen (zonder de tekst van het veld) of <code>aria-label</code> (zonder sterretje en dubbele punt); pas daarna de veldnaam.</td></tr>
            <tr><td><code>data-validation-type</code></td><td>Extra typecontrole op het veld: <code>number</code>, <code>email</code> (ook vanzelf bij <code>type="email"</code>; zet het adres in kleine letters bij het verlaten van het veld en bij versturen), <code>time</code>/<code>tijd</code>, <code>datum</code>, <code>adres</code>/<code>address</code>, <code>huisnummer_met_toevoeging</code>, <code>postcode</code>, <code>telefoon</code>, <code>url</code>, <code>password</code> (een nieuw wachtwoord: minstens <code>data-password-min</code>, gezet door <code>lib-password-strength</code>) …</td></tr>
            <tr><td><code>data-length</code>, <code>data-length-max</code></td><td>Minimale en maximale lengte.</td></tr>
            <tr><td><code>data-disable-checkmark</code></td><td>Geen <code>valid</code>/<code>invalid</code>-klasse op dit veld.</td></tr>
            <tr><td><code>data-error</code>, <code>data-error-short</code></td><td>Door de validatie zelf gezet; niet met de hand vullen.</td></tr>
            <tr><td><code>data-show-tooltip</code>, <code>data-errorypos</code></td><td><lib-label type="warning">Zonder werking</lib-label> Ze stuurden het vlaggetje. Ze staan nog op veel formulieren en worden genegeerd.</td></tr>
        </tbody>
    </table>
    <p>Op formulier-niveau bestaan verder <code>data-button-name</code> (de knopnaam in de melding) en <code>data-validation</code>, dat via <code>eval()</code> een eigen controle draait nadat de velden zijn nagelopen.</p>

    <h2>Datums</h2>
    <p>Een veld met <code>data-validation-type="datum"</code> laat <code>lib_datum_ontleed()</code> beslissen wat een datum is. Die functie staat in <code>library/library.js</code> en is de browser-helft van <code>App\Library\Date::normalize()</code> — <span class="cma-tool__strong">dezelfde regels aan beide kanten</span>, zodat het formulier niets doorlaat wat op de server alsnog <code>NULL</code> wordt.</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-260">Functie</th><th>Geeft terug</th></tr></thead>
        <tbody>
            <tr><td><code>lib_datum_ontleed(waarde[, minJaar, maxJaar])</code></td><td><code>{ geldig, iso, dag, maand, jaar, reden }</code> — <code>reden</code> is <code>leeg</code>, <code>formaat</code>, <code>dag</code>, <code>maand</code>, <code>jaar</code> of <code>bestaat niet</code></td></tr>
            <tr><td><code>lib_datum_normaliseer(waarde)</code></td><td><code>jjjj-mm-dd</code>, of <code>''</code></td></tr>
            <tr><td><code>lib_datum_nl(waarde)</code></td><td><code>dd-mm-jjjj</code>, of <code>''</code></td></tr>
        </tbody>
    </table>
    <p>Aanvaard worden <code>dd-mm-jjjj</code> en <code>dd/mm/jjjj</code> uit ingetikte invoer, en <code>jjjj-mm-dd</code> — de waarde die <code>&lt;lib-datepicker&gt;</code> verstuurt. Verwacht de server <code>dd-mm-jjjj</code>, zet dan <code>submit-format="dd-mm-yyyy"</code> op de kiezer: het formulier verstuurt de datum dan zo, <code>.value</code> blijft <code>jjjj-mm-dd</code>. Welke van de twee het is volgt uit het eerste deel: een dag is nooit vier cijfers. Een tijdsdeel wordt genegeerd, niet meegelezen.</p>
    <p>Geweigerd worden dag 32, maand 13, een dag die in die maand niet bestaat (31 februari), en een jaar buiten <code>1900</code> t/m <code>2099</code>. Het venster is ruim met opzet: een geboortedatum loopt door dezelfde helpers als een rapportfilter, dus een ondergrens in deze eeuw zou elke geboortedatum wegvagen. Een aanroeper die weet dat zijn datum niet historisch kan zijn geeft een strakker venster mee.</p>
    <p>Kort ingetikte invoer wordt eerst uitgeschreven — <code>01042026</code>, <code>0104</code>, <code>1</code> en <code>01-04-26</code> worden een volledige datum — en pas daarna beoordeeld. Het veld krijgt de datum netjes terug in de notatie waarin hij binnenkwam, zodat een datumkiezer zijn eigen <code>jjjj-mm-dd</code> terugziet. <code>date-minimum</code> en <code>date-maximum</code> worden op dezelfde genormaliseerde waarde vergeleken.</p>
    <div class="docs-callout docs-callout--warn">
        <span class="cma-tool__strong">Een datum die niet gelezen wordt, verdwijnt zonder geluid.</span> Op de server komt een onleesbare datum als de letterlijke <code>NULL</code> in de query terecht: <code>datestamp &gt;= NULL</code> matcht niets, dus een rapport toont nul regels zonder fout, en een <code>INSERT</code> schrijft een lege datum weg. Daarom staat dezelfde controle ook vóór <code>SQL::postDateStr()</code>, <code>postDateOnly()</code> en <code>postDateTime()</code>. Test een datumveld altijd mét de datumkiezer — zet je de waarde met de hand op <code>dd-mm-jjjj</code>, dan mis je precies het geval dat stukging.
    </div>

    <h2>Een eigen weergave</h2>
    <p>Wil een app de fouten ergens anders kwijt, overschrijf dan <code>form_valid_report()</code> ná het laden van <code>formval_nl.js</code>. Dat is de bedoelde ingang; de rest van de keten hoeft er niet voor open.</p>

    <div class="docs-callout docs-callout--warn">
        <span class="cma-tool__strong">De site laadt <code>formval_nl.min.js</code>, niet de bron.</span> Een wijziging zonder <code>npm run build:minify</code> (in <code>cma/</code>) verandert dus niets aan wat de browser krijgt — en dat is niet te zien in een diff. <code>cma/tests/FormErrorSummaryTest.php</code> controleert daarom of de bundels niet ouder zijn dan hun bron en of het vlaggetje er ook uit is. Let bij het testen op call-sites die de cachebuster hardcoderen (<code>?version=2</code>); die verversen niet mee.
    </div>
    <div class="docs-callout docs-callout--warn">
        <span class="cma-tool__strong">Er zijn losse copieën van deze logica.</span> Naast <code>library/formval_nl.js</code> dragen de inventarisatie-subapp en de karaat-front-end een eigen ingebakken versie van <code>form_valid_field</code>/<code>form_field_show_error</code> in hun eigen script-bundel. Een wijziging hier verandert die niet.
    </div>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=json_forms">JSON-gedreven formulieren</a> (server-side formulierdefinities), <a href="documentation.php?topic=testing">Tests &amp; coverage strategie</a>.
    </div>
    <?php
}

function render_doc_web_components(): void
{
    ?>
    <h1>Web components ontwikkelen</h1>
    <p class="docs-meta">Hoe je een <code>lib-*</code> of <code>cma-*</code> component schrijft, en wat de prefix-conventies betekenen.</p>

    <h2>Elke lijst is een lib-table</h2>
    <p>Elke <code>&lt;table class="listtable ..."&gt;</code> in de CMA staat in een <code>&lt;lib-table&gt;</code> (formulierlijsten, subformulieren, dashboard, de tools, de logreader en de tabel in de query-preview van de rapportontwerper, <code>#dataTableContainer</code>). Daarmee zijn filteren, sorteren, exporteren, de vaste kop en de bewaarde stand overal gelijk. <code>ListTableAlleenInLibTableTest</code> controleert dat een nieuwe lijst niet zonder <code>&lt;lib-table&gt;</code> wordt toegevoegd. Eén bewuste uitzondering: de gegroepeerde variant van <code>reportdetails.php</code> (rijen met geneste tabellen). <code>Table::fromRecordset()</code> levert de wikkel zelf mee.</p>
    <p><code>Table::fromRecordset()</code> (het resultaat van <span class="cma-tool__em">SQL uitvoeren</span>) bepaalt per kolom uit de inhoud het <code>data-type</code> van de kop: <code>date</code>, <code>time</code>, <code>datetime</code> of <code>number</code> (een getal met een voorloopnul blijft tekst). Een waarde met het jaar 1899 (zo bewaart Access een tijd zonder datum) toont alleen de tijd, een datum om middernacht alleen de datum.</p>

    <h2>lib-table: filter en sortering onthouden</h2>
    <p>Een <code>&lt;lib-table&gt;</code> bewaart de actieve kolomfilters en de gekozen sortering in <code>localStorage</code> en zet ze bij de volgende opbouw terug. De sleutel is <code>cma_tableFilter_&lt;data-json-form of data-name&gt;</code>; heeft de tabel geen van beide (de meeste front-end-lijsten), dan <code>cma_tableFilter_&lt;pad&gt;::&lt;kolomkoppen&gt;</code>. Binnen de opgeslagen staat heet een kolom naar zijn <code>data-field</code>, of anders naar de tekst van de kolomkop. Zoeken in een filtermenu is tijdelijk en wordt niet bewaard.</p>
    <p><span class="cma-tool__strong">Eén kolommenu.</span> De opmaak staat op de klasse <code>lib-kolommenu</code> in <code>lib-table.css</code> en geldt ook voor een menu dat een eigen blad los in <code>body</code> zet; een site past hem aan met <code>body .dropdown-filter-content:where(.lib-kolommenu) …</code>. Het menu onder een kolomkop (sorteren, het oog, het filter: vinkjes met <span class="cma-page__em">Alles</span> en zoeken, een tekstfilter bij meer dan <code>TABLE_FILTER_MAX_CHECKBOXES</code> waarden, van/tot voor datum, tijd en getal, Ja/Nee) komt uit één functie: <code>LibTable.kolomMenu(opties)</code> in <code>lib-table.js</code>, met <code>LibTable.plaatsKolomMenu(menu, kop)</code> voor de plek onder (of boven) de kop. Een site met een eigen blad gebruikt dezelfde functie (het rooster van mijnRINO), zodat er geen nabouwsel naast staat. De functie maakt het menu en meldt een filterstand (<code>{weg}</code>, <code>{tekst}</code>, <code>{janee}</code> of <code>{van, tot}</code>); wat die stand met de rijen doet, beslist de aanroeper: <code>&lt;lib-table&gt;</code> leest de cellen in de DOM, een blad zijn eigen gegevens. De opties en de stand staan bij de functie beschreven. Test: <code>cma/tests/js/kolommenu.test.js</code>.</p>
    <p><span class="cma-tool__strong">Kolommen verbergen.</span> Elke kolom met een naam kan verborgen worden (het oog in het kolommenu, of <span class="cma-page__em">Kolommen kiezen</span>), ook de kolom met het exportmenu: dat menu schuift dan naar de eerste zichtbare kolom, en terug zodra de kolom weer zichtbaar is (<code>_placeExportMenu()</code>). De laatste zichtbare kolom blijft altijd staan. De keuze staat per lijst in <code>localStorage</code> (<code>cma_tableCols_…</code>).</p>
    <p><span class="cma-tool__strong">Kaarten op een telefoon.</span> Smaller dan 768px én met een aanraakscherm (<code>(max-width: 767.98px) and (pointer: coarse)</code>, dezelfde voorwaarde als het telefoonblok van een site) wordt elke regel een kaart: de klasse <code>lt-kaarten</code> op <code>&lt;lib-table&gt;</code>, elk veld met zijn kolomnaam in <code>data-kop</code>. Op de kaart staan de eerste ingevulde velden in de volgorde van de kolommen (<code>kaart-velden</code>, standaard 3; het eerste is de kop), lege velden niet; de andere onder het pijltje rechtsboven (<code>.lt-kaart-meer</code>, dat de regel niet opent). Erboven staan de kolomkoppen als een rij knoppen die opzij schuift, met het gewone kolommenu, en de regel <span class="cma-page__em">De eerste 3 ingevulde velden staan op de kaart.</span> met de knop <span class="cma-page__em">Kolommen kiezen</span>: volgorde en zichtbaarheid bepalen wat er vooraan staat, en een verborgen kolom staat nergens op de kaart. In het menu achter de drie puntjes staan na de export een scheidingslijn (<code>li.separator</code>), <span class="cma-page__em">Kolommen kiezen</span> en, alleen op een telefoon, <span class="cma-page__em">Kaartweergave</span> (<code>li.lt-kaart-keuze</code>, met een vinkje): uitzetten geeft de gewone tabel, onthouden per tabel in localStorage (<code>cma_tableKaarten_…</code>, alleen <code>0</code> als hij uit staat). Voor een site gaan de kaarten uit met <code>geen-kaarten</code>. Test: <code>cma/tests/js/lib-table-kaarten.test.js</code>.</p>

    <h2>De CMA op een telefoon</h2>
    <p>Tot 768px breed schuift het menu in als een lade (<code>#menuToggle</code>, <code>.cma-sidebar.open</code>), met het logo meeschalend naast het kruisje. Uitgangspunt: niets is breder dan het scherm. <code>.cma-main</code> heeft daarvoor <code>min-width: 0</code> (een flexvak groeit anders mee met zijn breedste inhoud, en dan schuift de hele CMA opzij); een brede tabel schuift opzij in zijn eigen vak, een lijst (<code>lib-table</code>) wordt op een aanraakscherm een stapel kaarten. In de kop breekt de titel af met een beletselteken, staat het omgevingslabel in de regel en is de gebruiker een icoon. Tot 600px staat in het formulier van een record (<code>#maintable</code>) het label boven het veld en is elk veld zo breed als het venster, ook een teksteditor; een toelichting naast een veld loopt door op de volgende regel. Op een aanraakscherm zijn invoervelden 16px: kleiner, en Safari op een iPhone zoomt in zodra je een veld aantikt. De documentatie zet de inhoudsopgave boven de tekst. De regels staan in de mediablokken van <code>main.css</code>, <code>form.css</code> en <code>tools.css</code>. Test (in een site): <code>.tests/e2e/cma-telefoon.spec.js</code>.</p>

    <h2>Een site bijkleuren zonder het platform aan te raken</h2>
    <p>Zet je overschrijfregels in <code>assets/css/cma-overrides.css</code> op de site-root. Bestaat dat bestand, dan plakt <code>cma_css_bundle()</code> het als <span class="cma-tool__strong">laatste</span> aan de CMA-bundel: het wint dus van alle platformregels, zit in dezelfde request en krijgt dezelfde cache-busting. De Installer raakt het nooit aan, dus een <code>composer update</code> overschrijft je huisstijl niet.</p>
    <p>Houd het bij kleuren en maatvoering. Gedrag hoort in het platform: een site die functionaliteit overschrijft loopt stil uit de pas en dat merk je pas bij de volgende update.</p>
    <p>Drie dingen zijn niet met een gewone regel te overschrijven en hebben daarom een variabele:</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-280">Variabele</th><th>Waarvoor</th></tr></thead>
        <tbody>
            <tr><td><code>--table-kebab-color</code></td><td>De drie puntjes van het exportmenu in een kolomkop. Ze zijn getekend met <code>radial-gradient</code>, dus een <code>color</code>-regel doet niets. Standaard <code>#2196F3</code>.</td></tr>
            <tr><td><code>--table-kebab-hover-color</code></td><td>Diezelfde puntjes bij hover. Standaard <code>#e84f18</code>.</td></tr>
            <tr><td><code>--login-bg</code></td><td>De achtergrond van het inlogscherm, een kleur of een verloop. Logo en kopkleur van het inlogscherm en het menu komen uit <code>data/cma_branding.json</code>, de kleuren van het menu uit de variabelen <code>--sidebar-*</code> in <code>main.css</code>.</td></tr>
        </tbody>
    </table>
    <p>Let bij de kopregel van een lijst op het verloop: <code>lib-table table thead</code> heeft een <code>linear-gradient</code>, en die schildert over elke <code>background-color</code> heen. Wil je een egale kleur, zet er dan ook <code>background-image: none</code> bij.</p>

    <h2>Drie banen — welk blad hoort bij welk publiek</h2>
    <p>Een site met een eigen front-end deelt de webcomponenten met de CMA. Een aanpassing landt daarom in beide, tenzij je hem in het juiste blad zet:</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-300">Blad</th><th class="docs-kol-110">Bereik</th><th>Wanneer</th></tr></thead>
        <tbody>
            <tr><td><code>library/webcomponents/lib-table.css</code> (platform)</td><td>iedereen</td><td>Alleen wanneer élke consument de wijziging hoort te krijgen. Het is de standaardopmaak van het component, niet de huisstijl van één site.</td></tr>
            <tr><td><code>assets/css/cma-overrides.css</code></td><td>alleen CMA</td><td><code>cma_css_bundle()</code> plakt hem als laatste aan de CMA-bundel. Zet hier wat de CMA anders moet doen.</td></tr>
            <tr><td>Het eigen stylesheet van de front-end</td><td>alleen front-end</td><td>Zet hier wat alleen de front-end anders moet doen. Laadt dat blad ná <code>lib-table.css</code>, dan wint een gewone regel met dezelfde selector vanzelf — <code>!important</code> is niet nodig.</td></tr>
        </tbody>
    </table>
    <p><span class="cma-page__strong">Link <code>cma-overrides.css</code> nooit in de head van de front-end.</span> Dat is de klassieke manier waarop de twee banen weer aan elkaar geknoopt raken: vanaf dat moment krijgt de front-end elke CMA-regel erbij, en is een front-end-aanpassing alleen nog te maken door het platformblad te wijzigen — waarna de CMA meebeweegt. Heeft de front-end dezelfde huisstijlregels nodig, geef hem dan een eigen kopie in zijn eigen blad. Die overlap is de prijs van gescheiden banen, en precies wat je wilt: een aanpassing aan de één raakt de ander niet.</p>

    <h2>Prefix-conventies</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-140">Prefix</th><th>Locatie</th><th>Bedoeld voor</th></tr></thead>
        <tbody>
            <tr><td><code>lib-*</code></td><td><code>library/webcomponents/</code></td><td>Reusable building blocks zonder CMA-specifieke afhankelijkheden. Voorbeelden: lib-dialog, lib-combo, lib-datepicker, lib-sheet, lib-pagination, lib-splitter. Ook bruikbaar in front-end pages van consumer-sites.</td></tr>
            <tr><td><code>cma-*</code></td><td><code>cma/webcomponents/</code></td><td>CMA-specifieke componenten die afhankelijk zijn van CMA-context (tools, forms, layout). Voorbeelden: cma-tree, cma-toolbar, cma-tabs, cma-fold, cma-groupbox, cma-launcher.</td></tr>
        </tbody>
    </table>

    <h2>Meldingen — drie kanalen, één keuze</h2>
    <p>Drie componenten tonen een melding. Ze zijn geen alternatieven voor elkaar: ze verschillen in hoeveel aandacht ze van de gebruiker eisen.</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-190">Kanaal</th><th class="docs-kol-230">Aanroep</th><th>Wanneer</th></tr></thead>
        <tbody>
            <tr><td><code>lib-toaster</code></td><td><code>libToast.success('Opgeslagen')</code></td><td>Bevestiging van iets dat de gebruiker zelf net deed. Zweeft in een hoek en verdwijnt na 4000&nbsp;ms; <code>duration&nbsp;0</code> laat hem staan. Met <code>{id: '…'}</code> vervangt een melding de vorige met dezelfde id: één melding voor een voorval dat vaker gemeld wordt, en een vervolg vervangt de eerste. Met een link: <code>libToast.success('Opgeslagen. &lt;a href="…"&gt;Naar de lijst&lt;/a&gt;', {html: true, duration: 8000})</code> (script, <code>on…</code>-attributen en <code>javascript:</code>-links gaan eruit); zo'n melding hoeft geen dialoog te zijn.</td></tr>
            <tr><td><code>lib-message</code></td><td><code>libMessage.error(tekst, {container})</code></td><td>Een toestand die blijft gelden zolang de pagina open staat — geen toegang, formulier onvolledig, lege lijst. Staat in de pagina zelf, op de plek waar het over gaat.</td></tr>
            <tr><td><code>lib-dialog</code></td><td><code>libAlert()</code>, <code>libConfirm()</code>, <code>libPrompt()</code>, <code>libChoice()</code></td><td>Wanneer je een antwoord nodig hebt vóór je verder kunt. Blokkeert en levert een Promise. Meer dan twee antwoorden: <code>libChoice(vraag, {buttons: [{label, value, primary, cancel}, …]})</code> geeft de <code>value</code> van de gekozen knop (<code>null</code> bij sluiten). Breedte: <code>{width: 560}</code> bij elk van de vier.</td></tr>
        </tbody>
    </table>
    <p><span class="cma-page__strong">Knoppen in een vraag: de knop zegt wat er gebeurt.</span> Geen <span class="cma-page__em">Ja</span>/<span class="cma-page__em">Nee</span> of <span class="cma-page__em">OK</span>: <code>libConfirm(vraag, {confirmText: 'Verwijderen', cancelText: 'Annuleren', type: 'danger'})</code>, <code>data-confirm-ok="Indienen"</code>, en in <code>libChoice</code> een label per actie. De knop die niets doet heet <span class="cma-page__em">Annuleren</span> en staat links, grijs (<code>.btn-cancel</code>); de actieknoppen staan rechts in hun volgorde, in de kleur van de hoofdknop (<code>.btn-primary</code>; op een site met een eigen palet die kleur, bv. groen). Zonder <code>confirmText</code> staat er <span class="cma-page__em">Doorgaan</span> als terugval. <code>libAlert</code> (geen keuze) houdt <span class="cma-page__em">OK</span>. De indeling (<code>lib-dialog &gt; [slot="footer"]</code> als flexrij, <code>.btn-cancel</code> met <code>order:-1</code> en <code>margin-right:auto</code>) staat in <code>library/library.css</code> en geldt ook voor een eigen <code>&lt;div slot="footer"&gt;</code>. Buiten een vraag is het net zo: een knop <span class="cma-page__em">Annuleren</span> in een venster, een scherm of een rij knoppen is altijd <code>.btn-cancel</code> en staat als eerste in de HTML (<code>.btn-cancel</code> heeft overal <code>order:-1</code>, dus ook in een eigen flexrij links). Alleen de knop <span class="cma-page__em">Annuleren</span> in de werkbalk van een formulier blijft bij de andere werkbalkknoppen.</p>
    <p><span class="cma-page__strong">Bevestigen zonder eigen script: <code>data-confirm</code>.</span> Op een link, knop of formulier: <code>&lt;a href="…" data-confirm="Deze afspraak verwijderen?"&gt;</code>. <code>library.js</code> vraagt het met een <code>libConfirm</code> (knoppen en titel via <code>data-confirm-ok</code> — altijd meegeven, de actie —, <code>-cancel</code>, <code>-title</code>, <code>-type</code>) en laat de klik of het versturen pas daarna door. Een formulier valideert eerst (<code>onsubmit</code>, <code>form_valid</code>) en vraagt alleen als het verstuurd zou worden; na "ja" gaat het met dezelfde knop. Een <code>onsubmit</code> die het versturen zelf tegenhoudt (bewaren via fetch) krijgt geen vraag, en <code>form.submit()</code> uit JavaScript gaat er buiten om: roep daar zelf <code>libConfirm</code> aan. Gebruik geen <code>onclick="return confirm(…)"</code>.</p>
    <p><span class="cma-page__strong">Tooltip: <code>data-tooltip</code> en <code>title</code>.</span> <code>libTooltip</code> in <code>library.js</code> is de tooltip van CMA en front-end: voor <code>data-tooltip="tekst"</code> én voor een gewone <code>title</code> (die toont de browser dan niet meer). <code>data-tooltip-pos</code>: top, right of left (standaard onder). Hij staat in één element met <code>position:fixed</code> in body (<code>.lib-tooltip</code>), altijd bovenop, en blijft in beeld: past hij aan de gevraagde kant niet, dan de andere kant, en langs de rand geschoven; het pijltje wijst naar het element. In een iframe van dezelfde site (een popup, een zijpaneel) tekent hij zich in het hoofdvenster, zodat hij niet wegvalt aan de rand van de popup. Muis: na een korte pauze. Toetsenbord: bij focus met Tab, Esc sluit, Enter of spatie op een element met <code>role="button"</code> dat zelf niets doet. Aanraken: een tik op een element dat zelf niets doet (geen link, knop, veld, <code>onclick</code> of label) toont hem; nog een tik, ernaast tikken of scrollen sluit hem; een knop doet gewoon zijn werk. Inhoud: tekst (regels blijven regels) of eenvoudige HTML (<code>b</code>, <code>strong</code>, <code>i</code>, <code>em</code>, <code>br</code>, <code>p</code>, lijsten en <code>a</code>, die in een nieuw tabblad opent; met een link blijft hij staan zolang de muis erin is); andere tags worden tekst. Met <code>data-tooltip-tekst</code> altijd als tekst: voor wat iemand zelf typte. Een <code>title</code> is alleen weg zolang de tooltip staat, daarna staat hij er weer: code die <code>title</code> leest, blijft werken. Webcomponenten (een tag met een streepje) houden hun eigen <code>title</code>. Kleur: <code>--lib-tooltip-bg</code> en <code>--lib-tooltip-color</code>. <code>cmaTooltips</code> (<code>cma-utils.js</code>) geeft door aan <code>libTooltip</code>. De CSS-regels in <code>library/css/lib-components.css</code> zijn de terugval zonder JavaScript. Test: <code>cma/tests/js/lib-tooltip.test.js</code>.</p>
    <p><span class="cma-page__strong">Schrijf er geen omhulling omheen.</span> Is het type een variabele, gebruik dan <code>libToast.show(bericht, type, duration)</code> — dat is precies waarvoor die methode bestaat. Een eigen <code>showNotification()</code> die <code>libToast[type]</code> opzoekt en op <code>info</code> terugvalt voegt niets toe, en er stonden er vier naast elkaar die stilletjes uit elkaar liepen.</p>
    <p><code>Lib_ToonTopNotificatie(tekst, bFixed, kleur)</code> is de ingang voor geconverteerde pagina's: hij vertaalt de kleurnaam naar een type en komt uit bij <code>libToast</code>. Hij heeft één eigenaar — <code>library/library.js</code>. Op een site die <code>lib-toaster.js</code> niet laadt valt hij terug op een jQuery-banner; laadt die site het component wel, dan krijgt hij toasts. Definieer de functie nergens anders opnieuw: welke definitie wint hangt dan af van scriptvolgorde, en dat merk je pas als een melding onzichtbaar blijft.</p>

    <h2>Vensters — wie doet wat</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-220">Manier</th><th>Waarvoor</th></tr></thead>
        <tbody>
            <tr><td><code>lib-dialog</code></td><td>Het eenvoudige werk: <code>libAlert()</code>, <code>libConfirm()</code>, <code>libPrompt()</code>, en dialogen die je gewoon in de opmaak zet. Bij het openen gaat de focus naar het eerste wijzigbare veld (tekstveld, tekstvak, keuzelijst; niet uitgeschakeld, alleen-lezen of verborgen), anders naar het eerste focusbare element. De focus gaat altijd de dialoog in, ook als hij nog in een invoerveld op de pagina eronder stond: anders kwam wat je typt daar terecht. Een site die de dialoog op zijn eigen vensters wil laten lijken, stylet hem van buitenaf met <code>::part()</code>: <code>content</code> (het venster), <code>header</code> (de titelbalk), <code>title</code>, <code>body</code> en <code>footer</code>.</td></tr>
            <tr><td><code>lib_OpenWindowCentered(url, naam, b, h, titel, inhoud)</code></td><td>De uitgebreide variant: een hele pagina in een iframe, verplaatsbaar, maximaliseerbaar, stapelbaar. Geef HTML mee als zesde argument om zonder iframe te tonen.</td></tr>
            <tr><td><code>lib_OpenPanel(url, naam, b, h, titel)</code></td><td>Kiest tussen zijpaneel en venster op basis van de voorkeur van de gebruiker. <span class="cma-page__strong">Geef altijd een titel mee</span> — zonder titel valt hij terug op het venster, want het zijpaneel heeft er een nodig voor zijn kopbalk.</td></tr>
            <tr><td><code>window.open</code></td><td>Alleen waar een echt tabblad de bedoeling is: downloaden, exporteren, een externe link.</td></tr>
        </tbody>
    </table>
    <p><span class="cma-page__strong"><code>lib_OpenWindowCentered</code> geeft geen vensterobject terug.</span> Het bouwt een div in het huidige document; <code>win.document.write(html)</code> erop doet dus niets en je houdt een leeg venster over. Wil je HTML tonen, geef die dan mee als zesde argument (<code>win_content</code>).</p>
    <p><span class="cma-page__strong">Gestapelde vensters verspringen een halve titelbalk.</span> Opent een venster boven een ander venster, dan staat zijn bovenkant een halve titelbalk (de gemeten hoogte) onder de bovenkant van het venster eronder, wat de maat van beide vensters ook is; het onderste venster blijft gecentreerd. Een gestapeld venster krijgt de klasse <code>gestapeld</code> (bovenaan uitgelijnd) en zijn afstand tot de bovenkant van het scherm in <code>--lib-window-stapel</code> (<code>translate</code> in <code>library.css</code>); het groeit daarna alleen naar beneden en blijft binnen het scherm. Slepen werkt gewoon en gemaximaliseerd verspringt niets. Uit voor een hele site: <code>lib_window_stapelen = false</code>. <code>lib-dialog</code> stapelt anders (gecentreerd plus een vaste stap per niveau): <code>LibDialog.stack = true; LibDialog.stackOffset = 16; LibDialog.stackOffsetX = 0;</code> (zie de storybook).</p>
    <p><span class="cma-page__strong">Vensters passen zich aan hun inhoud aan.</span> <code>lib_OpenWindowCentered()</code> is er één keer, in <code>library.js</code>, voor de CMA en de front-end van een site. <code>lib_OpenWindowAutoGrow()</code> laat elk venster meegroeien als de inhoud er niet in past, ook als die later verandert (regels erbij, plaatjes geladen, een volgende pagina in het iframe), tot de onderkant van het scherm; daarboven scrollt de inhoud. Een iframe-pagina die ruim (meer dan 50px) korter is dan het venster, laat het één keer krimpen naar de inhoud. Een pagina met <code>data-venster="passend"</code> op de body krijgt een venster dat steeds precies om de inhoud past (minimaal 240px). Vaste elementen (een knoppenbalk onderaan, een foutkaart) tellen niet mee; staat er alleen zoiets, dan blijft de gevraagde maat. Een gemaximaliseerd venster en een venster met <code>data-vaste-maat</code> (een pagina die het venster als vlak gebruikt) houden hun maat. Een relatief adres krijgt alleen op een CMA-pagina <code>/cma/</code> ervoor; op de front-end is het relatief aan de pagina.</p>
    <p>Zet er geen eigen <code>typeof … === 'function'</code>-wacht met een <code>window.open</code>-tak omheen. <code>library.js</code> zit in de CMA-bundel, dus die tak draait nooit — en hij loopt ondertussen uit de pas met de echte aanroep. Ontbreekt het document waarin het venster gebouwd moet worden, dan valt <code>library.js</code> zelf al terug op een echt venster.</p>

    <p><span class="cma-page__strong">De vensters van de teksteditor.</span> <code>cma.js</code> (<code>CMA.editor</code>) opent ze met <code>lib_OpenWindowCentered</code>: <code>html_edit_link.php</code> (link invoegen of wijzigen), <code>html_edit_image.php</code> (afbeeldingseigenschappen) en <code>html_edit_table.php</code> (<code>?mode=insert</code>: tabel invoegen met rijen en kolommen, ook via <span class="cma-page__em">Meer</span> onder de tabelknop; <code>?mode=edit</code>: tabbladen Tabel, Rij en Cel). Ze lezen wat geselecteerd is van <code>window.top</code> (<code>activeEditor</code>, <code>selectedAnchor</code>, <code>selectedImage</code>, <code>selectedTable</code>/<code>selectedRow</code>/<code>selectedCell</code>) en geven de uitkomst terug via <code>CMA.editor.applyLink</code>, <code>applyImageProps</code> en <code>applyTable</code>: alleen die functies veranderen de tekst, met een stap voor <span class="cma-page__em">Ongedaan maken</span>. Eén uiterlijk: <code>cma_css('assets/css/editor-dialog.css')</code> en de hulpjes in <code>assets/js/editor-dialog.js</code> (<code>EdDialog</code>: een kleur met <span class="cma-page__em">Geen</span> via <code>data-ed-kleur</code>, vier marges via <code>data-ed-marges</code>, een melding in het venster via <code>EdDialog.fout()</code>). <span class="cma-page__em">Bestand kiezen of uploaden</span> in het linkvenster opent de bestandskeuze als eigen venster erboven (<code>fieldname=cma_link_file</code>); het kruisje, <span class="cma-page__em">Annuleren</span> en <span class="cma-page__em">Selecteren</span> sluiten dan alleen de bestandskeuze. De bestandskeuze gebruikt de <code>_fileSelectCallback</code> van een formulier alleen als die voor hetzelfde veld is (<code>callback.fieldName</code>). <span class="cma-page__em">Afbeelding invoegen</span> (<code>imageupload_crop.php</code>) staat in een <code>lib-dialog</code>; Annuleren stuurt <code>image-crop-cancel</code>, en Escape in een iframe in een <code>lib-dialog</code> sluit die dialoog ook.</p>
    <p><span class="cma-page__strong">De werkbalk van de teksteditor.</span> <code>CMA.editorWerkbalk(config, soort, extraPlugins)</code> in <code>cma-editor.js</code> is de ene lijst knoppen en plugins, voor de editor van het formulier (<code>cma.js</code>), <code>CMA.initCKEditor</code> en <code>cma-htmledit</code>; soort is <code>leeg</code>, <code>eenvoudig</code> (een veld met <code>limitedHtml</code>) of <code>volledig</code>. De volledige werkbalk heeft altijd <span class="cma-page__em">Tabel</span> (het raster van quicktable, met <span class="cma-page__em">Meer…</span> voor het venster) en <span class="cma-page__em">Tabel bewerken</span>; de eenvoudige alleen met de instelling <span class="cma-page__em">Tabellen in de eenvoudige werkbalk</span> (<code>editor_tables</code>, env <code>EDITOR_TABLES</code>, in <code>app.php</code> <code>cma_htmledit_tables</code>). <span class="cma-page__em">Tabel bewerken</span> is de plugin <code>ckeditor/plugins/tabelbeheer</code>: een menuknop met wat de tabelplugins van CKEditor al in het rechtermuismenu hebben (Cel, Rij, Kolom, Tabeleigenschappen, Tabel verwijderen), alleen bruikbaar met de cursor in een tabel; hij geeft die items ook duidelijker Nederlandse namen. Het icoon is een teken uit <code>library/fonts/Linearicons.ttf</code> in de skin; dat lettertype heeft maar een deel van de set, kies dus een teken dat erin zit. <span class="cma-page__em">Celeigenschappen</span> en dubbelklikken op een link, afbeelding of tabel openen de vensters van de CMA, niet die van CKEditor.</p>
    <p><span class="cma-page__strong">cma-htmledit buiten de CMA.</span> In de CMA staan CKEditor en <code>cma-editor.js</code> (<code>CMA.editorOpmaak</code> en <code>CMA.editorWerkbalk</code>, in de bundel direct na <code>cma-utils.js</code>) al in de pagina. Een pagina buiten de CMA, zoals de front-end van een site, laadt ze zelf vóór <code>cma-htmledit.js</code>: eerst <code>/cma/ckeditor/ckeditor.js</code>, dan <code>/cma/assets/js/cma-editor.js</code>. Ontbreekt <code>cma-editor.js</code>, dan geeft het component een fout die dat zegt.</p>
    <p><span class="cma-page__strong">Een gewijzigde instelling komt vanzelf in de formulieren.</span> Een opgeslagen formuliersjabloon (APCu en <code>.cache/cma/forms</code>) bevat <code>CMA.settings</code> en de editorinstellingen. Sleutel en bestand dragen daarom <code>Settings::fingerprint()</code> (de waarden van alle instellingen, zonder geheimen): na een wijziging in <code>.env</code> of <code>app.php</code> wordt het formulier opnieuw gemaakt, zonder <span class="cma-page__em">Cache legen</span>. De ETag van <code>form.php</code> is dezelfde sleutel (<code>FormTemplate::etag()</code>), dus ook de browser haalt het formulier opnieuw op na een platformupdate of een andere instelling.</p>

    <h2>lib-scale — beoordelingsschaal (bolletjes)</h2>
    <p><code>&lt;lib-scale&gt;</code> toont een schaal als bolletjes op een balk: het gekozen bolletje is een knop, de balk is tot daar gevuld en eronder staat de omschrijving van de keuze. Het vervangt de jQuery-plugin <code>radiosToSlider</code>. Elke stap is een <span class="cma-page__strong">echt keuzerondje</span> met de naam van de schaal, in de light DOM. Daardoor werkt het in elk formulier als een gewone groep rondjes: gewoon versturen, <code>FormData</code>, jQuery <code>serialize()</code>, de verplicht-controle op <code>data-required</code> en scripts die <code>radio.checked</code> zelf zetten. De stand (knop, vulling, omschrijving) is alleen CSS op <code>:checked</code>: er wordt niets gemeten, dus de schaal werkt ook in een dichtgeklapt blok, en een waarde die een script zonder event zet staat meteen goed.</p>
    <p>Vullen kan op drie manieren: <code>&lt;option value label&gt;omschrijving&lt;/option&gt;</code> als kinderen, het attribuut <code>options="1:1|2:2"</code>, of bestaande <code>&lt;input type="radio"&gt;</code> + <code>&lt;label for&gt;</code>-paren (attributen en klassen blijven staan; de <code>title</code> van een label is de omschrijving). Een server kan ook de afgewerkte opbouw (<code>.lib-scale__track</code> met <code>.lib-scale__step</code>s) leveren; het component zet dan alleen het aantal kolommen. Attributen: <code>name</code>, <code>value</code>, <code>required</code>, <code>readonly</code>, <code>disabled</code>, <code>descriptions="false"</code>; property <code>value</code>; de <code>change</code>-events zijn die van de rondjes. Kleur en maat via <code>--lib-scale-*</code>-variabelen. Voorbeelden en de volledige lijst staan in de <a href="storybook.php#lib-scale">storybook</a>; de test is <code>cma/tests/js/lib-scale.test.js</code>.</p>

    <h2>cma-launcher — de doorzoekbare BIG-menu</h2>
    <p><code>cma-launcher</code> is de doorzoekbare, gegroepeerde BIG-menu achter zowel het <span class="cma-tool__strong">tools</span>- als het <span class="cma-tool__strong">rapportages</span>-menu. Het menu vult zijn eigen host-box (<code>#tools</code> in <code>tools.php</code>, <code>#reports</code> in <code>reports.php</code>, class <code>.launcher-host</code>) en ligt over het iframe in die box. Attributen: <code>catalog-url</code>, <code>target</code>, <code>search-placeholder</code>, <code>aria-label</code>, <code>empty-text</code> en <code>search-source</code> (CSS-selector van een zoekveld buiten het menu).</p>
    <p>Het haalt de catalogus uit <code>catalog-url</code> (<code>api/tools-catalog.php</code> resp. <code>api/reports-catalog.php</code>) en laadt bij een keuze het <code>href</code> van het item in het iframe van <code>target</code> (<code>#tools-content</code> &rarr; <code>tools/&lt;tool&gt;.php</code> of <code>form.php?form=&lt;form&gt;</code>; <code>#reports-content</code> &rarr; <code>reportdetails.php?RepID=X</code>). Daarna verbergt het zich en zet het de deeplink in de adresbalk: het <code>url</code> van het item, of voor tools afgeleid via <code>resolveNav()</code>: <code>/cma/tools?tool=&lt;naam&gt;</code> of <code>/cma/tools?form=&lt;form&gt;</code>. Items met een site-root of absolute <code>href</code> (site-specifieke tools buiten <code>/cma/</code>) openen in een nieuw tabblad, tenzij het item <code>"target": "R"</code> heeft in <code>data/cma_tools.json</code> en de <code>href</code> met <code>/</code> begint: dan laadt het in het tools-venster, zoals de tools van de CMA zelf, met de deeplink <code>/cma/tools?tool=&lt;pad&gt;</code> (<code>tools.php</code> laadt een <code>?tool=</code> met <code>.php</code> zo in het venster). De host is "leeg of een menu": open menu &rarr; iframe bedekt; keuze of sluiten &rarr; iframe zichtbaar.</p>
    <p>In de CMA-schil (<code>main.php</code>) laat de link-interceptor van <code>main.js</code> een klik in de launcher met rust. De launcher laadt alleen het gekozen item in het iframe, met een laadindicator erover (<code>lib-loader</code>, 32px), en sluit het menu; de tools- of rapportpagina zelf blijft staan. Heeft het item een deeplink, dan meldt de launcher die met de gebeurtenis <code>cma-navigatie</code> (<code>detail.url</code>, bubbelt, annuleerbaar). De schil annuleert hem en zet een stap in de geschiedenis (<code>{page}</code> met het adres van die pagina), zodat Terug en Vooruit de vorige keuze weer laden. Zonder schil (de pagina los geopend) vervangt de launcher alleen het adres. Het iframe krijgt zijn nieuwe adres terwijl het even uit het document is: zo telt dat laden niet als eigen stap in de geschiedenis, en gaat Terug meteen naar de vorige keuze in plaats van eerst door het iframe terug. <code>loadPage</code> bouwt een pagina eerst buiten beeld op en verplaatst hem dan naar het inhoudsvak; een iframe krijgt zijn adres pas als de pagina op zijn plek staat (<code>data-cma-src-later</code>), anders laadt hij twee keer en voert de server de tool of het rapport twee keer uit.</p>
    <h2>Terug en Vooruit in de CMA-schil</h2>
    <p><code>loadPage</code> (<code>main.js</code>) zet bij elke pagina een stap in de geschiedenis met <code>{page}</code>, en <code>popstate</code> laadt die pagina weer. Een stap zonder <code>page</code> (de eerste pagina, of een stap die een onderdeel zelf schreef: de url-manager bij een record in een paneel, <code>cma-tabs</code> bij een tabblad) leidt de pagina af uit het adres, met dezelfde regels als de server: <code>main.php?page=…</code>, <code>/cma/dashboard</code>, <code>/cma/tools</code> en <code>/cma/preferences</code> met hun parameters, en <code>/cma/form/…</code> via <code>CMA.url</code>. Staat die pagina al op het scherm, dan blijft hij staan, want zo'n stap verschilt alleen in het open record of het tabblad. Twee pagina's zijn dezelfde als alleen de schrijfwijze verschilt (<code>tools</code> of <code>tools.php</code>, de volgorde van de parameters) of, bij een formulier, het record (<code>paginaSleutel()</code>).</p>
    <p>Elke lading krijgt een volgnummer. Een lading die door een nieuwere is ingehaald (snel twee menu-items, of Terug terwijl een pagina nog laadt) zet bij aankomst niets meer neer: geen inhoud, geen stap in de geschiedenis en geen foutmelding. Adres en inhoud blijven zo bij elkaar.</p>
    <p>De catalogus-JSON: <code>{success, groups:[{type:'folder',label,icon,children:[{type:'item',label,href,url?,icon,badge?}]}]}</code>. Het item waarvan de <code>href</code> nu in het iframe staat krijgt <code>.cma-launcher__item.is-active</code>. Light DOM; stijlen staan als <code>.cma-launcher__*</code> in <code>assets/css/main.css</code>. Attributen, methodes en toetsenbord staan in de <a href="storybook.php#cma-launcher">storybook</a>.</p>
    <p><code>/cma/tools</code> toont een smalle <code>cma-toolbar</code> met één <span class="cma-tool__strong">Alle tools</span>-knop (<code>#toolsMenuBtn</code>) die het menu opent en sluit, en daarnaast een zoekveld (<code>#toolsSearch</code>, via <code>search-source</code>): typen opent het menu en filtert tijdens het typen, Enter opent de eerste treffer, Escape wist eerst de term en sluit daarna het menu, en een keuze maakt het veld weer leeg. Het menu heeft dan geen kop (geen eigen zoekveld en geen sluitkruisje): het sluit door opnieuw op Alle tools / Alle rapporten te drukken, of met Escape. Zonder <code>search-source</code> staat de kop met het zoekveld en het kruisje in het menu zelf. Zonder <code>?tool=</code>/<code>?form=</code> opent het menu automatisch. <code>reports.php</code> werkt hetzelfde met <span class="cma-tool__strong">Alle rapporten</span> en <code>#reportsSearch</code>. De titel van de gekozen tool staat in de header (de breadcrumb), net als bij een formulier: <code>tools.php</code> leest bij het laden van de iframe de <code>.toolbar-title</code> (of de <code>&lt;title&gt;</code>) en zet die in de header en in <code>document.title</code>. In de tool zelf verbergt <code>html.cma-tool-framed</code> de toolbartitel; de ondertitel en de knoppen blijven staan. Een tool die je los opent toont zijn titel gewoon in de toolbar.</p>

    <h2>Sidepanels: verplaatsen, formaat en geheugen</h2>
    <p>Een sidepanel (<code>lib_OpenSidePanel()</code> in <code>library/library.js</code>) plakt standaard rechts vast. Je kunt hem versmallen of verbreden met de greep op de <span class="cma-tool__strong">linkerrand</span>, en met de greep in de <span class="cma-tool__strong">linker-onderhoek</span> ook de hoogte — zodra je die gebruikt terwijl het paneel zweeft. Slepen aan de <span class="cma-tool__strong">kop</span> maakt het paneel zwevend: het laat de rechterrand los en staat vanaf dan waar je hem neerzet.</p>
    <p>De stand wordt onthouden <span class="cma-tool__strong">per formulier</span>, in <code>localStorage</code> onder <code>cma_sidepanel_form:&lt;formuliernaam&gt;</code> — het deelnemersformulier mag dus breed openen terwijl een keuzelijstje smal blijft. Zonder <code>form</code>-parameter in de URL valt de sleutel terug op de naam waarmee het paneel is geopend, en anders op het pad. Bewaard wordt breedte, hoogte, positie en of hij zweeft.</p>
    <p><span class="cma-tool__strong">Dubbelklik op de kop</span> zet alles terug naar de standaard en wist de bewaarde stand. Die standaard (boven, rechts, onder, breedte) staat alleen als inline stijl op het paneel, gezet bij het openen; het stylesheet kent geen plek of breedte voor de container. De code onthoudt die waarden daarom vóór een bewaarde stand ze overschrijft en zet ze bij de dubbelklik terug — alleen de inline stijlen wissen laat een <code>position:fixed</code>-paneel zonder plek achter, buiten beeld. Dat is ook de uitweg als een paneel ooit buiten beeld belandt; los daarvan klemt de code de positie altijd zo dat er minstens 120px zichtbaar blijft.</p>
    <p>Sluiten met het kruisje of Escape (<code>lib_CloseSidePanel()</code>) vraagt het eerst aan het formulier in het paneel: <code>cmaCheckUnsavedChanges()</code> in <code>form-controller.js</code> vergelijkt elk veld met zijn oorspronkelijke waarde en vraagt bij een wijziging of het scherm verlaten mag, met onder <span class="cma-tool__strong">Toon 1 wijziging</span> het veld, de oude en de nieuwe waarde. Na opslaan, of met de oude waarde terug, sluit het paneel zonder vraag. De schil stelt dezelfde vraag bij het openen van een andere pagina (<code>loadPage</code>), met de knop <span class="cma-tool__strong">Pagina verlaten</span> in plaats van <span class="cma-tool__strong">Scherm verlaten</span>.</p>
    <p>Tijdens het slepen legt de code een onzichtbare laag over de pagina. Zonder die laag slikt de <code>iframe</code> in het paneel de muisbewegingen op en stopt het slepen zodra je cursor over de inhoud komt — een klassieke valkuil bij vensters met een iframe erin.</p>

    <h2>Bestandsstructuur</h2>
    <p>Elk component is één JavaScript-bestand met de extensie <code>.js</code>, plus een meegegenereerd <code>.min.js</code> dat door de build-stap geproduceerd wordt. Het component-bestand bevat:</p>
    <pre><code>// Guard tegen dubbele declaratie wanneer het script meerdere keren wordt geladen.
if (!customElements.get('lib-mything')) {

class LibMything extends HTMLElement {
    static get observedAttributes() {
        return ['heading', 'open', 'closable'];
    }
    constructor() {
        super();
        this.attachShadow({ mode: 'open' });
        this.shadowRoot.innerHTML = this._template();
    }
    connectedCallback() { /* … */ }
    disconnectedCallback() { /* cleanup event listeners */ }
    attributeChangedCallback(name, oldValue, newValue) { /* react */ }
    _template() {
        return `&lt;style&gt;…&lt;/style&gt;&lt;div class="root"&gt;…&lt;/div&gt;`;
    }
}

customElements.define('lib-mything', LibMything);

}</code></pre>

    <h2>Shadow DOM</h2>
    <p>Use <code>mode: 'open'</code> zodat dev-tools de shadow root kunnen inspecteren. Style-encapsulation gebeurt automatisch — selectors in het shadow-template raken alleen het component.</p>
    <p>CSS Custom Properties (<code>--lib-sheet-bg</code>, etc.) gebruiken om consumers toe te staan kleuren / sizes te theming-en. Documenteer ze bovenaan het bestand als een `Theming` blok in JSDoc.</p>
    <p>Voor styling vanuit de host-pagina: <code>::part(...)</code> hooks. Markeer interne elementen met <code>part="…"</code> attributen:</p>
    <pre><code>&lt;div class="panel" part="panel"&gt;…&lt;/div&gt;
// Host page kan dan:
// lib-sheet::part(panel) { border-radius: 0; }</code></pre>

    <h3>Gedeelde stylesheets: LibSharedStyles</h3>
    <p>Elke shadow root met een eigen <code>&lt;style&gt;</code> parseert die CSS opnieuw, per instantie. <code>library/webcomponents/lib-shared-styles.js</code> deelt de gemeenschappelijke regels via <code>adoptedStyleSheets</code>: één <code>CSSStyleSheet</code> per categorie, door alle instanties samen gebruikt. Categorieën: <code>base</code> (custom properties, box-sizing, typografie; altijd meegenomen), <code>button</code>, <code>input</code>, <code>animation</code>, <code>dropdown</code>, <code>badge</code>, <code>scrollbar</code>. In <code>connectedCallback()</code>:</p>
    <pre><code>if (typeof LibSharedStyles !== 'undefined' &amp;&amp; LibSharedStyles.isSupported()) {
    LibSharedStyles.adopt(this.shadowRoot, 'button', 'input');
}</code></pre>
    <p><code>adopt()</code> geeft <code>false</code> terug als de browser het niet kan; dan levert <code>LibSharedStyles.getInlineCSS('base', 'button')</code> dezelfde CSS als tekst voor een inline <code>&lt;style&gt;</code>. Gebruik in component-CSS de variabelen uit <code>base</code> (<code>--bg-surface</code>, <code>--border-color</code>, <code>--text-primary</code>, <code>--spacing-sm</code>, <code>--radius-md</code>, <code>--transition-base</code>, …) altijd mét terugvalwaarde, <code>var(--bg-surface, #fff)</code>, want zonder adoptie bestaan ze niet. <code>LibSharedStyles.categories</code> geeft de namen; een onbekende categorie logt een waarschuwing en wordt overgeslagen.</p>
    <h3>De eigen CSS van een component: ook één gedeeld stylesheet</h3>
    <p>Ook de CSS die alleen bij één component hoort hoeft niet per exemplaar in een <code>&lt;style&gt;</code>. <code>lib-combo</code>, <code>lib-datepicker</code> en <code>lib-timepicker</code> doen het zo (een scherm heeft er vaak tientallen); <code>lib-combo</code> is het voorbeeld: de CSS staat in een constante <code>LIB_COMBO_CSS = /* css */ `…`</code> (binnen de guard tegen dubbel laden, zodat een tweede keer laden geen fout geeft), daar maakt <code>LibCombo._sheet()</code> één <code>CSSStyleSheet</code> van, en <code>render()</code> zet dat vooraan in <code>adoptedStyleSheets</code>:</p>
    <pre><code>const sheet = LibCombo._sheet(iconStyles);   // null zonder constructable stylesheets
if (sheet) {
    const rest = this.shadowRoot.adoptedStyleSheets.filter((s, i, a) =&gt; s !== sheet &amp;&amp; a.indexOf(s) === i);
    this.shadowRoot.adoptedStyleSheets = [sheet, ...rest];
}
this.shadowRoot.innerHTML = `${sheet ? '' : `&lt;style&gt;${iconStyles}${LIB_COMBO_CSS}&lt;/style&gt;`} …`;</code></pre>
    <ul>
        <li><span class="cma-page__strong">Vooraan</span>: een <code>&lt;style&gt;</code> in de shadow root telt in de cascade vóór de <code>adoptedStyleSheets</code>. Het eigen blad vóór de gedeelde stijlen houdt de volgorde (en dus het uiterlijk) gelijk.</li>
        <li><span class="cma-page__strong">Geen dubbele</span>: <code>connectedCallback()</code> draait opnieuw als het element verplaatst wordt (bijvoorbeeld in een <code>lib-field</code>) en <code>adopt()</code> voegt dan de gedeelde bladen nog eens toe; het filter haalt de dubbele weg.</li>
        <li>Roept het component <code>LibSharedStyles.adopt()</code> pas na <code>render()</code> aan (<code>lib-datepicker</code>), zet het eigen blad daarna weer vooraan: <code>adopt()</code> zet de gedeelde bladen vóór de bestaande.</li>
        <li><span class="cma-page__strong">Per variant een blad</span>: wat per pagina kan verschillen (bij <code>lib-combo</code> de icoonstijlen) is de sleutel van het blad; wat per exemplaar verschilt hoort in attributen en klassen, niet in de CSS.</li>
        <li><span class="cma-page__strong">Geen moment zonder opmaak</span>: de CSS staat in de JS, niet in een los bestand, en de build verkleint hem door de <code>/* css */</code>-markering.</li>
        <li><code>::part()</code> vanuit de pagina werkt hetzelfde: het blad staat in dezelfde shadow root.</li>
    </ul>

    <h2>De grens van ::part — en de licht-DOM als uitweg</h2>
    <p><code>::part()</code> kent <span class="cma-page__strong">geen afdaling in de shadow tree</span>. Je kunt van buiten wel het element mét het part aanspreken, maar niet iets dáárbinnen: <code>cma-tabs::part(tab selected) .tab-title</code> selecteert niets. Elke toestand die een site wil opmaken moet dus als extra token in het part-attribuut van precies dat element staan (<code>part="title selected"</code>). Zolang alleen de buitenste <code>&lt;li&gt;</code> zijn toestand meekrijgt, is de helft van een bestaande stylesheet niet uit te drukken.</p>
    <p>Wanneer een site het uiterlijk volledig zelf bepaalt — een front-end met een eigen tabstrook, bijvoorbeeld — is de shadow root eerder een blokkade dan een voordeel. Bied dan een attribuut dat het component in de gewone pagina laat renderen. <code>cma-tabs</code> doet dat met <code>light</code>:</p>
    <pre><code>&lt;cma-tabs light tabs='["Draaiboeken","Betrokkenen"]'&gt;
    &lt;div slot="tab-0"&gt;…&lt;/div&gt;
&lt;/cma-tabs&gt;

/* gewone selectors, inclusief afdaling en toestand */
cma-tabs[light] { display: block; }
cma-tabs[light] li.selected .tab-title { font-weight: 600; }</code></pre>
    <p>De afspraak daarbij: in licht-modus brengt het component <span class="cma-page__strong">geen eigen opmaak</span> mee. Het rendert alleen de structuur (in een omhulsel <code>.cma-tabs__ui</code> vóór de panelen) en houdt de klassen bij; de site levert alle CSS, tot en met <code>display:block</code> op het element zelf. Animaties die in de gedeelde shadow-stijlen zitten vervallen — <code>cma-tabs</code> schakelt in licht-modus daarom direct in plaats van te faden, want zonder animatie komt er ook nooit een <code>animationend</code> om het oude paneel mee te verbergen.</p>

    <h2>Events</h2>
    <p>Dispatch custom events vanuit het component zodat de host code kan reageren:</p>
    <pre><code>this.dispatchEvent(new CustomEvent('sheet-open', { bubbles: true }));
this.dispatchEvent(new CustomEvent('change', { detail: { value: this.value }, bubbles: true }));
</code></pre>
    <p>Naam-conventie: korte, semantische names (<code>change</code>, <code>open</code>, <code>close</code>, <code>sheet-open</code>). Detail-object alleen wanneer waardes nuttig zijn.</p>

    <h2>Touch / pointer events</h2>
    <p>Gebruik Pointer Events (<code>pointerdown</code> / <code>pointermove</code> / <code>pointerup</code>) voor unified touch + mouse handling. Voor drag-gestures (zoals lib-sheet's drag-to-dismiss): <code>setPointerCapture</code> op het target zodat moves na de eerste frame nog steeds binnenkomen.</p>
    <p>Op het drag-target: <code>touch-action: none</code> in CSS zodat het browser-niveau scroll-gesture niet inschiet.</p>

    <h2>Minified counterpart</h2>
    <p>Iedere component heeft een <code>.min.js</code> sibling. Genereer met:</p>
    <pre><code>cd cma
npm run build:minify          # alleen minify
npm run build                 # icons + minify
</code></pre>
    <p>De build verkleint altijd en bewaart het resultaat alleen wanneer het verschilt; is het gelijk, dan blijft het bestaande bestand staan en gaat alleen zijn mtime mee met de bron. Mtimes zijn namelijk geen bruikbaar signaal om op over te slaan: een git-checkout stempelt elk bestand met de checkout-tijd in willekeurige volgorde. Geeft terser een fout, dan blijft de vorige <code>.min</code> staan, telt de fout mee in de exitcode en loopt de rest van de build gewoon door — minified output committeer je NIET als je deps niet hebt; CI of de pre-commit hook zou dat moeten regenereren.</p>
    <h3>CSS in een component wordt mee verkleind</h3>
    <p>Een component draagt zijn CSS in de JavaScript mee (een <code>&lt;style&gt;</code>-blok in de template van zijn shadow root). terser laat de tekst van een string met rust, dus daarom gaat elk JS-bestand eerst door <code>cma/tools/minify-js.js</code>: die haalt de CSS door lightningcss en geeft het resultaat dan aan terser (dezelfde opties als altijd). Build en cache-clear tool gebruiken dezelfde wrapper. De bron blijft leesbaar, met zijn commentaar; alleen de <code>.min.js</code> wordt kleiner (lib-dialog van 45 naar 29 kB).</p>
    <ul>
        <li><span class="cma-page__strong">Wat</span>: de inhoud van elk <code>&lt;style&gt;…&lt;/style&gt;</code> in een template literal of string, en een literal met <code>/* css */</code> ervoor: <code>const baseCSS = /* css */ `…`;</code> of <code>return /* css */ `…`;</code>. Zet die markering voor elke stylesheet die je in een constante of functie bewaart (voor <code>adoptedStyleSheets</code> of om later in een <code>&lt;style&gt;</code> te plakken); zonder markering blijft hij onverkleind.</li>
        <li><span class="cma-page__strong"><code>${…}</code> in de CSS</span> mag in een waarde (<code>color: ${kleur};</code>) en als heel blok regels (<code>${iconStyles}</code>, dan wordt de CSS eromheen in stukken verkleind). Eén in CSS-commentaar verdwijnt met het commentaar, als de expressie geen bijwerking heeft. Elders (in een selector, tussen declaraties) blijft het blok zoals het is, met een melding in de build.</li>
        <li><span class="cma-page__strong">Zelfcontrole</span>: de herschreven literal wordt opnieuw ingelezen en moet precies de bedoelde tekst opleveren, anders blijft hij staan. Niet-ASCII-tekens (iconen als <code>"\e93b"</code>) blijven een CSS-escape.</li>
        <li><code>cma/tests/js/minify-js.test.js</code> bewaakt de gevallen hierboven, dat elk blok in de bronnen te verkleinen is, en dat de <code>&lt;style&gt;</code>-blokken in de gebouwde <code>.min.js</code> geen commentaar of inspringing meer hebben.</li>
    </ul>
    <p><code>cma/minify.php</code> serveert de geminificeerde bundels in <span class="cma-page__strong">elke</span> omgeving (<code>$MINIFY_ACTIVE</code> staat vast op <code>true</code>). Overal hetzelfde artefact draaien betekent dat een kapotte of verouderde <code>.min</code> al tijdens ontwikkelen opvalt en niet pas in productie. De schijfcache (<code>.cache/cma/minify/</code>) staat ook overal aan: de sleutel bevat de nieuwste wijzigingstijd van elke bron en zijn <code>.min</code>, dus een gewijzigd bestand geeft een nieuwe bundel. Naast de bundel staat zijn gzip-versie (<code>&lt;sleutel&gt;.js.gz</code>): een bundel wordt één keer samengesteld en gecomprimeerd, niet bij elk verzoek (lokaal gemeten: de JS-bundel van 70 tot 580 ms naar ongeveer 10 ms, de CSS-bundel van 35 tot 50 naar 3 ms). minify.php levert alleen bestanden binnen de siteroot; een bestand dat er niet is, wordt overgeslagen en bovenaan de bundel genoemd in een opmerking (<code>/* minify.php: niet gevonden (overgeslagen): … */</code>). <code>error_log()</code> kan daar niet: minify.php draait zonder de bootstrap, en IIS maakt van uitvoer op stderr een 500 voor de hele bundel.</p>
    <p>Gevolg voor ontwikkelaars: wijzig je een <code>.js</code>/<code>.css</code>, draai dan <code>npm run build:minify</code> (of de cache-clear tool) — anders serveert minify.php de <span class="cma-page__strong">raw source</span>, want een <code>.min</code> die ouder is dan zijn source wordt bewust genegeerd.</p>

    <h3>Bouwen gebeurt vóór de release, niet bij de installatie</h3>
    <p>Terser en lightningcss staan in <code>cma/node_modules</code>, en alleen <code>npm install</code> zet ze daar — iets wat composer niet namens de beheerder kan doen. Verkleinen tijdens <code>composer install/update</code> kan daarom niet, en een stap die daar stilletjes niets doet zou erger zijn dan geen stap: die leest als "dit is geregeld".</p>
    <p>Een consumentensite kan het wél zelf: de Installer synchroniseert <code>cma/package.json</code> (terser en lightningcss, verder niets — het testgereedschap van het platform hoort niet op een productieserver) en <code>tools/build-minify.js</code> draait op Node, dus ook op Windows/IIS waar geen bash staat. Daar is <code>cd cma &amp;&amp; npm install &amp;&amp; npm run build:minify</code> precies wat de Installer eronder voorstelt.</p>
    <p>Daarom twee dingen op twee momenten:</p>
    <ul>
        <li><code>cma/tests/MinifiedAssetsTest.php</code> faalt zodra een bron in een gebouwde map geen actuele <code>.min</code> heeft. Dat is de poort vóór de tag — een verouderde <code>.min</code> die eenmaal is uitgebracht blijft op élke site staan tot de volgende release, want de site kan hem zelf niet bouwen.</li>
        <li>De Installer somt na het synchroniseren op wat er onverkleind de deur uit gaat, met bestandsgrootte, in de composer-uitvoer. Dat is meestal de <code>assets/</code> van de site zelf: die bouwt het platform niet, en daar hoort een eigen buildstap in de site-repo.</li>
    </ul>
    <p>De mappen die gebouwd worden staan in <code>JS_DIRS</code>/<code>CSS_DIRS</code> in <code>cma/tools/build-minify.js</code>. Voeg je ergens een map met eigen CSS toe, zet hem daar dan bij én in de <code>DIRS</code> van de test — anders wordt hij nooit gebouwd en merkt niemand het. Vendor-mappen (select2, jcrop) staan er bewust niet in: hun <code>.min</code> komt van de leverancier.</p>

    <h2>Storybook-integratie</h2>
    <p>Elk nieuwe component hoort een entry in <code>cma/tools/storybook.php</code>. Sectie-structuur:</p>
    <ul>
        <li>Voeg een entry toe aan de <code>navData</code> array (binnen ofwel "Library componenten" of "CMA componenten").</li>
        <li>Voeg een <code>&lt;section class="component-section" id="lib-mything"&gt;</code> toe met een <code>&lt;textarea&gt;</code> playground en een <code>&lt;div class="component-options"&gt;</code> met DL-blocks voor attributen, methodes, properties, events.</li>
    </ul>
    <p>Bekijk een bestaand component-section voor het patroon (de file is groot, ~5000 regels — copy-paste een sectie en pas aan).</p>

    <h2>Icon-conventies (Linearicons)</h2>
    <p>Alle iconen komen uit de paid Linearicons font (<a href="https://linearicons.com" target="_blank" rel="noopener">linearicons.com</a>) — 1000+ glyphs. Gebruik via class:</p>
    <pre><code>&lt;span class="lnr lnr-home"&gt;&lt;/span&gt;
&lt;span class="lnr lnr-rocket"&gt;&lt;/span&gt;
&lt;span class="lnr lnr-bubble"&gt;&lt;/span&gt;
</code></pre>
    <p>De front-end kan alle namen uit <code>library/css/linearicons.css</code> gebruiken. De CMA laadt alleen zijn eigen selectie (<code>cma/assets/css/style.css</code>,
    met een lettertype dat daaruit gebouwd is): een naam die daar niet in staat, is in de CMA een leeg vak. Kies voor de CMA dus uit de selectie, of neem het icoon
    eerst op in de icoonset. De Storybook-pagina (sectie "Linearicons") toont de complete lijst; een icoon buiten de selectie staat er gestreept, met een knop om
    het toe te voegen (in <code>cma/assets/css/style.css</code> en <code>cma/webcomponents/shared-icons.js</code>, voor de shadow DOM van de componenten);
    daarna <code>python3 cma/tools/build-icon-font.py</code> als het teken nog niet in het lettertype zit, en de versie (<code>?v=</code>) in de
    <code>@font-face</code> van <code>style.css</code> en <code>library/library.css</code> ophogen. <code>IconConsistencyTest</code> bewaakt dat elk icoon
    dat de CMA gebruikt een regel en een teken heeft, en dat beide lijsten gelijk zijn.</p>

    <h2>Menu-group iconen</h2>
    <p>Een menugroep krijgt zijn icon op naam: <code>menuGroupIcon()</code> in <code>cma/menurep.inc</code> zoekt de groepsnaam op (hoofdletterongevoelig) en valt anders terug op <code>lnr-menu</code>. Dezelfde functie levert de iconen voor de dropdowns in de header (<code>main.php</code>) en voor de menukaarten op het dashboard. Een uittreksel:</p>
    <pre><code>static $icons = [
    'dashboard'    =&gt; 'lnr-home',
    'systeem'      =&gt; 'lnr-cog',
    'beheer'       =&gt; 'lnr-database',
    'content'      =&gt; 'lnr-file-add',
    'rapportages'  =&gt; 'lnr-document',
    'tools'        =&gt; 'lnr-construction',
    'formulieren'  =&gt; 'lnr-layers',
    'opleidingen'  =&gt; 'lnr-graduation-hat',
    // …
];
</code></pre>
    <p>Voeg een regel toe wanneer je een nieuwe menugroep introduceert. Menu-items krijgen hun icon van het soort link (<code>cma/main.php</code>): een formulier <code>lnr-file-empty</code>, een rapport <code>lnr-chart-bars</code>, een tool <code>lnr-cog</code>. Een icon in de menuconfiguratie wordt niet gelezen.</p>

    <div class="seealso">
        Zie ook: <a href="storybook.php">Storybook</a> (levende voorbeelden), <a href="documentation.php?topic=architecture">Architectuur</a> (library/ vs cma/ scheiding).
    </div>
    <?php
}

function render_doc_errors(): void
{
    ?>
    <h1>Logging &amp; errors (dev)</h1>
    <p class="docs-meta">De ontwikkelaars-kant van logging — interna van libLog en CmaErrorHandler.</p>

    <h2>Twee lagen</h2>
    <p>Het platform heeft een JavaScript-laag en een PHP-laag die samen werken:</p>
    <ul>
        <li><span class="cma-tool__strong">libLog</span> (<code>library/webcomponents/lib-log.js</code>; de oude naam <code>LibLog</code> blijft als dun laagje bestaan) — onderschept <code>console.*</code> calls, batched naar de server. <span class="cma-tool__strong">Zit niet in de CMA-bundle</span> (<code>cma_js_bundle()</code>) en wordt door geen enkele pagina ingeladen; wie hem wil gebruiken moet het bestand zelf includen. Zonder die include bestaat <code>window.libLog</code> niet en valt <code>cmaLog</code> terug op <code>console.*</code>.</li>
        <li><span class="cma-tool__strong">CmaErrorHandler</span> (<code>library/assets/js/error-handler.js</code>) — vangt <code>window.onerror</code> en <code>unhandledrejection</code> (dus ook een fout in een ingebed of dynamisch toegevoegd script, een timer of een afgewezen promise), toont visueel paneel in dev-mode, post naar <code>/cma/api/js_fout.php</code>. Geeft de browser geen melding (<code>Script error.</code>, een afgewezen promise met een leeg object), dan gaan de omstandigheden mee: scripts van andere domeinen, seconden na het laden en het element van de laatste klik (nooit tekst of waarden); <span class="cma-tool__strong">Logbestanden lezen</span> toont ze bij <span class="cma-tool__strong">Omstandigheden</span>. Staat er geen script van een ander domein op de pagina, dan komt de fout vrijwel zeker uit een browserextensie. Een script van een ander domein met <code>crossorigin="anonymous"</code> geeft wel de echte melding, als dat domein CORS toestaat. Een <code>fetch</code> die de server niet bereikt (<code>Load failed</code> in Safari, <code>Failed to fetch</code> in Chrome) komt in het log als <code>Geen antwoord van de server op GET /adres</code>, met de seconden onderweg en of de browser internet had; brak het verzoek af doordat de bezoeker de pagina verliet of naar een andere app ging, dan is het geen fout en komt er niets in het log. Dat adres werkt zonder CMA-sessie (het staat in <code>$_excludedPages</code> van <code>bootstrap.inc</code>), want de fouten van de front-end komen van bezoekers; het bewaren staat in <code>Cma\Services\JsFoutLog</code> (ook achter de oude route <code>form_api.php?action=logJsError</code>, die een sessie vraagt). Code die zelf een fout vangt, meldt hem met <code>CmaErrorHandler.report()</code>: zo doen <code>onLoadJS</code> van een formulier en een knop met <code>javascript:</code> dat. Meldt ook een verzoek dat tijdens een update terugkomt (<a href="documentation.php?topic=deployment">Deployment</a>, <span class="cma-page__em">Een verzoek tijdens een update</span>).</li>
        <li><span class="cma-tool__strong">Logger</span> (<code>cma/classes/Services/Logger.php</code>) — server-side PSR-3 logger.</li>
        <li><span class="cma-tool__strong">PerformanceLogger</span> (<code>cma/classes/Services/PerformanceLogger.php</code>) — timing metrics.</li>
    </ul>
    <p>Voor de operator-kant (welke log-bron waar): zie <a href="documentation.php?topic=logs">Logs &amp; monitoring</a>. Hier focus op de code-API.</p>

    <h2>Invoerfouten zijn waarschuwingen, geen fouten</h2>
    <p><code>FormController.showError(message, options)</code> meldt een fout standaard via <code>CmaErrorHandler.reportServerError</code>: rood in het foutpaneel én als <code>[Server] FormController: …</code> in de serverlog. Een melding over de invoer van de gebruiker — een leeg verplicht veld, een veld dat de server afwijst (<code>result.validation</code>), "Selecteer eerst een record", een knop die pas na opslaan werkt — is geen fout van de applicatie. Die roepen <code>showError(message, { level: 'warning' })</code> aan: de gebruiker ziet de melding als neutrale <code>&lt;lib-message type="validation"&gt;</code> met een formulier-icoon in plaats van een rode fout, het foutpaneel krijgt hem via <code>CmaErrorHandler.reportWarning</code> als waarschuwing, de console via <code>cmaLog.warn</code>, en de serverlog niets. Inline-edit werkt hetzelfde met <code>showError(message, '', 'warning')</code> en toont een <code>libToast.validation()</code>-toast. Gebruik het waarschuwingsniveau alleen voor wat de gebruiker zelf kan oplossen; een mislukte save of netwerkfout blijft een fout.</p>

    <h2>Fouten die niet fataal zijn, maar wel gezien moeten worden</h2>
    <p><code>App\Library\ErrorHandler::report(\Throwable $e, string $context = '')</code> is het ene kanaal voor een gevangen fout waarna de bewerking doorgaat: hij logt de exceptie zoals een niet-gevangen fout (PHP error log, <code>.logs/phperrors/</code>), mailt hem als <code>ERROR_MAIL_ENABLED</code> aan staat (dezelfde fout hoogstens één keer per uur), en bewaart de melding voor dit request. Wat er met die meldingen gebeurt:</p>
    <ul>
        <li><span class="cma-tool__strong">HTML-pagina's in het CMA</span>: <code>cma/bootstrap.inc</code> toont ze bij shutdown als toast aan een ingelogde beheerder of ontwikkelaar (<code>ErrorHandler::getReported()</code> plus <code>Database::getErrors()</code>). Andere gebruikers zien niets.</li>
        <li><span class="cma-tool__strong">Form-saves en -deletes</span>: <code>FormDataProvider</code> zet ze in het antwoord onder <code>warnings</code>; <code>form-controller.js</code> toont ze als toast naast "Record opgeslagen".</li>
        <li><span class="cma-tool__strong">Dashboard</span>: de foutenkaart telt regels met <code>[SQL ERROR]</code>, <code>[ERROR]</code>, <code>[CRITICAL]</code> en <code>[REPORTED]</code> als fout, dus ze verschijnen in het aantal en in de laatste-fouten-lijst.</li>
    </ul>
    <p>Wanneer <code>report()</code> en wanneer gewoon laten gooien: gooi als de hoofdbewerking zelf mislukt is (de gebruiker moet weten dat zijn record er niet is); rapporteer als de hoofdbewerking geslaagd is en een bijzaak faalde (monitoring-regel, e-mail-archief, changelog-snapshot, keuzelijst die leeg blijft). Nooit: een lege <code>catch</code>, een <code>catch</code> met alleen commentaar, of <code>Logger::debug</code> als enige actie.</p>

    <h2>libLog runtime config</h2>
    <pre><code>window.LIBLOG_CONFIG = {
    apiEndpoint:       '/cma/api/log.php',
    sendToServer:      true,
    batchSize:         10,
    flushInterval:     5000,
    interceptConsole:  true,
    minLevelForServer: 'error',       // alleen errors gaan naar server
    debugMode:         false          // override via cma_debug_mode cookie
};</code></pre>
    <p>De config wordt gelezen <span class="cma-tool__em">vóór</span> lib-log.js draait. Zet 'm in een inline script-tag boven de lib-log.js include als je defaults wilt overrulen.</p>

    <h2>Per-niveau gedrag</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th>Niveau</th><th>Console</th><th>Error panel</th><th>Naar server</th></tr></thead>
        <tbody>
            <tr><td><code>error</code></td><td>Altijd</td><td>Altijd</td><td>Altijd</td></tr>
            <tr><td><code>warning</code></td><td>Alleen debug=AAN</td><td>Alleen debug=AAN</td><td>Als minLevel ≤ warning</td></tr>
            <tr><td><code>info</code></td><td>Alleen debug=AAN</td><td>Nee</td><td>Als minLevel ≤ info</td></tr>
            <tr><td><code>debug</code></td><td>Alleen debug=AAN</td><td>Nee</td><td>Als minLevel ≤ debug</td></tr>
        </tbody>
    </table>

    <h2>CmaErrorHandler interna</h2>
    <ul>
        <li><span class="cma-tool__strong">Rate-limit client-side</span>: 5 errors per minuut in het visuele paneel. Verdere errors worden in een queue gehouden tot het minuut-venster opnieuw begint.</li>
        <li><span class="cma-tool__strong">Rate-limit server-side</span>: 100 errors per IP per uur in <code>tblCMAJavascriptErrors</code>. <code>Cma\Services\JsFoutLog</code> negeert verdere posts.</li>
        <li><span class="cma-tool__strong">Deduplicatie</span>: identieke errors binnen 60 seconden window worden niet opnieuw gepost. Bewust om error-storms op te vangen wanneer een onbedoelde loop oneindig dezelfde error gooit.</li>
        <li><span class="cma-tool__strong">window.CmaErrorHandler.report()</span> — interface die libLog en custom code kunnen gebruiken om handmatig een error in het paneel te krijgen. Signature: <code>report(source, message, context)</code>.</li>
    </ul>

    <h2>Server-side fout-responses voor AJAX (admin/supervisor ziet de oorzaak)</h2>
    <p><code>App\Library\ErrorHandler</code> detecteert of een request JSON wil — een
    API-URL (<code>_api.php</code> of <code>/api/</code>), een
    <code>X-Requested-With: XMLHttpRequest</code>, een <code>Accept: application/json</code>,
    of een endpoint dat zélf al een JSON <code>Content-Type</code> zette vóór het faalde.
    Voor die requests stuurt het een gestructureerde JSON-fout in plaats van een
    HTML-pagina, zodat <code>fetch()</code>-clients hem kunnen parsen:</p>
    <pre><code>{ "success": false, "error": "&lt;melding&gt;", "errorType": "&lt;class&gt;",
  "debug": { "file": "…", "line": 42, "trace": "…", "diagnostics": { … } } }</code></pre>
    <p>Het <code>debug</code>-blok gaat <span class="cma-tool__strong">alleen</span> mee in
    een debug-omgeving (L/O/T) <span class="cma-tool__em">of</span> als de ingelogde
    gebruiker admin/supervisor of developer is (<code>SecurityHelper::isAdmin() ||
    isDeveloper()</code>). Een gewone gebruiker op productie krijgt enkel
    <code>"Er is een interne serverfout opgetreden."</code> — er lekt nooit een pad,
    stacktrace of klassennaam. Het hangt bewust <span class="cma-tool__em">niet</span> aan <code>CMA_DEBUG</code>
    (omgeving-gestuurd, UIT op productie): anders ziet een beheerder op productie een
    nietszeggende "HTTP 500".</p>
    <p>De JS-kant toont datzelfde <code>debug</code>-blok wanneer
    <code>window.CMA.formConfig.showDetails</code> waar is (óók admin/developer):
    de <code>cmaApiError</code>-module (<code>formatError()</code>) en de lijst-foutweergave,
    beide in <code>form-controller.js</code>. Zo zijn beide kanten het eens over wie wat ziet;
    volledige file/line/trace staan sowieso in de console en in het uitklap-paneel van
    <code>lib-message</code>.</p>

    <div class="docs-callout docs-callout--warn">
        <span class="cma-tool__strong">"Overal HTTP 500 bij elke lijst/formulier-load" — en géén detail:</span>
        deze JSON-foutafhandeling werkt alleen als de fout vált nadat <code>ErrorHandler</code>
        geregistreerd is. <code>form_api.php</code> las bovenaan — vóór zijn eigen
        <code>require_once bootstrap.inc</code> — de request-tijd via
        <code>\App\Library\Request::server()</code>. Op een site waar IIS <code>auto_prepend</code>
        van <code>_bootstrap.php</code> níet actief is, is de Composer-autoloader op dat punt nog
        niet geladen → <span class="cma-tool__strong">fatale</span> "Class App\Library\Request not found"
        vóórdat <code>ErrorHandler</code> bestaat → kale 500 zonder JSON, op élke form_api-call (dus
        elke lijst/formulier-load). De shell (<code>main.php</code>) overleeft omdat die eerst zijn
        bootstrap require't. Fix: <code>form_api.php</code> leest de request-tijd nu rechtstreeks uit
        <code>$_SERVER</code>. Onderliggende oorzaak blijft de kapotte <code>auto_prepend</code> —
        zelfde oorzaak als het <a href="documentation.php?topic=releasing">vdev-symptoom</a>; herstel
        die in <code>web.config</code> / <code>php.ini</code> voor volledige correctheid.
    </div>

    <h2>Logger PHP API</h2>
    <pre><code>use Cma\Services\Logger;

Logger::debug('Probably wrong', ['ctx' =&gt; …]);
Logger::info('Happened', ['ctx' =&gt; …]);
Logger::notice('Significant', ['ctx' =&gt; …]);
Logger::warning('Probably wrong', ['ctx' =&gt; …]);
Logger::error('Wrong', ['ctx' =&gt; …]);
Logger::critical('Very wrong', ['ctx' =&gt; …]);
Logger::alert('Pager-worthy', ['ctx' =&gt; …]);
Logger::emergency('System down', ['ctx' =&gt; …]);

// Exception-shortcut:
Logger::exception($e, 'Wrapper message', ['ctx' =&gt; …]);
</code></pre>
    <p>ERROR, CRITICAL, ALERT, EMERGENCY → óók naar <code>error_log()</code>. Andere levels alleen naar het app-log-bestand.</p>

    <h2>Sensitive-data scrubbing</h2>
    <p>De Logger redacteert automatisch keys die matchen op <code>password</code>, <code>token</code>, <code>secret</code>, <code>api_key</code>, <code>credentials</code> in context-arrays, recursief. De redactie vervangt de waarde door <code>'[REDACTED]'</code> zodat je in het log nog ziet DAT er een password-key was, maar niet de waarde.</p>
    <p>Een fout toont en logt nooit een hele sleutel, wachtwoord of token: <code>App\Library\SecretMask</code> laat alleen de eerste tekens staan
       (<code>Afv[...]</code>). Dat geldt voor de hele foutpagina (melding, broncode, call stack, Request, Server, Cookies, Session, php.ini, PHP Info, <code>.env</code>, logs),
       de JSON-fout, de foutmail, het PHP-log, de opdrachtregel en PHP Info op de pagina Serverinformatie. Gemaskeerd wordt op naam (<code>KEY</code>, <code>SECRET</code>, <code>PASS</code>,
       <code>PWD</code>, <code>TOKEN</code>, <code>AUTH</code>, <code>COOKIE</code>, <code>SLEUTEL</code> &hellip;), en daarna op waarde: een geheim uit de omgeving, POST, cookies of sessie
       wordt overal in de tekst vervangen. Een nieuwe plek die foutdetails toont, haalt zijn tekst door <code>SecretMask::text()</code>; de naampatronen staan alleen in die klasse.</p>
    <p>Voor custom keys: pas <code>Logger::$sensitivePatterns</code> aan in <code>bootstrap.inc</code> als je <code>credit_card</code>, <code>ssn</code>, etc. ook wilt blokken.</p>

    <h2>PerformanceLogger</h2>
    <pre><code>use Cma\Services\PerformanceLogger;

// Timer
PerformanceLogger::startTimer('expensive_op');
doExpensiveOp();
$ms = PerformanceLogger::endTimer('expensive_op', ['rows' =&gt; $count]);

// Convenience-shortcuts
PerformanceLogger::logQuery($sql, $ms, ['table' =&gt; 'users']);
PerformanceLogger::logApi('endpoint_name', $ms, ['arg' =&gt; …]);
PerformanceLogger::logMemory('checkpoint');
</code></pre>
    <p>Wordt door <code>PERF_LOG_ENABLED=true</code> aangezet. Alleen wat langer duurt dan <code>PERF_LOG_MIN_MS</code> (standaard 200) komt erin. Output naar <code>.logs/perf/perf_YYYY-MM-DD.log</code> als JSON-per-regel (locatie gezet in <code>PerformanceLogger.php</code> line 75).</p>

    <h2>Best practices</h2>
    <ul>
        <li>Structured logging: <span class="cma-tool__strong">altijd</span> context-array meegeven. <code>Logger::error('Save failed')</code> alleen is onbruikbaar; <code>Logger::error('Save failed', ['formId' =&gt; …, 'error' =&gt; …])</code> wel.</li>
        <li>Errors die je catch't en niet opnieuw throw't moeten gelogd worden. Geen "silent catch": moet de bewerking doorgaan, meld de fout dan met <code>ErrorHandler::report($e, 'context')</code> (hierboven).</li>
        <li>JS-side: prefereer <code>libLog.error(…)</code> boven raw <code>console.error</code> — context is rijker en de error landt in het visuele paneel.</li>
    </ul>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=logs">Logs &amp; monitoring</a> (operator-kant), <a href="documentation.php?topic=security">Beveiliging</a> (sensitive-data scrubbing context).
    </div>
    <?php
}

function render_doc_testing(): void
{
    // Live counts so the doc page never lies about scope.
    $unitTests   = glob(dirname(__DIR__) . '/tests/*Test.php') ?: [];
    $cypressSpecs = [];
    $cypressDir = dirname(__DIR__) . '/cypress/e2e';
    if (is_dir($cypressDir)) {
        $iter = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($cypressDir, \RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iter as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.cy.js')) {
                $cypressSpecs[] = $f->getPathname();
            }
        }
    }
    $platformClasses = count(glob(dirname(__DIR__, 2) . '/src/helpers/*.php') ?: []);
    $cmaClasses      = count(glob(dirname(__DIR__) . '/classes/*.php') ?: []);
    $cmaServices     = count(glob(dirname(__DIR__) . '/classes/Services/*.php') ?: []);
    $unitCount   = count($unitTests);
    $cypressCount = count($cypressSpecs);
    ?>
    <h1>Tests &amp; coverage strategie</h1>
    <p class="docs-meta">Waar het CMA-platform staat met geautomatiseerde tests, waar de gaten zitten, en welk volgende stuk werk de meeste regressie-risico afdekt per uur investering.</p>

    <h2>Huidige stand (live geteld)</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th>Test-laag</th><th>Aantal</th><th>Dekt</th></tr></thead>
        <tbody>
            <tr><td>PHP unit-tests (<code>cma/tests/*Test.php</code>)</td><td><?= $unitCount ?></td><td>Pure-logic helpers: <code>Arr</code>, <code>Date</code>, <code>Encryption</code>, <code>Html</code>, <code>Str</code>, <code>SQL</code>, <code>StringBuffer</code>, <code>FormExpressionEvaluator</code>, <code>QueryBuilder</code>, <code>SqlParser</code>, <code>ColumnMajorArray</code>, <code>EmailLog</code></td></tr>
            <tr><td>Cypress E2E-specs (<code>cma/cypress/e2e/**/*.cy.js</code>)</td><td><?= $cypressCount ?></td><td>UI-flows: forms, components, auth, navigation, tools, wizards, search, reports, integration, performance, accessibility, responsive, visual, email-log, readonly-forms</td></tr>
        </tbody>
    </table>
    <p class="docs-meta">Productie-PHP-classes ter referentie: <code>src/helpers/</code> = <?= $platformClasses ?>, <code>cma/classes/</code> = <?= $cmaClasses ?>, <code>cma/classes/Services/</code> = <?= $cmaServices ?>. De unit-tests dekken <span class="cma-tool__strong">geen</span> van de service-classes (RecordService, FormDataProvider, ListService, MigrationService) of de data-laag (<code>Database</code>, <code>RecordSet</code>). Daar zit de risico-zone.</p>

    <h2>Risico-zones (waar regressies wegglippen)</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th>Zone</th><th>Wat misgaat zonder dekking</th><th>Huidige observatie</th></tr></thead>
        <tbody>
            <tr><td><code>Database</code> + <code>RecordSet</code></td><td>PDOException paths retourneren <code>null</code>/<code>[]</code>; veranderde SQL-quoting; ODBC ↔ SQLite ↔ MySQL edge cases.</td><td>Errors worden ge-logged, maar geen test bewijst dat de catches gaat-niet-stuk-paden hetzelfde gedragen na refactor.</td></tr>
            <tr><td><code>FormDataProvider::saveJsonFormRecord</code></td><td>Add/Edit/Delete branches; custom-renderer save; veld-validatie; monitoring/changelog.</td><td>Ook server-side changelog fallback — geen test die de oud↔nieuw diff bewijst.</td></tr>
            <tr><td><code>Services\RecordService</code> + <code>ListService</code></td><td>Subform piggyback, group-rights save, custom renderer waarde-collectie.</td><td>Cypress dekt de happy-path UI; de service-laag heeft geen geïsoleerde test.</td></tr>
            <tr><td><code>MigrationService</code></td><td>Migratie-volgorde, rerunbaarheid, rollback-gedrag bij partial failure.</td><td>Geen test. Wel changelog in <code>migrations.json</code> maar dat is geen contract.</td></tr>
            <tr><td>Web components met state (cma-blockeditor, cma-tree, lib-uploader)</td><td>Attribute-change handlers, JSON.parse fallbacks, drag-and-drop volgorde, fetch-failure UX.</td><td>Storybook-aanwezigheid garandeert syntax, geen gedrag. Eén Cypress-spec voor lib-sheet, rest niet.</td></tr>
            <tr><td><code>Installer</code></td><td>File-sync van platform naar consumer-site; <code>REMOVED_PATHS</code> opschoning; protected-paths bewaring.</td><td>Throwt op copy/mkdir failure, maar geen test bewijst dat de juiste files bewaard blijven.</td></tr>
        </tbody>
    </table>

    <h2>Drie-laags aanpak</h2>
    <p>Niet alle code-laag verdient dezelfde test-stijl. De juiste keuze per laag:</p>
    <ol>
        <li><span class="cma-tool__strong">Pure-logic units</span> — al goed gedekt (12 testklassen). Vuistregel: <span class="cma-tool__em">elke nieuwe pure functie in <code>src/helpers/</code> krijgt een <code>*Test.php</code></span>. Geen DB, geen filesystem, runt in &lt; 1s totaal.</li>
        <li><span class="cma-tool__strong">Pure-data service-tests</span> — methodes die hun input als array binnen krijgen en hun output als array/string terug geven (zoals <code>FormDataProvider::buildEditChangelog</code>, <code>FormDataProvider::buildDeleteChangelog</code>, <code>QueryBuilder</code>, <code>SqlParser</code>) test je <span class="cma-tool__em">zonder</span> connectie. Geen mock-DB nodig — feed de arrays in, vergelijk de output. De changelog-opbouw is hier het duidelijkste voorbeeld van.</li>
        <li><span class="cma-tool__strong">Connection-gebonden service-tests</span> — voor methodes die wél een PDO/RecordSet aanraken (<code>RecordService::save</code>, <code>MigrationService::run</code>) is een echte ODBC-Access verbinding nodig; SQLite zou een ander dialect testen dan productie en is voor form-data niet representatief (alleen <code>cmausers.sqlite</code> draait SQLite). Twee opties: (a) een <span class="cma-tool__em">fixtures-mdb</span> aanpak — een kale <code>.mdb</code> met minimale schema-tabellen die de testrunner kopieert per test, of (b) een <span class="cma-tool__em">PDO-stub</span> waarbij de connectie een in-memory key-value mock is die alleen de queries en parameters opvangt. (b) is sneller op te zetten maar dekt geen ODBC-specifiek gedrag.</li>
        <li><span class="cma-tool__strong">Cypress E2E</span> — al sterk in UI-flows (109 specs). Toevoegen alleen voor regressie-incident-pairs die niet op service-laag te isoleren zijn (multi-form-flows, popup-close-then-reopen edge cases) of waar het écht eind-tot-eind moet draaien tegen een echte CMA-DB.</li>
    </ol>

    <h2>JavaScript-error tripwire in Cypress</h2>
    <p>Elke uncaught exception en unhandled promise rejection uit de app wordt tijdens élke spec verzameld en ná de test ge-assert (in <code>cypress/support/e2e.js</code>): een test die functioneel slaagt maar waaronder de pagina een JS-error gooide, <span class="cma-tool__strong">faalt alsnog</span> met de volledige lijst errors. Zonder die opzet zouden app-errors met <code>return false</code> ingeslikt — een pagina vol console-errors kon groen door de hele suite. De handler laat de test wél uitlopen (geen mid-test abort) zodat de afterEach álle errors in één keer rapporteert; let op: een falende afterEach slaat de rest van dat describe-blok over (standaard Mocha-gedrag). Bekende ruis (zoals <code>ResizeObserver loop</code>) staat in de <code>IGNORED_JS_ERRORS</code>-allowlist bovenin het support-bestand — voeg dáár patronen toe, nooit door de handler weer blanket-<code>false</code> te maken.</p>

    <h2>Quick-win plan (sprint-1 status)</h2>
    <p>Eén PR die het meeste regressie-risico per uur afdekt — start bij wat <span class="cma-tool__em">geen</span> DB-harness nodig heeft:</p>
    <ol>
        <li><span class="cma-tool__strong">Pure-data tests die nu direct kunnen</span> (geen connection vereist):
            <ul>
                <li><code>FormDataProviderChangelogTest</code> — 17 tests dekken <code>buildEditChangelog</code> incl. no-change paths, field-filtering, value-rendering, regression-guards. Pure-data, reflectie voor private method.</li>
                <li><code>FormDataProviderDeleteChangelogTest</code> — 14 tests voor <code>buildDeleteChangelog</code>; ook dekt boolean/array/null-rendering en de twee-koloms structuur.</li>
                <li><code>InstallerRemovedPathsTest</code> — 7 tests met tmp-dir filesystem fixtures, REMOVED_PATHS via reflectie zodat nieuwe retirements automatisch meedoen.</li>
            </ul>
        </li>
        <li><span class="cma-tool__strong">PDO-stub harness</span> in <code>cma/tests/StubConnection.php</code> + <code>StubConnectionTest.php</code> (12 tests). Extends <code>\PDO</code> met <code>newInstanceWithoutConstructor</code>-trick zodat <code>instanceof PDO</code> blijft passen ook zonder pdo_sqlite-driver in CI. Queue van vooraf-gedefinieerde results, recordt alle SQL + params zodat tests kunnen asserten "exact deze UPDATE met deze parameters". Niet representatief voor ODBC-dialect-issues, wel voor query-shape regressies. Klaar voor gebruik in RecordService / saveJsonFormRecord tests.</li>
        <li><span class="cma-tool__strong">Voor ODBC-specifiek</span> (dialect-quirks, identifier-quoting, fetch-encoding): een gedeelde <code>tests/fixtures/blank.mdb</code> die per test wordt gekopieerd naar tmp en daar weer wordt opgeruimd. Dat is een tweede sprint; eerste prioriteit zijn de pure-data tests.</li>
        <li><span class="cma-tool__strong">CI-gate in deploy-webhook</span>: <code>DEPLOY_RUN_TESTS</code> env-var draait een commando NA <code>composer update</code> en VÓÓR recycle. Non-zero exit → deploy FAILED, recycle + post-hook overgeslagen, productie blijft op oude code via cached opcache. Operator ziet <code>status: FAILED</code> in <code>deploy_status.php</code>. Default leeg (= geen gate); opt-in per site door <code>DEPLOY_RUN_TESTS=php cma/tests/TestRunner.php</code> in <code>.env</code>.</li>
    </ol>
    <p class="docs-meta">Draai <code>php cma/tests/TestRunner.php</code> voor de actuele stand — een hier ingetypt aantal is per definitie verouderd. De PDO-stub harness (inclusief throw-mode) maakt de database-foutpaden testbaar zonder database.</p>

    <h2>Coverage-doel</h2>
    <p>Geen absoluut percentage nastreven — een 80%-target dat in 80% van de niet-belangrijke loops zit is misleidend. Wel <span class="cma-tool__em">gedrags-doelen</span>:</p>
    <ul>
        <li>Iedere methode in <code>src/helpers/</code> heeft minstens 1 test op happy-path + 1 op edge case (null, leeg, max-grootte).</li>
        <li>Iedere methode in <code>cma/classes/Services/</code> heeft minstens 1 integration-test per public contract.</li>
        <li>Iedere web component in <code>library/webcomponents/</code> heeft een Cypress-spec die <span class="cma-tool__em">connectedCallback → attribute change → user event → expected state</span> doorloopt (lib-sheet is de blueprint).</li>
        <li>Geen merge naar main zonder dat <code>composer test</code> groen is — gedwongen via deploy webhook.</li>
    </ul>

    <h2>Hoe tests draaien</h2>
    <pre><code>cd cma
php tests/TestRunner.php                        # alle PHP unit-tests
php tests/TestRunner.php ArrTest                # één klasse
php tests/TestRunner.php ArrTest --filter=testFlatten   # één methode

cp cypress.env.example.json cypress.env.json    # eenmalig; vul de inloggegevens in (blijft buiten git en buiten het pakket)
npx cypress open                                # interactief
npx cypress run                                 # headless (CI)
npx cypress run --spec 'cypress/e2e/forms/**/*.cy.js'  # selectief
</code></pre>
    <p>De PHP-runner is custom (<code>cma/tests/TestRunner.php</code>) en heeft géén PHPUnit-dependency — bewust kept zo zodat consumer-sites niets extra hoeven te installeren. Wel ondersteunt de TestCase-base PHPUnit-compatible asserties zodat eventueel naar PHPUnit migreren een grep-and-replace is.</p>

    <h3>Twee soorten testbestanden</h3>
    <p>De runner kent twee vormen en herkent ze zelf:</p>
    <ul>
        <li><span class="cma-tool__strong">Class-stijl</span> — <code>class &lt;Naam&gt;Test extends TestCase</code> met <code>test*</code>-methodes. Deze worden allemaal in één proces ingeladen; dat is de normale vorm voor nieuwe tests.</li>
        <li><span class="cma-tool__strong">Script-stijl</span> — geen <code>Test</code>-klasse, maar asserties op top-level en een <code>exit()</code> aan het eind (<code>PageLevelsTest</code>, <code>QueryBuilderTest</code>, <code>SqlParserTest</code>). Die kúnnen het proces niet delen: ze declareren stub-klassen/-functies die botsen met de echte (<code>PageLevelsTest</code> stubt <code>Cma\SecurityHelper</code>) en hun <code>exit()</code> zou de hele suite afbreken. De runner draait ze daarom elk in een eigen PHP-proces en telt de exit-code als één test.</li>
    </ul>
    <p>Schrijf een nieuwe test bij voorkeur in class-stijl. Kies je toch script-stijl, houd er dan rekening mee dat je bestand een eigen proces krijgt: stub-klassen botsen dus niet, maar je deelt ook geen state met de rest van de suite.</p>

    <h3>In de platformrepo én in een site</h3>
    <p>Dezelfde tests draaien in de platformrepo en in het pakket van een site (<code>vendor/stenversonline/platform/cma/tests</code>, via de testpagina van de site). Waar de Composer-autoloader staat, verschilt: <code>cma_test_autoload()</code> in <code>TestRunner.php</code> is de enige plek die dat weet. Een test die een eigen PHP-proces start (een script, <code>php -S</code> via <code>LocalHttpServer</code>, dat de autoloader als <code>CMA_TEST_AUTOLOAD</code> meegeeft) neemt het pad daarvandaan, nooit <code>vendor/autoload.php</code> naast het pakket. Een script-stijltest laadt hem met <code>cma_test_laad_autoload()</code>. Bronbestanden doorlopen gaat met <code>$this-&gt;platformBestanden($mappen, $soorten, $overslaan)</code> van <code>TestCase</code>: die filtert op het pad binnen het pakket (in een site staat het hele pakket zelf onder <code>vendor/</code>, en een filter op het volledige pad sloeg daar alles over) en laat de test falen als hij niets vindt. Ook een ander pad dat een test opbouwt en filtert, rekent vanaf de wortel van het pakket. In een site zet een checkout de wijzigingstijden in willekeurige volgorde; <code>cma_test_in_pakket()</code> zegt dat, en een vergelijking tussen een bron en zijn <code>.min</code> slaat daar over (beide komen uit dezelfde commit; een ontbrekende <code>.min</code> telt wel).</p>

    <div class="docs-callout docs-callout--warn">
        <span class="cma-tool__strong">Vereist: de <code>mbstring</code>-extensie.</span> <code>App\Library\Str</code> draait volledig op <code>mb_*</code>-functies. Zonder de extensie faalt ~150 tests met <code>Call to undefined function App\Library\mb_strlen()</code> — dat is een omgevingsprobleem, geen regressie. Check met <code>php -m | grep mbstring</code>; zie <a href="documentation.php?topic=installation">Installatie</a> voor de volledige extensielijst.
    </div>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=architecture">Architectuur</a> (welke laag wat doet), <a href="documentation.php?topic=releasing">Releasen &amp; versies</a> (semver + tagging), <a href="documentation.php?topic=errors">Logging &amp; errors</a> (waar regressies opduiken na deploy).
    </div>
    <?php
}

function render_doc_releasing(): void
{
    ?>
    <h1>Releasen &amp; versies</h1>
    <p class="docs-meta">Hoe een nieuwe versie van het platform gepublic'd wordt en wat semver hier betekent.</p>

    <h2>De release-stappen</h2>
    <ol>
        <li>Bump <code>composer.json</code>'s <code>version</code> field volgens semver.</li>
        <li>Commit met een release-message: <code>Release X.Y.Z: &lt;wat veranderde&gt;</code>.</li>
        <li>Tag de commit: <code>git tag vX.Y.Z</code>.</li>
        <li>Push commits én tags: <code>git push &amp;&amp; git push --tags</code>.</li>
        <li>Consumer-sites pullen de nieuwe versie via <code>composer update stenversonline/platform</code>. Hun deploy-webhook doet dit automatisch.</li>
    </ol>

    <h2>Semver-richtlijn</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-120">Bump</th><th>Wanneer</th></tr></thead>
        <tbody>
            <tr><td><span class="cma-tool__strong">PATCH</span> (x.y.Z)</td><td>Alleen bugfixes; geen gedragsverandering voor callers.</td></tr>
            <tr><td><span class="cma-tool__strong">MINOR</span> (x.Y.0)</td><td>Nieuwe features, interne uitbreidingen, removal van internal-only surfaces.</td></tr>
            <tr><td><span class="cma-tool__strong">MAJOR</span> (X.0.0)</td><td>Breaking changes voor consumer-code (Composer-installed classes, web components, JSON form contracts).</td></tr>
        </tbody>
    </table>

    <h2>Waar de versie vandaan komt</h2>
    <p>Er is <span class="cma-tool__strong">één</span> bron: het <code>version</code>-veld in de eigen <code>composer.json</code> van het pakket. <code>Bootstrap::getPlatformVersion()</code> leest dat veld — gememoïseerd per request en cross-request gecached in APCu (of de sessie als APCu ontbreekt), dus het bestand wordt hooguit één keer per versie geparsed, niet bij elke call. De cachesleutel bevat de wijzigingstijd van <code>composer.json</code>: na een deploy toont het profielmenu meteen de nieuwe versie, ook in een sessie die van vóór de deploy is en ook als de app pool niet herstart is. <code>cma/bootstrap.inc</code> zet daaruit de <code>CMA_APP_VERSION</code>-constante, zichtbaar in het profielmenu.</p>
    <div class="docs-callout">
        <span class="cma-tool__strong">Bij elke release bump je één plek:</span> het <code>version</code>-veld in <code>composer.json</code> (plus de git-tag). <code>Bootstrap::VERSION</code> is een fallback voor als de composer.json onleesbaar is; die hoef je niet mee te bumpen. Een deploy recyclet de app-pool en flusht APCu, dus de nieuwe versie verschijnt automatisch bij het volgende request.
    </div>


    <h2>REMOVED_PATHS voor retired bestanden</h2>
    <p>Wanneer je een bestand verwijdert uit <code>library/</code>, <code>cma/</code> of <code>module/</code>: voeg het ook toe aan <code>REMOVED_PATHS</code> in <code>src/Installer.php</code>. De Installer's syncDirectory kopieert alleen forward — zonder REMOVED_PATHS blijft het oude bestand voor altijd op consumer-sites bestaan na een upgrade.</p>
    <pre><code>private const REMOVED_PATHS = [
    'cma/tools/llm_models.php',
    'cma/docs/iis-setup.md',        // inlined in docs
    'cma/docs/logging.md',  
    // …
];</code></pre>
    <p>Entries kunnen voor altijd blijven staan — <code>is_file()</code> guard zorgt dat de cleanup idempotent is.</p>
    <p>Een hele map die het platform niet meer levert gaat in <code>REMOVED_DIRS</code> (recursief verwijderd, alleen voor mappen die uitsluitend van het platform zijn en waar een site nooit eigen bestanden zet). En <code>RUNTIME_DIRS</code> (<code>logs</code>, <code>cache</code>, <code>temp</code> bovenin een gesynchroniseerde boom) worden nooit gekopieerd: dat is per-site toestand, geen pakketinhoud; alleen de <code>web.config</code> direct in zo'n map (de toegangsblokkade) gaat wel mee. <code>DEV_ONLY_PATHS</code> (<code>cypress/</code>, <code>cypress.config.js</code>, <code>cypress.env.json</code>) blijven ook thuis: de Cypress-suite draait vanaf een ontwikkelmachine tegen de site, en een inloggegeven in dat bestand stond anders leesbaar in de webroot van elke site. <code>tests/</code> en de bouwscripts onder <code>tools/</code> gaan wél mee: de deploy-hook draait de PHP-tests op de server en de post-update-stap bouwt de geminificeerde bestanden.</p>

    <h2>Automatisch melden in de response</h2>
    <p>Per CLAUDE.md / memory <code>feedback_version_bump</code>: na elke push noem ik de nieuwe versie expliciet in de user-facing message. Zonder dat moeten consumer-operators in de profiel-balk kijken om te weten welke versie ze net binnen krijgen.</p>

    <h2>De afgeronde release-bash macro</h2>
    <p>Voor commit + tag + push in één:</p>
    <pre><code>VERSION=X.Y.Z
git add composer.json &lt;files&gt; &amp;&amp; \
  git commit -m "Release $VERSION: &lt;short description&gt;" &amp;&amp; \
  git tag v$VERSION &amp;&amp; \
  git push &amp;&amp; git push --tags
</code></pre>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=deployment">Deployment</a> (consumer-side composer update), <a href="documentation.php?topic=installation">Installatie</a>.
    </div>
    <?php
}

// -------------------------------------------------------------------------
// TROUBLESHOOTING & REFERENTIE
// -------------------------------------------------------------------------

function render_doc_troubleshooting(): void
{
    ?>
    <h1>Troubleshooting</h1>
    <p class="docs-meta">Catalog van bekende symptomen, hun root cause, en de versie waarin ze gefixed zijn. Vóórdat je hier zoekt: check de juiste topic-specifieke troubleshooting-sectie eerst.</p>

    <h2>Versies, vendor &amp; install</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-340">Symptoom</th><th>Oorzaak</th><th>Fix</th></tr></thead>
        <tbody>
            <tr><td>Van een lijst aangevinkte checkboxen of een meervoudige keuzelijst wordt alleen de laatste opgeslagen</td><td>De velden hebben dezelfde naam zonder <code>[]</code>. PHP bewaart dan alleen de laatste waarde; geconverteerde ASP-code verwacht <code>"a, b"</code>. Bij een multipart-formulier (met bestandsupload) kan het platform dat niet herstellen.</td><td>Update het platform (<code>Request::joinRepeatedFields()</code>); zit het formulier in een multipart-post, geef de velden dan <code>[]</code> in de naam en lees ze als array.</td></tr>
            <tr><td>Een wijziging in de database (pauze, status) is pas na een dag op de site te zien</td><td>Het scherm leest uit <code>Cache::retrieve()</code>, en de code wist na het wijzigen met <code>Cache::delete('PDO_…')</code>. Die wist één exacte sleutel zonder het <code>cache_</code>-voorvoegsel dat <code>retrieve()</code> gebruikt, dus er wordt niets gewist en het oude resultaat blijft staan tot de TTL verloopt.</td><td>Wis met <code>Cache::clearPrefix('PDO_…')</code>; zie <a href="documentation.php?topic=database">Database &amp; RecordSet</a>.</td></tr>
            <tr><td>Zwarte of lege schermen, pagina's die af en toe half of helemaal niet laden, zonder duidelijke fout in de log</td><td>De OPcache-<span class="cma-tool__strong">JIT</span> staat aan (<code>opcache.jit=tracing</code> of een getal, met een <code>opcache.jit_buffer_size</code> groter dan 0). Op deze sites leverde dat onvoorspelbare fouten op.</td><td>Zet in php.ini <code>opcache.jit=disable</code> en <code>opcache.jit_buffer_size=0</code> en recycle de app-pool; OPcache zelf blijft aan. De check "OPcache (JIT uit)" in het onderwerp Installatie laat zien of dat gelukt is.</td></tr>
            <tr><td><code>vdev-main</code> in profielmenu i.p.v. echte versie</td><td>vendor/ stale t.o.v. cma/ files; Bootstrap::getPlatformVersion() las ooit eerst installed.json, die zegt <code>dev-main</code> bij branch-installs.</td><td><code>composer update stenversonline/platform</code>. leest eerst de package's eigen composer.json — daarna verschijnt vanzelf <code>v&lt;X.Y.Z&gt;</code>.</td></tr>
            <tr><td>Profielmenu toont na een deploy nog de oude versie, terwijl <code>deploy_status.php</code> de nieuwe noemt</td><td>De versie kwam uit een cache die de deploy overleefde: de sessie (als APCu ontbreekt) of APCu in een app pool die niet herstart was. <code>deploy_status.php</code> leest <code>composer.json</code> rechtstreeks en had dus wel gelijk.</td><td>Update het platform: de cachesleutel bevat nu de wijzigingstijd van <code>composer.json</code>, dus de nieuwe versie verschijnt bij het eerstvolgende verzoek. Blijft hij oud, dan is <code>vendor/</code> zelf niet bijgewerkt — vergelijk met de <code>platform:</code>-regel in <code>deploy_status.php</code>.</td></tr>
            <tr><td>Een wijziging in <code>assets/forms/&lt;naam&gt;.json</code> is tot een uur lang niet te zien in het formulier</td><td>De definitie kwam uit APCu, en die waarde werd niet tegen het bronbestand gelegd: alleen de disk-cache vergeleek de wijzigingstijd van het JSON-bestand.</td><td>Update het platform: de APCu-waarde onthoudt nu de wijzigingstijd van de bron en telt niet meer zodra het bestand gewijzigd is. Blijft het oud, kijk dan of het juiste bestand is aangepast (<code>assets/forms/</code> gaat vóór <code>cma/assets/forms/definitions/</code>, behalve voor de interne formulieren).</td></tr>
            <tr><td><code>Database::fieldExists()</code> of <code>tableExists()</code> zegt op Access altijd <code>false</code>, ook voor een kolom die er gewoon is; <code>addField()</code> doet op Access niets</td><td>De ODBC-driver geeft bij een SELECT <code>rowCount()</code> = -1, en de check leunde daarop. <code>addField()</code> kende alleen MySQL en SQL Server.</td><td>Update het platform: de check vraagt de kolom (of tabel) op en kijkt of de query slaagt, en <code>addField()</code> loopt op Access via <code>addColumnPDO()</code>.</td></tr>
            <tr><td>Na een deploy gedraagt een formulier zich nog als de vorige release (oude meldingen in het foutpaneel, oude knoppen), terwijl de bestanden op de server nieuw zijn</td><td>Het gerenderde formuliersjabloon (<code>FormTemplate::getForJsonForm</code>, APCu + <code>.cache/cma/forms/</code>) bevat de bundle-URL met <code>v=</code>. Overleefde dat sjabloon de deploy, dan vroeg het formulier de bundle van de vorige release op, en die zat nog in de browsercache.</td><td>Update het platform: de APCu-sleutel bevat nu de assetversie en een sjabloonbestand ouder dan <code>cma/bootstrap.inc</code> wordt opnieuw opgebouwd. Meldingen van vóór de fix blijven nog een uur in het foutpaneel staan (het paneel bewaart ze in <code>localStorage</code>); leeg het paneel om alleen nieuwe te zien.</td></tr>
            <tr><td>Een formulier blijft een fout tonen die op de server al weg is, ook na <span class="cma-page__em">Cache legen</span> en een herstart van de server (bijvoorbeeld een fout uit een release van de dag ervoor)</td><td>De browser had de foutpagina bewaard als het formulier: <code>form.php</code> zet zijn cacheheaders (<code>ETag</code>, <code>public, max-age</code>) vóór het sjabloon gemaakt wordt, en op die ETag gaf de server daarna steeds 304.</td><td>Een foutantwoord gaat nu altijd met <code>no-store</code> en zonder ETag de deur uit (<code>ErrorHandler::geenBrowsercache()</code>, ook voor <code>Error::page()</code>), en de ETag van <code>form.php</code> verandert met elke platformupdate. Wat een browser al bewaard had, verdwijnt na de eerstvolgende update vanzelf, uiterlijk een dag later; meteen: in de browser de opgeslagen bestanden van de site wissen, of een privévenster.</td></tr>
            <tr><td>Fatal in omgezette ASP-code: <code>Undefined constant "adLockPessimistic"</code> (of een andere <code>adOpen…</code>/<code>adLock…</code>), of <code>FsoFile::dateCreated() is not defined</code></td><td>Een constantenbestand van de site (<code>_bootstrap_constants.inc</code>, alleen bij de eerste installatie gekopieerd) definieert een deel van de ADO-constanten; de bootstrap vulde de rest alleen aan als er nog geen enkele bestond. <code>FsoFile</code> kende alleen <code>DateLastModified</code>.</td><td>Update het platform: de bootstrap definieert elke ontbrekende ADO-constante los en <code>FsoFile</code> kent <code>DateCreated</code>. Neem in een bestaande site de volledige set over uit <code>templates/_bootstrap_constants.inc</code>.</td></tr>
            <tr><td>Fatal: <code>Class "App\Library\Email" not found</code></td><td><code>vendor/</code> is niet ververst: de gesynchroniseerde <code>cma/</code>-code gebruikt een klasse die de oude autoloader nog niet kent.</td><td>Draai <code>composer update stenversonline/platform</code>, zodat <code>vendor/</code> en de autoloader bij de code passen.</td></tr>
            <tr><td>Composer update draait, maar cma/ files niet ververst</td><td><code>composer.json</code> mist de <code>post-install-cmd</code> / <code>post-update-cmd</code> scripts die <code>App\Library\Installer</code> aanroepen.</td><td>Scripts sectie toevoegen aan consumer's composer.json — zie <a href="documentation.php?topic=installation">Installatie</a>.</td></tr>
            <tr><td>Retired bestand blijft op consumer-site na upgrade</td><td>Installer's syncDirectory kopieert alleen forward; verwijderde bestanden propageren niet.</td><td>Voeg het pad toe aan <code>REMOVED_PATHS</code> in <code>src/Installer.php</code>. Bij volgende composer update opgeruimd. Zie <a href="documentation.php?topic=releasing">Releasen &amp; versies</a>.</td></tr>
            <tr><td><code>Method App\Library\Installer::preOperation is not callable, can not call pre-update-cmd script</code> — en de update start niet</td><td>Een <code>pre-*-cmd</code> draait vóór de update, dus tegen de GEÏNSTALLEERDE vendor. Die versie kent de methode nog niet, dus juist de update die haar zou meebrengen wordt geweigerd. Geldt voor elke handler die nieuwer is dan de vendor op de site.</td><td>Haal die ene regel tijdelijk uit <code>composer.json</code>, draai <code>composer update</code>, zet hem terug. De check-tabel op <a href="documentation.php?topic=installation">Installatie</a> controleert vooraf of elke handler in de geïnstalleerde versie bestaat.</td></tr>
            <tr><td>Fatal na upgrade: <code>require_once(...library/lib_htmleditor.inc): Failed to open stream: No such file or directory</code> (of een ander retired bestand)</td><td>Half-voltooide sync: <code>REMOVED_PATHS</code> verwijdert het retired bestand vóórdat <code>syncDirectory</code> draait, maar één onkopieerbaar bestand (locked/permissions/junk) brak de sync af vóórdat het top-level <code>library.inc</code> — dat de dode <code>require_once</code> nog bevatte — overschreven werd. Resultaat: bestand weg + oude requirer blijft → elke request fataal.</td><td>Eén onkopieerbaar bestand breekt de sync niet af: <code>syncDirectory</code> verzamelt fouten, gaat door en faalt lúid aan het eind, dus <code>library.inc</code> wordt altijd ververst. Herstel: re-run <code>composer update stenversonline/platform</code> (let op "Nothing to modify" — zie de deployment-tabel), of kopieer eenmalig <code>vendor/stenversonline/platform/library/library.inc</code> over <code>library/library.inc</code>.</td></tr>
        </tbody>
    </table>

    <h2>IIS &amp; URL Rewrite</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-340">Symptoom</th><th>Oorzaak</th><th>Fix</th></tr></thead>
        <tbody>
            <tr><td><code>/cma/dashboard</code> → 404, maar <code>/cma/dashboard.php</code> wel 200</td><td>Een regel in de parent <code>web.config</code> matcht op <code>/cma/…</code>, heeft <code>stopProcessing="true"</code> en staat vóór het CMA-blok. De keten stopt daar, dus geen enkele CMA-route wordt herschreven — en ook <code>cma/web.config</code> komt niet meer aan bod.</td><td>Verplaats die regel naar ná het CMA-blok; de <a href="documentation.php?topic=iis_config">IIS-configuratie</a>-topic meet dit en heeft er een knop bij.</td></tr>
            <tr><td>500 op alle <code>/cma/*</code> requests, parent IIS-error over locked config-sectie</td><td>Allowed server variables nog niet ontgrendeld op server-niveau.</td><td><code>appcmd unlock</code> — zie <a href="documentation.php?topic=installation">Installatie</a>.</td></tr>
            <tr><td>Friendly URL <code>/cma/tools/&lt;naam&gt;</code> → 404 maar <code>?tool=&lt;naam&gt;</code> werkt</td><td>"CMA Tools Friendly URL" regel ontbreekt in site-root web.config, of URL Rewrite Module niet geïnstalleerd.</td><td>Module installeren via iis.net; regel kopiëren uit een werkende consumer-site.</td></tr>
            <tr><td>iOS Safari prompt "Download logreader.php?" bij Log leegmaken</td><td><code>file_put_contents()</code> in delete-handler emitterde PHP-warning, polluatie van response-buffer brak de Location-redirect. Browser kreeg 200 OK met warning-tekst, geen Content-Type → download.</td><td><code>@</code>-suppress op de truncate-call.</td></tr>
        </tbody>
    </table>

    <h2>Externe database: PostgreSQL, alleen lezen</h2>
    <p>Een database van een ander systeem (bijvoorbeeld het realtime-schema van Eudonet) kan als verbinding in <code>data/databases.json</code>, zodat de SQL-tool en de rapportontwerper er rechtstreeks naar vragen. Het is een gewone verbinding met <code>"type": "postgresql"</code> en <code>"readonly": true</code>; geheimen blijven in de <code>.env</code> via <code>[env:NAAM]</code>:</p>
    <pre>{
    "id": 7,
    "name": "rt",
    "title": "Eudonet (realtime)",
    "type": "postgresql",
    "readonly": true,
    "connectionString": "pgsql:host=[env:STB_DB_HOST];port=[env:STB_DB_PORT];dbname=[env:STB_DB_NAME];user=[env:STB_DB_USER];password=[env:STB_DB_PASSWORD];options='--search_path=[env:STB_DB_SCHEMA]'"
}</pre>
    <ul>
        <li><span class="cma-tool__strong">PHP</span>: de extensie <code>pdo_pgsql</code> moet aan staan (<code>extension=pdo_pgsql</code> in <code>php.ini</code>; <code>php_pdo_pgsql.dll</code> en <code>libpq.dll</code> staan bij het Windows-PHP).</li>
        <li><span class="cma-tool__strong">Schema</span>: <code>search_path</code> in de DSN bepaalt welk schema de tabellenlijst toont (<code>information_schema</code> met <code>current_schema()</code>); een leesgebruiker ziet alleen wat hij mag lezen. Views hebben geen sleutels en geen relaties, dus de rapportontwerper toont ze zonder die.</li>
        <li><span class="cma-tool__strong">SQL-tool</span>: de SQL gaat zoals getypt naar PostgreSQL (dus PostgreSQL-syntax). <code>WITH ... SELECT</code> geldt als leesquery. Bij <code>readonly</code> weigert de tool alles behalve SELECT; het account zelf hoort ook alleen leesrechten te hebben.</li>
        <li><span class="cma-tool__strong">Rapportontwerper</span>: <code>SQL::processSQL()</code> schrijft de query in het PostgreSQL-dialect (identifiers tussen aanhalingstekens in kleine letters, <code>ILIKE</code>, ISO-datums).</li>
        <li><span class="cma-tool__strong">Backup</span>: een <code>readonly</code>-verbinding staat niet in Database beheer; er is niets terug te zetten.</li>
    </ul>

    <h2>Database-connecties (Access/ODBC)</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-340">Symptoom</th><th>Oorzaak</th><th>Fix</th></tr></thead>
        <tbody>
            <tr><td><code>Database connection 'data' failed</code> met <code>SQLSTATE[HY000] SQLDriverConnect: 63 … Unable to open registry key Temporary (volatile) Ace DSN for process</code> — hele site plat</td><td>De Access-driver legt per proces een tijdelijke DSN aan in het register onder het gebruikersprofiel van de app-pool-identiteit. Heeft die identiteit geen laadbaar profiel (Load User Profile staat op False) of geen schrijfrechten op de ODBC-sleutel, dan mislukt elke verbinding naar de <code>.mdb</code>. Dit is géén config- of cacheprobleem: <code>Bootstrap::loadDatabasesConfig()</code> leest <code>data/databases.json</code> bij elke request opnieuw van schijf, er wordt niets van gecachet.</td><td>IIS Manager → Application Pools → de pool van de site → Advanced Settings → Process Model → <code>Load User Profile</code> op <code>True</code>, daarna de pool recyclen. Blijft het staan: geef <code>IIS APPPOOL\&lt;sitename&gt;</code> modify-rechten op de temp-map van dat profiel (<code>C:\Windows\Temp</code>, en voor 32-bit pools <code>C:\Windows\SysWOW64\config\systemprofile\AppData\Local\Temp</code>) en full control op <code>HKLM\SOFTWARE\ODBC\ODBC.INI</code> (32-bit: ook onder <code>WOW6432Node</code>).</td></tr>
            <tr><td>DSN in de foutmelding wijst naar <code>&lt;siteroot&gt;\db\main.mdb</code> terwijl <code>data/databases.json</code> een heel ander pad noemt</td><td>Levert <code>databases.json</code> geen <code>data</code>-connectie, dan slaat de Access-conventie <code>&lt;siteroot&gt;\db\main.mdb</code> aan. Precies dat pad in de melding betekent dus: het bestand is overgeslagen — het ontbreekt, is onleesbaar voor de app-pool-identiteit, of is geen geldige JSON (UTF-8 BOM, komma te veel).</td><td>De regel <code>Config:</code> in de foutmelding (en in de connectietabel van de error-pagina) noemt het bestand dat écht geladen is; staat daar <code>no usable databases.json</code>, dan is dit het geval. Het errorlog noemt de reden. Valideer de JSON, controleer NTFS-leesrechten voor <code>IIS APPPOOL\&lt;sitename&gt;</code> op <code>data\</code>, en sla op zonder BOM.</td></tr>
            <tr><td><code>Syntaxisfout (operator ontbreekt) in query-expressie</code> bij het opslaan van een tekst met <code>"aanhalingstekens"</code> erin, zoals een bericht met <code>&lt;a href="..."&gt;</code></td><td>Voor Access zet <code>SQL::processSQL()</code> een dubbel-gequote waarde om naar een enkel-gequote (de ODBC-driver leest <code>"x"</code> als veldnaam). Die omzetting moet tekstliterals tussen enkele aanhalingstekens overslaan; doet ze dat niet, dan knipt ze een opgeslagen tekst als <code>'klik href="x"'</code> in stukken.</td><td>Update het platform: <code>processSQL()</code> gebruikt <code>SQL::accessDoubleQuotesToSingle()</code>, die alles binnen <code>'...'</code> ongemoeid laat.</td></tr>
            <tr><td><code>Er zijn te weinig parameters. Het verwachte aantal is: 3</code> — of een lijst die leeg blijft zonder één melding</td><td>Een kolomnaam in de query bestaat niet in de tabel. Access meldt dat niet als kolomfout: het ziet er een parameter in en geeft alleen een aantal terug, zonder één naam erbij. Bij een lijstquery bleef het scherm daardoor leeg terwijl het formulier er gewoon stond.</td><td>De melding staat nu in de lijst zelf, met de query in het debug-blok eronder, en <code>ListServiceHelper::verklaarQueryFout()</code> zet de kolommen uit de <code>SELECT</code> naast de kolommen die de tabel heeft en noemt de namen die niet bestaan. Lukt dat opzoeken niet, dan blijft de kale driver-melding staan. Corrigeer de naam in de <code>listQuery</code> van de formulierdefinitie.</td></tr>
            <tr><td>Migratie stopt met <code>HTTP 500</code> en verder lege melding</td><td>Het PHP-proces zelf viel om (ODBC-driver-crash of time-out), dus er kwam geen JSON-body terug. De migratietool toont de response-body wanneer die er wel is — bij een fatal error staat de PHP-melding erin.</td><td>Los eerst de connectiefout hierboven op. Blijft de body leeg, kijk dan in het PHP-/IIS-errorlog: een lege 500 komt niet uit de migratiecode maar uit de worker.</td></tr>
            <tr><td>Een wijziging (bv. een upload of een opgeslagen record) is in een ander venster of na een herlaadactie pas enkele seconden later zichtbaar (MS Access)</td><td>Er is buiten de PHP-Database-laag om geschreven (dan zet niets de schrijfstempel), of de pauze is te kort: de Access-driver houdt per verbinding een leescache vast en ververst die pas na een paar seconden.</td><td>Een request na een schrijfactie gebruikt een verse verbinding (zie <a href="documentation.php?topic=database">Database &amp; RecordSet</a>, Persistente verbindingen). Een pauze kleiner dan 10 s (<code>DB_PERSISTENT_WRITE_PAUSE</code>) is niet veilig.</td></tr>
            <tr><td><code>beginTransaction()</code> faalt met <code>SQLSTATE[HY011] Attribute cannot be set now … AUTOCOMMIT = OFF</code></td><td>De Access-ODBC-driver zet autocommit niet uit op een verbinding waarop nog een recordset openstaat, en de gedeelde verbinding van <code>getConnection()</code> heeft er bijna altijd een.</td><td>Start de transactie op een eigen verbinding: <code>$tx = Database::newConnection('data')</code> (zie <a href="documentation.php?topic=database">Database &amp; RecordSet</a>).</td></tr>
        </tbody>
    </table>

    <h2>Migraties &amp; SQL-dialect</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-340">Symptoom</th><th>Oorzaak</th><th>Fix</th></tr></thead>
        <tbody>
            <tr><td><code>SQLSTATE[HY000]: General error: 1 near "AUTOINCREMENT": syntax error</code> — migratie mislukt op een SQLite-site</td><td>Schema-SQL die rechtstreeks naar de driver ging in plaats van via <code>Database::executeDdl()</code>. Het platform schrijft zijn DDL in het Access-dialect; SQLite spelt de tellerkolom <code>INTEGER PRIMARY KEY AUTOINCREMENT</code> en kent <code>MEMO</code>, <code>LONG</code> en <code>YESNO</code> niet.</td><td>Vervang <code>$conn-&gt;exec($sql)</code> door <code>Database::executeDdl($conn, $sql)</code> — één statement, elk backend. Zie <a href="documentation.php?topic=migrations">Platform updates schrijven</a>.</td></tr>
            <tr><td>Migratie meldt succes op SQLite maar wijzigt nul rijen</td><td>Een <code>WHERE … = True</code>: Access bewaart True als <code>-1</code> en SQLite als <code>1</code>, dus de onvertaalde vergelijking matcht niets. Geen fout, alleen een lege uitkomst.</td><td>Voer de <code>UPDATE</code> uit via <code>Database::executeOn($conn, $sql)</code> in plaats van <code>$conn-&gt;exec()</code>; die vertaalt de booleans mee.</td></tr>
            <tr><td><code>near "TOP": syntax error</code> op SQLite</td><td>Een <code>SELECT TOP n</code> die niet langs de <code>Database</code>-klasse ging, of een <code>TOP</code> in een subquery — alleen de buitenste <code>SELECT</code> wordt naar <code>LIMIT</code> vertaald, omdat raden waar de haakjes van een subquery eindigen precies zo een verkeerde uitkomst oplevert.</td><td>Roep de query aan via <code>Database::query()</code> / <code>fetchAll()</code> / <code>openRS()</code>. Zit de <code>TOP</code> in een subquery, schrijf daar zelf <code>LIMIT</code>.</td></tr>
            <tr><td><code>no such function: dateadd</code> (of <code>datediff</code>) op SQLite</td><td>Het interval is er een dat de vertaler niet kent. Meestal is de query geen Access maar T-SQL — <code>DATEADD(qq, …)</code> met een kaal sleutelwoord in plaats van <code>DateAdd('q', …)</code> met een string; de vertaler laat die met rust omdat er niets Access-achtigs aan is. Anders: een tikfout, of Access' <code>ww</code> in een <code>DateDiff</code> (kalenderweken hebben een eerste-dag-van-de-week-regel die hier niet te kennen is). Herkende intervallen: <code>yyyy q m y d w ww h n s</code> voor <code>DateAdd</code>, hetzelfde zonder <code>ww</code> voor <code>DateDiff</code>.</td><td>Corrigeer het interval, of schrijf die ene expressie in SQLite-vorm: <code>date(x, '+1 day')</code>, <code>strftime()</code>.</td></tr>
            <tr><td>Update <code>2.7.1</code> of <code>2.7.2</code> (formulieren exporteren) mislukt met <code>COUNT field incorrect: -3010 Too few parameters. Expected 1.</code>, na een rij "⊘ Overgeslagen"-regels</td><td>Access noemt een kolom die niet bestaat een ontbrekende parameter. Het zoeken naar het koppelveld van een subformulier vroeg <code>tblSqlStatements.SqlStatement</code> op, een kolom die die tabel niet heeft, en een tweede query had twee JOINs zonder de haakjes die Access eist. Omdat databasefouten luid gemeld worden, brak dat de hele export af.</td><td>Update het platform en draai de update opnieuw: het koppelveld komt uit <code>tblForms.NameQuery</code> en de JOIN staat tussen haakjes. De "⊘ Overgeslagen"-regels zijn geen fout: een bestaand formulierbestand blijft staan.</td></tr>
            <tr><td><code>no such function: access_format_niet_vertaald</code></td><td>Een <code>Format()</code> met een formaatstring die de vertaler niet kan uitdrukken (Access' <code>w</code>, <code>q</code>, <code>AM/PM</code>, of tekst tussen aanhalingstekens ín het formaat). De aanroep wordt expres onbruikbaar gemaakt: SQLite heeft een eigen <code>format()</code> (alias van <code>printf</code>), dus onaangeraakt laten zou bij elke rij stilletjes de formaatstring zélf teruggeven.</td><td>De foutmelding noemt het formaat. Herschrijf het naar tokens die wél herkend worden (zie <a href="documentation.php?topic=migrations">Platform updates schrijven</a>), of naar een <code>strftime()</code> in de query.</td></tr>
            <tr><td>Een <code>Format(…)</code>-kolom toont bij elke rij letterlijk <code>dd mmm yyyy</code></td><td>De query is niet langs de vertaling gekomen — rechtstreeks <code>$conn-&gt;exec()</code>/<code>query()</code> op de PDO in plaats van via de <code>Database</code>-klasse. SQLite's eigen <code>format()</code> vat het eerste argument dan op als printf-formaat.</td><td>Voer de query uit via <code>Database::query()</code> / <code>fetchAll()</code> / <code>openRS()</code>.</td></tr>
        </tbody>
    </table>

    <h2>Omgeving / .env</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-340">Symptoom</th><th>Oorzaak</th><th>Fix</th></tr></thead>
        <tbody>
            <tr><td>Env-switch knop drukt, refresh, niks gewijzigd</td><td>De knop schreef ooit altijd naar een hardcoded <code>.env</code>, ook als bootstrap <code>.env.test</code> of <code>.env.production</code> had geladen. Regel landde in het verkeerde bestand.</td><td>Schrijft naar het ACTIEVE env-bestand (zichtbaar als "Actief .env bestand" op de Omgeving-tab).</td></tr>
            <tr><td>"Schrijven naar .env mislukt" foutmelding</td><td>IIS-user heeft geen schrijfrechten op het env-bestand.</td><td>NTFS ACL aanpassen voor <code>IIS APPPOOL\&lt;sitename&gt;</code>.</td></tr>
            <tr><td>APP_ENVIRONMENT staat goed in .env, maar omgeving-code blijft P</td><td>OS-level <code>APP_ENVIRONMENT</code> (in IIS app-pool environment variables) overrulet de file-content tijdens <code>Bootstrap::detectAndLoadEnv</code>.</td><td>Verwijder de OS-level setting in IIS Manager → Application Pools → Advanced Settings → Environment Variables.</td></tr>
        </tbody>
    </table>

    <h2>Deployment &amp; webhook</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-340">Symptoom</th><th>Oorzaak</th><th>Fix</th></tr></thead>
        <tbody>
            <tr><td>GitHub-webhook delivery faalt met 401</td><td><code>DEPLOY_SECRET</code> mismatch tussen server en GitHub.</td><td>Roteer beide tegelijk; valideer met curl tegen het endpoint.</td></tr>
            <tr><td>202 Accepted maar er gebeurt niks zichtbaars</td><td>Pipeline-fout post-acceptatie.</td><td>Tail <code>logs/deploy.log</code> — failed step staat onder <code>RUN: ...</code> / <code>EXIT: 1</code>.</td></tr>
            <tr><td>"composer update failed" WARN in deploy-log</td><td>Composer niet in PATH van de IIS-user.</td><td>Path toevoegen of composer.phar absoluut pad gebruiken in <code>DEPLOY_COMPOSER_UPDATE</code> — beide niet automatisch.</td></tr>
            <tr><td><code>Installer::postUpdate</code> stopt met <code>copy(... desktop.ini): Permission denied</code></td><td>Een Windows-junk-bestand (<code>desktop.ini</code> / <code>Thumbs.db</code>) met system/hidden/readonly-attributen botst tijdens de file-sync; <code>copyFile()</code> gooit en breekt de hele sync af.</td><td><code>syncDirectory</code> slaat <code>desktop.ini</code>/<code>Thumbs.db</code>/<code>.DS_Store</code> over en het meegestuurde junk-bestand is verwijderd. Update het platform. Het achtergebleven <code>desktop.ini</code> op de site mag handmatig weg (<code>attrib -s -h</code> dan <code>del</code>) maar is onschadelijk. Bovendien breekt géén enkel onkopieerbaar bestand de sync meer af — fouten worden verzameld en aan het eind luid gerapporteerd, zodat kritieke bestanden als <code>library.inc</code> nooit half achterblijven.</td></tr>
            <tr><td>Net-gereleasete platform-versie wordt niet opgepikt ("Nothing to modify"), <code>composer.lock</code> blijft op de oude versie</td><td>Composer's VCS-clone-cache houdt een oude ref vast; de nieuwe tag wordt niet gezien.</td><td>Eenmalig (geen server-files wijzigen): voeg <code>?forcerefresh=Y</code> toe aan de deploy-URL / GitHub-webhook Payload URL. Permanent: <code>DEPLOY_COMPOSER_CLEAR_CACHE=1</code> in <code>.env</code>. Handmatig: <code>composer clear-cache &amp;&amp; composer update stenversonline/platform</code>. Niet <code>--no-cache</code> gebruiken (lost de stale clone niet op).</td></tr>
            <tr><td>Migration-banner verschijnt niet ondanks pending migrations</td><td>Werd de bootstrap-side migration-check fout silent ingeslikt.</td><td>Surface't de exception als rode banner + <code>error_log</code>.</td></tr>
        </tbody>
    </table>

    <h2>LLM &amp; LLM-status</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-340">Symptoom</th><th>Oorzaak</th><th>Fix</th></tr></thead>
        <tbody>
            <tr><td>"Probe-fout: Connection timed out…" op een engine die je niet gebruikt</td><td>Toonde tools_llm.php de raw probe-error op elke kaart, ook engines die niet geïnstalleerd zijn.</td><td>Onderdrukt de regel voor niet-in-use engines en gebruikt "niet geïnstalleerd" badge in neutrale styling.</td></tr>
            <tr><td>"Modellen installeren" knop deed niks</td><td>llm_models.php's install-knop liep tegen permissions/PowerShell-paden aan.</td><td> retirde de page; aanbevolen modellen leven nu inline op de Ollama-kaart met <code>ollama pull &lt;tag&gt;</code> copy-paste.</td></tr>
            <tr><td>Recipe-parser specifieke teksten op een niet-recipe site</td><td>llm_analyse.php had hardgecodeerde "receptenparser" wording uit mijntoprecepten-context.</td><td> generieked naar "LLM-pipeline" / "Anthropic-fallback".</td></tr>
            <tr><td><code>Register-ScheduledTask : The parameter is incorrect</code> (<code>HRESULT 0x80070057</code>) bij het instellen van auto-start</td><td>De <code>New-ScheduledTask*</code>-cmdlets komen uit de PowerShell-module <code>ScheduledTasks</code>, die pas vanaf Windows Server 2012 / PowerShell 3.0 bestaat. Op oudere servers ontbreekt hij, en waar hij wél is weigert <code>New-ScheduledTaskPrincipal -UserId 'SYSTEM'</code> zonder <code>-LogonType</code> nog steeds — vandaar de nietszeggende parameterfout.</td><td>Gebruik <code>schtasks.exe</code>; dat zit in elke Windows-versie. De opzetkaarten in <a href="tools.php?tool=llm" target="_top">LLM-configuratie</a> geven die vorm. Herstart-na-crash is het enige dat <code>schtasks /Create</code> niet met een vlag kan — dat zet je erbij in de Task Scheduler-GUI of via een XML-export.</td></tr>
        </tbody>
    </table>

    <h2>Logging / log-reader</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-340">Symptoom</th><th>Oorzaak</th><th>Fix</th></tr></thead>
        <tbody>
            <tr><td>Logreader → Performance: "Geen log entries gevonden", maar er IS verkeer.</td><td>logreader leest <code>.logs/perf/perf_*.log</code>; <code>PerformanceLogger</code> schrijft naar <code>.logs/perf/perf_*.log</code>. De UI kijkt in de verkeerde map.</td><td>Bekijk de files direct op disk in <code>.logs/perf/</code> totdat een release de paden synchroniseert. Open issue.</td></tr>
            <tr><td>Logreader → Debug: "Geen log entries gevonden", libLog console-logging staat aan.</td><td>Zelfde patroon: logreader leest <code>.logs/debug/debug_*.log</code>; <code>cma/api/log.php</code> schrijft naar <code>.logs/debug/debug_*.log</code>.</td><td>Bekijk de files in <code>.logs/</code>. Same fix.</td></tr>
            <tr><td><code>Uncaught TypeError: libLog.log is not a function</code> (of dezelfde melding met de oude naam <code>LibLog</code>) (typisch op de storybook, ook via <code>[iframe]</code> in het error-paneel)</td><td>Named element access: een element met <code>id="libLog"</code> zet <code>window.libLog</code> op dat DOM-element. De oude check <code>typeof libLog !== 'undefined'</code> in de <code>cmaLog</code>-fallback zag dat als "logger aanwezig" en riep <code>.log()</code> aan op een <code>&lt;section&gt;</code>. libLog zit niet in de bundle, dus het echte object was er nooit.</td><td>: <code>cma-utils.js</code> en <code>library.js</code> testen nu op de méthode (<code>typeof window.libLog.log === 'function'</code>) en de storybook-sectie heet <code>id="liblog"</code>. Regel: gebruik nooit een global-naam als element-id.</td></tr>
            <tr><td>Logreader → Application: log-bron ontbreekt in de dropdown.</td><td>De logreader-config heeft geen 'app' source-entry — Logger's <code>.logs/app/app_*.log</code> wordt nergens via de UI ontsloten.</td><td>Open de bestanden direct, of voeg een source-entry toe aan <code>logreader.php</code>.</td></tr>
        </tbody>
    </table>

    <h2>Web components</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-340">Symptoom</th><th>Oorzaak</th><th>Fix</th></tr></thead>
        <tbody>
            <tr><td>lib-sheet animeert niet bij open (paneel "klapt" direct op zijn plek, geen slide)</td><td><code>@keyframes</code> die binnen een shadow root zijn gedefinieerd worden niet betrouwbaar geëvalueerd (met name iOS/WebKit). Het paneel springt dan meteen naar zijn rest-state zonder zichtbare beweging. Een oudere consumer-site die nog niet ge-<code>composer update</code>'d is, draait nog op die kapotte @keyframes-versie.</td><td>Slidet via de Web Animations API (<code>panel.animate([...])</code> met inline keyframes in <code>lib-sheet.js</code>) i.p.v. CSS @keyframes — die loopt wél in een shadow root. Zie je het symptoom nog? Controleer of de site daadwerkelijk heeft (<code>composer update stenversonline/platform</code>) en hard-refresh zodat de gecachte <code>lib-sheet.min.js</code> wordt vervangen.</td></tr>
            <tr><td>lib-sheet doet niets: de storybook-demo geeft <code>document.getElementById(...).open is not a function</code>, <code>customElements.get('lib-sheet')</code> is leeg</td><td>lib-sheet.js zat niet in <code>cma_js_bundle()</code> (net als lib-field, lib-arrowsteps en lib-fileuploader), terwijl het commentaar boven die lijst "ALL must be included" zegt. Het element bleef een kale HTMLElement.</td><td>De vier staan in de bundel; lib-log blijft er bewust buiten (geen element, neemt console over). Guard: <code>cma/tests/JsBundleAlleWebcomponentsTest.php</code>; gedrag: <code>cypress/e2e/components/lib-sheet.cy.js</code>. Ziet een site het nog? <code>composer update</code> plus hard-refresh: de asset-versie is meegebumpt.</td></tr>
            <tr><td>lib-search-input met <code>readonly</code> is gewoon te bewerken, met wisknop</td><td>Het component kende alleen <code>disabled</code>; het attribuut readonly werd genegeerd, de storybook toonde de variant wel.</td><td>readonly zet het invoerveld op readonly, verbergt de wisknop en laten Escape en <code>clear()</code> de waarde staan (Enter geeft nog <code>search</code>). Property <code>readOnly</code> om te wisselen. Tests: <code>cma/tests/js/searchinput-readonly.test.js</code>, <code>cypress/e2e/components/lib-search-input.cy.js</code>.</td></tr>
            <tr><td>Een record dat je net in het ene formulier hebt toegevoegd, staat niet in de keuzelijst van een ander formulier, ook niet na het herladen van de pagina; na een half uur wel</td><td>De keuzelijsten (<code>form_api.php</code>, <code>action=combo</code>/<code>combos</code>/<code>checklist</code>) gingen met <code>Cache-Control: public, max-age</code> (<code>LOOKUP_CACHE_TTL</code>, standaard 1800 s) de deur uit. De browser bewaarde het antwoord in zijn HTTP-cache. Het formulier leegt na opslaan en verwijderen zijn eigen cache (<code>cmaComboCache</code>, sessionStorage), maar een HTTP-cache kan een script niet legen: de volgende aanvraag kwam gewoon weer uit die cache.</td><td>Update het platform. Keuzelijsten en checklists krijgen <code>Cache-Control: private, no-cache</code>; de cache per tabblad (<code>cmaComboCache</code>, vijf minuten, geleegd na opslaan en verwijderen) blijft. <code>LOOKUP_CACHE_TTL</code> geldt nu alleen voor de kolomdefinities. Test: <code>ComboGeenBrowsercacheTest</code>.</td></tr>
            <tr><td>Een alleen-lezen keuzelijst (<code>"readonly": true</code>) is met het kruisje leeg te maken, en na Opslaan is de waarde echt weg</td><td>Twee gaten. <code>lib-combo</code> zette het wis-kruisje en de tag-verwijderknopjes ook neer bij <code>readonly</code> en <code>disabled</code>; een klik maakte de waarde leeg en markeerde het formulier als gewijzigd. En het opslaan sloeg alleen-lezen velden alleen over als ze <code>readOnly</code> (hoofdletter) heetten, terwijl het schema en de sites <code>readonly</code> schrijven: dan werd de geposte, lege waarde gewoon weggeschreven.</td><td>Update het platform. <code>lib-combo</code> toont bij readonly/disabled geen kruisje en geen verwijderknopjes, ook als het attribuut later wordt gezet. Beide schrijfwijzen lopen via <code>JsonFormLoader::isReadonly()</code>, ook in het opslaan. Tests: <code>cma/tests/js/keuzelijst-alleenlezen.test.js</code>, <code>JsonFormServerValidationTest::testReadonlyInSchemaSchrijfwijzeNietGeschreven</code>.</td></tr>
            <tr><td><code>Call to undefined function hasValue()</code> in <code>library/classes/class_table.inc</code> (een lijst met klikbare rijen) of op Beheer &rarr; Server informatie, op elke site behalve mijnRINO</td><td><code>hasValue()</code> is een globale functie van mijnRINO, niet van het platform. Platformcode die hem aanroept werkt daar toevallig en breekt overal elders.</td><td>Update het platform: die aanroepen zijn vervangen door gewone PHP. <code>cma/tests/GeenSiteFunctiesTest.php</code> houdt platformcode vrij van functies die alleen een site definieert.</td></tr>
            <tr><td>Storybook, lib-message "Methodes": <code>Cannot read properties of null (reading 'show')</code> na close()</td><td><code>close()</code> haalt het bericht uit de DOM (zo getest en bedoeld; <code>show()</code> is voor een met <code>hidden</code> verborgen bericht). De demo zocht daarna hetzelfde element weer op.</td><td>De demo maakt het bericht bij show() opnieuw aan en meldt close() dat het al weg is; de methodetekst zegt wat close() en show() doen. Test: <code>cypress/e2e/components/lib-message.cy.js</code>.</td></tr>
            <tr><td>Logger heet <code>LibLog</code> met hoofdletter, anders dan libToast/libAlert/libConfirm</td><td>Een oudere schrijfwijze die in eigen code van een site kan staan.</td><td><code>libLog</code> is de naam (lib-log.js, cma-utils.js, preferences.php, storybook, docs). <code>LibLog</code> blijft bestaan als dun laagje dat elke aanroep doorgeeft, dus oude code valt niet om. Test: <code>cma/tests/js/liblog-naam.test.js</code> (ook: nergens in het platform nog een LibLog-aanroep).</td></tr>
            <tr><td>Storybook, sectie libLog: <code>libLog.flush is not a function</code> (ook getRequestId, isDebug)</td><td>lib-log.js zit bewust niet in de bundel en de storybook laadde het ook niet los; de sectie viel terug op de kale libLog uit library.js, die alleen log/warn/info/error kent.</td><td>storybook.php laadt lib-log.js zelf, met een absoluut pad (<code>/library/…</code>: de pagina staat in /cma/tools/, dus <code>../library/…</code> gaf een 404). Test: <code>cypress/e2e/tools/storybook-liblog.cy.js</code>.</td></tr>
            <tr><td>Een lijst met bladerknoppen: elke site tekende zijn eigen pager</td><td>De CMA-lijsten pagineren met infinite scroll in form-controller.js, en dat is niet los te gebruiken.</td><td>Gebruik <code>&lt;lib-pagination&gt;</code> (library/webcomponents): links via een href-sjabloon met <code>{page}</code> voor server-side bladeren, of het event <code>page-change</code> voor client-side; thema via CSS-variabelen. Zie de storybook. Tests: <code>cma/tests/js/pagination.test.js</code>, <code>cypress/e2e/components/lib-pagination.cy.js</code>.</td></tr>
            <tr><td>Een zijbalk naast een hoofdvlak (kerngetallen naast een kalender, filters naast een lijst) die je breder of smaller wilt maken of in één klik wilt verbergen</td><td>Elke pagina bouwde een eigen sleepbare kolom met eigen JS en CSS.</td><td>Gebruik <code>&lt;lib-splitter&gt;</code> (library/webcomponents): twee kinderen, de zijbalk met <code>data-splitter-side</code>; <code>size</code> in procenten (standaard 40), <code>min</code>/<code>max</code>, <code>side="left"</code>, <code>collapsed</code>, <code>storage-key</code> om breedte en open/dicht te onthouden (met <code>remember="collapsed"</code> alleen open/dicht), <code>stack-below</code> voor een smal scherm. Klik op de greep of het pijltje: alles of niets; verborgen blijft een strook met <code>label</code>. Event <code>lib-splitter-change</code> om een kalender of grafiek opnieuw te tekenen. Een site met een vaste kopbalk zet <code>--lib-splitter-sticky-top</code>. Zie de storybook. Test: <code>cma/tests/js/lib-splitter.test.js</code>.</td></tr>
            <tr><td>Op Opslaan geklikt vlak na het openen van een record: "Vul alle verplichte velden in: Opleiding, Deelnemer" terwijl die keuzelijsten zichtbaar een waarde hebben, en de net gemaakte keuze is weg</td><td>Een bestaand record wordt na het tonen van het formulier via <code>action=record</code> nageladen (<code>body.data-loading</code>). Neemt het formulier in dat venster al invoer aan, dan ziet de validatie de nog lege verplichte keuzelijsten en overschrijft het binnenkomende record wat er gekozen was. Hoe trager de database antwoordt, hoe groter dat venster. Op een site met een oudere platformversie gebeurt precies dat.</td><td>Update het platform. <code>#mainForm</code> geen muisinvoer aan zolang <code>body.data-loading</code> staat (<code>form.css</code>, niet in toevoegmodus), en weigert <code>saveRecord()</code> met "Het record wordt nog geladen" zolang <code>isRecordLoading()</code> waar is. Test: <code>cma/tests/js/opslaan-tijdens-laden.test.js</code>.</td></tr>
            <tr><td>Alleen een keuzelijst gewijzigd en op Opslaan geklikt: er gebeurt niets (of "Geen wijzigingen om op te slaan"), en de afterpost ziet het veld niet in <code>_changelog_flds</code></td><td>Een bestaand record wordt alleen opgeslagen als <code>getChangedFields()</code> een wijziging vindt. <code>&lt;lib-combo&gt;</code>, de kiezers en <code>&lt;lib-radio-group&gt;</code> zitten alleen in <code>new FormData(form)</code> en <code>form.elements</code> waar de browser ElementInternals heeft, en <code>buildChangelog()</code> kent hun type niet (lib-combo meldt <code>lib-combo</code>, geen <code>select-one</code>: anders leest de lus <code>.options</code>, die een combo niet heeft). Een component dat daar buiten valt, telt niet als wijziging.</td><td>De wijzigingsdetectie (<code>captureOriginalValues</code>, <code>getChangedFields</code>, <code>buildChangelog</code> in <code>form-controller.js</code>) leest deze componenten via <code>.value</code>, net als <code>collectFormData()</code>. Een nieuw waarde-component in een CMA-formulier hoort in de selector <code>CMA_VALUE_COMPONENTS</code> bovenaan dat bestand; de test <code>cma/tests/js/keuzelijst-wijziging.test.js</code> bewijst het gedrag. Ziet de browser het nog niet: update het platform (de assetversie gaat mee, zodat de nieuwe bundel wordt geladen).</td></tr>
            <tr><td>lib-sheet grab-bar niet draggable op mobiel</td><td>Hit-area van ~12px is te klein voor touch.</td><td>Bindt drag óók op het hele <code>.header</code>-element (~50px); heeft de bar zelf ook gepromoot naar ~28px hit-area.</td></tr>
            <tr><td>Knop-klik geeft geen visuele feedback</td><td>CSS <code>:active</code> styles bestaan wel, maar een korte klik laat ze nooit lang genoeg zien.</td><td>Heeft <code>.btn--clicked</code> animatie die door een document-level click handler 220ms wordt aangezet.</td></tr>
            <tr><td>Vinkjeskolom in een lijst staat uit ("Nee") terwijl het record "Ja" heeft</td><td>De lijstquery levert de kolom als tekst (<code>IIf(…,'Ja','Nee')</code>) in plaats van als Access-ja/nee (<code>-1</code>/<code>0</code>).</td><td>Elke boolean lijstcel loopt via <code>ListServiceHelper::toBool()</code>: <code>Ja</code>/<code>Yes</code>/<code>True</code>/<code>-1</code>/<code>1</code>/<code>true</code> is aan, <code>Nee</code>/<code>No</code>/<code>False</code>/<code>0</code>/<code>false</code>/<code>null</code>/leeg is uit.</td></tr>
            <tr><td><code>form_api.php?action=subforms&amp;indices=0</code> antwoordt <code>indices parameter is verplicht</code></td><td>Index <code>0</code> (het eerste subformulier) werd als "leeg" weggefilterd.</td><td><code>ListServiceHelper::parseIndexList()</code> houdt <code>0</code> vast; lege, negatieve en niet-numerieke stukken vallen weg.</td></tr>
            <tr><td>Afterpost-pagina (<code>afterPostUrl</code>) krijgt een keuzelijstveld (bijv. <code>fkOpleiding</code>) leeg binnen, alleen <code>&lt;veld&gt;__label</code> is gevuld</td><td><code>lib-combo</code> is niet form-associated en zit dus niet in <code>new FormData(form)</code>; datum-/tijdkiezers en radiogroepen alleen waar de browser ElementInternals heeft.</td><td><code>afterPostFormData()</code> in <code>form-controller.js</code> zet de waarde van elk value-component in de post, zoals bij het opslaan, ook in de momentopname bij verwijderen.</td></tr>
        </tbody>
    </table>

    <h2>Lijst-paginering (infinite scroll)</h2>
    <p class="docs-meta">De JSON-form lijst laadt bij >500 rijen de eerste pagina server-side en haalt de rest op de achtergrond op in batches van 500 (keyset-paginering op het unieke id-veld), tot <code>LIST_PREFETCH_MAX_ROWS</code> rijen (Systeeminstellingen → Lijsten, standaard 1000); wat daarboven zit laadt bij doorscrollen. Die grens is geen luxe: elke bijgeladen stap kost meer dan de vorige, want de rijtelling en de kolomfilters lopen over de hele tabel. Gemeten op een lijst van 53.000 rijen: na 45 seconden 6.400 rijen, 200.000 DOM-knopen en 40 seconden geblokkeerde hoofdthread, en het zou zes minuten zijn doorgegaan. Om dezelfde reden herbouwt het achtergrond-laden de kolomfilters niet per stap maar één keer aan het eind (<code>CmaInfiniteScroll.refreshFilters()</code>); een scroll-stap herbouwt ze wel meteen. Dat herbouwen is <code>refresh()</code> van de omringende <code>&lt;lib-table&gt;</code>: die verzamelt de rijen en filterkeuzes opnieuw en past de actieve (bewaarde) filters toe, zodat een uitgevinkte waarde ook nageladen rijen verbergt en het filtermenu de waarden van alle geladen rijen kent. Omdat <code>refresh()</code> de kolomkoppen opnieuw opbouwt, zet hij ook het exportmenu in de eerste kolom terug en meldt hij daarna opnieuw <code>lib-table-ready</code>; daarop hangt de lijst zijn kolombreedte-grepen weer aan. Access kent geen <code>LIMIT/OFFSET</code>, alleen <code>TOP</code> — daarom keyset (<code>WHERE [id] &gt; lastId ORDER BY [id]</code>) i.p.v. een offset-lus; dát is de reden dat het "gewoon een <code>while(recordsLeft)</code>-lus" al is (<code>_autoPrefetchRows()</code>) maar niet op offset kan draaien. De teller in de toolbar (<code>records 1-N van M</code>, met suffix <code>(laden…)</code> zolang <code>hasMore</code>) is puur een voortgangsindicator: is alles binnen, dan verdwijnt hij. Kern: <code>CmaInfiniteScroll</code> in <code>cma/assets/js/table-preferences.js</code>, aangedreven door <code>_autoPrefetchRows()</code> in <code>cma/assets/js/form-controller.js</code>.</p>
    <p class="docs-meta">Twee afspraken houden dit heel. <span class="cma-tool__strong">Eén element scrollt</span>: welk dat is vraagt <code>getListScrollContainer()</code> aan de DOM (de eerste voorouder met een scrollende <code>overflow-y</code>), niet aan de DOM-positie — zowel de scroll-listener als de "past deze lijst op het scherm?"-vraag van de teller gebruiken dat ene antwoord, zodat ze niet uiteen kunnen lopen. <span class="cma-tool__strong">Eén eigenaar van de teller</span>: het blad bepaalt of <code>#recordCount</code> getoond wordt (de klasse <code>table-mode-only</code>, per modus), JavaScript schrijft alleen de tekst via <code>CMA.utils.setRecordCount()</code> — en niets te melden is een lege tekst, niet een verborgen element. <span class="cma-tool__strong">Bij een kolomfilter is de teller leeg</span>: zo'n filter werkt alleen op de rijen die al geladen zijn, dus een telling van de hele lijst zegt dan niets, en de trechter in de kolomkop laat al zien dat er gefilterd wordt. <code>setRecordCount()</code> vraagt dat aan de DOM (<code>CMA.utils.listHasColumnFilter()</code>: een <code>.dropdown-filter-icon.active</code> in <code>#listContent</code>), zodat ook een batch die op de achtergrond binnenkomt de teller niet terugzet. <code>&lt;lib-table&gt;</code> meldt <code>column-filter-change</code> (<code>detail.active</code>) als de tabel van ongefilterd naar gefilterd gaat of terug; gaat het laatste filter uit, dan schrijft de scroller van de tabel (of anders de controller) de teller opnieuw.</p>
    <div class="docs-callout docs-callout--warn"><span class="cma-tool__strong">Let op bij het diagnosticeren:</span> een blijvende <code>(laden…)</code> is <span class="cma-tool__em">niet</span> per definitie client-side — kijk ook naar de query. Keyset op het unieke id <span class="cma-tool__em">slaat</span> nooit een record over (elk distinct id komt precies één keer langs), maar een <span class="cma-tool__strong">één-op-veel JOIN</span> in de <code>listQuery</code> laat het resultaat méér fysieke rijen per record bevatten. <code>totalCount</code> was een kale <code>SELECT COUNT(*)</code> over die join (telt de opgeblazen rijen), terwijl de tabel — en de client-dedup — één rij per id toont. Zo blijft de teller hangen op bv. <code>records 1-1800 van 1806</code>: 1800 getoonde records halen de opgeblazen 1806 nooit. Geen dataverlies — puur een verkeerde noemer.</div>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-340">Symptoom</th><th>Oorzaak</th><th>Fix</th></tr></thead>
        <tbody>
            <tr><td>Teller blijft hangen op <code>records 1-N van M (laden…)</code>, een paar rijen onder het totaal (bv. 1-1800 van 1809), op desktop</td><td>Twee losse oorzaken met hetzelfde symptoom. (1) De teller wordt gezet vanuit de DOM in plaats van uit <code>currentCount</code> (de opgetelde appends). Een <code>tr</code>-telling wijkt legitiem af (group-header-rijen bij <code>hasGrouping</code>, een <code>.nodata</code>-rij), waardoor de teller onder het echte totaal blijft en te vroeg bevriest. (2) Een batch-request die blijft hangen (gestalde TCP, trage Access-query op de laatste pagina) zonder timeout: de promise resolvet nooit, <code>isLoading</code> blijft <code>true</code> en de prefetch-lus parkeert op <code>await load()</code>. Een hangende fetch gooit niets, dus geen enkel <code>hasMore</code>-vangnet vuurt. Dat verklaart waarom het af en toe gebeurt.</td><td>Update het platform. <code>currentCount</code> is de enige bron van de teller; <code>verifyDomRowCount()</code> is puur diagnostisch: het telt <code>tr[data-id]</code> en logt een afwijking, maar overschrijft niets. <code>loadMoreRows()</code> heeft een 20s <code>AbortController</code>-timeout: een hangende request wordt een gewone mislukte poging voor de retry-machinerie (4 pogingen, dan <code>hasMore=false</code>), zodat de teller tot rust komt in plaats van eeuwig te laden.</td></tr>
            <tr><td>Teller op mobiel bereikt het totaal nooit — stopt op 1-200 / 1-400 van M en beweegt niet meer</td><td>Twee <code>CmaInfiniteScroll</code>-instances op hetzelfde <code>#listTable</code> (een <code>FormController</code> die bij navigatie niet wordt afgebroken). Ze racen; de verliezer krijgt enkel-duplicaat-batches, raakt de all-duplicate-stop (<code>uniqueRows === 0 → hasMore=false</code>) en stopt vroeg.</td><td>één scroller per tabel-element — de constructor vernietigt een al-geregistreerde <code>table._cmaScroller</code> en registreert zichzelf; <code>destroy()</code> deregistreert. Zo kan er nooit een tweede scroller op dezelfde tabel meelezen.</td></tr>
            <tr><td>Teller blijft hangen een paar rijen onder het totaal (bv. <code>1-1800 van 1806</code>) — ook ná alle client-fixes, op elke omgeving</td><td>De <span class="cma-tool__strong">server</span>, niet de client. De <code>listQuery</code> heeft een één-op-veel JOIN, dus het resultaat bevat dubbele-id-rijen. Een <code>COUNT(*)</code> over die join telt de opgeblazen rijen (1806), terwijl server- en client-dedup één rij per id tonen (1800 records). De teller kan die noemer nooit halen, dus <code>(laden…)</code> blijft staan. Geen enkele client-side maatregel kan dit raken.</td><td><code>JsonFormService::getTableHtml</code> dedupt de gerenderde rijen per id (geen dubbele <code>&lt;tr&gt;</code> in de DOM) én telt <code>totalCount</code> als <span class="cma-tool__strong">DISTINCT id</span> zodra de query een JOIN heeft (Access mist <code>COUNT(DISTINCT)</code>, dus <code>COUNT(*)</code> over een <code>SELECT DISTINCT [id]</code>-subquery). De keyset-cursor (<code>lastId</code>) blijft de ruwe laatste rij, dus paginering loopt gewoon door. Zo is de noemer gelijk aan het aantal getoonde records en verdwijnt de teller bij voltooiing. Regressietest: <code>ListTableRenderTest::testJoinDuplicateRowsAreDedupedAndTotalIsDistinct</code>.</td></tr>
            <tr><td>Teller bevriest onder het totaal (bv. <code>1-1400 van 1423 (laden…)</code>) na zoeken, filteren of navigeren naar een ander formulier, met een console-error <code>[Infinite Scroll] Pagination stopped at X/M</code> waarvan de getallen (en soms de formuliernaam) niet kloppen met wat de teller toont</td><td>Een scroller waarvan de eigen tabel uit de DOM verdween (lijst opnieuw gerenderd) die <span class="cma-tool__em">adopteert</span> <code>document.getElementById('listTable')</code> — een tabel die al een eigen verse scroller heeft. Dat omzeilt de constructor-guard die twee scrollers op dezelfde tabel moet voorkomen: twee prefetch-lussen vlechten door één tbody met gedeelde dedup-set, elk telt alleen z'n eigen appends. De gedeelde <code>#recordCount</code> toont de laatste schrijver (bevroren onder het totaal), en de stale scroller — wiens batches volledig wegdedupen — gooit de pagination-stopped-error met tellers van een lijst die al van het scherm is (na in-page formulier-navigatie zelfs met de vorige formuliernaam, en potentieel met rijen van het verkeerde formulier in de tabel).</td><td>Update het platform. Een scroller waarvan de tabel uit de DOM is, adopteert niets maar trekt zich terug — <code>_retireIfStale()</code> (destroy) draait vóór elke fetch én na de await; <code>destroyed</code> onderdrukt de misleidende throw. Alleen de geregistreerde eigenaar (<code>table._cmaScroller</code>) mag <code>#recordCount</code> schrijven, en <code>_autoPrefetchRows()</code> schrijft geen teller namens een destroyed scroller.</td></tr>
            <tr><td>Console-<span class="cma-tool__em">error</span> (unhandledrejection, foutpaneel, serverrapport) <code>[Infinite Scroll] Pagination stopped at 2144/2304 — 160 record(s) not loaded (last id 2392, form logins)</code>, terwijl de teller eerlijk <code>1-2144 van 2304</code> toont en de lijst gewoon bruikbaar is</td><td>Niet de paginering maar de <span class="cma-tool__strong">ernst</span> van de melding. Gooit <code>load()</code> een Error zodra de paginering eindigt onder het bekende totaal, dan wordt een korte stop als fout gemeld. Maar zo'n stop is geen fout: de tellerstand vertelt al wat er ontbreekt, en de gebruiker kan verder.</td><td>Update het platform: het is een <code>cmaLog.warn</code> met dezelfde tekst en tellerstand, geen Error. Hij zwijgt bij een onderbreking (pagina verlaten, tabel uit de DOM) omdat de tellerstand dan niets zegt. Test: <code>cma/tests/js/infinitescroll-onderbroken.test.js</code>.</td></tr>
            <tr><td>Teller bevriest exact op een batch-grens (bv. <code>records 1-2000 van 2174 (laden…)</code>, 2000 = 4×500) en beweegt nooit meer — geen console-error, en ook scrollen naar beneden laadt niets bij</td><td>Eén promise die nooit settlet, brickt de hele pijplijn: <code>load()</code> wacht op de <code>loadMore</code>-callback; settlet die nooit (gestalde fetch wiens 20s-aborttimer verloren ging — systeemslaap of tab-freeze midden in een request), dan blijven <code>isLoading</code> én <code>paused</code> eeuwig <code>true</code>. De prefetch-lus parkeert op zijn <code>await</code>, en <code>onScroll</code> keert op beide flags vroegtijdig terug — zelfs handmatig scrollen kan niets meer starten. Een hangende promise gooit niets, dus geen enkel <code>hasMore</code>-vangnet of error-report vuurt. Zelfde effect als een synchrone throw tussen <code>isLoading=true</code> en het <code>try</code>-blok.</td><td>Update het platform. <code>_loadWithStallGuard()</code> in <code>CmaInfiniteScroll</code> racet elke <code>loadMore</code>-aanroep tegen een 30s-timer (bewust boven de interne 20s-abort van <code>loadMoreRows</code>, dus hij vuurt alleen als dat mechanisme al faalde). Verliest de callback, dan wordt dat dezelfde retriable failure die de bestaande retry-machinerie afhandelt: een transiënte stall (slaap/resume) herstelt vanzelf en laadt door tot het totaal; een blijvende stall stopt na 4 pogingen luid via de pagination-stopped-error. <code>showLoading()</code> staat binnen het <code>try</code>-blok, zodat een synchrone throw daar <code>isLoading</code> niet vast kan zetten.</td></tr>
            <tr><td>Een grote lijst (duizenden rijen) blokkeert de browser minutenlang na het openen; scrollen en klikken reageren pas na lange tijd</td><td>Het achtergrond-laden haalt álle rijen op, en elke stap wordt trager dan de vorige (rijtelling en kolomfilter-herbouw over de hele tabel).</td><td><code>LIST_PREFETCH_MAX_ROWS</code> begrenst het achtergrond-laden (standaard 1000 rijen; 0 = nooit op de achtergrond), daarna laadt scrollen verder. Staat de grens hoger, zet hem terug.</td></tr>
            <tr><td>Teller blijft staan op <code>records 1-N van M (laden…)</code> terwijl de lijst wél compleet is: alle regels staan in de tabel, <code>currentCount === totalCount</code> en <code>hasMore</code> is <code>false</code></td><td>Niet de paginering maar de weergave. <code>#recordCount</code> draagt de klasse <code>table-mode-only</code>, en die is in <span class="cma-tool__strong">beide</span> richtingen met <code>!important</code> gestyled (verborgen buiten tabelmodus, getoond erbinnen). Een inline <code>style.display</code> uit JavaScript komt daar nooit doorheen — het "verbergen" verborg dus niets. En omdat juist die tak de enige was die de tekst niet herschreef, bleef de regel van de vórige batch staan. Zo leest een lijst die keurig doorlaadt als een lijst die halverwege stopt, en wijst elk onderzoek de verkeerde kant op (naar de scroller, terwijl die zijn werk deed).</td><td>Eén eigenaar: het blad toont het element per modus, JavaScript schrijft alleen de tekst. <code>CMA.utils.setRecordCount()</code> is de enige schrijver en zet een <span class="cma-tool__strong">lege tekst</span> wanneer er niets te melden is; nergens wordt de teller nog via <code>style.display</code> gestuurd, en de span wordt zonder inline <code>display</code> gerenderd. Regressietests: <code>cma/tests/js/recordteller.test.js</code> (inclusief een bronscan die de tweede eigenaar niet laat terugkomen) en <code>cma/cypress/e2e/forms/oneindig-scrollen.cy.js</code>.</td></tr>
            <tr><td>Kolomfilter (bijv. "alleen opleidingscode X") laat rijen die later in de lijst zijn bijgeladen toch zien, en het filtermenu kent hun waarden niet</td><td><code>&lt;lib-table&gt;</code> verzamelt rijen en filterkeuzes uit het eerste blok; zonder herbouw na het bijladen gelden de filters alleen voor dat blok.</td><td><code>CmaInfiniteScroll.refreshFilters()</code> roept na het bijladen <code>refresh()</code> van de omringende <code>&lt;lib-table&gt;</code> aan. Update het platform en leeg de browsercache als het nog voorkomt.</td></tr>
            <tr><td>Een kolomfilter biedt geen aanvinkbare waarden, alleen een zoekveld</td><td>Een kolom met meer verschillende waarden dan <code>TABLE_FILTER_MAX_CHECKBOXES</code> (Systeeminstellingen, standaard 30) krijgt een vrij tekstveld in plaats van vinkjes. Het aantal rijen speelt geen rol: een lange lijst houdt vinkjes voor een kolom met weinig waarden, zoals ja/nee.</td><td>Verhoog <code>TABLE_FILTER_MAX_CHECKBOXES</code> als een kolom met iets meer waarden toch vinkjes moet krijgen. In continue modus (<code>data-continuous</code>) is er bewust geen client-side filter.</td></tr>
            <tr><td>Het exportmenu (de drie puntjes in de eerste kolomkop) verschijnt en verdwijnt dan uit de DOM; ook de kolombreedte-grepen zijn weg</td><td>Na het achtergrond-laden bouwt <code>refresh()</code> van <code>&lt;lib-table&gt;</code> de kolomkoppen opnieuw op (<code>th.innerHTML</code>). Wat daar op de kop was gezet, zoals het exportmenu en de grepen, verdwijnt mee als het niet opnieuw wordt aangebracht.</td><td><code>refresh()</code> bouwt het exportmenu opnieuw op en meldt <code>lib-table-ready</code>; de lijst hangt de grepen bij elk <code>lib-table-ready</code> terug. Update het platform en leeg de browsercache als het nog voorkomt.</td></tr>
        </tbody>
    </table>

    <h2>Rapporten</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-300">Symptoom</th><th>Oorzaak</th><th>Fix</th></tr></thead>
        <tbody>
            <tr><td>Een rapport heeft geen Excel/CSV/Word-knoppen en toont "Exporteren is uitgeschakeld: dit rapport heeft subrapporten"; <code>?export=excel</code> geeft "Export niet mogelijk"</td><td>Bewust. <code>ExcelExportRS</code> en <code>WordExportRS</code> in <code>reportdetails.php</code> schrijven alleen de hoofdrijen; een export van een rapport met subrapporten zou de subrapportgegevens stil missen.</td><td>Afdrukken, of de subrapporten als eigen rapport exporteren. Wil je ze wél in één bestand, dan moeten beide exporters de subrijen per hoofdrij gaan schrijven.</td></tr>
        </tbody>
    </table>

    <h2>Content blocks (blockedit)</h2>
    <p>Veldtypes van een bloktemplate in <code>contentblocks.json</code>: <code>text</code>, <code>longtext</code>, <code>url</code>, <code>date</code>, <code>boolean</code>, <code>switch</code> (met <code>options</code>), <code>image</code>, <code>file</code>, <code>array</code> en <code>scorm</code>. Een <code>scorm</code>-veld kiest een pakket via de site-picker <code>/mod/scorm/picker.php?mode=block</code> (die stuurt <code>{source:'mr-scorm-picker', pkg:{id,name}}</code> via postMessage) en bewaart het pakket-id; een leeg <code>scorm_titel</code>-veld in hetzelfde blok krijgt de pakketnaam. Een variabele met <code>"default"</code> krijgt die waarde in een nieuw blok. Elke <code>[variabele]</code> in de <code>html</code> van de template wordt vervangen, ook als hij er meer dan eens in staat; zonder waarde wordt het een lege string.</p>
    <p>De bloklijst is de platformlijst <code>/cma/assets/contentblocks/contentblocks.json</code>, aangevuld met de site-lijst <code>/assets/contentblocks/contentblocks.json</code> (site-root): een site-blok met hetzelfde <code>id</code> vervangt het platformblok, een nieuw <code>id</code> komt erbij. Ontbreekt de site-lijst of is hij onbruikbaar, dan blijft het bij de platformlijst. Voor SCORM-links in een gewone teksteditor is er de CKEditor-plugin <code>scorm</code> (<code>cma/ckeditor/plugins/scorm</code>, aan te zetten via <code>extraPlugins</code>); kiest de gebruiker in de picker "Zonder voortgang", dan krijgt de link <code>data-scorm-preview="1"</code>.</p>
    <p class="docs-meta">Het content-block veld (<code>&lt;div class="blockedit"&gt;</code> rond een <code>data-allow-html</code> textarea, aangestuurd door <code>cma/assets/js/blockedit.js</code>) rendert per blok een CKEditor. Hetzelfde veld is tegelijk een CKEditor-instance én de serialisatie-sink — die dubbele eigenaarschap is de bron van de meeste content-verlies-symptomen. Blockedit hookt zelf het submit-event (én programmatic <code>form.submit()</code>) van het formulier rond een <code>.blockedit</code> container en oogst de blokken vlak vóór verzending — host-pagina's hoeven <code>blockedit_collect_htmls()</code> niet meer zelf aan te roepen, maar mogen dat blijven doen (de aanroep is idempotent).</p>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-340">Symptoom</th><th>Oorzaak</th><th>Fix</th></tr></thead>
        <tbody>
            <tr><td>Blok verslepen (drag-drop) maakt het rich-text veld leeg</td><td><code>blockedit_init_dragdrop</code> zocht bij dragstart <code>CKEDITOR.instances["cke_&lt;naam&gt;"]</code> (de id van de <code>.cke</code> container i.p.v. de textarea-id), dus <code>updateElement()</code> gooide een (ingeslikte) fout en de editor-inhoud werd nooit naar de textarea geflusht. De DOM-move blankt vervolgens de iframe-editor en dragend's <code>destroy()</code> (zonder arg → roept updateElement) schreef die lege inhoud terug.</td><td>dragstart stript de <code>cke_</code>-prefix zodat de flush wél draait, en dragend gebruikt <code>destroy(true)</code> (noUpdate) zodat de geblankte editor de zojuist geflushte textarea niet overschrijft. De up/down-knoppen (<code>blockedit_save_ckeditor_states</code>) waren al correct.</td></tr>
            <tr><td>Nieuw blok toevoegen: de CKEditor verschijnt niet</td><td>De editor van een nieuw blok wordt uitgesteld in <code>pendingCKEditors</code> zolang het accordeon nog niet <code>.opened</code> is, en pas aangemaakt via <code>blockedit_process_pending_ckeditors</code> (150ms setTimeout). Die queue maakt zichzelf synchroon leeg en vult 150ms later weer aan, waardoor een net-geopende editor uit de handshake kon vallen.</td><td><code>blockedit_click</code> maakt de editor(s) van het zojuist geopende blok direct aan (idempotent via de <code>'exists'</code>-check in <code>blockedit_createCKEditor</code>), naast de bestaande queue.</td></tr>
            <tr><td>Array "+"-knop: de CKEditor van het nieuwe array-element verschijnt niet (pas na opslaan + opnieuw ophalen)</td><td>Zelfde defer/handshake-oorzaak als de "nieuw blok"-rij hierboven, maar via een ander pad: <code>blockedit_array_add_array_element</code> voegde het array-element toe en riep enkel <code>blockedit_create_htmls()</code>. Een uitgestelde/uit-de-queue-gevallen editor werd daardoor nooit aangemaakt tot een save+reload het veld vers rendert. Die fix zat alleen in <code>blockedit_click</code> (het top-level-blok-pad), niet in de array-"+".</td><td><code>blockedit_array_add_array_element</code> doet nu dezelfde directe (re)create — <code>blockedit_process_pending_ckeditors()</code> + een korte-delay loop over de textareas in de array-container, idempotent via de <code>'exists'</code>-check.</td></tr>
            <tr><td>Content-block veld wordt leeg opgeslagen / edits verdwijnen</td><td><code>blockedit_collect_htmls</code> schrijft het veld alleen als de serialisatie niet leeg is (<code>cTotalHTML != ""</code>) en doet niets als <code>contentblocks.json</code> nog niet geladen is. Na een record-switch / <code>clearForm</code> (<code>setData('')</code> + <code>blockedit_clear</code>) zonder dat de blokken herbouwd zijn, produceert collect <code>""</code>, slaat de schrijfactie over en wordt een lege waarde opgeslagen.</td><td><code>blockedit_collect_htmls</code> houdt per veld een laatst-bekende-goede snapshot bij (<code>blockedit_lastGood</code>, getagd met het record-id). Produceert collect leeg terwijl er géén blokken gerenderd zijn (<code>.blockedit_block</code> count 0 — gewist/nog niet herbouwd) én het veld leeg is, dan herstelt het de snapshot i.p.v. leeg op te slaan. De record-id-guard zorgt dat een nieuw record (id <code>null</code>) nooit de inhoud van een vorig record erft. (Bewust niet "harvesten in <code>blockedit_clear</code>": <code>newRecord()</code> roept <code>clearForm()</code> zonder <code>populateForm</code>, dus harvesten zou oude inhoud naar het nieuwe record lekken.) De gated <code>[BlockEdit][LOSS-RISK]</code> tripwire-logging blijft en meldt nu "prevented empty save".</td></tr>
            <tr><td>Nieuw blok toevoegen: editor blijft een lege div</td><td>Twee gaten in <code>blockedit_createCKEditor</code>. (1) <code>CKEDITOR.replace()</code> registreert de instance synchroon, vóór de asynchrone skin/iframe-build; draait die build in een verborgen of nog-animerende container (CKEditor 4.5.7 kent geen hidden-element handling), dan blijft er een geregistreerde maar lege editor achter. De <code>'exists'</code>-check zag zo'n instance als gezond, waardoor elke latere create-poging (queue, directe passes, retries) een no-op werd — de blank div was permanent. (2) De defer-check keek alleen naar de <code>.opened</code>-class van het accordeon, niet naar echte zichtbaarheid: een verborgen ancestor (tab, dialog, form-load) passeerde de check. Daarnaast maakten de array-pijltjes (innerHTML-swap) de iframe-editor kapot terwijl de instance geregistreerd bleef — zelfde blanco resultaat.</td><td><code>blockedit_createCKEditor</code> is self-healing — de <code>'exists'</code>-check valideert nu dat de editor-chrome bestaat én aan het document hangt (anders destroy + recreate), defer gebeurt op echte zichtbaarheid (<code>offsetParent === null</code>), en een ready-watchdog vernietigt en herbouwt een instance die 1s na aanmaak nog niet <code>'ready'</code> is (max 2 retries, daarna blijft de ruwe textarea bruikbaar). <code>blockedit_click</code> maakt editors aan vanuit de <code>show(100)</code>-completion callback i.p.v. een parallelle timer en wist de inline display die jQuery 1.9 achterlaat. De array-pijltjes verplaatsen nu DOM-nodes met flush/destroy/recreate i.p.v. innerHTML-swap, en verwijder-paden (<code>blockedit_clear</code>, blok- en array-delete) ruimen hun CKEditor-instances op.</td></tr>
            <tr><td>Een tweede of latere HTML-editor op dezelfde pagina blijft leeg (geen iframe, status <code>'unloaded'</code>); de eerste editor werkt wel. Geldt voor elke editor die later wordt aangemaakt: <code>cma-htmledit</code>, blockedit, het draaiboek van een consumer-app.</td><td>Een plugin met een eigen <code>lang</code>-lijst in <code>CKEDITOR.plugins.add</code> laat CKEditor bij elke nieuwe editor nagaan of de plugin teksten heeft voor de taal. Registreert het taalbestand van die plugin zich onder een andere naam (<code>setLang('maximize', …)</code> in <code>myMaximize</code>), dan heeft de plugin nooit teksten. De eerste editor laadt het bestand en gaat door; een volgende blijft na <code>langLoaded</code> wachten en komt nooit bij <code>pluginsLoaded</code>.</td><td>Een eigen plugin krijgt geen <code>lang</code>-lijst als hij teksten uit de kern gebruikt (<code>editor.lang.maximize</code>, <code>editor.lang.removeformat</code>); zo staan <code>myMaximize</code> en <code>myRemoveFormat</code> er nu in. Heeft een plugin wel eigen teksten, dan moet <code>setLang</code> exact de pluginnaam gebruiken.</td></tr>
            <tr><td>Op een pagina buiten de CMA wordt <code>cma-htmledit</code> nooit klaar; in de console <code>[cma-htmledit] cma-editor.js is niet geladen</code>.</td><td>Het component zet de opmaak en de werkbalk met <code>CMA.editorOpmaak</code> en <code>CMA.editorWerkbalk</code> uit <code>cma-editor.js</code>. In de CMA staat dat bestand in de bundel; een andere pagina laadt het niet vanzelf.</td><td>Laad <code>/cma/assets/js/cma-editor.js</code> vóór <code>cma-htmledit.js</code>, na <code>ckeditor.js</code>.</td></tr>
            <tr><td>Veld is onzichtbaar én onbewerkbaar; opslaan bewaart steeds de oude waarde (console: 500/404 op <code>contentblocks.json</code>, of een 200 met ongeldige JSON)</td><td>De bloktemplates (<code>contentblocks.json</code>) konden niet geladen worden, dus blockedit rendert geen blokken en <code>blockedit_collect_htmls</code> serialiseert bewust niets (de loss-prevention bewaart dan de oude veldwaarde i.p.v. leeg op te slaan). De hoofdveld-editor is door CSS tot 0px ingeklapt, dus de operator ziet niets en kan niets bewerken.</td><td>loader probeert meerdere locaties (<code>/cma/assets/contentblocks/contentblocks.json</code>, dan <code>/cma_contentblocks.json</code> voor oudere CMA's). Bij een 200-respons met onbruikbare JSON: falen álle locaties, dan degradeert het veld naar gewone bewerking — de hoofdveld-editor wordt uitgeklapt (of de ruwe textarea getoond) zodat inhoud zichtbaar en bewerkbaar blijft. De échte fix is altijd server-side: controleer waarom de JSON-URL faalt (rewrite-rule, rechten, ontbrekend bestand).</td></tr>
            <tr><td>Opslaan bewaart altijd de oude veldwaarde, zonder zichtbare fout</td><td>In <code>blockedit_collect_htmls</code> stond een niet-gedeclareerde toewijzing (<code>cSpecifier = …</code>). Het bestand draait in strict mode, dus dit gooide een <code>ReferenceError</code> bij het éérste getypte blok — de hele harvest stierf en het veld behield zijn oude waarde. De exception wordt door form-controller's try/catch opgevangen en alleen als warning gelogd, waardoor het stil blijft; bij een directe aanroep verdwijnt hij in de submit-flow.</td><td><code>var cSpecifier</code> gedeclareerd. Daarnaast: serialisatie per blok in try/catch met <code>cmaLog.error</code> (één kapot blok doodt niet langer de hele save), onbekende bloktypes worden gemeld en overgeslagen i.p.v. te crashen, en <code>cTotalHTML</code> wordt per veld gereset (zonder die reset lekt veld A's inhoud naar veld B op pagina's met meerdere blockedit-velden).</td></tr>
        </tbody>
    </table>

    <h2>File-browser wizard</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-340">Symptoom</th><th>Oorzaak</th><th>Fix</th></tr></thead>
        <tbody>
            <tr><td>Upload met zelfde extensie als geselecteerd bestand vraagt niet "overschrijven?"</td><td>Feature bestond nog niet.</td><td>Vraagt "Ja, overschrijf bestand" / "Nee, plaats ernaast" wanneer een single-file upload dezelfde extensie heeft.</td></tr>
        </tbody>
    </table>

    <div class="seealso">
        Zie ook: alle topics hebben eigen "Troubleshooting" subsecties voor onderwerp-specifieke issues. Deze pagina is de cross-cutting catalog.
    </div>
    <?php
}

function render_doc_sso(): void
{
    ?>
    <h1>SSO-configuratie</h1>
    <p class="docs-meta">Inloggen op de CMA via een identity provider (OpenID Connect, authorization code met PKCE). Klasse: <code>Cma\Services\SsoService</code>; pagina's <code>cma/sso_login.php</code> en <code>cma/sso_callback.php</code>.</p>

    <h2>Instellingen</h2>
    <p>Beheerstools → Systeeminstellingen, groep <span class="cma-tool__strong">SSO</span>. Oudere sleutels in <code>app.php</code> (<code>cma_sso_enabled</code>, <code>sso_idp_url</code>, …) gelden alleen als de variabele niet gezet is.</p>
    <table class="listtable">
        <thead><tr class="listheader"><th>Variabele</th><th>Standaard</th><th>Betekenis</th></tr></thead>
        <tbody>
        <?php foreach (\App\Library\Settings::definitions() as $key => $def):
            if (($def['group'] ?? '') !== 'sso') continue;
            $standaard = is_bool($def['default']) ? ($def['default'] ? 'aan' : 'uit') : (string) $def['default'];
        ?>
            <tr>
                <td><code><?= htmlspecialchars($def['env']) ?></code></td>
                <td><?= $standaard === '' ? '<span class="cma-tool__em">leeg</span>' : '<code>' . htmlspecialchars($standaard) . '</code>' ?></td>
                <td><?= htmlspecialchars($def['label']) ?> — <?= htmlspecialchars($def['hint'] ?? '') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p><code>CMA_SSO_FORCE</code> en <code>CMA_SSO_CALLBACK_URL</code> gelden alleen voor de CMA. Een front-end met eigen SSO heeft zijn eigen schakelaar en zijn eigen <code>SSO_CALLBACK_URL</code>, zodat de twee elkaars callback niet overschrijven.</p>

    <h2>Bij de identity provider registreren</h2>
    <ul>
        <li><span class="cma-tool__strong">Redirect-URI</span>: de basis-URL van de site plus <code>CMA_SSO_CALLBACK_URL</code>, standaard <code>https://&lt;site&gt;/cma/sso_callback.php</code>. Die moet exact overeenkomen met wat de CMA meestuurt. Een voorloop-slash in het callback-pad maakt niet uit.</li>
        <li>De basis-URL komt uit <code>SSO_CLIENT_BASE_URL</code>. Is die leeg, of wijst hij naar een andere host dan het huidige verzoek (een geconfigureerde productie-URL op een testserver), dan leidt de CMA hem af uit het verzoek (<code>HTTPS</code> en <code>HTTP_HOST</code>). Achter een reverse proxy vul je hem dus in.</li>
        <li><span class="cma-tool__strong">PKCE</span> is altijd aan: de CMA stuurt een <code>code_challenge</code> (S256) mee bij de autorisatie en de bijbehorende <code>code_verifier</code> bij het token-verzoek. Een IdP die PKCE eist werkt dus zonder extra instelling; een IdP die het niet kent negeert de parameters.</li>
        <li>Scope minimaal <code>openid</code>; vraag <code>email</code> erbij als de IdP het e-mailadres anders niet in het token zet (zie hieronder).</li>
    </ul>

    <h2>Wie er inlogt</h2>
    <p>Na de callback leest de CMA de identiteiten uit het ID-token, in deze volgorde: <code>sub</code>, <code>email</code>, <code>preferred_username</code>, <code>upn</code>. Voor elk zoekt hij een CMA-gebruiker waarvan het e-mailadres of de loginnaam daaraan gelijk is (hoofdletters tellen niet). De eerste die past logt in. <code>sub</code> is niet bij elke IdP een e-mailadres; dan vindt de claim <code>email</code> de gebruiker alsnog.</p>
    <p>Past er geen, dan toont het inlogscherm welk account de IdP doorgaf en wat de oplossing is: bij Gebruikers het e-mailadres of de loginnaam van de gebruiker gelijkzetten, of de IdP het e-mailadres laten meesturen. Een SSO-gebruiker moet dus al als CMA-gebruiker bestaan; SSO maakt geen gebruikers aan.</p>
    <p>Het ID-token komt rechtstreeks van het token-endpoint, server naar server; de CMA controleert <code>state</code> (tegen CSRF), <code>nonce</code> en de vervaltijd <code>exp</code>, niet de handtekening. Zet <code>SSO_IDP_URL</code> daarom altijd op <code>https://</code>.</p>

    <h2>SSO verplicht</h2>
    <p>Met <code>CMA_SSO_FORCE</code> aan (en <code>SSO_ENABLED</code> aan) heeft de CMA geen wachtwoordlogin:</p>
    <ul>
        <li>Wie niet is ingelogd, gaat vanaf <code>login.php</code> meteen naar de IdP. Het inlogscherm toont alleen nog een foutmelding (als er een is) en de SSO-knop; geen naam/wachtwoord, geen "wachtwoord vergeten". Een gepost wachtwoordformulier wordt genegeerd.</li>
        <li><span class="cma-tool__strong">Uitloggen</span> zet de cookie <code>cma_sso_uitgelogd</code>. De eerstvolgende SSO-login gaat dan met <code>prompt=login</code>, zodat de nog lopende IdP-sessie je niet direct weer inlogt. Dat geldt één keer: daarna is de markering op, en bij een geslaagde SSO-login verdwijnt hij ook.</li>
        <li>Komt er een SSO-fout terug, dan blijft de CMA op het inlogscherm met die melding in plaats van opnieuw naar de IdP te sturen, anders zou dat een lus worden.</li>
        <li>Het formulier Gebruikers heeft dan geen veld Wachtwoord (<code>hiddenWhen</code>: <code>setting.sso_enabled == true &amp;&amp; setting.sso_force == true</code>); een gepost wachtwoord wordt weggegooid. Met SSO als keuze (niet verplicht) staat het veld er wel en is het niet verplicht: een gebruiker kan een wachtwoord hebben, of alleen via de SSO inloggen. Zonder SSO is het verplicht voor een nieuwe gebruiker.</li>
    </ul>

    <h2>Wachtwoord wijzigen</h2>
    <p>Wie via de SSO is ingelogd, ziet nergens <span class="cma-page__em">Wachtwoord wijzigen</span>: niet in het gebruikersmenu, niet op <code>password.php</code> (een melding) en niet op het eigen record bij Gebruikers; <code>api/change-password.php</code> weigert het. <code>SsoService::loggedInViaSso()</code> beslist: altijd bij verplichte SSO, anders als <code>SecurityHelper::startSession()</code> de cookie <code>cma_via_sso</code> zette. "Inloggen als" laat die cookie staan. Bij een andere gebruiker houdt een beheerder het veld Wachtwoord, want die gebruiker kan met een wachtwoord inloggen.</p>

    <h2>De parameter prompt</h2>
    <ul>
        <li><code>SSO_PROMPT=login</code> (standaard): de IdP vraagt altijd opnieuw om in te loggen.</li>
        <li><code>SSO_PROMPT=none</code>: een bestaande IdP-sessie wordt gebruikt, zonder scherm. Heeft de gebruiker geen sessie, dan antwoordt de IdP met <code>login_required</code> (of <code>interaction_required</code>, <code>consent_required</code>, <code>account_selection_required</code>); de callback stuurt dan gewoon opnieuw naar de IdP met <code>prompt=login</code>, zodat het inlogscherm van de IdP verschijnt in plaats van een fout.</li>
        <li><code>SSO_PROMPT</code> leeg: de parameter gaat niet mee. Wie al bij de IdP is ingelogd komt zonder wachtwoord terug. (Een lege <code>prompt=</code> meesturen weigert Keycloak; daarom wordt hij weggelaten.)</li>
    </ul>

    <h2>Troubleshooting</h2>
    <table class="listtable">
        <tr><th>Symptoom</th><th>Oorzaak</th><th>Oplossing</th></tr>
        <tr>
            <td>"Je bent bij … ingelogd als …, maar in het CMA bestaat geen gebruiker met dat e-mailadres of die loginnaam"</td>
            <td>Geen van de identiteiten uit het token (<code>sub</code>, <code>email</code>, <code>preferred_username</code>, <code>upn</code>) komt overeen met het e-mailadres of de loginnaam van een CMA-gebruiker.</td>
            <td>Zet bij Gebruikers het e-mailadres van de gebruiker op het adres uit de melding, of maak de gebruiker aan. Staat er geen e-mailadres in de melding, laat de IdP het dan meesturen (scope <code>email</code>).</td>
        </tr>
        <tr>
            <td>De IdP meldt een ongeldige redirect-URI</td>
            <td>De redirect-URI die de CMA meestuurt (basis-URL + <code>CMA_SSO_CALLBACK_URL</code>) staat niet exact zo bij de IdP geregistreerd; vaak http tegenover https achter een proxy.</td>
            <td>Vul <code>SSO_CLIENT_BASE_URL</code> in met de publieke URL, en registreer precies <code>&lt;basis-URL&gt;/cma/sso_callback.php</code>.</td>
        </tr>
        <tr>
            <td>Na uitloggen ben je meteen weer ingelogd</td>
            <td>De IdP-sessie loopt nog en de login gaat zonder <code>prompt=login</code>, bijvoorbeeld omdat de cookie <code>cma_sso_uitgelogd</code> al verbruikt is of niet gezet kon worden.</td>
            <td>Log ook bij de IdP uit, of zet <code>SSO_PROMPT=login</code>.</td>
        </tr>
        <tr>
            <td>"Ongeldige state parameter"</td>
            <td>De SSO-cookies van het begin van de login zijn weg: verlopen, een andere browser(tab) of een ander domein tussen heen- en terugweg.</td>
            <td>Opnieuw inloggen vanaf hetzelfde domein. Controleer dat <code>SSO_CLIENT_BASE_URL</code> naar hetzelfde domein wijst als waar de login begint.</td>
        </tr>
    </table>
    <?php
}

function render_doc_mail(): void
{
    ?>
    <h1>Mail-configuratie</h1>
    <p class="docs-meta">Hoe de Email-helper SMTP gebruikt, en welke environment/Application keys hij leest.</p>

    <?php
    cma_doc_render_check_table('Afzender — live check op deze site', cma_doc_run_checks([
        'cma_doc_check_mail_sender',
    ]));
    ?>

    <h2>Afzender en SMTP</h2>
    <p>Alles wat <code>App\Library\Email</code> nodig heeft staat in het instellingenregister (Beheerstools → Systeeminstellingen, groepen <span class="cma-tool__strong">Mailserver</span> en <span class="cma-tool__strong">Branding &amp; taal</span>) en in de tabellen van <a href="documentation.php?topic=environment">Omgeving &amp; .env</a>: <code>MAIL_HOST</code>, <code>MAIL_PORT</code>, <code>MAIL_USERNAME</code>, <code>MAIL_PASSWORD</code>, <code>MAIL_FROM</code>, <code>MAIL_FROM_NAME</code>, <code>MAIL_FALLBACK_ADDRESS</code>, <code>ADMIN_EMAIL</code>, <code>MAIL_TEMPLATE</code>, <code>MAIL_BCC_POSTFIX</code>, <code>COMPANY</code>. De oudere Application-keys in <code>app.php</code> (<code>mail_server</code>, <code>mail_server_port</code>, <code>mail_username</code>, <code>mail_password</code>, <code>email_from</code>, <code>email_fromname</code>, <code>email_template</code>, <code>emailpostfix</code>, <code>company</code>) zijn de terugval per instelling: ze gelden zolang de variabele leeg is. Uitzondering: <code>ADMIN_EMAIL</code> heeft geen terugval; <code>app_beheerder_email</code> in <code>app.php</code> is voor kritieke meldingen en wordt niet meer als kopie-adres van elke mail gebruikt.</p>

    <h2>Hoe de afzender wordt bepaald</h2>
    <p><code>Email::resolveSender()</code> is de enige plek die het beslist; <code>Email</code>, de legacy <code>LibMailer</code> en het test-mailformulier van Server informatie gebruiken hem alle drie.</p>
    <ol>
        <li><span class="cma-tool__strong">Adres:</span> <code>MAIL_FROM</code>; anders <code>email_from</code> uit app.php; anders een e-mailadres dat een oudere site in <code>email_fromname</code> heeft gezet; anders het <span class="cma-tool__strong">terugvaladres</span> <code>MAIL_FALLBACK_ADDRESS</code>.</li>
        <li><span class="cma-tool__strong">Naam:</span> <code>MAIL_FROM_NAME</code> / <code>email_fromname</code> als dat geen adres is; anders de organisatienaam (<code>COMPANY</code> / <code>company</code>); anders het adres.</li>
        <li>Een expliciete <code>setFrom()</code> in code wint altijd; er is geen herschrijving op basis van de organisatienaam.</li>
    </ol>
    <p>Gaat een mail vanaf het terugvaladres, dan begint de body met een gele melding dat de afzender van deze site nog ingesteld moet worden (Beheerstools → Systeeminstellingen → Mailserver). Meldingen zonder ontvanger (foutmail, 404-overzicht) blijven gewoon uit; het terugvaladres vervangt alleen de afzender.</p>
    <p><code>ADMIN_EMAIL</code> krijgt een blinde kopie van elke mail, in elke omgeving. Het adres komt alleen uit <code>ADMIN_EMAIL</code> (of Systeeminstellingen), nooit uit <code>app_beheerder_email</code>: zet er dus geen alarmadres in dat alleen kritieke meldingen hoort te krijgen. Buiten productie (<code>test</code> = true) worden de echte ontvangers gewist, komt de beheerder in <span class="cma-tool__strong">To</span> (een mail zonder To-header wordt door spamfilters geweigerd) en staat boven de body een grijze tabel met de oorspronkelijke To/CC/BCC. Is <code>ADMIN_EMAIL</code> leeg, dan gaat zo'n mail niet weg; de fout in het e-maillog zegt dat <code>ADMIN_EMAIL</code> ontbreekt. Stel het adres dus in op test- en acceptatiesites. Code die zelf mailt (buiten <code>Email</code> om) vraagt de ontvangers buiten productie op met <code>Email::testRecipients()</code>. Op <code>local</code> (O-omgeving) wordt niet verzonden maar getoond (<code>showPreview()</code>).</p>

    <h2>Email API</h2>
    <pre><code>use App\Library\Email;

// Factory + fluent interface
$ok = Email::create()
    -&gt;setSubject('Welkom bij ...')
    -&gt;setBody('&lt;p&gt;Beste ...&lt;/p&gt;')
    -&gt;setFrom('noreply@example.nl', 'Naam')   // override default
    -&gt;setReplyTo('support@example.nl')
    -&gt;addRecipient('user@example.com', 'Naam')
    -&gt;addRecipientCC('cc@example.com')
    -&gt;addRecipientBCC('audit@example.com')
    -&gt;addAttachment('/path/to/file.pdf')
    -&gt;setTemplate('&lt;html&gt;&lt;body&gt;{{BODY}}&lt;/body&gt;&lt;/html&gt;')
    -&gt;send();
// returns bool
</code></pre>
    <p><span class="cma-tool__strong">Onderwerp en afzendernaam gaan door <code>cleanHeaderText()</code>:</span> markup eruit (<code>strip_tags</code>), entiteiten terug naar tekens, witruimte samengevouwen. Dat is geen kosmetiek — een mailheader is geen HTML, dus een site die <code>appname</code> of <code>company</code> met opmaak vult (<code>mijn &lt;font class="green"&gt;&amp;bull;&lt;/font&gt; RINO</code>) kreeg die tags letterlijk in de onderwerpregel te zien. Beide velden krijgen dezelfde behandeling, zodat ze niet uiteen kunnen lopen. De <span class="cma-tool__strong">body</span> blijft ongemoeid: dat is wél HTML.</p>

    <h2>Test-mode (Application::get('test'))</h2>
    <p>Staat de <code>test</code>-flag aan, dan onderschept <code>send()</code> de mail zoals hierboven beschreven: grijze tabel met de oorspronkelijke ontvangers boven de body, ontvangerlijsten gewist, <code>ADMIN_EMAIL</code> als To. De e-mail log (<code>EmailLogService</code>) bewaart wél de oorspronkelijke ontvangers: <code>send()</code> legt ze vast vóór de onderschepping.</p>

    <h2>Local-mode (Application::get('local'))</h2>
    <p>Als de <code>local</code> flag aan staat, draait <code>showPreview()</code> in plaats van <code>$this-&gt;mailer-&gt;send()</code>:</p>
    <ul>
        <li>De rendered HTML (inclusief test-wrap als <code>test</code> ook aan staat) wordt in een pop-up venster geserveerd.</li>
        <li>SMTP wordt niet geraakt — handig voor lokale dev zonder mail-server.</li>
        <li>De Omgeving-tab's test-mail formulier surface't dit als "E-mail gesimuleerd (local-mode actief)".</li>
        <li>In een JSON-antwoord (een AJAX-route die mailt; <code>Ajax::run</code> en <code>Response::json</code> zetten <code>Content-Type: application/json</code>) tonen <code>Email::showPreview()</code> en <code>LibMailer::ShowPreview()</code> niets: de tabel kwam anders achter de JSON en de browser kon het antwoord niet lezen. <code>Response::isJson()</code> beslist dat; de mail staat wel in de e-mail log.</li>
    </ul>

    <h2>EmailLogService afterSend hook</h2>
    <p>De platform-bootstrap (<code>App\Library\Bootstrap</code>, die elk request doorloopt — CMA én front-end) registreert een afterSend-callback op de static <code>Email::$afterSend</code> property:</p>
    <pre><code>\App\Library\Email::$afterSend = function(array $data) {
    \Cma\Services\EmailLogService::log($data);
};
</code></pre>
    <p>Elke <code>Email::send()</code> roept deze hook aan met <code>$data</code> dat bevat: <code>success</code>, <code>from</code>, <code>to</code> (originele recipients, vóór test-clearing), <code>cc</code>, <code>bcc</code>, <code>subject</code>, <code>body</code>, <code>error</code>. <code>EmailLogService</code> persist deze naar <code>tblEmailLog</code> voor admin-review.</p>
    <p><span class="cma-tool__strong">Beheer-UI:</span> het archief is bereikbaar via <span class="cma-tool__strong">Alle beheerstools → Site gezondheid → E-mail log</span> (het standaard-CMA-formulier <code>emaillog</code>, route <code>/cma/form/emaillog</code>). De lijst is altijd een tabel (<code>lib-table</code>) die bij het scrollen verder laadt. Een rij opent als bericht in het mailvenster (<code>assets/js/email-log.js</code>, een <code>lib-dialog</code>): onderwerp met medewerker, datum en status ernaast, afzender, ontvangers, bijlagen en de mail zelf in een iframe waarin scripts niet draaien. De knoppen gaan via <code>api/email-actions.php</code> naar <code>EmailLogService</code>:</p>
    <ul>
        <li><span class="cma-tool__strong">Opnieuw verzenden</span> (<code>resend()</code>): aan de oorspronkelijke Aan en CC, niet aan de BCC.</li>
        <li><span class="cma-tool__strong">Doorsturen</span> (<code>forward()</code>): aan ingevulde adressen, met een eigen bericht erboven, de oorspronkelijke bijlagen en de standaardafzender van de site. Eén ongeldig adres en er gaat niets weg.</li>
        <li><span class="cma-tool__strong">Afdrukken</span> en <span class="cma-tool__strong">Verwijderen</span> (<code>delete()</code>).</li>
    </ul>
    <p>De melding na het verzenden zegt wat er echt gebeurde: <code>mode</code> is <code>live</code>, <code>test</code> (naar de beheerder) of <code>simulated</code> (niets verstuurd), en een bijlage die niet meer op de server staat wordt genoemd. Mails ouder dan <code>EMAIL_LOG_RETENTION_DAYS</code> dagen ruimt <code>cleanup()</code> op.</p>
    <p><span class="cma-tool__strong">Status:</span> <code>sent</code> (de mailserver van de site nam de mail aan), <code>simulated</code>, <code>error</code> of <code>bounced</code> (de mailserver van de ontvanger weigerde hem daarna). <code>bounced</code> zet de site zelf, met de reden in <code>mail_error</code>: alleen de maildienst weet het, en welke dat is verschilt per site.</p>
    <p><span class="cma-tool__strong">Een eigen venster voor een ander formulier:</span> zet een functie in <code>CMA.recordWindows[formulier]</code>. <code>CMA.utils.openFormPopup()</code> roept die aan voor een bestaand record, in plaats van het zijpaneel of venster met velden, en de lijst van dat formulier staat dan altijd in tabelweergave.</p>
    <p>Uit te zetten met <code>EMAIL_LOG_ENABLED=false</code> (Beheerstools → Systeeminstellingen, groep Logging). De service-klasse staat in de gesynchroniseerde <code>cma/</code>-boom en wordt pas bij de eerste verzending geladen; op een site waar <code>cma/</code> nog niet gesynchroniseerd is, slaat de hook stil over.</p>

    <h2>Legacy LibMailer / SendMail()</h2>
    <p>De oude <code>library/classes/class_mailer.inc</code> (<code>LibMailer</code> plus de globale <code>SendMail()</code> / <code>SendMailNoTemplate()</code> functies, een VBScript-conversie) is nu een dunne wrapper rond <code>App\Library\Email</code>. Bij <code>Send()</code> bouwt <code>LibMailer</code> een <code>Email</code>-object en delegeert. Gevolg: er is <span class="cma-tool__strong">één</span> mail-codepad, en ook deze legacy-mails lopen door de afterSend-hook en landen dus in <code>tblEmailLog</code>. sprak <code>LibMailer</code> PHPMailer rechtstreeks aan en werden die mails NIET gelogd.</p>
    <p>De publieke API is ongewijzigd (<code>-&gt;Subject</code>, <code>-&gt;Body</code>, <code>-&gt;From</code>, <code>-&gt;AddRecipient(s)</code>, <code>-&gt;AddRecipientCC/BCC</code>, <code>-&gt;AddAttachment</code>, <code>-&gt;Send()</code>, <code>-&gt;strError</code>, <code>-&gt;CheckSend()</code>). Body wordt bewust <span class="cma-tool__strong">zonder</span> template verstuurd (<code>setUseTemplate(false)</code>), gelijk aan wat de oude class effectief deed.</p>
    <p>Je kunt optioneel een Reply-To zetten via <code>$mailer-&gt;replyTo = 'antwoord@example.nl'</code> — die wordt doorgegeven aan <code>Email::setReplyTo()</code>. Leeg = geen Reply-To. In local/simulatie-modus rendert <code>LibMailer</code> zijn eigen klassieke on-screen preview-tabel (<code>ShowPreview()</code>) i.p.v. te versturen, zodat de vertrouwde preview-opzet behouden blijft.</p>
    <p>De globale functies staan <code>SendMail()</code>, <code>SendMailNoTemplate()</code> en <code>internal_SendMail()</code> in een <code>function_exists</code>-guard. Niet elke geconverteerde ASP-site spreekt dit 8-parameter dialect: mijnRINO's ASP-mailer had bijvoorbeeld 9 parameters (<code>strFromName</code> tussen from en cc). Zo'n site definieert zijn eigen variant in de eigen bootstrap vóórdat <code>class_mailer.inc</code> laadt; de voorgedefinieerde functie wint dan. Verder slaat <code>Email</code> bij verzenden bijlagen over via <code>is_file()</code> i.p.v. <code>file_exists()</code>, zodat ook directory-paden stil worden overgeslagen (gelijk aan <code>lib_FileExists</code> in het ASP-origineel).</p>

    <h2>Test-mail formulier</h2>
    <p>Op de Omgeving-tab van <a href="tools_serverinfo.php" target="_top">Server informatie</a> staat een test-mail form dat <code>Email::create()-&gt;send()</code> aanroept tegen de huidige config — handig om SMTP-bereikbaarheid te testen zonder een echte form-action te triggeren. Developers-only.</p>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=logs">Logs &amp; monitoring</a> (waar email-fouten landen), <a href="documentation.php?topic=security">Beveiliging</a> (secrets in app.php).
    </div>
    <?php
}

function render_doc_llm(): void
{
    ?>
    <h1>LLM-configuratie</h1>
    <p class="docs-meta">Alle LLM_*- en OCR_VISION_*-variabelen zijn in te stellen via Beheerstools → Systeeminstellingen, groep LLM; de sleutels worden daar nooit teruggetoond.</p>
    <p class="docs-meta">Engines, env-vars, en de curated modellenlijst die <code>tools_llm.php</code> en <code>llm_analyse.php</code> beide voeden.</p>

    <?php
    cma_doc_render_check_table('LLM — live check op deze site', cma_doc_run_checks([
        'cma_doc_check_llm_class',
        'cma_doc_check_llm_configured',
        'cma_doc_check_llm_fallback_key',
    ]));
    ?>

    <h2>De gedeelde client: <code>App\Library\Llm</code></h2>
    <p>Elke site praat via dezelfde helper met een model, zodat er niet per site een
    eigen client ontstaat die anders omgaat met providers, sleutels of time-outs.
    Drie providers achter één interface: <code>ollama</code> (ook llama.cpp en
    LM&nbsp;Studio), <code>anthropic</code> en <code>openai</code>.</p>
    <table class="listtable">
        <thead><tr class="listheader"><th>Methode</th><th>Doel</th></tr></thead>
        <tbody>
            <tr><td><code>isConfigured()</code></td><td>Is er überhaupt een model beschikbaar? Sla je functie over als dit <code>false</code> is.</td></tr>
            <tr><td><code>provider()</code> / <code>defaultModel()</code></td><td>Welke engine en welk model er nu gelden.</td></tr>
            <tr><td><code>resolveModel()</code></td><td>Kiest een geïnstalleerd model als <code>LLM_MODEL</code> leeg is.</td></tr>
            <tr><td><code>generate($system, $user, $schema, $maxTokens, $model, $userLabel)</code></td><td>Tekst in, tekst (of JSON volgens schema) uit.</td></tr>
            <tr><td><code>vision($system, $user, $imagePaths)</code></td><td>Vraag over afbeeldingen. Ollama krijgt base64, OpenAI/Anthropic data-URI's.</td></tr>
            <tr><td><code>anthropicFallbackKey()</code></td><td>De sleutel-resolver hieronder; <code>tools_llm.php</code> gebruikt dezelfde.</td></tr>
        </tbody>
    </table>
    <p><code>$userLabel</code> is optioneel: geef je het mee, dan wordt de gebruikerstekst
    met dat kopje geprefixt (bijvoorbeeld <code>--- RECEPT-TEKST ---</code>). Laat je het
    weg, dan stuurt de helper de tekst kaal door — de platformlaag gaat niet uit van
    een domein.</p>
    <p>Een vision-model is meestal een ander model dan je tekstmodel; zet daarvoor
    <code>LLM_VISION_MODEL</code>. Is die leeg, dan wordt <code>LLM_MODEL</code> gebruikt
    (goed voor multimodale modellen als gemma3, qwen2-vl of llava).</p>
    <p>Bij een lokale engine (ollama, llama.cpp, LM&nbsp;Studio) is de modelnaam
    alleen niet genoeg: een multimodaal model <span class="cma-tool__strong">ziet
    pas afbeeldingen als de engine ook de vision-projector heeft geladen</span> —
    het aparte <code>mmproj-*.gguf</code>-bestand, bij llama.cpp via
    <code>--mmproj</code> (Ollama bundelt hem in de multimodale tag). Ontbreekt die,
    dan slaagt de probe en is <code>isConfigured()</code> waar, maar negeert het
    model de meegestuurde beelden en antwoordt het puur op tekst. Beeldtaken lijken
    dan stil te mislukken: het model geeft een leeg of onbruikbaar oordeel terug in
    plaats van een foutmelding. Levert een vision-functie stelselmatig niets op
    terwijl de tekstkant werkt, controleer dan eerst of de projector geladen is.</p>
    <p>Twee dingen leent de helper van de consumer-app <span class="cma-tool__strong">als ze bestaan</span>:
    <code>App\Models\ApiCallLog</code> (elke call wordt gelogd) en <code>App\Auth</code>
    (welke gebruiker de call deed). Bestaan ze niet, dan draait alles gewoon door
    zonder logregel.</p>

    <h2>Engines die het platform kent</h2>
    <p><code>tools_llm.php</code> definieert vier engine-entries:</p>
    <table class="listtable">
        <thead><tr class="listheader"><th>Engine-key</th><th>Default URL</th><th>Probe-pad</th></tr></thead>
        <tbody>
            <tr><td><code>ollama</code></td><td><code>http://localhost:11434</code></td><td><code>/api/tags</code></td></tr>
            <tr><td><code>lmstudio</code></td><td><code>http://localhost:1234</code></td><td><code>/v1/models</code></td></tr>
            <tr><td><code>llamacpp</code></td><td><code>http://localhost:8080</code></td><td><code>/v1/models</code></td></tr>
            <tr><td><code>anthropic_fallback</code></td><td><code>https://api.anthropic.com</code></td><td><code>/v1/models</code> met <code>x-api-key</code> header</td></tr>
        </tbody>
    </table>
    <p>De Ollama-kaart toont de curated modellenlijst inline. Wanneer <code>llamacpp</code>'s probe succesvol is, wordt de Ollama-kaart overgeslagen — de cook heeft dan al een werkende engine.</p>

    <h2>Env-vars</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-200">Variabele</th><th>Doel</th></tr></thead>
        <tbody>
            <tr><td><code>LLM_PROVIDER</code></td><td>Forceer een specifieke provider. Default: auto-detect op basis van <code>LLM_URL</code>.</td></tr>
            <tr><td><code>LLM_URL</code></td><td>OpenAI-compatible endpoint voor de primary LLM. Bijv. <code>http://localhost:11434/api/generate</code> voor Ollama, <code>http://localhost:8080/v1</code> voor llama.cpp.</td></tr>
            <tr><td><code>LLM_MODEL</code></td><td>Modelnaam die de primary engine moet gebruiken. Op de LLM-status pagina wordt deze gematcht tegen wat de engine zelf zegt te hebben geladen.</td></tr>
            <tr><td><code>LLM_KEY</code></td><td>API-key voor de Anthropic-fallback. <code>App\Library\Llm::anthropicFallbackKey()</code> leest deze EERST.</td></tr>
            <tr><td><code>LLM_FALLBACK_MODEL</code></td><td>Anthropic-model voor de fallback (bijv. <code>claude-haiku-4-5</code>).</td></tr>
            <tr><td><code>OCR_VISION_KEY</code></td><td>API-key voor vision-OCR. Als <code>LLM_KEY</code> leeg is, valt de fallback-resolver hier op terug — mits <code>OCR_VISION_PROVIDER</code> op <code>anthropic</code> staat (of unset, default = anthropic).</td></tr>
            <tr><td><code>OCR_VISION_PROVIDER</code></td><td>Provider voor de vision-OCR. Standaard <code>anthropic</code>; alternatieven blokken de fallback-share met <code>LLM_KEY</code>.</td></tr>
            <tr><td><code>LLM_MODELS_DIR</code></td><td>Waar GGUF-bestanden lokaal leven. Default: <code>C:\llama\models</code> op Windows, <code>~/llama-models</code> elders.</td></tr>
        </tbody>
    </table>

    <h2>Curated modellenlijst</h2>
    <p>Single source of truth: <code>cma/data/llm_suggested_models.php</code>. Per entry:</p>
    <ul>
        <li><code>name</code> — GGUF-bestandsnaam op disk.</li>
        <li><code>label</code> — human-readable label.</li>
        <li><code>note</code> — one-line context (grootte, vendor, sterke punten).</li>
        <li><code>url</code> — Hugging Face direct-download URL.</li>
        <li><code>sizeApprox</code> — bytes (voor download-progress estimate).</li>
        <li><code>ollama_tag</code> — Ollama-registry tag (bv. <code>gemma3:4b</code>).</li>
    </ul>
    <p>Index 0 is de current recommendation; zowel <code>tools_llm.php</code>'s install-steps (interpoleert <code>$recOllamaTag</code> / <code>$recGGUF</code> / <code>$recLlmModel</code> in code-blocks) als de Ollama-kaart's "Aanbevolen modellen" sectie gebruiken die. Nieuw SOTA-model? Prepend in de array — beide surfaces volgen automatisch.</p>

    <h2>Resolutie van de Anthropic-fallback key</h2>
    <p>De fallback-resolver in <code>App\Library\Llm::anthropicFallbackKey()</code> volgt deze volgorde:</p>
    <ol>
        <li><code>LLM_KEY</code> als die niet leeg is.</li>
        <li><code>OCR_VISION_KEY</code> als <code>OCR_VISION_PROVIDER</code> op <code>anthropic</code> staat (of unset).</li>
        <li>Anders: geen key — fallback werkt niet.</li>
    </ol>
    <p>Op de <a href="tools/llm_analyse.php" target="_top">LLM-status pagina</a> staat een gemaskeerde versie van de gebruikte key (<code>sk-ant-…XyZ</code>) zodat je kan verifiëren dat de juiste env-var aanslaat.</p>

    <h2>llm_analyse.php vs tools_llm.php</h2>
    <table class="listtable">
        <thead><tr class="listheader"><th class="docs-kol-200">Page</th><th>Doel</th></tr></thead>
        <tbody>
            <tr><td><a href="tools/llm_analyse.php" target="_top"><code>llm_analyse.php</code></a></td><td>Status-dashboard: config-tabel, endpoint-probe, lokale modellen-lijst, recente <code>[Llm]</code> fouten uit php_errors.log. Standaard CMA-login.</td></tr>
            <tr><td><a href="tools.php?tool=llm" target="_top"><code>tools_llm.php</code></a></td><td>Management-page: probe per engine, inline modellen-lijst per engine, install-steps per OS in collapsible details. De Ollama-kaart heeft de curated <code>ollama pull</code>-lijst inline.</td></tr>
        </tbody>
    </table>

    <h2>Probe-kind sturing</h2>
    <p>Per engine kun je het probe-gedrag overrulen via <code>probe_kind</code>:</p>
    <ul>
        <li>Default: <code>local</code> — eenvoudige GET, geen extra headers.</li>
        <li><code>anthropic</code> — voegt <code>x-api-key</code> + <code>anthropic-version</code> headers toe, leest de key via <code>llm_anthropic_key()</code> resolver.</li>
    </ul>

    <div class="seealso">
        Zie ook: <a href="documentation.php?topic=environment">Omgeving &amp; .env</a> (waar LLM_* leeft), <a href="documentation.php?topic=troubleshooting">Troubleshooting</a> (LLM-sectie).
    </div>
    <?php
}

// ---------------------------------------------------------------------------
// Dashboard-kaarten per site
// ---------------------------------------------------------------------------

function cma_doc_check_dashboard_cards(): array {
    // De registratie door dezelfde validator halen als het dashboard zelf:
    // wat hier groen is, staat er straks echt. Entries die de validator laat
    // vallen zijn onzichtbaar op het dashboard — precies het soort stilte dat
    // een operator wil zien uitgelegd.
    $label = 'dashboard_cards_extra: registratie van deze site';
    $config = \App\Library\Application::get('dashboard_cards_extra', []);
    if (!is_array($config) || $config === []) {
        return ['label' => $label, 'status' => 'info',
            'detail' => 'Geen kaarten geregistreerd — deze site injecteert niets in het dashboard. Dat is een keuze, geen fout.',
            'fix' => ''];
    }
    if (!function_exists('cma_dashboard_site_cards')) {
        // De validator woont in dashboard.php; hier los inladen zou de pagina
        // renderen. Zelfde extractie als de test gebruikt.
        $src = (string) file_get_contents(__DIR__ . '/../dashboard.php');
        $start = strpos($src, 'function cma_dashboard_site_cards(');
        $end = $start === false ? false : strpos($src, "\n}", $start);
        if ($start === false || $end === false) {
            return ['label' => $label, 'status' => 'fail',
                'detail' => 'De validator (cma_dashboard_site_cards) is niet te vinden in dashboard.php.',
                'fix' => 'Update het platform (composer update stenversonline/platform).'];
        }
        eval(substr($src, $start, $end - $start + 2));
    }
    $goedgekeurd = cma_dashboard_site_cards($config, true, true);
    $regels = [];
    $status = 'pass';
    foreach ($goedgekeurd as $card) {
        $pad = cma_doc_site_root() . $card['endpoint'];
        if (is_file($pad)) {
            $regels[] = htmlspecialchars($card['title']) . ' → <code>'
                . htmlspecialchars($card['endpoint']) . '</code> (bestand aanwezig)';
        } else {
            $status = 'warn';
            $regels[] = htmlspecialchars($card['title']) . ' → <code>'
                . htmlspecialchars($card['endpoint']) . '</code> — geen bestand op dat pad;'
                . ' de kaart zal "Kan status niet laden" tonen.';
        }
    }
    $afgekeurd = count($config) - count($goedgekeurd);
    if ($afgekeurd > 0) {
        $status = 'fail';
        $regels[] = $afgekeurd . ' registratie(s) door de validator afgekeurd (titel of endpoint'
            . ' ontbreekt, of het endpoint is niet same-origin) — die verschijnen stilzwijgend niet.';
    }
    return ['label' => $label, 'status' => $status, 'detail' => implode('<br>', $regels),
        'fix' => $status === 'pass' ? '' : 'Controleer de registratie in app.php tegen het contract hieronder.'];
}

function render_doc_dashboard_cards(): void
{
    ?>
    <h1>Dashboard-kaarten per site</h1>
    <p class="docs-meta">Hoe een site zijn eigen statuskaart in het CMA-dashboard zet: registratie in app.php, een JSON-endpoint op de eigen origin, en het lib-statusbars-component dat de payload tekent.</p>

    <?php cma_doc_render_check_table('Live check op deze site', cma_doc_run_checks([
        'cma_doc_check_dashboard_cards',
    ])); ?>

    <h2>Het mechanisme</h2>
    <p>Het dashboard leest <code>Application::get('dashboard_cards_extra', [])</code> — hetzelfde
    patroon als <a href="documentation.php?topic=migrations">migration_sources_extra</a>. Per
    geldige registratie rendert het een <code>.stats-card</code> in het statsraster, haalt de
    payload bij het opgegeven endpoint en geeft die als property aan
    <code>&lt;lib-statusbars&gt;</code> (zie het <a href="storybook.php#lib-statusbars">storybook</a>).
    Elke kaart haalt onafhankelijk: één site-endpoint dat hapert toont
    <span class="cma-page__strong">Kan status niet laden</span> in die ene kaart en raakt de rest
    van het dashboard niet.</p>

    <h2>Registratie (app.php van de site)</h2>
    <pre><code>$GLOBALS['Application']['dashboard_cards_extra'] = [[
    'title'    =&gt; 'Casa pijplijn',               // verplicht
    'endpoint' =&gt; '/tools/dashboard_status_api.php', // verplicht; same-origin, begint met '/'
    'icon'     =&gt; 'lnr-chart-bars',               // optioneel (default lnr-chart-bars)
    'link'     =&gt; '/tools/stats.php',             // optioneel: header-actie naar een detailpagina
    'roles'    =&gt; 'all',                          // all | admin (default all)
]];</code></pre>
    <p>De validatie is defensief: geen array is geen kaart, een entry zonder titel of endpoint
    vervalt stil, en een endpoint of link die niet met één enkele <code>/</code> begint (dus ook
    geen <code>//host</code> of <code>https://…</code>) vervalt — het dashboard haalt uitsluitend
    van de eigen origin. De regels zijn vastgepind in
    <code>cma/tests/DashboardSiteCardsTest.php</code>.</p>

    <h2>Het payloadcontract</h2>
    <pre><code>{
  "rows": [
    { "label": "Huizen", "link": "/tools/stats.php",
      "segments": [
        { "label": "actief",    "value": 812, "kind": "success" },
        { "label": "verkocht",  "value": 15,  "kind": "info" },
        { "label": "verborgen", "value": 310, "kind": "muted" } ] }
  ],
  "legend": true,
  "updated": "2026-08-18T10:00:00+02:00"
}</code></pre>
    <table class="listtable">
        <thead><tr><th>Veld</th><th>Betekenis</th></tr></thead>
        <tbody>
            <tr><td><code>rows[].label</code></td><td>Categorienaam links van de balk.</td></tr>
            <tr><td><code>rows[].link</code></td><td>Optioneel: maakt het label een link (same-origin).</td></tr>
            <tr><td><code>rows[].max</code></td><td>Optioneel: de schaal van de balk. Dan is de rij een meter: de segmenten vullen value/max van de balk, de rest blijft leeg (boven max is hij vol). Zonder max vullen de segmenten de hele balk naar verhouding.</td></tr>
            <tr><td><code>rows[].text</code></td><td>Optioneel: tekst rechts in plaats van het rijtotaal (<code>"120 ms"</code>).</td></tr>
            <tr><td><code>note</code></td><td>Optioneel: een korte regel onder de rijen (<code>"Drempel 1000 ms"</code>); zonder rijen staat alleen die regel er, niet "Geen gegevens".</td></tr>
            <tr><td><code>segments[].kind</code></td><td><code>success | info | warning | error | muted</code> → <code>var(--color-*)</code>; onbekende kind valt terug op muted.</td></tr>
            <tr><td><code>error</code></td><td>Foutpad: <code>{"error":"…"}</code> (of een non-200) toont "Kan status niet laden".</td></tr>
        </tbody>
    </table>
    <p><span class="cma-page__strong">Compatibiliteit is tolerantie, geen versienummer</span>:
    onbekende sleutels worden overal genegeerd. Een site mag dus velden toevoegen voordat het
    platform ze kent, en het platform mag velden toevoegen zonder sites te breken.</p>

    <h2>Beveiligingseis aan het endpoint</h2>
    <p>Geef het endpoint een naam die op <code>_api.php</code> eindigt (of leg het onder
    <code>/api/</code>): de platform-bootstrap herkent zulke paden als API en beantwoordt een
    anonieme aanroep dan zélf al met JSON en status 401 in plaats van de login-redirectpagina.</p>
    <p>Het endpoint is van de síte en draait dus buiten de CMA-router om. Het
    <span class="cma-page__strong">moet</span> zelf gaten op ingelogd-zijn met
    <code>Cma\SecurityHelper::isLoggedIn()</code>, en bij een anonieme aanroep
    <span class="cma-page__strong">JSON met status 401</span> teruggeven — géén redirect naar de
    loginpagina, want de aanroeper is een <code>fetch()</code> en een redirect levert HTML op waar
    JSON verwacht wordt.</p>
    <pre><code>if (PHP_SAPI !== 'cli' &amp;&amp; !\Cma\SecurityHelper::isLoggedIn()) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['error' =&gt; 'Niet ingelogd']);
    exit;
}</code></pre>

    <div class="seealso">
        Zie ook: <a href="storybook.php#lib-statusbars">Storybook — lib-statusbars</a>,
        <a href="documentation.php?topic=migrations">Platform updates schrijven</a> (het
        migration_sources_extra-patroon waar dit op voortbouwt),
        <a href="documentation.php?topic=web_components">Web components ontwikkelen</a>.
    </div>
    <?php
}
