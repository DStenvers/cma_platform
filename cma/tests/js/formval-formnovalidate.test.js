/**
 * Een formulier met HTML-required velden laat formval_nl.js valideren (novalidate + submit-listener). Een knop met
 * formnovalidate verstuurt dan toch zonder controle, zoals de browser dat zonder formval ook doet; een gewone knop wordt
 * nog steeds tegengehouden bij een leeg verplicht veld.
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const BRON = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'formval_nl.js'), 'utf8');

function pagina(body) {
    const dom = new JSDOM('<!doctype html><html><body>' + body + '</body></html>',
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/formulier.php' });
    const w = dom.window;
    w.libAlert = () => Promise.resolve();
    const s = w.document.createElement('script');
    s.textContent = BRON;
    w.document.body.appendChild(s);
    const f = w.document.getElementById('f');
    w.form_init(f);
    // Telt of het versturen doorging (de laatste listener ziet of een eerdere preventDefault deed).
    w.__verstuurd = 0;
    f.addEventListener('submit', (e) => { if (!e.defaultPrevented) { w.__verstuurd++; } e.preventDefault(); });
    return w;
}

const FORM = '<form id="f"><label for="t">Tekst</label><textarea id="t" name="t" required></textarea>'
    + '<button type="submit" id="gewoon">Reageren</button>'
    + '<button type="submit" id="zonder" formnovalidate>Nieuwe wens</button></form>';

suite('Formuliervalidatie: formnovalidate op de knop');

test('gewone knop met leeg verplicht veld: niet verstuurd, melding getoond', () => {
    const w = pagina(FORM);
    const f = w.document.getElementById('f');
    f.requestSubmit(w.document.getElementById('gewoon'));
    assert.gelijk(w.__verstuurd, 0);
    assert.waar(!!w.document.querySelector('.form_errors'), 'meldingsvlak');
});

test('knop met formnovalidate: verstuurd zonder melding', () => {
    const w = pagina(FORM);
    const f = w.document.getElementById('f');
    f.requestSubmit(w.document.getElementById('zonder'));
    assert.gelijk(w.__verstuurd, 1);
    assert.onwaar(!!w.document.querySelector('.form_errors'), 'geen meldingsvlak');
});

test('eerst een melding, dan formnovalidate: de melding verdwijnt', () => {
    const w = pagina(FORM);
    const f = w.document.getElementById('f');
    f.requestSubmit(w.document.getElementById('gewoon'));
    assert.waar(!!w.document.querySelector('.form_errors'), 'eerst een melding');
    f.requestSubmit(w.document.getElementById('zonder'));
    assert.gelijk(w.__verstuurd, 1);
    assert.onwaar(!!w.document.querySelector('.form_errors'), 'melding weg');
});
