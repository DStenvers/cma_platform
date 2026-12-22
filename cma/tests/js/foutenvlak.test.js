/**
 * Het vlak met de opsomming van wat in een formulier nog aandacht vraagt (div.form_errors).
 *
 * De validatie maakt het vlak zelf aan en haalt het weer weg: er staat niets voor klaar in de pagina. Het komt boven de rij
 * van het eerste invoerveld, over de volle breedte van het formulier: onder de uitleg en kopjes, boven label en veld. In een
 * tabel is dat een eigen rij over alle kolommen. Fouten van de server (een formulier dat met fetch bewaart) gaan via
 * form_errors_show() naar hetzelfde vlak.
 *
 * De test laadt de echte library/library.js en library/formval_nl.js in jsdom. jsdom heeft geen opmaak: "het eerste
 * zichtbare veld" is daar het eerste invoerveld.
 */

const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const LIB = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'library.js'), 'utf8');
const BRON = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'formval_nl.js'), 'utf8');

function maakPagina(body) {
    const dom = new JSDOM('<!doctype html><html><body>' + body + '</body></html>',
        { runScripts: 'dangerously', url: 'http://localhost/formulier.php' });
    for (const bron of [LIB, 'function lib_alertbox(){ window.__alert = true; }\n' + BRON]) {
        const s = dom.window.document.createElement('script');
        s.textContent = bron;
        dom.window.document.body.appendChild(s);
    }
    return dom.window;
}
const vlak = (w) => w.document.querySelector('div.form_errors');
const even = () => new Promise((r) => setTimeout(r, 20));   // het vlak wordt bijgewerkt na de andere controles van het veld

suite('Het foutenvlak: door de validatie gemaakt, boven de rij van het eerste invoerveld');

test('tabelformulier: een eigen rij over alle kolommen, vóór de rij van het eerste veld', () => {
    const w = maakPagina('<form id="f"><input type="hidden" name="id" value="1"><p class="uitleg">Uitleg</p><table>' +
        '<tr><td colspan="2"><h4>Kop</h4></td></tr>' +
        '<tr id="r1"><td><label for="n">Naam</label></td><td><input id="n" name="naam" data-required="J"></td></tr>' +
        '<tr><td>Plaats</td><td><input name="plaats" data-required="J"></td></tr></table></form>');
    assert.gelijk(vlak(w), null, 'vooraf staat er niets in de pagina');
    assert.onwaar(w.form_valid(w.document.getElementById('f')));
    const rij = vlak(w).parentNode.parentNode;
    assert.gelijk(rij.className, 'form_errors__rij');
    assert.gelijk(rij.nextElementSibling.id, 'r1', 'direct boven de rij van het eerste veld (onder de kop)');
    assert.gelijk(vlak(w).parentNode.colSpan, 2, 'over beide kolommen');
    assert.waar(vlak(w).textContent.indexOf('Naam is niet ingevuld') > -1 && vlak(w).textContent.indexOf('Plaats') > -1);
});

test('is alles in orde, dan gaat het vlak weg, met zijn rij', () => {
    const w = maakPagina('<form id="f"><table><tr><td>Naam</td><td><input name="naam" data-required="J"></td></tr></table></form>');
    const form = w.document.getElementById('f');
    w.form_valid(form);
    form.elements.naam.value = 'Jansen';
    assert.waar(w.form_valid(form));
    assert.gelijk(vlak(w), null, 'geen vlak meer');
    assert.gelijk(w.document.querySelectorAll('tr').length, 1, 'en de extra rij is weg');
});

test('los label en veld: vóór het label, onder de uitleg', () => {
    const w = maakPagina('<form id="f"><h3>Titel</h3><p id="uitleg">Uitleg</p><label for="n" id="lbl">Naam</label>' +
        '<input id="n" name="naam" required><label for="m">E-mail</label><input id="m" name="mail" type="email"></form>');
    const form = w.document.getElementById('f');
    w.form_init(form);   // zoals form_init_all bij het laden van de pagina
    form.dispatchEvent(new w.Event('submit', { cancelable: true }));
    assert.gelijk(vlak(w).previousElementSibling.id, 'uitleg');
    assert.gelijk(vlak(w).nextElementSibling.id, 'lbl');
});

test('een regel per blok: vóór het blok van het eerste veld', () => {
    const w = maakPagina('<form id="f"><div class="kop">Kop</div><div class="rij" id="eerste"><label>Naam <input name="naam" data-required="J"></label></div>' +
        '<div class="rij"><label>Plaats <input name="plaats"></label></div></form>');
    w.form_valid(w.document.getElementById('f'));
    assert.gelijk(vlak(w).nextElementSibling.id, 'eerste');
});

