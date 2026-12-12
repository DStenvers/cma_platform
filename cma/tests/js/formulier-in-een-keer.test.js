/**
 * Een record verschijnt in één keer: geen lege velden eerst, en de deelformulieren komen mee.
 *
 * Gemeld: bij het openen van een formulier toonde het scherm eerst lege velden, werd het dan
 * helemaal leeg en kwam daarna pas de inhoud. Moet efficiënter.
 *
 * Wat er gebeurde: het zijpaneel maakte het iframe zichtbaar zodra het document geparsed was,
 * dus vóór het record binnen was (lege velden). Het record en daarna pas de deelformulieren
 * waren twee rondgangen na elkaar, en bij een directe link in tabelweergave haalde ook de
 * bovenpagina het record en alle deelformulieren op, voor een verborgen detailpaneel.
 *
 * Nu:
 *  - form.css verbergt #mainForm zolang body.data-loading staat (niet in toevoegmodus);
 *    applyRecordData() haalt data-loading weg in het frame dat de gevulde velden toont, dus
 *    vóór de deelformulieren en checklists binnen zijn;
 *  - lib_sidepanel_toonAlsKlaar() toont het iframe pas als data-loading weg is (hoogstens
 *    lib_sidepanel_wachtOpGegevens ms), en de spinner pas na een seconde;
 *  - _subformsVooraf() vraagt de deelformulieren (tab 1 en verder) tegelijk met het record op;
 *    loadSubformsBatch() neemt dat antwoord over;
 *  - formInit() vraagt het record niet op als het in een zijpaneel opent (_initZonderRecord).
 *
 * Run: node tests/js/run.js formulier-in-een-keer
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const CONTROLLER = path.join(__dirname, '..', '..', 'assets', 'js', 'form-controller.js');
const FORM_CSS = path.join(__dirname, '..', '..', 'assets', 'css', 'form.css');
const LIBRARY = path.join(__dirname, '..', '..', '..', 'library', 'library.js');

function knipMethode(src, kop) {
    const start = src.indexOf('\n    ' + kop);
    if (start === -1) throw new Error(kop + ' niet gevonden in form-controller.js');
    let i = src.indexOf('{', start), diepte = 0;
    for (; i < src.length; i++) {
        if (src[i] === '{') diepte++;
        else if (src[i] === '}' && --diepte === 0) return src.slice(start + 1, i + 1);
    }
    throw new Error('einde van ' + kop + ' niet gevonden');
}

function knipFunctie(src, naam) {
    const start = src.indexOf('function ' + naam + '(');
    if (start === -1) throw new Error(naam + ' niet gevonden in library.js');
    return src.slice(start, src.indexOf('\n}', start) + 2);
}

// Wachten op een voorwaarde in korte stappen, niet een vaste tijd. run.js leest de bestanden na elkaar in terwijl deze
// tests lopen; een vaste timer (bv. 80 ms) zou bovendien in één groep vallen met de timers van andere tests en hun
// volgorde verstoren (Node voert verlopen timers met dezelfde wachttijd samen uit).
// Een maximum in stappen, niet in kloktijd: zolang de loper nog bestanden inleest, staat de klok niet stil.
async function wachtTot(voorwaarde, maxStappen = 400) {
    for (let i = 0; i < maxStappen && !voorwaarde(); i++) {
        await new Promise((r) => setTimeout(r, 7));
    }
    return voorwaarde();
}
const stappen = async (n) => { for (let i = 0; i < n; i++) await new Promise((r) => setTimeout(r, 7)); };

/** Een controller met de echte methoden uit form-controller.js en stubs voor de rest. */
function bouw(aantalTabs, bodyKlassen) {
    const src = fs.readFileSync(CONTROLLER, 'utf8');
    const methoden = ['_subformsVooraf(', '_neemVroegeSubforms(', 'async loadSubformsBatch(', 'async applyRecordData(']
        .map((k) => knipMethode(src, k)).join('\n');
    const tabs = Array.from({ length: aantalTabs }, (_, i) =>
        `<tab-item title="T${i}" data-index="${i}"></tab-item>`).join('');
    const panes = Array.from({ length: aantalTabs }, (_, i) =>
        `<div id="subform${i}"><div class="subform-list"></div></div>`).join('');
    const dom = new JSDOM(`<!doctype html><html><body class="${bodyKlassen || ''}">
        <div class="form-layout" data-record-id="7"><div id="detailPanel"><div class="detail-content"><form id="mainForm"></form></div></div>
        <cma-tabs id="subformTabs">${tabs}</cma-tabs>${panes}</div></body></html>`,
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/cma/form.php' });
    const { window } = dom;
    const s = window.document.createElement('script');
    s.textContent = `
        var cmaLog = { log() {}, warn() {}, error() {} };
        function cmaGetRecordId(el) { return el.getAttribute('data-record-id') || ''; }
        function cmaSetRecordId() {}
        function cmaNeemVooraf() { return null; }
        var form_init_container = null;
        window.__fetches = [];
        window.__antwoord = (url) => {
            const m = /indices=([0-9,]+)/.exec(url);
            const subforms = {};
            (m ? m[1].split(',') : []).forEach((i) => { subforms[i] = { success: true, items: [], count: Number(i) }; });
            return { success: true, subforms };
        };
        window.fetch = async (url) => {
            window.__fetches.push(url);
            return { ok: true, status: 200, json: async () => window.__antwoord(url) };
        };
        class Controller {
            constructor() {
                this.detailPanel = document.getElementById('detailPanel');
                this.mainForm = document.getElementById('mainForm');
                this.formLayout = document.querySelector('.form-layout');
                this.gerenderd = [];
                this.isCopyMode = false;
                this.config = {};
                this.subformsKlaar = new Promise((r) => { this._subformsLos = r; });
            }
            getFormParam() { return 'form=proef'; }
            checkRequireLogin() { return false; }
            renderSubformList(el, result) { this.gerenderd.push(result.count); }
            setSubformCount() {} renderSubformToolbar() {} logSubformError() {} escapeHtml(t) { return t; }
            saveLastRecordId() {} populateForm() {} updateNewChangableOnlyFields() {} setFormReadonly() {}
            updateMeta() {} showDetailPanel() {} initHtmlEditorsOnce() {} setDirty() {} captureOriginalValues() {}
            applyFilteredComboReload() {} selectListItem() {} updateUrl() {} updateSidepanelTitle() {}
            loadChecklists() { return Promise.resolve(); } loadCustomRenderers() { return Promise.resolve(); }
            loadSubforms() { return this.subformsKlaar; }
            updateExtraButtonUrls() {} checkToolbarOverflow() {} sizeMemosToContent() {} executeOnLoadJS() {}
            ${methoden}
        }
        window.__maak = () => new Controller();
    `;
    window.document.body.appendChild(s);
    return { window, ctrl: window.__maak() };
}

suite('Een record verschijnt in één keer');

test('form.css: #mainForm is onzichtbaar zolang het record laadt (niet in toevoegmodus)', () => {
    const css = fs.readFileSync(FORM_CSS, 'utf8');
    assert.waar(/body\.data-loading:not\(\.is-creating\)\s+#mainForm\s*\{\s*visibility:\s*hidden;/.test(css),
        'body.data-loading:not(.is-creating) #mainForm { visibility: hidden }');
});

test('applyRecordData: data-loading gaat weg met de gevulde velden, niet pas na de deelformulieren', async () => {
    const { window, ctrl } = bouw(3, 'has-record data-loading');
    const klaar = ctrl.applyRecordData({ id: 7, fields: { naam: 'x' }, meta: {} });
    assert.waar(await wachtTot(() => !window.document.body.classList.contains('data-loading')), 'data-loading is weg');
    ctrl._subformsLos(); // de deelformulieren waren nog niet binnen
    await klaar;
});

test('_subformsVooraf: vraagt tab 1 en verder op voor het record (tab 0 komt met het record mee)', () => {
    const { window, ctrl } = bouw(4);
    ctrl._subformsVooraf(7);
    assert.gelijk(window.__fetches.length, 1);
    assert.waar(/action=subforms&form=proef&ParentID=7&indices=1,2,3$/.test(window.__fetches[0]), window.__fetches[0]);
});

test('_subformsVooraf: niets met minder dan twee tabbladen, zonder record of bij kopiëren', () => {
    const een = bouw(1);
    een.ctrl._subformsVooraf(7);
    assert.gelijk(een.window.__fetches.length, 0, 'één tabblad: alles komt met het record mee');
    const leeg = bouw(3);
    leeg.ctrl._subformsVooraf('');
    assert.gelijk(leeg.window.__fetches.length, 0, 'geen record');
    const kopie = bouw(3);
    kopie.ctrl.isCopyMode = true;
    kopie.ctrl._subformsVooraf(7);
    assert.gelijk(kopie.window.__fetches.length, 0, 'kopie: geen deelformulieren');
});

test('loadSubformsBatch neemt het vooraf gestarte antwoord over: geen tweede verzoek', async () => {
    const { window, ctrl } = bouw(4);
    ctrl._subformsVooraf(7);
    await ctrl.loadSubformsBatch(7, [1, 2, 3]);
    assert.gelijk(window.__fetches.length, 1, 'alleen het vooraf gestarte verzoek');
    assert.diepgelijk(ctrl.gerenderd, [1, 2, 3]);
    assert.gelijk(ctrl._vroegeSubforms, null, 'eenmalig gebruikt');
});

test('loadSubformsBatch toont alleen de gevraagde tabbladen uit het vooraf gestarte antwoord', async () => {
    const { window, ctrl } = bouw(4);
    ctrl._subformsVooraf(7);
    await ctrl.loadSubformsBatch(7, [2, 3]);
    assert.gelijk(window.__fetches.length, 1);
    assert.diepgelijk(ctrl.gerenderd, [2, 3]);
});

test('loadSubformsBatch voor een ander record (gewisseld) vraagt zelf op', async () => {
    const { window, ctrl } = bouw(4);
    ctrl._subformsVooraf(7);
    await ctrl.loadSubformsBatch(8, [1, 2, 3]);
    assert.gelijk(window.__fetches.length, 2);
    assert.waar(/ParentID=8&indices=1,2,3$/.test(window.__fetches[1]), window.__fetches[1]);
});

test('loadSubformsBatch met een tabblad dat niet vooraf gevraagd is, vraagt zelf op', async () => {
    const { window, ctrl } = bouw(4);
    ctrl._subformsVooraf(7);
    await ctrl.loadSubformsBatch(7, [0, 1]);
    assert.gelijk(window.__fetches.length, 2);
    assert.waar(/indices=0,1$/.test(window.__fetches[1]), window.__fetches[1]);
});

test('formInit vraagt het record niet op als het in een zijpaneel opent (tabelweergave)', () => {
    const src = fs.readFileSync(CONTROLLER, 'utf8');
    assert.waar(src.includes("this._initZonderRecord = recordViewMode === 'table';"), 'gezet in de weg met record-URL');
    assert.waar(/if \(recordIdForParams && !this\._initZonderRecord\) \{\s*params\.set\('ID', recordIdForParams\);/.test(src),
        'init zonder ID');
});

/** Een paneel-iframe met een eigen document dat de test bijwerkt. */
function paneel(bodyKlassen) {
    const lib = fs.readFileSync(LIBRARY, 'utf8');
    const dom = new JSDOM('<!doctype html><html><body><div id="laden" style="display:none"></div></body></html>',
        { runScripts: 'dangerously', pretendToBeVisual: true });
    const { window } = dom;
    const binnen = new JSDOM(`<!doctype html><html><body class="${bodyKlassen}"><form id="mainForm"></form></body></html>`).window.document;
    const iframe = { style: { opacity: '0' }, isConnected: true, contentDocument: binnen, onload: null };
    const s = window.document.createElement('script');
    // Een eigen klok voor de bovengrens: onder belasting (de hele suite) lopen echte timers uit.
    window.__klok = 0;
    // Alleen in de uitgeknipte functie: Date zelf overschrijven raakt ook de andere tests.
    s.textContent = 'var lib_sidepanel_wachtOpGegevens = 300;\n'
        + knipFunctie(lib, 'lib_sidepanel_toonAlsKlaar').replace(/Date\.now\(\)/g, 'window.__klok');
    window.document.body.appendChild(s);
    window.lib_sidepanel_toonAlsKlaar(iframe, window.document.getElementById('laden'));
    return { iframe, binnen, laden: window.document.getElementById('laden'), window };
}

test('zijpaneel: wacht op het record (data-loading) en toont het dan', async () => {
    const { iframe, binnen } = paneel('has-record data-loading');
    await wachtTot(() => binnen.readyState === 'complete');
    await stappen(15); // de poll heeft het document nu een paar keer bekeken
    assert.gelijk(iframe.style.opacity, '0', 'nog onzichtbaar zolang het record laadt');
    iframe.onload(); // load komt vaak vóór het record: niet tonen
    assert.gelijk(iframe.style.opacity, '0', 'load toont een ladend record niet');
    binnen.body.classList.remove('data-loading');
    assert.waar(await wachtTot(() => iframe.style.opacity === '1'), 'zichtbaar zodra het record er is');
});

test('zijpaneel: een pagina zonder data-loading verschijnt meteen', async () => {
    const { iframe } = paneel('');
    assert.waar(await wachtTot(() => iframe.style.opacity === '1'));
});

test('zijpaneel: toont toch na lib_sidepanel_wachtOpGegevens als data-loading blijft staan', async () => {
    const { iframe, binnen, window } = paneel('data-loading');
    window.__klok = 200;
    await wachtTot(() => binnen.readyState === 'complete');
    await stappen(15);
    assert.gelijk(iframe.style.opacity, '0', 'binnen de bovengrens: wachten');
    window.__klok = 301;
    assert.waar(await wachtTot(() => iframe.style.opacity === '1'), 'na de bovengrens: toch tonen');
});

test('zijpaneel: geen spinner binnen een seconde', async () => {
    const { iframe, binnen, laden } = paneel('has-record data-loading');
    await stappen(5);
    binnen.body.classList.remove('data-loading');
    assert.waar(await wachtTot(() => iframe.style.opacity === '1'));
    assert.gelijk(laden.style.display, 'none', 'de spinner is niet verschenen');
    const src = fs.readFileSync(LIBRARY, 'utf8');
    assert.waar(/loadingEl\.style\.display = 'flex';\s*\}, 1000\);/.test(src), 'spinner na 1000 ms');
});
