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
