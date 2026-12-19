/**
 * Een record met nummer 0 is een gewoon record: de groep "Iedereen" heeft dat nummer.
 *
 * Verdwijnt de 0 uit data-record-id, dan denkt het formulier dat er niets open staat: Opslaan maakt een tweede groep "Iedereen" aan
 * en Verwijderen doet niets.
 *
 * De test draait de echte functies en methoden uit form-controller.js in jsdom; methoden die er niet toe doen, doen niets.
 *
 * Run: node tests/js/run.js recordnummer-nul
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const CONTROLLER = path.join(__dirname, '..', '..', 'assets', 'js', 'form-controller.js');

function knip(src, kop) {
    const start = src.indexOf('\n' + kop);
    if (start === -1) throw new Error(kop + ' niet gevonden in form-controller.js');
    let i = src.indexOf('{', src.indexOf(')', start)), diepte = 0;
    for (; i < src.length; i++) {
        if (src[i] === '{') diepte++;
        else if (src[i] === '}' && --diepte === 0) return src.slice(start + 1, i + 1);
    }
    throw new Error('einde van ' + kop + ' niet gevonden');
}

function bouw() {
    const src = fs.readFileSync(CONTROLLER, 'utf8');
    const functies = ['function cmaFormLayoutVan(', 'function cmaGetRecordId(', 'function cmaSetRecordId('].map((k) => knip(src, k)).join('\n');
    const methoden = ['    async applyRecordData(', '    async deleteRecord(', '    copyRecord('].map((k) => knip(src, k)).join('\n');
    const { window } = new JSDOM('<!doctype html><body><div class="form-layout"><form id="mainForm"></form></div></body>',
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/cma/form.php' });
    const s = window.document.createElement('script');
    s.textContent = `
        var cmaLog = { log() {}, warn() {}, error() {} }, cmaComboCache = {};
        function cmaNeemVooraf() { return null; }
        var form_init_container = null;
        window.__gevraagd = []; window.__opgehaald = []; window.__meldingen = [];
        window.libConfirm = async (t) => { window.__gevraagd.push(t); return true; };
        window.fetch = async (url) => { window.__opgehaald.push(url); return { ok: true, status: 200, text: async () => '{"success":false,"error":"hoort bij het systeem"}' }; };
        ${functies}
        class Basis {
            constructor() {
                this.formLayout = document.querySelector('.form-layout'); this.mainForm = document.getElementById('mainForm'); this.config = {}; this.detailPanel = null;
            }
            getFormParam() { return 'form=groups'; }
            showTopNotification(m) { window.__meldingen.push(m); }
            showError(m) { window.__meldingen.push(m); }
            ${methoden}
        }
        window.__maak = () => new Proxy(new Basis(), { get: (o, k) => (k in o || typeof k === 'symbol' || k.startsWith('_') ? o[k] : () => undefined) });
    `;
    window.document.body.appendChild(s);
    return { window, ctrl: window.__maak(), layout: window.document.querySelector('.form-layout') };
}

suite('Recordnummer 0 (groep "Iedereen")');

test('het getal 0 en de tekst "0" blijven als nummer in het formulier staan', async () => {
    for (const id of [0, '0', 7]) {
        const { ctrl, layout } = bouw();
        await ctrl.applyRecordData({ id, fields: { grpName: 'Iedereen' }, meta: {} });
        assert.gelijk(layout.dataset.recordId, String(id), `id ${JSON.stringify(id)}`);
    }
});

test('verwijderen van record 0 gaat naar de server en toont diens antwoord', async () => {
    const { window, ctrl, layout } = bouw();
    layout.dataset.recordId = '0';
    await ctrl.deleteRecord();
    assert.gelijk(window.__gevraagd.length, 1, 'bevestiging gevraagd');
    assert.gelijk(window.__opgehaald.join(), '/cma/form_api.php?action=delete&form=groups&id=0');
    assert.gelijk(window.__meldingen.join(), 'hoort bij het systeem');
});

test('zonder open record zeggen verwijderen en kopiëren dat er niets gebeurd is', async () => {
    const { window, ctrl } = bouw();
    await ctrl.deleteRecord();
    ctrl.copyRecord();
    assert.gelijk(window.__opgehaald.length, 0);
    assert.gelijk(window.__meldingen.join(' | '), 'Er staat geen opgeslagen record open, dus er is niets verwijderd. | Er staat geen opgeslagen record open, dus er is niets gekopieerd.');
});

test('een paneel met record 0 (het getal): /form/groups/0 in het adres, niet /new', () => {
    const { window } = new JSDOM('<!doctype html><body></body>', { runScripts: 'dangerously', url: 'http://localhost/cma/form/groups' });
    const laad = (code) => { const s = window.document.createElement('script'); s.textContent = code; window.document.body.appendChild(s); };
    const js = (naam) => fs.readFileSync(path.join(path.dirname(CONTROLLER), naam), 'utf8');
    laad(`var cmaLog = { log() {}, warn() {}, error() {} }, geopend = [];
        function lib_IsOpenUrl() { return false; }
        function lib_OpenSidePanel(url) { geopend.push(url); } function lib_OpenWindowCentered(url) { geopend.push(url); }`);
    laad(js('url-manager.js'));
    laad(js('cma-utils.js'));
    window.CMA.utils.openFormPopup({ formId: 'groups', recordId: 0, title: 'Groep' });
    assert.gelijk(window.location.pathname, '/cma/form/groups/0');
    assert.waar(/form=groups&id=0/.test(window.geopend[0]), `geopend: ${window.geopend[0]}`);
    window.close();
});