test('verborgen, uitgeschakelde en knopvelden tellen niet als eerste invoerveld', () => {
    const w = maakPagina('<form id="f"><input type="hidden" name="h"><fieldset disabled><p id="uit"><input name="x" data-required="J"></p></fieldset>' +
        '<div hidden><input name="y"></div><p id="echt"><input name="naam" data-required="J"></p><button type="submit">Ok</button></form>');
    w.form_valid(w.document.getElementById('f'));
    assert.gelijk(vlak(w).nextElementSibling.id, 'echt');
    assert.waar(vlak(w).textContent.indexOf('X') === -1, 'het uitgeschakelde veld wordt ook niet gemeld');
});

test('keuzegroep als eerste veld: het blok met de hele groep', () => {
    const w = maakPagina('<form id="f"><span id="g_kop">Geslacht</span><div role="radiogroup" aria-labelledby="g_kop" id="groep">' +
        '<input type="radio" name="g" value="v" required><label>Vrouw</label><input type="radio" name="g" value="m"><label>Man</label></div>' +
        '<p><input name="naam"></p></form>');
    const form = w.document.getElementById('f');
    w.form_init(form);   // zoals form_init_all bij het laden van de pagina
    form.dispatchEvent(new w.Event('submit', { cancelable: true }));
    assert.gelijk(vlak(w).nextElementSibling.id, 'groep');
    assert.waar(vlak(w).textContent.indexOf('Geslacht is niet geselecteerd') > -1, 'met de naam van de groep');
});

test('tijdens het eerste invullen verschijnt er niets', () => {
    const w = maakPagina('<form id="f"><p><input name="naam" data-required="J"></p></form>');
    const form = w.document.getElementById('f');
    w.form_init(form);
    form.elements.naam.dispatchEvent(new w.FocusEvent('blur'));
    assert.gelijk(vlak(w), null);
});

test('een hersteld veld: zijn regel verdwijnt, met de laatste regel het hele vlak', async () => {
    const w = maakPagina('<form id="f"><p><input name="naam" data-required="J"></p><p><input name="plaats" data-required="J"></p></form>');
    const form = w.document.getElementById('f');
    w.form_valid(form);
    form.elements.naam.value = 'Jansen';
    form.elements.naam.dispatchEvent(new w.FocusEvent('blur'));
    await even();
    assert.gelijk(Array.from(vlak(w).querySelectorAll('li')).map((li) => li.textContent).join('|'), 'Plaats is niet ingevuld', 'alleen wat nog fout is');
    assert.gelijk(vlak(w).querySelector('p').textContent, w.form_errors_kop(1), 'de kop in het enkelvoud');
    form.elements.naam.value = '';
    form.elements.naam.dispatchEvent(new w.FocusEvent('blur'));
    await even();
    assert.gelijk(vlak(w).querySelectorAll('li').length, 1, 'weer leeg: het veld rood, de regel pas bij versturen');
    assert.gelijk(form.elements.naam.getAttribute('aria-invalid'), 'true');
    form.elements.naam.value = 'Jansen'; form.elements.plaats.value = 'Utrecht';
    form.elements.naam.dispatchEvent(new w.FocusEvent('blur'));
    await even();
    form.elements.plaats.dispatchEvent(new w.FocusEvent('blur'));
    await even();
    assert.gelijk(vlak(w), null, 'alles hersteld: het vlak is weg, ook zonder versturen');
});

test('een eigen controle van het scherm die het veld bij focusout alsnog afkeurt: de regel blijft staan', async () => {
    const w = maakPagina('<form id="f"><p><input name="nr" value="12" data-label="Nummer"></p></form>');
    const form = w.document.getElementById('f'), veld = form.elements.nr;
    w.form_init(form);
    const keurAf = () => w.form_valid_add_error(veld, 'Nummer: te kort', 'te kort');
    keurAf(); w.form_errors_render(form);
    veld.addEventListener('focusout', keurAf);
    veld.dispatchEvent(new w.FocusEvent('blur'));
    veld.dispatchEvent(new w.FocusEvent('focusout', { bubbles: true }));
    await even();
    assert.gelijk(vlak(w) && vlak(w).querySelectorAll('li').length, 1, 'nog steeds fout, dus de regel staat er nog');
});

