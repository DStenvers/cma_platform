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

function maakPagina(body) {
    const dom = new JSDOM('<!doctype html><html><body>' + body + '</body></html>',
        { runScripts: 'dangerously', url: 'http://localhost/formulier.php' });
    const s = dom.window.document.createElement('script');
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
