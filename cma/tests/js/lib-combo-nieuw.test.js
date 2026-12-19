/**
 * lib-combo met allow-new: wat de gebruiker typt en nergens in staat, is als nieuwe waarde te kiezen.
 *
 * - Een zoekterm zonder exacte treffer geeft als laatste keuze "<allow-new>: <getypte tekst>"; een exacte treffer (hoofdletters
 *   tellen niet) of een lege zoekterm geeft hem niet. Zonder allow-new nooit.
 * - Kiezen maakt de waarde "new:" + de getypte tekst, toont alleen de getypte tekst, en gaat zo mee met het formulier.
 * - Met ajax-url staat de keuze onder de zoekresultaten van de server.
 *
 * Enter na het typen kiest de eerste keuze (de treffer of de nieuwe waarde), ook als de zoekresultaten nog onderweg waren.
 *
 * Ook: opties die de parser pas na de eerste tik aanlevert (combo gedefinieerd vóór zijn markup), worden alsnog opgepikt.
 *
 * Run: node tests/js/run.js lib-combo-nieuw
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const WC = path.join(__dirname, '..', '..', '..', 'library', 'webcomponents');

function pagina(html, fetchAntwoord) {
    const dom = new JSDOM(`<!doctype html><html><body>${html}</body></html>`,
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/' });
    const { window } = dom;
    const doc = window.document;
    window.Element.prototype.scrollIntoView = function () {};   // jsdom kent het niet; de combo houdt de aangewezen keuze in beeld
    if (fetchAntwoord) {
        window.fetch = () => Promise.resolve({ json: () => Promise.resolve(fetchAntwoord) });
    }
    const s = doc.createElement('script');
    s.textContent = 'var cmaLog = { log() {}, warn() {}, error() {} };\n'
        + ['lib-shared-styles.js', 'lib-combo.js'].map((f) => fs.readFileSync(path.join(WC, f), 'utf8')).join('\n;\n');
    doc.body.appendChild(s);
    return Promise.resolve({ window, doc });
}

const wacht = (ms) => new Promise((r) => setTimeout(r, ms));

/** Typt in het zoekveld van de combo en wacht tot de (lokale of ajax-)lijst bijgewerkt is. */
async function typ(window, combo, tekst, ms) {
    if (!combo._isOpen) combo.shadowRoot.querySelector('.combo-display').click();
    const input = combo.shadowRoot.querySelector('.combo-search input');
    input.value = tekst;
    input.dispatchEvent(new window.Event('input', { bubbles: true }));
    if (ms !== 0) await wacht(ms || 80);   // 0: meteen verder, terwijl het zoeken nog onderweg is
    return [...combo.shadowRoot.querySelectorAll('.combo-option')].map((o) => o.textContent.trim());
}

suite('lib-combo: allow-new');

const OPTIES = '<option value="1">Jan Jansen</option><option value="2">Piet Pieters</option>';

test('een nieuwe naam is als laatste keuze te kiezen; waarde new:<tekst>, getoond als de tekst, mee met het formulier', async () => {
    const { window, doc } = await pagina(`<form><lib-combo name="wb" allow-new="Nieuwe werkbegeleider">${OPTIES}</lib-combo></form>`);
    const combo = doc.querySelector('lib-combo');
    const keuzes = await typ(window, combo, 'Jan de Vries');
    assert.gelijk(keuzes.join('|'), 'Nieuwe werkbegeleider: Jan de Vries', 'alleen de nieuwe keuze');
    let gemeld = null;
    combo.addEventListener('change', (e) => { gemeld = e.detail.value; });
    combo.shadowRoot.querySelector('.combo-option').click();
    assert.gelijk(combo.value, 'new:Jan de Vries', 'waarde');
    assert.gelijk(gemeld, 'new:Jan de Vries', 'change-event');
    assert.waar(combo.shadowRoot.querySelector('.combo-display').textContent.includes('Jan de Vries'), 'toont de getypte naam');
    assert.waar(!combo.shadowRoot.querySelector('.combo-display').textContent.includes('Nieuwe werkbegeleider'), 'zonder het voorvoegsel');
});

