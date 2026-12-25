/**
 * Server tijdelijk niet beschikbaar (update): de CMA toont een wachtscherm dat vanzelf verdergaat.
 *
 * Tijdens een update antwoordt de server met 503 (_bootstrap.php: maintenance.flag), en aan het eind kan IIS even 502 of 504
 * geven. loadPage() toonde dan "Fout bij laden: De server is tijdelijk niet beschikbaar." en de gebruiker moest zelf verversen.
 * Nu zet loadPage (en loadPagePost) een wachtscherm in het content-gebied (cmaToonOnderhoud) dat elke tien seconden
 * /cma/blank.php opvraagt en de gevraagde pagina laadt zodra de server weer gewoon antwoordt.
 *
 * De test draait het echte blok uit main.js (tussen "begin cmaOnderhoud" en "einde cmaOnderhoud") in jsdom, met een nep-fetch
 * en nep-timers.
 *
 * De tweede suite: de wachter in library/assets/js/error-handler.js, voor wat geen wachtscherm heeft (een ajax-aanroep, fetch of
 * upload in een verborgen iframe, op de front-end en in de CMA). Die herkent het antwoord van de onderhoudspoort (503 met
 * Retry-After), zet één melding neer, controleert /cma/blank.php?onderhoudsvlag=1 en meldt dat de website weer beschikbaar is. Ook
 * die draait echt in jsdom, met een nep-fetch, nep-XMLHttpRequest, nep-libToast en nep-timers.
 *
 * Run: node tests/js/run.js onderhoud-wachtscherm
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const MAIN = fs.readFileSync(path.join(__dirname, '..', '..', 'assets', 'js', 'main.js'), 'utf8');
const BEGIN = MAIN.indexOf('// Onderhoud: de server is tijdelijk niet beschikbaar (begin cmaOnderhoud)');
const EINDE = MAIN.indexOf('// (einde cmaOnderhoud)');
const BLOK = MAIN.slice(BEGIN, EINDE);

/** Document met content-gebied, het echte blok, een fetch die de opgegeven statussen teruggeeft en handmatige timers. */
function bouw(statussen) {
    const dom = new JSDOM('<div id="contentArea"><div class="cma-content-inner">oude pagina</div></div>', { runScripts: 'outside-only' });
    const w = dom.window;
    const timers = [];
    const gevraagd = [];
    w.setTimeout = (fn, ms) => { timers.push({ fn, ms }); return timers.length; };
    w.clearTimeout = (id) => { if (timers[id - 1]) { timers[id - 1].fn = null; } };
    w.fetch = (url) => {
        gevraagd.push(url);
        const s = statussen.shift();
        return s === 'netwerk' ? Promise.reject(new Error('netwerk')) : Promise.resolve({ status: s });
    };
    w.eval(BLOK + '\nwindow.__isTijdelijkWeg = cmaIsTijdelijkWeg; window.__interval = CMA_ONDERHOUD_INTERVAL;');
    const volgendeTimer = async () => {
        const t = timers.filter(x => x.fn).shift();
        if (!t) { throw new Error('geen timer gepland'); }
        const fn = t.fn; t.fn = null; fn();
        await new Promise(r => setImmediate(r)); await new Promise(r => setImmediate(r));
        return t.ms;
    };
    return { w, area: w.document.getElementById('contentArea'), gevraagd, timers, volgendeTimer };
}

suite('Wachtscherm bij een update (main.js, cmaToonOnderhoud)');

test('het blok staat in main.js, en loadPage en loadPagePost gebruiken het', () => {
    assert.waar(BEGIN > -1 && EINDE > BEGIN, 'blok begin/einde cmaOnderhoud in main.js');
    const load = MAIN.slice(MAIN.indexOf('window.loadPage = async function'), MAIN.indexOf('window.loadPagePost = function'));
    const post = MAIN.slice(MAIN.indexOf('window.loadPagePost = function'), MAIN.indexOf('function executeScripts('));
    for (const [naam, src] of [['loadPage', load], ['loadPagePost', post]]) {
        assert.waar(src.indexOf('cmaIsTijdelijkWeg(response.status)') > -1, naam + ' herkent 502/503/504');
        assert.waar(src.indexOf('window.cmaToonOnderhoud(contentArea, () => window.loadPage(page, false), error.bijwerken)') > -1,
            naam + ' toont het wachtscherm en laadt daarna de pagina (opnieuw openen, niet opnieuw posten)');
        assert.waar(src.indexOf('if (error.tijdelijkWeg)') < src.indexOf("reportServerError('" + naam + "'"), naam + ': een update is geen serverfout voor het foutenpaneel');
    }
});

