/**
 * Minder wachten bij het openen van een record en een lijst:
 *  - form.php start in een zijpaneel of popup het record- en deelformulierverzoek vóór de scriptbundel (cma_vooraf_script in
 *    bootstrap.inc, window.cmaVooraf); de controller neemt ze over met cmaNeemVooraf() (eenmalig, alleen bij precies dezelfde URL).
 *  - de keuzelijsten van het zoekvak komen in één verzoek (action=combos) in plaats van één per keuzelijst.
 *  - de achtergrondporties van een lijst wachten op een rustige browser (requestIdleCallback), niet vast 200 ms.
 *
 * Run: node tests/js/run.js vooraf-en-bundelen
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const CONTROLLER = path.join(__dirname, '..', '..', 'assets', 'js', 'form-controller.js');
const src = () => fs.readFileSync(CONTROLLER, 'utf8');

function blok(begin, einde) {
    const s = src();
    const a = s.indexOf(begin);
    const b = s.indexOf(einde, a);
    if (a < 0 || b < 0) throw new Error('niet gevonden: ' + begin);
    return s.slice(a, b);
}

suite('Record en deelformulieren vooraf, keuzelijsten van het zoekvak gebundeld');

test('cmaNeemVooraf: het vooraf gestarte antwoord één keer, alleen voor dezelfde URL', () => {
    const dom = new JSDOM('<!doctype html><html><body></body></html>', { runScripts: 'outside-only' });
    const w = dom.window;
    w.eval(blok('function cmaNeemVooraf(url) {', '\n}\n') + '\n}\nwindow.cmaNeemVooraf = cmaNeemVooraf;');
    assert.gelijk(w.cmaNeemVooraf('/x'), null, 'niets vooraf gestart');
    const antwoord = { ik: 'antwoord' };
    w.cmaVooraf = { '/cma/form_api.php?action=record&form=f&id=7': antwoord };
    assert.gelijk(w.cmaNeemVooraf('/cma/form_api.php?action=record&form=f&id=8'), null, 'andere URL');
    assert.gelijk(w.cmaNeemVooraf('/cma/form_api.php?action=record&form=f&id=7'), antwoord);
    assert.gelijk(w.cmaNeemVooraf('/cma/form_api.php?action=record&form=f&id=7'), null, 'eenmalig');
});

test('loadRecord en _subformsVooraf nemen het vooraf gestarte verzoek over', () => {
    const s = src();
    assert.waar(s.includes('const response = await ((attempt === 1 && !cacheBuster && cmaNeemVooraf(url)) || fetch(url));'), 'loadRecord: alleen de eerste poging zonder cachebuster');
    assert.waar(s.includes('const antwoord = (cmaNeemVooraf(url) || fetch(url)).then('), '_subformsVooraf');
    const php = fs.readFileSync(path.join(__dirname, '..', '..', 'form.php'), 'utf8');
    assert.waar(php.includes("cma_vooraf_script($formName, (string) $directRecordId, $aantalTabs) . '<script src='"), 'form.php zet het script vóór de eerste <script src=');
    assert.waar(/!\$isCopyMode && !\$isNewMode\) \{/.test(php), 'niet bij kopiëren of een nieuw record');
});

test('zoekvak: alle keuzelijsten in één verzoek, en elk krijgt zijn opties', async () => {
    const dom = new JSDOM(`<!doctype html><html><body>
        <div class="search-combo-lazy" data-field="fkA"></div><div class="search-combo-lazy" data-field="fkB"></div>
        <div class="search-combo-lazy loaded" data-field="fkC"></div></body></html>`, { runScripts: 'outside-only' });
    const w = dom.window;
    w.verzoeken = [];
    w.fetch = async (url) => {
        w.verzoeken.push(url);
        return { ok: true, json: async () => ({ success: true, combos: {
            fkA: { success: true, options: [{ id: 1, text: 'Een' }] },
            fkB: { success: true, options: [], requires_search: true, min_search_length: 3 },
        } }) };
    };
    w.cmaComboCache = { get: () => null, set() { w.bewaard = (w.bewaard || 0) + 1; } };
    w.cmaGetRecordId = () => null;
    w.cmaLog = { error() {} };
    for (const el of w.document.querySelectorAll('.search-combo-lazy')) {
        el.value = '';
        el.setOptions = (o) => { el.opties = o; };
    }
    w.eval('window.Fc = class {\n' + blok('    async loadSearchCombos() {', '    /**\n     * Initialize datepickers') + '\n};');
    const fc = new w.Fc();
    fc.getCacheFormId = () => 'f';
    fc.getFormParam = () => 'form=f';
    fc.formLayout = null;
    await fc.loadSearchCombos();
    assert.gelijk(w.verzoeken.length, 1, 'één verzoek');
    assert.waar(w.verzoeken[0].includes('action=combos&form=f&fields=fkA%2CfkB'), w.verzoeken[0]);
    const [a, b] = w.document.querySelectorAll('.search-combo-lazy');
    assert.gelijk(a.opties.length, 2, '-- Alle -- plus één optie');
    assert.gelijk(a.opties[1].label, 'Een');
    assert.waar(a.classList.contains('loaded') && b.classList.contains('loaded'));
    assert.gelijk(w.bewaard, 1, 'een zoek-keuzelijst (requires_search) komt niet in de cache');
});

test('lijst: de volgende achtergrondportie wacht op een rustige browser, niet vast 200 ms', () => {
    const s = blok('    _autoPrefetchRows() {', '    /** Rows up to which');
    assert.waar(s.includes("window.requestIdleCallback(() => prefetchBatch(), { timeout: 200 });"));
    assert.waar(!s.includes('setTimeout(prefetchBatch, scroller._loadRetries ? 500 : 200)'), 'geen vaste pauze meer');
    assert.waar(s.includes('setTimeout(prefetchBatch, 500);'), 'na een fout nog wel even wachten');
});
