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
    // Annuleren grijs, elke actie in de kleur van de hoofdknop (niet alleen de primary).
    assert.gelijk(k.map((b) => b.className).join('|'), 'btn-cancel|btn-primary|btn-primary|btn-primary');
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

suite('lib-dialog: knoppen in de voet — de knop zegt wat er gebeurt, Annuleren links en grijs');

test('libConfirm zonder knopteksten: Annuleren en Doorgaan, geen Ja/Nee', () => {
    const w = pagina();
    w.libConfirm('Doorgaan met de export?');
    const k = knoppen(w);
    assert.gelijk(k.map((b) => b.className + '=' + b.textContent).join('|'), 'btn-cancel=Annuleren|btn-primary=Doorgaan');
});

test('libConfirm met confirmText: de actie op de knop', () => {
    const w = pagina();
    w.libConfirm('Dit record verwijderen?', { confirmText: 'Verwijderen', type: 'danger' });
    assert.gelijk(knoppen(w).map((b) => b.textContent).join('|'), 'Annuleren|Verwijderen');
});

test('libPrompt zonder knopteksten: Annuleren en Doorgaan, geen OK', () => {
    const w = pagina();
    w.libPrompt('Naam:');
    assert.gelijk(knoppen(w).map((b) => b.className + '=' + b.textContent).join('|'), 'btn-cancel=Annuleren|btn-primary=Doorgaan');
});

test('library.css: de voet is een flexrij naar rechts, .btn-cancel vooraan en links', () => {
    const css = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'library.css'), 'utf8');
    const voet = /lib-dialog > \[slot="footer"\] \{([^}]*)\}/.exec(css);
    assert.waar(!!voet, 'regel voor lib-dialog > [slot="footer"]');
    assert.waar(/display:\s*flex/.test(voet[1]) && /justify-content:\s*flex-end/.test(voet[1]) && /flex:\s*1/.test(voet[1]), voet[1]);
    const annuleer = /lib-dialog > \[slot="footer"\] > \.btn-cancel[^{]*\{([^}]*)\}/.exec(css);
    assert.waar(!!annuleer && /order:\s*-1/.test(annuleer[1]) && /margin-right:\s*auto/.test(annuleer[1]), 'Annuleren vooraan en links');
});

test('geen Ja/Nee meer in de vragen van het platform (confirmText/cancelText)', () => {
    const PLATFORM = path.join(__dirname, '..', '..', '..');
    const mappen = ['cma', 'cma/assets/js', 'cma/tools', 'cma/wizards', 'cma/webcomponents', 'library', 'library/webcomponents'];
    const treffers = [];
    for (const map of mappen) {
        for (const f of fs.readdirSync(path.join(PLATFORM, map))) {
            if (!/\.(js|php|inc)$/.test(f) || /\.min\.js$/.test(f)) continue;
            const src = fs.readFileSync(path.join(PLATFORM, map, f), 'utf8');
            const m = src.match(/(confirmText|cancelText)\s*:\s*["'](Ja|Nee|OK|Ok)\b[^"']*["']/g);
            if (m) treffers.push(map + '/' + f + ': ' + m.join(', '));
        }
    }
    assert.gelijk(JSON.stringify(treffers), '[]');
});

test('instellingen met data-confirm vragen het met libConfirm en de knop Opslaan, niet met window.confirm', () => {
    const src = fs.readFileSync(path.join(__dirname, '..', '..', 'tools', 'tools_settings.php'), 'utf8');
    assert.onwaar(/window\.confirm\(/.test(src), 'geen window.confirm');
    assert.waar(/libConfirm\(el\.getAttribute\('data-confirm'\)[\s\S]{0,200}confirmText: 'Opslaan'/.test(src), 'libConfirm met Opslaan');
});

suite('lib-dialog: een eigen klasse op de knop van een vraag (confirmClass, class)');

// De site geeft een knop per soort een icoon (prullenbak bij Verwijderen, diskette bij Opslaan); daarvoor moet de knop van een
// vraag een klasse kunnen krijgen naast btn-primary.
test('libConfirm: confirmClass komt naast btn-primary; Annuleren blijft btn-cancel', () => {
    const w = pagina();
    w.libConfirm('Dit bestand verwijderen?', { confirmText: 'Verwijderen', type: 'danger', confirmClass: 'btn-delete' });
    assert.gelijk(knoppen(w).map((b) => b.className).join('|'), 'btn-cancel|btn-primary btn-delete');
});

test('libPrompt: confirmClass op de actieknop', () => {
    const w = pagina();
    w.libPrompt('Naam van de lijst', { confirmText: 'Opslaan', confirmClass: 'btn-save' });
    assert.gelijk(knoppen(w).map((b) => b.className).join('|'), 'btn-cancel|btn-primary btn-save');
});

test('libChoice: class per knop', () => {
    const w = pagina();
    w.libChoice('Wat wil je doen?', { buttons: [{ label: 'Annuleren', value: null, cancel: true }, { label: 'Verwijderen', value: 'weg', class: 'btn-delete' }, 'Bewaren'] });
    assert.gelijk(knoppen(w).map((b) => b.className).join('|'), 'btn-cancel|btn-primary btn-delete|btn-primary');
});

test('zonder klasse of met iets dat geen klassenaam is: alleen de vaste klasse', () => {
    const w = pagina();
    w.libConfirm('Doorgaan?', { confirmClass: '" onclick="x()' });
    assert.gelijk(knoppen(w).map((b) => b.className).join('|'), 'btn-cancel|btn-primary');
    assert.gelijk(knoppen(w)[1].getAttribute('onclick'), "this.closest('lib-dialog').close(true)");
});
