/**
 * cmaComboCache bewaart keuzelijsten in localStorage, zolang de keuzelijst-stempel van de server gelijk is.
 *
 * Gevraagd: de keuzelijsten niet bij elk record opnieuw ophalen, maar in de browser bewaren, en leeg bij Cache legen.
 * Eerder: sessionStorage met het record-id in de sleutel, terwijl action=combos voor elk record dezelfde opties geeft: bij elk
 * volgend record werd alles opnieuw opgehaald.
 *
 * Nu: localStorage (alle tabbladen, ook na herladen); elk item draagt de stempel van .form-layout (data-keuzelijst-stempel,
 * Cma\KeuzelijstStempel), die verandert bij elke opslag/verwijdering via de CMA en bij Cache legen; per record alleen voor
 * opties die de server met per_record terugstuurt.
 *
 * Run: node tests/js/run.js keuzelijst-cache
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const CONTROLLER = path.join(__dirname, '..', '..', 'assets', 'js', 'form-controller.js');

/** Het cmaComboCache-blok uit form-controller.js, in een pagina met de gegeven stempel. */
function pagina(stempel) {
    const src = fs.readFileSync(CONTROLLER, 'utf8');
    const start = src.indexOf('// cmaComboCache - Combo options cache');
    const eind = src.indexOf('var cmaComboCache = window.cmaComboCache;', start);
    if (start < 0 || eind < 0) throw new Error('cmaComboCache-blok niet gevonden');
    const blok = src.slice(start, src.lastIndexOf('} else {', eind)) + '}\nwindow.cmaComboCache = cmaComboCache;';
    const dom = new JSDOM(`<!doctype html><html><body><div class="form-layout" data-keuzelijst-stempel="${stempel}"></div></body></html>`,
        { runScripts: 'dangerously', url: 'http://localhost/cma/form.php' });
    const s = dom.window.document.createElement('script');
    s.textContent = blok;
    dom.window.document.body.appendChild(s);
    return dom.window;
}

const OPTIES = [{ id: '1', text: 'Een' }, { id: '2', text: 'Twee' }];

suite('Keuzelijsten in de browser bewaren (cmaComboCache)');

test('bewaart in localStorage, met de stempel van de pagina', () => {
    const w = pagina('aaa');
    w.cmaComboCache.set('f', 'veld', OPTIES, null);
    const ruw = JSON.parse(w.localStorage.getItem('cma_combo_f_veld'));
    assert.diepgelijk(ruw.options, OPTIES);
    assert.gelijk(ruw.stempel, 'aaa');
    assert.gelijk(w.sessionStorage.getItem('cma_combo_f_veld'), null, 'niet meer in sessionStorage');
});

test('zelfde stempel: uit de cache; andere stempel (opgeslagen of Cache legen): niet', () => {
    const w = pagina('aaa');
    w.cmaComboCache.set('f', 'veld', OPTIES, null);
    assert.diepgelijk(w.cmaComboCache.get('f', 'veld', null), OPTIES);
    w.document.querySelector('.form-layout').setAttribute('data-keuzelijst-stempel', 'bbb');
    assert.gelijk(w.cmaComboCache.get('f', 'veld', null), null);
    assert.gelijk(w.localStorage.getItem('cma_combo_f_veld'), null, 'het verouderde item is weg');
});

test('opties voor elk record: ook bij een ander record uit de cache', () => {
    const w = pagina('aaa');
    w.cmaComboCache.setMultiple('f', { veld: OPTIES }, '7', {});
    const r = w.cmaComboCache.getMultiple('f', ['veld'], '8');
    assert.diepgelijk(r.cached.veld, OPTIES);
    assert.diepgelijk(r.uncached, []);
});

test('opties per record (per_record): alleen bij hetzelfde record', () => {
    const w = pagina('aaa');
    w.cmaComboCache.setMultiple('f', { veld: OPTIES }, '7', { veld: true });
    assert.diepgelijk(w.cmaComboCache.getMultiple('f', ['veld'], '7').cached.veld, OPTIES);
    assert.diepgelijk(w.cmaComboCache.getMultiple('f', ['veld'], '8').uncached, ['veld']);
});

test('na vijftien minuten verlopen', () => {
    const w = pagina('aaa');
    w.cmaComboCache.set('f', 'veld', OPTIES, null);
    const ruw = JSON.parse(w.localStorage.getItem('cma_combo_f_veld'));
    const minuten = (ruw.expires - Date.now()) / 60000;
    assert.waar(minuten > 14.9 && minuten <= 15, 'bewaartijd ' + minuten);
    ruw.expires = Date.now() - 1;
    w.localStorage.setItem('cma_combo_f_veld', JSON.stringify(ruw));
    assert.gelijk(w.cmaComboCache.get('f', 'veld', null), null);
});

