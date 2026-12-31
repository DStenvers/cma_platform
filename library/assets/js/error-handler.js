/**
 * CMA JavaScript Error Handler
 *
 * Captures unhandled errors and:
 * 1. Shows visual error panel in dev mode (so errors can't be missed)
 * 2. Sends them to the server for logging
 * 3. Meldt een verzoek dat tijdens een update terugkomt (de wachter bij onderhoud, zie "Onderhoud" hieronder)
 *
 * Enhanced with visual feedback for development.
 */
(function() {
    'use strict';

    // Prevent double-loading: error-handler.js is loaded standalone (before jQuery)
    // AND inside the minify.php bundle. The standalone load ensures it's active even
    // when the bundle has a SyntaxError. This guard prevents duplicate event listeners.
    if (window.CmaErrorHandler) return;

    // =========================================================================
    // Configuration
    // =========================================================================

    const MAX_ERRORS_PER_MINUTE = 10;
    const MAX_ERRORS_IN_PANEL = 50;
    const DEDUP_WINDOW_MS = 60000;
    // Errors are persisted per SCOPE: this script is loaded by the CMA (/cma/...) AND by the site's front-end, and both share one
    // origin, hence one localStorage. One shared key made an error from the CMA show up on the front-end (and the other way round).
    // A CMA error is only shown inside /cma, a site error only outside it.
    const SCOPE = /^\/cma(\/|$)/i.test(window.location.pathname || '') ? 'cma' : 'site';
    const STORAGE_KEY_PREFIX = 'cma_v2_js_errors_';
    const STORAGE_KEY = STORAGE_KEY_PREFIX + SCOPE;
    const LEGACY_STORAGE_KEY = 'cma_v2_js_errors'; // one shared list, scope unknown: dropped
    const ERROR_TTL_MS = 3600000; // Keep errors for 1 hour

    // State
    let errorCount = 0;
    let lastResetTime = Date.now();
    const recentErrors = new Set();
    let panelErrors = [];
    let errorPanel = null;
    let isMinimized = false;

    // =========================================================================
    // LocalStorage Persistence
    // =========================================================================

    function loadErrorsFromStorage() {
        try {
            localStorage.removeItem(LEGACY_STORAGE_KEY);
        } catch (e) {
            // Ignore storage errors
        }
        try {
            const stored = localStorage.getItem(STORAGE_KEY);
            if (!stored) return;
            const data = JSON.parse(stored);
            const now = Date.now();
            // Filter out old errors (older than TTL)
            panelErrors = (data.errors || []).filter(function(err) {
                return err.timestamp && (now - err.timestamp) < ERROR_TTL_MS;
            });
        } catch (e) {
            // Ignore storage errors
        }
    }

    function saveErrorsToStorage() {
        try {
            localStorage.setItem(STORAGE_KEY, JSON.stringify({
                errors: panelErrors.slice(-MAX_ERRORS_IN_PANEL)
            }));
        } catch (e) {
            // Ignore storage errors (quota exceeded, etc)
        }
    }

    // Append an error to the stored list of another scope (an iframe of the other scope reporting to this top window).
    function saveErrorToOtherScope(scope, errorInfo) {
        try {
            const key = STORAGE_KEY_PREFIX + scope;
            const stored = localStorage.getItem(key);
            const data = stored ? JSON.parse(stored) : {};
            const errors = (data.errors || []).concat([errorInfo]).slice(-MAX_ERRORS_IN_PANEL);
            localStorage.setItem(key, JSON.stringify({ errors: errors }));
        } catch (e) {
            // Ignore storage errors
        }
    }

    function clearStoredErrors() {
        try {
            localStorage.removeItem(STORAGE_KEY);
        } catch (e) {
            // Ignore
        }
    }

    // Load persisted errors on startup
    loadErrorsFromStorage();

    // =========================================================================
    // Dev Mode Detection
    // =========================================================================

    function isDevMode() {
        if (typeof window.CMA_DEBUG !== 'undefined') {
            return window.CMA_DEBUG;
        }
        const hostname = window.location.hostname.toLowerCase();
        return hostname === 'localhost' ||
               hostname === '127.0.0.1' ||
               hostname.indexOf('172.') === 0 ||
               hostname.indexOf('.dev') !== -1 ||
               hostname.indexOf('.test') !== -1;
    }

    // Check if we're in an iframe and should delegate to top window
    function isInIframe() {
        try {
            return window !== window.top;
        } catch (e) {
            // Cross-origin iframe - treat as iframe
            return true;
        }
    }

    // Get the top-level error handler if available
    function getTopErrorHandler() {
        try {
            if (isInIframe() && window.top && window.top.CmaErrorHandler) {
                return window.top.CmaErrorHandler;
            }
        } catch (e) {
            // Cross-origin - can't access top window
        }
        return null;
    }

    // =========================================================================
    // Visual Error Panel (Dev Mode Only)
    // =========================================================================

    function createErrorPanel() {
        if (errorPanel) return;

        // Don't create panel in iframes - delegate to top window
        if (isInIframe() && getTopErrorHandler()) {
            return;
        }

        errorPanel = document.createElement('div');
        errorPanel.id = 'cma-error-panel';
        errorPanel.innerHTML = `
            <style>
                #cma-error-panel {
                    position: fixed;
                    bottom: 0;
                    left: 0;
                    right: 0;
                    background-color: #1a0000;
                    border-top: 3px solid #ff3333;
                    font-family: Consolas, Monaco, monospace;
                    font-size: var(--font-size-sm);
                    z-index: 999999;
                    box-shadow: 0 -4px 20px rgba(255,0,0,0.3);
                }
                #cma-error-panel.minimized #cma-error-list {
                    display: none;
                }
                #cma-error-panel .error-header {
                    display: flex;
                    align-items: center;
                    justify-content: space-between;
                    padding: 8px 12px;
                    background-color: #330000;
                    color: #ff6666;
                    cursor: pointer;
                    user-select: none;
                }
                #cma-error-panel .error-header:hover {
                    background-color: #440000;
                }
                #cma-error-panel .error-title {
                    display: flex;
                    align-items: center;
                    gap: 8px;
                }
                #cma-error-panel .error-badge {
                    background-color: #ff3333;
                    color: #ffffff;
                    padding: 2px 8px;
                    border-radius: 10px;
                    font-weight: bold;
                    font-size: var(--font-size-xs);
                }
                #cma-error-panel .error-chevron {
                    display: inline-block;
                    width: 0;
                    height: 0;
                    border-left: 5px solid transparent;
                    border-right: 5px solid transparent;
                    border-top: 6px solid #ff6666;
                    margin-right: 8px;
                    transition: transform 0.2s;
                }
                #cma-error-panel.minimized .error-chevron {
                    transform: rotate(-90deg);
                }
                #cma-error-panel .error-actions {
                    display: flex;
                    gap: 8px;
                }
                #cma-error-panel .error-btn {
                    background-color: transparent;
                    border: 1px solid #ff6666;
                    color: #ff6666;
                    padding: 4px 10px;
                    border-radius: 4px;
                    cursor: pointer;
                    font-size: var(--font-size-xs);
                    font-family: Consolas, Monaco, monospace;
                    display: inline-flex;
                    align-items: center;
                    gap: 4px;
                }
                #cma-error-panel .error-btn .lnr {
                    color: inherit;
                    width: 14px;
                    height: 14px;
                }
                #cma-error-panel .error-btn .lnr::before {
                    color: inherit;
                    font-size: 12px;
                    line-height: 14px;
                    width: 14px;
                    height: 14px;
                }
                #cma-error-panel .error-btn:hover {
                    background-color: #ff3333;
                    color: #ffffff;
                }
                #cma-error-panel #cma-error-list {
                    max-height: 250px;
                    overflow-y: auto;
                    padding: 0;
                    margin: 0;
                    background-color: #1a0000;
                }
                #cma-error-panel .error-item {
                    padding: 10px 12px;
                    border-bottom: 1px solid #330000;
                    color: #ffaaaa;
                    background-color: #1a0000;
                }
                #cma-error-panel .error-item:hover {
                    background-color: #220000;
                }
                #cma-error-panel .error-type {
                    display: inline-block;
                    padding: 2px 6px;
                    border-radius: 3px;
                    font-size: var(--font-size-2xs);
                    font-weight: bold;
                    margin-right: 8px;
                    text-transform: uppercase;
                }
                #cma-error-panel .error-type.js { background-color: #663300; color: #ffcc66; }
                #cma-error-panel .error-type.promise { background-color: #333366; color: #aaaaff; }
                #cma-error-panel .error-type.component { background-color: #336633; color: #aaffaa; }
                #cma-error-panel .error-type.api { background-color: #663366; color: #ffaaff; }
                #cma-error-panel .error-type.manual { background-color: #444444; color: #cccccc; }
                #cma-error-panel .error-type.warning { background-color: #664400; color: #f59e0b; }
                #cma-error-panel .error-message {
                    color: #ffffff;
                    word-break: break-word;
                }
                #cma-error-panel .error-location {
                    color: #888888;
                    font-size: var(--font-size-xs);
                    margin-top: 4px;
                }
                #cma-error-panel .error-time {
                    color: #666666;
                    font-size: var(--font-size-2xs);
                    float: right;
                }
                #cma-error-panel .error-stack {
                    margin-top: 6px;
                    padding: 6px;
                    background-color: #110000;
                    border-radius: 3px;
                    font-size: var(--font-size-2xs);
                    color: #888888;
                    max-height: 80px;
                    overflow: auto;
                    white-space: pre-wrap;
                    word-break: break-all;
                }
                @keyframes cma-error-pulse {
                    0%, 100% { border-color: #ff3333; }
                    50% { border-color: #ff0000; box-shadow: 0 -4px 30px rgba(255,0,0,0.5); }
                }
                #cma-error-panel.has-new-error {
                    animation: cma-error-pulse 0.5s ease-in-out 3;
                }
            </style>
            <div class="error-header" onclick="window.CmaErrorHandler.toggle()">
                <div class="error-title">
                    <span class="error-chevron"></span>
                    <span style="font-size: var(--font-size-md); color: #ff6666;">Javascript errors</span>
                    <span class="error-badge" id="cma-error-count">0</span>
                </div>
                <div class="error-actions">
                    <button class="error-btn" onclick="event.stopPropagation(); window.CmaErrorHandler.clear();"><span class="lnr lnr-trash"></span> Clear</button>
                    <button class="error-btn error-btn-copy" onclick="event.stopPropagation(); window.CmaErrorHandler.copy();"><span class="lnr lnr-copy"></span> Copy</button>
                </div>
            </div>
            <div id="cma-error-list"></div>
        `;

        if (document.body) {
            document.body.appendChild(errorPanel);
        } else {
            // Panel created before body exists - append on DOMContentLoaded
            // Also call updatePanel after appending to ensure count is correct
            document.addEventListener('DOMContentLoaded', function() {
                if (document.body && errorPanel && !errorPanel.parentNode) {
                    document.body.appendChild(errorPanel);
                    updatePanel(); // Update count now that elements are in DOM
                }
            });
        }
    }

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');
    }

    function updatePanel() {
        if (!errorPanel) return;

        const countEl = document.getElementById('cma-error-count');
        const listEl = document.getElementById('cma-error-list');

        if (countEl) {
            countEl.textContent = panelErrors.length;
        }

        if (listEl) {
            listEl.innerHTML = panelErrors.map(function(err) {
                const stack = err.stack ?
                    `<div class="error-stack">${escapeHtml(err.stack.substring(0, 500))}</div>` : '';
                const location = err.file ?
                    `<div class="error-location">${escapeHtml(err.file)}:${err.line || 0}</div>` : '';

                return `
                    <div class="error-item">
                        <span class="error-time">${err.time}</span>
                        <span class="error-type ${err.type}">${err.type}</span>
                        <span class="error-message">${escapeHtml(err.message)}</span>
                        ${location}
                        ${stack}
                    </div>
                `;
            }).reverse().join('');
        }

        // Pulse animation
        if (errorPanel) {
            errorPanel.classList.add('has-new-error');
            setTimeout(function() {
                if (errorPanel) {
                    errorPanel.classList.remove('has-new-error');
                }
            }, 1500);
        }
    }

    function addToPanel(errorInfo) {
        // If in iframe, delegate to top-level window's error handler
        errorInfo.scope = errorInfo.scope || SCOPE;
        const topHandler = getTopErrorHandler();
        if (topHandler && topHandler !== window.CmaErrorHandler) {
            // Add source indicator for iframe errors
            errorInfo.message = '[iframe] ' + errorInfo.message;
            topHandler._addToPanel(errorInfo);
            return;
        }

        errorInfo.time = new Date().toLocaleTimeString();
        errorInfo.timestamp = Date.now(); // For persistence TTL

        if (panelErrors.length >= MAX_ERRORS_IN_PANEL) {
            panelErrors.shift();
        }

        panelErrors.push(errorInfo);
        saveErrorsToStorage(); // Persist errors across page transitions

        if (isDevMode()) {
            createErrorPanel();
            updatePanel();
        }
    }

    // =========================================================================
    // Rate Limiting & Deduplication
    // =========================================================================

    function getErrorFingerprint(message, url, line, column) {
        return `${message}|${url}|${line}|${column}`;
    }

    function isRateLimited() {
        const now = Date.now();
        if (now - lastResetTime > 60000) {
            errorCount = 0;
            lastResetTime = now;
            recentErrors.clear();
        }
        return errorCount >= MAX_ERRORS_PER_MINUTE;
    }

    // =========================================================================
    // Server Logging
    // =========================================================================

    function sendError(errorData) {
        if (isRateLimited()) {
            cmaLog.warn('[CMA Error] Rate limit reached');
            return;
        }

        const fingerprint = getErrorFingerprint(
            errorData.message,
            errorData.url,
            errorData.line,
            errorData.column
        );

        if (recentErrors.has(fingerprint)) {
            return;
        }

        recentErrors.add(fingerprint);
        errorCount++;

        // Send to server
        const formData = new FormData();
        formData.append('action', 'logJsError');
        formData.append('message', errorData.message || '');
        formData.append('url', errorData.url || '');
        formData.append('line', errorData.line || 0);
        formData.append('column', errorData.column || 0);
        formData.append('stack', errorData.stack || '');
        formData.append('pageUrl', window.location.href);
        formData.append('userAgent', navigator.userAgent);
        formData.append('extraInfo', JSON.stringify(errorData.extra || {}));

        // Buiten de logincontrole van de CMA: ook een fout van een bezoeker van de front-end, zonder CMA-sessie, komt zo in het log
        // (form_api.php weigerde die met 401).
        const endpoint = '/cma/api/js_fout.php';

        if (navigator.sendBeacon) {
            navigator.sendBeacon(endpoint, formData);
        } else {
            fetch(endpoint, {
                method: 'POST',
                body: formData,
                keepalive: true
            }).catch(function(err) {
                // Log error reporting failures - important for debugging connectivity issues
                cmaLog.error('[ErrorHandler] Failed to send error report:', err.message || err);
            });
        }
    }

    // =========================================================================
    // Global Error Handlers
    // =========================================================================

    // Waar de bezoeker het laatst op klikte: alleen het element (tag, id, klassen), nooit de tekst of een waarde.
    let laatsteKlik = null;
    document.addEventListener('click', function (e) {
        const el = e.target;
        if (el && el.tagName) {
            const klassen = String((el.getAttribute && el.getAttribute('class')) || '').trim().split(/\s+/).filter(Boolean).slice(0, 3);
            laatsteKlik = { element: el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + klassen.map(function (k) { return '.' + k; }).join(''), tijd: Date.now() };
        }
    }, true);

    /**
     * Wat er bekend is als de browser de fout zelf niet laat zien ("Script error.", een leeg object). Dat doet hij bij een script van
     * een ander domein zonder crossorigin, en bij een browserextensie. Staat er geen zo'n script op de pagina, dan blijft de extensie over.
     */
    function omstandigheden() {
        const uit = {};
        const vreemd = {};
        Array.prototype.forEach.call(document.scripts || [], function (s) {
            if (!s.src) return;
            try {
                const u = new URL(s.src, window.location.href);
                if (u.origin !== window.location.origin) vreemd[u.host + (s.crossOrigin === null ? ' (zonder crossorigin)' : '')] = true;
            } catch (e) { /* geen geldig adres: zegt niets over de herkomst */ }
        });
        uit.scriptsAndereDomeinen = Object.keys(vreemd).join(', ') || 'geen';
        if (window.performance && typeof window.performance.now === 'function') {
            uit.secondenNaLaden = Math.round(window.performance.now() / 100) / 10;
        }
        if (laatsteKlik) {
            uit.laatsteKlik = laatsteKlik.element + ', ' + Math.round((Date.now() - laatsteKlik.tijd) / 100) / 10 + ' s eerder';
        }
        return uit;
    }

    // Een verzoek dat de server niet bereikte: de browser zegt dan alleen "Load failed" (Safari), "Failed to fetch" (Chrome) of
    // "NetworkError ..." (Firefox), zonder adres of stack. window.fetch (onderaan) onthoudt hier per foutobject welk verzoek het was.
    const netwerkFouten = new WeakMap();
    const VERLATEN_MS = 10000;
    let laatstVerlaten = 0;   // de bezoeker verliet de pagina of zette hem op de achtergrond: dan breekt de browser verzoeken af
    ['beforeunload', 'pagehide'].forEach(function (naam) {
        window.addEventListener(naam, function () { laatstVerlaten = Date.now(); });
    });
    document.addEventListener('visibilitychange', function () {
        laatstVerlaten = Date.now();   // ook bij terugkomen: een telefoon meldt het afgebroken verzoek pas dan
    });

    function onthoudNetwerkFout(fout, bron, opties, begin) {
        if (!fout || typeof fout !== 'object' || fout.name !== 'TypeError') return;
        const verzoek = bron && typeof bron === 'object' && typeof bron.url === 'string' ? bron : null;
        let adres = verzoek ? verzoek.url : String(bron);
        try {
            const u = new URL(adres, window.location.href);
            adres = (u.origin === window.location.origin ? '' : u.origin) + u.pathname + u.search;
        } catch (e) { /* geen geldig adres: zoals het is */ }
        netwerkFouten.set(fout, {
            verzoek: String((opties && opties.method) || (verzoek && verzoek.method) || 'GET').toUpperCase() + ' ' + adres.slice(0, 300),
            duur: Math.round((Date.now() - begin) / 100) / 10,
            onderbroken: laatstVerlaten >= begin || (laatstVerlaten > 0 && Date.now() - laatstVerlaten < VERLATEN_MS)
        });
    }

    /** Een afgewezen promise als { message, stack, extra }. JSON.stringify van een foutobject uit een ander venster of een extensie geeft '{}'. */
    function leesReden(reason) {
        const extra = { type: 'unhandledrejection' };
        if (typeof reason === 'string' && reason !== '') return { message: reason, stack: '', extra: extra };
        if (reason === null || reason === undefined || typeof reason !== 'object') {
            return { message: 'Promise afgewezen zonder foutmelding (' + (reason === '' ? 'lege tekst' : String(reason)) + ')', stack: '', extra: Object.assign(extra, omstandigheden()) };
        }
        let soort = '', message = '', stack = '';
        try {
            soort = String(reason.name || (reason.constructor && reason.constructor.name) || '');
            message = typeof reason.message === 'string' ? reason.message : '';
            stack = typeof reason.stack === 'string' ? reason.stack : '';
        } catch (e) { /* een afgeschermd object: dan alleen de omstandigheden */ }
        if (soort) extra.soort = soort;
        const netwerk = netwerkFouten.get(reason);
        if (netwerk) {
            extra.secondenOnderweg = netwerk.duur;
            extra.internet = navigator.onLine === false ? 'geen verbinding' : 'verbinding volgens de browser';
            return { message: 'Geen antwoord van de server op ' + netwerk.verzoek + ' (' + message + ')', stack: stack,
                extra: Object.assign(extra, omstandigheden()), onderbroken: netwerk.onderbroken };
        }
        if (message !== '') return { message: message, stack: stack, extra: extra };
        let json = '';
        try {
            json = JSON.stringify(reason) || '';
        } catch (e) {
            json = '';
        }
        if (json !== '' && json !== '{}') return { message: json, stack: stack, extra: extra };
        return { message: 'Promise afgewezen zonder foutmelding (' + (soort || 'object') + ')', stack: stack, extra: Object.assign(extra, omstandigheden()) };
    }

    // Using addEventListener for better capture
    window.addEventListener('error', function(event) {
        // Ignore browser extension errors
        if (event.filename && (event.filename.includes('chrome-extension://') ||
            event.filename.includes('moz-extension://'))) {
            return;
        }

        // Ignore ResizeObserver errors
        if (event.message && event.message.includes('ResizeObserver')) {
            return;
        }

        const errorInfo = {
            type: 'js',
            message: event.message || 'Unknown error',
            file: event.filename,
            line: event.lineno,
            column: event.colno,
            stack: event.error ? event.error.stack : null
        };

        // Add to visual panel
        addToPanel(errorInfo);

        // Send to server
        sendError({
            message: errorInfo.message,
            url: errorInfo.file,
            line: errorInfo.line,
            column: errorInfo.column,
            stack: errorInfo.stack,
            extra: Object.assign({ type: 'window.error' }, event.error ? {} : omstandigheden())
        });
    });

    window.addEventListener('unhandledrejection', function(event) {
        const reden = leesReden(event.reason);
        if (reden.onderbroken) return;   // de bezoeker ging zelf weg van de pagina: geen fout
        const message = reden.message;
        const stack = reden.stack;

        const errorInfo = {
            type: 'promise',
            message: message,
            stack: stack
        };

        addToPanel(errorInfo);

        sendError({
            message: message,
            url: window.location.href,
            line: 0,
            column: 0,
            stack: stack,
            extra: reden.extra
        });
    });

    // Resource loading errors (CSS, JS, images) — must use capture phase
    window.addEventListener('error', function(event) {
        // Only handle resource errors (elements that failed to load)
        var target = event.target;
        if (!target || target === window || !target.tagName) return;

        var tag = target.tagName.toLowerCase();
        var url = target.src || target.href || '';
        if (!url) return;

        // A broken <img> is just a 404 — the browser shows a broken-image icon and
        // image fields show their own placeholder (onerror). It's a missing file,
        // not an application error, so never surface or log it.
        if (tag === 'img') return;

        // Ignore browser extension resources
        if (url.includes('chrome-extension://') || url.includes('moz-extension://')) return;

        var context = '';

        var errorInfo = {
            type: 'resource',
            message: 'Failed to load ' + tag + ': ' + url + context,
            file: url
        };

        addToPanel(errorInfo);

        sendError({
            message: errorInfo.message,
            url: url,
            line: 0,
            column: 0,
            stack: null,
            extra: { type: 'resource', element: tag }
        });
    }, true); // true = capture phase, required for resource errors

    // Component errors (from CmaBaseComponent or manual dispatch)
    window.addEventListener('cma-component-error', function(event) {
        const detail = event.detail || {};
        const errorInfo = {
            type: 'component',
            message: `[${detail.tagName || 'unknown'}] ${detail.context || ''}: ${detail.error?.message || detail.error || 'Unknown'}`,
            stack: detail.error?.stack
        };

        addToPanel(errorInfo);

        sendError({
            message: errorInfo.message,
            url: window.location.href,
            line: 0,
            column: 0,
            stack: errorInfo.stack,
            extra: {
                type: 'component',
                tagName: detail.tagName,
                context: detail.context
            }
        });
    });

    // =========================================================================
    // Reveal errors trapped in hidden containers
    // =========================================================================
    //
    // A server/PHP error is often rendered inline exactly where the failure
    // happened - which may be inside a collapsed accordion, an inactive tab, a
    // <details>, or any display:none/[hidden] container - leaving the message
    // invisible to the user. These helpers walk from the error element up to the
    // document root and force every ancestor visible. Kept framework-free and
    // generic (no site-specific classes): a container hidden by a stylesheet
    // rule is un-hidden by overriding the computed display/visibility, so it
    // works regardless of HOW the ancestor was collapsed.

    const ERROR_SELECTOR = '.error-container, .error-detail, lib-message[type="error"]';

    /**
     * Walk from el up to <html>, forcing every ancestor (and el) visible.
     * @param {Element} el
     */
    function revealAncestors(el) {
        let node = el;
        while (node && node.nodeType === 1 && node !== document.documentElement) {
            if (node.hasAttribute('hidden')) node.removeAttribute('hidden');
            if (node.tagName === 'DETAILS') node.open = true;
            // display:none - inline first, then override a stylesheet/class rule
            if (getComputedStyle(node).display === 'none') {
                node.style.removeProperty('display');
                if (getComputedStyle(node).display === 'none') {
                    node.style.setProperty('display', 'block', 'important');
                }
            }
            if (getComputedStyle(node).visibility === 'hidden') {
                node.style.setProperty('visibility', 'visible', 'important');
            }
            node = node.parentElement;
        }
    }

    /**
     * Reveal any error element currently in (or under) root.
     * @param {ParentNode} [root=document]
     */
    function revealHiddenErrors(root) {
        (root || document).querySelectorAll(ERROR_SELECTOR).forEach(revealAncestors);
    }

    // Reveal errors present at load, then watch for errors injected later (e.g.
    // AJAX-loaded tab/accordion content) and reveal those too.
    function initErrorReveal() {
        revealHiddenErrors(document);
        if (!('MutationObserver' in window) || !document.body) return;
        new MutationObserver(function(mutations) {
            for (const m of mutations) {
                for (const node of m.addedNodes) {
                    if (node.nodeType !== 1) continue;
                    if (node.matches && node.matches(ERROR_SELECTOR)) {
                        revealAncestors(node);
                    } else if (node.querySelector) {
                        revealHiddenErrors(node);
                    }
                }
            }
        }).observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initErrorReveal);
    } else {
        initErrorReveal();
    }

    // =========================================================================
    // Onderhoud: een verzoek dat tijdens een update terugkomt
    // =========================================================================
    // Tijdens een update (maintenance.flag, de poort in _bootstrap.php) antwoordt de server op elk verzoek met 503, Retry-After en de
    // onderhoudspagina. Een gewone pagina toont die zelf, maar een ajax-aanroep, een fetch of een upload in een verborgen iframe krijgt
    // hem terug zonder dat iemand het ziet: de actie is niet uitgevoerd. De wachter herkent dat antwoord bij elk verzoek (fetch,
    // XMLHttpRequest en dus jQuery, en een verborgen iframe met de onderhoudspagina: <meta name="onderhoud">) en zet één melding neer
    // (libToast met id 'onderhoud'). Daarna vraagt hij elke ONDERHOUD_INTERVAL ms ONDERHOUD_CONTROLE op: /cma/blank.php geeft 503
    // zolang de vlag er staat, ook als de poort /cma/ doorlaat. Antwoordt die weer gewoon, dan vervangt "De website is weer
    // beschikbaar" de melding. Er wordt niets opnieuw verstuurd, want dan kon een actie dubbel gebeuren: een verborgen iframe met de
    // onderhoudspagina gaat daarom naar about:blank, anders ververst die pagina zichzelf en loopt een upload na de update verder
    // zonder bestand.
    // Een aanroep met een eigen wachtscherm (loadPage in de CMA) geeft fetch de optie onderhoudZelf: true mee; fetch negeert die.
    // In een iframe (een popup van lib_OpenWindowCentered) gaat de melding naar het bovenste venster, zodat hij daar één keer staat.
    const ONDERHOUD_INTERVAL = 10000;
    const ONDERHOUD_CONTROLE = '/cma/blank.php?onderhoudsvlag=1';
    const ONDERHOUD_TEKST = 'De website wordt bijgewerkt. Wat je net deed, is niet verwerkt. Probeer het over een paar minuten opnieuw.';
    const ONDERHOUD_TERUG = 'De website is weer beschikbaar.';
    const onderhoud = { actief: false };   // de stand van dit venster
    const origFetch = typeof window.fetch === 'function' ? window.fetch : null;

    /** Het antwoord van de onderhoudspoort: 503 met Retry-After (een 503 zonder, of een 502/504, is de server zelf). */
    function isOnderhoudAntwoord(status, retryAfter) {
        return status === 503 && retryAfter !== null && retryAfter !== undefined && retryAfter !== '';
    }

    function onderhoudMelding(soort, tekst, duur) {
        if (window.libToast && typeof window.libToast[soort] === 'function') {
            window.libToast[soort](tekst, { id: 'onderhoud', duration: duur });
        } else if (typeof console !== 'undefined') {
            console.warn('[onderhoud] ' + tekst);   // een pagina zonder library.js (dan ook geen libAlert)
        }
    }

    function onderhoudGemeld() {
        const boven = getTopErrorHandler();
        if (boven && boven.onderhoud && boven !== window.CmaErrorHandler) {
            boven.onderhoud.gemeld();
            return;
        }
        if (onderhoud.actief) {
            return;
        }
        onderhoud.actief = true;
        onderhoudMelding('warning', ONDERHOUD_TEKST, 0);
        setTimeout(onderhoudControleer, ONDERHOUD_INTERVAL);
    }

    function onderhoudControleer() {
        if (!origFetch) {
            return;
        }
        origFetch.call(window, ONDERHOUD_CONTROLE + '&t=' + Date.now(), { cache: 'no-store', credentials: 'same-origin' })
            .then(function (r) { return r.status !== 502 && r.status !== 503 && r.status !== 504; }, function () { return false; })
            .then(function (terug) {
                if (!terug) {
                    setTimeout(onderhoudControleer, ONDERHOUD_INTERVAL);
                    return;
                }
                onderhoud.actief = false;
                onderhoudMelding('success', ONDERHOUD_TERUG, undefined);
            });
    }

    if (origFetch) {
        window.fetch = function (bron, opties) {
            const zelf = !!(opties && opties.onderhoudZelf);
            const begin = Date.now();
            return origFetch.apply(window, arguments).then(function (r) {
                if (!zelf && r && isOnderhoudAntwoord(r.status, r.headers ? r.headers.get('Retry-After') : null)) {
                    onderhoudGemeld();
                }
                return r;
            }, function (fout) {
                onthoudNetwerkFout(fout, bron, opties, begin);
                throw fout;
            });
        };
    }
    if (window.XMLHttpRequest && window.XMLHttpRequest.prototype) {
        const origSend = window.XMLHttpRequest.prototype.send;
        window.XMLHttpRequest.prototype.send = function () {
            if (!this.cmaOnderhoudWacht) {   // één keer per verzoek, ook als het opnieuw verstuurd wordt
                this.cmaOnderhoudWacht = true;
                this.addEventListener('loadend', function () {
                    if (isOnderhoudAntwoord(this.status, this.getResponseHeader('Retry-After'))) {
                        onderhoudGemeld();
                    }
                });
            }
            return origSend.apply(this, arguments);
        };
    }
    // load gaat niet omhoog door het document, maar wel in de vangfase: zo ook een iframe dat later in de pagina komt.
    document.addEventListener('load', function (e) {
        const frame = e.target;
        if (!frame || frame.tagName !== 'IFRAME') {
            return;
        }
        let doc = null;
        try {
            doc = frame.contentDocument;
        } catch (x) {
            return;   // een andere herkomst
        }
        if (!doc || !doc.querySelector('meta[name="onderhoud"]')) {
            return;
        }
        // Een zichtbaar frame (een popup) toont de onderhoudspagina zelf, en die gaat vanzelf verder. De binnenmaat (clientWidth), niet de
        // buitenmaat: een iframe van 0 bij 0 zonder frameborder=0 heeft een rand van 2px en is dan 4 bij 4 groot, terwijl je er niets in ziet.
        const zichtbaar = frame.clientWidth > 1 && frame.clientHeight > 1 && getComputedStyle(frame).visibility !== 'hidden';
        if (zichtbaar) {
            return;
        }
        try {
            frame.contentWindow.location.replace('about:blank');   // niet vanzelf verversen en verder versturen; replace: geen stap terug erbij
        } catch (x) { /* al weg */ }
        onderhoudGemeld();
    }, true);

    // =========================================================================
    // Public API
    // =========================================================================

    window.CmaErrorHandler = {
        revealAncestors: revealAncestors,
        revealHiddenErrors: revealHiddenErrors,
        scope: SCOPE,
        getErrors: function() { return [...panelErrors]; },
        getCount: function() { return panelErrors.length; },

        // Internal: called by iframes to add errors to the top-level panel
        _addToPanel: function(errorInfo) {
            errorInfo.time = new Date().toLocaleTimeString();
            errorInfo.timestamp = Date.now();
            // An error of the other scope (CMA vs. front-end) is stored for that scope, never shown here.
            if (errorInfo.scope && errorInfo.scope !== SCOPE) {
                saveErrorToOtherScope(errorInfo.scope, errorInfo);
                return;
            }

            if (panelErrors.length >= MAX_ERRORS_IN_PANEL) {
                panelErrors.shift();
            }

            panelErrors.push(errorInfo);
            saveErrorsToStorage();

            if (isDevMode()) {
                createErrorPanel();
                updatePanel();
            }
        },

        // Test function to verify error panel is working
        test: function() {
            // cmaLog.log('[CMA Error Handler] Running test...');
            // cmaLog.log('  isDevMode():', isDevMode());
            // cmaLog.log('  panelErrors:', panelErrors.length);
            // cmaLog.log('  errorPanel exists:', !!errorPanel);

            // Force show a test error
            addToPanel({
                type: 'manual',
                message: 'Test error from CmaErrorHandler.test() - if you see this panel, error handling is working!',
                file: 'error-handler.js',
                line: 0
            });

            // cmaLog.log('[CMA Error Handler] Test error added. Panel should be visible at bottom of page.');
            return 'Check bottom of page for red error panel';
        },

        clear: function() {
            panelErrors.length = 0;
            clearStoredErrors(); // Also clear from localStorage
            // Remove the panel from DOM
            if (errorPanel && errorPanel.parentNode) {
                errorPanel.parentNode.removeChild(errorPanel);
            }
            errorPanel = null; // Allow recreation if new errors occur
        },

        toggle: function() {
            if (errorPanel) {
                isMinimized = !isMinimized;
                errorPanel.classList.toggle('minimized', isMinimized);
            }
        },

        copy: function() {
            const text = panelErrors.map(function(err) {
                // Format: [time] TYPE: message, optionally with "at file:line" if file is set
                let output = `[${err.time}] ${err.type.toUpperCase()}: ${err.message}`;
                if (err.file) {
                    output += '\n  at ' + err.file;
                    // Only append line number if it's defined and not empty
                    if (err.line !== undefined && err.line !== null && err.line !== '') {
                        output += ':' + err.line;
                    }
                }
                return output;
            }).join('\n\n');

            const copyBtn = errorPanel ? errorPanel.querySelector('.error-btn-copy') : null;
            // navigator.clipboard is UNDEFINED in insecure contexts (http://, IP
            // hosts), so a bare navigator.clipboard.writeText() throws
            // synchronously and the .catch() below never runs. Guard it and fall
            // back to the legacy execCommand copy.
            (function (t) {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    return navigator.clipboard.writeText(t);
                }
                return new Promise(function (resolve, reject) {
                    try {
                        var ta = document.createElement('textarea');
                        ta.value = t;
                        ta.style.position = 'fixed';
                        ta.style.top = '-1000px';
                        ta.style.opacity = '0';
                        document.body.appendChild(ta);
                        ta.focus();
                        ta.select();
                        var ok = document.execCommand('copy');
                        document.body.removeChild(ta);
                        ok ? resolve() : reject(new Error('execCommand copy failed'));
                    } catch (e) { reject(e); }
                });
            })(text).then(function() {
                if (copyBtn) {
                    copyBtn.innerHTML = '<span class="lnr lnr-checkmark-circle"></span> Gekopieerd';
                    setTimeout(function() { copyBtn.innerHTML = '<span class="lnr lnr-copy"></span> Copy'; }, 2000);
                }
            }).catch(function(err) {
                // Clipboard.writeText can fail on http://, when the page
                // is not focused, or when policy blocks it. The user
                // clicked Copy — they get no clue if we eat it silently.
                if (copyBtn) {
                    copyBtn.innerHTML = '<span class="lnr lnr-cross-circle"></span> Mislukt';
                    setTimeout(function() { copyBtn.innerHTML = '<span class="lnr lnr-copy"></span> Copy'; }, 2000);
                }
                if (typeof cmaLog !== 'undefined' && cmaLog.warn) {
                    cmaLog.warn('error-handler copy failed:', (err && err.message) || err);
                }
            });
        },

        // Manual error reporting
        report: function(type, message, extra) {
            const errorInfo = {
                type: type || 'manual',
                message: message,
                stack: extra?.stack
            };
            addToPanel(errorInfo);
            sendError({
                message: message,
                url: window.location.href,
                line: 0,
                column: 0,
                stack: extra?.stack || '',
                extra: Object.assign({ type: 'manual' }, extra || {})
            });
        },

        // API error reporting helper
        reportApiError: function(url, status, message) {
            const errorInfo = {
                type: 'api',
                message: `${status} ${message} - ${url}`,
                file: url
            };
            addToPanel(errorInfo);
        },

        // Warning reporting (non-critical issues)
        reportWarning: function(message, context) {
            const errorInfo = {
                type: 'warning',
                message: message,
                file: context?.source || context?.url || null
            };
            addToPanel(errorInfo);
            // Also log to console in dev mode
            if (isDevMode()) {
                cmaLog.warn('[CMA Warning]', message, context || '');
            }
        },

        // Server-side error reporting (not found, validation errors, etc.)
        reportServerError: function(source, message, context) {
            const errorInfo = {
                type: 'api',
                message: `[${source}] ${message}`,
                file: context?.url || window.location.href,
                stack: context?.debug ? JSON.stringify(context.debug, null, 2) : null
            };
            addToPanel(errorInfo);
            // Send to server log as well
            sendError({
                message: `[Server] ${source}: ${message}`,
                url: context?.url || window.location.href,
                line: 0,
                column: 0,
                stack: '',
                extra: Object.assign({ type: 'server', source: source }, context || {})
            });
        },

        // Report "not found" type errors (form, record, field, etc.)
        reportNotFound: function(what, identifier, context) {
            const message = `${what} niet gevonden: ${identifier}`;
            const errorInfo = {
                type: 'warning',
                message: message,
                file: context?.source || context?.url || null
            };
            addToPanel(errorInfo);
            if (isDevMode()) {
                cmaLog.warn('[CMA Not Found]', what, identifier, context || '');
            }
        },

        isDevMode: isDevMode,
        // De wachter bij onderhoud: gemeld() vanuit een iframe, isAntwoord() en de stand voor tests.
        onderhoud: {
            gemeld: onderhoudGemeld,
            isAntwoord: isOnderhoudAntwoord,
            isActief: function () { return onderhoud.actief; }
        },
        show: function() {
            if (isDevMode()) {
                createErrorPanel();
                isMinimized = false;
                if (errorPanel) errorPanel.classList.remove('minimized');
            }
        }
    };

    // Legacy API compatibility
    window.cmaLogError = function(message, extra) {
        window.CmaErrorHandler.report('manual', message, extra);
    };

    // Show panel if there are persisted errors from previous page
    if (isDevMode() && panelErrors.length > 0) {
        // Wait for DOM to be ready before showing panel
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', function() {
                createErrorPanel();
                updatePanel();
            });
        } else {
            createErrorPanel();
            updatePanel();
        }
    }

    // Log initialization - always log in dev mode for debugging
    // Use console directly here since cmaLog may not be loaded yet
    if (isDevMode() && typeof console !== 'undefined') {
        // console.log('[CMA Error Handler] Loaded | DevMode:', isDevMode(),
        //     '| Persisted errors:', panelErrors.length,
        //     '| Host:', window.location.hostname);
        // console.log('[CMA Error Handler] Run CmaErrorHandler.test() to verify error panel');
    }

})();
