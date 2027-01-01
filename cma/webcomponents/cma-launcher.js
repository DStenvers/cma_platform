/**
 * <cma-launcher> — the BIG searchable menu (tools AND reports).
 *
 * A searchable panel listing a catalog of items grouped into sections. It fills
 * its host box (.launcher-host, e.g. #tools in tools.php, #reports in
 * reports.php) and overlays the iframe named by `target`. Picking an item loads
 * its href into that iframe, hides the menu and writes the item's deep-link
 * `url` to the address bar.
 *
 * Attributes: catalog-url, target (iframe selector), search-placeholder,
 *   search-source (CSS-selector van een zoekveld buiten het menu, bv. in de toolbar: het menu rendert dan geen eigen zoekveld),
 * aria-label, empty-text.
 *
 * Light DOM on purpose: document CSS provides the lnr icon glyphs and theme
 * variables; the panel is styled by namespaced .cma-launcher__* rules in
 * cma/assets/css/main.css.
 *
 * Public API: open(), close(), toggle(), isOpen().
 */
(function () {
    'use strict';

    if (customElements.get('cma-launcher')) return;

    var DEFAULT_CATALOG_URL = '/cma/api/tools-catalog.php';

    // Work out the deep-link for a catalog href. Form-backed items route through
    // tools.php (/cma/tools?form=…); tool pages through /cma/tools?tool=<name>.
    function resolveNav(href) {
        if (!href) return null;
        // Site-specific tools live at the site root (/tools/…, outside /cma/) or
        // are full URLs — plain scripts, not CMA pages. Open them in a new tab.
        if (/^https?:\/\//i.test(href) || href.charAt(0) === '/') {
            return { external: true, url: href };
        }
        if (href.indexOf('form.php?form=') === 0) {
            var f = href.match(/form=([^&]+)/);
            var fn = f ? f[1] : null;
            // Route form tiles THROUGH tools.php so the form loads inside the
            // tools chrome (the "Menu" button stays available). The canonical
            // /cma/form/<form> route still works directly — forms are callable
            // both ways.
            return { url: fn ? '/cma/tools?form=' + encodeURIComponent(fn) : null };
        }
        var base = href.split('?')[0];
        var m = base.match(/tools\/tools_([^.]+)\.php$/) || base.match(/tools\/([^.]+)\.php$/);
        if (m) {
            var tool = m[1];
            // Preserve any extra query params (e.g. tools_backup.php?tab=manage) —
            // tools.php forwards them to the iframe src.
            var extra = href.indexOf('?') !== -1 ? '&' + href.substring(href.indexOf('?') + 1) : '';
            return { url: '/cma/tools?tool=' + encodeURIComponent(tool) + extra };
        }
        return { url: null };
    }

    class CmaLauncher extends HTMLElement {
        constructor() {
            super();
            this._loaded = false;
            this._open = false;
            this._onKeydown = this._onKeydown.bind(this);
        }

        connectedCallback() {
            this._catalogUrl = this.getAttribute('catalog-url') || DEFAULT_CATALOG_URL;
            this._target = this.getAttribute('target') || null;
            this._searchPlaceholder = this.getAttribute('search-placeholder') || 'Zoek een tool…';
            this._ariaLabel = this.getAttribute('aria-label') || 'Alle beheerstools';
            this._emptyText = this.getAttribute('empty-text') || 'Geen items beschikbaar.';
            this._searchSource = this.getAttribute('search-source') || '';
            this._bindExternalSearch();
            this._syncExternalSearch();
        }

        // Het zoekveld: een extern veld (search-source, bv. in de toolbar) of het veld in het menu zelf.
        _externalSearch() {
            return this._searchSource ? document.querySelector(this._searchSource) : null;
        }

        _searchEl() {
            return this._externalSearch() || this.querySelector('.cma-launcher__search');
        }

        // Een zoekveld buiten het menu hoort bij het menu: alleen zichtbaar als het menu open is. Staat er een tool in het venster, dan is het
        // veld weg; Alle tools / Alle rapporten opent het menu weer en daarmee het veld.
        _syncExternalSearch() {
            var ext = this._externalSearch();
            if (ext) ext.hidden = !this._open;
        }

        _searchTerm(search, e) {
            // <lib-search-input> levert de term via detail.value; de native <input> erin laat hem zonder detail
            // bubbelen. Zonder terugval krijgt het filter stil '' en werkt zoeken-tijdens-typen niet meer.
            return (e && e.detail && typeof e.detail.value === 'string') ? e.detail.value
                : (e && e.target && typeof e.target.value === 'string') ? e.target.value
                : (search && typeof search.value === 'string' ? search.value : '');
        }

        // Extern zoekveld: typen filtert en opent het menu (de resultaten staan in het menu); Enter opent het
        // eerste treffer; Escape wist eerst de term en sluit daarna pas het menu. Eén keer per veld gekoppeld.
        _bindExternalSearch() {
            var search = this._externalSearch();
            var self = this;
            if (!search || search.__cmaLauncherBound === this) return;
            search.__cmaLauncherBound = this;
            search.addEventListener('input', function (e) {
                var term = self._searchTerm(search, e);
                if (!self._open) {
                    self.open(); // laadt de catalogus en past de term toe (zie open())
                    return;
                }
                self._applyFilter(term);
            });
            search.addEventListener('search', function () {
                var first = self.querySelector('.cma-launcher__item:not([hidden])');
                if (first) first.click();
            });
            search.addEventListener('keydown', function (e) {
                if (e.key !== 'Escape' || self._open) return; // open: _onKeydown (capture) handelt het af
                if (self._searchTerm(search) && typeof search.clear === 'function') search.clear();
            });
        }

        isOpen() { return this._open; }

        _targetEl() {
            return this._target ? document.querySelector(this._target) : null;
        }

        async open() {
            if (this._open) return;
            this._open = true;
            this._syncExternalSearch();
            // The menu sits over its host box; the target iframe stays mounted
            // underneath, so there is no iframe show/hide state to keep in sync.
            this.classList.add('is-open');
            if (!this._loaded) {
                this._renderShell('<div class="cma-launcher__loading">Laden…</div>');
                await this._loadCatalog();
                // The catalog load is async: if we were toggled shut while it ran,
                // abort the rest of open() so a dismissed menu isn't resurrected.
                if (!this._open) return;
            }
            document.addEventListener('keydown', this._onKeydown, true);
            var search = this._searchEl();
            if (search) {
                if (this._externalSearch()) {
                    // Wie typend het menu opent, houdt zijn term: filter op wat er al staat.
                    this._applyFilter(this._searchTerm(search));
                } else {
                    if (typeof search.clear === 'function') search.clear();
                    this._applyFilter('');
                }
                if (typeof search.focus === 'function') search.focus();
            }
            // Highlight the item for whatever is currently open.
            this._markActive();
        }

        // Does a catalog item's target point at what's open in the iframe?
        _activeMatches(el) {
            var t = this._targetEl();
            var src = el.getAttribute('data-src') || '';
            return !!(t && src && (t.getAttribute('src') || '') === src);
        }

        _markActive() {
            var self = this;
            this.querySelectorAll('.cma-launcher__item').forEach(function (a) {
                a.classList.toggle('is-active', self._activeMatches(a));
            });
        }

        close() {
            if (!this._open) return;
            this._open = false;
            this._syncExternalSearch();
            this.classList.remove('is-open');
            document.removeEventListener('keydown', this._onKeydown, true);
            // Nothing else to do: closing just hides the panel (display:none via the
            // dropped .is-open class), revealing the always-mounted iframe underneath.
        }

        toggle() { this._open ? this.close() : this.open(); }

        _onKeydown(e) {
            if (e.key !== 'Escape') return;
            // Escape breekt eerst het ZOEKEN af, pas daarna sluit hij het menu. Deze
            // listener hangt op document in de capture-fase (zie open()), dus hij is aan
            // de beurt vóór het zoekveld: zonder onderscheid sluit Escape meteen het hele
            // menu terwijl de gebruiker alleen zijn zoekterm wilde wissen. Juist bij een
            // term zonder treffers is dat de eerste reflex, en dan moet je het menu
            // opnieuw openen om verder te zoeken.
            var search = this._searchEl();
            var term = (search && typeof search.value === 'string') ? search.value : '';
            if (term) {
                e.preventDefault();
                // De capture-fase afkappen, anders wist het zoekveld zichzelf daarna
                // nog een tweede keer met zijn eigen Escape-afhandeling.
                e.stopPropagation();
                if (typeof search.clear === 'function') { search.clear(); } else { search.value = ''; }
                this._applyFilter('');
                if (typeof search.focus === 'function') search.focus();
                return;
            }
            e.preventDefault();
            this.close();
        }

        async _loadCatalog() {
            try {
                var resp = await fetch(this._catalogUrl, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                var data = await resp.json();
                if (!data || !data.success) throw new Error((data && data.error) || 'Kon de lijst niet laden');
                this._renderCatalog(data.groups || []);
                this._loaded = true;
            } catch (err) {
                this._renderShell('<div class="cma-launcher__error">Kon de lijst niet laden: ' +
                    this._esc(err && err.message ? err.message : 'onbekende fout') + '</div>');
            }
        }

        _esc(s) {
            return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        }

        _renderShell(bodyHtml) {
            this.innerHTML =
                '<div class="cma-launcher__panel" role="dialog" aria-modal="false" aria-label="' + this._esc(this._ariaLabel) + '">' +
                    // Met het zoekveld in de toolbar (search-source) is er geen kop: het menu sluit via de knop in de toolbar (Alle tools / Alle
                    // rapporten, die schakelt) en met Escape. Alleen met een eigen zoekveld in het menu staat de kop er, met het veld en het kruisje.
                    (this._externalSearch() ? '' :
                    '<div class="cma-launcher__head">' +
                        '<lib-search-input class="cma-launcher__search" icon="left" placeholder="' + this._esc(this._searchPlaceholder) + '" aria-label="' + this._esc(this._searchPlaceholder) + '"></lib-search-input>' +
                        '<a href="javascript:void(0)" class="cma-launcher__close" data-close aria-label="Sluiten" title="Sluiten"><span class="cma-launcher__close-x"></span></a>' +
                    '</div>') +
                    '<div class="cma-launcher__body">' + bodyHtml + '</div>' +
                '</div>';
            this._wire();
        }

        // Flatten one level of sub-folders into their own sections (e.g.
        // Developer -> Testen) so the mega-menu stays a flat grid of groups.
        _collectGroups(nodes, prefix, out) {
            (nodes || []).forEach(function (node) {
                if (node.type === 'folder') {
                    var title = prefix ? prefix + ' · ' + node.label : node.label;
                    var items = (node.children || []).filter(function (c) { return c.type === 'item'; });
                    if (items.length) out.push({ title: title, icon: node.icon, items: items });
                    var subs = (node.children || []).filter(function (c) { return c.type === 'folder'; });
                    if (subs.length) this._collectGroups(subs, title, out);
                }
            }, this);
        }

        // Resolve one catalog item to its navigation descriptor: the iframe src,
        // or a new tab for site-root / absolute hrefs.
        _resolveNav(it) {
            // Site-tool met target "R" en een href vanaf de site-root: in het tools-venster laden i.p.v. een nieuw tabblad. De deeplink
            // is de tools-route met het pad (tools.php laadt een ?tool= met .php zo in het venster), zodat Terug en vernieuwen hem houden.
            if (it.target === 'R' && it.href && it.href.charAt(0) === '/' && it.href.charAt(1) !== '/') {
                return { src: it.href, url: it.url || '/cma/tools?tool=' + it.href };
            }
            var nav = resolveNav(it.href);
            if (nav && nav.external) return nav;
            // The deep-link comes from the item's own url, falling back to the
            // tools route (/cma/tools?tool=…).
            return { src: it.href || '', url: it.url || (nav && nav.url) || null };
        }

        _renderCatalog(groups) {
            var flat = [];
            this._collectGroups(groups, '', flat);
            var self = this;
            var html = flat.map(function (g) {
                var items = g.items.map(function (it) {
                    var nav = self._resolveNav(it);
                    var ext = nav && nav.external;
                    // data-tooltip, niet title: dat is de tooltip die de rest van de CMA ook
                    // gebruikt (style.css), dus dezelfde vorm en geen browser-vertraging.
                    var badge = it.badge ? '<span class="cma-launcher__badge" data-tooltip="Toegangsniveau">' + self._esc(it.badge) + '</span>' : '';
                    var icon = it.icon ? '<span class="cma-launcher__item-icon lnr ' + self._esc(it.icon) + '"></span>' : '';
                    var linkHref = ext ? (nav.url || it.href || '#') : (nav.url || nav.src || '#');
                    return '<a class="cma-launcher__item" href="' + self._esc(linkHref) + '"' +
                        (ext ? ' target="_blank" rel="noopener" data-external="1"' : '') +
                        ' data-src="' + self._esc(ext ? '' : nav.src) + '"' +
                        ' data-url="' + self._esc(nav.url || '') + '"' +
                        ' data-search="' + self._esc((it.label || '').toLowerCase()) + '"' +
                        // een lange naam wordt in het menu afgekapt: de hele naam staat in de title
                        ' title="' + self._esc(it.label || '') + '">' +
                        icon + '<span class="cma-launcher__item-label">' + self._esc(it.label) + '</span>' + badge +
                        '</a>';
                }).join('');
                var gicon = g.icon ? '<span class="lnr ' + self._esc(g.icon) + '"></span> ' : '';
                return '<section class="cma-launcher__group">' +
                    '<h3 class="cma-launcher__group-title">' + gicon + self._esc(g.title) + '</h3>' +
                    '<div class="cma-launcher__items">' + items + '</div>' +
                    '</section>';
            }).join('');
            this._renderShell(html || '<div class="cma-launcher__error">' + this._esc(this._emptyText) + '</div>');
        }

        _wire() {
            var self = this;
            this.querySelectorAll('[data-close]').forEach(function (el) {
                el.addEventListener('click', function () { self.close(); });
            });
            var search = this.querySelector('.cma-launcher__search');
            if (search) {
                // <lib-search-input> emits 'input' (detail.value) per keystroke and
                // 'search' on Enter.
                search.addEventListener('input', function (e) {
                    self._applyFilter(self._searchTerm(search, e));
                });
                search.addEventListener('search', function () {
                    var first = self.querySelector('.cma-launcher__item:not([hidden])');
                    if (first) first.click();
                });
            }
            this.querySelectorAll('.cma-launcher__item').forEach(function (a) {
                a.addEventListener('click', function (e) {
                    // External site tools are real <a target="_blank"> links — let
                    // the browser open the new tab; just close the launcher.
                    if (a.getAttribute('data-external')) { self.close(); return; }
                    e.preventDefault();
                    self._navigate(a.getAttribute('data-src'), a.getAttribute('data-url'));
                });
            });
        }

        _applyFilter(term) {
            term = (term || '').trim().toLowerCase();
            this.querySelectorAll('.cma-launcher__group').forEach(function (group) {
                var any = false;
                group.querySelectorAll('.cma-launcher__item').forEach(function (item) {
                    var match = !term || (item.getAttribute('data-search') || '').indexOf(term) !== -1;
                    item.hidden = !match;
                    if (match) any = true;
                });
                group.hidden = !any;
            });
        }

        _navigate(src, url) {
            var target = this._targetEl();
            var ander = !!(target && src && target.getAttribute('src') !== src);
            if (ander) {
                this._showIframeSpinner(target);
                this._laadInFrame(target, src);
            }
            // Eerst het zoekveld leeg, dan sluiten: leegmaken stuurt een input-gebeurtenis, en die opent een gesloten menu weer
            // (zoeken-tijdens-typen). Sluiten verbergt het menu en toont het iframe, dat nu src laadt.
            var ext = this._externalSearch();
            if (ext) {
                if (typeof ext.clear === 'function') { ext.clear(); } else { ext.value = ''; }
                this._applyFilter('');
            }
            this.close();
            // Het nieuwe adres: de schil (main.js) zet er een stap in de geschiedenis van, zodat Terug de vorige keuze weer laadt
            // (cma-navigatie, annuleerbaar). Zonder schil zet de launcher het adres zelf, zonder nieuwe stap.
            if (url && ander) {
                var gemeld = new CustomEvent('cma-navigatie', { bubbles: true, cancelable: true, detail: { url: url } });
                if (this.dispatchEvent(gemeld)) {
                    try { history.replaceState(null, '', url); } catch (e) {}
                }
            }
        }

        // Overlay a spinner on the iframe host while the selected tool loads.
        // Some tools (e.g. "Cache leegmaken") do all their work server-side before
        // emitting any HTML, so the iframe stays blank for several seconds — this
        // gives immediate feedback. Hidden on the iframe's `load` event; a 150ms
        // show-delay avoids a flash for fast tools, and a timeout is a safety net.
        // Een nieuw adres in het iframe zonder eigen stap in de geschiedenis van de browser. Alleen src zetten voegt er een toe, en dan
        // liep Terug eerst door het iframe terug in plaats van naar de vorige keuze. Even uit het document en terug maakt er een nieuw
        // venster van, en de eerste pagina van een nieuw venster telt niet als stap. Het element blijft hetzelfde, met zijn listeners.
        _laadInFrame(frame, src) {
            var ouder = frame.parentNode;
            var erna = frame.nextSibling;
            if (ouder) ouder.removeChild(frame);
            frame.setAttribute('src', src);
            if (ouder) ouder.insertBefore(frame, erna);
        }

        _showIframeSpinner(iframe) {
            var host = iframe.parentNode;
            if (!host) return;
            var self = this;
            var sp = host.querySelector('.cma-launcher__iframe-spinner');
            if (!sp) {
                sp = document.createElement('div');
                sp.className = 'cma-launcher__iframe-spinner';
                sp.setAttribute('role', 'status');
                sp.setAttribute('aria-live', 'polite');
                // delay="0": het wachten van 150ms zit al op deze laag, zodat ook
                // het dekkende vlak eronder niet flitst bij een snelle tool.
                sp.innerHTML = '<lib-loader active delay="0" size="medium" text="Laden&hellip;"></lib-loader>';
                sp.style.display = 'none';
                host.appendChild(sp);
            }
            clearTimeout(this._spinnerShowTimer);
            clearTimeout(this._spinnerHideTimer);
            this._spinnerShowTimer = setTimeout(function () { sp.style.display = 'flex'; }, 150);
            var hide = function () {
                clearTimeout(self._spinnerShowTimer);
                clearTimeout(self._spinnerHideTimer);
                sp.style.display = 'none';
            };
            iframe.addEventListener('load', hide, { once: true });
            this._spinnerHideTimer = setTimeout(hide, 60000);
        }
    }

    customElements.define('cma-launcher', CmaLauncher);
})();