test('een lege lijst wordt niet bewaard; clear() leegt alles', () => {
    const w = pagina('aaa');
    w.cmaComboCache.set('f', 'leeg', [], null);
    assert.gelijk(w.localStorage.getItem('cma_combo_f_leeg'), null);
    w.cmaComboCache.set('f', 'veld', OPTIES, null);
    w.cmaComboCache.clear();
    assert.gelijk(w.cmaComboCache.stats().entries, 0);
});

test('form-controller: init, batch en zoekpaneel bewaren per record alleen bij per_record', () => {
    const src = fs.readFileSync(CONTROLLER, 'utf8');
    assert.waar(src.includes('result.per_record ? cmaGetRecordId(this.formLayout) : null'), 'init (cacheComboResults)');
    assert.waar(src.includes('if (comboData.per_record) perRecord[fieldName] = true;'), 'batch (loadAllComboOptions)');
    assert.waar(src.includes('cmaComboCache.setMultiple(cacheFormId, toCache, recordId, perRecord);'), 'batch slaat op met perRecord');
    assert.waar(src.includes('result.per_record ? recordId : null'), 'zoekpaneel');
    assert.waar(/action=combos&\$\{this\.getFormParam\(\)\}&fields=[^\n]*\n\s*\+ \(recordId \? `&ID=/.test(src), 'batch geeft het record mee');
});

test('zoek-keuzelijst (requires_search): het antwoord wordt bewaard, met dezelfde stempel', () => {
    const w = pagina('aaa');
    w.cmaComboCache.setZoek('f', 'fkDeelnemer', { requires_search: true, min_search_length: 3 });
    assert.diepgelijk(w.cmaComboCache.getZoek('f', 'fkDeelnemer'), { min_search_length: 3 });
    assert.gelijk(w.cmaComboCache.get('f', 'fkDeelnemer', null), null, 'geen opties bewaard');
    w.document.querySelector('.form-layout').setAttribute('data-keuzelijst-stempel', 'bbb');
    assert.gelijk(w.cmaComboCache.getZoek('f', 'fkDeelnemer'), null);
    const src = fs.readFileSync(CONTROLLER, 'utf8');
    assert.waar(src.includes('cmaComboCache.setZoek(cacheFormId, fieldName, comboData);'), 'batch bewaart het zoekantwoord');
    assert.waar(src.includes('cmaComboCache.getZoek(cacheFormId, fieldName)'), 'batch gebruikt het zoekantwoord');
});

suite('Laadtijd linksonder (test en lokaal)');

function laadtijdPagina(klasse) {
    const src = fs.readFileSync(CONTROLLER, 'utf8');
    const start = src.indexOf('    toonLaadtijd(ms) {');
    const eind = src.indexOf('\n    }', start) + 6;
    const dom = new JSDOM(`<!doctype html><html><body class="${klasse}"></body></html>`, { runScripts: 'dangerously' });
    const s = dom.window.document.createElement('script');
    s.textContent = 'window.Fc = class {\n' + src.slice(start, eind) + '\n};';
    dom.window.document.body.appendChild(s);
    return dom.window;
}

test('met body.toont-laadtijd: vak met de milliseconden, klik haalt het weg', () => {
    const w = laadtijdPagina('toont-laadtijd');
    const fc = new w.Fc();
    fc.toonLaadtijd(412.6);
    const vak = w.document.getElementById('cmaLaadtijd');
    assert.gelijk(vak.textContent, '413 ms');
    assert.gelijk(vak.className, 'cma-laadtijd');
    assert.waar(fc._laadtijdGetoond, 'volgende record meet vanaf het openen');
    fc.toonLaadtijd(90);
    assert.gelijk(w.document.querySelectorAll('.cma-laadtijd').length, 1, 'één vak');
    vak.dispatchEvent(new w.MouseEvent('click'));
    assert.gelijk(w.document.getElementById('cmaLaadtijd'), null);
});

test('zonder body.toont-laadtijd (productie): geen vak', () => {
    const w = laadtijdPagina('');
    new w.Fc().toonLaadtijd(100);
    assert.gelijk(w.document.getElementById('cmaLaadtijd'), null);
});

test('form.php zet toont-laadtijd alleen op test en lokaal; geen inline opmaak', () => {
    const php = fs.readFileSync(path.join(__dirname, '..', '..', 'form.php'), 'utf8');
    assert.waar(/if \(Application::get\('local', false\) \|\| Application::get\('test', false\)\) \{\s*\$bodyClasses\[\] = 'toont-laadtijd';/.test(php));
    const css = fs.readFileSync(path.join(__dirname, '..', '..', 'assets', 'css', 'form.css'), 'utf8');
    assert.waar(css.includes('.cma-laadtijd {'), 'opmaak in form.css');
});
