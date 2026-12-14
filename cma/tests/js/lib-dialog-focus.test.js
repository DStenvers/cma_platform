/**
 * lib-dialog: de focus bij het openen.
 *
 * Een dialoog met een formulier zette de focus op het eerste focusbare element, ook als dat een knop was. En stond de focus
 * nog in een invoerveld op de pagina (een zoekveld, de cel-editor van een werkblad), dan kwam wat je typte daar terecht en
 * niet in de dialoog: lastig invullen. Nu gaat de focus naar het eerste wijzigbare veld van de dialoog (geen knop, niet
 * uitgeschakeld, niet alleen-lezen, niet verborgen); zonder zo'n veld naar het eerste focusbare element; en de focus verlaat
 * altijd het veld buiten de dialoog.
 *
 * Run: node tests/js/run.js lib-dialog-focus
 */
const fs = require('fs');
const path = require('path');
const assert = require('assert');
const { JSDOM } = require('jsdom');

const DIALOG = path.join(__dirname, '..', '..', '..', 'library', 'webcomponents', 'lib-dialog.js');

/** Een pagina met een veld buiten de dialoog dat de focus heeft, en een dialoog met de gegeven inhoud. */
function pagina(inhoud) {
    const dom = new JSDOM(
        '<!doctype html><html><body><input id="buiten" type="text"><lib-dialog heading="Test">' + inhoud + '</lib-dialog>' +
        '<script>' + fs.readFileSync(DIALOG, 'utf8') + '</script></body></html>',
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/' }
    );
    const doc = dom.window.document;
    doc.getElementById('buiten').focus();
    return { win: dom.window, doc: doc, dlg: doc.querySelector('lib-dialog') };
}

/** Opent de dialoog en wacht tot de focus is gezet (requestAnimationFrame). */
function open(p) {
    p.dlg.open();
    return new Promise((klaar) => p.win.requestAnimationFrame(() => p.win.setTimeout(klaar, 0)));
}

suite('lib-dialog: focus bij het openen');

test('het eerste wijzigbare veld, niet de knop ervoor', () => {
    const p = pagina('<button type="button" id="knop">Wijzig</button><input id="naam" type="text">');
    assert.strictEqual(p.doc.activeElement.id, 'buiten');
    return open(p).then(() => assert.strictEqual(p.doc.activeElement.id, 'naam'));
});

test('slaat uitgeschakelde, alleen-lezen, verborgen en niet-tekstvelden over', () => {
    const p = pagina('<input type="hidden" name="h"><input id="uit" disabled><input id="ro" readonly><div hidden><input id="weg"></div>' +
        '<input type="checkbox" id="vink"><select id="keuze"><option>a</option></select>');
    return open(p).then(() => assert.strictEqual(p.doc.activeElement.id, 'keuze'));
});

test('een tekstvak telt ook', () => {
    const p = pagina('<button type="button">x</button><textarea id="tekst"></textarea>');
    return open(p).then(() => assert.strictEqual(p.doc.activeElement.id, 'tekst'));
});

test('zonder wijzigbaar veld: het eerste focusbare element, en het veld buiten de dialoog heeft de focus niet meer', () => {
    const p = pagina('<p>Alleen tekst</p><button type="button" id="ok">OK</button>');
    return open(p).then(() => {
        assert.strictEqual(p.doc.activeElement.id, 'ok');
        assert.notStrictEqual(p.doc.activeElement.id, 'buiten');
    });
});

test('zonder iets focusbaars in de inhoud: de focus verlaat het veld buiten de dialoog', () => {
    const p = pagina('<p>Alleen tekst</p>');
    return open(p).then(() => assert.notStrictEqual(p.doc.activeElement.id, 'buiten'));
});

suite('lib-dialog: opmaak van buitenaf (::part)');

test('venster, titelbalk, titel, inhoud en voet zijn als part te stylen', () => {
    const p = pagina('<p>x</p>');
    const parts = Array.from(p.dlg.shadowRoot.querySelectorAll('[part]')).map((el) => el.getAttribute('part'));
    for (const naam of ['content', 'header', 'title', 'body', 'footer']) {
        assert.ok(parts.includes(naam), 'part "' + naam + '" ontbreekt');
    }
});

suite('lib-dialog: Enter');

/** Enter op een element in de dialoog, zoals de browser hem verstuurt (bubbelt naar het document). */
function enter(p, el) {
    const ev = new p.win.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
    el.dispatchEvent(ev);
    return ev;
}

test('zonder formulier: Enter bevestigt en sluit', () => {
    const p = pagina('<input id="naam" type="text">');
    let bevestigd = null;
    p.dlg.addEventListener('dialog-close', (e) => { bevestigd = e.detail.confirmed; });
    return open(p).then(() => {
        enter(p, p.doc.getElementById('naam'));
        assert.strictEqual(p.dlg.isOpen, false);
        assert.strictEqual(bevestigd, true);
    });
});

test('in een formulier: Enter verstuurt het formulier (submit-handler loopt) en het venster blijft open', () => {
    const p = pagina('<form id="f" novalidate><input id="naam" type="text"></form>' +
        '<div slot="footer"><button type="submit" form="f">Opslaan</button></div>');
    let verstuurd = 0;
    p.doc.getElementById('f').addEventListener('submit', (e) => { e.preventDefault(); verstuurd++; });
    return open(p).then(() => {
        const ev = enter(p, p.doc.getElementById('naam'));
        assert.strictEqual(verstuurd, 1, 'een keer verstuurd');
        assert.ok(ev.defaultPrevented, 'geen tweede, impliciete verzending door de browser');
        assert.strictEqual(p.dlg.isOpen, true, 'de submit-handler beslist over sluiten');
    });
});

test('een Enter die een control zelf afhandelde (preventDefault, bv. lib-combo kiest): niets met het venster of het formulier', () => {
    const p = pagina('<form id="f"><input id="naam" type="text"></form>');
    let verstuurd = 0;
    p.doc.getElementById('f').addEventListener('submit', (e) => { e.preventDefault(); verstuurd++; });
    const naam = p.doc.getElementById('naam');
    naam.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); } });
    return open(p).then(() => {
        enter(p, naam);
        assert.strictEqual(verstuurd, 0);
        assert.strictEqual(p.dlg.isOpen, true);
    });
});

suite('lib-dialog: Escape');

function escape(p, el) {
    const ev = new p.win.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
    el.dispatchEvent(ev);
    return ev;
}

test('Escape sluit het venster (niet bevestigd)', () => {
    const p = pagina('<input id="naam" type="text">');
    return open(p).then(() => {
        escape(p, p.doc.getElementById('naam'));
        assert.strictEqual(p.dlg.isOpen, false);
    });
});

test('een Escape die een control zelf afhandelde (lib-combo sluit zijn lijst): het venster blijft open', () => {
    const p = pagina('<input id="naam" type="text">');
    const naam = p.doc.getElementById('naam');
    naam.addEventListener('keydown', (e) => { if (e.key === 'Escape') { e.preventDefault(); } });
    return open(p).then(() => {
        escape(p, naam);
        assert.strictEqual(p.dlg.isOpen, true);
    });
});
