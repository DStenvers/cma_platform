/**
 * De kop boven de fouten van de formuliervalidatie (formval_nl.js) volgt het aantal velden: bij één veld
 * "Het volgende veld behoeft nog aandacht:", bij meer "De volgende velden behoeven nog aandacht:". Dat geldt voor het
 * meldingsvlak (form_errors_render) en voor de terugval-melding zonder formulier (form_valid_report).
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const BRON = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'formval_nl.js'), 'utf8');
const ENKEL = 'Het volgende veld behoeft nog aandacht:';
const MEER = 'De volgende velden behoeven nog aandacht:';

function pagina(body) {
    const dom = new JSDOM('<!doctype html><html><body>' + body + '</body></html>',
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/formulier.php' });
    const w = dom.window;
    w.__meldingen = [];
    w.libAlert = (tekst, opties) => { w.__meldingen.push({ tekst, opties }); return Promise.resolve(); };
    const s = w.document.createElement('script');
    s.textContent = BRON;
    w.document.body.appendChild(s);
    return w;
}
const kop = (w) => { const k = w.document.querySelector('.form_errors__intro'); return k ? k.textContent : ''; };

suite('Formuliervalidatie: kop in enkel- of meervoud');

test('één leeg verplicht veld: enkelvoud', () => {
    const w = pagina('<form id="f"><label for="a">Naam</label><input id="a" name="a" data-required="J"></form>');
    assert.onwaar(w.form_valid(w.document.getElementById('f')));
    assert.gelijk(kop(w), ENKEL);
});

test('twee lege verplichte velden: meervoud', () => {
    const w = pagina('<form id="f"><label for="a">Naam</label><input id="a" name="a" data-required="J">'
        + '<label for="b">Plaats</label><input id="b" name="b" data-required="J"></form>');
    assert.onwaar(w.form_valid(w.document.getElementById('f')));
    assert.gelijk(kop(w), MEER);
});

test('één veld met twee meldingen blijft enkelvoud', () => {
    const w = pagina('<form id="f"><label for="a">Naam</label><input id="a" name="a"></form>');
    const f = w.document.getElementById('f');
    w.form_errors_show(f, { a: ['Naam is te kort', 'Naam bevat een cijfer'] });
    assert.gelijk(kop(w), ENKEL);
    assert.gelijk(w.document.querySelectorAll('.form_errors li').length, 2);
});

test('na herstel van één van twee velden wordt de kop enkelvoud', () => {
    const w = pagina('<form id="f"><label for="a">Naam</label><input id="a" name="a" data-required="J">'
        + '<label for="b">Plaats</label><input id="b" name="b" data-required="J"></form>');
    const f = w.document.getElementById('f');
    w.form_valid(f);
    w.document.getElementById('a').value = 'Jan';
    w.form_valid(f);
    assert.gelijk(kop(w), ENKEL);
});

test('terugval zonder formulier: dezelfde kop, enkelvoud bij één fout', () => {
    const w = pagina('');
    w.form_valid_report(' - Naam is niet ingevuld<br/>', 'Opslaan');
    assert.waar(w.__meldingen[0].tekst.indexOf(ENKEL) === 0, w.__meldingen[0].tekst);
});

test('terugval zonder formulier: meervoud bij twee fouten', () => {
    const w = pagina('');
    w.form_valid_report(' - Naam is niet ingevuld<br/> - Plaats is niet ingevuld<br/>', 'Opslaan');
    assert.waar(w.__meldingen[0].tekst.indexOf(MEER) === 0, w.__meldingen[0].tekst);
});

test('terugval zonder libAlert: dezelfde kop in de browsermelding', () => {
    const w = pagina('');
    delete w.libAlert;
    let tekst = '';
    w.modal_alert = (t) => { tekst = t; };
    w.form_valid_report(' - Naam is niet ingevuld<br/>', 'Opslaan');
    assert.waar(tekst.indexOf(ENKEL) === 0 && tekst.indexOf('<') === -1, tekst);
});
