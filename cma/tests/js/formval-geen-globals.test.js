/**
 * De validatie (library/formval_nl.js) laat geen eigen hulpvariabelen achter op window. Dat gebeurde met objfield, strfieldname,
 * sNiceField en pClassname, waarna een ander script met dezelfde naam een verkeerde waarde las.
 *
 * Run: node tests/js/run.js formval-geen-globals
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const lees = (naam) => fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', naam), 'utf8');

suite('form_valid laat niets achter op window');

test('een formulier met alle soorten controles, met en zonder fouten', () => {
    const veld = (naam, soort, waarde) => '<input name="' + naam + '" data-label="' + naam + '" data-validation-type="' + soort + '" value="' + waarde + '">';
    const dom = new JSDOM('<!doctype html><html><body><form id="f"><input name="leeg" data-label="Leeg" data-required="J">'
        + '<input type="checkbox" name="akkoord" data-label="Akkoord" data-required="J">'
        + '<input type="radio" name="keuze" data-label="Keuze" data-required="J"><input type="radio" name="keuze">'
        + veld('mail', 'email', 'x') + veld('datum', 'datum', 'x') + veld('getal', 'number', 'x') + veld('tijd', 'time', '99:99')
        + veld('postcode', 'postcode', 'x') + '<input name="vol" value="ja" data-required="J"></form></body></html>',
        { runScripts: 'dangerously', url: 'http://localhost/formulier.php' });
    const w = dom.window;
    ['library.js', 'formval_nl.js'].forEach((naam) => {
        const s = w.document.createElement('script');
        s.textContent = lees(naam);
        w.document.body.appendChild(s);
    });
    const voor = new Set(Object.getOwnPropertyNames(w));
    assert.gelijk(w.form_valid(w.document.getElementById('f')), false, 'het formulier is ongeldig');
    const erbij = Object.getOwnPropertyNames(w).filter((k) => !voor.has(k) && /^[a-z]/i.test(k));
    assert.gelijk(erbij.join(', '), '', 'nieuwe variabelen op window');
    assert.waar(/Leeg/.test(w.document.body.textContent) && /Akkoord/.test(w.document.body.textContent), 'de meldingen noemen het veld');
});
