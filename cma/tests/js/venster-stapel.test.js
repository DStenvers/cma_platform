/**
 * Gestapelde vensters (lib_OpenWindowCentered, library.js): een venster dat boven een ander venster opent, staat per
 * venster eronder een halve titelbalk lager. Gevraagd: "veel dialogen hetzelfde formaat, dan overlappen ze elkaar
 * volledig. Ik wil dat de 2e een halve titelregel naar beneden gaat ... en de derde daar weer een halve titelregel onder".
 * In Chrome nagemeten op een CMA-pagina (drie vensters van hetzelfde formaat: 0, 18 en 36px lager bij een titelbalk van 36px).
 *
 * Run: node tests/js/run.js venster-stapel
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const LIBRARY = path.join(__dirname, '..', '..', '..', 'library', 'library.js');
const CSS = path.join(__dirname, '..', '..', '..', 'library', 'library.css');

/** lib_window_stapel uit de echte bron (haakjes tellend), met lib_caption_height en lib_window_stapelen. */
function laad(stapelen = true) {
    const src = fs.readFileSync(LIBRARY, 'utf8');
    const start = src.indexOf('function lib_window_stapel(');
    let i = src.indexOf('{', start), diepte = 0;
    for (; i < src.length; i++) {
        if (src[i] === '{') diepte++;
        else if (src[i] === '}' && --diepte === 0) break;
    }
    const dom = new JSDOM('<!doctype html><html><body></body></html>');
    const stapel = new Function('lib_caption_height', 'lib_window_stapelen', src.slice(start, i + 1) + '\nreturn lib_window_stapel;')(36, stapelen);
    return { stapel, doc: dom.window.document };
}

/** Een venster zoals lib_OpenWindowCentered het neerzet, met een titelbalk van de gegeven hoogte (jsdom kent geen layout). */
function venster(doc, n, titelHoogte) {
    const c = doc.createElement('div');
    c.id = '__lib_win' + n;
    c.className = 'lib_window_container';
    c.innerHTML = '<div class="lib_window_dialog"><div class="lib_window_caption"></div></div>';
    if (titelHoogte !== undefined) Object.defineProperty(c.querySelector('.lib_window_caption'), 'offsetHeight', { value: titelHoogte });
    doc.body.appendChild(c);
    return c;
}

suite('Gestapelde vensters: een halve titelbalk lager per venster eronder');

test('het eerste blijft staan, het tweede een halve titelbalk lager, het derde daar weer een halve onder', () => {
    const { stapel, doc } = laad();
    const een = venster(doc, 1, 32); assert.gelijk(stapel(een, doc), 0);
    const twee = venster(doc, 2, 32); assert.gelijk(stapel(twee, doc), 16);
    const drie = venster(doc, 3, 32); assert.gelijk(stapel(drie, doc), 32);
    assert.gelijk(een.style.getPropertyValue('--lib-window-stapel'), '', 'het onderste krijgt niets');
    assert.gelijk(twee.style.getPropertyValue('--lib-window-stapel'), '16px');
    assert.gelijk(drie.style.getPropertyValue('--lib-window-stapel'), '32px');
});

test('de gemeten titelbalk telt (de site heeft een andere hoogte dan de CMA); zonder meting lib_caption_height', () => {
    const { stapel, doc } = laad();
    venster(doc, 1, 36);
    assert.gelijk(stapel(venster(doc, 2, 36), doc), 18);
    const { stapel: s2, doc: d2 } = laad();
    venster(d2, 1);
    assert.gelijk(s2(venster(d2, 2), d2), 18, 'jsdom: offsetHeight 0, dus 36 / 2');
});

test('alleen vensters tellen (geen andere containers), en uit te zetten met lib_window_stapelen = false', () => {
    const { stapel, doc } = laad();
    const ander = doc.createElement('div'); ander.id = 'alertBox'; ander.className = 'lib_window_container'; doc.body.appendChild(ander);
    assert.gelijk(stapel(venster(doc, 1, 32), doc), 0, 'de melding telt niet mee');
    const { stapel: uit, doc: d2 } = laad(false);
    venster(d2, 1, 32);
    assert.gelijk(uit(venster(d2, 2, 32), d2), 0);
});

test('lib_OpenWindowCentered roept het aan; de CSS verschuift met translate en houdt de onderkant in beeld', () => {
    const src = fs.readFileSync(LIBRARY, 'utf8');
    const open = src.slice(src.indexOf('function lib_OpenWindowCentered('), src.indexOf('function lib_OpenWindowCentered(') + 9000);
    assert.waar(open.includes('lib_window_stapel(mObj, top_elt);'));
    const css = fs.readFileSync(CSS, 'utf8');
    assert.waar(css.includes('div.lib_window_container div.lib_window_dialog { translate:0 var(--lib-window-stapel, 0px); max-height:calc(100vh - 20px - 2 * var(--lib-window-stapel, 0px)) }'));
    assert.waar(css.includes('div.lib_window_container.maximized div.lib_window_dialog { translate:none }'), 'gemaximaliseerd niet verschoven');
});
