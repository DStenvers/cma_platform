/**
 * LibTable.kolomMenu(): het ene kolommenu (sorteren en filter per kolom) van lib-table en van een eigen blad (het rooster van
 * mijnRINO). De functie bouwt het menu en meldt een filterstand; de aanroeper filtert zelf. Draait tegen de echte bron.
 */

const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const LIBTABLE = path.join(__dirname, '..', '..', '..', 'library', 'webcomponents', 'lib-table.js');

function venster() {
    const dom = new JSDOM('<!doctype html><html><body><script>' + fs.readFileSync(LIBTABLE, 'utf8') + '</script></body></html>',
        { runScripts: 'dangerously', url: 'http://localhost/rooster.php', pretendToBeVisual: true });
    return dom.window;
}

function menu(w, opties) {
    const meldingen = [];
    const gebouwd = w.LibTable.kolomMenu(Object.assign({
        opFilter: (stand, info) => meldingen.push({ stand: stand, zoeken: info.zoeken }),
        opSorteer: (r) => meldingen.push({ sorteer: r }),
        opSluit: () => meldingen.push({ sluit: true })
    }, opties));
    w.document.body.appendChild(gebouwd.content);
    return { gebouwd: gebouwd, content: gebouwd.content, meldingen: meldingen };
}
const labels = (content) => [...content.querySelectorAll('.dropdown-filter-item label')].map((l) => l.textContent);
const vink = (w, input) => { input.checked = !input.checked; input.dispatchEvent(new w.Event('change')); };

suite('LibTable.kolomMenu: één kolommenu voor lib-table en een eigen blad');

test('de klasse staat op window, voor andere scripts', () => {
    const w = venster();
    assert.gelijk(typeof w.LibTable.kolomMenu, 'function');
    assert.gelijk(typeof w.LibTable.plaatsKolomMenu, 'function');
});

test('de opmaak hangt aan het menu zelf, niet aan een lib-table eromheen', () => {
    const w = venster();
    const m = menu(w, { sorteren: 'tekst', soort: 'lijst', waarden: ['a'], klasse: 'eigen' });
    assert.gelijk(m.content.className, 'dropdown-filter-content lib-kolommenu eigen');
    // Een regel die een lib-table als voorouder vraagt, geldt niet voor het menu van een eigen blad (los in body): dan moet de site hem kopiëren.
    const css = require('fs').readFileSync(require('path').join(__dirname, '../../../library/webcomponents/lib-table.css'), 'utf8');
    const fout = css.split('\n').filter((r) => /^lib-table \.(dropdown-filter-(content|item|search|sort)|checkbox-container|(date|time|number)-range-filter)/.test(r));
    assert.gelijk(fout.join('\n'), '');
});

test('lijst: Alles, de waarden gesorteerd (getallen als getal), leeg als (Leeg) onderaan; de stand begint ingevuld', () => {
    const w = venster();
    const m = menu(w, { sorteren: 'tekst', soort: 'lijst', waarden: ['b', '', '10', 'A', '9'], stand: { weg: { b: true } } });
    assert.gelijk(JSON.stringify(labels(m.content)), JSON.stringify(['Alles', '9', '10', 'A', 'b', '(Leeg)']));
    const items = m.gebouwd.velden.inputs;
    assert.gelijk(items.filter((i) => !i.checked).map((i) => i.value).join(','), 'b', 'b staat uit');
    assert.gelijk(m.gebouwd.velden.selectAllCheckbox.checked, false, 'Alles staat uit');
    assert.gelijk(JSON.stringify(m.gebouwd.stand()), JSON.stringify({ weg: { b: true } }));
});

test('lijst: een vinkje meldt de nieuwe stand; Alles aan geeft geen filter', () => {
    const w = venster();
    const m = menu(w, { soort: 'lijst', waarden: ['x', 'y'] });
    vink(w, m.gebouwd.velden.inputs[0]);
    assert.gelijk(JSON.stringify(m.meldingen.pop()), JSON.stringify({ stand: { weg: { x: true } }, zoeken: false }));
    const alles = m.gebouwd.velden.selectAllCheckbox;
    alles.checked = true;
    alles.dispatchEvent(new w.Event('change'));
    assert.gelijk(JSON.stringify(m.meldingen.pop()), JSON.stringify({ stand: null, zoeken: false }));
});

test('lijst: zoeken vinkt alleen de passende waarden aan en is tijdelijk; leeg is weer alles', () => {
    const w = venster();
    const m = menu(w, { soort: 'lijst', waarden: ['Amsterdam', 'Zwolle', 'Utrecht'] });
    const zoek = m.content.querySelector('.dropdown-filter-menu-search');
    zoek.value = 'zwol';
    zoek.dispatchEvent(new w.Event('input'));
    assert.gelijk(JSON.stringify(m.meldingen.pop()), JSON.stringify({ stand: { weg: { Amsterdam: true, Utrecht: true } }, zoeken: true }));
    zoek.value = '';
    zoek.dispatchEvent(new w.Event('input'));
    assert.gelijk(JSON.stringify(m.meldingen.pop()), JSON.stringify({ stand: null, zoeken: false }));
});

