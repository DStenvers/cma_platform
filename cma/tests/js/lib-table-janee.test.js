/**
 * lib-table: een kolom met alleen Ja en Nee wordt een ja/nee-kolom (vinkje of kruisje, filter Alles / Ja / Nee), tenzij de kop
 * data-type="text" heeft: dan blijven Ja en Nee tekst, zoals data-type="text" ook de herkenning van getallen en datums uitzet.
 * Aanleiding: de lunchbestellingen van mijnRINO, die er als het Excel-voorbeeld uit moeten zien (ja en nee als tekst).
 *
 * Run: node tests/js/run.js lib-table-janee
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const LIBTABLE = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'webcomponents', 'lib-table.js'), 'utf8');

function tabel(kop) {
    const dom = new JSDOM('<!doctype html><html><head></head><body><lib-table><table id="t"><thead><tr><th>Naam</th>' + kop + '</tr></thead><tbody>'
        + '<tr><td>A</td><td>ja</td></tr><tr><td>B</td><td>nee</td></tr><tr><td>C</td><td></td></tr>'
        + '</tbody></table></lib-table></body></html>', { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/lijst.php' });
    const w = dom.window;
    const s = w.document.createElement('script');
    s.textContent = LIBTABLE;
    w.document.head.appendChild(s);
    w.document.querySelector('lib-table')._initialize();
    return [...w.document.querySelectorAll('tbody tr')].map((tr) => tr.cells[1]);
}

test('zonder data-type: alleen ja en nee wordt een vinkje en een kruisje', () => {
    const [a, b, c] = tabel('<th>Besteld</th>');
    assert.waar(!!a.querySelector('.lib-bool--ja') && !!b.querySelector('.lib-bool--nee'), 'ja een vinkje, nee een kruisje');
    assert.gelijk(c.textContent, '', 'een lege cel blijft leeg');
});

test('data-type="text": ja en nee blijven tekst', () => {
    const [a, b] = tabel('<th data-type="text">Besteld</th>');
    assert.waar(!a.querySelector('.lib-bool') && !b.querySelector('.lib-bool'), 'geen vinkje of kruisje');
    assert.gelijk(a.textContent + '/' + b.textContent, 'ja/nee', 'de tekst zelf');
});

test('data-type="boolean": altijd een ja/nee-kolom', () => {
    const [a] = tabel('<th data-type="boolean">Besteld</th>');
    assert.waar(!!a.querySelector('.lib-bool--ja'), 'vinkje');
});
