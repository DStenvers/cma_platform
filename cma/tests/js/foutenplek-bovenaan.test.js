/**
 * De plek van de foutensamenvatting staat leeg in de pagina, bovenaan het scherm.
 *
 * Een scherm zet <div class="form_errors"></div> bovenaan (vaak boven het formulier, onder de
 * titel). form_valid() vult die div met de opsomming van wat nog aandacht vraagt; is alles in
 * orde, dan wordt hij weer leeg, maar blijft staan. Zonder zo'n div maakt form_valid() er zelf
 * een bovenaan het formulier, zoals altijd. Fouten van de server (een formulier dat met fetch
 * bewaart) gaan via form_errors_show() naar dezelfde plek.
 *
 * De test laadt de echte library/formval_nl.js in jsdom.
 */

const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const BRON = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'formval_nl.js'), 'utf8');
const LIB = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'library.js'), 'utf8');

function maakPagina(body) {
    const dom = new JSDOM('<!doctype html><html><body>' + body + '</body></html>',
        { runScripts: 'dangerously', url: 'http://localhost/formulier.php' });
    const s = dom.window.document.createElement('script');
    // library.js laadt op elke pagina vóór formval_nl.js en levert de hulpjes die de controles gebruiken (lib_trim_all, lib_right ...).
    const lib = dom.window.document.createElement('script');
    lib.textContent = LIB;
    dom.window.document.body.appendChild(lib);
    s.textContent = 'function lib_alertbox(){ window.__alert = true; }\n' + BRON;
    dom.window.document.body.appendChild(s);
    return dom.window;
}

const SCHERM = '<h3>Titel</h3><div class="form_errors"></div><p>uitleg</p>' +
    '<form id="f"><input name="naam" data-required="J" data-label="Naam"><input name="email" data-label="E-mail"></form>';

suite('Foutensamenvatting op een vaste plek bovenaan het scherm');

test('form_valid vult de lege div boven het formulier, en maakt er geen tweede bij', () => {
    const w = maakPagina(SCHERM);
    const form = w.document.getElementById('f');
    assert.onwaar(w.form_valid(form), 'een leeg verplicht veld keurt af');
    const boxen = w.document.querySelectorAll('div.form_errors');
    assert.gelijk(boxen.length, 1, 'precies één samenvatting');
    assert.onwaar(form.contains(boxen[0]), 'de samenvatting staat op de plek boven het formulier');
    assert.waar(boxen[0].textContent.indexOf('Naam') > -1, 'met het veld erin');
    assert.gelijk(boxen[0].getAttribute('role'), 'alert');
});

test('is alles in orde, dan wordt de div leeg maar blijft hij staan', () => {
    const w = maakPagina(SCHERM);
    const form = w.document.getElementById('f');
    w.form_valid(form);
    form.elements.naam.value = 'Jansen';
    assert.waar(w.form_valid(form), 'nu geldig');
    const box = w.document.querySelector('div.form_errors');
    assert.waar(!!box, 'de div staat er nog');
    assert.gelijk(box.childNodes.length, 0, 'en is leeg (library.css verbergt .form_errors:empty)');
});

test('tijdens het eerste invullen blijft de lege div leeg', () => {
    const w = maakPagina(SCHERM);
    const form = w.document.getElementById('f');
    w.form_init(form);
    form.elements.naam.dispatchEvent(new w.FocusEvent('blur'));
    assert.gelijk(w.document.querySelector('div.form_errors').childNodes.length, 0, 'geen melding voordat er is verstuurd');
});

test('na een fout werkt het verlaten van een herstelde veld de lijst bij', () => {
    const w = maakPagina(SCHERM);
    const form = w.document.getElementById('f');
    w.form_valid(form);
    form.elements.naam.value = 'Jansen';
    form.elements.naam.dispatchEvent(new w.FocusEvent('blur'));
    assert.gelijk(w.document.querySelector('div.form_errors').childNodes.length, 0, 'de opgeloste regel is weg');
});

test('data-form koppelt een div aan een bepaald formulier', () => {
    const w = maakPagina('<div class="form_errors" data-form="b"></div><form id="a"><input name="x" data-required="J"></form>' +
        '<form id="b"><input name="y" data-required="J"></form>');
    w.form_valid(w.document.getElementById('b'));
    assert.waar(w.document.querySelector('div[data-form="b"]').textContent.indexOf('Y') > -1, 'formulier b meldt in zijn eigen div');
    w.form_valid(w.document.getElementById('a'));
    const eigen = w.document.querySelector('#a div.form_errors');
    assert.waar(!!eigen && eigen.getAttribute('data-auto') === 'J', 'formulier a, zonder eigen plek, krijgt er een bovenin zichzelf');
});

test('zonder vaste plek maakt form_valid er een bovenaan het formulier en haalt die weer weg', () => {
    const w = maakPagina('<form id="f"><input name="naam" data-required="J"></form>');
    const form = w.document.getElementById('f');
    w.form_valid(form);
    assert.gelijk(form.firstChild.className, 'form_errors');
    form.elements.naam.value = 'x';
    w.form_valid(form);
    assert.gelijk(w.document.querySelectorAll('div.form_errors').length, 0);
});

