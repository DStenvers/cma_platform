/**
 * lib-code: een code (de inlogcode van het CMA-inlogscherm) in losse vakjes, één per cijfer.
 *
 * Bewezen wordt het gedrag van library/webcomponents/lib-code.js in jsdom: het aantal vakjes, typen (door naar het volgende vakje, alleen
 * cijfers), Backspace terug, plakken van een hele code of een stukje, een code die de browser in één vakje zet, de waarde als één veld van
 * het formulier (ook met form="…" buiten het formulier), Enter die alleen het eigen formulier verstuurt (requestSubmit, dus met onsubmit),
 * disabled en de opmaak in lib-components.css. Het inlogscherm zelf (cma/login.php) staat in cma/tests/LoginCodeServiceTest.php.
 *
 * Run: node tests/js/run.js lib-code
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const ROOT = path.join(__dirname, '..', '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'library', 'webcomponents', 'lib-code.js'), 'utf8');
const CSS = fs.readFileSync(path.join(ROOT, 'library', 'css', 'lib-components.css'), 'utf8');

function pagina(html) {
    const dom = new JSDOM('<!doctype html><body>' + html + '</body>', { runScripts: 'outside-only' });
    const w = dom.window;
    w.requestAnimationFrame = (fn) => w.setTimeout(fn, 0);
    w.eval(SRC);
    return w;
}
const vakjes = (el) => Array.from(el.querySelectorAll('input.lib-code__cijfer'));
/** Typen in een vakje zoals de browser het doet: keydown, de nieuwe tekst erbij (het vakje selecteert zijn inhoud bij focus), input. */
function typ(w, vak, teken) {
    const toets = new w.KeyboardEvent('keydown', { key: teken, bubbles: true, cancelable: true });
    vak.dispatchEvent(toets);
    if (toets.defaultPrevented) return;
    vak.value = teken;
    vak.dispatchEvent(new w.InputEvent('input', { bubbles: true, inputType: 'insertText', data: teken }));
}
function plak(w, vak, tekst) {
    const e = new w.Event('paste', { bubbles: true, cancelable: true });
    e.clipboardData = { getData: () => tekst };
    vak.dispatchEvent(e);
    return e;
}

suite('lib-code');

test('zes vakjes met een eigen naam voor de schermlezer, het eerste voor de code die de browser voorstelt', () => {
    const w = pagina('<lib-code id="c" name="logincode" aria-label="Inlogcode"></lib-code>');
    const c = w.document.getElementById('c');
    const v = vakjes(c);
    assert.gelijk(v.length, 6);
    assert.gelijk(v.every((i) => i.name === '' && i.inputMode === 'numeric'), true, 'geen naam per vakje, numeriek toetsenbord');
    assert.gelijk(v[0].autocomplete, 'one-time-code');
    assert.gelijk(v[5].getAttribute('aria-label'), 'Cijfer 6 van 6');
    assert.gelijk(c.querySelector('.lib-code').getAttribute('role'), 'group');
    assert.gelijk(c.querySelector('.lib-code').getAttribute('aria-label'), 'Inlogcode');
    assert.gelijk(c.type, 'lib-code', 'een type, anders slaat form_valid() het veld over');
    assert.gelijk(vakjes(pagina('<lib-code length="4"></lib-code>').document.querySelector('lib-code')).length, 4, 'length=4');
});

test('typen gaat door naar het volgende vakje; een letter komt er niet in', () => {
    const w = pagina('<lib-code id="c"></lib-code>');
    const c = w.document.getElementById('c');
    const v = vakjes(c);
    v[0].focus();
    typ(w, v[0], '4');
    assert.gelijk(w.document.activeElement, v[1], 'door naar vakje 2');
    typ(w, v[1], 'a');
    assert.gelijk(v[1].value, '', 'geen letter');
    assert.gelijk(w.document.activeElement, v[1], 'blijft staan');
    ['2', '0', '9', '1', '7'].forEach((t, i) => typ(w, v[i + 1], t));
    assert.gelijk(c.value, '420917');
    assert.gelijk(w.document.activeElement, v[5], 'na het laatste cijfer blijft de cursor in het laatste vakje');
    typ(w, v[2], '5');
    assert.gelijk(c.value, '425917', 'over een cijfer heen typen vervangt het');
});

