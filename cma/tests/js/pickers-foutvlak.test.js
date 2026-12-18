/**
 * Ongeldige invoer in lib-datepicker en lib-timepicker komt in het foutvlak van de validatie (formval_nl.js,
 * form_field_melding), niet in een browserballon. De ingetikte tekst blijft staan; versturen wacht tot hij klopt.
 * En lib-datepicker met submit-format verstuurt de datum in het formaat dat de server verwacht.
 *
 * De test laadt de echte library.js, formval_nl.js en de twee componenten in jsdom.
 *
 * Run: node tests/js/run.js pickers-foutvlak
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const ROOT = path.join(__dirname, '..', '..', '..', 'library');
const BRONNEN = [
    fs.readFileSync(path.join(ROOT, 'library.js'), 'utf8'),
    'function lib_alertbox(){ window.__alert = true; }\n' + fs.readFileSync(path.join(ROOT, 'formval_nl.js'), 'utf8'),
    fs.readFileSync(path.join(ROOT, 'webcomponents', 'lib-datepicker.js'), 'utf8'),
    fs.readFileSync(path.join(ROOT, 'webcomponents', 'lib-timepicker.js'), 'utf8'),
];

function maakPagina(body) {
    const dom = new JSDOM('<!doctype html><html><body>' + body + '</body></html>',
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/formulier.php' });
    const w = dom.window;
    // Een ballon zou via reportValidity komen: tellen.
    w.__ballon = 0;
    w.HTMLInputElement.prototype.reportValidity = function () { w.__ballon++; return false; };
    for (const bron of BRONNEN) {
        const s = w.document.createElement('script');
        s.textContent = bron;
        w.document.body.appendChild(s);
    }
    return w;
}
const vlak = (w) => w.document.querySelector('div.form_errors');
const vlakTekst = (w) => (vlak(w) ? vlak(w).textContent.replace(/\s+/g, ' ') : '');

suite('Datum- en tijdkiezer: ongeldige invoer in het foutvlak, niet in een ballon');

test('lib-datepicker: dag 32 wordt een regel met de naam van het veld', () => {
    const w = maakPagina('<form id="f"><label for="d">Begindatum</label><lib-datepicker id="d" name="begindatum"></lib-datepicker></form>');
    const dp = w.document.getElementById('d');
    dp.parseInputValue('32-01-2026');
    assert.gelijk(w.__ballon, 0, 'geen browserballon');
    assert.waar(vlakTekst(w).indexOf('Begindatum: ongeldige dag 32') > -1, vlakTekst(w));
    assert.gelijk(dp.getAttribute('aria-invalid'), 'true');
});

test('lib-datepicker: zolang de invoer ongeldig is, houdt form_valid het formulier tegen', () => {
    const w = maakPagina('<form id="f"><label for="d">Begindatum</label><lib-datepicker id="d" name="begindatum" value="2026-01-05"></lib-datepicker></form>');
    const form = w.document.getElementById('f'), dp = w.document.getElementById('d');
    dp.parseInputValue('32-01-2026');
    // jsdom kent geen form-associated elementen in form.elements: de kiezer direct langs form_valid_field.
    assert.onwaar(w.form_valid_field(dp), 'de oude datum mag niet stilletjes mee');
    assert.waar(w.form_field_heeft_fout(dp, dp.formval_eigen));
});

test('lib-datepicker: verplicht en ongeldig geeft één regel, niet ook "niet ingevuld"', () => {
    const w = maakPagina('<form id="f"><label for="d">Begindatum</label><lib-datepicker id="d" name="begindatum" data-required="J"></lib-datepicker></form>');
    const dp = w.document.getElementById('d');
    dp.parseInputValue('32-01-2026');
    w.form_valid_field(dp);
    assert.gelijk(dp.formval_fouten.length, 1, JSON.stringify(dp.formval_fouten));
});

test('lib-datepicker: een geldige datum daarna streept de regel door en het veld is weer goed', () => {
    const w = maakPagina('<form id="f"><label for="d">Begindatum</label><lib-datepicker id="d" name="begindatum"></lib-datepicker></form>');
    const dp = w.document.getElementById('d');
    dp.parseInputValue('32-01-2026');
    dp.parseInputValue('15-01-2026');
    assert.gelijk(dp.value, '2026-01-15');
    assert.gelijk(dp.formval_eigen, null);
    const li = vlak(w).querySelector('li');
    assert.gelijk(li.className, 'form_errors__opgelost', 'doorgestreept, het vlak verspringt niet');
    assert.waar(w.form_valid_field(dp));
});

test('lib-datepicker buiten een formulier: valt terug op de browsermelding', () => {
    const w = maakPagina('<lib-datepicker id="d" name="x"></lib-datepicker>');
    w.document.getElementById('d').parseInputValue('32-01-2026');
    assert.gelijk(w.__ballon, 1);
    assert.gelijk(vlak(w), null);
});

test('lib-timepicker: 25:00 wordt een regel, de ingetikte tekst blijft staan', () => {
    const w = maakPagina('<form id="f"><label for="t">Begintijd</label><lib-timepicker id="t" name="begintijd" value="09:00"></lib-timepicker></form>');
    const tp = w.document.getElementById('t');
    const invoer = tp.shadowRoot.querySelector('.timepicker-input');
    invoer.value = '25:00';
    invoer.dispatchEvent(new w.Event('change'));
    assert.gelijk(w.__ballon, 0, 'geen browserballon');
    assert.waar(vlakTekst(w).indexOf("Begintijd: '25:00' is geen geldige tijd (uu:mm)") > -1, vlakTekst(w));
    assert.gelijk(invoer.value, '25:00', 'niet teruggezet: de gebruiker ziet wat er fout is');
    assert.onwaar(w.form_valid_field(tp));
});

test('lib-timepicker: een geldige tijd daarna haalt de melding weg', () => {
    const w = maakPagina('<form id="f"><label for="t">Begintijd</label><lib-timepicker id="t" name="begintijd"></lib-timepicker></form>');
    const tp = w.document.getElementById('t');
    const invoer = tp.shadowRoot.querySelector('.timepicker-input');
    invoer.value = '25:00'; invoer.dispatchEvent(new w.Event('change'));
    invoer.value = '9.3'; invoer.dispatchEvent(new w.Event('change'));
    assert.gelijk(tp.value, '09:30');
    assert.gelijk(tp.formval_eigen, null);
    assert.waar(w.form_valid_field(tp));
});

test('een waarde via .value herstelt een gemelde fout', () => {
    const w = maakPagina('<form id="f"><label for="t">Begintijd</label><lib-timepicker id="t" name="begintijd"></lib-timepicker></form>');
    const tp = w.document.getElementById('t');
    const invoer = tp.shadowRoot.querySelector('.timepicker-input');
    invoer.value = 'abc'; invoer.dispatchEvent(new w.Event('change'));
    tp.value = '10:00';
    assert.gelijk(tp.formval_eigen, null);
});

suite('lib-datepicker: submit-format');

function verstuurd(attrs, waarde) {
    const w = maakPagina('<lib-datepicker id="d" name="d" ' + attrs + '></lib-datepicker>');
    const dp = w.document.getElementById('d');
    if (waarde !== undefined) dp.value = waarde;
    return { dp, uit: dp._submitValue() };
}

test('zonder submit-format: jjjj-mm-dd, zoals altijd', () => {
    assert.gelijk(verstuurd('value="2026-11-12"').uit, '2026-11-12');
});

test('submit-format="dd-mm-yyyy" verstuurt dag-maand-jaar; .value blijft jjjj-mm-dd', () => {
    const { dp, uit } = verstuurd('value="2026-11-12" submit-format="dd-mm-yyyy"');
    assert.gelijk(uit, '12-11-2026');
    assert.gelijk(dp.value, '2026-11-12');
});

test('submit-format na een keuze in de kalender', () => {
    const w = maakPagina('<lib-datepicker id="d" name="d" submit-format="dd-mm-yyyy"></lib-datepicker>');
    const dp = w.document.getElementById('d');
    dp.selectDate('2027-01-01');
    assert.gelijk(dp._submitValue(), '01-01-2027');
    assert.gelijk(dp.shadowRoot.querySelector('input[type="hidden"]').value, '01-01-2027');
});

test('een waarde die de server als dd-mm-jjjj in value zette, gaat in het gevraagde formaat mee', () => {
    assert.gelijk(verstuurd('value="1-2-2027" submit-format="dd-mm-yyyy"').uit, '01-02-2027');
    assert.gelijk(verstuurd('value="12-11-2026" submit-format="yyyy-mm-dd"').uit, '2026-11-12');
});

test('leeg blijft leeg', () => {
    assert.gelijk(verstuurd('submit-format="dd-mm-yyyy"').uit, '');
});

test('kiezen streept de melding meteen door: een rondje via zijn label en een datum in de kiezer', () => {
    const w = maakPagina('<form id="f"><span id="k">Geslacht</span><div role="radiogroup" aria-labelledby="k">' +
        '<input type="radio" name="g" id="m" value="m" required><label for="m">man</label><input type="radio" name="g" id="v" value="v" required><label for="v">vrouw</label></div>' +
        '<label for="d">Geboortedatum</label><lib-datepicker id="d" name="datum" data-required="J"></lib-datepicker></form>');
    const form = w.document.getElementById('f'), dp = w.document.getElementById('d');
    w.form_valid(form);
    w.form_set_field_label(dp);   // jsdom kent geen form-associated elementen in form.elements
    w.form_valid_field(dp);
    w.form_errors_render(form);
    const regel = (t) => Array.from(vlak(w).querySelectorAll('li')).find((li) => li.textContent.indexOf(t) > -1);
    assert.waar(!!(regel('Geslacht') && regel('Geboortedatum')), 'beide velden staan in het vlak: ' + vlakTekst(w));
    assert.gelijk(regel('Geslacht').className, '');
    assert.gelijk(regel('Geboortedatum').className, '');
    w.document.querySelector('label[for=v]').click();   // niet het rondje waar de melding aan hangt, en zonder focus
    assert.gelijk(regel('Geslacht').className, 'form_errors__opgelost');
    assert.gelijk(regel('Geboortedatum').className, '', 'het andere veld blijft staan');
    dp.value = '1975-04-12';
    dp.dispatchEvent(new w.CustomEvent('change', { bubbles: true, composed: true }));
    assert.gelijk(regel('Geboortedatum').className, 'form_errors__opgelost');
});