test('form_errors_show zet fouten van de server in dezelfde lijst, als tekst', () => {
    const w = maakPagina(SCHERM);
    const form = w.document.getElementById('f');
    w.form_errors_show(form, { email: 'Dit is geen <b>geldig</b> adres.', '': 'Het bewaren is niet gelukt.' });
    const box = w.document.querySelector('div.form_errors');
    assert.waar(box.textContent.indexOf('E-mail: Dit is geen <b>geldig</b> adres.') > -1, 'veldnaam + melding, HTML niet uitgevoerd');
    assert.waar(box.textContent.indexOf('Het bewaren is niet gelukt.') > -1, 'een melding zonder veld staat er ook in');
    assert.gelijk(form.elements.email.getAttribute('aria-invalid'), 'true', 'het veld is gemarkeerd');
    w.form_errors_show(form, {});
    assert.gelijk(box.childNodes.length, 0, 'zonder fouten weer leeg');
    assert.waar(!form.elements.email.getAttribute('aria-invalid'), 'en het veld niet meer gemarkeerd');
});

test('een veld in een uitgeschakelde fieldset hoeft niet ingevuld', () => {
    const w = maakPagina('<div class="form_errors"></div><form id="f"><input name="a" data-required="J">' +
        '<fieldset disabled><input name="b" data-required="J"></fieldset></form>');
    const form = w.document.getElementById('f');
    w.form_valid(form);
    const tekst = w.document.querySelector('div.form_errors').textContent;
    assert.waar(tekst.indexOf('A ') > -1, 'het gewone veld wordt gemeld');
    assert.onwaar(tekst.indexOf('B ') > -1, 'het veld in de uitgeschakelde sectie niet');
});

test('form_errors_show vindt een groep vinkjes naam[] bij de melding voor naam', () => {
    const w = maakPagina('<div class="form_errors"></div><form id="f"><input type="checkbox" name="rol[]" value="1" data-label="Rol">' +
        '<input type="checkbox" name="rol[]" value="2"></form>');
    const form = w.document.getElementById('f');
    w.form_errors_show(form, { rol: 'Kies er minstens één.' });
    assert.waar(w.document.querySelector('div.form_errors').textContent.indexOf('Rol: Kies er minstens één.') > -1);
    assert.gelijk(w.document.querySelector('div.form_errors li button') !== null, true, 'met een knop naar het veld');
});

test('HTML-required: form_valid neemt het over, met de naam uit het label en zonder browserballon', () => {
    const w = maakPagina('<div class="form_errors"></div><form id="f">' +
        '<label for="an">Achternaam</label><span> *</span><input id="an" name="achternaam" required>' +
        '<span id="g_kop">Geslacht</span><div role="radiogroup" aria-labelledby="g_kop"><input type="radio" name="g" value="v" required><label>Vrouw</label></div>' +
        '<input type="email" name="mail" aria-label="E-mailadres" value="geen-adres"></form>');
    const form = w.document.getElementById('f');
    w.form_init(form);
    assert.waar(form.noValidate, 'de browsercontrole staat uit');
    const ev = new w.Event('submit', { cancelable: true });
    form.dispatchEvent(ev);
    assert.waar(ev.defaultPrevented, 'versturen gaat niet door');
    const tekst = w.document.querySelector('div.form_errors').textContent;
    assert.waar(tekst.indexOf('Achternaam is niet ingevuld') > -1, 'naam uit <label for>: ' + tekst);
    assert.waar(tekst.indexOf('Geslacht is niet geselecteerd') > -1, 'naam van de groep, niet van het rondje');
    assert.waar(tekst.indexOf('E-mailadres is geen geldig email adres') > -1, 'type=email wordt gecontroleerd');
});

test('een formulier zonder required krijgt geen eigen submit-controle', () => {
    const w = maakPagina('<form id="f"><input name="q"></form>');
    const form = w.document.getElementById('f');
    w.form_init(form);
    assert.onwaar(form.noValidate, 'novalidate blijft zoals het was');
    assert.onwaar(!!form.formval_submit);
});

test('data-validation-type tijd en address doen wat ze zeggen', () => {
    const w = maakPagina('<div class="form_errors"></div><form id="f">' +
        '<input name="van" data-validation-type="tijd" data-label="Van" value="25:99">' +
        '<input name="adres" data-validation-type="address" data-label="Adres" value="Kerkstraat"></form>');
    const form = w.document.getElementById('f');
    w.form_valid(form);
    const tekst = w.document.querySelector('div.form_errors').textContent;
    assert.waar(tekst.indexOf('Van') > -1, 'een onmogelijke tijd wordt gemeld: ' + tekst);
    assert.waar(tekst.indexOf('Adres') > -1, 'een adres zonder huisnummer wordt gemeld');
});

test('een formulier in een dialoog meldt in de dialoog, niet achter de dialoog bovenaan het scherm', () => {
    const w = maakPagina('<div class="form_errors"></div><dialog open><form id="f"><input name="naam" data-required="J"></form></dialog>');
    const form = w.document.getElementById('f');
    w.form_valid(form);
    assert.gelijk(w.document.querySelector('body > div.form_errors').childNodes.length, 0, 'de plek bovenaan blijft leeg');
    assert.gelijk(form.firstChild.className, 'form_errors', 'de opsomming staat bovenin het formulier in de dialoog');
});
