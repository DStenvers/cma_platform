/**
 * Bewijs dat een geopend zijpaneel zijn plaats in de URL kent.
 *
 * De URL is het adres van wat er op het scherm staat: het bovenliggende record
 * hoort er te blijven staan als je er een subformulier-record uit opent, zodat
 * verversen hetzelfde scherm teruggeeft en het sluiten van een paneel niets
 * anders is dan de laatste twee segmenten eraf halen.
 *
 * Waar het misging: het niveau werd afgeleid uit de hoogte van de panelenstapel.
 * Die twee lopen uiteen zodra het bovenliggende record niet zelf in een paneel
 * staat. Vanaf /form/deelnemers/837 is een deelname het EERSTE paneel, terwijl
 * hij één niveau lager hoort — en de URL werd /form/deelnemers_neemt_deel_aan/1108,
 * de ouder kwijt. Het niveau volgt daarom de ouderketen (parentID).
 *
 * Deze test draait de echte url-manager en de echte lib_sidepanel_syncUrl.
 */

const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const URL_MANAGER = path.join(__dirname, '..', '..', 'assets', 'js', 'url-manager.js');
const LIBRARY = path.join(__dirname, '..', '..', '..', 'library', 'library.js');

/** Knip lib_sidepanel_syncUrl uit de echte bron, met de helpers lib_sidepanel_stapel en lib_sidepanel_recordAdres die hij gebruikt. */
function haalSyncUitBron() {
    return knipFunctie('lib_sidepanel_stapel') + '\n' + knipFunctie('lib_sidepanel_recordAdres') + '\n' + knipFunctie('lib_sidepanel_syncUrl');
}

function knipFunctie(naam) {
    const src = fs.readFileSync(LIBRARY, 'utf8');
    const start = src.indexOf('function ' + naam + '(');
    if (start === -1) throw new Error(naam + ' niet gevonden in library.js');
    let i = src.indexOf('{', start);
    let diepte = 0;
    for (; i < src.length; i++) {
        if (src[i] === '{') diepte++;
        else if (src[i] === '}') {
            diepte--;
            if (diepte === 0) return src.slice(start, i + 1);
        }
    }
    throw new Error('Einde van ' + naam + ' niet gevonden');
}

/**
 * Venster dat op `pad` staat, met een panelenstapel waarvan elk paneel een
 * iframe heeft met de opgegeven zoekstring.
 *
 * @param {string} pad          begin-URL, bijv. '/cma/form/deelnemers/837'
 * @param {string[]} panelen    zoekstrings, diepste laatst
 */
function maakVenster(pad, panelen) {
    const dom = new JSDOM('<!doctype html><html><body></body></html>',
        { runScripts: 'dangerously', url: 'http://localhost' + pad });
    const win = dom.window;
    const doc = win.document;

    const script = doc.createElement('script');
    script.textContent = fs.readFileSync(URL_MANAGER, 'utf8') + '\n' + haalSyncUitBron() +
        '\nwindow.__sync = lib_sidepanel_syncUrl;';
    doc.body.appendChild(script);

    win.lib_sidepanel_stack = panelen.map(zoek => {
        const panel = doc.createElement('div');
        const iframe = doc.createElement('iframe');
        iframe.src = '/cma/form.php?' + zoek;
        panel.appendChild(iframe);
        doc.body.appendChild(panel);
        return { panel: panel };
    });

    return { win, sync: () => win.__sync(win), pad: () => win.location.pathname };
}

suite('URL-nesting bij het openen van een zijpaneel');

test('een subform-record hangt onder zijn ouder, ook als het het eerste paneel is', () => {
    const v = maakVenster('/cma/form/deelnemers/837',
        ['form=deelnemers_neemt_deel_aan&id=1108&parentID=837&parentField=fkDeelnemer']);
    v.sync();
    assert.gelijk(v.pad(), '/cma/form/deelnemers/837/deelnemers_neemt_deel_aan/1108');
});

test('een nieuw subform-record krijgt /new op zijn eigen plaats', () => {
    const v = maakVenster('/cma/form/deelnemers/837',
        ['form=deelnemers_neemt_deel_aan&parentID=837&parentField=fkDeelnemer']);
    v.sync();
    assert.gelijk(v.pad(), '/cma/form/deelnemers/837/deelnemers_neemt_deel_aan/new');
});

test('een derde niveau hangt onder het subform-record', () => {
    const v = maakVenster('/cma/form/deelnemers/837/deelnemers_neemt_deel_aan/1108', [
        'form=deelnemers_neemt_deel_aan&id=1108&parentID=837&parentField=fkDeelnemer',
        'form=aanwezigheid&id=132132&parentID=1108&parentField=fkDeelname'
    ]);
    v.sync();
    assert.gelijk(v.pad(),
        '/cma/form/deelnemers/837/deelnemers_neemt_deel_aan/1108/aanwezigheid/132132');
});

test('een record zonder ouder blijft een adres op zichzelf', () => {
    const v = maakVenster('/cma/form/deelnemers', ['form=deelnemers&id=837']);
    v.sync();
    assert.gelijk(v.pad(), '/cma/form/deelnemers/837');
});