test('Backspace in een leeg vakje gaat terug en wist het vorige; pijltjes verplaatsen', () => {
    const w = pagina('<lib-code id="c" value="12"></lib-code>');
    const c = w.document.getElementById('c');
    const v = vakjes(c);
    v[2].focus();
    v[2].dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Backspace', bubbles: true, cancelable: true }));
    assert.gelijk(c.value, '1');
    assert.gelijk(w.document.activeElement, v[1]);
    v[1].dispatchEvent(new w.KeyboardEvent('keydown', { key: 'ArrowLeft', bubbles: true, cancelable: true }));
    assert.gelijk(w.document.activeElement, v[0]);
    v[0].dispatchEvent(new w.KeyboardEvent('keydown', { key: 'End', bubbles: true, cancelable: true }));
    assert.gelijk(w.document.activeElement, v[5]);
});

test('plakken: een hele code vult alles (alleen de cijfers), een stukje vanaf het vakje', () => {
    const w = pagina('<lib-code id="c"></lib-code>');
    const c = w.document.getElementById('c');
    const v = vakjes(c);
    let ingevoerd = 0;
    c.addEventListener('input', () => { ingevoerd++; });
    assert.gelijk(plak(w, v[3], 'Je code: 123 456').defaultPrevented, true);
    assert.gelijk(c.value, '123456', 'vanaf het begin, ook als er in vakje 4 geplakt wordt');
    assert.gelijk(ingevoerd, 1, 'één input-event voor wie luistert');
    c.value = '';
    plak(w, v[2], '78');
    assert.gelijk(v.map((i) => i.value).join(','), ',,7,8,,');
    assert.gelijk(w.document.activeElement, v[4]);
    plak(w, v[0], 'geen cijfers');
    assert.gelijk(v[0].value, '', 'zonder cijfers verandert er niets');
});

test('een code die de browser in één vakje zet, wordt over de vakjes verdeeld', () => {
    const w = pagina('<lib-code id="c"></lib-code>');
    const c = w.document.getElementById('c');
    const v = vakjes(c);
    v[0].value = '654321';
    v[0].dispatchEvent(new w.InputEvent('input', { bubbles: true, inputType: 'insertReplacementText' }));
    assert.gelijk(c.value, '654321');
    assert.gelijk(v[0].value, '6');
});

test('change één keer op de component: als de code compleet is of bij het verlaten; niet per vakje en niet vanuit een script', () => {
    const w = pagina('<lib-code id="c" name="code"></lib-code><button id="b">x</button>');
    const c = w.document.getElementById('c');
    const v = vakjes(c);
    const gezien = [];
    c.addEventListener('change', (e) => gezien.push(e.target === c ? c.value : 'vakje'));
    w.document.addEventListener('change', (e) => { if (e.target !== c) gezien.push('document: vakje'); });
    c.value = '12';
    assert.diepgelijk(gezien, [], 'value zetten: geen change');
    v[2].focus();
    typ(w, v[2], '3');
    v[2].dispatchEvent(new w.Event('change', { bubbles: true }));
    assert.diepgelijk(gezien, [], 'het change-event van een vakje gaat niet verder');
    ['4', '5', '6'].forEach((t, i) => typ(w, v[i + 3], t));
    assert.diepgelijk(gezien, ['123456'], 'compleet: change');
    w.document.getElementById('b').focus();
    assert.diepgelijk(gezien, ['123456'], 'verlaten zonder andere code: geen tweede');
    v[5].focus();
    v[5].dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Backspace', bubbles: true, cancelable: true }));
    v[5].value = '';
    v[5].dispatchEvent(new w.InputEvent('input', { bubbles: true, inputType: 'deleteContentBackward' }));
    w.document.getElementById('b').focus();
    assert.diepgelijk(gezien, ['123456', '12345'], 'verlaten met een andere code: change');
    plak(w, v[0], '654321');
    assert.diepgelijk(gezien, ['123456', '12345', '654321'], 'plakken van een hele code: change');
});

