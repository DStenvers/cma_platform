//   versie 3.0.59 - 26 december 2025
//
//
// =========================================================================
// lib_AssetUrl(pad): een platformbestand dat JavaScript zelf laadt (een webcomponent, lib-toaster, lib-dialog, ckeditor) met de
// versie erachter (?v=), zodat de browser een nieuwe versie ophaalt. Zonder versie bleef zo'n bestand tot een jaar in de
// browsercache (web.config: max-age van een jaar). De versie is window.libAssetVersie (de commit van het platform, gezet door de
// pagina: AssetVersie::script() in de site, bovenaan de bundel van cma/minify.php); zonder die waarde de ?v= van library.js zelf.
// Een pad dat al een v= heeft, blijft zoals het is.
// =========================================================================
var lib_AssetUrl_eigenVersie = (function () {
    var m = /[?&]v=([^&#]+)/.exec((document.currentScript && document.currentScript.src) || '');
    return m ? decodeURIComponent(m[1]) : '';
})();
function lib_AssetUrl(pad) {
    pad = String(pad || '');
    var versie = window.libAssetVersie || lib_AssetUrl_eigenVersie;
    if (!pad || !versie || /[?&]v=/.test(pad)) { return pad; }
    return pad + (pad.indexOf('?') < 0 ? '?' : '&') + 'v=' + encodeURIComponent(versie);
}

// =========================================================================
// libAlert / libConfirm / libPrompt — lui-ladende stubs
// -------------------------------------------------------------------------
// Deze drie wonen in webcomponents/lib-dialog.js. Pagina's die dat bestand niet
// toevallig insluiten kregen "libAlert is not defined" — en juist in een
// foutafhandeling, waardoor de gebruiker de échte oorzaak nooit zag. Het
// alternatief (op elke pagina een <script> toevoegen, of overal
// `if (typeof libAlert !== 'undefined')` schrijven) is niet vol te houden.
//
// Daarom: definieer ze hier als stub die lib-dialog bij de EERSTE aanroep laadt
// en het verzoek daarna doorgeeft. Wie lib-dialog wél zelf insluit, merkt niets:
// dan bestaat LibDialog al en wordt er niets geladen. lib-dialog brengt zijn eigen
// styling mee (shadow DOM), dus er hoeft geen CSS mee.
//
// De echte functies geven een Promise terug; de stubs dus ook, zodat
// `await libConfirm(...)` en `.then(...)` blijven werken.
(function () {
    // Al aanwezig? Dan is lib-dialog expliciet ingesloten: geen stubs voor de dialogen (wel voor libToast, hieronder).
    var dialogAl = !!window.LibDialog;

    // Pad afleiden van ONS eigen script-element: library.js en library.min.js staan
    // beide in /library/, met lib-dialog in /library/webcomponents/. Laad de variant
    // die past bij hoe wij zelf geladen zijn (min bij min), zodat de
    // serve-raw-when-stale-regel van het project intact blijft.
    // Zit library.js in een bundel (minify.php, lib_AssetBundle), dan is ons script-element de bundel en klopt die map niet:
    // dan de vaste plek /library/webcomponents/.
    var eigenSrc = (document.currentScript && document.currentScript.src) || '';
    var losBestand = /\/library(\.min)?\.js(\?|$)/.test(eigenSrc);
    var basis = losBestand ? eigenSrc.replace(/[^\/]*$/, '') + 'webcomponents/' : '/library/webcomponents/';
    var min = /\.min\.js(\?|$)/.test(eigenSrc);
    var url = basis + (min ? 'lib-dialog.min.js' : 'lib-dialog.js');

    var bezig = null;   // één laadbelofte, ook als er drie dialogen tegelijk komen
    function laadDialog() {
        if (window.LibDialog) { return Promise.resolve(); }
        if (bezig) { return bezig; }
        bezig = new Promise(function (klaar, mislukt) {
            var el = document.createElement('script');
            el.src = lib_AssetUrl(url);
            el.onload = function () { klaar(); };
            el.onerror = function () {
                bezig = null;   // volgende poging mag het opnieuw proberen
                mislukt(new Error('lib-dialog kon niet geladen worden: ' + url));
            };
            (document.head || document.documentElement).appendChild(el);
        });
        return bezig;
    }

    // Valt lib-dialog niet te laden, dan nog steeds iets tonen: een stille fout is
    // erger dan een lelijke melding, zeker omdat dit meestal een foutmelding IS.
    function terugval(methode, bericht, opties) {
        if (methode === 'confirm') { return Promise.resolve(window.confirm(bericht)); }
        if (methode === 'prompt')  { return Promise.resolve(window.prompt(bericht)); }
        if (methode === 'choice')  {
            // Knoppen als genummerde lijst; het nummer kiest.
            var knoppen = ((opties && opties.buttons) || ['OK']).map(function (b) { return (b && typeof b === 'object') ? b : { label: String(b), value: b }; });
            var nr = window.prompt(bericht + '\n\n' + knoppen.map(function (b, i) { return (i + 1) + '. ' + b.label; }).join('\n'));
            var k = knoppen[parseInt(nr, 10) - 1];
            return Promise.resolve(k ? ('value' in k ? k.value : k.label) : null);
        }
        (window.modal_alert || window.alert)(bericht);
        return Promise.resolve();
    }

    function maakStub(methode) {
        return function (bericht, opties) {
            return laadDialog().then(function () {
                return window.LibDialog[methode](bericht, opties);
            }).catch(function () {
                return terugval(methode, bericht, opties);
            });
        };
    }

    if (!dialogAl) {
        window.libAlert   = maakStub('alert');
        window.libConfirm = maakStub('confirm');
        window.libPrompt  = maakStub('prompt');
        window.libChoice  = maakStub('choice');
    }

    // libToast: ook zonder lib-toaster.js op de pagina te gebruiken. De eerste aanroep laadt het script (dat window.libToast
    // door de echte vervangt) en geeft de melding dan door. Lukt laden niet, dan de melding als libAlert: liever een dialoog
    // dan een stille fout.
    if (!window.libToast) {
        var toastUrl = basis + (min ? 'lib-toaster.min.js' : 'lib-toaster.js');
        var toastBezig = null;
        var laadToaster = function () {
            if (toastBezig) { return toastBezig; }
            toastBezig = new Promise(function (klaar, mislukt) {
                var el = document.createElement('script');
                el.src = lib_AssetUrl(toastUrl);
                el.onload = function () { klaar(); };
                el.onerror = function () { toastBezig = null; mislukt(new Error('lib-toaster kon niet geladen worden: ' + toastUrl)); };
                (document.head || document.documentElement).appendChild(el);
            });
            return toastBezig;
        };
        var stub = {};
        var toastStub = function (methode) {
            return function () {
                var args = arguments;
                laadToaster().then(function () {
                    if (window.libToast && window.libToast !== stub) { window.libToast[methode].apply(window.libToast, args); }
                }).catch(function () {
                    if (methode === 'clear' || methode === 'configure') { return; }
                    // Een melding met { html: true } als tekst, zonder de opmaak.
                    var opties = methode === 'show' ? args[2] : args[1], tekst = String(args[0] || '');
                    if (opties && typeof opties === 'object' && opties.html) { tekst = new DOMParser().parseFromString(tekst, 'text/html').body.textContent || ''; }
                    window.libAlert(tekst);
                });
            };
        };
        ['show', 'info', 'success', 'warning', 'error', 'validation', 'clear', 'configure'].forEach(function (m) { stub[m] = toastStub(m); });
        window.libToast = stub;
    }
})();

// =========================================================================
// libTooltip — de tooltip van site en CMA: voor data-tooltip én title
// -------------------------------------------------------------------------
// Elk element met data-tooltip="tekst" of title="tekst" krijgt deze tooltip in plaats van die van de browser: één element
// met position:fixed (.lib-tooltip, opmaak in lib-components.css), altijd bovenop. data-tooltip-pos: bottom (standaard),
// top, left of right.
//  - Plaats: de gevraagde kant; past hij daar niet, dan de andere kant (of de kant met de meeste ruimte), en langs de rand
//    geschoven tot hij in beeld is. Het pijltje blijft naar het element wijzen.
//  - In een iframe van dezelfde site (een popup, een zijpaneel) tekent hij zich in het bovenste venster dat zijn opmaak
//    heeft, op de plek van het element: zo valt hij niet weg aan de rand van de popup.
//  - Muis: na een korte pauze (meteen als er net een tooltip stond), weg bij het verlaten. Staat er een link in, dan blijft
//    hij staan zolang de muis erin is. Toetsenbord: bij focus met Tab; Esc sluit; Enter of spatie op een element met
//    role="button" dat zelf niets doet, toont of sluit hem. Aanraken (geen hover): een tik op een element dat zelf niets
//    doet (geen link, knop, veld of onclick) toont hem, een tik ernaast, nog een tik of scrollen sluit hem; een tik op een
//    knop doet gewoon wat de knop doet.
//  - Inhoud: tekst (regels blijven regels), of eenvoudige HTML (b, strong, i, em, u, small, br, p, ul, ol, li, a); andere
//    tags worden tekst, een link opent in een nieuw tabblad. Met data-tooltip-tekst altijd als tekst (wat iemand zelf typte).
//  - title: alleen zolang de tooltip staat is title weg (anders toont de browser hem ook), daarna staat hij er weer. Code die
//    in die tijd title leest of zet (el.title, get-/set-/has-/removeAttribute), werkt met de bewaarde waarde, en een nieuwe
//    title staat meteen in de tooltip. Een klik met de muis op iets met een gewone title sluit de tooltip, zoals bij de
//    browser, tot de muis het element verlaat. Niet voor webcomponenten (een tag met '-'): die lezen hun title zelf.
// De regels voor [data-tooltip]::after in lib-components.css zijn de terugval zonder JavaScript. De CMA gebruikt deze
// tooltip ook (cmaTooltips in cma-utils.js geeft door).
window.libTooltip = window.libTooltip || (function () {
    var PAUZE = 250, WEG = 60, WEG_INTERACTIEF = 250, GAT = 9, RAND = 6, NA_TIK = 800;
    var BRON = '[data-tooltip], [title], [data-lib-titel]';
    var DOET = 'a[href], button, input, select, textarea, summary, [onclick], [contenteditable=""], [contenteditable="true"]';
    var HTML = { B: 1, STRONG: 1, I: 1, EM: 1, U: 1, SMALL: 1, BR: 1, P: 1, UL: 1, OL: 1, LI: 1, A: 1, SPAN: 1, DIV: 1 };
    var tip = null, tekst = null, tekenWin = null, vreemd = null;
    var actief = null, wacht = null, vast = false, interactief = false;
    var toonTimer = null, verbergTimer = null, laatstWeg = 0, laatsteTik = 0, tikBegin = null, gestart = false, geklikt = null;
    var EP = Element.prototype, ATTR = ['getAttribute', 'hasAttribute', 'setAttribute', 'removeAttribute'];

    // Het element met de tooltip bij een doel, of null.
    function bron(doel) {
        if (!doel || typeof doel.closest !== 'function') { return null; }
        var el = doel.closest(BRON);
        if (!el || el === document.documentElement || el === document.body) { return null; }
        if (el.tagName.indexOf('-') > -1 || el.tagName === 'IFRAME') { return null; }
        return tekstVan(el) ? el : null;
    }
    function attr(el, n) { return EP.getAttribute.call(el, n); }
    function tekstVan(el) {
        return attr(el, 'data-tooltip') || attr(el, 'data-lib-titel') || attr(el, 'title') || '';
    }
    // De title gaat weg zolang de tooltip staat (anders toont de browser er een tweede naast), en daarna terug. Code die in die tijd
    // de title leest of zet (el.title, getAttribute, setAttribute, hasAttribute, removeAttribute), werkt met de bewaarde waarde;
    // een nieuwe title staat meteen in de tooltip.
    function isTitel(n) { return String(n).toLowerCase() === 'title'; }
    function zetTitel(el, v) {
        EP.setAttribute.call(el, 'data-lib-titel', String(v));
        if (el === actief) {
            if (tekstVan(el)) { vul(tekstVan(el), '', EP.hasAttribute.call(el, 'data-tooltip-tekst')); plaats(el, tekenWin || window); }
            else { verberg(true); }
        }
    }
    function neem(el) {
        if (el._libTitel || !EP.hasAttribute.call(el, 'title')) { return; }
        EP.setAttribute.call(el, 'data-lib-titel', attr(el, 'title'));
        EP.removeAttribute.call(el, 'title');
        el._libTitel = true;
        try {
            Object.defineProperty(el, 'title', { configurable: true, get: function () { return attr(el, 'data-lib-titel') || ''; },
                set: function (v) { zetTitel(el, v); } });
        } catch (e) { /* dan alleen de attributen */ }
        el.getAttribute = function (n) { return isTitel(n) ? attr(this, 'data-lib-titel') : EP.getAttribute.apply(this, arguments); };
        el.hasAttribute = function (n) { return isTitel(n) ? EP.hasAttribute.call(this, 'data-lib-titel') : EP.hasAttribute.apply(this, arguments); };
        el.setAttribute = function (n, v) { if (isTitel(n)) { zetTitel(this, v); } else { EP.setAttribute.apply(this, arguments); } };
        el.removeAttribute = function (n) {
            if (!isTitel(n)) { return EP.removeAttribute.apply(this, arguments); }
            EP.removeAttribute.call(this, 'data-lib-titel');
            if (this === actief && !tekstVan(this)) { verberg(true); }
        };
    }
    function geef(el) {
        if (!el) { return; }
        if (el._libTitel) {
            el._libTitel = false;
            delete el.title;
            ATTR.forEach(function (m) { delete el[m]; });
            if (EP.hasAttribute.call(el, 'data-lib-titel')) {
                if (!EP.hasAttribute.call(el, 'title')) { EP.setAttribute.call(el, 'title', attr(el, 'data-lib-titel')); }
                EP.removeAttribute.call(el, 'data-lib-titel');
            }
        }
        el.classList.remove('js-tooltip-active');
        if (el._libTooltipAria) { el.removeAttribute('aria-describedby'); el._libTooltipAria = false; }
    }
    // Doet een tik op doel zelf iets: een link, knop, veld of onclick (ook eromheen), of een label tussen doel en het
    // element met de tooltip (een uitleg-icoon in een label toont zijn uitleg)?
    function doet(doel, el) {
        if (doel.closest(DOET)) { return true; }
        for (var n = doel; n && n !== el.parentNode; n = n.parentNode) {
            if (n.nodeType === 1 && n.tagName === 'LABEL') { return true; }
        }
        return false;
    }

    // Het venster waarin de tooltip komt: het bovenste van dezelfde site dat de opmaak van .lib-tooltip heeft.
    function opgemaakt(doc) {
        if (doc.__libTooltipOpmaak) { return true; }
        var proef = doc.createElement('div');
        proef.className = 'lib-tooltip';
        doc.body.appendChild(proef);
        var ok = doc.defaultView.getComputedStyle(proef).position === 'fixed';
        proef.parentNode.removeChild(proef);
        if (ok) { doc.__libTooltipOpmaak = true; }
        return ok;
    }
    function tekenVenster() {
        var w = window;
        try {
            while (w.parent && w.parent !== w && w.parent.document && w.parent.document.body && opgemaakt(w.parent.document)) {
                w = w.parent;
            }
        } catch (e) { /* een venster van een andere site: hier tekenen */ }
        return w;
    }
    // De rechthoek van het element in het tekenvenster (door de iframes heen).
    function rechthoek(el, w) {
        var r = el.getBoundingClientRect(), x = r.left, y = r.top, v = window;
        try {
            while (v !== w && v.frameElement) {
                var f = v.frameElement, fr = f.getBoundingClientRect();
                x += fr.left + f.clientLeft;
                y += fr.top + f.clientTop;
                v = v.parent;
            }
        } catch (e) { /* hoort niet: tekenVenster gaat niet verder dan dezelfde site */ }
        return { left: x, top: y, right: x + r.width, bottom: y + r.height, width: r.width, height: r.height };
    }

    function maak(w) {
        var doc = w.document;
        if (tip && tip.isConnected && tip.ownerDocument === doc) { return; }
        if (tip && tip.parentNode) { tip.parentNode.removeChild(tip); }
        tip = doc.createElement('div');
        tip.className = 'lib-tooltip';
        tip.id = 'lib-tooltip-' + Math.random().toString(36).slice(2, 9);
        tip.setAttribute('role', 'tooltip');
        tekst = doc.createElement('div');
        tekst.className = 'lib-tooltip__tekst';
        var pijl = doc.createElement('span');
        pijl.className = 'lib-tooltip__pijl';
        tip.appendChild(tekst);
        tip.appendChild(pijl);
        tip.addEventListener('mouseenter', function () { clearTimeout(verbergTimer); });
        tip.addEventListener('mouseleave', function () { if (!vast) { verberg(); } });
        doc.body.appendChild(tip);
        tekenWin = w;
        luisterIn(w);
    }
    // In een ander venster (de popup staat in het hoofdvenster): ook daar sluiten bij scrollen, ernaast tikken of Esc.
    function luisterIn(w) {
        if (vreemd && vreemd.w !== w) { vreemd.uit(); vreemd = null; }
        if (w === window || vreemd) { return; }
        var doc = w.document;
        var opScroll = function (e) { if (!(tip && tip.contains(e.target))) { verberg(true); } };
        var opNeer = function (e) { if (!(tip && tip.contains(e.target))) { verberg(true); } };
        var opToets = function (e) { if (e.key === 'Escape') { verberg(true); } };
        doc.addEventListener('scroll', opScroll, true);
        doc.addEventListener('pointerdown', opNeer, true);
        doc.addEventListener('keydown', opToets, true);
        vreemd = { w: w, uit: function () {
            doc.removeEventListener('scroll', opScroll, true);
            doc.removeEventListener('pointerdown', opNeer, true);
            doc.removeEventListener('keydown', opToets, true);
        } };
    }

    function veiligeLink(h) {
        if (!h) { return ''; }
        try {
            var u = new URL(h, document.baseURI);
            return /^(https?|mailto|tel):$/.test(u.protocol) ? u.href : '';
        } catch (e) { return ''; }
    }
    function kopieer(van, naar) {
        var doc = naar.ownerDocument;
        Array.prototype.forEach.call(van.childNodes, function (n) {
            if (n.nodeType === 3) { naar.appendChild(doc.createTextNode(n.nodeValue)); return; }
            if (n.nodeType !== 1) { return; }
            var tag = n.tagName.toUpperCase();
            if (tag === 'SCRIPT' || tag === 'STYLE' || tag === 'TEMPLATE') { return; }
            if (!HTML[tag]) { kopieer(n, naar); return; }
            var kopie = doc.createElement(tag);
            if (tag === 'A') {
                var href = veiligeLink(n.getAttribute('href'));
                if (href) {
                    kopie.setAttribute('href', href);
                    kopie.setAttribute('target', '_blank');
                    kopie.setAttribute('rel', 'noopener');
                    interactief = true;
                }
            }
            kopieer(n, kopie);
            naar.appendChild(kopie);
        });
    }
    function vul(t, ws, alsTekst) {
        tekst.textContent = '';
        tekst.style.whiteSpace = '';
        interactief = false;
        if (!alsTekst && /<\/?[a-z][^>]*>/i.test(t)) {
            var sjabloon = tekst.ownerDocument.createElement('template');
            sjabloon.innerHTML = t;
            kopieer(sjabloon.content, tekst);
        } else {
            tekst.textContent = t;
            // Een site kan de ::after op white-space pre zetten (meer regels); anders regels bij \n.
            tekst.style.whiteSpace = /^pre/.test(ws || '') ? ws : (t.indexOf('\n') > -1 ? 'pre-line' : '');
        }
    }

    function plaats(el, w) {
        var r = rechthoek(el, w), vb = w.innerWidth, vh = w.innerHeight;
        tip.style.left = '0px';
        tip.style.top = '0px';
        var t = tip.getBoundingClientRect();
        var wens = el.getAttribute('data-tooltip-pos') || 'bottom';
        if (!/^(top|bottom|left|right)$/.test(wens)) { wens = 'bottom'; }
        var ruimte = { top: r.top - RAND, bottom: vh - r.bottom - RAND, left: r.left - RAND, right: vb - r.right - RAND };
        var nodig = { top: t.height + GAT, bottom: t.height + GAT, left: t.width + GAT, right: t.width + GAT };
        var tegen = { top: 'bottom', bottom: 'top', left: 'right', right: 'left' };
        var pos = wens;
        if (ruimte[pos] < nodig[pos]) {
            if (ruimte[tegen[pos]] >= nodig[tegen[pos]]) { pos = tegen[pos]; }
            else if (ruimte.bottom >= nodig.bottom) { pos = 'bottom'; }
            else if (ruimte.top >= nodig.top) { pos = 'top'; }
            else { pos = ruimte.bottom >= ruimte.top ? 'bottom' : 'top'; }
        }
        var left, top, pijl;
        if (pos === 'top' || pos === 'bottom') {
            top = pos === 'top' ? r.top - t.height - GAT : r.bottom + GAT;
            left = r.left + (r.width - t.width) / 2;
            left = Math.max(RAND, Math.min(left, vb - t.width - RAND));
            top = Math.max(RAND, Math.min(top, vh - t.height - RAND));
            pijl = Math.max(10, Math.min(r.left + r.width / 2 - left, t.width - 10));
        } else {
            left = pos === 'left' ? r.left - t.width - GAT : r.right + GAT;
            top = r.top + (r.height - t.height) / 2;
            top = Math.max(RAND, Math.min(top, vh - t.height - RAND));
            pijl = Math.max(8, Math.min(r.top + r.height / 2 - top, t.height - 8));
        }
        tip.className = 'lib-tooltip visible pos-' + pos + (interactief ? ' interactief' : '');
        tip.style.setProperty('--lib-tooltip-pijl', Math.round(pijl) + 'px');
        tip.style.left = Math.round(left) + 'px';
        tip.style.top = Math.round(top) + 'px';
    }

    function toon(el) {
        if (!el || !document.body) { return; }
        neem(el);
        var t = tekstVan(el);
        if (!t) { geef(el); return; }
        clearTimeout(verbergTimer);
        clearTimeout(toonTimer);
        if (wacht && wacht !== el) { geef(wacht); }
        wacht = null;
        if (actief && actief !== el) { geef(actief); }
        vast = false;
        var w = tekenVenster();
        maak(w);
        var ws = '';
        try { ws = getComputedStyle(el, '::after').whiteSpace; } catch (e) { ws = ''; }
        vul(t, ws, el.hasAttribute('data-tooltip-tekst'));
        // Altijd bovenop: de hoogste z-index, en als laatste in body (ook na een later geopende dialoog).
        tip.style.zIndex = '2147483647';
        if (tip !== tip.parentNode.lastElementChild) { tip.parentNode.appendChild(tip); }
        tip.style.visibility = 'hidden';
        tip.classList.add('visible');
        plaats(el, w);
        tip.style.visibility = '';
        el.classList.add('js-tooltip-active');
        if (tip.ownerDocument === el.ownerDocument && !el.hasAttribute('aria-describedby')) {
            el.setAttribute('aria-describedby', tip.id);
            el._libTooltipAria = true;
        }
        actief = el;
    }

    function verberg(direct) {
        clearTimeout(toonTimer);
        if (wacht) { geef(wacht); wacht = null; }
        if (!actief) { return; }
        clearTimeout(verbergTimer);
        var weg = function () {
            if (tip) { tip.classList.remove('visible'); }
            geef(actief);
            actief = null;
            vast = false;
            laatstWeg = Date.now();
        };
        if (direct === true) { weg(); } else { verbergTimer = setTimeout(weg, interactief ? WEG_INTERACTIEF : WEG); }
    }

    // Muis
    function overMuis(e) {
        if (Date.now() - laatsteTik < NA_TIK) { return; }   // de nagebootste muis na een tik
        var el = bron(e.target);
        if (!el) { return; }
        if (el === actief) { clearTimeout(verbergTimer); return; }
        if (el === wacht || el === geklikt) { return; }
        wacht = null;
        clearTimeout(toonTimer);
        var meteen = (actief && tip && tip.classList.contains('visible')) || Date.now() - laatstWeg < 300;
        if (meteen) { toon(el); return; }
        wacht = el;
        toonTimer = setTimeout(function () { if (wacht === el) { toon(el); } }, PAUZE);
    }
    function uitMuis(e) {
        if (Date.now() - laatsteTik < NA_TIK) { return; }
        var el = bron(e.target);
        if (!el) { return; }
        var naar = e.relatedTarget;
        if (naar && naar.nodeType === 1 && el.contains(naar)) { return; }   // naar een kind
        if (el === geklikt) { geklikt = null; }
        if (el === wacht) { clearTimeout(toonTimer); wacht = null; }
        if (el === actief && !vast) { verberg(); }
    }

    // Aanraken en klikken
    function neer(e) {
        var tik = e.pointerType === 'touch' || e.pointerType === 'pen';
        if (tik) { laatsteTik = Date.now(); tikBegin = { x: e.clientX, y: e.clientY }; } else { tikBegin = null; }
        // Met de muis geklikt tijdens de pauze, op een knop of op iets met een gewone title: zoals bij de browser geen tooltip
        // meer tot de muis het element verlaat (de knop doet zijn werk, en code kan de title meteen bijwerken).
        var klik = function (el) { return !tik && (doet(e.target, el) || !EP.hasAttribute.call(el, 'data-tooltip')); };
        if (wacht && wacht.contains(e.target) && klik(wacht)) { clearTimeout(toonTimer); geklikt = wacht; wacht = null; }
        if (!actief) { return; }
        if (tip && tip.contains(e.target)) { return; }
        if (!actief.contains(e.target)) { verberg(true); return; }
        if (doet(e.target, actief)) { if (!tik) { geklikt = actief; } verberg(true); return; }   // een knop doet zijn werk
        if (klik(actief)) { geklikt = actief; verberg(true); }
    }
    function op(e) {
        if (!tikBegin || (e.pointerType !== 'touch' && e.pointerType !== 'pen')) { return; }
        laatsteTik = Date.now();
        var bewogen = Math.abs(e.clientX - tikBegin.x) > 10 || Math.abs(e.clientY - tikBegin.y) > 10;
        tikBegin = null;
        if (bewogen) { return; }
        var el = bron(e.target);
        if (!el || doet(e.target, el)) { return; }
        if (el === actief && vast) { verberg(true); return; }
        toon(el);
        vast = true;
    }

    // Toetsenbord
    function focusIn(e) {
        var el = bron(e.target);
        if (!el || el !== e.target || /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName)) { return; }
        var zichtbaar = true;
        try { zichtbaar = el.matches(':focus-visible'); } catch (x) { zichtbaar = true; }
        if (zichtbaar) { toon(el); }
    }
    function focusUit(e) {
        if (actief && e.target === actief) { verberg(true); }
    }
    function toets(e) {
        if (e.key === 'Escape' || e.key === 'Esc') { if (actief) { verberg(true); } return; }
        if ((e.key === 'Enter' || e.key === ' ') && e.target && e.target.getAttribute && e.target.getAttribute('role') === 'button') {
            var el = bron(e.target);
            if (el !== e.target || doet(e.target, el)) { return; }
            e.preventDefault();
            if (el === actief && vast) { verberg(true); } else { toon(el); vast = true; }
        }
    }

    function start() {
        if (gestart) { return; }
        gestart = true;
        // De ::after van de terugval niet ook tonen (ook niet tijdens de pauze): lib-components.css.
        if (document.documentElement) { document.documentElement.classList.add('lib-tooltip-js'); }
        document.addEventListener('mouseover', overMuis, true);
        document.addEventListener('mouseout', uitMuis, true);
        document.addEventListener('pointerdown', neer, true);
        document.addEventListener('pointerup', op, true);
        document.addEventListener('focusin', focusIn, true);
        document.addEventListener('focusout', focusUit, true);
        document.addEventListener('keydown', toets, true);
        // Scrollen (niet in de tooltip zelf): weg, anders blijft hij op de oude plek hangen. Ook bij een andere maat.
        document.addEventListener('scroll', function (e) { if (!(tip && tip.contains(e.target))) { verberg(true); } }, true);
        window.addEventListener('resize', function () { verberg(true); });
        // Deze pagina gaat weg (een popup sluit): een tooltip in het hoofdvenster gaat mee.
        window.addEventListener('pagehide', function () {
            verberg(true);
            if (vreemd) { vreemd.uit(); vreemd = null; }
            if (tip && tekenWin !== window && tip.parentNode) { tip.parentNode.removeChild(tip); }
        });
    }

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); }
        else { start(); }
    }
    return {
        init: start,
        show: function (el) { toon(el); },
        hide: function () { verberg(true); }
    };
})();