test('een deels passende naam: de treffers en daaronder de nieuwe keuze', async () => {
    const { window, doc } = await pagina(`<lib-combo allow-new="Nieuw">${OPTIES}</lib-combo>`);
    const keuzes = await typ(window, doc.querySelector('lib-combo'), 'jan');
    assert.gelijk(keuzes.join('|'), 'Jan Jansen|Nieuw: jan');
});

test('een exacte treffer (hoofdletters tellen niet) of een leeg zoekveld: geen nieuwe keuze', async () => {
    const { window, doc } = await pagina(`<lib-combo allow-new="Nieuw">${OPTIES}</lib-combo>`);
    const combo = doc.querySelector('lib-combo');
    assert.gelijk((await typ(window, combo, 'JAN JANSEN')).join('|'), 'Jan Jansen', 'exacte treffer');
    assert.gelijk((await typ(window, combo, '')).join('|'), 'Jan Jansen|Piet Pieters', 'leeg zoekveld');
});

test('zonder allow-new: geen nieuwe keuze, wel "Geen resultaten"', async () => {
    const { window, doc } = await pagina(`<lib-combo>${OPTIES}</lib-combo>`);
    const combo = doc.querySelector('lib-combo');
    assert.gelijk((await typ(window, combo, 'Klaas')).length, 0);
    assert.waar(combo.shadowRoot.querySelector('.combo-empty') !== null, 'Geen resultaten');
});

test('met ajax-url: de nieuwe keuze onder de resultaten van de server', async () => {
    const { window, doc } = await pagina('<lib-combo allow-new="Nieuwe supervisor" ajax-url="zoek.php"></lib-combo>',
        { results: [{ id: 7, text: 'Klaas Klaassen' }] });
    const combo = doc.querySelector('lib-combo');
    let keuzes = await typ(window, combo, 'Klaas', 400);
    // Onder belasting (de hele suite, of een browserronde ernaast) duurt de nagebootste ajax langer dan 400ms: wachten tot ze er zijn.
    for (let i = 0; i < 30 && keuzes.length < 2; i++) {
        await wacht(100);
        keuzes = [...combo.shadowRoot.querySelectorAll('.combo-option')].map((o) => o.textContent.trim());
    }
    assert.gelijk(keuzes.join('|'), 'Klaas Klaassen|Nieuwe supervisor: Klaas');
    combo.shadowRoot.querySelectorAll('.combo-option')[1].click();
    assert.gelijk(combo.value, 'new:Klaas');
});

suite('lib-combo: opties die de parser later aanlevert');

test('combo gedefinieerd vóór zijn markup: opties die pas na de eerste tik binnenkomen, worden alsnog opgepikt', async () => {
    const { window, doc } = await pagina('');
    // Het document laadt nog (zoals bij een <script> boven de combo in een lange pagina).
    Object.defineProperty(doc, 'readyState', { configurable: true, get: () => 'loading' });
    const combo = doc.createElement('lib-combo');
    combo.setAttribute('value', '2');
    doc.body.appendChild(combo);
    await wacht(0);
    assert.gelijk(combo._options.length, 0, 'nog geen opties');
    combo.innerHTML = '<option value="1">Jan Jansen</option><option value="2">Piet Pieters</option>';
    await wacht(0);
    assert.gelijk(combo._options.map((o) => o.label).join('|'), 'Jan Jansen|Piet Pieters', 'opgepikt');
    assert.gelijk(combo.value, '2', 'de waarde uit het attribuut');
    Object.defineProperty(doc, 'readyState', { configurable: true, get: () => 'interactive' });
    doc.dispatchEvent(new window.Event('DOMContentLoaded'));
    assert.waar(!combo._parserObserver, 'na DOMContentLoaded kijkt hij niet meer');
});

