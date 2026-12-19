/**
 * lib-switch als Ja/Nee-vraag: nog niet beantwoord (unanswered), een eigen waarde voor uit (value-off), en de controle door
 * formval_nl.js bij een verplichte vraag. Een gewone schakelaar blijft zoals hij was (J/N, nooit "niet geselecteerd").
 *
 * jsdom kent geen formulierwaarde van een webcomponent: die wordt hier opgevangen via een nagemaakte attachInternals.
 *
 * Run: node tests/js/run.js lib-switch
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');
const assert = require('assert/strict');

const ROOT = path.join(__dirname, '..', '..', '..', 'library');
const BRONNEN = ['library.js', 'formval_nl.js', 'webcomponents/lib-switch.js'].map((b) => fs.readFileSync(path.join(ROOT, b), 'utf8'));

function maakPagina(body) {
    const dom = new JSDOM('<!doctype html><html><body><form id="f">' + body + '</form></body></html>',
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/formulier.php' });
    const w = dom.window;
    w.HTMLElement.prototype.attachInternals = function () { const el = this; return { form: null, setFormValue(v) { el.__waarde = v; } }; };
    for (const bron of BRONNEN) {
        const s = w.document.createElement('script');
        s.textContent = bron;
        w.document.body.appendChild(s);
    }
    const sw = w.document.querySelector('lib-switch');
    const knop = sw.querySelector('.lib-switch');
    knop.getBoundingClientRect = () => ({ left: 100, width: 76 });
    const gemeld = [];
    sw.addEventListener('change', (e) => gemeld.push(e.detail.value));
    return { w, sw, knop, gemeld, klik: (x) => knop.dispatchEvent(new w.MouseEvent('click', { bubbles: true, clientX: x })),
        toets: (key) => knop.dispatchEvent(new w.KeyboardEvent('keydown', { bubbles: true, key })) };
}
const VRAAG = '<label for="v">Lid van de vereniging</label><lib-switch id="v" name="lid" value="Ja" value-off="Nee" show-labels required unanswered></lib-switch>';

suite('lib-switch: een Ja/Nee-vraag die nog niet beantwoord is');

test('zonder antwoord verstuurt hij niets en staat hij op geen van beide', () => {
    const { sw, knop } = maakPagina(VRAAG);
    assert.equal(sw.__waarde, null);
    assert.equal(sw.answer, '');
    assert.ok(knop.classList.contains('lib-switch--unanswered') && !knop.classList.contains('lib-switch--checked'));
    assert.equal(knop.getAttribute('data-off') + '/' + knop.getAttribute('data-on'), 'Nee/Ja');
});

test('een klik op de linkerhelft kiest Nee, op de rechterhelft Ja; daarna een gewone schakelaar', () => {
    const links = maakPagina(VRAAG);
    links.klik(105);
    assert.equal(links.sw.__waarde, 'Nee');
    assert.ok(!links.sw.unanswered);
    links.klik(105);
    assert.equal(links.sw.__waarde, 'Ja');
    assert.equal(links.gemeld.join(), 'Nee,Ja');
    const rechts = maakPagina(VRAAG);
    rechts.klik(170);
    assert.equal(rechts.sw.__waarde, 'Ja');
    assert.equal(rechts.gemeld.join(), 'Ja');
});

test('met het toetsenbord: pijl links is Nee, pijl rechts en spatie zijn Ja', () => {
    for (const [toets, waarde] of [['ArrowLeft', 'Nee'], ['ArrowRight', 'Ja'], [' ', 'Ja']]) {
        const p = maakPagina(VRAAG);
        p.toets(toets);
        assert.equal(p.sw.__waarde, waarde, toets);
    }
});

test('een klik op de tekst ernaast kiest geen antwoord', () => {
    const { w, sw } = maakPagina(VRAAG);
    sw.dispatchEvent(new w.MouseEvent('click', { bubbles: true }));
    assert.ok(sw.unanswered);
});

test('verplicht en niet beantwoord is een fout, met Nee is hij goed', () => {
    const { w, sw, klik } = maakPagina(VRAAG);
    w.form_init_field(sw);
    assert.equal(w.form_valid_field(sw), false);
    assert.ok(/niet geselecteerd/.test(sw.getAttribute('data-error') || ''), sw.getAttribute('data-error'));
    klik(105);
    assert.equal(w.form_valid_field(sw), true);
});

test('uitgeschakeld via een fieldset of readonly is hij niet om te zetten', () => {
    const a = maakPagina(VRAAG);
    a.sw.formDisabledCallback(true);
    a.klik(105);
    assert.ok(a.sw.unanswered && a.knop.classList.contains('lib-switch--disabled'));
    const b = maakPagina(VRAAG.replace('required', 'readonly'));
    b.klik(170);
    assert.ok(b.sw.unanswered);
});

test('een gewone schakelaar: J en N, een klik zet hem om, en de validatie laat hem met rust', () => {
    const { sw, klik, gemeld } = maakPagina('<lib-switch name="actief"></lib-switch>');
    assert.equal(sw.__waarde, 'N');
    klik(105);
    assert.equal(sw.__waarde, 'J');
    klik(170);
    assert.equal(sw.__waarde, 'N');
    assert.equal(gemeld.join(), 'J,N');
    assert.equal(sw.type, undefined);
});
