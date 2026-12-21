/**
 * lib-table: onderliggende regels (data-group / data-group-parent), bijvoorbeeld de blokken onder hun opleiding op de profielpagina
 * van mijnRINO. Pijltje op de hoofdregel, ingeklapt tenzij data-group-open, klik op de regel klapt, de stand blijft bewaard, sorteren
 * houdt de onderdelen onder hun hoofdregel en een filter dat alleen een onderdeel doorlaat, laat de hoofdregel staan.
 *
 * Run: node tests/js/run.js lib-table-groepen
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const LIBTABLE = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'webcomponents', 'lib-table.js'), 'utf8');

const RIJEN = '<tr data-group="gz"><td>Opleiding GZ</td><td>8 juni 2026</td></tr>'
    + '<tr data-group-parent="gz"><td>Groepsdynamica</td><td>14 december 2026</td></tr>'
    + '<tr data-group-parent="gz"><td>Introductiedag</td><td>8 juni 2026</td></tr>'
    + '<tr data-group="kp" data-group-open><td>Opleiding KP</td><td>1 september 2023</td></tr>'
    + '<tr data-group-parent="kp"><td>Neuropsychologie</td><td>4 maart 2024</td></tr>'
    + '<tr data-group="los"><td>Schematherapie</td><td>4 februari 2025</td></tr>';

function tabel(opslag) {
    const dom = new JSDOM('<!doctype html><html><head></head><body><lib-table><table id="groepen"><thead><tr><th>Naam</th><th data-type="date">Start</th></tr></thead><tbody>'
        + RIJEN + '</tbody></table></lib-table></body></html>', { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/profiel.php' });
    const w = dom.window;
    if (opslag) { w.localStorage.setItem('lib-table-groepen:/profiel.php:groepen', JSON.stringify(opslag)); }
    const s = w.document.createElement('script');
    s.textContent = LIBTABLE;
    w.document.head.appendChild(s);
    const lt = w.document.querySelector('lib-table');
    lt._initialize();
    const rij = (naam) => [...w.document.querySelectorAll('tbody tr')].find((tr) => tr.cells[0].textContent.trim() === naam);
    const zichtbaar = (naam) => rij(naam).style.display !== 'none';
    const volgorde = () => [...w.document.querySelectorAll('tbody tr')].map((tr) => tr.cells[0].textContent.trim()).join(', ');
    return { w, lt, rij, zichtbaar, volgorde };
}

test('pijltje alleen bij een hoofdregel met onderdelen; ingeklapt tenzij data-group-open', () => {
    const t = tabel();
    assert.waar(!!t.rij('Opleiding GZ').querySelector('.lt-groep-knop'), 'GZ heeft een pijltje');
    assert.waar(!t.rij('Schematherapie').querySelector('.lt-groep-knop'), 'een regel zonder onderdelen niet');
    assert.waar(!t.zichtbaar('Groepsdynamica') && !t.zichtbaar('Introductiedag'), 'GZ ingeklapt');
    assert.waar(t.zichtbaar('Neuropsychologie'), 'KP open (data-group-open)');
    assert.gelijk(t.rij('Opleiding GZ').querySelector('.lt-groep-knop').title, 'Onderdelen tonen');
    assert.gelijk(t.lt._getCellValue(t.rij('Opleiding GZ').cells[0]), 'Opleiding GZ');
});

test('het pijltje is geen knop met schaduw en staat 8px van de tekst; de onderdelen springen daar 14px voorbij', () => {
    const css = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'webcomponents', 'lib-table.css'), 'utf8');
    const knop = (css.match(/lib-table \.lt-groep-knop \{([^}]*)\}/) || [])[1] || '';
    assert.waar(/box-shadow:\s*none/.test(knop) && /border-radius:\s*0/.test(knop), 'geen knoplook (de algemene button-regel van een site)');
    assert.waar(/margin:\s*0 8px 0 0/.test(knop), '8px ruimte tot de titel');
    assert.waar(/tr\[data-group-parent\] > td:first-child::before \{[^}]*width:\s*40px/.test(css), 'onderdelen 40px in (18 + 8 + 14)');
});

test('klik op de hoofdregel klapt uit en in; de stand blijft bewaard', () => {
    const t = tabel();
    t.rij('Opleiding GZ').cells[1].click();
    assert.waar(t.zichtbaar('Groepsdynamica') && t.zichtbaar('Introductiedag'), 'uitgeklapt');
    assert.gelijk(t.rij('Opleiding GZ').querySelector('.lt-groep-knop').getAttribute('aria-expanded'), 'true');
    t.rij('Opleiding KP').querySelector('.lt-groep-knop').click();
    assert.waar(!t.zichtbaar('Neuropsychologie'), 'KP ingeklapt met het pijltje');
    const opnieuw = tabel(JSON.parse(t.w.localStorage.getItem('lib-table-groepen:/profiel.php:groepen')));
    assert.waar(opnieuw.zichtbaar('Groepsdynamica') && !opnieuw.zichtbaar('Neuropsychologie'), 'na herladen dezelfde stand, ook tegen data-group-open in');
});

test('sorteren houdt de onderdelen onder hun hoofdregel', () => {
    const t = tabel();
    t.lt._sort(1, 'a---z');
    assert.gelijk(t.volgorde(), 'Opleiding KP, Neuropsychologie, Schematherapie, Opleiding GZ, Introductiedag, Groepsdynamica');
    t.lt._sort(0, 'z---a');
    assert.gelijk(t.volgorde(), 'Schematherapie, Opleiding KP, Neuropsychologie, Opleiding GZ, Introductiedag, Groepsdynamica');
});

test('filter: past alleen een onderdeel, dan blijft de hoofdregel staan', () => {
    const t = tabel({ gz: 1 });
    t.rij('Opleiding GZ')._ltFilterOk = false;
    t.rij('Introductiedag')._ltFilterOk = false;
    t.rij('Opleiding KP')._ltFilterOk = false;
    t.rij('Neuropsychologie')._ltFilterOk = false;
    t.lt._toonGroepen();
    assert.waar(t.zichtbaar('Opleiding GZ') && t.zichtbaar('Groepsdynamica') && !t.zichtbaar('Introductiedag'), 'GZ met alleen het passende onderdeel');
    assert.waar(!t.zichtbaar('Opleiding KP') && !t.zichtbaar('Neuropsychologie'), 'KP helemaal weg');
});
