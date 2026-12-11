/**
 * lib-dialog: type 'error' (zo noemen lib_alertbox en libToast een fout) is hetzelfde als 'danger': fouticoon en foutkleur.
 *
 * Run: node tests/js/run.js lib-dialog-type
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');
const DIALOG = path.join(__dirname, '..', '..', '..', 'library', 'webcomponents', 'lib-dialog.js');

function dialoog(type) {
    const dom = new JSDOM('<!doctype html><html><body><lib-dialog heading="Test" type="' + type + '">x</lib-dialog>' +
        '<script>' + fs.readFileSync(DIALOG, 'utf8') + '</script></body></html>', { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/' });
    return dom.window.document.querySelector('lib-dialog').shadowRoot;
}

suite("lib-dialog: type 'error' is 'danger'");

test("type=error geeft het fouticoon en de klasse dialog-danger", () => {
    const fout = dialoog('error'), danger = dialoog('danger');
    assert.gelijk(fout.querySelector('.dialog-icon').textContent, danger.querySelector('.dialog-icon').textContent);
    assert.waar(fout.querySelector('.dialog-content').className.indexOf('dialog-danger') > -1, fout.querySelector('.dialog-content').className);
});
