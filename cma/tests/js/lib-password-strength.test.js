/**
 * lib-password-strength: de sterkte van een nieuw wachtwoord onder het veld, met een minimum om door te gaan.
 *
 * Bewezen in jsdom met de echte library/webcomponents/lib-password-strength.js en library/formval_nl.js:
 * - de sterkte van de voorbeelden in cma/tests/fixtures/wachtwoordsterkte.json, dezelfde die WachtwoordSterkteTest (PHP) narekent;
 * - de balk en de tekst volgen het typen, een leeg veld toont niets;
 * - onder het minimum houdt het formulier tegen: form_valid() meldt het in het foutvlak, en zonder formval de browser (setCustomValidity);
 * - min= kiest het minimum (standaard matig), een onbekende waarde telt als matig.
 *
 * Run: node tests/js/run.js lib-password-strength
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const ROOT = path.join(__dirname, '..', '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'library', 'webcomponents', 'lib-password-strength.js'), 'utf8');
const LIB = fs.readFileSync(path.join(ROOT, 'library', 'library.js'), 'utf8');
const FORMVAL = fs.readFileSync(path.join(ROOT, 'library', 'formval_nl.js'), 'utf8');
const CSS = fs.readFileSync(path.join(ROOT, 'library', 'css', 'lib-components.css'), 'utf8');
const VOORBEELDEN = JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'fixtures', 'wachtwoordsterkte.json'), 'utf8')).voorbeelden;

function pagina(html, metFormval) {
    const dom = new JSDOM('<!doctype html><body>' + html + '</body>', { runScripts: 'dangerously', url: 'http://localhost/wachtwoord.php' });
    const w = dom.window;
    const bronnen = metFormval ? [LIB, 'function lib_alertbox(){}\n' + FORMVAL, SRC] : [SRC];
    for (const bron of bronnen) {
        const s = w.document.createElement('script');
        s.textContent = bron;
        w.document.body.appendChild(s);
    }
    return w;
}
function typ(w, veld, tekst) {
    veld.value = tekst;
    veld.dispatchEvent(new w.Event('input', { bubbles: true }));
}
const FORM = '<form id="f"><label for="nieuw">Nieuw wachtwoord</label><input type="password" id="nieuw" name="nieuw" data-required="J">'
    + '<lib-password-strength for="nieuw"></lib-password-strength></form>';

suite('lib-password-strength: sterkte, balk en het minimum om door te gaan');

test('de sterkte van de voorbeelden is gelijk aan die van de server (fixtures/wachtwoordsterkte.json)', () => {
    const w = pagina('', false);
    assert.waar(VOORBEELDEN.length > 15, 'de voorbeelden ontbreken');
    for (const [wachtwoord, verwacht] of VOORBEELDEN) {
        assert.gelijk(w.LibPasswordStrength.niveau(wachtwoord), verwacht, 'sterkte van "' + wachtwoord + '"');
    }
});

test('de balk en de tekst volgen het typen; een leeg veld toont niets', () => {
    const w = pagina(FORM, false);
    const el = w.document.querySelector('lib-password-strength');
    const veld = w.document.getElementById('nieuw');
    assert.gelijk(el.querySelectorAll('.lib-password-strength__balk > sterkte-stuk').length, 4, 'vier stukken');
    // Geen div of span: site-CSS als "td.GenTD div span {min-height:22px}" raakt de balk dan niet.
    assert.gelijk(el.querySelectorAll('div, span').length, 0, 'eigen tags');
    assert.gelijk(el.getAttribute('data-niveau'), null, 'leeg: geen niveau');
    assert.gelijk(el.querySelector('.lib-password-strength__tekst').textContent, '', 'leeg: geen tekst');
    typ(w, veld, 'a');
    assert.gelijk(el.getAttribute('data-niveau'), 'weak');
    assert.gelijk(el.getAttribute('data-voldoet'), 'nee');
    assert.waar(/^Sterkte: zwak\. Minimaal matig/.test(el.querySelector('.lib-password-strength__tekst').textContent), 'tekst bij zwak');
    typ(w, veld, 'Zonnebloem7');
    assert.gelijk(el.getAttribute('data-niveau'), 'strong');
    assert.gelijk(el.getAttribute('data-voldoet'), 'ja');
    assert.gelijk(el.querySelector('.lib-password-strength__tekst').textContent, 'Sterkte: sterk');
    typ(w, veld, '');
    assert.gelijk(el.getAttribute('data-niveau'), null, 'weer leeg');
});

test('zonder formval houdt de browser een te zwak wachtwoord tegen (setCustomValidity)', () => {
    const w = pagina(FORM, false);
    const veld = w.document.getElementById('nieuw');
    typ(w, veld, 'a');
    assert.gelijk(veld.validationMessage, 'Te zwak: minimaal matig', 'kort: wat helpt, staat onder de balk');
    assert.gelijk(w.document.getElementById('f').checkValidity(), false);
    typ(w, veld, 'kat8hond');
    assert.gelijk(veld.validationMessage, '');
    assert.gelijk(w.document.getElementById('f').checkValidity(), true);
    typ(w, veld, '');
    assert.gelijk(w.document.querySelector('lib-password-strength').melding, '', 'leeg: geen melding (verplicht is een andere controle)');
});

test('form_valid() meldt een te zwak wachtwoord in het foutvlak en laat een goed wachtwoord door', () => {
    const w = pagina(FORM, true);
    const form = w.document.getElementById('f');
    const veld = w.document.getElementById('nieuw');
    // Met formval geen controle van de browser: die kwam vóór form_valid() en zijn foutvlak (zonder novalidate werd onsubmit nooit bereikt).
    typ(w, veld, 'a');
    assert.gelijk(veld.validationMessage, '', 'geen browsercontrole naast formval');
    assert.gelijk(form.checkValidity(), true);
    assert.waar(w.document.querySelector('lib-password-strength').melding.indexOf('Te zwak: minimaal matig') === 0, 'melding voor een eigen controle');
    assert.gelijk(veld.getAttribute('data-validation-type'), 'password', 'de component zet de soort controle');
    assert.gelijk(veld.getAttribute('data-password-min'), 'medium');
    typ(w, veld, 'a');
    assert.gelijk(w.form_valid(form), false, 'te zwak gaat niet door');
    const vlak = w.document.querySelector('div.form_errors');
    assert.waar(vlak && /Nieuw wachtwoord\s*<\/span>\s*is te zwak: minimaal matig/.test(vlak.innerHTML), 'melding in het vlak: ' + (vlak && vlak.innerHTML));
    typ(w, veld, 'kat8hond');
    assert.gelijk(w.form_valid(form), true, 'matig gaat door');
    assert.gelijk(w.document.querySelector('lib-password-strength').melding, '', 'geen melding als het minimum gehaald is');
});

test('min= kiest het minimum; een onbekende waarde telt als matig', () => {
    const w = pagina('<form id="f"><input type="password" id="nieuw" name="nieuw"><lib-password-strength for="nieuw" min="strong"></lib-password-strength></form>', false);
    const el = w.document.querySelector('lib-password-strength');
    const veld = w.document.getElementById('nieuw');
    typ(w, veld, 'kat8hond');
    assert.gelijk(el.getAttribute('data-voldoet'), 'nee', 'matig haalt sterk niet');
    assert.gelijk(veld.getAttribute('data-password-min'), 'strong');
    el.setAttribute('min', 'onzin');
    assert.gelijk(el.min, 'medium');
    assert.gelijk(veld.getAttribute('data-password-min'), 'medium');
    assert.gelijk(el.getAttribute('data-voldoet'), 'ja', 'na het wisselen opnieuw beoordeeld');
    el.setAttribute('min', 'weak');
    typ(w, veld, 'a');
    assert.gelijk(el.getAttribute('data-voldoet'), 'ja', 'zwak = geen eis');
});

test('een veld dat na de component in de pagina staat, wordt ook gekoppeld', () => {
    const w = pagina('<form id="f"><lib-password-strength for="later"></lib-password-strength><input type="password" id="later" name="later"></form>', false);
    // In dit document staat het veld al bij het definiëren; de component koppelt bij connectedCallback.
    const veld = w.document.getElementById('later');
    typ(w, veld, 'a');
    assert.gelijk(w.document.querySelector('lib-password-strength').getAttribute('data-niveau'), 'weak');
});

test('zonder for: het wachtwoordveld vlak ervoor (het gebruikersformulier van de CMA, met het oogje ertussen)', () => {
    const w = pagina('<form id="f"><input type="text" name="naam"><input type="password" name="userPassword" data-label="Wachtwoord">'
        + '<span class="pwd_view"></span><lib-password-strength min="medium"></lib-password-strength></form>', true);
    const veld = w.document.querySelector('input[name="userPassword"]');
    assert.gelijk(veld.getAttribute('data-validation-type'), 'password', 'het wachtwoordveld, niet het naamveld');
    assert.gelijk(w.document.querySelector('input[name="naam"]').getAttribute('data-validation-type'), null);
    typ(w, veld, 'a');
    // Zoals de formuliercontroller van de CMA bewaart: form_valid_field op elk veld met data-validation-type.
    assert.gelijk(w.form_valid_field(veld), false, 'te zwak');
    assert.gelijk(veld.getAttribute('data-error-short'), 'Te zwak: minimaal matig');
    typ(w, veld, 'kat8hond');
    assert.gelijk(w.form_valid_field(veld), true, 'matig gaat door');
});

test('opmaak in lib-components.css: balk met vier stukken, kleur per niveau, vaste regel voor de tekst', () => {
    assert.waar(CSS.indexOf('lib-password-strength .lib-password-strength__balk {') > -1);
    assert.waar(CSS.indexOf('.lib-password-strength__balk > sterkte-stuk {') > -1 && !/lib-password-strength__balk span/.test(CSS), 'de stukken zijn eigen tags');
    assert.waar(/\.lib-password-strength__tekst \{\s*display: block;/.test(CSS), 'de tekst staat onder de balk');
    assert.waar(/grid-template-columns: repeat\(4, 1fr\)/.test(CSS));
    assert.waar(CSS.indexOf('lib-password-strength[data-niveau="weak"]') > -1 && CSS.indexOf('var(--lib-password-strength-zwak, var(--color-error') > -1);
    assert.waar(CSS.indexOf('var(--lib-password-strength-matig, var(--color-warning') > -1, 'matig');
    assert.waar(CSS.indexOf('lib-password-strength[data-niveau="very-strong"]') > -1 && CSS.indexOf('var(--lib-password-strength-sterk, var(--color-success') > -1);
    assert.waar(/\.lib-password-strength__tekst \{[^}]*min-height/.test(CSS), 'de tekst verspringt niet');
    assert.waar(/lib-password-strength \{[^}]*max-width: var\(--lib-password-strength-breedte, none\)/.test(CSS), 'even breed als het veld');
    assert.waar(SRC.indexOf("setProperty('--lib-password-strength-breedte'") > -1 && SRC.indexOf('new ResizeObserver') > -1, 'de breedte volgt het veld');
});
