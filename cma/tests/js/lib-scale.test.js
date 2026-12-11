/**
 * lib-scale: de beoordelingsschaal (bolletjes op een balk) als web component, ter vervanging van de jQuery-plugin radiosToSlider.
 *
 * Bewezen wordt het gedrag van library/webcomponents/lib-scale.js in jsdom: de drie manieren van vullen (opties als kinderen, het
 * options-attribuut, bestaande rondjes met labels), dat het gewone rondjes zijn die met het formulier meegaan, de property value,
 * het aantal kolommen (ook als een script een stap weghaalt), readonly en disabled. De weergave zelf (knop, vulling, omschrijving)
 * is CSS op :checked; daarvan wordt alleen gecontroleerd dat de regels er staan.
 *
 * Run: node tests/js/run.js lib-scale
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const LIB = path.join(__dirname, '..', '..', '..', 'library');
const SRC = fs.readFileSync(path.join(LIB, 'webcomponents', 'lib-scale.js'), 'utf8');
const CSS = fs.readFileSync(path.join(LIB, 'css', 'lib-components.css'), 'utf8');

/**
 * Een document met de component geladen, zoals een pagina die het script in de <head> heeft: het element is er al voordat de
 * kinderen zijn ingelezen, dus de component bouwt pas na DOMContentLoaded. Pas daarna is de pagina klaar.
 */
async function pagina(html) {
    const dom = new JSDOM('<!doctype html><body><form id="f">' + html + '</form></body>', { runScripts: 'outside-only' });
    const w = dom.window;
    w.eval(SRC);
    if (w.document.readyState === 'loading') {
        await new Promise((r) => w.document.addEventListener('DOMContentLoaded', r, { once: true }));
    }
    return w;
}
const wacht = (w) => new Promise((r) => w.setTimeout(r, 0));

suite('lib-scale');

test('opties als kinderen: een rondje per optie met de naam, de gekozen waarde, verplicht, label en omschrijving', async () => {
    const w = await pagina('<lib-scale id="s" name="antwoord_1.1" value="3" required><option value="0" label="?">Niet gezien</option>'
        + '<option value="1">Ver onder</option><option value="3">Bijna op</option></lib-scale>');
    const s = w.document.getElementById('s');
    const r = s.querySelectorAll('input[type="radio"]');
    assert.gelijk(r.length, 3);
    assert.gelijk(Array.from(r).every((i) => i.name === 'antwoord_1.1' && i.getAttribute('data-required') === 'Y'), true, 'naam en verplicht');
    assert.gelijk(s.value, '3');
    assert.diepgelijk(Array.from(s.querySelectorAll('.lib-scale__dot')).map((l) => l.textContent), ['?', '1', '3']);
    assert.diepgelijk(Array.from(s.querySelectorAll('.lib-scale__text')).map((t) => t.textContent), ['Niet gezien', 'Ver onder', 'Bijna op']);
    assert.gelijk(s.querySelectorAll('option').length, 0, 'de opties zijn vervangen');
    assert.gelijk(s.querySelector('.lib-scale__track').style.getPropertyValue('--lib-scale-count'), '3');
    assert.gelijk(r[2].id !== '' && s.querySelectorAll('label[for="' + r[2].id + '"]').length, 1, 'het label hoort bij zijn rondje');
});

test('het formulier verstuurt de keuze als een gewoon veld', async () => {
    const w = await pagina('<lib-scale name="b" options="1:1|2:2|3:3"></lib-scale>');
    const s = w.document.querySelector('lib-scale');
    assert.gelijk(new w.FormData(w.document.getElementById('f')).has('b'), false, 'zonder keuze: geen veld');
    s.value = '2';
    assert.gelijk(new w.FormData(w.document.getElementById('f')).get('b'), '2');
    s.value = '';
    assert.gelijk(s.value, '', 'leeg zet de keuze uit');
});

test('een rondje dat een script zelf aanzet (zonder event) is de waarde', async () => {
    const w = await pagina('<lib-scale name="c" options="1|2|3"></lib-scale>');
    const s = w.document.querySelector('lib-scale');
    s.querySelector('input[value="3"]').checked = true;
    assert.gelijk(s.value, '3');
});

test('bestaande rondjes met labels worden de stappen; attributen, klassen en title blijven, de rest verdwijnt', async () => {
    const w = await pagina('<lib-scale id="s"><input type="radio" name="q1" id="q1_1" value="1" data-required="Y" data-docent="7"><label for="q1_1">1</label>'
        + '<input type="radio" name="q1" id="q1_2" value="2" checked><label for="q1_2" title="Goed">2</label><div class="mobile_break"></div>'
        + '<div class="docent_nvt"><input type="radio" class="nvt" name="q1" id="q1_nvt" value="nvt"><label class="nvt" for="q1_nvt">nvt</label></div></lib-scale>');
    const s = w.document.getElementById('s');
    assert.gelijk(s.value, '2');
    assert.gelijk(s.querySelectorAll('.lib-scale__step').length, 3);
    assert.gelijk(s.querySelector('#q1_1').getAttribute('data-docent'), '7');
    assert.gelijk(s.querySelector('label[for="q1_nvt"]').classList.contains('nvt'), true);
    assert.gelijk(s.querySelector('.lib-scale__text').textContent, 'Goed', 'de title van een label is de omschrijving');
    assert.gelijk(s.querySelectorAll('.docent_nvt, .mobile_break').length, 0);
});