test('tijdens een muisklik blijft het vlak staan (anders mist de klik de knop), direct erna verdwijnt de regel', async () => {
    const w = maakPagina('<form id="f"><p><input name="naam" data-required="J"></p><p><input name="plaats" data-required="J"></p><button type="button" id="k">Ok</button></form>');
    const form = w.document.getElementById('f'), knop = w.document.getElementById('k');
    w.form_valid(form);
    form.elements.naam.value = 'Jansen';
    knop.dispatchEvent(new w.MouseEvent('mousedown', { bubbles: true }));
    form.elements.naam.dispatchEvent(new w.FocusEvent('blur'));
    assert.gelijk(vlak(w).querySelectorAll('li').length, 2, 'ingedrukt: nog niets verschoven');
    knop.dispatchEvent(new w.MouseEvent('mouseup', { bubbles: true }));
    assert.gelijk(vlak(w).querySelectorAll('li').length, 2, 'de klik zelf komt nog');
    await new Promise((r) => setTimeout(r, 20));
    assert.gelijk(vlak(w).querySelectorAll('li').length, 1, 'na de klik is de regel weg');
});

test('een andere fout in hetzelfde veld: zijn regel toont de nieuwe melding, geen oude ernaast', async () => {
    const w = maakPagina('<form id="f"><p><label for="m">E-mail</label><input id="m" name="mail" data-required="J" data-validation-type="email"></p>' +
        '<p><input name="plaats" data-required="J"></p></form>');
    const form = w.document.getElementById('f');
    w.form_valid(form);
    form.elements.mail.value = 'geen-adres';
    form.elements.mail.dispatchEvent(new w.FocusEvent('blur'));
    await even();
    const nu = Array.from(vlak(w).querySelectorAll('li')).map((li) => li.textContent);
    assert.waar(nu.length === 2 && nu[0].indexOf('geen geldig') > -1, 'de regel volgt het veld: ' + nu.join(' | '));
    assert.waar(vlak(w).querySelector('li button') !== null, 'nog steeds een knop naar het veld');
    assert.gelijk(form.elements.mail.getAttribute('aria-invalid'), 'true', 'het veld is wel gemarkeerd');
    w.form_valid(form);
    const regels = Array.from(vlak(w).querySelectorAll('li')).map((li) => li.textContent);
    assert.waar(regels.some((r) => r.indexOf('geen geldig') > -1), 'bij versturen de nieuwe melding');
    assert.onwaar(regels.some((r) => r.indexOf('niet ingevuld') > -1 && r.indexOf('E-mail') > -1), 'en niet meer de oude: ' + regels.join(' | '));
});

test('een e-mailadres met + of apostrof is geldig', () => {
    const w = maakPagina('<form id="f"><p><input name="mail" type="email" data-label="E-mail" value="naam+rino@example.org"></p>' +
        "<p><input name=\"mail2\" type=\"email\" data-label=\"E-mail 2\" value=\"o'brien@example.org\"></p></form>");
    assert.waar(w.form_valid(w.document.getElementById('f')), vlak(w) ? vlak(w).textContent : '');
});

test('form_errors_show: fouten van de server in hetzelfde vlak, als tekst; {} haalt het weg', () => {
    const w = maakPagina('<form id="f"><p><label for="m">E-mail</label><input id="m" name="email"></p></form>');
    const form = w.document.getElementById('f');
    w.form_errors_show(form, { email: 'Dit adres is al in gebruik bij <b>iemand</b> anders.', '': 'Het bewaren is niet gelukt.' });
    assert.waar(vlak(w).textContent.indexOf('E-mail: Dit adres is al in gebruik bij <b>iemand</b> anders.') > -1, 'veldnaam + melding, HTML niet uitgevoerd');
    assert.waar(vlak(w).textContent.indexOf('Het bewaren is niet gelukt.') > -1, 'een melding zonder veld staat er ook in');
    assert.gelijk(form.elements.email.getAttribute('aria-invalid'), 'true');
    w.form_errors_show(form, {});
    assert.gelijk(vlak(w), null);
    assert.waar(!form.elements.email.getAttribute('aria-invalid'));
});

test('form_errors_show vindt een groep vinkjes naam[] bij de melding voor naam', () => {
    const w = maakPagina('<form id="f"><input type="checkbox" name="rol[]" value="1" data-label="Rol"><input type="checkbox" name="rol[]" value="2"></form>');
    w.form_errors_show(w.document.getElementById('f'), { rol: 'Kies hoogstens twee rollen.' });
    assert.waar(vlak(w).textContent.indexOf('Rol: Kies hoogstens twee rollen.') > -1);
    assert.waar(vlak(w).querySelector('li button') !== null, 'met een knop naar het veld');
});