// =========================================================================
// data-confirm — eerst bevestigen, dan pas de link, de knop of het formulier
// -------------------------------------------------------------------------
//   <a href="verwijder.php?id=1" data-confirm="Deze afspraak verwijderen?">Verwijderen</a>
//   <form … data-confirm="De aanvraag versturen?">   of   <button type="submit" data-confirm="…">
//   <button type="button" onclick="…" data-confirm="…">
// De vraag is een libConfirm (lib-dialog), geen window.confirm. Knoppen en titel: data-confirm-ok, data-confirm-cancel,
// data-confirm-title, data-confirm-type (info, warning (standaard), danger), data-confirm-class (extra klasse op de actieknop,
// bv. btn-delete: de site geeft een knop per soort een icoon).
// Een formulier valideert eerst (form_valid via onsubmit of de required-afhandeling) en vraagt pas daarna; wie het
// versturen tegenhoudt (preventDefault, ook een onsubmit die zelf via fetch bewaart) krijgt geen vraag. Na "ja" gaat
// het formulier via requestSubmit opnieuw door de onsubmit en wordt het verstuurd met dezelfde knop.
// Een link of een gewone knop: de klik wacht op het antwoord en wordt na "ja" opnieuw gegeven.
(function () {
    if (window.__libDataConfirm || typeof document === 'undefined') { return; }
    window.__libDataConfirm = true;

    function opties(el) {
        var o = {};
        if (el.getAttribute('data-confirm-title'))  { o.title = el.getAttribute('data-confirm-title'); }
        if (el.getAttribute('data-confirm-ok'))     { o.confirmText = el.getAttribute('data-confirm-ok'); }
        if (el.getAttribute('data-confirm-cancel')) { o.cancelText = el.getAttribute('data-confirm-cancel'); }
        if (el.getAttribute('data-confirm-type'))   { o.type = el.getAttribute('data-confirm-type'); }
        if (el.getAttribute('data-confirm-class'))  { o.confirmClass = el.getAttribute('data-confirm-class'); }
        return o;
    }
    function isVerzendknop(el) {
        return !!el.form && (el.tagName === 'BUTTON' ? (el.getAttribute('type') || 'submit').toLowerCase() === 'submit'
                                                     : /^(submit|image)$/i.test(el.type || ''));
    }

    // Klik op een link of een gewone knop: in de capture-fase, vóór een onclick op het element zelf.
    document.addEventListener('click', function (e) {
        // Alleen links en knoppen: een invoerveld of lib-switch met data-confirm (cma/tools/tools_settings.php: vragen bij een
        // gewijzigde waarde) regelt dat zelf, een klik erin is geen handeling.
        var el = e.target && e.target.closest ? e.target.closest('a[data-confirm], button[data-confirm], input[type="submit"][data-confirm], input[type="button"][data-confirm], input[type="image"][data-confirm]') : null;
        if (!el || isVerzendknop(el)) { return; }   // een verzendknop: bij het versturen, na de validatie
        if (el.__libBevestigd) { el.__libBevestigd = false; return; }
        e.preventDefault();
        e.stopImmediatePropagation();
        window.libConfirm(el.getAttribute('data-confirm'), opties(el)).then(function (ja) {
            if (!ja) { return; }
            el.__libBevestigd = true;
            el.click();
            el.__libBevestigd = false;   // click() loopt synchroon; ook als iemand de klik onderweg tegenhield
        });
    }, true);

    // Versturen: na de eigen onsubmit (validatie) van het formulier, dus in de bubbelfase op document.
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || form.tagName !== 'FORM') { return; }
        if (form.__libBevestigd) { form.__libBevestigd = false; return; }
        if (e.defaultPrevented) { return; }
        var knop = e.submitter && e.submitter.hasAttribute && e.submitter.hasAttribute('data-confirm') ? e.submitter : null;
        var bron = knop || (form.hasAttribute('data-confirm') ? form : null);
        if (!bron) { return; }
        e.preventDefault();
        var submitter = e.submitter || null;
        window.libConfirm(bron.getAttribute('data-confirm'), opties(bron)).then(function (ja) {
            if (!ja) { return; }
            form.__libBevestigd = true;
            if (typeof form.requestSubmit === 'function') { form.requestSubmit(submitter && submitter.form === form ? submitter : undefined); }
            else { form.submit(); }
            form.__libBevestigd = false;   // requestSubmit loopt synchroon; ook als iemand het versturen onderweg tegenhield
        });
    });
})();
//
// Conditional logging helper - delegates to the logger in lib-log.js if available
// Use libLog instead of console.log for debug-only output
// lib-log.js provides: console interception, batching, server-side logging
var libLog = (function() {
    // Check if lib-log.js is loaded (it exports window.libLog; LibLog is the old
    // name, a thin wrapper). Probe a method, not just the identifier: an element
    // with id="libLog" also makes window.libLog truthy.
    if (window.libLog && typeof window.libLog.log === 'function') {
        return window.libLog;
    }
    // Fallback if lib-log.js is not loaded - simple conditional logging
    // Use CMA_CONSOLE_LOGGING (from cookie preference) instead of CMA_DEBUG (hostname-based)
    return {
        log: function() { if (window.CMA_CONSOLE_LOGGING) console.log.apply(console, arguments); },
        warn: function() { if (window.CMA_CONSOLE_LOGGING) console.warn.apply(console, arguments); },
        warning: function() { if (window.CMA_CONSOLE_LOGGING) console.warn.apply(console, arguments); },
        info: function() { if (window.CMA_CONSOLE_LOGGING) console.info.apply(console, arguments); },
        debug: function() { if (window.CMA_CONSOLE_LOGGING) console.log.apply(console, arguments); },
        error: function() { console.error.apply(console, arguments); } // Always log errors
    };
})();
var isIE      		= (navigator.userAgent.match(/Trident/) || navigator.userAgent.match(/Edge/));
var isIE11 			= (!!navigator.userAgent.match(/Trident\/7.0/) && document.documentMode==11);
var jQueryLoaded	= (typeof window.jQuery != 'undefined');

var lib_form_saving_prefix = "__FRM_save_";
var lib_form_saving_days = 365;

var fader_zindex = 999000;
var fader_name = '__lib_fader';
var lib_caption_height = 36;
var lib_win_counter = 0;

/**
 * Unified z-index manager for all overlay components (windows, sidepanels, dialogs)
 * Ensures proper stacking order regardless of which component type is opened
 *
 * IMPORTANT: When inside an iframe (sidepanel), this proxies to the top window's manager
 * to ensure all overlays share the same z-index stack.
 */
/**
 * Centralized z-index manager for overlays (sidepanels, dialogs, datepickers).
 *
 * Uses a stack-based approach: each overlay gets baseZIndex + (depth * 10).
 * All frames share one stack via getTopManager(), which delegates to the top
 * window's manager when called from an iframe. This is essential for web
 * components like lib-dialog and lib-datepicker that open inside sidepanel
 * iframes and need z-index above the sidepanel itself.
 *
 * IMPORTANT: lib_OpenSidePanel and lib_CloseSidePanel bypass getTopManager()
 * and use topWindow.lib_zindex_manager directly, because they already hold a
 * topWindow reference (from lib_alertbox_getbody_doc_element). This avoids a
 * timing edge case where the iframe's library.js isn't fully initialized when
 * the sidepanel opens, causing getTopManager() to fall back to the iframe's
 * empty local stack and assign a duplicate z-index (999000 instead of 999010+).
 * Do NOT "simplify" those call sites back to lib_zindex_manager.push() — the
 * direct reference is intentional.
 */
var lib_zindex_manager = (function() {
    var baseZIndex = 999000;
    var stack = []; // Array of { id: string, type: string, zIndex: number }

    /**
     * Get the correct z-index manager (top window's manager for iframes).
     * Used by lib-dialog, lib-datepicker, and other components that don't
     * have their own topWindow reference. For code that already has topWindow,
     * use topWindow.lib_zindex_manager directly instead (see note above).
     */
    /**
     * Regels weghalen waarvan het element niet meer bestaat.
     *
     * Een venster en een zijpaneel staan als element in de DOM, met precies het id dat
     * hier in de stapel staat. Verdwijnt zo'n element buiten pop() om — de
     * foutafhandeling van lib_screen_fade haalt met $("#__lib_win"+i).remove() ALLE
     * vensters weg zonder deze boekhouding aan te raken — dan bleef zijn regel hier
     * staan. Gevolg: de stapel telt te hoog, en elk volgend venster kreeg een z-index
     * die verder doorklom dan nodig.
     *
     * Alleen 'window' en 'sidepanel' worden nagekeken; een dialoog of datumkiezer meldt
     * zich met een verzonnen id (lib-dialog-<tijd>) dat niet in de DOM voorkomt.
     *
     * Veilig vlak vóór een push: het element wordt daar in dezelfde synchrone gang
     * aangemaakt, dus tussen die push en het aanmaken komt er geen andere aanroep
     * tussendoor die de verse regel zou kunnen opruimen.
     */
    function opschonen() {
        for (var i = stack.length - 1; i >= 0; i--) {
            var regel = stack[i];
            if (regel.type !== 'window' && regel.type !== 'sidepanel') { continue; }
            try {
                if (!document.getElementById(regel.id)) { stack.splice(i, 1); }
            } catch (e) {
                // Geen document: laat de regel staan.
            }
        }
    }

    function getTopManager() {
        try {
            // If we're in an iframe and the top window has a z-index manager, use it
            if (self !== top && top.lib_zindex_manager && top.lib_zindex_manager !== lib_zindex_manager) {
                return top.lib_zindex_manager;
            }
        } catch (e) {
            // Cross-origin - can't access top window, use local manager
        }
        return null; // Use local manager
    }

    return {
        /**
         * Get the next z-index for a new overlay
         * @param {string} id - Unique identifier for the overlay
         * @param {string} type - Type of overlay ('window', 'sidepanel', 'dialog')
         * @returns {number} The z-index to use
         */
        push: function(id, type) {
            var topManager = getTopManager();
            if (topManager) {
                return topManager.push(id, type);
            }
            opschonen();
            var zIndex = baseZIndex + (stack.length * 10);
            stack.push({ id: id, type: type, zIndex: zIndex });
            return zIndex;
        },

        /**
         * Remove an overlay from the stack
         * @param {string} id - Unique identifier of the overlay to remove
         */
        pop: function(id) {
            var topManager = getTopManager();
            if (topManager) {
                return topManager.pop(id);
            }
            for (var i = stack.length - 1; i >= 0; i--) {
                if (stack[i].id === id) {
                    stack.splice(i, 1);
                    return;
                }
            }
        },

        /**
         * Get current z-index for an overlay (for backdrop which needs to be below)
         * @param {string} id - Unique identifier of the overlay
         * @returns {number} The z-index of the overlay, or baseZIndex if not found
         */
        get: function(id) {
            var topManager = getTopManager();
            if (topManager) {
                return topManager.get(id);
            }
            for (var i = 0; i < stack.length; i++) {
                if (stack[i].id === id) {
                    return stack[i].zIndex;
                }
            }
            return baseZIndex;
        },

        /**
         * Get the topmost overlay's z-index
         * @returns {number} The highest z-index currently in use
         */
        getTop: function() {
            var topManager = getTopManager();
            if (topManager) {
                return topManager.getTop();
            }
            opschonen();
            if (stack.length === 0) return baseZIndex;
            return stack[stack.length - 1].zIndex;
        },

        /**
         * Get count of overlays in stack
         * @returns {number} Number of overlays
         */
        count: function() {
            var topManager = getTopManager();
            if (topManager) {
                return topManager.count();
            }
            opschonen();
            return stack.length;
        },

        /**
         * Check if an overlay is the topmost
         * @param {string} id - Unique identifier of the overlay
         * @returns {boolean} True if this overlay is on top
         */
        isTop: function(id) {
            var topManager = getTopManager();
            if (topManager) {
                return topManager.isTop(id);
            }
            if (stack.length === 0) return false;
            return stack[stack.length - 1].id === id;
        },

        /**
         * Bring an overlay to the top
         * @param {string} id - Unique identifier of the overlay
         * @returns {number} The new z-index
         */
        bringToTop: function(id) {
            var topManager = getTopManager();
            if (topManager) {
                return topManager.bringToTop(id);
            }
            for (var i = 0; i < stack.length; i++) {
                if (stack[i].id === id) {
                    var item = stack.splice(i, 1)[0];
                    item.zIndex = baseZIndex + (stack.length * 10);
                    stack.push(item);
                    return item.zIndex;
                }
            }
            return baseZIndex;
        },

        /**
         * Get a z-index for UI dropdowns (filter menus, select2, etc.)
         * These need to be above regular content but work correctly with overlays.
         * Returns a z-index that's:
         * - Above regular content (1000+)
         * - Just below any open overlays (if any)
         * - Or at baseZIndex - 100 if no overlays are open
         * @returns {number} The z-index to use for dropdowns
         */
        getDropdownZIndex: function() {
            var topManager = getTopManager();
            if (topManager) {
                return topManager.getDropdownZIndex();
            }
            // If there are overlays, dropdown should be just below the lowest one
            // If no overlays, use a reasonable high value (but below overlay range)
            if (stack.length === 0) {
                return baseZIndex - 100; // 998900 - high but below any future overlays
            }
            // Return 5 below the lowest overlay z-index
            return stack[0].zIndex - 5;
        }
    };
})();

