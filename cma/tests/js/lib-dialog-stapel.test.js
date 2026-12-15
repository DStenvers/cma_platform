/**
 * lib-dialog stapelen: elk volgend venster schuift per niveau LibDialog.stackOffset omlaag en LibDialog.stackOffsetX naar
 * rechts (default: even ver als omlaag). Gevraagd voor vensters van hetzelfde formaat die elkaar anders volledig bedekken:
 * het tweede een halve titelbalk omlaag, het derde daar weer een halve titelbalk onder (stackOffset 16, stackOffsetX 0).
 *
 * Run: node tests/js/run.js lib-dialog-stapel
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const DIALOG = path.join(__dirname, '..', '..', '..', 'library', 'webcomponents', 'lib-dialog.js');

function pagina(instelling) {
    const dom = new JSDOM(
        '<!doctype html><html><body>'
        + ['een', 'twee', 'drie'].map((n) => '<lib-dialog id="' + n + '" heading="' + n + '"><p>' + n + '</p></lib-dialog>').join('')
        + '<script>' + fs.readFileSync(DIALOG, 'utf8') + '\n' + instelling + '</script></body></html>',
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/' });
    const doc = dom.window.document;
    ['een', 'twee', 'drie'].forEach((id) => doc.getElementById(id).open());
    const stap = (id) => {
        const b = doc.getElementById(id).shadowRoot.querySelector('.dialog-backdrop');
        return [b.style.getPropertyValue('--lib-dialog-stack-offset-x'), b.style.getPropertyValue('--lib-dialog-stack-offset'), b.classList.contains('stacked')];
    };
    return { doc, stap };
}

suite('lib-dialog: gestapelde vensters verspringen');

test('halve titelbalk recht omlaag: stackOffset 16, stackOffsetX 0', () => {
    const { stap } = pagina('LibDialog.stack = true; LibDialog.stackOffset = 16; LibDialog.stackOffsetX = 0;');
    assert.diepgelijk(stap('een'), ['0px', '0px', false], 'het onderste ligt gewoon in het midden');
    assert.diepgelijk(stap('twee'), ['0px', '16px', true], 'het tweede een halve titelbalk omlaag');
    assert.diepgelijk(stap('drie'), ['0px', '32px', true], 'het derde daar weer een halve titelbalk onder');
});

test('zonder stackOffsetX: even ver naar rechts als omlaag (zoals voorheen)', () => {
    const { stap } = pagina('LibDialog.stack = true;');
    assert.diepgelijk(stap('twee'), ['24px', '24px', true]);
    assert.diepgelijk(stap('drie'), ['48px', '48px', true]);
});

test('sluit het middelste: het bovenste schuift een plaats op', () => {
    const { doc, stap } = pagina('LibDialog.stack = true; LibDialog.stackOffset = 16; LibDialog.stackOffsetX = 0;');
    doc.getElementById('twee').close();
    assert.diepgelijk(stap('drie'), ['0px', '16px', true]);
    assert.diepgelijk(stap('twee'), ['0px', '0px', false]);
});

test('stapelen uit (standaard): niets verschuift', () => {
    const { stap } = pagina('');
    assert.diepgelijk(stap('drie'), ['0px', '0px', false]);
});

test('de CSS gebruikt de aparte stap naar rechts', () => {
    const bron = fs.readFileSync(DIALOG, 'utf8');
    assert.waar(bron.includes('translate: var(--lib-dialog-stack-offset-x, var(--lib-dialog-stack-offset, 0px)) var(--lib-dialog-stack-offset, 0px);'));
    assert.waar(bron.includes('LibDialog.stackOffsetX = null;'));
});

test('een nieuwe vraag vervangt een open vraag: de eerste krijgt zijn antwoord (false) en staat niet meer op de stapel', async () => {
    const dom = new JSDOM('<!doctype html><html><body><script>' + fs.readFileSync(DIALOG, 'utf8') + '</script></body></html>',
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/' });
    const w = dom.window;
    let eerste = 'open';
    w.LibDialog.confirm('Eerste vraag?').then((antwoord) => { eerste = antwoord; });
    w.LibDialog.confirm('Tweede vraag?');
    await new Promise((klaar) => setTimeout(klaar, 0));
    assert.gelijk(eerste, false, 'de eerste await loopt af in plaats van eeuwig te wachten');
    assert.gelijk(w.LibDialog._open.length, 1, 'alleen de tweede staat nog open');
    assert.gelijk(w.document.querySelectorAll('lib-dialog[data-programmatic]').length, 1);
});
