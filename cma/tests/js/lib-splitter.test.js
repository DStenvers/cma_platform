/**
 * lib-splitter: hoofdvlak en zijbalk met een sleepbare greep; één klik toont of verbergt de hele zijbalk.
 *
 * Gevraagd voor de lokalenplanning (mijnRINO, 12 december 2026): de kerngetallen verbergen en alleen de kalender tonen, via een
 * zijbalk die sleepbaar is maar met een klik alles of niets toont, standaard 40% van de breedte.
 *
 * Run: node tests/js/run.js lib-splitter
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const BRON = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'webcomponents', 'lib-splitter.js'), 'utf8');
const CSS = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'css', 'lib-components.css'), 'utf8');

/** Een ingelezen pagina (readyState niet meer 'loading', zoals bij een element dat later in de pagina komt) met één splitter. */
async function pagina(attrs, opslag) {
    const dom = new JSDOM('<!doctype html><html><body></body></html>',
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/' });
    const win = dom.window;
    if (win.document.readyState === 'loading') {
        await new Promise((klaar) => win.document.addEventListener('DOMContentLoaded', klaar, { once: true }));
    }
    if (opslag) { win.localStorage.setItem('lib-splitter:proef', JSON.stringify(opslag)); }
    const s = win.document.createElement('script');
    s.textContent = BRON;
    win.document.body.appendChild(s);
    win.document.body.insertAdjacentHTML('beforeend',
        '<lib-splitter ' + (attrs || '') + '><div id="hoofd">kalender</div><div id="zij" data-splitter-side>kerngetallen</div></lib-splitter>');
    const el = win.document.querySelector('lib-splitter');
    // jsdom rekent geen opmaak: geef de splitter een breedte van 1000 px vanaf x = 0.
    el.getBoundingClientRect = () => ({ left: 0, right: 1000, width: 1000, top: 0, bottom: 300, height: 300 });
    return { win, el, greep: el.querySelector('.lib-splitter__handle'), zij: win.document.getElementById('zij') };
}

function wijzer(win, doel, type, x) {
    const e = new win.MouseEvent(type, { bubbles: true, clientX: x, button: 0 });
    Object.defineProperty(e, 'pointerId', { value: 1 });
    doel.dispatchEvent(e);
}

test('greep tussen hoofdvlak en zijbalk, standaard 40%', async () => {
    const { el, greep, zij } = await pagina('label="Kerngetallen"');
    assert.waar(!!greep, 'greep aanwezig');
    assert.waar(greep.nextElementSibling === zij, 'greep staat vóór de zijbalk');
    assert.gelijk(el.size, 40);
    assert.gelijk(el.style.getPropertyValue('--lib-splitter-size'), '40%');
    assert.gelijk(greep.getAttribute('role'), 'separator');
    assert.gelijk(greep.getAttribute('aria-label'), 'Kerngetallen verbergen');
    assert.gelijk(el.querySelector('.lib-splitter__label').textContent, 'Kerngetallen');
});

test('klik op de knop: alles of niets', async () => {
    const { win, el, greep, zij } = await pagina('label="Kerngetallen"');
    let meldingen = 0;
    el.addEventListener('lib-splitter-change', () => meldingen++);
    el.querySelector('.lib-splitter__toggle').click();
    assert.waar(el.collapsed, 'verborgen na een klik');
    assert.waar(zij.hidden, 'zijbalk hidden');
    assert.gelijk(greep.getAttribute('aria-label'), 'Kerngetallen tonen');
    assert.gelijk(greep.getAttribute('aria-expanded'), 'false');
    el.querySelector('.lib-splitter__toggle').click();
    assert.waar(!el.collapsed && !zij.hidden, 'weer zichtbaar');
    assert.gelijk(el.size, 40, 'breedte onthouden');
    assert.gelijk(meldingen, 2);
    void win;
});

test('klik op de greep zonder slepen toont of verbergt ook', async () => {
    const { win, el, greep } = await pagina();
    wijzer(win, greep, 'pointerdown', 600);
    wijzer(win, greep, 'pointerup', 601);
    assert.waar(el.collapsed, 'verborgen');
});

test('slepen verandert de breedte (procent van het geheel), binnen min en max', async () => {
    const { win, el, greep } = await pagina('min="20" max="70"');
    let detail = null;
    el.addEventListener('lib-splitter-change', (e) => { detail = e.detail; });
    wijzer(win, greep, 'pointerdown', 600);
    wijzer(win, greep, 'pointermove', 700);
    wijzer(win, greep, 'pointerup', 700);
    assert.gelijk(el.size, 30, 'zijbalk rechts: 1000 - 700 = 30%');
    assert.gelijk(detail.size, 30);
    assert.waar(!el.collapsed);
    wijzer(win, greep, 'pointerdown', 700);
    wijzer(win, greep, 'pointermove', 100);
    wijzer(win, greep, 'pointerup', 100);
    assert.gelijk(el.size, 70, 'niet breder dan max');
});

test('ver onder het minimum slepen verbergt de zijbalk', async () => {
    const { win, el, greep } = await pagina('min="20"');
    wijzer(win, greep, 'pointerdown', 600);
    wijzer(win, greep, 'pointermove', 960);
    wijzer(win, greep, 'pointerup', 960);
    assert.waar(el.collapsed, '4% is minder dan de helft van min');
});

test('zijbalk links rekent vanaf de linkerkant', async () => {
    const { win, el, greep } = await pagina('side="left"');
    wijzer(win, greep, 'pointerdown', 400);
    wijzer(win, greep, 'pointermove', 250);
    wijzer(win, greep, 'pointerup', 250);
    assert.gelijk(el.size, 25);
});

test('toetsenbord: pijlen, Home/End, Enter', async () => {
    const { win, el, greep } = await pagina('min="20" max="70"');
    const toets = (key) => greep.dispatchEvent(new win.KeyboardEvent('keydown', { key, bubbles: true }));
    toets('ArrowLeft');
    assert.gelijk(el.size, 42, 'zijbalk rechts: pijl links maakt hem breder');
    toets('ArrowRight');
    assert.gelijk(el.size, 40);
    toets('End');
    assert.gelijk(el.size, 70);
    toets('Home');
    assert.gelijk(el.size, 20);
    toets('Enter');
    assert.waar(el.collapsed);
});

test('storage-key onthoudt breedte en open/dicht', async () => {
    const { win, el } = await pagina('storage-key="proef"');
    el.size = 33;
    el.toggle();
    const bewaard = JSON.parse(win.localStorage.getItem('lib-splitter:proef'));
    assert.gelijk(bewaard.size, 33);
    assert.gelijk(bewaard.collapsed, true);
    const tweede = await pagina('storage-key="proef" size="40"', { size: 55, collapsed: true });
    assert.gelijk(tweede.el.size, 55, 'opgeslagen breedte wint van het attribuut');
    assert.waar(tweede.el.collapsed);
});

test('remember="collapsed": alleen open/dicht onthouden, de breedte begint op size', async () => {
    const { el } = await pagina('storage-key="proef" size="40" remember="collapsed"', { size: 25, collapsed: true });
    assert.gelijk(el.size, 40, 'opgeslagen breedte genegeerd');
    assert.waar(el.collapsed, 'open/dicht wel onthouden');
});

test('opmaak: breedte uit de variabele, verborgen zijbalk weg, strook met de naam', () => {
    assert.waar(/\.lib-splitter__side \{[^}]*flex: 0 0 var\(--lib-splitter-size, 40%\)/.test(CSS), 'flex-basis uit --lib-splitter-size');
    assert.waar(/\.lib-splitter__side\[hidden\] \{[^}]*display: none !important/.test(CSS), 'hidden wint van de opmaak van de site');
    assert.waar(/lib-splitter\[collapsed\] \.lib-splitter__label \{[^}]*writing-mode: vertical-rl/.test(CSS), 'staande naam op de strook');
});

test('script vóór het element (in de head): wacht tot de kinderen er zijn', async () => {
    const dom = new JSDOM('<!doctype html><html><head><script>' + BRON + '</script></head><body>' +
        '<lib-splitter label="Kerngetallen"><div id="hoofd">kalender</div><div id="zij" data-splitter-side>kerngetallen</div></lib-splitter></body></html>',
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/' });
    const doc = dom.window.document;
    if (doc.readyState === 'loading') {
        await new Promise((klaar) => doc.addEventListener('DOMContentLoaded', klaar, { once: true }));
    }
    const el = doc.querySelector('lib-splitter');
    const kinderen = Array.from(el.children).map((c) => c.id || c.className);
    assert.gelijk(kinderen.join(','), 'hoofd,lib-splitter__handle,zij', 'greep tussen de vlakken');
    assert.waar(doc.getElementById('zij').classList.contains('lib-splitter__side'), 'zijbalk herkend');
    assert.waar(doc.getElementById('hoofd').classList.contains('lib-splitter__main'), 'hoofdvlak herkend');
});