test('opties uit code (setOptions) blijven staan als de parser daarna nog iets toevoegt', async () => {
    const { window, doc } = await pagina('');
    Object.defineProperty(doc, 'readyState', { configurable: true, get: () => 'loading' });
    const combo = doc.createElement('lib-combo');
    doc.body.appendChild(combo);
    await wacht(0);
    combo.setOptions([{ value: 'a', label: 'Uit code' }]);
    combo.innerHTML = '<option value="1">Uit de markup</option>';
    await wacht(0);
    assert.gelijk(combo._options.map((o) => o.label).join('|'), 'Uit code');
    Object.defineProperty(doc, 'readyState', { configurable: true, get: () => 'complete' });
    doc.dispatchEvent(new window.Event('DOMContentLoaded'));
});

suite('lib-combo: focus bij het kiezen');

test('een optie indrukken houdt de focus in de combo (geen blur vóór de waarde er is)', async () => {
    const { window, doc } = await pagina(`<lib-combo required>${OPTIES}</lib-combo>`);
    const combo = doc.querySelector('lib-combo');
    await typ(window, combo, 'Jan');
    const optie = combo.shadowRoot.querySelector('.combo-option');
    const ev = new window.MouseEvent('mousedown', { bubbles: true, cancelable: true });
    optie.dispatchEvent(ev);
    assert.waar(ev.defaultPrevented, 'mousedown op een optie wordt tegengehouden');
    const leeg = new window.MouseEvent('mousedown', { bubbles: true, cancelable: true });
    combo.shadowRoot.querySelector('.combo-options').dispatchEvent(leeg);
    assert.waar(!leeg.defaultPrevented, 'naast een optie niet');
});

suite('lib-combo: Enter na het typen');

function enter(window, combo) {
    const ev = new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
    combo.shadowRoot.querySelector('.combo-search input').dispatchEvent(ev);
    return ev;
}

test('de eerste treffer is aangewezen en Enter kiest hem; zonder zoekterm is niets aangewezen', async () => {
    const { window, doc } = await pagina(`<lib-combo>${OPTIES}</lib-combo>`);
    const combo = doc.querySelector('lib-combo');
    await typ(window, combo, '');
    assert.gelijk(combo.shadowRoot.querySelectorAll('.combo-option.highlighted').length, 0, 'leeg zoekveld: niets aangewezen');
    await typ(window, combo, 'piet');
    assert.waar(combo.shadowRoot.querySelector('.combo-option.highlighted') !== null, 'treffer aangewezen');
    assert.waar(enter(window, combo).defaultPrevented, 'Enter afgehandeld (een venster eromheen doet er niets mee)');
    assert.gelijk(combo.value, '2');
});

test('een nieuwe naam typen en Enter: de nieuwe waarde', async () => {
    const { window, doc } = await pagina(`<lib-combo allow-new="Nieuwe werkbegeleider">${OPTIES}</lib-combo>`);
    const combo = doc.querySelector('lib-combo');
    await typ(window, combo, 'Jan de Vries');
    enter(window, combo);
    assert.gelijk(combo.value, 'new:Jan de Vries');
});

test('Enter terwijl de zoekresultaten nog onderweg zijn: kiest zodra ze er zijn', async () => {
    const { window, doc } = await pagina('<lib-combo allow-new="Nieuwe supervisor" ajax-url="zoek.php"></lib-combo>',
        { results: [{ id: 7, text: 'Klaas Klaassen' }] });
    const combo = doc.querySelector('lib-combo');
    await typ(window, combo, 'Klaas', 0);
    enter(window, combo);
    assert.gelijk(combo.value, '', 'nog niets gekozen');
    await wacht(400);
    assert.gelijk(combo.value, '7', 'de eerste treffer van de server');
});

test('Enter onderweg en dan sluiten: er wordt later niets meer gekozen', async () => {
    const { window, doc } = await pagina('<lib-combo ajax-url="zoek.php"></lib-combo>', { results: [{ id: 7, text: 'Klaas Klaassen' }] });
    const combo = doc.querySelector('lib-combo');
    await typ(window, combo, 'Klaas', 0);
    enter(window, combo);
    combo._close();
    await wacht(400);
    assert.gelijk(combo.value, '');
});

suite('lib-combo: niets gevonden (empty-text)');