test('een stap die een script weghaalt telt niet meer als kolom', async () => {
    const w = await pagina('<lib-scale id="s"><input type="radio" name="q" id="q_1" value="1"><label for="q_1">1</label>'
        + '<input type="radio" class="nvt" name="q" id="q_n" value="nvt"><label class="nvt" for="q_n">nvt</label></lib-scale>');
    const s = w.document.getElementById('s');
    assert.gelijk(s.querySelector('.lib-scale__track').style.getPropertyValue('--lib-scale-count'), '2');
    s.querySelector('input.nvt').remove();
    s.querySelector('label.nvt').remove();
    await wacht(w);
    assert.gelijk(s.querySelector('.lib-scale__track').style.getPropertyValue('--lib-scale-count'), '1');
});

test('opgebouwd door de server: de component laat de opbouw staan en zet alleen het aantal kolommen', async () => {
    const w = await pagina('<lib-scale><div class="lib-scale__track"><span class="lib-scale__step"><input type="radio" class="lib-scale__input" name="x" id="x0" value="a">'
        + '<label class="lib-scale__dot" for="x0">A</label></span><span class="lib-scale__step"><input type="radio" class="lib-scale__input" name="x" id="x1" value="b" checked>'
        + '<label class="lib-scale__dot" for="x1">B</label></span></div></lib-scale>');
    const s = w.document.querySelector('lib-scale');
    assert.gelijk(s.querySelectorAll('.lib-scale__track').length, 1);
    assert.gelijk(s.value, 'b');
    assert.gelijk(s.querySelector('.lib-scale__track').style.getPropertyValue('--lib-scale-count'), '2');
});

test('een verborgen stap (hidden) telt niet als kolom, maar een script kan hem kiezen', async () => {
    const w = await pagina('<lib-scale id="s"><div class="lib-scale__track"><span class="lib-scale__step"><input type="radio" class="lib-scale__input" name="x" id="x0" value="1">'
        + '<label class="lib-scale__dot" for="x0">1</label></span><span class="lib-scale__step" hidden><input type="radio" class="lib-scale__input" name="x" id="x1" value="nvt">'
        + '<label class="lib-scale__dot" for="x1">nvt</label></span></div></lib-scale>');
    const s = w.document.getElementById('s');
    assert.gelijk(s.querySelector('.lib-scale__track').style.getPropertyValue('--lib-scale-count'), '1');
    s.value = 'nvt';
    assert.gelijk(new w.FormData(w.document.getElementById('f')).get('x'), 'nvt');
    assert.gelijk(CSS.includes('.lib-scale__step[hidden] {'), true, 'niet te zien');
});

test('readonly: een klik verandert niets, de waarde gaat wel mee; disabled: niet mee', async () => {
    const w = await pagina('<lib-scale id="r" name="r" value="1" readonly options="1|2|3"></lib-scale><lib-scale id="d" name="d" value="2" disabled options="1|2|3"></lib-scale>');
    const r = w.document.getElementById('r');
    r.querySelector('label[for="' + r.querySelector('input[value="3"]').id + '"]').click();
    assert.gelijk(r.value, '1');
    const fd = new w.FormData(w.document.getElementById('f'));
    assert.gelijk(fd.get('r'), '1');
    assert.gelijk(fd.has('d'), false);
});

test('readonly ook als een script de rondjes readonly maakt (een ingevuld formulier)', async () => {
    const w = await pagina('<lib-scale id="r" name="r" value="1" options="1|2|3"></lib-scale>');
    const r = w.document.getElementById('r');
    r.querySelectorAll('input').forEach((i) => i.setAttribute('readonly', 'readonly'));
    r.querySelector('label[for="' + r.querySelector('input[value="2"]').id + '"]').click();
    assert.gelijk(r.value, '1');
});

test('zonder readonly verandert een klik op een bolletje de keuze en geeft een change-event', async () => {
    const w = await pagina('<lib-scale id="s" name="s" options="1|2|3"></lib-scale>');
    const s = w.document.getElementById('s');
    let changes = 0;
    w.document.getElementById('f').addEventListener('change', () => { changes++; });
    s.querySelector('label[for="' + s.querySelector('input[value="2"]').id + '"]').click();
    assert.gelijk(s.value, '2');
    assert.gelijk(changes, 1);
});

test('de opmaak: knop, vulling en omschrijving volgen :checked', async () => {
    assert.gelijk(CSS.includes('.lib-scale__input:checked + .lib-scale__dot::before'), true, 'de knop');
    assert.gelijk(CSS.includes('.lib-scale__step:has(~ .lib-scale__step:not([hidden]) .lib-scale__input:checked) .lib-scale__dot'), true, 'de vulling');
    assert.gelijk(CSS.includes('.lib-scale__input:checked ~ .lib-scale__text'), true, 'de omschrijving');
});