test('HTML-required: novalidate, form_valid bij versturen, type=email gecontroleerd', () => {
    const w = maakPagina('<form id="f"><p><label for="an">Achternaam</label> *<input id="an" name="achternaam" required></p>' +
        '<p><input type="email" name="mail" aria-label="E-mailadres" value="geen-adres"></p></form>');
    const form = w.document.getElementById('f');
    w.form_init(form);
    assert.waar(form.noValidate, 'de browsercontrole staat uit');
    const ev = new w.Event('submit', { cancelable: true });
    form.dispatchEvent(ev);
    assert.waar(ev.defaultPrevented, 'versturen gaat niet door');
    assert.waar(vlak(w).textContent.indexOf('Achternaam is niet ingevuld') > -1, 'naam uit <label for>: ' + vlak(w).textContent);
    assert.waar(vlak(w).textContent.indexOf('E-mailadres is geen geldig email adres') > -1);
});

test('een formulier zonder required krijgt geen eigen submit-controle', () => {
    const w = maakPagina('<form id="f"><input name="q"></form>');
    const form = w.document.getElementById('f');
    w.form_init(form);
    assert.onwaar(form.noValidate);
    assert.onwaar(!!form.formval_submit);
});

test('data-validation-type tijd en address doen wat ze zeggen', () => {
    // Tot 1.59.199 liet de validatie "25:99" bij tijd en "Kerkstraat" bij address door: tijd kende hij niet, en
    // case 'address', 'adres': is in JavaScript de komma-operator, dus alleen 'adres'.
    const w = maakPagina('<form id="f"><p><input name="van" data-validation-type="tijd" data-label="Van" value="25:99"></p>' +
        '<p><input name="adres" data-validation-type="address" data-label="Adres" value="Kerkstraat"></p></form>');
    w.form_valid(w.document.getElementById('f'));
    assert.waar(vlak(w).textContent.indexOf('Van') > -1, 'een onmogelijke tijd wordt gemeld');
    assert.waar(vlak(w).textContent.indexOf('Adres') > -1, 'een adres zonder huisnummer wordt gemeld');
});

test('form_errors_show: een melding die met de naam van het veld begint krijgt die naam niet nog eens ervoor', () => {
    const w = maakPagina('<form id="f"><p><label for="a">Achternaam</label><input id="a" name="achternaam"></p>' +
        '<p><label for="b">BIG-nummer</label><input id="b" name="big"></p></form>');
    w.form_errors_show(w.document.getElementById('f'), { achternaam: 'Achternaam is niet ingevuld.', big: 'Een BIG-nummer heeft 11 cijfers.' });
    const regels = Array.from(vlak(w).querySelectorAll('li')).map((li) => li.textContent);
    assert.gelijk(regels[0], 'Achternaam is niet ingevuld.');
    assert.gelijk(regels[1], 'BIG-nummer: Een BIG-nummer heeft 11 cijfers.');
    assert.gelijk(vlak(w).querySelector('li .libval__strong').textContent, 'Achternaam', 'de naam vet, zoals bij de standaardtekst');
});

test('de naam uit een label om het veld heen, zonder de tekst van het veld zelf', () => {
    const w = maakPagina('<form id="f"><label>Kolomnaam <input name="naam" data-required="J"></label>' +
        '<label>Soort kolom <select name="soort" data-required="J"><option value="">(kies)</option><option>Tekst</option></select></label></form>');
    w.form_valid(w.document.getElementById('f'));
    const regels = Array.from(vlak(w).querySelectorAll('li')).map((li) => li.textContent);
    assert.gelijk(JSON.stringify(regels), JSON.stringify(['Kolomnaam is niet ingevuld', 'Soort kolom is niet geselecteerd']));
});

test('twee meldingen op één veld (eigen controle én standaard): allebei in het vlak', () => {
    const w = maakPagina('<form id="f" data-validation="extra(form)"><p><label for="m">E-mail</label>' +
        '<input id="m" name="mail" data-validation-type="email" value="geen-adres"></p></form>');
    w.extra = (form) => w.form_valid_add_error(form.elements.mail, '<span class="libval__strong">E-mail</span> is al in gebruik', 'In gebruik');
    assert.onwaar(w.form_valid(w.document.getElementById('f')));
    const regels = Array.from(vlak(w).querySelectorAll('li')).map((li) => li.textContent);
    assert.gelijk(regels.length, 2, regels.join(' | '));
    assert.waar(regels[0].indexOf('geen geldig') > -1 && regels[1].indexOf('al in gebruik') > -1, regels.join(' | '));
});