test('Enter verstuurt het eigen formulier (ook met form="…" buiten het formulier), met onsubmit, en niet het formulier eromheen', () => {
    // Zoals het inlogscherm: de code staat in een ander formulier (met een eigen Enter-handler) en hoort via form= bij het formulier onderaan.
    const w = pagina('<form id="buiten"><div><lib-code id="c" name="logincode" form="code"></lib-code></div></form><form id="code"></form>');
    const c = w.document.getElementById('c');
    let buitenVerstuurd = false;
    const buiten = w.document.getElementById('buiten');
    buiten.addEventListener('keydown', () => { w.buitenToets = true; });
    buiten.addEventListener('submit', (e) => { buitenVerstuurd = true; e.preventDefault(); });
    w.document.getElementById('code').addEventListener('submit', (e) => { w.verstuurd = (w.verstuurd || 0) + 1; e.preventDefault(); });
    const toets = new w.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
    vakjes(c)[0].dispatchEvent(toets);
    assert.gelijk(toets.defaultPrevented, true);
    assert.gelijk(w.buitenToets, undefined, 'de Enter-handler van het formulier eromheen doet niet mee');
    assert.gelijk(buitenVerstuurd, false, 'het formulier eromheen wordt niet verstuurd');
    assert.gelijk(c.form && c.form.id, 'code', 'het formulier van form="code"');
    assert.gelijk(w.verstuurd, 1, 'het eigen formulier, met een submit-event (dus onsubmit en de validatie)');
});

test('de waarde gaat als één veld met het formulier mee; disabled niet', () => {
    const w = pagina('<form id="f"><lib-code id="c" name="logincode" value="12a3"></lib-code></form>');
    const c = w.document.getElementById('c');
    assert.gelijk(c.value, '123', 'alleen cijfers uit value');
    const f = w.document.getElementById('f');
    if (typeof c.attachInternals === 'function' && new w.FormData(f).has('logincode')) {
        assert.gelijk(new w.FormData(f).get('logincode'), '123');
        c.disabled = true;
        assert.gelijk(new w.FormData(f).has('logincode'), false, 'disabled: niet mee');
        c.disabled = false;
    }
    assert.gelijk(Array.from(new w.FormData(f).keys()).filter((k) => k !== 'logincode').length, 0, 'de vakjes zelf gaan niet mee');
    c.disabled = true;
    assert.gelijk(vakjes(c).every((i) => i.disabled), true, 'disabled: alle vakjes');
});

test('opmaak in lib-components.css: de vakjes naast elkaar, met de rand en focus van de velden', () => {
    assert.gelijk(/lib-code \.lib-code \{[^}]*grid-auto-flow: column/.test(CSS), true);
    assert.gelijk(/lib-code \.lib-code__cijfer:focus \{[^}]*--lib-field-focus/.test(CSS), true);
});

test('in de CMA-bundel, en de opmaak van de inlogvelden laat de vakjes met rust (het inlogscherm zelf: LoginCodeServiceTest)', () => {
    const bootstrap = fs.readFileSync(path.join(ROOT, 'cma', 'bootstrap.inc'), 'utf8');
    const style = fs.readFileSync(path.join(ROOT, 'cma', 'assets', 'css', 'style.css'), 'utf8');
    assert.gelijk(bootstrap.includes("'../library/webcomponents/lib-code.js'"), true, 'in de bundel');
    assert.gelijk(/:not\(\.lib-code__cijfer\)\s*\{/.test(style) && style.includes('form#login input:not(.lib-code__cijfer):focus'), true,
        'de opmaak van de inlogvelden laat de vakjes met rust');
});