test('502, 503 en 504 zijn tijdelijk weg; 500, 404 en 200 niet', () => {
    const { w } = bouw([]);
    assert.diepgelijk([502, 503, 504, 500, 404, 200].map(s => w.__isTijdelijkWeg(s)), [true, true, true, false, false, false]);
});

test('wachtscherm in plaats van de oude pagina, niet als pagina te cachen', () => {
    const { w, area } = bouw([]);
    w.cmaToonOnderhoud(area, () => {}, true);
    assert.waar(!!area.querySelector('[data-cma-onderhoud]'), 'wachtscherm staat er');
    assert.gelijk(area.querySelector('.cma-content-inner'), null, 'geen .cma-content-inner (cacheCurrentPage zou het wachtscherm anders bewaren)');
    assert.waar(area.textContent.indexOf('De website wordt bijgewerkt') > -1, 'kop bij een update');
    assert.waar(area.textContent.indexOf('vanzelf verder') > -1, 'zegt dat het vanzelf verdergaat');
    const tekst = area.querySelector('.cma-onderhoud__tekst');
    assert.gelijk(tekst.querySelectorAll('br').length, 1, '"Je hoeft niets te doen." op een eigen regel');
    assert.gelijk(tekst.lastChild.textContent, 'Je hoeft niets te doen.', 'de tweede regel');
    assert.waar(tekst.textContent.indexOf('<br>') === -1, 'geen <br> als tekst');
    w.cmaToonOnderhoud(area, () => {}, false);
    assert.waar(area.textContent.indexOf('even niet bereikbaar') > -1, 'kop als het geen update is (502/504)');
});

test('controleert elke tien seconden en laadt de pagina zodra de server terug is', async () => {
    const { w, area, gevraagd, volgendeTimer } = bouw([503, 'netwerk', 200]);
    let geladen = 0;
    w.cmaToonOnderhoud(area, () => { geladen++; }, true);
    assert.gelijk(await volgendeTimer(), w.__interval, 'eerste controle na het interval');
    assert.gelijk(w.__interval, 10000, 'interval tien seconden');
    assert.gelijk(geladen, 0, 'nog 503: niet laden');
    assert.waar(/het laatst om \d+:\d\d:\d\d/.test(area.textContent), 'toont wanneer het laatst gecontroleerd is');
    await volgendeTimer();
    assert.gelijk(geladen, 0, 'netwerkfout: blijven wachten');
    await volgendeTimer();
    assert.gelijk(geladen, 1, 'server terug: pagina geladen');
    assert.gelijk(gevraagd.length, 3);
    assert.waar(gevraagd.every(u => u.indexOf('/cma/blank.php?onderhoud=') === 0), 'vraagt /cma/blank.php op (cachebuster)');
});

test('"Nu opnieuw proberen" controleert meteen', async () => {
    const { w, area, gevraagd } = bouw([200]);
    let geladen = 0;
    w.cmaToonOnderhoud(area, () => { geladen++; }, true);
    area.querySelector('[data-cma-onderhoud-nu]').click();
    await new Promise(r => setImmediate(r)); await new Promise(r => setImmediate(r));
    assert.gelijk(gevraagd.length, 1, 'meteen gevraagd');
    assert.gelijk(geladen, 1, 'en geladen');
});