test('een vierde niveau laat de URL met rust — liever geen adres dan een onleesbaar adres', () => {
    const begin = '/cma/form/deelnemers/837/deelnemers_neemt_deel_aan/1108/aanwezigheid/132132';
    const v = maakVenster(begin, [
        'form=deelnemers_neemt_deel_aan&id=1108&parentID=837',
        'form=aanwezigheid&id=132132&parentID=1108',
        'form=aanwezigheid_details&id=7&parentID=132132'
    ]);
    v.sync();
    assert.gelijk(v.pad(), begin);
});

test('een paneel zonder iframe schrijft niets', () => {
    const dom = new JSDOM('<!doctype html><html><body></body></html>',
        { runScripts: 'dangerously', url: 'http://localhost/cma/form/deelnemers/837' });
    const doc = dom.window.document;
    const script = doc.createElement('script');
    script.textContent = fs.readFileSync(URL_MANAGER, 'utf8') + '\n' + haalSyncUitBron() +
        '\nwindow.__sync = lib_sidepanel_syncUrl;';
    doc.body.appendChild(script);
    const leeg = doc.createElement('div');
    doc.body.appendChild(leeg);
    dom.window.lib_sidepanel_stack = [{ panel: leeg }];

    dom.window.__sync(dom.window);
    assert.gelijk(dom.window.location.pathname, '/cma/form/deelnemers/837');
});

suite('URL bij het sluiten van een zijpaneel');

/**
 * Venster op `pad` waarin het paneel met iframe-adres `src` net dichtgaat (de stapel is al leeg), met de echte url-manager en de echte
 * lib_sidepanel_syncUrlNaSluiten.
 */
function sluitPaneel(pad, src) {
    const dom = new JSDOM('<!doctype html><html><body></body></html>', { runScripts: 'dangerously', url: 'http://localhost' + pad });
    const win = dom.window;
    const doc = win.document;
    const script = doc.createElement('script');
    script.textContent = 'var libLog = { warn: function () {} };\n' + fs.readFileSync(URL_MANAGER, 'utf8') + '\n'
        + knipFunctie('lib_sidepanel_recordAdres') + '\n' + knipFunctie('lib_sidepanel_syncUrlNaSluiten')
        + '\nwindow.__sluit = lib_sidepanel_syncUrlNaSluiten;';
    doc.body.appendChild(script);
    const paneel = doc.createElement('div');
    const iframe = doc.createElement('iframe');
    iframe.src = src;
    paneel.appendChild(iframe);
    doc.body.appendChild(paneel);
    win.lib_sidepanel_stack = [];
    win.__sluit(win, paneel);
    return win.location.pathname;
}

test('een record dichtdoen geeft het adres van de lijst', () => {
    assert.gelijk(sluitPaneel('/cma/form/deelnemers/837', '/cma/form.php?form=deelnemers&id=837'), '/cma/form/deelnemers');
});

test('een paneel zonder record (een tool-pagina) laat het adres staan', () => {
    assert.gelijk(sluitPaneel('/cma/tools/cron', '/cma/tools/tools_cron_wijzigen.php?taak=stb_sync'), '/cma/tools/cron');
});

/**
 * Het adres wordt bij het laden vastgelegd voordat er iets aan gesleuteld kan
 * worden. Zonder die momentopname wist het openen van het eerste paneel de
 * geneste segmenten (lib_sidepanel_syncUrl ziet dan één paneel zonder ouder en
 * schrijft niveau 1), en las de herstelfunctie een halve seconde later een adres
 * waar het subformulier al uit weg was. Gemeten: /form/opleidingen/137/
 * opleidingen_deelnemers/<id> werd /cma/form/opleidingen/137.
 */
suite('Deep link: het adres wordt vastgelegd voor het gewist kan worden');

const MAIN_JS = path.join(__dirname, '..', '..', 'assets', 'js', 'main.js');

test('de momentopname wordt genomen voordat de pagina laadt', () => {
    const src = fs.readFileSync(MAIN_JS, 'utf8');
    // Alleen het opstarten telt (window.loadInitialPage): popstate en het wachtscherm roepen loadPage(page, false) ook aan.
    const start = src.indexOf('window.loadInitialPage = function');
    assert.waar(start !== -1, 'window.loadInitialPage bestaat');
    const opname = src.indexOf('const geplandeToestand', start);
    const m = /(^|[^.\w])loadPage\(page, false\)/m.exec(src.slice(start));
    const laden = m ? start + m.index + m[1].length : -1;
    assert.waar(laden !== -1, 'loadPage(page, false) bij het opstarten');
    assert.waar(opname !== -1, 'er wordt een momentopname genomen');
    assert.waar(opname < laden, 'en wel vóór het laden van de pagina');
});

test('de herstelfunctie krijgt die momentopname mee', () => {
    const src = fs.readFileSync(MAIN_JS, 'utf8');
    assert.waar(src.indexOf('checkForPendingSidepanel(geplandeToestand)') !== -1,
        'de vastgelegde toestand wordt doorgegeven');
    assert.waar(src.indexOf('vastgelegdeToestand || window.CMA.url.parse()') !== -1,
        'en gaat voor op het huidige adres');
});
