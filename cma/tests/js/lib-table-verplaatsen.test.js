/**
 * lib-table die in de pagina verplaatst wordt (naar een ander tabblad of venster): de bediening blijft werken en staat niet dubbel.
 *
 * Run: node tests/js/run.js lib-table-verplaatsen
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const WORTEL = path.join(__dirname, '..', '..', '..');
const LIBTABLE = fs.readFileSync(path.join(WORTEL, 'library', 'webcomponents', 'lib-table.js'), 'utf8');
const KOLOMMEN = fs.readFileSync(path.join(WORTEL, 'cma', 'assets', 'js', 'table-preferences.js'), 'utf8');

function pagina() {
    const dom = new JSDOM('<!doctype html><html><head></head><body><div id="van"><lib-table resizable reorderable><table id="lijst"><thead><tr>'
        + '<th data-field="naam">Naam</th><th data-field="plaats">Plaats</th></tr></thead><tbody><tr><td>An</td><td>Ede</td></tr>'
        + '<tr><td>Bo</td><td>Urk</td></tr></tbody></table></lib-table></div><div id="naar"></div></body></html>',
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/lijst.php' });
    const w = dom.window;
    // Hoeveel luisteraars hangen er aan document?
    const aantal = { click: 0, scroll: 0 };
    const gezet = { click: new Set(), scroll: new Set() };
    const bij = w.document.addEventListener.bind(w.document);
    const af = w.document.removeEventListener.bind(w.document);
    w.document.addEventListener = (soort, f, o) => { if (gezet[soort] && f) { gezet[soort].add(f); aantal[soort] = gezet[soort].size; } bij(soort, f, o); };
    w.document.removeEventListener = (soort, f, o) => { if (gezet[soort]) { gezet[soort].delete(f); aantal[soort] = gezet[soort].size; } af(soort, f, o); };
    [KOLOMMEN, LIBTABLE].forEach((bron) => {
        const s = w.document.createElement('script');
        s.textContent = bron;
        w.document.head.appendChild(s);
    });
    const lt = w.document.querySelector('lib-table');
    lt._initialize();
    return { w, lt, aantal };
}

suite('lib-table verplaatsen in de pagina');

test('na verplaatsen werken de luisteraars op document weer, één keer', () => {
    const p = pagina();
    assert.gelijk(p.aantal.click + '/' + p.aantal.scroll, '1/1', 'vooraf');
    for (let i = 0; i < 3; i++) { p.w.document.getElementById(i % 2 ? 'van' : 'naar').appendChild(p.lt); }
    assert.gelijk(p.aantal.click + '/' + p.aantal.scroll, '1/1', 'na drie keer verplaatsen');
    let dicht = 0;
    p.lt._closeAllFilterMenus = () => { dicht++; };
    p.w.document.body.click();
    assert.gelijk(dicht, 1, 'een klik ernaast sluit het filtermenu');
});

test('na verplaatsen heeft elke kolom weer één sleepgreep, en dezelfde kolombeheerder', () => {
    const p = pagina();
    const beheerder = p.lt._columnManager;
    assert.waar(!!beheerder, 'er is een kolombeheerder');
    p.w.document.getElementById('naar').appendChild(p.lt);
    assert.gelijk([...p.lt.querySelectorAll('th')].map((th) => th.querySelectorAll('.column-resize-handle').length).join(','), '1,1');
    assert.waar(p.lt._columnManager === beheerder, 'geen tweede beheerder: die zette de sleepluisteraars dubbel');
    const greep = p.lt.querySelector('.column-resize-handle');
    greep.dispatchEvent(new p.w.MouseEvent('mousedown', { bubbles: true, cancelable: true }));
    assert.waar(beheerder.isResizing, 'slepen begint');
});

test('uit de pagina gehaald blijft er niets aan document hangen', () => {
    const p = pagina();
    p.lt.remove();
    assert.gelijk(p.aantal.click + '/' + p.aantal.scroll, '0/0');
});