test('zonder empty-text: "Geen resultaten"; met: de eigen tekst, als tekst (geen HTML)', async () => {
    const { window, doc } = await pagina(`<lib-combo>${OPTIES}</lib-combo><lib-combo id="eigen" empty-text="Niet gevonden <b>hier</b>">${OPTIES}</lib-combo>`);
    const [gewoon, eigen] = doc.querySelectorAll('lib-combo');
    await typ(window, gewoon, 'xyzzy');
    assert.gelijk(gewoon.shadowRoot.querySelector('.combo-empty').textContent, 'Geen resultaten');
    await typ(window, eigen, 'xyzzy');
    assert.gelijk(eigen.shadowRoot.querySelector('.combo-empty').textContent, 'Niet gevonden <b>hier</b>');
});

suite('lib-combo: Escape');

test('Escape met een open lijst: alleen de lijst dicht (preventDefault); dicht: Escape gaat door', async () => {
    const { window, doc } = await pagina(`<lib-combo>${OPTIES}</lib-combo>`);
    const combo = doc.querySelector('lib-combo');
    await typ(window, combo, 'piet');
    const zoek = combo.shadowRoot.querySelector('.combo-search input');
    const open = new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true, composed: true });
    zoek.dispatchEvent(open);
    assert.waar(open.defaultPrevented, 'open: afgehandeld');
    assert.onwaar(combo._isOpen, 'de lijst is dicht');
    const display = combo.shadowRoot.querySelector('.combo-display');
    const dicht = new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true, composed: true });
    display.dispatchEvent(dicht);
    assert.onwaar(dicht.defaultPrevented, 'dicht: niet afgehandeld, een venster eromheen mag sluiten');
});

suite('lib-combo: verplaatsen in de pagina');

// Een inline formulier (Begeleiding onder het IOP) zet de opties en de waarde en verplaatst daarna het formulier. connectedCallback
// tekende de combo opnieuw en las de opties opnieuw uit de (lege) <option>-kinderen: de naam verdween, alleen de placeholder bleef.
test('opties uit de code en de gekozen naam blijven na het verplaatsen', async () => {
    const { window, doc } = await pagina('<div id="a"><lib-combo placeholder="Typ een naam" ajax-url="zoek.php"></lib-combo></div><div id="b"></div>');
    const combo = doc.querySelector('lib-combo');
    combo.setOptions([{ value: 20, label: 'Sanne Supervisor' }]);
    combo.value = '20';
    doc.getElementById('b').appendChild(combo);
    await wacht(0);
    assert.gelijk(combo.value, '20');
    assert.gelijk(combo.shadowRoot.querySelector('.combo-display').textContent.trim(), 'Sanne Supervisor');
    assert.gelijk(combo._options.length, 1, 'de opties uit de code staan er nog');
});

test('met <option>-kinderen: na het verplaatsen dezelfde opties en keuze', async () => {
    const { window, doc } = await pagina(`<div id="a"><lib-combo>${OPTIES}</lib-combo></div><div id="b"></div>`);
    const combo = doc.querySelector('lib-combo');
    const aantal = combo._options.length;
    combo.value = combo._options[1].value;
    const label = combo._options[1].label;
    doc.getElementById('b').appendChild(combo);
    await wacht(0);
    assert.gelijk(combo._options.length, aantal);
    assert.gelijk(combo.shadowRoot.querySelector('.combo-display').textContent.trim(), label);
});

suite('lib-combo: naar boven geopend');

