/**
 * lib-dialog.js: libAlert, libConfirm, libPrompt en libChoice vinden de dialoog via window. Als functie in het if-blok verwezen ze naar de
 * klasse van dat blok; Safari 16 kent die daar niet en gaf met de verkleinde versie "Can't find variable: t".
 *
 * Run: node tests/js/run.js lib-dialog-safari
 */
const fs = require('fs');
const path = require('path');
const acorn = require('acorn');
const { JSDOM } = require('jsdom');
const MAP = path.join(__dirname, '..', '..', '..', 'library', 'webcomponents');

for (const bestand of ['lib-dialog.js', 'lib-dialog.min.js']) {
    suite('lib-dialog: globale functies in Safari 16 (' + bestand + ')');
    const bron = fs.readFileSync(path.join(MAP, bestand), 'utf8');

    test('geen functie in het blok gebruikt de klasse van dat blok', () => {
        const blok = acorn.parse(bron, { ecmaVersion: 'latest' }).body.find((n) => n.type === 'IfStatement').consequent.body;
        const klassen = blok.filter((n) => n.type === 'ClassDeclaration').map((n) => n.id.name);
        assert.gelijk(klassen.length, 1);
        blok.filter((n) => n.type === 'FunctionDeclaration').forEach((f) => {
            const gebruikt = new RegExp('(^|[^\\w$.])' + klassen[0] + '\\.').test(bron.slice(f.body.start, f.body.end));
            assert.gelijk(gebruikt, false, f.id.name + ' gebruikt ' + klassen[0]);
        });
    });

    test('ze roepen de dialoog aan, ook zonder window ervoor', () => {
        const w = new JSDOM('<!doctype html><body></body>', { runScripts: 'outside-only' }).window;
        w.eval(bron);
        w.eval("['alert','confirm','prompt','choice'].forEach(function (s) { LibDialog[s] = function (m, o) { return s + m + o.a; }; });");
        assert.gelijk(w.eval("[libAlert('x',{a:1}), libConfirm('x',{a:1}), libPrompt('x',{a:1}), libChoice('x',{a:1})].join()"), 'alertx1,confirmx1,promptx1,choicex1');
    });
}
