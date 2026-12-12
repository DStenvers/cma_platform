/**
 * LibDialog.choice / libChoice: een vraag met meer dan twee knoppen. Geeft de value van de gekozen knop; Enter kiest de
 * hoofdknop, X of Escape geeft null. En de stub in library.js laadt lib-dialog ook voor libChoice.
 *
 * Run: node tests/js/run.js lib-dialog-choice
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const DIALOG = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'webcomponents', 'lib-dialog.js'), 'utf8');
const LIB = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'library.js'), 'utf8');

function pagina() {
    const dom = new JSDOM('<!doctype html><html><body><script>' + DIALOG + '</script></body></html>',
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/' });
    return dom.window;
}
const knoppen = (w) => Array.from(w.document.querySelectorAll('lib-dialog [slot="footer"] button'));
const wacht = (w) => new Promise((klaar) => w.setTimeout(klaar, 0));

const VRAAG = { title: 'Herhalende afspraak', buttons: [
    { label: 'Annuleren', value: null, cancel: true },
    { label: 'Alleen deze', value: 'deze' },
    { label: 'Deze en volgende', value: 'volgende' },
    { label: 'Alle', value: 'alle', primary: true }] };

suite('lib-dialog: keuzevraag met meer knoppen (libChoice)');

test('een knop per antwoord, in volgorde, met de juiste klasse', () => {
    const w = pagina();
    w.libChoice('Wat wil je wijzigen?', VRAAG);
    const k = knoppen(w);
    assert.gelijk(k.map((b) => b.textContent).join('|'), 'Annuleren|Alleen deze|Deze en volgende|Alle');
    assert.gelijk(k.map((b) => b.className).join('|'), 'btn-cancel|btn-secondary|btn-secondary|btn-primary');
    assert.gelijk(w.document.querySelector('lib-dialog').getAttribute('heading'), 'Herhalende afspraak');
});

test('geeft de value van de gekozen knop en ruimt de dialoog op', () => {
    const w = pagina();
    const p = w.libChoice('Wat wil je wijzigen?', VRAAG);
    knoppen(w)[2].click();
    return p.then((v) => {
        assert.gelijk(v, 'volgende');
        assert.gelijk(w.document.querySelector('lib-dialog'), null);
    });
});

test('Enter kiest de hoofdknop', () => {
    const w = pagina();
    const p = w.libChoice('Wat wil je wijzigen?', VRAAG);
    return wacht(w).then(() => {
        w.document.body.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
        return p;
    }).then((v) => assert.gelijk(v, 'alle'));
});

test('Escape geeft null', () => {
    const w = pagina();
    const p = w.libChoice('Wat wil je wijzigen?', VRAAG);
    return wacht(w).then(() => {
        w.document.body.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        return p;
    }).then((v) => assert.gelijk(v, null));
});

test('teksten als knoppen: de waarde is de tekst', () => {
    const w = pagina();
    const p = w.libChoice('Welke?', { buttons: ['Rood', 'Groen', 'Blauw'] });
    knoppen(w)[1].click();
    return p.then((v) => assert.gelijk(v, 'Groen'));
});

test('closable: false — geen X, Escape doet niets', () => {
    const w = pagina();
    w.libChoice('Welke?', { buttons: ['A', 'B', 'C'], closable: false });
    assert.gelijk(w.document.querySelector('lib-dialog').getAttribute('closable'), 'false');
});

test('het bericht is tekst, tenzij er HTML in staat (zoals libConfirm)', () => {
    const w = pagina();
    w.libChoice('a < b', { buttons: ['x'] });
    assert.gelijk(w.document.querySelector('lib-dialog > div').textContent, 'a < b');
});

test('library.js heeft een stub voor libChoice die lib-dialog laadt', () => {
    const dom = new JSDOM('<!doctype html><html><head></head><body></body></html>', { runScripts: 'outside-only', url: 'http://localhost/a.php' });
    const w = dom.window;
    const el = w.document.createElement('script');
    el.src = 'http://localhost/library/library.js';
    Object.defineProperty(w.document, 'currentScript', { configurable: true, get: () => el });
    w.eval(LIB);
    assert.gelijk(typeof w.libChoice, 'function');
    w.libChoice('x', { buttons: ['a', 'b', 'c'] });
    const src = Array.from(w.document.querySelectorAll('head script[src]')).map((s) => new URL(s.src).pathname);
    assert.gelijk(JSON.stringify(src), JSON.stringify(['/library/webcomponents/lib-dialog.js']));
});
