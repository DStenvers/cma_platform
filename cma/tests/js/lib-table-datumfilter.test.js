/**
 * lib-table: het filter van/tot op een datumkolom vergelijkt de datum zelf, in elke schrijfwijze (24-11-2026, 2026-11-24, 24 november
 * 2026), en neemt data-sort als die er is (dezelfde datum als bij sorteren). Een datum voluit werd eerder als tekst vergeleken met
 * jjjjmmdd, zodat het filter op de datums van mijnRINO (altijd voluit) rijen ten onrechte wegliet of liet staan.
 * Aanleiding: de lunchbestellingen van mijnRINO, met "(nog niet vast)" achter de datum van een groep die nog gepland wordt.
 *
 * Run: node tests/js/run.js lib-table-datumfilter
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const LIBTABLE = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'webcomponents', 'lib-table.js'), 'utf8');

function tabel() {
    const rijen = [
        ['A', '<td>14 januari 2027</td>'],
        ['B', '<td>2 februari 2027</td>'],
        ['C', '<td data-sort="2027-01-03">3 januari 2027 (nog niet vast)</td>'],
        ['D', '<td data-sort="2027-01-20">20 januari 2027 (nog niet vast)</td>'],
        ['E', '<td>05-01-2027</td>'],
        ['F', '<td>2027-01-25</td>'],
        ['G', '<td></td>'],
    ];
    const dom = new JSDOM('<!doctype html><html><head></head><body><lib-table><table id="t"><thead><tr><th>Naam</th><th data-type="date">Startdatum</th></tr></thead><tbody>'
        + rijen.map(([n, td]) => '<tr><td>' + n + '</td>' + td + '</tr>').join('')
        + '</tbody></table></lib-table></body></html>', { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/lijst.php' });
    const w = dom.window;
    const s = w.document.createElement('script');
    s.textContent = LIBTABLE;
    w.document.head.appendChild(s);
    const lt = w.document.querySelector('lib-table');
    lt._initialize();
    const menu = lt._filterMenus.find((m) => m.isDateColumn);
    const zichtbaar = (van, tot) => {
        menu.dateFromInput.value = van;
        menu.dateToInput.value = tot;
        lt._updateRowVisibility();
        return [...w.document.querySelectorAll('tbody tr')].filter((tr) => tr.style.display !== 'none').map((tr) => tr.cells[0].textContent).join('');
    };
    return { menu, zichtbaar };
}

test('de datumkolom krijgt het filter van/tot', () => {
    const { menu } = tabel();
    assert.waar(!!menu && !!menu.dateFromInput && !!menu.dateToInput, 'een datumfilter met van en tot');
});

test('van: alleen de datums vanaf die dag, in elke schrijfwijze en met data-sort', () => {
    assert.gelijk(tabel().zichtbaar('2027-01-10', ''), 'ABDF', 'vanaf 10 januari 2027; zonder datum valt weg');
});

test('tot: alleen de datums tot en met die dag', () => {
    assert.gelijk(tabel().zichtbaar('', '2027-01-14'), 'ACE', 'tot en met 14 januari 2027');
});

test('van en tot samen, en weer leeg: alles terug', () => {
    const t = tabel();
    assert.gelijk(t.zichtbaar('2027-01-04', '2027-01-20'), 'ADE', 'van 4 tot en met 20 januari 2027');
    assert.gelijk(t.zichtbaar('', ''), 'ABCDEFG', 'zonder van en tot staat alles er weer');
});