test('form_errors_show: twee meldingen van de server voor één veld (een lijst) worden allebei getoond', () => {
    const w = maakPagina('<form id="f"><p><label for="n">Naam</label><input id="n" name="naam" value="x"></p>' +
        '<p><input name="plaats" data-label="Plaats" value="y"></p></form>');
    const form = w.document.getElementById('f');
    w.form_errors_show(form, { naam: ['Naam is te kort.', 'Naam bevat een cijfer.'], plaats: 'Plaats is onbekend.', '': 'Bewaren mislukt.' });
    const regels = Array.from(vlak(w).querySelectorAll('li')).map((li) => li.textContent);
    assert.gelijk(JSON.stringify(regels), JSON.stringify(['Naam is te kort.', 'Naam bevat een cijfer.', 'Plaats is onbekend.', 'Bewaren mislukt.']));
});

test('keuzegroep: een ander rondje kiezen haalt de regel van de groep weg', () => {
    const w = maakPagina('<form id="f"><p><input type="radio" name="soort" value="a" data-required="J" data-label="Soort">' +
        '<input type="radio" name="soort" value="b" data-required="J" data-label="Soort"></p><p><input name="naam" data-required="J"></p></form>');
    const form = w.document.getElementById('f');
    w.form_valid(form);
    const b = form.querySelectorAll('input[type=radio]')[1];
    b.checked = true;
    b.focus();
    b.dispatchEvent(new w.MouseEvent('click', { bubbles: true }));
    const lis = vlak(w).querySelectorAll('li');
    assert.gelijk(lis.length, 1);
    assert.waar(lis[0].textContent.indexOf('Soort') === -1, lis[0].textContent);
});

test('een fout in een ander tabblad van <cma-tabs>: dat tabblad gaat open', () => {
    const w = maakPagina('<form id="f"><cma-tabs id="t"><div slot="tab-0"><p><input name="a" value="x"></p></div>' +
        '<div slot="tab-1"><p><input name="b" data-required="J" data-label="B"></p></div></cma-tabs></form>');
    const tabs = w.document.getElementById('t');
    tabs.selectTab = (i) => { tabs.gekozen = i; };
    w.form_valid(w.document.getElementById('f'));
    assert.gelijk(tabs.gekozen, 1);
});

test('een e-mailadres staat na het verlaten van het veld en na versturen in kleine letters', () => {
    const w = maakPagina('<form id="f"><p><input type="email" name="a" value=""></p><p><input name="b" data-validation-type="email" value=" Jan.Jansen@Voorbeeld.NL "></p>' +
        '<p><input name="c" value="Jan Jansen"></p></form>');
    const form = w.document.getElementById('f');
    w.form_init(form);
    form.querySelector('[name=a]').value = 'Piet@Voorbeeld.nl';
    form.querySelector('[name=a]').dispatchEvent(new w.Event('blur'));
    assert.gelijk(form.querySelector('[name=a]').value, 'piet@voorbeeld.nl');
    assert.waar(w.form_valid(form));
    assert.gelijk(form.querySelector('[name=b]').value, 'jan.jansen@voorbeeld.nl');
    assert.gelijk(form.querySelector('[name=c]').value, 'Jan Jansen', 'een gewoon veld blijft zoals getypt');
});

test('velden buiten het formulier (form="…"): het vlak vóór de rij van het veld, niet boven de hele pagina, en maar één keer', () => {
    // Zoals het CMA-inlogscherm: het veld staat in een ander formulier en hoort via form= bij een leeg formulier onderaan.
    const w = maakPagina('<form id="login"><div id="kader"><p>Uitleg</p><div class="rij" id="rij"><label for="e">E-mailadres</label>' +
        '<input type="email" id="e" name="email" form="aanvraag" data-required="Y" value="geen-adres"></div>' +
        '<div class="acties"><button type="submit" form="aanvraag">Verstuur</button></div></div></form>' +
        '<form id="aanvraag"><input type="hidden" name="actie" value="aanvragen"></form>');
    const form = w.document.getElementById('aanvraag');
    assert.gelijk(w.form_valid(form), false);
    assert.gelijk(vlak(w) !== null && vlak(w).nextElementSibling && vlak(w).nextElementSibling.id, 'rij', 'vóór de rij van het veld');
    assert.waar(vlak(w).textContent.indexOf('geen geldig') > -1, vlak(w).textContent);
    w.form_valid(form);
    assert.gelijk(w.document.querySelectorAll('div.form_errors').length, 1, 'opnieuw versturen: hetzelfde vlak, geen tweede');
    w.document.getElementById('e').value = 'jan@voorbeeld.nl';
    assert.gelijk(w.form_valid(form), true);
    assert.gelijk(vlak(w), null, 'in orde: het vlak is weg');
});
