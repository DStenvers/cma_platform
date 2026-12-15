/**
 * lib-table export met een filter: elke rij in het bestand houdt de waarden van zijn eigen rij. De weggefilterde rijen gaan uit de
 * kopie; daarna liep de index van de kopie niet meer gelijk op met die van de bron, en kreeg een cel met een link of keuzelijst de
 * waarde van een andere rij.
 *
 * Run: node tests/js/run.js lib-table-export
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const LIBTABLE = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'webcomponents', 'lib-table.js'), 'utf8');

suite('lib-table: export na filteren');

test('na het verbergen van een rij leest elke geëxporteerde cel zijn eigen rij', () => {
    const rij = (naam, status) => '<tr><td>' + naam + '</td><td><select><option>' + status + '</option></select></td></tr>';
    const dom = new JSDOM('<!doctype html><html><head></head><body><lib-table><table id="t"><thead><tr><th>Naam</th><th>Status</th></tr></thead><tbody>'
        + rij('Anna', 'Open') + rij('Bram', 'Klaar') + rij('Cees', 'Wacht') + '</tbody></table></lib-table></body></html>',
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/lijst.php' });
    const w = dom.window;
    let gezien = null;
    w.TableExport = function (kopie) {
        gezien = [...kopie.querySelectorAll('tbody tr')].map((tr) => [...tr.cells].map((td) => td.textContent.trim()).join('|'));
        this.CONSTANTS = { FORMAT: { CSV: 'csv' } };
        this.getExportData = () => ({ [kopie.id]: { csv: { data: '', mimeType: 'text/csv', fileExtension: '.csv' } } });
        this.export2file = () => {};
    };
    w.TableExport.prototype = {};
    const s = w.document.createElement('script');
    s.textContent = LIBTABLE;
    w.document.head.appendChild(s);
    const lt = w.document.querySelector('lib-table');
    lt._initialize();
    w.document.querySelectorAll('tbody tr')[0].style.display = 'none';   // Anna weggefilterd
    lt._doExport('csv', 'proef');
    assert.diepgelijk(gezien, ['Bram|Klaar', 'Cees|Wacht']);
});