/**
 * Shim onder de bovenste popup.
 *
 * Een venster (lib_OpenWindowCentered) is een volledig scherm dekkende container met een
 * gedimde achtergrond. Scrollen op die achtergrond - muiswiel, trackpad, aanraking - werd door
 * de browser doorgegeven aan de pagina erachter (scroll chaining), met als gevolg dat de pagina
 * onder het venster verschoof terwijl het venster open stond.
 *
 * De shim is één transparante, schermvullende laag (id __lib_shim) die direct ONDER de bovenste
 * popup ligt en alles daaronder afschermt: de pagina en de lager gestapelde vensters. Hij neemt
 * wiel en aanraking over zonder ze door te geven, en een klik erop sluit de bovenste popup (zo
 * werkte de achtergrond van het venster al). Daarom laat de container (library.css) zijn klikken
 * door en pakt alleen het dialoogvenster zelf ze op.
 *
 * Vensters kunnen worden gestapeld. De shim hoort altijd bij de HOOGSTE popup: zijn z-index is
 * die van de bovenste container min 1. Bij elk openen en sluiten wordt die opnieuw bepaald uit
 * de DOM (lib_screen_fade roept bijwerken() aan, en een MutationObserver vangt vensters die op
 * een andere manier verdwijnen), dus na het sluiten van het bovenste venster zakt de shim mee
 * naar het venster eronder, en na het sluiten van het laatste venster verdwijnt hij.
 *
 * De shim staat in het TOP-document, zoals de vensters zelf.
 */
var lib_popup_shim = (function() {
    var SHIM_ID = '__lib_shim';
    var OBSERVER_VLAG = '__libShimObserver';

    function zIndexVan(el) {
        var z = parseInt(el.style.zIndex, 10);
        return isNaN(z) ? 0 : z;
    }

    /** Het venster met de hoogste z-index in dit document, of null. */
    function hoogsteVenster(doc) {
        var lijst = doc.querySelectorAll('.lib_window_container');
        var hoogste = null;
        var hoogsteZ = -1;
        for (var i = 0; i < lijst.length; i++) {
            var z = zIndexVan(lijst[i]);
            if (z >= hoogsteZ) { hoogste = lijst[i]; hoogsteZ = z; }
        }
        return hoogste ? { element: hoogste, zIndex: hoogsteZ } : null;
    }

    function blokkeer(e) {
        if (e.cancelable) { e.preventDefault(); }
    }

    function maak(doc) {
        var shim = doc.createElement('div');
        shim.id = SHIM_ID;
        shim.className = 'lib_popup_shim';
        // Niet-passief: preventDefault moet kunnen, anders scrolt de pagina toch mee.
        shim.addEventListener('wheel', blokkeer, { passive: false });
        shim.addEventListener('touchmove', blokkeer, { passive: false });
        shim.addEventListener('click', function(e) {
            if (e.target !== shim) { return; }
            // De sluitfunctie van het TOP-venster: de shim kan door een iframe zijn aangemaakt.
            var w = doc.defaultView;
            if (w && typeof w.lib_OpenWindowCenteredClose === 'function') { w.lib_OpenWindowCenteredClose(); }
        });
        doc.body.appendChild(shim);
        return shim;
    }

    /**
     * Zet de shim onder de bovenste popup, of haal hem weg als er geen popup meer is.
     * @param {Document} [doc] het TOP-document (standaard dat van lib_alertbox_getbody_doc_element)
     * @returns {Element|null} de shim, of null als er geen is
     */
    function bijwerken(doc) {
        try {
            doc = doc || lib_alertbox_getbody_doc_element();
        } catch (e) {
            doc = document;
        }
        if (!doc || !doc.body) { return null; }
        var shim = doc.getElementById(SHIM_ID);
        var boven = hoogsteVenster(doc);
        if (!boven) {
            if (shim) { shim.parentNode.removeChild(shim); }
            return null;
        }
        if (!shim) { shim = maak(doc); }
        shim.style.zIndex = String(boven.zIndex - 1);
        return shim;
    }

    /** Houdt de shim bij vensters bij die buiten de gewone sluitroute om verdwijnen (eenmalig per document). */
    function bewaak(doc) {
        if (!doc || !doc.body || doc[OBSERVER_VLAG] || typeof MutationObserver === 'undefined') { return; }
        doc[OBSERVER_VLAG] = true;
        new MutationObserver(function() { bijwerken(doc); }).observe(doc.body, { childList: true });
    }

    return { bijwerken: bijwerken, bewaak: bewaak, id: SHIM_ID };
})();

/**
 * Walk a document (shadow roots included) and return the highest numeric z-index
 * currently applied to any element. Returns 0 when nothing is stacked.
 *
 * Modal overlays that MUST sit on top (e.g. a libConfirm called while a dialog or
 * window is already open) use this + 1 so they beat everything on screen — even
 * overlays that never registered with lib_zindex_manager, and even ones rendered
 * inside a web component's shadow DOM (which a plain document walk cannot see).
 *
 * @param {Document} [doc=document] - Document to scan (use the TOP document for
 *        overlays that render in the top window from an iframe).
 * @returns {number} The highest z-index found, or 0.
 */
function lib_getMaxZIndex(doc) {
    doc = doc || document;
    var win = doc.defaultView || window;
    var max = 0;
    function scan(root) {
        var els = root.querySelectorAll ? root.querySelectorAll('*') : [];
        for (var i = 0; i < els.length; i++) {
            var el = els[i];
            var z = win.getComputedStyle(el).zIndex;
            if (z && z !== 'auto') {
                var n = parseInt(z, 10);
                if (!isNaN(n) && n > max) { max = n; }
            }
            if (el.shadowRoot) { scan(el.shadowRoot); }
        }
    }
    scan(doc.body || doc.documentElement || doc);
    return max;
}

/**
 * Visibility checker and fixer utility
 * Ensures an element is actually visible on screen. If not, tries to fix it.
 * Uses jQuery to check visibility and attempts to increase z-index if hidden.
 *
 * @param {jQuery|HTMLElement|string} element - Element to check (jQuery object, DOM element, or selector)
 * @param {Object} options - Options
 * @param {boolean} options.fix - If true, attempt to fix visibility issues (default: true)
 * @param {boolean} options.throwOnFail - If true, throw error if element cannot be made visible (default: true)
 * @param {string} options.context - Description of what's being checked (for error messages)
 * @returns {boolean} True if element is visible
 */
function lib_ensureVisible(element, options) {
    options = options || {};
    var fix = options.fix !== false;
    var throwOnFail = options.throwOnFail !== false;
    var context = options.context || 'element';

    // Ensure we have jQuery
    if (typeof jQuery === 'undefined') {
        console.error('[lib_ensureVisible] jQuery not available');
        return false;
    }

    // Convert to jQuery object if needed
    var $el = (element instanceof jQuery) ? element : jQuery(element);

    if ($el.length === 0) {
        var msg = '[lib_ensureVisible] ' + context + ': Element not found in DOM';
        console.error(msg);
        if (throwOnFail) {
            throw new Error(msg);
        }
        return false;
    }

    // Check if element is visible using jQuery's :visible selector
    var isVisible = $el.is(':visible');

    // Also check computed styles
    var computedStyle = window.getComputedStyle($el[0]);
    var displayNone = computedStyle.display === 'none';
    var visibilityHidden = computedStyle.visibility === 'hidden';
    var zeroOpacity = computedStyle.opacity === '0';
    var zeroSize = $el[0].offsetWidth === 0 && $el[0].offsetHeight === 0;

    // libLog.log('[lib_ensureVisible] ' + context + ': initial check', {
    //     jQueryVisible: isVisible,
    //     display: computedStyle.display,
    //     visibility: computedStyle.visibility,
    //     opacity: computedStyle.opacity,
    //     offsetWidth: $el[0].offsetWidth,
    //     offsetHeight: $el[0].offsetHeight,
    //     zIndex: computedStyle.zIndex
    // });

    if (isVisible && !displayNone && !visibilityHidden && !zeroOpacity && !zeroSize) {
        // Element appears to be visible - check if it's actually in viewport
        var rect = $el[0].getBoundingClientRect();
        var inViewport = rect.top >= 0 && rect.left >= 0 &&
                         rect.bottom <= window.innerHeight && rect.right <= window.innerWidth;

        if (!inViewport) {
            libLog.warn('[lib_ensureVisible] ' + context + ': Element exists but is outside viewport', {
                top: rect.top, left: rect.left, bottom: rect.bottom, right: rect.right,
                viewportHeight: window.innerHeight, viewportWidth: window.innerWidth
            });
        }
        return true;
    }

    // Element is not visible - try to fix if requested
    if (!fix) {
        libLog.warn('[lib_ensureVisible] ' + context + ': Element not visible (fix=false)');
        return false;
    }

    // libLog.log('[lib_ensureVisible] ' + context + ': Attempting to fix visibility...');

    // Try various fixes
    var fixed = false;

    // 1. If display:none, try to show it
    if (displayNone) {
        // libLog.log('[lib_ensureVisible] ' + context + ': Setting display:block');
        $el.css('display', 'block');
        fixed = true;
    }

    // 2. If visibility:hidden, try to show it
    if (visibilityHidden) {
        // libLog.log('[lib_ensureVisible] ' + context + ': Setting visibility:visible');
        $el.css('visibility', 'visible');
        fixed = true;
    }

    // 3. If opacity:0, set to 1
    if (zeroOpacity) {
        // libLog.log('[lib_ensureVisible] ' + context + ': Setting opacity:1');
        $el.css('opacity', '1');
        fixed = true;
    }

    // 4. Try increasing z-index (might be hidden behind other elements)
    var currentZIndex = parseInt(computedStyle.zIndex, 10);
    if (isNaN(currentZIndex) || currentZIndex < 999999) {
        // libLog.log('[lib_ensureVisible] ' + context + ': Increasing z-index from', computedStyle.zIndex, 'to 999999');
        $el.css('z-index', '999999');
        fixed = true;
    }

    // 5. Check parent elements - they might be hiding this element
    var $parent = $el.parent();
    var parentIssues = [];
    while ($parent.length && $parent[0] !== document.body) {
        var parentStyle = window.getComputedStyle($parent[0]);
        if (parentStyle.display === 'none') {
            parentIssues.push('Parent ' + ($parent[0].tagName + ($parent[0].id ? '#' + $parent[0].id : '')) + ' has display:none');
        }
        if (parentStyle.visibility === 'hidden') {
            parentIssues.push('Parent ' + ($parent[0].tagName + ($parent[0].id ? '#' + $parent[0].id : '')) + ' has visibility:hidden');
        }
        if (parentStyle.overflow === 'hidden') {
            var parentRect = $parent[0].getBoundingClientRect();
            var elRect = $el[0].getBoundingClientRect();
            if (elRect.right < parentRect.left || elRect.left > parentRect.right ||
                elRect.bottom < parentRect.top || elRect.top > parentRect.bottom) {
                parentIssues.push('Element clipped by overflow:hidden on ' + ($parent[0].tagName + ($parent[0].id ? '#' + $parent[0].id : '')));
            }
        }
        $parent = $parent.parent();
    }

    if (parentIssues.length > 0) {
        libLog.warn('[lib_ensureVisible] ' + context + ': Parent element issues found:', parentIssues);
    }

    // Re-check visibility after fixes
    var newStyle = window.getComputedStyle($el[0]);
    var nowVisible = $el.is(':visible') &&
                     newStyle.display !== 'none' &&
                     newStyle.visibility !== 'hidden' &&
                     newStyle.opacity !== '0';

    // libLog.log('[lib_ensureVisible] ' + context + ': After fixes', {
    //     nowVisible: nowVisible,
    //     display: newStyle.display,
    //     visibility: newStyle.visibility,
    //     opacity: newStyle.opacity,
    //     zIndex: newStyle.zIndex
    // });

    if (!nowVisible && throwOnFail) {
        var errorMsg = '[lib_ensureVisible] FAILED: ' + context + ' could not be made visible. ' +
            'display=' + newStyle.display + ', visibility=' + newStyle.visibility +
            ', opacity=' + newStyle.opacity + ', zIndex=' + newStyle.zIndex;
        if (parentIssues.length > 0) {
            errorMsg += '. Parent issues: ' + parentIssues.join('; ');
        }
        console.error(errorMsg);

        // Report to error handler if available
        if (typeof window.CmaErrorHandler !== 'undefined') {
            window.CmaErrorHandler.report('visibility', errorMsg);
        }

        throw new Error(errorMsg);
    }

    return nowVisible;
}

var dialog_center_interval = null;

//  -			-			-			-			-			Quick functions

function my$(id) {
	return document.getElementById(id);
}

//  -			-			-			-			-			Debug function, styling in library.css


var _lib_dbg = false;
function lib_debug_active( bOn ) { _lib_dbg = bOn;}
function lib_debug_write ( sLine ) {
	if (_lib_dbg) {
		var element_ID = "lib_debug_window";
		var mObj = document.getElementById(element_ID);

		if (!mObj) {
			mObj = document.getElementsByTagName("body")[0].appendChild(document.createElement("div"));
			mObj.id	= element_ID;
		}
		mObj.innerHTML = "<div class=\"lib_debug_window_line\">" + sLine  + "</div>" + mObj.innerHTML;
	}
	// libLog.log( sLine )
}

//   -			-			-			-			-			EVENTS

function lib_event_get_key( evt ) {
	return (evt.charCode ? evt.charCode : (evt.keyCode ? evt.keyCode : (evt.which ? evt.which : (window.event ? window.event.keyCode : null) )));
}

function lib_addEvent(elm, evType, fn, useCapture) {
	elm.addEventListener(evType, fn, useCapture);
}


//   -			-			-			-			-			ANTI-SPAM function
// let op : deze functie word aangeroepen vanuit ASP library code: niet wijzigen!
function lib_mail(u,d,s){
	document.write('<a href=\"mailto:'+u+'@'+d+(s=='' ? '' : '?subject='+s)+'\">')
}

//   -			-			-			-			-			FORMS


// 	use this in a keydown of a control to surpress any other characters than numbers
//	now supports the clipboard: please note that copying text is allowed this way
function lib_form_digitsonly (evt) {
	var charCode = lib_event_get_key( evt );
	var shift = evt ? evt.shiftKey : false;
	var ctrl  = evt ? evt.ctrlKey  : false;
 	// 189 = - for negative numbers
	var bKeyOk = ( ctrl || ( (!shift) || charCode==189 ||  charCode==16 || charCode==9) && ((charCode >= 35 && charCode <= 39) || (charCode >= 48 && charCode <= 57)  || (charCode >= 96 && charCode <= 105) || charCode==188 || charCode==190 || charCode==9 || charCode==16 || charCode==8 || charCode==44 || charCode==45 || charCode==46) );
	if (isIE) {
		evt.returnValue=bKeyOk;
	} else {
		if (!bKeyOk) {
			evt.preventDefault();
		}
	}
	return bKeyOk;
}

// 	use <textarea maxlength="40" onkeyup="return lib_form_check_maxlength(this)"></textarea>
//
function lib_form_check_maxlength(obj){
	var maxlen=obj.getAttribute?parseInt(obj.getAttribute("maxlength")) : 90;
	if (obj.getAttribute && obj.value.length>maxlen) obj.value=obj.value.substring(0,maxlen);
}

//	Key characters for a time field
//
function lib_form_timekey (evt) {
	var charCode = lib_event_get_key( evt );
	var ctrl  = evt ? evt.ctrlKey  : false;
 	if (charCode==32) {
		// change into a : character (not supported in Mozilla
		if (window.event) window.event.keyCode = 58;
		return true;
	} else {
		// : is in Mozilla 59 and 186 in IE?!
		var bOk = (ctrl || (charCode==107 || charCode==58 || charCode==59 ||charCode==13 || (charCode >= 35 && charCode <= 39) || (charCode >= 48 && charCode <= 57) || charCode==190 || charCode==9 || charCode==16 || charCode==8 || charCode==46 || charCode==186 || charCode==189));
		return bOk;
	}
}


// 	use this in a keydown of a control to surpress spaces
//
function lib_form_nospaces (evt) {
	var charCode = lib_event_get_key( evt );
	return (charCode != 32)
}

function lib_SetQueryStringParameter(uri, key, value)
{
    var re = new RegExp("([?&])" + key + "=.*?(&|$)", "i");
    var separator = uri.indexOf('?') !== -1 ? "&" : "?";
    return uri.match(re) ? uri.replace(re, '$1' + key + "=" + value + '$2') : uri + separator + key + "=" + value;
}


//	Sets the select field to the tip (like type your name here..)
//
function lib_form_edit_select_tip(oControl, sDefault) {
	if (oControl.value!=sDefault) { oControl.select() } else { oControl.value='' }
}

//	Adds a number to a specified form field (for + and - button)
//
function lib_form_add_number(oForm, elt_name, nOffset) {
	var elt = oForm.elements[elt_name];
	if (elt) {
		var cur = parseInt(elt.value);
		if (isNaN(cur)) cur=0;
		var new_value = Math.max(0,cur + nOffset);
		oForm.elements[elt_name].value = (new_value==0 ? '' : new_value.toString());
	}
}

// 	Sets the value of a radio button
//
function lib_form_setRadio(oFrm, radio_name, new_value) {
	try {
		for (var y=0; y < oFrm.elements.length; y++) {
			if (oFrm.elements[y].name) {
				if (oFrm.elements[y].name.toLowerCase()==radio_name.toLowerCase()) {
					oFrm.elements[y].checked = (oFrm.elements[y].value==new_value);
				}
			}
		}
	}
	catch(e) {}
}

//	Sets the values for a range of checkboxes
//
function lib_form_setCheckbox(oFrm, checkbox_name, new_values) {
	try {
		if (new_values) {
			var arr_values = lib_array_split(new_values);
			for (var x=0; x < oFrm.elements[checkbox_name].length; x++) {
				oFrm.elements[checkbox_name][x].checked = (lib_array_find(arr_values, oFrm.elements[checkbox_name][x].value) > -1);
			}
		}
	}
	catch(e) {}
}

// 	Finds a form field
//
function lib_form_findfield(sName) {
	var fldObj = null;
	var the_frm;

	fldObj = my$(sName);
	if (!fldObj) {
	  for (var f=0; f<=document.forms.length; f++) {
		the_frm = document.forms[f];
		try {
			if (the_frm[sName]) return the_frm.elements[sName];
		}
		catch(err) {}
	  }
	}
	return fldObj;
}

// Selects a group of checkboxes to a specified value
//
function lib_form_multiple_checkbox_select(oFrm, sField, bValue){
	for (t=0;t<oFrm.elements.length;t++) {
		var fld = oFrm[t];
		if (fld.name) {
			if (fld.name.toLowerCase() == sField) {
				fld.checked=bValue;
			}
		}
	}
}