test('lijst: de stand houdt de waarde zoals hij is, ook met dubbele spaties', () => {
    const w = venster();
    const m = menu(w, { soort: 'lijst', waarden: ['a  b'] });
    vink(w, m.gebouwd.velden.inputs[0]);
    assert.gelijk(m.gebouwd.velden.inputs[0].value, 'a b', 'het vinkje vergelijkt met enkele spaties (lib-table)');
    assert.gelijk(JSON.stringify(m.meldingen.pop().stand), JSON.stringify({ weg: { 'a  b': true } }));
});

test('meer waarden dan max: een tekstfilter, met de stand ingevuld', () => {
    const w = venster();
    const m = menu(w, { soort: 'lijst', waarden: ['a', 'b', 'c'], max: 2, stand: { tekst: 'oud' } });
    assert.gelijk(m.gebouwd.velden.isTextFilterMode, true);
    assert.gelijk(m.content.querySelectorAll('.dropdown-filter-item').length, 0, 'geen vinkjes');
    const t = m.gebouwd.velden.textFilter;
    assert.gelijk(t.value, 'oud');
    t.value = 'Nieuw';
    t.dispatchEvent(new w.Event('input'));
    assert.gelijk(JSON.stringify(m.meldingen.pop()), JSON.stringify({ stand: { tekst: 'Nieuw' }, zoeken: false }));
});

test('getal van/tot: de getypte tekst als stand', () => {
    const w = venster();
    const m = menu(w, { sorteren: 'getal', soort: 'getal', stand: { van: '3' } });
    assert.gelijk(m.content.querySelector('.number-range-filter') !== null, true);
    assert.gelijk(m.gebouwd.velden.van.value, '3');
    m.gebouwd.velden.tot.value = '8';
    m.gebouwd.velden.tot.dispatchEvent(new w.Event('input'));
    assert.gelijk(JSON.stringify(m.meldingen.pop().stand), JSON.stringify({ van: '3', tot: '8' }));
});

test('datum en tijd: lib-datepicker en lib-timepicker met data-rand', () => {
    const w = venster();
    const d = menu(w, { soort: 'datum', stand: { tot: '01-03-2027' } });
    assert.gelijk(d.content.querySelectorAll('.date-range-filter lib-datepicker[data-rand]').length, 2);
    assert.gelijk(d.content.querySelector('lib-datepicker[data-rand="tot"]').getAttribute('value'), '01-03-2027');
    const t = menu(w, { soort: 'tijd' });
    assert.gelijk(t.content.querySelectorAll('.time-range-filter lib-timepicker').length, 2);
});

test('Ja/Nee: radiogroep met de stand; een keuze meldt janee', () => {
    const w = venster();
    const m = menu(w, { soort: 'janee', naam: 'Online', stand: { janee: 'Nee' } });
    const r = m.content.querySelector('.lib-table-boolean-filter lib-radio-group');
    assert.gelijk(r.getAttribute('value'), 'Nee');
    assert.gelijk(r.getAttribute('aria-label'), 'Online');
    r.setAttribute('value', 'Ja');
    r.dispatchEvent(new w.Event('change'));
    assert.gelijk(JSON.stringify(m.meldingen.pop().stand), JSON.stringify({ janee: 'Ja' }));
});

test('sorteren, het kruisje, Esc en Enter', () => {
    const w = venster();
    const m = menu(w, { sorteren: 'datum', soort: 'lijst', waarden: ['a'] });
    const knoppen = [...m.content.querySelectorAll('.dropdown-filter-sort span')];
    assert.gelijk(knoppen.map((k) => k.textContent).join('|'), 'Oud - Nieuw|Nieuw - Oud');
    knoppen[1].click();
    assert.gelijk(JSON.stringify(m.meldingen.pop()), JSON.stringify({ sorteer: 'z---a' }));
    m.content.querySelector('.close').click();
    assert.gelijk(JSON.stringify(m.meldingen.pop()), JSON.stringify({ sluit: true }));
    const buiten = [];
    w.document.addEventListener('keydown', () => buiten.push(1));
    m.content.querySelector('.dropdown-filter-menu-search').dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    assert.gelijk(JSON.stringify(m.meldingen.pop()), JSON.stringify({ sluit: true }));
    m.content.querySelector('.dropdown-filter-menu-search').dispatchEvent(new w.KeyboardEvent('keydown', { key: 'a', bubbles: true }));
    assert.gelijk(buiten.length, 0, 'toetsen in het menu gaan niet naar de pagina');
});

test('zonder sorteren en zonder filter: alleen het kruisje', () => {
    const w = venster();
    const m = menu(w, { sorteren: null, soort: null });
    assert.gelijk(m.content.children.length, 1);
    assert.gelijk(m.content.firstChild.className, 'close');
    assert.gelijk(m.gebouwd.stand(), null);
});
