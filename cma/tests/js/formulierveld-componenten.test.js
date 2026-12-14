/**
 * Formuliervelden van de componenten (tools en storybook: lib-field met lib-combo, lib-switch met de tekst ernaast).
 *
 * - lib-combo is een formulierveld (formAssociated): elke waardewijziging gaat via ElementInternals.setFormValue() naar
 *   het formulier, bij multiple als één kommalijst, leeg als null (niet mee). Het type is "lib-combo", niet
 *   "select-one": buildChangelog() leest bij een select .options, die een combo niet heeft. Een formulier-reset zet het
 *   value-attribuut terug.
 * - form_valid_field() (formval_nl.js) meldt een lege verplichte lib-combo als "… is niet geselecteerd".
 * - lib-radio-group heeft type "lib-radio-group" (zonder type sloeg form_valid_field() de verplichte controle over) en meldt
 *   leeg ook "… is niet geselecteerd"; focus() komt op de gekozen of de eerste keuze.
 * - lib-field om een bestaande control (select, lib-combo, input, textarea): de control blijft hetzelfde element met
 *   hetzelfde id, krijgt een <label for>, en helper/error/label wijzigen zonder dat de control opnieuw gemaakt wordt.
 * - lib-switch gaat om bij een klik op zijn <label> (de tekst ernaast), één keer, ook bij een klik op de schakelaar.
 *
 * jsdom kent geen formulierkoppeling (geen setFormValue, geen custom elements in form.elements): die wordt hier
 * nagebootst; dat de browser de waarde echt in new FormData(form) zet is in Chrome nagekeken (storybook lib-combo,
 * "In een formulier").
 *
 * Run: node tests/js/run.js formulierveld-componenten
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const LIB = path.join(__dirname, '..', '..', '..', 'library');
const WC = path.join(LIB, 'webcomponents');

function pagina(html) {
    const dom = new JSDOM(`<!doctype html><html><body>${html}</body></html>`,
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/cma/tools/storybook.php' });
    const { window } = dom;
    const doc = window.document;
    // ElementInternals met formulierkoppeling nabootsen (zie boven)
    window.HTMLElement.prototype.attachInternals = function () {
        const el = this;
        return {
            setFormValue(v) { el.__formValue = v; el.__formValueGezet = (el.__formValueGezet || 0) + 1; },
            get form() { return el.closest('form'); },
            labels: [],
        };
    };
    const s = doc.createElement('script');
    s.textContent = 'var cmaLog = { log() {}, warn() {}, error() {} };\n'
        + ['lib-combo.js', 'lib-field.js', 'lib-switch.js', 'lib-radio-group.js'].map((f) => fs.readFileSync(path.join(WC, f), 'utf8')).join('\n;\n')
        + '\n;\n' + fs.readFileSync(path.join(LIB, 'formval_nl.js'), 'utf8');
    doc.body.appendChild(s);
    // lib-field bouwt pas na DOMContentLoaded als het document nog laadt (zoals bij een pagina die nog binnenkomt)
    const klaar = doc.readyState === 'loading'
        ? new Promise((r) => doc.addEventListener('DOMContentLoaded', r, { once: true }))
        : Promise.resolve();
    return klaar.then(() => ({ window, doc }));
}

suite('lib-combo als formulierveld');

test('formAssociated, type lib-combo, naam en formulier', async () => {
    const { doc } = await pagina('<form id="f"><lib-combo name="land"><option value="nl">Nederland</option></lib-combo></form>');
    const c = doc.querySelector('lib-combo');
    assert.waar(c.constructor.formAssociated === true, 'static formAssociated');
    assert.gelijk(c.type, 'lib-combo');
    assert.gelijk(c.name, 'land');
    assert.gelijk(c.form, doc.getElementById('f'));
});

test('elke waardewijziging gaat naar het formulier; leeg is null', async () => {
    const { doc } = await pagina('<form><lib-combo name="land"><option value="nl">Nederland</option><option value="be">België</option></lib-combo></form>');
    const c = doc.querySelector('lib-combo');
    c.value = 'be';
    assert.gelijk(c.__formValue, 'be');
    c.value = '';
    assert.gelijk(c.__formValue, null, 'een lege keuze gaat niet mee');
});

test('multiple: één kommalijst, zoals de CMA hem post', async () => {
    const { doc } = await pagina('<form><lib-combo name="doelgroep" multiple></lib-combo></form>');
    const c = doc.querySelector('lib-combo');
    c.setOptions([{ value: '5', label: 'A' }, { value: '8', label: 'B' }]);
    c.value = ['5', '8'];
    assert.gelijk(c.__formValue, '5,8');
});

test('formulier-reset zet het value-attribuut terug', async () => {
    const { doc } = await pagina('<form><lib-combo name="land" value="nl"><option value="nl">Nederland</option><option value="be">België</option></lib-combo></form>');
    const c = doc.querySelector('lib-combo');
    c.value = 'be';
    c.formResetCallback();
    assert.gelijk(c.value, 'nl');
    assert.gelijk(c.__formValue, 'nl');
});

test('focus() komt op de keuzelijst zelf (form_valid zet de focus op het eerste foute veld)', async () => {
    const { doc } = await pagina('<form><lib-combo name="land"><option value="nl">Nederland</option></lib-combo></form>');
    const c = doc.querySelector('lib-combo');
    c.focus();
    assert.gelijk(c.shadowRoot.activeElement, c.shadowRoot.querySelector('.combo-display'));
});

test('form_valid_field: een lege verplichte keuzelijst "is niet geselecteerd", met de naam uit data-label', async () => {
    const { window, doc } = await pagina('<form><lib-combo name="land" data-required="J" data-label="Land"><option value="nl">Nederland</option></lib-combo></form>');
    const c = doc.querySelector('lib-combo');
    window.form_valid_field(c);
    assert.waar(/Land<\/span> is niet geselecteerd/.test(c.getAttribute('data-error')), c.getAttribute('data-error'));
    assert.gelijk(c.getAttribute('aria-invalid'), 'true');
    c.value = 'nl';
    window.form_valid_field(c);
    assert.gelijk(c.getAttribute('data-error'), '');
});

suite('lib-radio-group als formulierveld');

test('form_valid_field: een lege verplichte keuzegroep "is niet geselecteerd"; gekozen is goed', async () => {
    const { window, doc } = await pagina('<form><lib-radio-group name="uren" data-required="J" data-label="Uren" options="16:16|20:20"></lib-radio-group></form>');
    const g = doc.querySelector('lib-radio-group');
    assert.gelijk(g.type, 'lib-radio-group');
    assert.gelijk(g.name, 'uren');
    window.form_valid_field(g);
    assert.waar(/Uren<\/span> is niet geselecteerd/.test(g.getAttribute('data-error')), g.getAttribute('data-error'));
    g.value = '20';
    window.form_valid_field(g);
    assert.gelijk(g.getAttribute('data-error'), '');
});

test('focus() komt op de gekozen keuze, zonder keuze op de eerste', async () => {
    const { doc } = await pagina('<form><lib-radio-group name="a" options="1:Een|2:Twee"></lib-radio-group><lib-radio-group name="b" value="2" options="1:Een|2:Twee"></lib-radio-group></form>');
    const [a, b] = doc.querySelectorAll('lib-radio-group');
    a.focus();
    assert.gelijk(doc.activeElement.getAttribute('data-value'), '1');
    b.focus();
    assert.gelijk(doc.activeElement.getAttribute('data-value'), '2');
});

suite('lib-field om een bestaande control');

test('lib-combo: hetzelfde element en id, label for, label altijd op de rand (lib-field--keuze)', async () => {
    const { doc } = await pagina('<lib-field label="Tabel" helper="Typ om te zoeken"><lib-combo id="table" placeholder="Kies"></lib-combo></lib-field>');
    const veld = doc.querySelector('lib-field');
    const c = doc.getElementById('table');
    assert.gelijk(c.parentElement.className, 'lib-field__inner');
    assert.waar(c.classList.contains('lib-field__control'));
    assert.waar(veld.classList.contains('lib-field--keuze'));
    const label = veld.querySelector('label.lib-field__label');
    assert.gelijk(label.htmlFor, 'table');
    assert.gelijk(label.textContent, 'Tabel');
    assert.gelijk(veld.querySelector('.lib-field__helper').textContent, 'Typ om te zoeken');
});

test('select zonder id krijgt er een; value loopt via de select', async () => {
    const { doc } = await pagina('<lib-field label="Database"><select name="db"><option value="1">data</option><option value="2">users</option></select></lib-field>');
    const veld = doc.querySelector('lib-field');
    const sel = doc.querySelector('select');
    assert.waar(sel.id !== '', 'id gezet');
    assert.gelijk(veld.querySelector('label').htmlFor, sel.id);
    veld.value = '2';
    assert.gelijk(sel.value, '2');
    assert.gelijk(veld.value, '2');
    assert.gelijk(veld.name, 'db');
});

test('textarea: houdt zijn id en inhoud, krijgt de lege placeholder voor het zwevende label', async () => {
    const { doc } = await pagina('<lib-field label="SQL"><textarea id="query" name="query">SELECT 1</textarea></lib-field>');
    const ta = doc.getElementById('query');
    assert.gelijk(ta.value, 'SELECT 1');
    assert.gelijk(ta.getAttribute('placeholder'), ' ');
    assert.onwaar(doc.querySelector('lib-field').classList.contains('lib-field--keuze'), 'tekst zweeft pas bij inhoud');
    assert.gelijk(ta.nextElementSibling.className, 'lib-field__label', 'label direct na de control (CSS: control + label)');
});

test('error, helper en label wijzigen zonder de control opnieuw te maken', async () => {
    const { doc } = await pagina('<lib-field label="Tabel"><lib-combo id="table"></lib-combo></lib-field>');
    const veld = doc.querySelector('lib-field');
    const c = doc.getElementById('table');
    veld.setAttribute('error', 'Kies een tabel uit de lijst');
    veld.setAttribute('label', 'Tabel of view');
    assert.gelijk(doc.getElementById('table'), c, 'zelfde element');
    assert.waar(veld.classList.contains('has-error'));
    assert.gelijk(veld.querySelector('.lib-field__error').textContent, 'Kies een tabel uit de lijst');
    assert.gelijk(veld.querySelector('.lib-field__label').textContent, 'Tabel of view');
    veld.removeAttribute('error');
    assert.gelijk(veld.querySelector('.lib-field__error'), null);
    veld.setAttribute('disabled', '');
    assert.waar(c.hasAttribute('disabled'), 'disabled gaat naar de control');
});

test('zonder control erin maakt lib-field zijn eigen invoerveld (zoals altijd)', async () => {
    const { doc } = await pagina('<lib-field label="Naam" name="naam" value="Jan"></lib-field>');
    const inp = doc.querySelector('lib-field input.lib-field__control');
    assert.waar(!!inp);
    assert.gelijk(inp.name, 'naam');
    assert.gelijk(doc.querySelector('lib-field').value, 'Jan');
});

suite('lib-switch met de tekst ernaast');

test('een klik op de tekst (label) zet hem om, een klik op de schakelaar ook, en nooit twee keer', async () => {
    const { doc } = await pagina('<label class="lib-switch-label"><lib-switch id="s"></lib-switch> Kopiëren toegestaan</label>');
    const sw = doc.getElementById('s');
    // jsdom heeft geen labelactivering voor custom elements: die stuurt de klik naar het element zelf
    sw.click();
    assert.gelijk(sw.checked, true, 'klik op het element (via het label)');
    sw.querySelector('.lib-switch').click();
    assert.gelijk(sw.checked, false, 'klik op de schakelaar: één keer om');
});

test('disabled: een klik op de tekst doet niets', async () => {
    const { doc } = await pagina('<label><lib-switch id="s" disabled></lib-switch> Tekst</label>');
    const sw = doc.getElementById('s');
    sw.click();
    assert.gelijk(sw.checked, false);
});