//	Validates an email address, now supports ;-delimiters,now supporting longer extentions
//
function lib_form_valid_email(objFieldToCheck){
	var email = objFieldToCheck.value.split(';');
	// + en ' komen voor in echte adressen (naam+label@..., o'brien@...); de server (filter_var) keurt ze ook goed.
	var regEmail = /^([a-zA-Z0-9_\.\-\+'])+\@(([a-zA-Z0-9\-])+\.)+([a-zA-Z0-9]{2,13})+$/;

	if (email.length>0) {
		for (var i = 0; i < email.length; i++) {
			if (email[i].length > 0) {
				if (!regEmail.test( email[i] ) ) return false;
			}
		}
	}
	return true;
}

//   -			-			-			-			-			DATES

//	Reads a date and says which one it is, or why it is not a date at all.
//	The browser-side twin of PHP's Date::normalize(); keep the two in step.
//
//	Accepts what the applications actually produce: dd-mm-jjjj and dd/mm/jjjj from typed
//	input, jjjj-mm-dd from <lib-datepicker> (that is the component's value format), with
//	or without a time part. Which written form it is follows from the leading part — a day
//	is never four digits.
//
//	Refuses what cannot be a date: day 32, month 13, 31 February, a year outside the
//	window, a two-digit year (too ambiguous to guess at). Refusing is the point: an
//	unchecked date used to travel on as NULL and make a query match nothing, silently.
//
//	Returns { geldig, iso, dag, maand, jaar, reden } — reden is 'leeg', 'formaat',
//	'dag', 'maand', 'jaar' or 'bestaat niet', so a caller can name what is wrong.
function lib_datum_ontleed(waarde, minJaar, maxJaar) {
	minJaar = (typeof minJaar === 'number') ? minJaar : 1900;
	maxJaar = (typeof maxJaar === 'number') ? maxJaar : 2099;

	var mislukt = function (reden) {
		return { geldig: false, iso: '', dag: 0, maand: 0, jaar: 0, reden: reden };
	};

	if (waarde === null || waarde === undefined) return mislukt('leeg');
	var tekst = lib_trim(String(waarde));
	if (tekst === '') return mislukt('leeg');

	// Tijdsdeel eraf, hoe het ook vastzit ("2026-04-01 14:03", "2026-04-01T14:03:00Z").
	tekst = tekst.split(' ')[0].split('T')[0];
	var delen = tekst.replace(/[\/.]/g, '-').split('-');
	if (delen.length !== 3) return mislukt('formaat');

	for (var i = 0; i < delen.length; i++) {
		if (!/^\d+$/.test(delen[i])) return mislukt('formaat');
	}

	var dag, maand, jaar;
	if (delen[0].length === 4) {
		jaar = parseInt(delen[0], 10); maand = parseInt(delen[1], 10); dag = parseInt(delen[2], 10);
	} else {
		dag = parseInt(delen[0], 10); maand = parseInt(delen[1], 10); jaar = parseInt(delen[2], 10);
	}

	if (dag < 1 || dag > 31) return mislukt('dag');
	if (maand < 1 || maand > 12) return mislukt('maand');
	if (jaar < minJaar || jaar > maxJaar) return mislukt('jaar');

	// Bestaat de dag in die maand? 31 februari komt hier pas door de mand.
	var proef = new Date(jaar, maand - 1, dag);
	if (proef.getFullYear() !== jaar || proef.getMonth() !== maand - 1 || proef.getDate() !== dag) {
		return mislukt('bestaat niet');
	}

	var pad = function (n) { return (n < 10 ? '0' : '') + n; };
	return {
		geldig: true,
		iso: jaar + '-' + pad(maand) + '-' + pad(dag),
		dag: dag, maand: maand, jaar: jaar,
		reden: ''
	};
}

//	The date as jjjj-mm-dd, or '' when it is not a date. Use this wherever a value is
//	handed on to a server, a comparison or another component.
function lib_datum_normaliseer(waarde, minJaar, maxJaar) {
	return lib_datum_ontleed(waarde, minJaar, maxJaar).iso;
}

//	The date as dd-mm-jjjj, or '' — the notation the forms show and post.
function lib_datum_nl(waarde, minJaar, maxJaar) {
	var d = lib_datum_ontleed(waarde, minJaar, maxJaar);
	if (!d.geldig) return '';
	var pad = function (n) { return (n < 10 ? '0' : '') + n; };
	return pad(d.dag) + '-' + pad(d.maand) + '-' + d.jaar;
}

//   -			-			-			-			-			STRINGS

function lib_trim(s) {
	return s.replace(/^\s\s*/, '').replace(/\s\s*$/, '');
}

//   -			-			-			-			-			CONVERSIONS

// 	formats a number with the specified numer of decimals
//
function lib_NumberFormat(num, decimalNum) {
    if (isNaN(parseInt(num))) return "NaN";
	var tmpNumStr = ((num.toFixed(decimalNum)).toString()).replace(".",",") ;
	return (tmpNumStr);		// Return our formatted string!
}


//
//	Geef een melding die weer automatisch verdwijnt..
//
// @deprecated Use libToast.success(), libToast.error(), libToast.warning(), or libToast.info() instead.
// This function is maintained for backward compatibility only.
function Lib_ToonTopNotificatie( cTekst, bFixed, cColor, cTextColor ) {
	console.warn('Lib_ToonTopNotificatie is deprecated. Use libToast.success/error/warning/info() instead.');
	// Use libToast if available
	if (typeof libToast !== 'undefined') {
		// Map colors to toast types
		var type = 'info';
		if (cColor) {
			var lowerColor = cColor.toLowerCase();
			if (lowerColor.includes('green') || lowerColor.includes('success') || lowerColor === '#28a745' || lowerColor === '#4caf50') {
				type = 'success';
			} else if (lowerColor.includes('red') || lowerColor.includes('error') || lowerColor.includes('danger') || lowerColor === '#dc3545' || lowerColor === '#f44336') {
				type = 'error';
			} else if (lowerColor.includes('orange') || lowerColor.includes('warning') || lowerColor.includes('yellow') || lowerColor === '#ffc107' || lowerColor === '#ff9800') {
				type = 'warning';
			}
		}
		libToast.show(cTekst, type, bFixed ? 0 : 2500);
		return;
	}

	// Fallback to old implementation if libToast not available
	var cEltName = "notification_top"

	bFixed = bFixed || false;

	// sometimes second time not shown...
	$("#" + cEltName).remove();

	var notElt = document.getElementsByTagName("body")[0].appendChild(document.createElement("div"));
	notElt.id = cEltName;

	if (cColor) {
		$("#" + cEltName).css("background-color", cColor);
	}
	if (cTextColor) {
		$("#" + cEltName).css("color", cTextColor);
	}
	if (!bFixed) {
		setTimeout(function() {$("#"+cEltName).slideUp();},2500);
	} else {
		cTekst = "<span class=close></span>" + cTekst;
	}
	$("#" + cEltName).html(cTekst).slideDown().click( function() {$("#"+cEltName).slideUp()} );
}

//   -			-			-			-			-			ALERTS

var ALERT_BUTTON_TEXT = "OK";

if(window.alert) {
	window.modal_alert = window.alert;				// save original alert for situations in which the modality is really needed (just use modal_alert() instead of alert()
	window.alert = function(txt,title,icon) {
		lib_alertbox(txt,title,icon);
	}
}

//	alert box - uses libAlert from lib-dialog.js
//
function lib_alertbox(txt, title, icon, buttontext) {
	// Use libAlert if available
	if (typeof libAlert !== 'undefined') {
		// Map icon to type
		var type = 'info';
		if (icon) {
			var lowerIcon = icon.toLowerCase();
			if (lowerIcon.includes('error') || lowerIcon.includes('danger')) {
				type = 'error';
			} else if (lowerIcon.includes('warning') || lowerIcon.includes('warn')) {
				type = 'warning';
			} else if (lowerIcon.includes('success') || lowerIcon.includes('ok')) {
				type = 'success';
			}
		}
		libAlert(txt, {
			title: title || 'Melding',
			type: type,
			confirmText: buttontext || ALERT_BUTTON_TEXT
		});
		return;
	}

	// Fallback to modal_alert if libAlert not available
	window.modal_alert(txt);
}

// return the top window containing a body element : think frames
//
// For cypress we need NOT to go to the top window (cypress uses .iframes-container).
// Get the appropriate document for appending popups/alerts.
// In Cypress test mode, always use current document (app document).
// Otherwise, try to find the topmost accessible document.
//
function lib_alertbox_getbody_doc_element() {
	// Check if we're in Cypress test mode
	var inCypress = typeof window.Cypress !== 'undefined' || typeof top.Cypress !== 'undefined';

	// In Cypress, always use current document - top.document would be Cypress runner
	if (inCypress) {
		return document;
	}

	var top_elt = document;

	try {
		top_elt = top.document;
		var body_elt = top_elt.getElementsByTagName("body")[0];
		if (body_elt) {
			return top_elt;
		}
	}
	catch (e){
	//	console.err("lib_alertbox_getbody_doc_element : " + e);
	}
	// 2e poging
	try {
		if (parent) {
			top_elt = parent.document;
			var body_elt = top_elt.getElementsByTagName("body")[0];
			if (body_elt) {
				return top_elt;
			}
		}
	}
	catch (e){
		// console.err("lib_alertbox_getbody_doc_element, 2e poging : " + e);
	}
	// 3e poging
	try {
		if (top) {
			top_elt = top.document;
			var body_elt = top_elt.getElementsByTagName("body")[0];
			if (body_elt) {
				return top_elt;
			}
		}
	}
	catch (e) {
//		console.err("lib_alertbox_getbody_doc_element : " + e);
//		huidige document dan maar
		return document;
	}
	// if all else fails
	return document;
}



function lib_getAbsoluteOffsetTop(obj) {
    var top = obj.offsetTop;
    var parent = obj.offsetParent;
    while (parent && parent != document.body) {
     	top += (parent.offsetTop - parent.scrollTop);
     	parent = parent.offsetParent;
    }
    return top;
}

function lib_getAbsoluteOffsetLeft(obj) {
    var left = obj.offsetLeft;
    var parent = obj.offsetParent;
    while (parent && parent != document.body) {
     	left += (parent.offsetLeft - parent.scrollLeft);
     	parent = parent.offsetParent;
    }
    return left;
}


//	retrieves the scroll top
//
function lib_scrolltop() {
	if (document.body.scrollTop>0) {
		return document.body.scrollTop;	// most likely IE7
	} else {
		return (window.pageYOffset ? window.pageYOffset : document.getElementsByTagName("html")[0].scrollTop);
	}
}

//   -			-			-			-			-			WINDOWS

//  Old-school popup
//
/**
 * Maakt een adres absoluut, gemeten vanaf het document waarin de vensters staan.
 * Nodig om te vergelijken: het iframe geeft zijn src altijd absoluut terug,
 * terwijl aanroepers meestal een relatief adres meegeven.
 */
function lib_UrlAbsoluut(url, basis) {
	try { return new URL(String(url), basis || document.baseURI).href; }
	catch (e) { return String(url || ''); }
}

/**
 * Staat dit adres al open, als venster of als zijpaneel?
 *
 * De vraag wordt aan de DOM gesteld en niet aan een geheugen: elk venster zet een
 * iframe met de url in het topdocument, en elk zijpaneel staat met zijn url op de
 * stapel. Dat is zelfopruimend — sluit het venster en het antwoord is vanzelf weer
 * nee. Hiervoor stonden er drie tijdklokjes op deze vraag (600 ms, 1500 ms, en een
 * vergelijking met alleen het bovenste paneel). Een klok is het verkeerde
 * gereedschap: binnen die tijd kon je een net gesloten record niet heropenen, en
 * erbuiten glipte een dubbele opening er alsnog doorheen.
 *
 * @param {string} url Het adres dat geopend zou worden
 * @returns {boolean}
 */
/**
 * De panelenstapel, in lijn gebracht met wat er op het scherm staat.
 *
 * Elk paneel staat in de stapel én als element in de DOM, met hetzelfde id. Dat zijn
 * twee waarheden, en ze lopen uiteen zodra een paneel buiten lib_CloseSidePanel om
 * verdwijnt: een pagina die opnieuw laadt, een element dat elders wordt weggehaald.
 * Daarna beweert de stapel dat er een paneel open staat terwijl het scherm leeg is —
 * en daar hangen drie besluiten aan: paneel of venster sluiten (lib_ClosePanel), is dit
 * adres al open (lib_IsOpenUrl), en welk adres in de balk komt (lib_sidepanel_syncUrl).
 *
 * Vandaar: vóór elk van die besluiten de regels weggooien waarvan het element weg is.
 * lib_CloseSidePanel zoekt het te sluiten paneel al rechtstreeks in de DOM; dit trekt
 * de rest van de boekhouding daarnaartoe.
 *
 * @param {Window} topWindow Het venster waar de stapel op staat.
 * @returns {Array} Dezelfde stapel, zonder de regels van verdwenen panelen.
 */
function lib_sidepanel_stapel(topWindow) {
	var stapel = (topWindow && topWindow.lib_sidepanel_stack) || [];
	try {
		var doc = topWindow.document;
		for (var i = stapel.length - 1; i >= 0; i--) {
			var regel = stapel[i];
			if (regel && regel.id && !doc.getElementById(regel.id)) {
				stapel.splice(i, 1);
			}
		}
	} catch (e) {
		// Geen toegang tot het document: laat de stapel zoals hij is.
	}
	return stapel;
}

function lib_IsOpenUrl(url) {
	if (!url) { return false; }
	var top_elt = lib_alertbox_getbody_doc_element();
	if (!top_elt) { return false; }
	var topWindow = top_elt.defaultView || top_elt.parentWindow || window;
	var doel = lib_UrlAbsoluut(url, top_elt.baseURI);

	var stapel = lib_sidepanel_stapel(topWindow);
	if (stapel && stapel.length) {
		for (var i = 0; i < stapel.length; i++) {
			if (stapel[i] && lib_UrlAbsoluut(stapel[i].url, top_elt.baseURI) === doel) { return true; }
		}
	}

	var frames = top_elt.querySelectorAll('iframe[id^="__lib_win_iframe_"]');
	for (var j = 0; j < frames.length; j++) {
		if (frames[j].src && frames[j].src === doel) { return true; }
	}
	return false;
}

function lib_OpenPopupCentered(adres, naam, win_width, win_height, title) {
	var params = ''

	try {
		var left   = Math.round( Math.max(1, (lib_top_screen_width()  - win_width )/2) );
		var top    = Math.round( Math.max(1, (lib_top_screen_height() - win_height)/2) );
		params = 'top='+top.toString()+', left='+left.toString();
	}
	catch (e) {
		params = 'top=1, left=1'
	}
    params = params + ', width=' + win_width.toString() + ', height = ' + win_height.toString() + ', directories=no, location=no, menubar=no, resizable=no, scrollbars=no, status=no, toolbar=no';
	newwin=window.open(adres,naam, params);
	if (window.focus) {newwin.focus()}
	return newwin;
}


// Gestapelde vensters: een venster dat boven een ander venster opent, staat met zijn bovenkant een halve titelbalk onder
// de bovenkant van het venster eronder, wat de maat van beide vensters ook is (het tweede een halve titelbalk lager dan
// het eerste, het derde weer een halve titelbalk lager dan het tweede). Gecentreerd plus een vaste verschuiving lukte
// dat niet: een lager of hoger venster kwam dan hoger of lager te staan dan het venster eronder. Het onderste venster
// blijft gecentreerd. Een gestapeld venster krijgt de klasse gestapeld (library.css: bovenaan uitgelijnd, en niet
// verder dan de onderkant van het scherm) en zijn afstand tot de bovenkant in --lib-window-stapel; het groeit daarna
// alleen naar beneden. Slepen (top/left) en maximaliseren werken los daarvan. Uit voor een hele site:
// lib_window_stapelen = false.
var lib_window_stapelen = true;

function lib_window_stapel(container, doc) {
	if (!lib_window_stapelen || !container || !doc) { return 0; }
	// Het venster direct eronder: het laatst geopende andere venster.
	var onder = null;
	var vensters = doc.querySelectorAll('div.lib_window_container[id^="__lib_win"]');
	for (var i = 0; i < vensters.length; i++) {
		if (vensters[i] !== container) { onder = vensters[i]; }
	}
	var dialoog = onder && onder.querySelector('.lib_window_dialog');
	if (!dialoog) { return 0; }
	var titel = container.querySelector('.lib_window_caption');
	var hoogte = (titel && titel.offsetHeight) || lib_caption_height;
	var boven = Math.max(0, Math.round(dialoog.getBoundingClientRect().top + hoogte / 2));
	container.classList.add('gestapeld');
	container.style.setProperty('--lib-window-stapel', boven + 'px');
	return boven;
}

// 	Open a centered DIV
//
// 	new: win_content to add content instead of an iframe
//
function lib_OpenWindowCentered(adres, naam, win_width, win_height, title, win_content) {
	// Guard against accidental double-opens: a double-click or two handlers wired
	// to the same action fire near-instantly, opening the same URL twice. Ignore a
	// repeat of the same URL within 600ms (a real re-open is a separate, later
	// action). Only guards URL mode — content popups (win_content) are exempt.
	// Staat dit adres al open, dan is er niets te doen. Gevraagd aan de DOM, niet
	// aan een klok: zie lib_IsOpenUrl.
	if (adres && lib_IsOpenUrl(adres)) {
		return null;
	}

	// WAAROM DEZE REGEL. "Waarom is dit een venster en geen zijpaneel?" bleef
	// onbeantwoordbaar: de paneelkeuze in openFormPopup meldde keurig "zijpaneel",
	// en tóch stond er een venster op het scherm. Er is dus nog een aanroeper. Wie
	// dat is staat in de aanroepstapel, dus die wordt hier meegegeven. Alleen met
	// debugmodus aan; verder kost het niets.
	if (window.cmaLog && typeof window.cmaLog.log === 'function') {
		var herkomst = '';
		try {
			herkomst = (new Error()).stack || '';
		} catch (e) {
			herkomst = '(geen aanroepstapel)';
		}
		window.cmaLog.log('[lib_OpenWindowCentered] venster geopend', {
			adres: adres || '(eigen inhoud)',
			naam: naam,
			titel: title,
			aanroeper: herkomst
		});
	}

	var mObj = null;
	try {
		// Fix relative URLs when using clean URLs in the CMA
		// form.php?... should resolve to /cma/form.php?... not /cma/form/xxx/form.php?...
		// Alleen op een CMA-pagina: op de front-end van een site is een relatief adres relatief aan de pagina zelf.
		if (adres && !adres.startsWith('/') && !/^[a-z][a-z0-9+.-]*:/i.test(adres) && /\/cma\//.test(window.location.pathname)) {
			adres = '/cma/' + adres;
		}
		var top_elt = lib_alertbox_getbody_doc_element();
		if (top_elt.body) {
			// bepaal nieuw vensternummer
			lib_win_counter = lib_OpenWindowGetNextId();

			var outer_width  = win_width  + 2;
			var outer_height = win_height + lib_caption_height + 2;

			var windowId = "__lib_win" + lib_win_counter.toString();
			// Get z-index from unified manager
			var zIndex = lib_zindex_manager.push(windowId, 'window');

			var mObj = top_elt.getElementsByTagName("body")[0].appendChild(top_elt.createElement("div"));
			mObj.id			  		= windowId;
			mObj.className	= "lib_window_container";
			// Container is now fullscreen via CSS with its own backdrop - eliminates fader z-index sync issues
			mObj.style.zIndex 		= zIndex;

			// Click on backdrop (container) closes the window
			mObj.addEventListener('click', function(e) {
				if (e.target === mObj) {
					lib_OpenWindowCenteredClose();
				}
			});

			// note the webkit items; scrolling iframe on ios is a bitch..
			// Dialog size is set inline, container is fullscreen via CSS
			mObj.innerHTML 	= "<div class=\"lib_window_dialog\" style=\"width:" + outer_width + "px;height:" + outer_height + "px" + (win_content ? ';background-image:none' : '') + "\"><div class=\"lib_window_caption\" id=\"lib_window_caption_"+lib_win_counter.toString()+"\">" +
				"<a href=\"javascript:lib_OpenWindowCenteredClose()\" title=\"Sluit venster\"><div class=\"lib_window_close\"></div></a>" +
				"<div class=\"lib_window_max\"  title=\"Vergroot/Verklein venster\" onclick=\"lib_OpenWindowCenteredMax()\"></div>" +
				(title ? "<div class=\"lib_window_caption_title\">" + title.firstUppercase() + "</div>" : "") + "</div>" +
                (win_content ? "<div class=\"popup-content\" style=\"height:calc(100% - 34px);overflow:auto;-webkit-overflow-scrolling:touch;\">" + win_content + "</div>" : "<div style=\"height:100%;width:100%;-webkit-overflow-scrolling:touch;overflow:auto\"><iframe id=\"__lib_win_iframe_" + lib_win_counter.toString() + "\" class=\"popup-content\" style=\"width:calc(100%);height:calc(100% - 34px)\" frameborder=0 src=\'"+adres+"\'></iframe></div>" ) +
				"</div>";

			lib_screen_fade( );

			// Drag the dialog (not container) by its caption bar
			// Dialog has position:relative so top/left changes move it within the flex container
			var dialogElt = mObj.querySelector('.lib_window_dialog');
			var captionElt = top_elt.getElementById("lib_window_caption_" + lib_win_counter.toString());
			if (dialogElt && captionElt) {
				dragElement(dialogElt, captionElt);
			}
			lib_window_stapel(mObj, top_elt);
			// Te laag voor de inhoud: het venster groeit mee, ook als de inhoud later verandert.
			lib_OpenWindowAutoGrow(mObj, win_content
				? mObj.querySelector('.lib_window_dialog > .popup-content')
				: top_elt.getElementById("__lib_win_iframe_" + lib_win_counter.toString()));

			// Het iframe: de titel van de pagina in de titelbalk als er geen titel is, en aan het eind van de inhoud niet de pagina
			// erachter laten scrollen. De hoogte regelt lib_OpenWindowAutoGrow.
			if (!win_content) {
				var iframe = top_elt.getElementById("__lib_win_iframe_" + lib_win_counter.toString());
				if (iframe) {
					iframe.addEventListener('load', function() {
						try {
							var iframeDoc = iframe.contentDocument || iframe.contentWindow.document;
							iframeDoc.documentElement.style.overscrollBehavior = 'contain';
							if (!mObj.querySelector('.lib_window_caption_title') && iframeDoc.title) {
								var caption = mObj.querySelector('.lib_window_caption');
								if (caption) {
									var titleDiv = document.createElement('div');
									titleDiv.className = 'lib_window_caption_title';
									titleDiv.textContent = iframeDoc.title;
									caption.appendChild(titleDiv);
								}
							}
						} catch(e) { /* ander domein */ }
					});
				}
			}

		} else {
			lib_OpenPopupCentered(adres, naam, win_width, win_height, title);
		}
	}
	catch (e) {
		if (mObj) { mObj.innerHTML='';mObj.style.visibility = 'hidden';}
		lib_screen_fade();
		lib_OpenPopupCentered(adres, naam, win_width, win_height, title);
	}
}


/**
 * Een venster dat te laag is voor zijn inhoud groeit vanzelf mee, ook als die inhoud later verandert (regels erbij, plaatjes
 * geladen, een volgende pagina in het iframe). Nooit hoger dan het scherm (de max-height van de dialoog, ook gestapeld); daarboven
 * scrollt de inhoud. Een iframe-pagina die ruim (meer dan 50px) korter is dan het venster, laat het één keer krimpen. Een pagina
 * met data-venster="passend" op de body krijgt een venster dat steeds precies om de inhoud past (minimaal 240px). Een venster dat
 * gemaximaliseerd is of data-vaste-maat heeft (een pagina die het venster als vlak gebruikt), houdt zijn maat. De dialoog staat gecentreerd in de laag (een gestapeld venster bovenaan), dus alleen de hoogte
 * verandert. inhoud: het iframe, of bij eigen HTML de div met die HTML.
 */
function lib_OpenWindowAutoGrow(container, inhoud) {
	var dialoog = container && container.querySelector('.lib_window_dialog');
	if (!dialoog || !inhoud || !window.MutationObserver) return;
	var win = container.ownerDocument.defaultView || window;
	function grens() {
		var m = parseFloat(win.getComputedStyle(dialoog).maxHeight);
		return Math.min(isNaN(m) ? Infinity : m, win.innerHeight - 20);
	}
	// meet(): hoeveel pixels inhoud er onder de rand wegvalt (negatief: hoeveel ruimte er onder de inhoud over is)
	function groei(meet, passend) {
		if (!dialoog.isConnected || container.classList.contains('maximized') || container.hasAttribute('data-vaste-maat')) return;
		var tekort = meet();
		// Passend: valt er iets onder de rand weg, dan altijd groeien (anders een scrollbalk om 1 of 2 pixels); krimpen pas vanaf 3px ruimte.
		if (passend ? tekort <= 0 && tekort >= -2 : tekort <= 1) return;
		var oud = dialoog.offsetHeight;
		var nieuw = Math.min(oud + tekort, grens());
		if (passend) { nieuw = Math.max(240, nieuw); }
		if (passend ? nieuw === oud : nieuw <= oud) return;
		dialoog.style.height = nieuw + 'px';
	}
	function volg(root, meet, passend) {
		var check = function () { groei(meet, passend); };
		new MutationObserver(check).observe(root, { childList: true, subtree: true, attributes: true, characterData: true });
		// Een webcomponent (lib-uploader) bouwt zich op in zijn shadow DOM: dat ziet de MutationObserver niet, wel de maat van root.
		if (window.ResizeObserver) { new ResizeObserver(check).observe(root); }
		root.addEventListener('load', check, true);	// plaatjes
		check();
	}
	if (inhoud.tagName === 'IFRAME') {
		inhoud.addEventListener('load', function () {
			try {
				var doc = inhoud.contentDocument;
				if (!doc || !doc.body) return;
				var passend = doc.body.getAttribute('data-venster') === 'passend';
				// De natuurlijke hoogte van de inhoud (de onderkant van het laagste element plus de ruimte onder de body), min de hoogte
				// van het iframe: negatief is ruimte over. Tegen het iframe zelf gemeten: in quirks-modus is documentElement.clientHeight
				// de hoogte van de pagina, niet van het zichtbare deel. Een vast element (knoppenbalk onderaan, een foutkaart) telt niet
				// mee; staat er alleen zoiets, dan is er niets te meten (0: niet groeien of krimpen).
				var natuurlijk = function () {
					var onder = 0, gemeten = false;
					for (var k = doc.body.firstElementChild; k; k = k.nextElementSibling) {
						if (k.tagName === 'SCRIPT' || k.tagName === 'STYLE') continue;
						var st = doc.defaultView.getComputedStyle(k);
						if (st.display === 'none' || st.position === 'fixed') continue;
						onder = Math.max(onder, k.getBoundingClientRect().bottom + doc.defaultView.pageYOffset + (parseFloat(st.marginBottom) || 0));
						gemeten = true;
					}
					if (!gemeten) return 0;
					var bs = doc.defaultView.getComputedStyle(doc.body);
					return Math.ceil(onder + (parseFloat(bs.paddingBottom) || 0) + (parseFloat(bs.marginBottom) || 0)) - inhoud.clientHeight;
				};
				if (passend) {
					volg(doc.body, natuurlijk, true);
					return;
				}
				// Is de pagina ruim (meer dan 50px) korter dan het venster, dan krimpt het venster één keer naar de inhoud; daarna
				// groeit het alleen nog mee.
				var over = -natuurlijk();
				if (over > 50 && !container.classList.contains('maximized') && !container.hasAttribute('data-vaste-maat')) {
					dialoog.style.height = Math.max(lib_caption_height + 60, dialoog.offsetHeight - over) + 'px';
				}
				volg(doc.body, function () {
					return Math.max(doc.documentElement.scrollHeight, doc.body.scrollHeight) - inhoud.clientHeight;
				}, false);
			} catch (e) { /* ander domein: gevraagde maat houden */ }
		});
	} else {
		volg(inhoud, function () { return inhoud.scrollHeight - inhoud.clientHeight; });
	}
}

function lib_OpenWindowCount() {
	// Count traditional popup windows - check all possible slots (windows may have gaps)
	var top_elt = lib_alertbox_getbody_doc_element();
	var popupCount = 0;
	for (var i = 1; i <= 20; i++) {
		if (top_elt.getElementById("__lib_win" + i.toString())) {
			popupCount++;
		}
	}

	// Also count sidepanels (if user prefers sidepanels)
	var sidepanelCount = top_elt.querySelectorAll('.lib_sidepanel_container').length;

	return popupCount + sidepanelCount;
}

function lib_OpenWindowGetElement( iCounter ) {
	var top_elt = lib_alertbox_getbody_doc_element();
	if (!iCounter) {
		// Backward compat: find topmost window when no argument
		return lib_OpenGetTopmostWindow();
	}
	return top_elt.getElementById("__lib_win" + iCounter.toString());
}

/**
 * Get the topmost (highest numbered) existing popup window element
 * Handles gaps in window numbering (e.g., win2 exists but win1 was closed)
 */
function lib_OpenGetTopmostWindow() {
	var top_elt = lib_alertbox_getbody_doc_element();
	// Count down from max to find highest numbered existing window
	for (var i = 20; i >= 1; i--) {
		var el = top_elt.getElementById("__lib_win" + i.toString());
		if (el) return el;
	}
	return null;
}

/**
 * Get the next available window ID for creating a new window
 * Returns highest existing window number + 1
 */
function lib_OpenWindowGetNextId() {
	var top_elt = lib_alertbox_getbody_doc_element();
	// Find highest numbered existing window
	for (var i = 20; i >= 1; i--) {
		if (top_elt.getElementById("__lib_win" + i.toString())) {
			return i + 1;
		}
	}
	return 1; // No windows exist, start at 1
}


// 	Maximize
//
function lib_OpenWindowCenteredMax() {
	var container = lib_OpenWindowGetElement();
	if (!container) return;

	// Toggle the maximized state on the container. The dialog sizing is driven by the
	// `.lib_window_container.maximized .lib_window_dialog` rule in library.css (with
	// !important). We deliberately do NOT set inline width/height here: inline styles
	// cannot override the `!important` mobile dialog rules in cma/assets/css/form.css
	// (95vw/90vh on <=768px), which is why direct inline resizing did nothing there.
	$(container).toggleClass("maximized");
}

//
// Check if popup content has unsaved changes
//
function lib_OpenWindowHasUnsavedChanges() {
	try {
		var lw = lib_OpenGetTopmostWindow();
		if (lw) {
			// Check iframe content for unsaved changes
			var iframe = lw.querySelector('iframe');
			if (iframe && iframe.contentWindow) {
				// Check for CMA form controller isDirty (window.cmaForm)
				if (iframe.contentWindow.cmaForm && iframe.contentWindow.cmaForm.isDirty) {
					return true;
				}
				// Check for legacy form controller isDirty (window.formController)
				if (iframe.contentWindow.formController && iframe.contentWindow.formController.isDirty) {
					return true;
				}
				// Check for inline editor isDirty
				if (iframe.contentWindow.inlineEdit && iframe.contentWindow.inlineEdit.isDirty) {
					return true;
				}
				// Check for global isDirty flag
				if (iframe.contentWindow.isDirty) {
					return true;
				}
			}
		}
	} catch(e) {
		// Cross-origin or other error - assume no changes
	}
	return false;
}

//
// Close popup with optional unsaved changes check
//
async function lib_OpenWindowCenteredClose(skipConfirm) {
	// Default to true if skipConfirm is null or undefined
	if (skipConfirm == null) {
		skipConfirm = true;
	}

	// Check for unsaved changes unless skipConfirm is true
	if (!skipConfirm && lib_OpenWindowHasUnsavedChanges()) {
		var confirmed = await libConfirm('Je hebt niet-opgeslagen wijzigingen.', {
			title: 'Niet-opgeslagen wijzigingen',
			confirmText: 'Scherm verlaten',
			cancelText: 'Annuleren',
			type: 'warning'
		});
		if (!confirmed) {
			return; // User cancelled, don't close
		}
	}

	try {
		// zoek het laatste window op!
		var top_elt = lib_alertbox_getbody_doc_element();
		var lw = lib_OpenGetTopmostWindow();
		// Same bookkeeping as lib_CloseSidePanel: let the opener know whether
		// the form in this popup changed anything (see lib_PanelDataChanged).
		try {
			var topWin = top_elt.defaultView || top_elt.parentWindow || window;
			topWin.lib_popup_lastClose = { dataChanged: lib_PanelDataChanged(lw) };
		} catch (e) { /* best effort */ }
		if (!lw) {

			if( self != top ) {
				lw = window.parent.lib_OpenWindowCenteredClose(true); // Pass skipConfirm=true to parent
				// libLog.log("lib_OpenWindowCenteredClose: calling parent to close the window");
			} else {
				// libLog.log("lib_OpenWindowCenteredClose: Doing nothing");
			}

		} else {
			var windowId = "__lib_win" + lib_win_counter.toString();
			// libLog.log("lib_OpenWindowCenteredClose: Closing window with id", windowId);
			// Remove from z-index manager
			lib_zindex_manager.pop(windowId);
			$(lw).remove();
			// libLog.log("lib_OpenWindowCenteredClose: Closing window success");
			lib_screen_fade();
		}

		if (dialog_center_interval) {
			clearInterval( dialog_center_interval );
			dialog_center_interval = null;
		}

		lib_screen_fade();
	}
	catch(e) {
		// Clean up all possible window elements
		for (var i = 1; i <= 10; i++) {
			$("#__lib_win" + i).remove();
		}
		// Also remove fader
		$("#" + fader_name).remove();
		lib_screen_fade();
	}
}

// 	Open a centered window showing an image (usage : <a href="groteplaatje.jpg" onclick='lib_image_window_ImageZoom('groteplaatje.jpg');return false">)
//
function lib_window_ImageZoom( imagepath, sTitle ) {
	var top_elt = lib_alertbox_getbody_doc_element();
	var large_image = new Image();
    large_image.onload = function () {
		var win_width = Math.min( large_image.width, $(top_elt).width()-20);
		var win_height = Math.min( large_image.height, $(top_elt).height()-20);
		lib_OpenWindowCentered ("about:blank", "", win_width, win_height, (sTitle ? sTitle : win_height>200?"Vergroot venster":"Beeld"),"<script src=/library/library.min.js></script><img src='"+imagepath+"' onclick='javascript:lib_OpenWindowCenteredClose()' alt='Sluit venster'>");
	}
	large_image.onerror = function () {
		var naam = String(imagepath).split('/').pop().split('?')[0];
		libAlert("De afbeelding kon niet worden geladen: '" + naam + "'.\n\nControleer of het bestand nog bestaat en een afbeelding is (geen video of ander bestandstype).");
	}
	// should be placed below onload for IE
	large_image.src = imagepath;
}

//   -			-			-			-			-			COOKIES

function lib_createCookie(name,value,days) {
	if (days) {
		var date = new Date();
		date.setTime(date.getTime()+(days*24*60*60*1000));
		var expires = "; expires="+date.toUTCString();
	}
	else var expires = "";
	document.cookie = name+"="+value+expires+"; path=/";
}

function lib_readCookie(name) {
	var nameEQ = name + "=";
	var ca = document.cookie.split(';');
	for(var i=0;i < ca.length;i++) {
		var c = ca[i];
		while (c.charAt(0)==' ') c = c.substring(1,c.length);
		if (c.indexOf(nameEQ) == 0) return c.substring(nameEQ.length,c.length);
	}
	return null;
}

function lib_eraseCookie(name) {
	lib_createCookie(name,"",-1);
}

//   -			-			-			-			-			LOCAL STORAGE

// Stores a value in localStorage with optional prefix
function lib_storage_set(name, value, prefix) {
	var key = (prefix ? prefix + '_' : '') + name;
	localStorage.setItem(key, value);
}

// Retrieves a value from localStorage
function lib_storage_get(name, prefix) {
	var key = (prefix ? prefix + '_' : '') + name;
	return localStorage.getItem(key);
}

// Removes a value from localStorage
function lib_storage_remove(name, prefix) {
	var key = (prefix ? prefix + '_' : '') + name;
	localStorage.removeItem(key);
}

// Debug panel for localStorage - shows all stored values with optional prefix filter
function lib_storage_debug(prefix) {
	var debugId = 'lib_storage_debug';
	var existing = document.getElementById(debugId);
	if (existing) {
		existing.parentNode.removeChild(existing);
	}

	var panel = document.createElement('div');
	panel.id = debugId;
	panel.style.cssText = 'position:fixed;bottom:10px;right:10px;width:400px;max-height:300px;overflow:auto;background:#fff;border:2px solid #333;border-radius:5px;font-family:monospace;font-size:var(--font-size-sm);z-index:999999;box-shadow:0 2px 10px rgba(0,0,0,0.3);';

	var header = '<div style="background:#333;color:#fff;padding:8px;font-weight:bold;">' +
		'localStorage Debug' + (prefix ? ' (prefix: ' + prefix + ')' : '') +
		'<span onclick="document.getElementById(\'' + debugId + '\').remove()" style="float:right;cursor:pointer;padding:0 5px;">✕</span>' +
		'<span onclick="lib_storage_debug(\'' + (prefix || '') + '\')" style="float:right;cursor:pointer;padding:0 10px;">↻</span>' +
		'</div>';

	var content = '<div style="padding:8px;">';
	var count = 0;

	for (var i = 0; i < localStorage.length; i++) {
		var key = localStorage.key(i);
		if (!prefix || key.indexOf(prefix + '_') === 0) {
			var value = localStorage.getItem(key);
			var displayValue = value && value.length > 50 ? value.substring(0, 50) + '...' : value;
			content += '<div style="margin-bottom:6px;padding:4px;background:#f5f5f5;border-radius:3px;">' +
				'<span class="libjs__strong" style="color:#0066cc;">' + key + '</span><br>' +
				'<span style="color:#666;">' + (displayValue || '(empty)') + '</span>' +
				'<span onclick="lib_storage_remove(\'' + key + '\');lib_storage_debug(\'' + (prefix || '') + '\')" style="float:right;cursor:pointer;color:red;font-size:var(--font-size-2xs);">delete</span>' +
				'</div>';
			count++;
		}
	}

	if (count === 0) {
		content += '<div style="color:#999;text-align:center;padding:20px;">No items found</div>';
	}

	content += '</div>';
	panel.innerHTML = header + content;
	document.body.appendChild(panel);
}

//   -			-			-			-			-			SCREEN METRICS

// returns the VISIBLE part of the window
//
function lib_window_height () {
	return window.innerHeight ? window.innerHeight : document.getElementsByTagName("html")[0].offsetHeight;
}

// returns the VISIBLE part of the window
//
function lib_window_width () {
	return window.innerWidth ? window.innerWidth : document.getElementsByTagName("html")[0].offsetWidth;
}

// returns the TOTAL height of the page
//
function lib_screen_height () {
	return window.innerHeight ? window.innerHeight : document.body.clientHeight;
}

// returns the TOTAL width of the page
//
function lib_screen_width () {
	return window.innerWidth ? window.innerWidth : document.body.clientWidth;
}

// returns the TOTAL width of the page
//
function lib_top_screen_width () {
	var elt = window;
	try {
		elt = window.top.window;
	}
	catch(e) {}
	return elt.innerWidth ? elt.innerWidth : elt.document.body.clientWidth;
}

function lib_top_screen_height () {
	var elt = window;
	try {
		elt = window.top.window;
	}
	catch(e) {}
	return elt.innerHeight ? elt.innerHeight : elt.document.body.clientHeight;
}

// NOTE: lib_getAbsoluteOffsetTop and lib_getAbsoluteOffsetLeft are defined earlier (lines ~706-724)
//   -			-			-			-			-			SCREEN FADER

function lib_screen_fade( ) {
	// Each window container now has its own backdrop via CSS (position: fixed; inset: 0; background-color)
	// This eliminates z-index sync issues between fader and windows
	// We only need to keep the window counter in sync
	lib_OpenWindowCount();

	// Remove any legacy fader element that might exist
	try {
		var top_elt = lib_alertbox_getbody_doc_element();
		var fader = top_elt.getElementById(fader_name);
		if (fader) {
			$(fader).remove();
		}
	} catch (e) {
		// Ignore errors
	}

	// De shim onder de bovenste popup volgt elke wijziging in de stapel vensters.
	try {
		var shim_doc = lib_alertbox_getbody_doc_element();
		lib_popup_shim.bijwerken(shim_doc);
		lib_popup_shim.bewaak(shim_doc);
	} catch (e) {
		// Ignore errors
	}
}


//   -			-			-			-			-			STRING FUNCTIONS


String.prototype.lib_contains_numbers = function () {
	return /\d/.test(this)
}

String.prototype.lib_trim = function () {
    return this.replace(/^\s*/, "").replace(/\s*$/, "");
}

String.prototype.lib_trim_all = function () {
	var strOrig = this;
    while (strOrig.search(" ")!=-1) {
	    strOrig=strOrig.replace(" ", "");
    }
    return strOrig;
}

String.prototype.firstUppercase = function() {
    return this.charAt(0).toUpperCase() + this.slice(1);
}

function lib_dropLeadingZeros(num) {
	while (num.charAt(0) == "0") {
		newTerm = num.substring(1, num.length);
		num = newTerm;
	}

	if (num == "") num = "0";
	return num;
}

function lib_left(str, n){
	if (n <= 0)
	    return "";
	else if (n > String(str).length)
	    return str;
	else
	    return String(str).substring(0,n);
}

function lib_right(str, n){
    if (n <= 0)
       return "";
    else if (n > String(str).length)
       return str;
    else {
       var iLen = String(str).length;
       return String(str).substring(iLen, iLen - n);
    }
}

function lib_htmlencode(text)
{
    return text.replace(/&/g, '&amp').replace(/'/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

//   -			-			-			-			-			Custom control stuff
function control_createshim(control_divname) {return;}
function lib_control_deleteshim(control_divname) {return;}
function lib_activeX_activate() {
    var theObjects = document.getElementsByTagName("object");
    for (var i = 0; i < theObjects.length; i++) {
        theObjects[i].outerHTML = theObjects[i].outerHTML;
    }
}

function lib_DOM_getElementsByClass( searchClass,node,tag )
{
	var classElements = new Array();
	if (node == null) node = document;
	if (tag == null) tag = '*';
	var els = node.getElementsByTagName(tag);
	var elsLen = els.length;
	var pattern = new RegExp("(^|\\s)"+searchClass+"(\\s|$)");
	for (i = 0, j = 0; i < elsLen; i++) {
		if (pattern.test(els[i].className)) {
			classElements[j] = els[i];
			j++;
		}
	}
	return classElements;
}

//	Searches a single dimension array for a value, returns -1 if not found, otherwise the index within the array
//
function lib_array_find(arr, search_value) {
	var fld_num = 0;
	while (fld_num < arr.length) {
	  if (arr[fld_num].toLowerCase()==search_value.toLowerCase()) {
		 return fld_num;
	  }
	  fld_num+=1;
	}
	return -1;
}

//	Splits an string of values into an array
//
function lib_array_split(stringvalue) {
	if (stringvalue) {
		if (stringvalue.indexOf(';')!=-1) {
			return stringvalue.split(";");
		} else {
			return stringvalue.split(",");
		}
	}
}

function lib_IEVersion()
// Returns the version of Windows Internet Explorer or a -1
// (indicating the use of another browser).
{
   var rv = -1; // Return value assumes failure.
   if (navigator.appName == 'Microsoft Internet Explorer')
   {
      var ua = navigator.userAgent;
      var re  = new RegExp("MSIE ([0-9]{1,}[\.0-9]{0,})");
      if (re.exec(ua) != null)
         rv = parseFloat( RegExp.$1 );
   }
   return rv;
}

function dragElement(elmnt, grabElt) {
    var pos1 = 0, pos2 = 0, pos3 = 0, pos4 = 0;

    if (grabElt) {
        // if present, the grab Element (window title typically) is where you move the DIV from:
        grabElt.onmousedown = dragMouseDown;
    } else {
        // otherwise, move the DIV from anywhere inside the DIV:
        elmnt.onmousedown = dragMouseDown;
    }

    function dragMouseDown(e) {
        e = e || top.window.event;

        // Don't start drag if clicking on close or maximize buttons
        var target = e.target || e.srcElement;
        if (target.closest && (target.closest('.lib_window_close') || target.closest('.lib_window_max') || target.closest('a'))) {
            return; // Let the button/link handle the click
        }

        e.preventDefault();
        // get the mouse cursor position at startup:
        pos3 = e.clientX;
        pos4 = e.clientY;

        // Disable pointer events on iframes to prevent them from capturing mouse during drag
        var iframes = elmnt.querySelectorAll('iframe');
        for (var i = 0; i < iframes.length; i++) {
            iframes[i].style.pointerEvents = 'none';
        }

        top.document.onmouseup = closeDragElement;
        // call a function whenever the cursor moves:
        top.document.onmousemove = elementDrag;
    }

    function elementDrag(e) {
        e = e || top.window.event;
        e.preventDefault();
        // calculate the new cursor position:
        pos1 = pos3 - e.clientX;
        pos2 = pos4 - e.clientY;
        pos3 = e.clientX;
        pos4 = e.clientY;
        // set the element's new position:
        elmnt.style.top = (elmnt.offsetTop - pos2) + "px";
        elmnt.style.left = (elmnt.offsetLeft - pos1) + "px";
    }

    function closeDragElement() {
        // stop moving when mouse button is released:
        top.document.onmouseup = null;
        top.document.onmousemove = null;

        // Re-enable pointer events on iframes
        var iframes = elmnt.querySelectorAll('iframe');
        for (var i = 0; i < iframes.length; i++) {
            iframes[i].style.pointerEvents = '';
        }
    }
}

// 	Drag object from www.youngpup.net
//
var Drag = {

	obj : null,

	init : function(o, oRoot, minX, maxX, minY, maxY, bSwapHorzRef, bSwapVertRef, fXMapper, fYMapper)
	{
		o.onmousedown	= Drag.start;

		o.hmode			= bSwapHorzRef ? false : true ;
		o.vmode			= bSwapVertRef ? false : true ;

		o.root = oRoot && oRoot != null ? oRoot : o ;

		if (o.hmode  && isNaN(parseInt(o.root.style.left ))) o.root.style.left   = "0px";
		if (o.vmode  && isNaN(parseInt(o.root.style.top  ))) o.root.style.top    = "0px";
		if (!o.hmode && isNaN(parseInt(o.root.style.right))) o.root.style.right  = "0px";
		if (!o.vmode && isNaN(parseInt(o.root.style.bottom))) o.root.style.bottom = "0px";

		o.minX	= typeof minX != 'undefined' ? minX : null;
		o.minY	= typeof minY != 'undefined' ? minY : null;
		o.maxX	= typeof maxX != 'undefined' ? maxX : null;
		o.maxY	= typeof maxY != 'undefined' ? maxY : null;

		o.xMapper = fXMapper ? fXMapper : null;
		o.yMapper = fYMapper ? fYMapper : null;

		o.root.onDragStart	= new Function();
		o.root.onDragEnd	= new Function();
		o.root.onDrag		= new Function();
	},

	start : function(e)
	{
		var o = Drag.obj = this;
		e = Drag.fixE(e);
		if (e) {
			var y = parseInt(o.vmode ? o.root.style.top  : o.root.style.bottom);
			var x = parseInt(o.hmode ? o.root.style.left : o.root.style.right);
			o.root.onDragStart(x, y);

			o.lastMouseX	= e.clientX;
			o.lastMouseY	= e.clientY;

			if (o.hmode) {
				if (o.minX != null)	o.minMouseX	= e.clientX - x + o.minX;
				if (o.maxX != null)	o.maxMouseX	= o.minMouseX + o.maxX - o.minX;
			} else {
				if (o.minX != null) o.maxMouseX = -o.minX + e.clientX + x;
				if (o.maxX != null) o.minMouseX = -o.maxX + e.clientX + x;
			}

			if (o.vmode) {
				if (o.minY != null)	o.minMouseY	= e.clientY - y + o.minY;
				if (o.maxY != null)	o.maxMouseY	= o.minMouseY + o.maxY - o.minY;
			} else {
				if (o.minY != null) o.maxMouseY = -o.minY + e.clientY + y;
				if (o.maxY != null) o.minMouseY = -o.maxY + e.clientY + y;
			}

			document.onmousemove	= Drag.drag;
			document.onmouseup		= Drag.end;
		}
		return false;
	},

	drag : function(e)
	{
		e = Drag.fixE(e);
		var o = Drag.obj;

		if (e) {
			var ey	= e.clientY;
			var ex	= e.clientX;
			var y = parseInt(o.vmode ? o.root.style.top  : o.root.style.bottom);
			var x = parseInt(o.hmode ? o.root.style.left : o.root.style.right);
			var nx, ny;

			if (o.minX != null) ex = o.hmode ? Math.max(ex, o.minMouseX) : Math.min(ex, o.maxMouseX);
			if (o.maxX != null) ex = o.hmode ? Math.min(ex, o.maxMouseX) : Math.max(ex, o.minMouseX);
			if (o.minY != null) ey = o.vmode ? Math.max(ey, o.minMouseY) : Math.min(ey, o.maxMouseY);
			if (o.maxY != null) ey = o.vmode ? Math.min(ey, o.maxMouseY) : Math.max(ey, o.minMouseY);

			nx = x + ((ex - o.lastMouseX) * (o.hmode ? 1 : -1));
			ny = y + ((ey - o.lastMouseY) * (o.vmode ? 1 : -1));

			if (o.xMapper)		nx = o.xMapper(y)
			else if (o.yMapper)	ny = o.yMapper(x)

			Drag.obj.root.style[o.hmode ? "left" : "right"] = nx + "px";
			Drag.obj.root.style[o.vmode ? "top" : "bottom"] = ny + "px";
			Drag.obj.lastMouseX	= ex;
			Drag.obj.lastMouseY	= ey;

			Drag.obj.root.onDrag(nx, ny);
		}
		return false;
	},

	end : function()
	{
		document.onmousemove = null;
		document.onmouseup   = null;
		Drag.obj.root.onDragEnd(	parseInt(Drag.obj.root.style[Drag.obj.hmode ? "left" : "right"]),
									parseInt(Drag.obj.root.style[Drag.obj.vmode ? "top" : "bottom"]));
		Drag.obj = null;
	},

	fixE : function(e)
	{
		if (typeof e == 'undefined') e = window.event;
		if (e) {
			if (typeof e.layerX == 'undefined') e.layerX = e.offsetX;
			if (typeof e.layerY == 'undefined') e.layerY = e.offsetY;
		}
		return e;
	}
};

var tooltip=function(){
	var id = 'tooltip';
	var top = -20;
	var left = 20;
	var maxw = 400;
	var minh = 21;
	var speed = 10;
	var timer = 20;
	var endalpha = 95;
	var alpha = 0;
	var speed = 200;
	var tt = null,c,h;

	return{
		show:function(v,w,x,y,height){
			if(!tt){
				tt = document.createElement('div');tt.setAttribute('id',id);tt.style.display='none';
				c = document.createElement('div');c.setAttribute('id','tt_arrow');
				tt.appendChild(c);
				c = document.createElement('div');c.setAttribute('id','tt_content');
				tt.appendChild(c);
				document.body.appendChild(tt);

			}
//			tt.style.display = 'block';
			c.innerHTML = v;
			tt.style.width = w ? w + 'px' : 'auto';
			tt.style.zIndex=fader_zindex-3;
			if (height) {
				if (height<minh) height=minh;
				tt.style.height = height + 'px';
			}
			if (!x||!y) {
//				document.onmousemove = this.pos;
			} else {
				tt.style.top = y.toString() + 'px';
				tt.style.left = x.toString() + 'px';
			}
			if(tt.offsetWidth > maxw){tt.style.width = maxw + 'px'}
			h = parseInt(tt.offsetHeight) + top;
			if (jQueryLoaded) {
				$("#tooltip").hide();
				$("#tooltip").fadeIn( speed );
			} else {
				tt.style.display = 'block';
			}
		},
		pos:function(e){
			var u, l;
			if (typeof event != 'undefined') {
				u = event.clientY ? event.clientY + document.documentElement.scrollTop : e.pageY;
				l = event.clientX ? event.clientX + document.documentElement.scrollLeft : e.pageX;
			} else {
				u = e.pageY;
				l = e.pageX;
			}
			tt.style.top = (u - h) + 'px';
			tt.style.left = (l + left) + 'px';
		},
		fade:function(d){
			if (jQueryLoaded) {
				if (d == -1) {
					$("#tooltip").fadeOut( speed );
				} else {
					$("#tooltip").fadeIn( speed );
				}
			} else {
				if(d == -1){
					if (tt) {tt.style.display='none'}
				}
			}
		},
		hide:function(){
			if (jQueryLoaded) {
				$("#tooltip").fadeOut( speed );
			} else {
				if (tt) {tt.style.display='none'}
			}
		}
	};
}();

//   -			-			-			-			-			Social sharing
//

function lib_share_facebook( url, title, text, desc ) {
	return "http://www.facebook.com/sharer.php?s=100&p[title]="+encodeURI(title)+"&p[summary]=" + (text ? text : desc) + "&p[url]=" + encodeURI(url)
}

function lib_share_linkedin( url, title, text, desc ) {
	// + (title ? "&title=" + lib_share_EncodeUrl(title) : "") +
	return "https://www.linkedin.com/shareArticle?mini=true" + ( text || desc ? "&summary=" + lib_share_EncodeUrl((text ? text : desc)) : "") + "&url=" + lib_share_EncodeUrl( url )
}
function lib_share_twitter( url, title, text, desc ) {
	return "https://twitter.com/intent/tweet?text=" + encodeURI(title) + "&url=" + encodeURI(url)
}

//
function lib_share_EncodeUrl( strBaseUrl ) {
	var retval = strBaseUrl;

	retval = retval.replace(/\=/gi,"%3D");
	retval = retval.replace(/\?/gi,"%3F");
	retval = retval.replace(/&/gi,"%26");
	retval = retval.replace(/\//gi,"%2F");
	retval = retval.replace(/:/gi,"%3A");
	retval = retval.replace(/ /gi,"%20");

	return retval;
}

//
// http://www.html-entities.org/ , used in detail page of CMA and editable draaiboek of RP
//
function lib_encode_to_html(sInput) {
    const map = {
        '&nbsp;': ' ',
        '• ': '<li>',
        '•': '<li>',
        'ä': '&auml;', 'á': '&aacute;', 'à': '&agrave;', 'ã': '&atilde;',
        'Ä': '&Auml;', 'Á': '&Aacute;', 'À': '&Agrave;', 'Ã': '&Atilde;',
        'ë': '&euml;', 'é': '&eacute;', 'è': '&egrave;', 'ê': '&ecirc;',
        'Ë': '&Euml;', 'É': '&Eacute;', 'È': '&Egrave;',
        'ï': '&iuml;', 'í': '&iacute;', 'ì': '&igrave;', 'î': '&icirc;',
        'Ï': '&Iuml;', 'Í': '&Iacute;', 'Ì': '&Igrave;',
        'ö': '&ouml;', 'ó': '&oacute;', 'ò': '&ograve;', 'ô': '&ocirc;',
        'Ö': '&Ouml;', 'Ó': '&Oacute;', 'Ò': '&Ograve;',
        'ü': '&uuml;', 'ú': '&uacute;', 'ù': '&ugrave;',
        'Ü': '&Uuml;', 'Ú': '&Uacute;', 'Ù': '&Ugrave;',
        'ç': '&ccedil;', 'ñ': '&ntilde;', 'Ñ': '&Ntilde;',
        '®': '&reg;', '©': '&copy;', '™': '&trade;',
        '€': '&euro;', '´': '&acute;', '‘': '&lsquo;', '’': '&rsquo;',
        '“': '&ldquo;', '”': '&rdquo;', '…': '&hellip;', 'ß': '&szlig;',
        '§': '&section;', '°': '&degree;', '¹': '&sup1;', '²': '&sup2;',
        '³': '&sup3;', '˜': '&tilde;', '%E2%80%93': '-'
    };

    // Build a regex that matches any key in the map
    const regex = new RegExp(Object.keys(map).join('|'), 'g');

    return sInput.replace(regex, match => map[match]);
}

// new version supporting minimal height
//
if (jQueryLoaded) {
	(function ( $ ) {
		$.fn.autoGrow = function(options) {
			return this.each(function() {
				var settings = jQuery.extend({
					extraLine: true,
					minHeight: 60,
				}, options);

				var createMirror = function(textarea) {
					if ( jQuery(textarea).attr("data-mirrored")!="true") {
						jQuery(textarea).after('<div class="autogrow-textarea-mirror"></div>');
						jQuery(textarea).attr("data-mirrored", "true")
					}
					return jQuery(textarea).next('.autogrow-textarea-mirror')[0];
				}

				var sendContentToMirror = function (textarea) {
					mirror.innerHTML = String(textarea.value)
						.replace(/&/g, '&amp;')
						.replace(/"/g, '&quot;')
						.replace(/'/g, '&#39;')
						.replace(/</g, '&lt;')
						.replace(/>/g, '&gt;')
						.replace(/ /g, '&nbsp;')
						.replace(/\n/g, '<br />') +
						(settings.extraLine? '&nbsp;<br/>&nbsp;' : '')
					;

					if (jQuery(textarea).height() != jQuery(mirror).height())
						jQuery(textarea).height( Math.max( settings.minHeight, jQuery(mirror).height()) );
					// added DS
					textarea.scrollTop = 0;
				}

				var growTextarea = function () {
					sendContentToMirror(this);
				}

				// Create a mirror
				var mirror = createMirror(this);

				// Style the mirror
				mirror.style.display = 'none';
				mirror.style.wordWrap = 'break-word';
				mirror.style.whiteSpace = 'normal';
				mirror.style.padding = jQuery(this).css('paddingTop') + ' ' +
					jQuery(this).css('paddingRight') + ' ' +
					jQuery(this).css('paddingBottom') + ' ' +
					jQuery(this).css('paddingLeft');
				mirror.style.width = jQuery(this).css('width');
				mirror.style.fontFamily = jQuery(this).css('font-family');
				mirror.style.fontSize = jQuery(this).css('font-size');
				mirror.style.lineHeight = jQuery(this).css('line-height');

				// Style the textarea, use auto in case resizing did not solve it.
				this.style.overflow = "auto";
				this.style.minHeight = settings.minHeight;

				// Bind the textarea's event
				this.onkeyup = growTextarea;

				// Fire the event for text already present
				sendContentToMirror(this);
			});
		};
	}( jQuery ));
}

// excelTableFilter (FilterMenu, FilterCollection, filtering_init) — removed, now handled by <lib-table> web component
function lib_Form_Scale_htmleditors( iCounter ) {
	var min_height = 20;
	var max_height = 500;

	var elts = $(".cke");
	if (elts.length>0 || iCounter<2) {
		elts.each( function() {
			 oBody =  $(this).find(".cke_wysiwyg_frame ").contents().find("body");
			 if (oBody[0]) {
				var elt =  $(this).find(".cke_contents");
				if (elt) {
					// top of contentblock editors should remain invisible
					if ($(elt).height()>min_height && $(elt).height()<max_height) {
						if (oBody[0].scrollHeight>$(elt).height()) {
							$(elt).height( Math.min( max_height, Math.max( oBody[0].scrollHeight, min_height) + 15) );
						}
					}
				}
			}
		});
		// eerste na .2 seconden, daarna .5 seconden, daarna iedere 1.5 of 5 seconden afhankelijk van het aantal
		window.setTimeout( function() { lib_Form_Scale_htmleditors( iCounter + 1) }, (iCounter==0 ? 200 : (iCounter==1 ? 500 : ( elts.length > 3 ? 5000 : 1500) ) ) );
	}
}

// lib_Table_UpdateView, filtering_init, lib_Table_CleanCopy — removed, now handled by <lib-table> web component

//   -			-			-			-			-			SIDEPANEL FUNCTIONS
//
// Sidepanel - sliding panel from the right side of the screen
// Alternative to popup dialogs, can contain iframes or HTML content
//

var lib_sidepanel_counter = 0;
var lib_sidepanel_stack = [];

/**
 * Get user preference for popup style
 *
 * De KEUZE VAN DE GEBRUIKER staat in tblUsers (Voorkeuren) en wordt bij het opslaan
 * naar het cookie cma_popup_style geschreven. localStorage is daar een kopie van, en
 * die werd alleen bijgewerkt op het moment dat je de voorkeurenpagina opende. Wie zijn
 * keuze op een andere machine had gezet, of ooit "popup" koos en daarna "zijpaneel",
 * hield in deze browser de oude waarde — en zag zijn instelling genegeerd worden.
 *
 * Het cookie gaat daarom voor: dat is wat er is opgeslagen. localStorage blijft als
 * terugval staan voor het geval het cookie er (nog) niet is.
 *
 * @returns {string} 'sidepanel' or 'popup'
 */
function lib_getPopupStylePreference() {
	var uitCookie = lib_leesCookie('cma_popup_style');
	if (uitCookie === 'popup' || uitCookie === 'sidepanel') {
		return uitCookie;
	}
	try {
		return localStorage.getItem('cma_popup_style') || 'sidepanel';
	} catch (e) {
		return 'sidepanel';
	}
}

/** Eén cookie uit document.cookie, of '' als hij er niet staat. */
function lib_leesCookie(naam) {
	try {
		var delen = ('; ' + document.cookie).split('; ' + naam + '=');
		return delen.length === 2 ? decodeURIComponent(delen.pop().split(';').shift()) : '';
	} catch (e) {
		return '';
	}
}

/**
 * Set user preference for popup style
 *
 * Schrijft naar allebei: het cookie is wat lib_getPopupStylePreference() leest, en
 * localStorage blijft de terugval. Het opslaan in tblUsers doet preferences.php.
 *
 * @param {string} style 'sidepanel' or 'popup'
 */
function lib_setPopupStylePreference(style) {
	try {
		localStorage.setItem('cma_popup_style', style);
	} catch (e) {
		// localStorage not available
	}
	try {
		document.cookie = 'cma_popup_style=' + encodeURIComponent(style)
			+ '; path=/; max-age=' + (365 * 24 * 60 * 60) + '; samesite=lax';
	} catch (e) {
		// cookies niet beschikbaar
	}
}

/**
 * Open a sidepanel with iframe or HTML content
 * @param {string} url URL to load in iframe (use empty string for HTML content)
 * @param {string} name Panel identifier
 * @param {number} width Panel width in pixels
 * @param {string} title Panel title
 * @param {string} htmlContent Optional HTML content instead of iframe
 * @returns {HTMLElement} The sidepanel element
 */
/**
 * Push the newly opened sidepanel onto the clean URL.
 *
 * Mirrors the unwind logic in lib_CloseSidePanel: the state is derived from the
 * iframe URLs on the stack, so both directions read the same source and cannot
 * drift apart. Depth is the stack size; buildUrl (url-manager.js) supports three
 * levels, so anything deeper leaves the URL untouched rather than writing a
 * shape the parser cannot read back.
 *
 * @param {Window} topWindow The window owning the sidepanel stack + CMA.url
 */
/**
 * Het adres van het record in een zijpaneel (de URL van zijn iframe, met form=), of null: een paneel zonder iframe (losse HTML) of zonder
 * form (een tool-pagina) toont geen record. Alleen een paneel met een record staat in het adres van het venster: lib_sidepanel_syncUrl
 * schrijft het bij het openen, lib_sidepanel_syncUrlNaSluiten haalt het bij het sluiten weer weg.
 */
function lib_sidepanel_recordAdres(panel, topWindow) {
	var iframe = panel ? panel.querySelector('iframe') : null;
	if (!iframe || !iframe.src) return null;
	try {
		var adres = new URL(iframe.src, topWindow.location.origin);
		return adres.searchParams.get('form') ? adres : null;
	} catch (e) {
		return null;
	}
}

function lib_sidepanel_syncUrl(topWindow) {
	try {
		if (!topWindow || !topWindow.CMA || !topWindow.CMA.url) return;

		var stack = lib_sidepanel_stapel(topWindow);
		if (stack.length === 0) return;

		// Read the panel that was just opened; a panel without an iframe (plain
		// htmlContent) carries no record and must not rewrite the URL.
		var top = stack[stack.length - 1];
		var opened = lib_sidepanel_recordAdres(top && top.panel, topWindow);
		if (!opened) return;
		var form = opened.searchParams.get('form');
		var id = opened.searchParams.get('id') || opened.searchParams.get('ID') || null;
		var isNew = !id;
		var parentId = opened.searchParams.get('parentID') || null;

		var state = topWindow.CMA.url.parse() || {};

		// Het niveau volgt de OUDERKETEN, niet de hoogte van de panelenstapel.
		// Die twee lopen uiteen zodra het bovenliggende record niet zelf in een
		// paneel staat: open je vanuit /form/deelnemers/837 een deelname, dan is
		// dat het eerste paneel terwijl het record er al één niveau onder hangt.
		// Op de stapelhoogte afgaan schreef dan /form/deelnemers_neemt_deel_aan/1108
		// — de ouder kwijt, en een verversing laadde het verkeerde scherm. Het
		// sluiten kijkt al naar parentID; het openen doet dat nu ook.
		var niveau;
		if (!parentId) {
			niveau = stack.length;
		} else if (String(state.recordId || '') === String(parentId)) {
			niveau = 2;
		} else if (String(state.subformId || '') === String(parentId)) {
			niveau = 3;
		} else {
			// De ouder staat niet in de URL: dieper dan drie niveaus, of een
			// scherm dat buiten deze keten is geopend. Er is dan geen plek om dit
			// adres te schrijven, en een adres dat de verkeerde ouder noemt is
			// erger dan geen bijgewerkt adres — verversen geeft dan een ander
			// scherm terug dan waar je naar kijkt.
			return;
		}
		// buildUrl (url-manager.js) kent drie niveaus; dieper laten we de URL
		// liever ongemoeid dan er een vorm in te zetten die niet terug te lezen is.
		if (niveau > 3) return;

		if (niveau === 1) {
			topWindow.CMA.url.update({
				form: form,
				recordId: id,
				isNew: isNew,
				subform: null, subformId: null, isSubformNew: false,
				subsubform: null, subsubformId: null, isSubsubformNew: false
			}, false);
		} else if (niveau === 2) {
			// Keep the parent visible: its form comes from the URL we are already
			// on, its id from parentID when the subform passed one.
			topWindow.CMA.url.update({
				form: state.form,
				recordId: parentId || state.recordId,
				isNew: false,
				subform: form,
				subformId: id,
				isSubformNew: isNew,
				subsubform: null, subsubformId: null, isSubsubformNew: false
			}, false);
		} else {
			topWindow.CMA.url.update({
				form: state.form,
				recordId: state.recordId,
				isNew: false,
				subform: state.subform,
				subformId: parentId || state.subformId,
				isSubformNew: false,
				subsubform: form,
				subsubformId: id,
				isSubsubformNew: isNew
			}, false);
		}
	} catch (e) {
		// Never let a URL nicety break opening the panel itself.
		if (typeof console !== 'undefined' && console.warn) {
			console.warn('[lib_sidepanel_syncUrl]', e && e.message);
		}
	}
}

/**
 * Toont het iframe van een zijpaneel (opacity 0 -> 1) zodra de pagina erin klaar is.
 *
 * Klaar = het document is geparsed en heeft inhoud; niet pas bij 'load', want dat wacht op
 * elke subresource (ckeditor.js ~500KB + skin + plugins), terwijl het formulier allang te tonen
 * is. Een CMA-recordformulier haalt daarna nog zijn record op (body.data-loading tot de velden
 * gevuld zijn): daarop wacht het paneel ook, zodat het record in één keer verschijnt in plaats
 * van eerst lege velden. Hoogstens lib_sidepanel_wachtOpGegevens ms, dan toch tonen. De spinner
 * (loadingEl) komt pas na een seconde, alleen als het echt lang duurt. 'load' blijft het vangnet
 * (en dekt een url van een ander domein, waar contentDocument null is).
 *
 * @param {HTMLIFrameElement} iframe
 * @param {HTMLElement|null} loadingEl
 */
function lib_sidepanel_toonAlsKlaar(iframe, loadingEl) {
	if (!iframe) return;
	var revealed = false;
	var loadingTimer = null;
	var pollStart = Date.now();

	var reveal = function() {
		if (revealed) return;
		revealed = true;
		if (loadingTimer) clearTimeout(loadingTimer);
		if (loadingEl) loadingEl.style.display = 'none';
		iframe.style.opacity = '1';
	};
	var klaar = function(doc) {
		return doc.readyState !== 'loading' && !!doc.body && doc.body.childElementCount > 0
			&& (!doc.body.classList.contains('data-loading')
				|| Date.now() - pollStart > lib_sidepanel_wachtOpGegevens);
	};

	if (loadingEl) {
		loadingTimer = setTimeout(function() {
			if (!revealed) loadingEl.style.display = 'flex';
		}, 1000);
	}

	var readyPoll = setInterval(function() {
		if (revealed || !iframe.isConnected) { clearInterval(readyPoll); return; }
		try {
			var doc = iframe.contentDocument;
			if (doc && klaar(doc)) {
				clearInterval(readyPoll);
				reveal();
			}
		} catch (e) { clearInterval(readyPoll); /* ander domein: wacht op load */ }
	}, 30);
	iframe.onload = function() {
		try {
			var doc = iframe.contentDocument;
			if (doc && !klaar(doc)) return; // de poll toont hem
		} catch (e) { /* ander domein */ }
		reveal();
	};
}

/** Hoe lang (ms) een zijpaneel met een CMA-formulier hoogstens wacht op de gegevens (body.data-loading) voor het verschijnt. */
var lib_sidepanel_wachtOpGegevens = 3000;

function lib_OpenSidePanel(url, name, width, title, htmlContent) {
	// libLog.log('[lib_OpenSidePanel] Called with url:', url, 'name:', name, 'title:', title);
	var mObj = null;
	try {
		// Fix relative URLs when using clean URLs
		// form.php?... should resolve to /cma/form.php?... not /cma/form/xxx/form.php?...
		if (url && !url.startsWith('/') && !url.startsWith('http')) {
			// Relative URL - prepend /cma/ to ensure correct resolution
			url = '/cma/' + url;
			// libLog.log('[lib_OpenSidePanel] Converted relative URL to:', url);
		}
		var top_elt = lib_alertbox_getbody_doc_element();
		// libLog.log('[lib_OpenSidePanel] top_elt:', top_elt, 'body:', top_elt ? top_elt.body : 'N/A');
		if (top_elt.body) {
			// Use top window's counter to avoid ID conflicts when opening from iframe
			var topWindow = top_elt.defaultView || top_elt.parentWindow || window;

			// Guard: don't stack a sidepanel identical to the one already on top
			// (same resolved URL). A deep link or a double controller-init can
			// otherwise open the exact same form+record twice, one directly behind
			// the other. Opening a DIFFERENT url, or re-opening after closing, is
			// unaffected.
			// Zelfde vraag als bij een venster, en nu over de hele stapel in plaats
			// van alleen het bovenste paneel.
			if (lib_IsOpenUrl(url)) {
				if (window.cmaLog && typeof window.cmaLog.log === 'function') {
					window.cmaLog.log('[lib_OpenSidePanel] stond al open, niets gedaan', url);
				}
				return null;
			}

			if (typeof topWindow.lib_sidepanel_counter === 'undefined') {
				topWindow.lib_sidepanel_counter = 0;
			}
			topWindow.lib_sidepanel_counter++;
			var panelId = '__lib_sidepanel' + topWindow.lib_sidepanel_counter.toString();

			// Use top window's z-index manager directly (NOT lib_zindex_manager.push()).
			// See lib_zindex_manager doc block for why this bypasses getTopManager().
			var zIndexManager = (topWindow.lib_zindex_manager || lib_zindex_manager);
			var zIndex = zIndexManager.push(panelId, 'sidepanel');
			// libLog.log('[lib_OpenSidePanel] Created panel:', panelId, 'zIndex:', zIndex, 'stack depth:', zIndexManager.count());

			// Create backdrop - subtle darkening on the left side
			var backdrop = top_elt.getElementsByTagName("body")[0].appendChild(top_elt.createElement("div"));
			backdrop.id = panelId + '_backdrop';
			backdrop.className = 'lib_sidepanel_backdrop';
			backdrop.style.cssText = 'position:fixed;inset:0;background:transparent;z-index:' + (zIndex - 1) + ';opacity:0;transition:opacity 0.15s ease;';
			backdrop.onclick = function() { lib_CloseSidePanel(); };

			// Create panel container - stacked width for cascade effect
			// Each consecutive panel is narrower so underlying panels show on the left
			// Count existing sidepanels in DOM (more reliable than stack counter across iframes)
			var existingPanels = top_elt.querySelectorAll('.lib_sidepanel_container');
			var stackDepth = existingPanels ? existingPanels.length : 0;

			// Width reduction: first panel 85vw, then 80vw, 75vw, etc.
			// Larger reduction (5vw = ~50-100px) makes underlying panels clearly visible
			var baseWidth = 85;
			var widthReduction = stackDepth * 5;
			var panelWidth = Math.max(baseWidth - widthReduction, 50); // Minimum 50vw
			// De width-parameter werd niet gebruikt: elk paneel kreeg 85vw, ook als de
			// aanroeper een breedte meegaf. Aanroepers geven PIXELS door (800, 600, 400),
			// dus zo wordt hij ook gelezen. Zonder waarde blijft 85vw de standaard, en
			// het cascade-effect bij gestapelde panelen geldt alleen voor die standaard —
			// een expliciet gevraagde breedte hoort niet stiekem te krimpen.
			var gevraagdeBreedte = parseFloat(width);
			var heeftBreedte = isFinite(gevraagdeBreedte) && gevraagdeBreedte > 0;
			var breedteCss = heeftBreedte
				? 'min(' + Math.round(gevraagdeBreedte) + 'px, calc(100vw - var(--sidebar-width, 260px)))'
				: 'min(' + panelWidth + 'vw, calc(100vw - var(--sidebar-width, 260px)))';

			// Staggered animation delay based on stack depth
			var animDelay = stackDepth * 50; // 50ms per panel

			// libLog.log('[lib_OpenSidePanel] Stack depth:', stackDepth, 'Panel width:', panelWidth + 'vw');

			// Detect dark mode to prevent white flash
			// Check both the CMA dark-mode class AND the browser media query
			var htmlElement = top_elt.documentElement || document.documentElement;
			var isDarkMode = (htmlElement && htmlElement.classList.contains('dark-mode')) ||
				(window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
			var panelBg = isDarkMode ? '#1e1e1e' : '#fff';
			var loadingBg = isDarkMode ? '#2d2d2d' : '#f5f5f5';
			var loadingColor = isDarkMode ? '#aaa' : '#666';
			var spinnerBorder = isDarkMode ? '#444' : '#ddd';

			mObj = top_elt.getElementsByTagName("body")[0].appendChild(top_elt.createElement("div"));
			mObj.id = panelId;
			mObj.className = 'lib_sidepanel_container';
			// Stacking top offset: first panel at header height, each subsequent adds toolbar height
			// --header-height comes from the CMA layout and does not exist on a site
			// page. Without the fallback the whole top declaration is invalid there,
			// top falls back to auto and the panel hangs at the bottom of the page.
			var topOffset = stackDepth === 0
				? 'var(--header-height, 0px)'
				: 'calc(var(--header-height, 0px) + ' + stackDepth + ' * var(--toolbar-height))';
			// All sidepanels are right-aligned (no cascade offset)
			// Width is clamped to available space: min(panelWidth vw, 100vw - sidebar-width) to prevent overlap with sidebar
			mObj.style.cssText = 'position:fixed;top:' + topOffset + ';right:0;bottom:0;width:' + breedteCss + ';max-width:1400px;z-index:' + zIndex + ';background:' + panelBg + ';box-shadow:-8px 0 30px rgba(0,0,0,0.3),-2px 0 8px rgba(0,0,0,0.15);transform:translateX(100%);transition:transform 0.15s ease ' + animDelay + 'ms;display:flex;flex-direction:column;border-top-left-radius:8px;';

			// Panel header - matches cma-header height (50px)
			// Keep original title casing (Dutch conventions)
			// Note: Don't add 'wijzigen'/'toevoegen' here - the form controller's
			// updateSidepanelTitle() handles this correctly with proper singular form name
			var displayTitle = (title || '').trim();
			var header = '<div class="lib_sidepanel_header">' +
				'<div class="lib_sidepanel_title">' + displayTitle + '</div>' +
				'<button class="lib_sidepanel_maximize" onclick="lib_ToggleSidePanelMaximize(this)" title="Maximaliseren venstergrootte">' +
				'<span class="lnr lnr-frame-expand"></span></button>' +
				'<button class="lib_sidepanel_close" onclick="lib_CloseSidePanel()" title="Sluiten">' +
				'<span><span></span><span></span></span></button>' +
				'</div>';

			// Panel content - iframe hidden until loaded to prevent flash of empty content
			var content;
			var iframeId = panelId + '_iframe';
			if (htmlContent) {
				content = '<div class="lib_sidepanel_content">' + htmlContent + '</div>';
			} else {
				// Add loading spinner that shows while iframe loads (hidden initially, shown after a 1s delay, see lib_sidepanel_toonAlsKlaar)
				content = '<div class="lib_sidepanel_loading" id="' + panelId + '_loading" style="position:absolute;inset:0;display:none;align-items:center;justify-content:center;background:' + loadingBg + ';">' +
					'<div style="text-align:center;color:' + loadingColor + ';"><div class="spinner" style="width:40px;height:40px;border:3px solid ' + spinnerBorder + ';border-top-color:#204496;border-radius:50%;animation:cma-spin 1s linear infinite;margin:0 auto 10px;"></div>Laden...</div></div>' +
					'<iframe id="' + iframeId + '" class="lib_sidepanel_content" src="' + url + '" style="opacity:0;transition:opacity 0.2s ease;"></iframe>';
			}

			// Register the panel BEFORE its iframe exists. The iframe starts
			// loading the moment it lands in innerHTML, and a same-origin page
			// runs its init at once; that init asks lib_IsInSidePanel(), which
			// looks for its own window in this stack. Pushed afterwards, the
			// child found nothing, took itself for a plain deep link, and opened
			// the record in a panel of its own — again and again.
			if (typeof topWindow.lib_sidepanel_stack === 'undefined') {
				topWindow.lib_sidepanel_stack = [];
			}
			var previousTitle = topWindow.document.title;
			topWindow.lib_sidepanel_stack.push({
				id: panelId,
				panel: mObj,
				backdrop: backdrop,
				previousTitle: previousTitle,
				url: url
			});

			mObj.innerHTML = header + content;

			// Show the iframe once the page in it is ready (see lib_sidepanel_toonAlsKlaar).
			if (!htmlContent) {
				lib_sidepanel_toonAlsKlaar(mObj.querySelector('#' + iframeId), mObj.querySelector('#' + panelId + '_loading'));
			}

			// Reflect the opened panel in the address bar. lib_CloseSidePanel
			// already unwinds the URL when a panel closes; without the mirror
			// image here the URL never showed an OPEN record, so an open record
			// could not be bookmarked or shared and Back did not step out of it.
			// form-controller's own updateUrl() deliberately skips while inside a
			// sidepanel precisely because this is meant to own it.
			//
			// Deeper levels keep the parent segments: /form/<form>/<id>/<subform>/<subId>
			// — the parent form and record stay readable in the URL.
			lib_sidepanel_syncUrl(topWindow);

			// Sync browser title with sidepanel title
			topWindow.document.title = displayTitle + ' - CMA';

			// Verplaatsbaar en van formaat te wijzigen maken, en de vorige stand van
			// DIT formulier terugzetten. Gebeurt vóór de inschuif-animatie zodat een
			// hersteld paneel meteen op zijn plek staat.
			lib_sidepanel_maakVerstelbaar(mObj, lib_sidepanel_sleutel(url, name), top_elt);

			// Animate in after DOM update
			// libLog.log('[lib_OpenSidePanel] Panel created, starting animation. mObj:', mObj.id, 'current zIndex:', mObj.style.zIndex, 'current transform:', mObj.style.transform);
			setTimeout(function() {
				backdrop.style.opacity = '1';
				mObj.style.transform = mObj.classList.contains('lib_sidepanel_zwevend') ? 'none' : 'translateX(0)';
				// libLog.log('[lib_OpenSidePanel] Animation triggered. mObj transform:', mObj.style.transform);
			}, 10);

			return mObj;
		}
	} catch (e) {
		console.error('lib_OpenSidePanel error:', e);
	}
	return null;
}

/**
 * De sleutel waaronder de stand van een sidepanel wordt onthouden.
 *
 * Per FORMULIER, want dat is wat de gebruiker herkent: het deelnemersformulier mag
 * breed openen en een klein keuzelijstje smal. Valt terug op de naam en anders op
 * het pad, zodat een paneel zonder form-parameter ook zijn eigen stand houdt.
 */
function lib_sidepanel_sleutel(url, name) {
	try {
		var pad = String(url || '');
		var m = pad.match(/[?&]form=([^&#]+)/i);
		if (m) { return 'form:' + decodeURIComponent(m[1]).toLowerCase(); }
		m = pad.match(/\/cma\/form\/([^/?#]+)/i);
		if (m) { return 'form:' + decodeURIComponent(m[1]).toLowerCase(); }
		if (name) { return 'naam:' + String(name).toLowerCase(); }
		return 'pad:' + pad.split('?')[0].toLowerCase();
	} catch (e) {
		return 'pad:onbekend';
	}
}

/**
 * De bewaarde paneelstanden één keer opruimen.
 *
 * WAAROM DIT ER IS. Een zijpaneel raakte los bij een gewone klik op de kop — er
 * hoefde niet gesleept te worden — en die stand werd meteen bewaard, per formulier.
 * Wie ooit per ongeluk de titelbalk van één formulier aanraakte, kreeg dat formulier
 * daarna élke keer als zwevend paneel terug, niet te onderscheiden van een popup,
 * terwijl alle andere formulieren netjes rechts vastgeplakt bleven.
 *
 * De sleepdrempel in sleep() voorkomt nieuwe gevallen, maar repareert de standen niet
 * die er al staan: die leven in de browser van de gebruiker en zijn daar met geen
 * enkele wijziging aan de code te bereiken. Ze zijn bovendien niet te vertrouwen —
 * niemand weet meer welke bewust zijn weggesleept en welke uit een misklik komen.
 *
 * Dus: één keer alles weg, en dat afvinken. Panelen komen daarna vastgeplakt terug;
 * wie er daarna bewust één losmaakt, houdt die stand gewoon. De vlag maakt het
 * eenmalig — anders zou het opruimen elke sessie de bewuste keuze van de gebruiker
 * ongedaan maken.
 */
function lib_sidepanel_opschonenEenmalig() {
	var VLAG = 'cma_sidepanel_opgeschoond';
	var RONDE = '2026-09-losgeklikte-panelen';
	try {
		if (window.localStorage.getItem(VLAG) === RONDE) { return 0; }

		var weg = [];
		for (var i = 0; i < window.localStorage.length; i++) {
			var sleutel = window.localStorage.key(i);
			if (sleutel && sleutel.indexOf('cma_sidepanel_') === 0 && sleutel !== VLAG) {
				weg.push(sleutel);
			}
		}
		weg.forEach(function (sleutel) { window.localStorage.removeItem(sleutel); });
		window.localStorage.setItem(VLAG, RONDE);
		return weg.length;
	} catch (e) {
		// Geen localStorage: dan is er ook niets te vergeten.
		return 0;
	}
}

/** Bewaarde stand lezen; nooit gooien, een kapotte waarde is simpelweg "geen stand". */
function lib_sidepanel_leesStand(sleutel) {
	try {
		var ruw = window.localStorage.getItem('cma_sidepanel_' + sleutel);
		if (!ruw) { return null; }
		var s = JSON.parse(ruw);
		return (s && typeof s === 'object') ? s : null;
	} catch (e) {
		return null;
	}
}

function lib_sidepanel_bewaarStand(sleutel, stand) {
	try {
		if (stand) {
			window.localStorage.setItem('cma_sidepanel_' + sleutel, JSON.stringify(stand));
		} else {
			window.localStorage.removeItem('cma_sidepanel_' + sleutel);
		}
	} catch (e) {}
}

/**
 * Maakt een sidepanel versleepbaar (aan de kop) en verstelbaar (linkerrand en
 * linker-onderhoek), en zet de vorige stand van dit formulier terug.
 *
 * Standaard blijft het paneel rechts vastgeplakt en wordt alleen de breedte
 * onthouden. Sleep je hem weg, dan wordt hij zwevend voor de duur van dit paneel;
 * bij opnieuw openen staat hij weer vastgeplakt (een zwevende stand wordt niet
 * bewaard, zodat een paneel nooit buiten beeld blijft hangen).
 */
function lib_sidepanel_maakVerstelbaar(panel, sleutel, top_elt) {
	if (!panel || !top_elt) { return; }
	var doc = top_elt;
	var win = doc.defaultView || window;

	var MIN_B = 320, MIN_H = 200, ZICHTBAAR = 120;


	// --- vorige stand terugzetten -------------------------------------------------
	lib_sidepanel_opschonenEenmalig();
	var stand = lib_sidepanel_leesStand(sleutel);
	if (stand && isFinite(stand.b) && stand.b >= MIN_B) {
		panel.style.width = Math.min(stand.b, win.innerWidth) + 'px';
		panel.style.maxWidth = 'none';
	}
	// Een oude bewaarde zwevende stand (van vóór deze versie) wordt genegeerd.

	// --- grepen -------------------------------------------------------------------
	var randGreep = doc.createElement('div');
	randGreep.className = 'lib_sidepanel_greep_rand';
	randGreep.title = 'Sleep om de breedte te wijzigen';
	panel.appendChild(randGreep);

	var hoekGreep = doc.createElement('div');
	hoekGreep.className = 'lib_sidepanel_greep_hoek';
	hoekGreep.title = 'Sleep om breedte en hoogte te wijzigen';
	panel.appendChild(hoekGreep);

	// Een iframe slikt muisbewegingen op: zonder deze laag stopt het slepen zodra de
	// muis over de inhoud komt.
	var laag = null;
	function laagAan() {
		if (laag) { return; }
		laag = doc.createElement('div');
		laag.className = 'lib_sidepanel_sleeplaag';
		laag.style.zIndex = String((parseInt(panel.style.zIndex, 10) || 1000) + 1);
		doc.body.appendChild(laag);
	}
	function laagUit() {
		if (laag && laag.parentNode) { laag.parentNode.removeChild(laag); }
		laag = null;
	}

	// Alleen de breedte wordt onthouden. Een zwevende stand niet: die was bedoeld
	// om met een dubbelklik op de kop terug te zetten, maar dat werkte niet
	// betrouwbaar (het paneel raakte buiten beeld). Een losgesleept paneel staat
	// bij de volgende keer openen dus gewoon weer rechts vastgeplakt.
	function huidigeStand() {
		var r = panel.getBoundingClientRect();
		return { b: Math.round(r.width) };
	}

	// Een klik is geen sleep. Pas voorbij deze afstand telt het als slepen.
	//
	// WAAROM DIT ER IS. Het losmaken gebeurde op mousedown, nog vóór enige beweging,
	// en de stand werd bij elke mouseup bewaard. Eén per ongeluk aangeraakte
	// paneelkop maakte het paneel dus zwevend, en omdat de stand per formulier in
	// localStorage staat, kwam dat formulier daarna élke keer als los venster terug
	// — terwijl alle andere formulieren netjes rechts vastgeplakt bleven. Dat leest
	// als "dit ene scherm negeert mijn voorkeur", en er is niets aan te zien: de
	// voorkeur staat gewoon op zijpaneel en er wordt ook echt een zijpaneel geopend.
	var SLEEPDREMPEL = 4;

	/**
	 * Slepen aan een greep of aan de kop.
	 *
	 * @param {MouseEvent} startEv   De mousedown.
	 * @param {Function}   opZet     Wordt aangeroepen bij elke beweging voorbij de drempel.
	 * @param {Function=}  opLosmaken Eenmalig, op het moment dat de drempel wordt gehaald.
	 */
	function sleep(startEv, opZet, opLosmaken) {
		if (startEv.button !== 0) { return; }
		startEv.preventDefault();
		var r = panel.getBoundingClientRect();
		var start = { x: startEv.clientX, y: startEv.clientY, b: r.width, h: r.height, l: r.left, t: r.top };
		var bewogen = false;

		function beweeg(ev) {
			var dx = ev.clientX - start.x;
			var dy = ev.clientY - start.y;
			if (!bewogen) {
				if (Math.abs(dx) < SLEEPDREMPEL && Math.abs(dy) < SLEEPDREMPEL) { return; }
				bewogen = true;
				panel.style.transition = 'none';
				laagAan();
				if (opLosmaken) { opLosmaken(start); }
			}
			opZet(dx, dy, start);
		}
		function los() {
			doc.removeEventListener('mousemove', beweeg, true);
			doc.removeEventListener('mouseup', los, true);
			if (!bewogen) { return; }   // een klik verandert niets, en bewaart dus ook niets
			laagUit();
			panel.style.transition = '';
			lib_sidepanel_bewaarStand(sleutel, huidigeStand());
		}
		doc.addEventListener('mousemove', beweeg, true);
		doc.addEventListener('mouseup', los, true);
	}

	// Breedte: het paneel plakt rechts, dus naar links slepen maakt hem breder.
	randGreep.addEventListener('mousedown', function (ev) {
		sleep(ev, function (dx, dy, start) {
			var zwevend = panel.classList.contains('lib_sidepanel_zwevend');
			var breedte = zwevend ? (start.b - dx) : (start.b - dx);
			breedte = Math.max(MIN_B, Math.min(breedte, win.innerWidth));
			panel.style.width = Math.round(breedte) + 'px';
			panel.style.maxWidth = 'none';
			if (zwevend) { panel.style.left = Math.round(start.l + (start.b - breedte)) + 'px'; }
		});
	});

	hoekGreep.addEventListener('mousedown', function (ev) {
		sleep(ev, function (dx, dy, start) {
			var zwevend = panel.classList.contains('lib_sidepanel_zwevend');
			var breedte = Math.max(MIN_B, Math.min(start.b - dx, win.innerWidth));
			panel.style.width = Math.round(breedte) + 'px';
			panel.style.maxWidth = 'none';
			if (zwevend) {
				panel.style.left = Math.round(start.l + (start.b - breedte)) + 'px';
				panel.style.height = Math.round(Math.max(MIN_H, Math.min(start.h + dy, win.innerHeight))) + 'px';
			}
		});
	});

	// Slepen aan de kop verplaatst het paneel; de knoppen erin blijven knoppen.
	var kop = panel.querySelector('.lib_sidepanel_header');
	if (kop) {
		kop.classList.add('lib_sidepanel_versleepbaar');
		kop.addEventListener('mousedown', function (ev) {
			if (ev.target.closest('button, a, input, select, textarea')) { return; }
			sleep(ev, function (dx, dy, start) {
				panel.style.left = Math.round(Math.max(-start.b + ZICHTBAAR, Math.min(start.l + dx, win.innerWidth - ZICHTBAAR))) + 'px';
				panel.style.top = Math.round(Math.max(0, Math.min(start.t + dy, win.innerHeight - ZICHTBAAR))) + 'px';
			}, function (start) {
				if (panel.classList.contains('lib_sidepanel_zwevend')) { return; }
				// Van vastgeplakt naar zwevend: bevries de plek van vóór de sleep in
				// pixels, anders springt hij bij de eerste beweging naar links.
				panel.classList.add('lib_sidepanel_zwevend');
				panel.style.left = Math.round(start.l) + 'px';
				panel.style.top = Math.round(start.t) + 'px';
				panel.style.width = Math.round(start.b) + 'px';
				panel.style.height = Math.round(start.h) + 'px';
				panel.style.right = 'auto';
				panel.style.bottom = 'auto';
				panel.style.maxWidth = 'none';
				panel.style.transform = 'none';
			});
		});
		// Er was hier een dubbelklik op de kop om een zwevend paneel weer vast te
		// zetten. Die liet het paneel in de praktijk verdwijnen (ook na een reparatie
		// in v1.50.3), dus hij is weg: een zwevende stand wordt niet meer onthouden
		// (zie huidigeStand), zodat het paneel bij de volgende keer openen weer
		// vastgeplakt staat. Sluiten en opnieuw openen is de weg terug.
		// De tooltip hoort bij de TITEL, niet bij de hele kop. De knoppen in de kop zijn
		// afstammelingen en erven een title van hun ouder zodra hun eigen title wegvalt —
		// wat gebeurt als een tooltip-script die verplaatst om de native tooltip te
		// vervangen. Boven de sluitknop stonden er dan twee tegelijk: "Sluiten" uit het
		// script en "Sleep om het paneel te verplaatsen" van de browser. Slepen blijft op
		// de hele kop werken; alleen de uitleg hangt nu aan de titel.
		var kopTitel = kop.querySelector('.lib_sidepanel_title') || kop;
		kopTitel.title = 'Sleep om het paneel te verplaatsen';
	}
}

/**
 * Toggle maximize/restore on the sidepanel containing the clicked button
 * @param {HTMLElement} btn The maximize button element
 */
function lib_ToggleSidePanelMaximize(btn) {
	var panel = btn.closest('.lib_sidepanel_container');
	if (!panel) return;
	var icon = btn.querySelector('.lnr');
	if (!icon) return;

	// Sizing is driven entirely by the `.lib_sidepanel_container.maximized` rule in
	// library.css (with !important, overriding the inline width/top/max-width set at
	// creation). Restoring just removes the class → the inline values reapply.
	var maximized = panel.classList.toggle('maximized');
	icon.classList.toggle('lnr-frame-expand', !maximized);
	icon.classList.toggle('lnr-frame-contract', maximized);
	btn.title = maximized ? 'Herstellen venstergrootte' : 'Maximaliseren venstergrootte';
}

/**
 * Close the topmost sidepanel
 * @param {boolean} skipConfirm Skip unsaved changes confirmation
 */
async function lib_CloseSidePanel(skipConfirm) {
	// Get top-level document (works across iframes)
	var top_elt = lib_alertbox_getbody_doc_element();
	var topWindow = top_elt.defaultView || top_elt.parentWindow || window;

	// Find all sidepanels in DOM and get the topmost one (highest z-index)
	var panels = top_elt.querySelectorAll('.lib_sidepanel_container');
	if (!panels || panels.length === 0) return;

	// Get the last panel (most recently added = topmost)
	var panel = panels[panels.length - 1];
	var panelId = panel.id;
	var backdrop = top_elt.getElementById(panelId + '_backdrop');

	// Niet-opgeslagen wijzigingen: vraag het de formulieren in het paneel zelf (cmaCheckUnsavedChanges, form-controller.js). Die
	// vergelijken elk veld met zijn oorspronkelijke waarde, vragen of het scherm verlaten mag en tonen welke velden het zijn.
	if (!skipConfirm) {
		var iframe = panel.querySelector('iframe');
		var vraagFormulier = null;
		try {
			vraagFormulier = iframe && iframe.contentWindow ? iframe.contentWindow.cmaCheckUnsavedChanges : null;
		} catch (e) {
			// Een pagina van een ander domein: daarin is geen formulier van ons om te vragen.
			vraagFormulier = null;
		}
		if (typeof vraagFormulier === 'function' && !(await vraagFormulier({ confirmText: 'Scherm verlaten' }))) {
			return;
		}
	}

	// Remember whether the form in this panel wrote anything (save/delete/subform
	// edit). The opener's close-watcher (CMA.utils.openFormPopup) reads this to
	// decide whether its list needs a reload; a record that was only viewed must
	// not trigger one. null = unknown (no CMA form in the panel) -> caller refreshes.
	topWindow.lib_sidepanel_lastClose = { id: panelId, dataChanged: lib_PanelDataChanged(panel) };

	// Use top window's z-index manager directly (NOT lib_zindex_manager.pop()).
	// See lib_zindex_manager doc block for why this bypasses getTopManager().
	var zIndexManager = (topWindow.lib_zindex_manager || lib_zindex_manager);
	if (zIndexManager) {
		zIndexManager.pop(panelId);
	}

	// Animate out
	panel.style.transform = 'translateX(100%)';
	if (backdrop) {
		backdrop.style.opacity = '0';
	}

	// Remove after animation
	setTimeout(function() {
		if (panel.parentNode) panel.parentNode.removeChild(panel);
		if (backdrop && backdrop.parentNode) backdrop.parentNode.removeChild(backdrop);
	}, 150);

	// Also remove from stack if it exists there (for title restoration)
	var stack = topWindow.lib_sidepanel_stack || [];
	for (var i = stack.length - 1; i >= 0; i--) {
		if (stack[i].id === panelId) {
			var stackEntry = stack[i];
			if (stackEntry.previousTitle) {
				topWindow.document.title = stackEntry.previousTitle;
			}
			stack.splice(i, 1);
			break;
		}
	}

	// Het adres volgt de panelen die nog open zijn; een paneel zonder record liet het adres bij het openen staan en doet dat nu ook
	lib_sidepanel_syncUrlNaSluiten(topWindow, panel);

	// Dispatch event to notify that sidepanel closed (for resetting active rows)
	try {
		document.dispatchEvent(new CustomEvent('sidepanel-closed', { detail: { panelId: panelId } }));
	} catch (e) {
		// CustomEvent not supported
	}
}

/**
 * Het adres na het sluiten van een zijpaneel (gesloten: het paneel dat dichtgaat, de stapel is al zonder hem): terug naar de lijst of het
 * record van het paneel eronder. Een paneel zonder record (lib_sidepanel_recordAdres) schreef bij het openen geen adres en laat het staan:
 * anders zette het sluiten van een tool-pagina in een paneel het adres op de lijst van geen formulier, en gaf verversen het dashboard.
 */
function lib_sidepanel_syncUrlNaSluiten(topWindow, gesloten) {
	// Uses clean URL format: /cma/form/formname/recordId/subform/subformId
	if (!lib_sidepanel_recordAdres(gesloten, topWindow)) return;
	try {
		var currentStack = topWindow.lib_sidepanel_stack || [];

		if (topWindow.CMA && topWindow.CMA.url) {
			// Use clean URL format - supports up to 3 levels of nesting
			var urlState = topWindow.CMA.url.parse();
			var currentDepth = topWindow.CMA.url.getDepth();

			if (currentStack.length === 0) {
				// All sidepanels closed - back to list view
				topWindow.CMA.url.update({
					form: urlState.form,
					recordId: null,
					isNew: false,
					subform: null,
					subformId: null,
					isSubformNew: false,
					subsubform: null,
					subsubformId: null,
					isSubsubformNew: false
				}, true);
				// libLog.log('[lib_CloseSidePanel] All sidepanels closed, URL reset to list view');
			} else if (currentStack.length === 1) {
				// One sidepanel left - clear subform/subsubform state
				var remaining = currentStack[0];
				var iframe = remaining.panel ? remaining.panel.querySelector('iframe') : null;
				if (iframe && iframe.src) {
					var iframeUrl = new URL(iframe.src, topWindow.location.origin);
					var form = iframeUrl.searchParams.get('form') || urlState.form;
					var id = iframeUrl.searchParams.get('id') || iframeUrl.searchParams.get('ID') || null;
					var parentId = iframeUrl.searchParams.get('parentID') || '';

					if (parentId) {
						// This is a subform, parent is the main form
						topWindow.CMA.url.update({
							form: urlState.form,
							recordId: parentId,
							subform: form,
							subformId: id,
							isSubformNew: !id,
							subsubform: null,
							subsubformId: null,
							isSubsubformNew: false
						}, true);
					} else {
						// This is the main record
						topWindow.CMA.url.update({
							form: form,
							recordId: id,
							isNew: !id,
							subform: null,
							subformId: null,
							isSubformNew: false,
							subsubform: null,
							subsubformId: null,
							isSubsubformNew: false
						}, true);
					}
				}
				// libLog.log('[lib_CloseSidePanel] One sidepanel remaining, URL updated');
			} else if (currentStack.length === 2) {
				// Two sidepanels left - clear only subsubform state
				if (currentDepth === 3) {
					topWindow.CMA.url.update({
						form: urlState.form,
						recordId: urlState.recordId,
						isNew: urlState.isNew,
						subform: urlState.subform,
						subformId: urlState.subformId,
						isSubformNew: urlState.isSubformNew,
						subsubform: null,
						subsubformId: null,
						isSubsubformNew: false
					}, true);
					// libLog.log('[lib_CloseSidePanel] Two sidepanels remaining, subsubform cleared from URL');
				}
			}
			// For deeper stacks (4+), don't update URL - not supported
		}
	} catch (e) {
		libLog.warn('[lib_CloseSidePanel] Could not update URL:', e.message);
	}
}

/**
 * Did the CMA form inside a panel/popup container write anything to the server?
 * @param {Element} container - element that holds the iframe
 * @returns {boolean|null} true/false from the form's _dataChanged flag, null if unknown
 */
function lib_PanelDataChanged(container) {
	try {
		var iframe = container && container.querySelector ? container.querySelector('iframe') : null;
		var win = iframe && iframe.contentWindow;
		if (!win) return null;
		var ctrl = (win.cmaForm) ||
			(win.document && win.document.querySelector('.form-layout') && win.document.querySelector('.form-layout')._cmaController) ||
			win.formController || null;
		if (ctrl && typeof ctrl._dataChanged === 'boolean') return ctrl._dataChanged;
	} catch (e) {
		// cross-origin or already unloaded
	}
	return null;
}

/**
 * Get the current sidepanel's iframe element
 * @returns {HTMLIFrameElement|null}
 */
function lib_GetSidePanelIframe() {
	var top_elt = lib_alertbox_getbody_doc_element();
	var panels = top_elt.querySelectorAll('.lib_sidepanel_container');
	if (!panels || panels.length === 0) return null;
	var panel = panels[panels.length - 1];
	return panel.querySelector('iframe');
}

/**
 * Check if we're inside a sidepanel
 * @returns {boolean}
 */
function lib_IsInSidePanel() {
	try {
		// The DOM answers this, not the stack: a panel's iframe sits inside its
		// panel element, whatever window opened it. The stack lives on the window
		// that opened the panel (the shell's content frame, not top, in the CMA),
		// so asking parent or top for it found nothing from inside the panel and
		// the page took itself for a plain deep link — which opened the record in
		// a panel of its own, again and again. Walk up through every frame
		// boundary: a panel inside a panel is still in a panel.
		var w = window;
		while (w !== w.top) {
			var el = w.frameElement;
			if (!el) return false;
			if (el.closest && el.closest('.lib_sidepanel_container')) {
				return true;
			}
			w = w.parent;
		}
	} catch (e) {
		// Cross-origin
	}
	return false;
}

/**
 * Open panel or popup based on user preference
 * @param {string} url URL to load
 * @param {string} name Window/panel name
 * @param {number} width Width
 * @param {number} height Height (only used for popup)
 * @param {string} title Title
 * @param {string} htmlContent Optional HTML content
 */
function lib_OpenPanel(url, name, width, height, title, htmlContent) {
	var pref = lib_getPopupStylePreference();
	// Sidepanels need a title for the caption bar - fall back to popup if no title
	if (pref === 'sidepanel' && title) {
		return lib_OpenSidePanel(url, name, width, title, htmlContent);
	} else {
		return lib_OpenWindowCentered(url, name, width, height, title, htmlContent);
	}
}

/**
 * Close panel or popup based on what's open
 * @param {boolean} skipConfirm Skip unsaved changes confirmation
 */
async function lib_ClosePanel(skipConfirm) {
	// Try sidepanel first (check top window's stack)
	var top_elt = lib_alertbox_getbody_doc_element();
	var topWindow = top_elt.defaultView || top_elt.parentWindow || window;
	var stack = lib_sidepanel_stapel(topWindow);
	if (stack && stack.length > 0) {
		return lib_CloseSidePanel(skipConfirm);
	}
	// Fall back to popup
	return lib_OpenWindowCenteredClose(skipConfirm);
}

//   -			-			-			-			-			DIALOG FUNCTIONS
// NOTE: libConfirm() and libAlert() are now provided by lib-dialog.js web component

if (jQueryLoaded) {
	$(document).ready( function() {

		// Close popups/sidepanels on Escape key
		$(document).keydown( function( evt ) {
			if ( evt.which == 27 ) {
				// Skip if a lib-dialog is open (it handles its own Escape key)
				var openDialog = document.querySelector('lib-dialog[open]');
				if (openDialog) {
					return;
				}

				// Try to close sidepanel first (check top window's stack)
				var top_elt = lib_alertbox_getbody_doc_element();
				var topWindow = top_elt.defaultView || top_elt.parentWindow || window;
				var stack = topWindow.lib_sidepanel_stack;
				if (stack && stack.length > 0) {
					lib_CloseSidePanel();
					return;
				}
				// Then try popup
				if (top_elt.lib_OpenWindowCenteredClose) {
					top_elt.lib_OpenWindowCenteredClose();
				} else {
					if (window.parent.lib_OpenWindowCenteredClose) {
						window.parent.lib_OpenWindowCenteredClose();
					} else {
						lib_OpenWindowCenteredClose()
					}
				}
			}
		});

$("#notification_top, #notification_fixed").click( function () {
			$(this).hide( 200 )
		});

		// Use event delegation for switches (works with dynamically loaded content)
		$(document).on("click", ".switch", function (e) {
			if (! $(this).hasClass("disabled")) {
				$(this).toggleClass("checked");
				$(this).find("input[type='checkbox']").prop("checked", $(this).hasClass("checked"));
			}
		});
	});
}

/* Click feedback on .btn variants — purely a confirmation that the click
 * landed. The :active CSS rules already darken the button while the
 * mouse is held down, but a brisk click never paints those styles
 * long enough to be perceived. Adding .btn--clicked for ~220ms runs a
 * small scale-bounce keyframe that the user sees regardless of click
 * speed. Vanilla JS / document-level delegation so it covers every
 * existing button without per-component wiring. */
(function () {
    if (typeof document === 'undefined') { return; }
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.btn, .btn-primary, .btn-secondary, .btn-cancel, .btn-success, .btn-nav');
        if (!btn || btn.disabled) { return; }
        // Restart the animation if the user double-clicks: removing the
        // class and re-adding it on the next frame forces a replay.
        btn.classList.remove('btn--clicked');
        // void reading offsetWidth forces a style flush so the
        // re-added class actually re-fires the animation.
        void btn.offsetWidth;
        btn.classList.add('btn--clicked');
        setTimeout(function () { btn.classList.remove('btn--clicked'); }, 240);
    }, true);
})();

/**
 * Lazy-load library/table_functions.min.js (TableExport + SheetJS + FileSaver,
 * ~470KB) and run the callback once window.TableExport is available.
 *
 * The client-side export menus (lib-table `_doExport`, form-controller
 * `_exportTable`) call this before touching TableExport. The library is kept
 * out of the JS bundle on purpose - only the export menu needs it, and it is
 * larger than the rest of the bundle combined. Always the minified build: it is
 * vendor code, so there is nothing to debug in the unminified copy.
 *
 * Concurrent calls share one <script> tag; their callbacks are queued and fire
 * together on load. On a load failure the callbacks are dropped and the user is
 * told, so the caller cannot run into an undefined TableExport.
 *
 * @param {Function} callback Runs when TableExport is ready
 */
function lib_LoadTableFunctions(callback) {
    if (typeof window.TableExport !== 'undefined') {
        callback();
        return;
    }

    lib_LoadTableFunctions._queue = lib_LoadTableFunctions._queue || [];
    lib_LoadTableFunctions._queue.push(callback);
    if (lib_LoadTableFunctions._loading) { return; }
    lib_LoadTableFunctions._loading = true;

    // Path resolution mirrors LibTable._ensureDependencies: derive the library
    // folder from our own script tag when the page loads assets unbundled, otherwise
    // fall back to the site-root convention that the rest of the platform assumes.
    // The version is the platform's (lib_AssetUrl), not the ?v= of library.js.
    var tag = document.querySelector('script[src*="/library/library.js"], script[src*="/library/library.min.js"]');
    var src = lib_AssetUrl(tag ? tag.src.replace(/\/library\/library(\.min)?\.js.*$/, '/library/table_functions.min.js')
                  : '/library/table_functions.min.js');

    var script = document.createElement('script');
    script.src = src;
    script.onload = function () {
        var queue = lib_LoadTableFunctions._queue;
        lib_LoadTableFunctions._queue = [];
        lib_LoadTableFunctions._loading = false;
        queue.forEach(function (fn) { fn(); });
    };
    script.onerror = function () {
        lib_LoadTableFunctions._queue = [];
        lib_LoadTableFunctions._loading = false;
        console.error('lib_LoadTableFunctions: kon ' + script.src + ' niet laden');
        if (window.libToast) {
            libToast.error('De exportmodule kon niet geladen worden.');
        }
    };
    document.head.appendChild(script);
}