// Onderaan het venster opent de lijst naar boven. Zijn onderkant hoort dan tegen het veld, met de echte hoogte van de lijst: een korte
// lijst (of de melding "Geen resultaten") hing eerst tot 300px (de maximale hoogte) boven het veld. jsdom kent geen opmaak: de maten
// van het veld en de lijst worden hier gezet.
test('de onderkant van de lijst tegen het veld, met de echte hoogte; een lange melding maakt de lijst niet breder', async () => {
    const { window, doc } = await pagina(`<lib-combo empty-text="Niemand gevonden. Een heel lange uitleg die niet de breedte van de lijst mag bepalen.">${OPTIES}</lib-combo>`);
    Object.defineProperty(window, 'innerHeight', { value: 800, configurable: true });
    const combo = doc.querySelector('lib-combo');
    const display = combo.shadowRoot.querySelector('.combo-display');
    const lijst = combo.shadowRoot.querySelector('.combo-dropdown');
    display.getBoundingClientRect = () => ({ top: 700, bottom: 726, left: 100, right: 548, width: 448, height: 26 });
    Object.defineProperty(lijst, 'offsetHeight', { value: 92, configurable: true });
    display.click();
    assert.waar(lijst.classList.contains('open-above'), 'naar boven geopend');
    assert.gelijk(lijst.style.top, (700 - 92 - 2) + 'px', 'de onderkant 2px boven het veld');
    assert.gelijk(lijst.style.minWidth, '448px');
    const regel = /\n\s*\.combo-empty \{([^}]*)\}/.exec(fs.readFileSync(path.join(WC, 'lib-combo.js'), 'utf8'));
    assert.waar(!!regel && /width:\s*0/.test(regel[1]) && /min-width:\s*100%/.test(regel[1]), 'de melding telt niet mee voor de breedte: ' + (regel && regel[1]));
});

suite('lib-combo: Delete en Backspace maken het veld leeg');

const toets = (window, el, key, extra) => el.dispatchEvent(new window.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...(extra || {}) }));
const veld = (combo) => combo.shadowRoot.querySelector('.combo-display');
const zoek = (combo) => combo.shadowRoot.querySelector('.combo-search input');

for (const key of ['Delete', 'Backspace']) {
    test(key + ': het dichte veld wordt leeg en meldt één change; op een leeg veld gebeurt niets', async () => {
        const { window, doc } = await pagina(`<form><lib-combo name="wb" value="2">${OPTIES}</lib-combo></form>`);
        const combo = doc.querySelector('lib-combo');
        const gemeld = [];
        combo.addEventListener('change', (e) => gemeld.push(e.detail.value));
        toets(window, veld(combo), key);
        assert.gelijk(combo.value, '');
        assert.waar(!!veld(combo).querySelector('.combo-placeholder'), 'de placeholder staat er weer');
        toets(window, veld(combo), key);
        assert.gelijk(JSON.stringify(gemeld), '[""]');
    });
}

test('niet bij een verplicht, alleen-lezen of uitgeschakeld veld; data-required="N" is niet verplicht', async () => {
    for (const [attr, waarde] of [['required', '2'], ['data-required="J"', '2'], ['readonly', '2'], ['disabled', '2'], ['data-required="N"', '']]) {
        const { window, doc } = await pagina(`<lib-combo name="wb" value="2" ${attr}>${OPTIES}</lib-combo>`);
        const combo = doc.querySelector('lib-combo');
        toets(window, veld(combo), 'Delete');
        assert.gelijk(combo.value, waarde, attr);
    }
});

test('in de open lijst: pas als het zoekveld leeg is, en niet terwijl de toets nog ingedrukt is', async () => {
    const { window, doc } = await pagina(`<lib-combo name="wb" value="2">${OPTIES}</lib-combo>`);
    const combo = doc.querySelector('lib-combo');
    await typ(window, combo, 'Jan');
    toets(window, zoek(combo), 'Backspace');
    assert.gelijk(combo.value, '2', 'de zoekterm wissen raakt de keuze niet');
    await typ(window, combo, '');
    toets(window, zoek(combo), 'Backspace', { repeat: true });
    assert.gelijk(combo.value, '2', 'ingedrukt gehouden');
    toets(window, zoek(combo), 'Backspace');
    assert.gelijk(combo.value, '');
    assert.gelijk(combo.shadowRoot.querySelectorAll('.combo-option').length, 2, 'de lijst blijft open met alle keuzes');
});

test('meervoudig: de laatste keuze gaat eraf', async () => {
    const { window, doc } = await pagina(`<lib-combo name="wb" value="1,2" multiple>${OPTIES}</lib-combo>`);
    const combo = doc.querySelector('lib-combo');
    toets(window, veld(combo), 'Backspace');
    assert.gelijk(combo.value.join(','), '1');
});