test('naar een andere pagina gegaan: het controleren stopt', async () => {
    const { w, area, gevraagd, volgendeTimer } = bouw([200]);
    let geladen = 0;
    w.cmaToonOnderhoud(area, () => { geladen++; }, true);
    area.innerHTML = '<div class="cma-content-inner">andere pagina</div>';
    await volgendeTimer();
    assert.gelijk(gevraagd.length, 0, 'niets meer opgevraagd');
    assert.gelijk(geladen, 0, 'de oude pagina wordt niet alsnog geladen');
});

// ── De wachter in error-handler.js ──────────────────────────────────────────────────────────────────────────────────────────────
const HANDLER = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'assets', 'js', 'error-handler.js'), 'utf8');
const BLANK = fs.readFileSync(path.join(__dirname, '..', '..', 'blank.php'), 'utf8');
const ONDERHOUDSPAGINA = fs.readFileSync(path.join(__dirname, '..', '..', 'maintenance_page.inc'), 'utf8');

/** Een antwoord: 503 met Retry-After ('poort'), of een status zonder. */
function antwoord(a) {
    const poort = a === 'poort';
    return { status: poort ? 503 : a, headers: { get: (k) => (poort && String(k).toLowerCase() === 'retry-after' ? '120' : null) } };
}

/** Een venster met de echte error-handler.js; pagina = de antwoorden op gewone verzoeken, controle = die op /cma/blank.php. */
function venster(w, pagina, controle, log) {
    w.setTimeout = (fn, ms) => { log.timers.push({ fn, ms }); return log.timers.length; };
    w.fetch = (url) => {
        const u = String(url);
        log.gevraagd.push(u);
        const a = u.indexOf('/cma/blank.php?onderhoudsvlag=1') === 0 ? controle.shift() : pagina.shift();
        return a === 'netwerk' ? Promise.reject(new Error('netwerk')) : Promise.resolve(antwoord(a));
    };
    const NepXhr = class extends w.EventTarget {
        open(m, u) { this.u = u; }
        send() {
            const a = antwoord(pagina.shift());
            this.status = a.status;
            this.getResponseHeader = (k) => a.headers.get(k);
            Promise.resolve().then(() => this.dispatchEvent(new w.Event('loadend')));
        }
    };
    w.XMLHttpRequest = NepXhr;
    w.libToast = {
        warning: (t, o) => log.toasts.push(['warning', t, o]),
        success: (t, o) => log.toasts.push(['success', t, o])
    };
    w.CMA_DEBUG = false;
    w.eval(HANDLER);
}

function wachter(pagina = [], controle = []) {
    const dom = new JSDOM('<!doctype html><html><head></head><body></body></html>', { runScripts: 'dangerously', url: 'http://localhost/index.php' });
    const w = dom.window;
    const log = { timers: [], gevraagd: [], toasts: [] };
    venster(w, pagina, controle, log);
    const rust = async () => { for (let i = 0; i < 4; i++) { await new Promise(r => setImmediate(r)); } };
    const volgendeTimer = async () => {
        const t = log.timers.filter(x => x.fn).shift();
        if (!t) { throw new Error('geen timer gepland'); }
        const fn = t.fn; t.fn = null; fn();
        await rust();
        return t.ms;
    };
    return { w, log, rust, volgendeTimer };
}

suite('Wachter bij onderhoud (error-handler.js): een verzoek tijdens een update');

test('een fetch met 503 en Retry-After: één melding, en die blijft staan', async () => {
    const { w, log, rust } = wachter(['poort', 'poort']);
    const r = await w.fetch('/src/ajax/ajax.php?type=iets');
    assert.gelijk(r.status, 503, 'de aanroeper krijgt het antwoord gewoon');
    await w.fetch('/src/ajax/ajax.php?type=ander');
    await rust();
    assert.gelijk(log.toasts.length, 1, 'twee verzoeken: één melding');
    const [soort, tekst, opties] = log.toasts[0];
    assert.gelijk(soort, 'warning');
    assert.gelijk(tekst, 'De website wordt bijgewerkt. Wat je net deed, is niet verwerkt. Probeer het over een paar minuten opnieuw.');
    assert.diepgelijk(opties, { id: 'onderhoud', duration: 0 }, 'blijft staan; met een id, zodat het vervolg hem vervangt');
    assert.waar(w.CmaErrorHandler.onderhoud.isActief(), 'de wachter controleert');
});

