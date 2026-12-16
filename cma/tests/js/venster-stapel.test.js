/**
 * Gestapelde vensters (lib_OpenWindowCentered, library.js): een venster dat boven een ander venster opent, staat met zijn
 * bovenkant een halve titelbalk onder de bovenkant van het venster eronder, ook als de vensters een andere maat hebben. Gevraagd: "veel dialogen hetzelfde formaat, dan overlappen ze elkaar
 * volledig. Ik wil dat de 2e een halve titelregel naar beneden gaat ... en de derde daar weer een halve titelregel onder".
 * In Chrome nagemeten met vier vensters van verschillende maat (600, 300, 450 en 200 hoog): bovenkanten 131, 147, 163 en 179px.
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

/** Een venster zoals lib_OpenWindowCentered het neerzet, met een titelbalk van de gegeven hoogte en de bovenkant van zijn dialoog (jsdom kent geen layout). */
function venster(doc, n, titelHoogte, boven = 0) {
    const c = doc.createElement('div');
    c.id = '__lib_win' + n;
    c.className = 'lib_window_container';
    c.innerHTML = '<div class="lib_window_dialog"><div class="lib_window_caption"></div></div>';
    if (titelHoogte !== undefined) Object.defineProperty(c.querySelector('.lib_window_caption'), 'offsetHeight', { value: titelHoogte });
    c.querySelector('.lib_window_dialog').getBoundingClientRect = () => ({ top: boven, bottom: boven + 100, left: 0, right: 100, width: 100, height: 100 });
    doc.body.appendChild(c);
    return c;
}

suite('Gestapelde vensters: de bovenkant een halve titelbalk onder die van het venster eronder');

test('het eerste blijft gecentreerd; elk volgend venster een halve titelbalk onder de bovenkant van het venster eronder', () => {
    const { stapel, doc } = laad();
    const een = venster(doc, 1, 32, 131); assert.gelijk(stapel(een, doc), 0);
    assert.onwaar(een.classList.contains('gestapeld'), 'het onderste blijft gecentreerd');
    assert.gelijk(een.style.getPropertyValue('--lib-window-stapel'), '', 'het onderste krijgt niets');
    const twee = venster(doc, 2, 32, 281); assert.gelijk(stapel(twee, doc), 147, 'onder 131: 131 + 16, ook al is het venster lager (gecentreerd stond het op 281)');
    assert.waar(twee.classList.contains('gestapeld'));
    assert.gelijk(twee.style.getPropertyValue('--lib-window-stapel'), '147px');
    // het tweede staat inmiddels op 147; het derde komt daar een halve titelbalk onder, wat zijn eigen maat ook is
    twee.querySelector('.lib_window_dialog').getBoundingClientRect = () => ({ top: 147 });
    const drie = venster(doc, 3, 32, 206); assert.gelijk(stapel(drie, doc), 163);
});

test('de gemeten titelbalk telt (de site heeft een andere hoogte dan de CMA); zonder meting lib_caption_height', () => {
    const { stapel, doc } = laad();
    venster(doc, 1, 36, 100);
    assert.gelijk(stapel(venster(doc, 2, 36), doc), 118);
    const { stapel: s2, doc: d2 } = laad();
    venster(d2, 1, undefined, 100);
    assert.gelijk(s2(venster(d2, 2), d2), 118, 'jsdom: offsetHeight 0, dus 36 / 2');
});

test('alleen vensters tellen (geen andere containers), en uit te zetten met lib_window_stapelen = false', () => {
    const { stapel, doc } = laad();
    const ander = doc.createElement('div'); ander.id = 'alertBox'; ander.className = 'lib_window_container'; doc.body.appendChild(ander);
    assert.gelijk(stapel(venster(doc, 1, 32), doc), 0, 'de melding telt niet mee');
    const { stapel: uit, doc: d2 } = laad(false);
    venster(d2, 1, 32, 100);
    assert.gelijk(uit(venster(d2, 2, 32), d2), 0);
});

test('lib_OpenWindowCentered roept het aan; de CSS lijnt een gestapeld venster bovenaan uit en houdt de onderkant in beeld', () => {
    const src = fs.readFileSync(LIBRARY, 'utf8');
    const open = src.slice(src.indexOf('function lib_OpenWindowCentered('), src.indexOf('function lib_OpenWindowCentered(') + 9000);
    assert.waar(open.includes('lib_window_stapel(mObj, top_elt);'));
    const css = fs.readFileSync(CSS, 'utf8');
    assert.waar(css.includes('div.lib_window_container.gestapeld { align-items:flex-start }'));
    assert.waar(css.includes('div.lib_window_container.gestapeld div.lib_window_dialog { translate:0 var(--lib-window-stapel, 0px); max-height:calc(100vh - 10px - var(--lib-window-stapel, 0px)) }'));
    assert.waar(css.includes('div.lib_window_container.maximized div.lib_window_dialog { translate:none }'), 'gemaximaliseerd niet verschoven');
    assert.waar(css.indexOf('div.lib_window_container.maximized { align-items:center }') > css.indexOf('div.lib_window_container.gestapeld { align-items:flex-start }'), 'gemaximaliseerd weer gecentreerd');
});

test('een venster met eigen inhoud zet de achtergrond uit met none, niet met een lege url() (die wijst naar de pagina zelf)', () => {
    const src = fs.readFileSync(LIBRARY, 'utf8');
    const open = src.slice(src.indexOf('function lib_OpenWindowCentered('), src.indexOf('function lib_OpenWindowCentered(') + 9000);
    assert.waar(open.includes("';background-image:none'"));
    assert.waar(!/background(-image)?\s*:\s*url\(\s*\)/.test(src), 'nergens een lege url() in library.js');
});