test('controleert elke tien seconden, en meldt dat de website weer beschikbaar is', async () => {
    const { w, log, rust, volgendeTimer } = wachter(['poort'], ['poort', 'netwerk', 502, 200]);
    await w.fetch('/x'); await rust();
    assert.gelijk(await volgendeTimer(), 10000, 'eerste controle na tien seconden');
    await volgendeTimer(); await volgendeTimer();
    assert.gelijk(log.toasts.length, 1, 'nog 503, een netwerkfout en een 502: blijven wachten');
    await volgendeTimer();
    assert.diepgelijk(log.toasts[1], ['success', 'De website is weer beschikbaar.', { id: 'onderhoud', duration: undefined }], 'vervangt de melding');
    assert.onwaar(w.CmaErrorHandler.onderhoud.isActief(), 'klaar');
    assert.gelijk(log.timers.filter(x => x.fn).length, 0, 'geen controle meer gepland');
    const controles = log.gevraagd.filter(u => u.indexOf('/cma/blank.php?onderhoudsvlag=1&t=') === 0);
    assert.gelijk(controles.length, 4, 'de controle zelf telt niet als verzoek tijdens onderhoud');
    assert.gelijk(log.gevraagd.length, 5, 'niets opnieuw verstuurd: alleen het verzoek en de vier controles');
});

test('geen melding bij 503 zonder Retry-After, 502, 500 of 200, en niet bij een aanroep met een eigen wachtscherm', async () => {
    const { w, log, rust } = wachter([503, 502, 500, 200, 'poort']);
    for (let i = 0; i < 4; i++) { await w.fetch('/x' + i); }
    await w.fetch('/cma/main.php?nomenu&page=x', { credentials: 'same-origin', onderhoudZelf: true });
    await rust();
    assert.gelijk(log.toasts.length, 0);
    assert.diepgelijk([[503, '1'], [503, null], [403, '5'], [200, null]].map(([s, h]) => w.CmaErrorHandler.onderhoud.isAntwoord(s, h)),
        [true, false, false, false], 'alleen 503 met Retry-After (de HackBlocker geeft 403 met Retry-After)');
});

test('jQuery en andere XMLHttpRequest-aanroepen: dezelfde melding', async () => {
    const { w, log, rust } = wachter([200, 'poort']);
    const x1 = new w.XMLHttpRequest(); x1.open('GET', '/a'); x1.send(); await rust();
    assert.gelijk(log.toasts.length, 0, '200: niets');
    const x2 = new w.XMLHttpRequest(); x2.open('POST', '/b'); x2.send('x=1'); await rust();
    assert.gelijk(log.toasts.length, 1, '503 met Retry-After: de melding');
});

test('een verborgen iframe met de onderhoudspagina (een upload): melding, en het frame ververst niet vanzelf verder', async () => {
    const { w, log, rust } = wachter();
    // jsdom rekent geen maten uit: die zet de test zelf. Binnenmaat (clientWidth) en buitenmaat (offsetWidth, met de rand).
    const frame = (meta, zichtbaar, rand = 0) => {
        const f = w.document.createElement('iframe');
        f.width = '0'; f.height = '0';
        w.document.body.appendChild(f);
        const binnen = zichtbaar ? [500, 400] : [0, 0];
        Object.defineProperty(f, 'clientWidth', { value: binnen[0] });
        Object.defineProperty(f, 'clientHeight', { value: binnen[1] });
        Object.defineProperty(f, 'offsetWidth', { value: binnen[0] + 2 * rand });
        Object.defineProperty(f, 'offsetHeight', { value: binnen[1] + 2 * rand });
        if (meta) { f.contentDocument.head.innerHTML = '<meta name="onderhoud" content="update">'; }
        f.dispatchEvent(new w.Event('load'));   // jsdom navigeert niet echt: dat about:blank volgt staat in de bron (hieronder) en de browsertest
    };
    frame(false, false); await rust();
    assert.gelijk(log.toasts.length, 0, 'een frame zonder de onderhoudspagina: niets');
    frame(true, true); await rust();
    assert.gelijk(log.toasts.length, 0, 'een zichtbaar frame (een popup) toont de onderhoudspagina zelf');
    frame(true, false); await rust();
    assert.gelijk(log.toasts.length, 1, 'een verborgen frame: de melding');
    const tweede = wachter();
    tweede.w.document.body.appendChild(tweede.w.document.createElement('div'));
    {
        const f = tweede.w.document.createElement('iframe');
        f.width = '0'; f.height = '0';   // zonder frameborder=0: 2px rand, dus 4 bij 4 van buiten en 0 bij 0 van binnen
        tweede.w.document.body.appendChild(f);
        Object.defineProperty(f, 'clientWidth', { value: 0 });
        Object.defineProperty(f, 'clientHeight', { value: 0 });
        Object.defineProperty(f, 'offsetWidth', { value: 4 });
        Object.defineProperty(f, 'offsetHeight', { value: 4 });
        f.contentDocument.head.innerHTML = '<meta name="onderhoud" content="update">';
        f.dispatchEvent(new tweede.w.Event('load'));
        await tweede.rust();
    }
    assert.gelijk(tweede.log.toasts.length, 1, 'een verborgen frame met een rand (4 bij 4 van buiten, 0 bij 0 van binnen): ook de melding');
    assert.waar(HANDLER.indexOf("frame.contentWindow.location.replace('about:blank')") > -1, 'het verborgen frame gaat naar about:blank, zonder stap terug');
});

test('in een iframe (een popup): de melding komt in het bovenste venster', async () => {
    const { w, log, rust } = wachter();
    const f = w.document.createElement('iframe');
    w.document.body.appendChild(f);
    const binnen = { timers: [], gevraagd: [], toasts: [] };
    venster(f.contentWindow, ['poort'], [], binnen);
    await f.contentWindow.fetch('/src/ajax/ajax.php?type=x'); await rust();
    assert.gelijk(binnen.toasts.length, 0, 'niet in de popup');
    assert.gelijk(log.toasts.length, 1, 'wel in het bovenste venster');
    assert.waar(w.CmaErrorHandler.onderhoud.isActief(), 'het bovenste venster controleert');
});

test('de CMA met een eigen wachtscherm, de controle en de onderhoudspagina werken mee', () => {
    const load = MAIN.slice(MAIN.indexOf('window.loadPage = async function'), MAIN.indexOf('window.loadPagePost = function'));
    const post = MAIN.slice(MAIN.indexOf('window.loadPagePost = function'), MAIN.indexOf('function executeScripts('));
    assert.waar(/fetch\(url, \{[^}]*onderhoudZelf: true/.test(load), 'loadPage: onderhoudZelf');
    assert.waar(/fetch\(url, \{[^}]*onderhoudZelf: true/.test(post), 'loadPagePost: onderhoudZelf');
    assert.waar(BLOK.indexOf("fetch('/cma/blank.php?onderhoud=' + Date.now(), { cache: 'no-store', credentials: 'same-origin', onderhoudZelf: true })") > -1,
        'de controle van het wachtscherm zelf telt niet als verzoek tijdens onderhoud');
    const vlag = BLANK.indexOf("isset($_GET['onderhoudsvlag']) && is_file(dirname(__DIR__) . '/maintenance.flag')");
    assert.waar(vlag > -1 && vlag < BLANK.indexOf("require_once __DIR__ . '/bootstrap.inc'"), 'blank.php kijkt zelf naar de vlag, vóór de bootstrap');
    assert.waar(/http_response_code\(503\);\s*header\('Retry-After: 120'\)/.test(BLANK), 'met 503 en Retry-After');
    assert.waar(/<\?php if \(!\$cmaMaintPreview\): \?>[^]*?<meta name="onderhoud" content="update"><\?php endif;/.test(ONDERHOUDSPAGINA),
        'de onderhoudspagina is herkenbaar, niet in de voorvertoning van de beheertool');
});
