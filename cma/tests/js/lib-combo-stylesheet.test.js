/**
 * lib-combo: één gedeeld stylesheet voor alle combo's op de pagina (adoptedStyleSheets), geen <style> per exemplaar.
 *
 * - Alle combo's krijgen hetzelfde CSSStyleSheet-object (per icoonset); in de shadow root staat geen <style>.
 * - Het blad staat vóór de gedeelde stijlen van LibSharedStyles: daar stond de <style> in de cascade ook (een <style> in de
 *   shadow root gaat vóór de adoptedStyleSheets), dus het uiterlijk blijft gelijk. In de browser nagemeten: de storybook
 *   (dicht, open, ajax, uitgeschakeld, donker) is pixelgelijk.
 * - Verplaatsen (bv. in een lib-field) neemt de gedeelde stijlen opnieuw aan; daarna staat elk blad er één keer in.
 * - Zonder constructable stylesheets: een eigen <style> per combo, zoals vroeger.
 * - De CSS staat binnen de guard (twee keer laden geeft geen fout) en heeft de css-markering (de build verkleint hem).
 *
 * jsdom kent geen adoptedStyleSheets: CSSStyleSheet en adoptedStyleSheets worden hier nagebootst.
 *
 * Run: node tests/js/run.js lib-combo-stylesheet
 */
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { JSDOM } = require('jsdom');

const WC = path.join(__dirname, '..', '..', '..', 'library', 'webcomponents');
const COMBO = path.join(WC, 'lib-combo.js');

function pagina(html, { metAdoptie }) {
    const dom = new JSDOM(`<!doctype html><html><body>${html}</body></html>`,
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/cma/tools/storybook.php' });
    const { window } = dom;
    const doc = window.document;
    if (metAdoptie) {
        window.__gemaakt = 0;
        window.CSSStyleSheet = class { constructor() { window.__gemaakt++; } replaceSync(css) { this.css = css; } };
        for (const proto of [window.Document.prototype, window.ShadowRoot.prototype]) {
            Object.defineProperty(proto, 'adoptedStyleSheets', {
                configurable: true,
                get() { return this.__adopted || []; },
                set(v) { this.__adopted = Array.from(v); },
            });
        }
    }
    const s = doc.createElement('script');
    s.textContent = 'var cmaLog = { log() {}, warn() {}, error() {} };\n'
        + ['lib-shared-styles.js', 'lib-combo.js', 'lib-field.js'].map((f) => fs.readFileSync(path.join(WC, f), 'utf8')).join('\n;\n');
    doc.body.appendChild(s);
    const klaar = doc.readyState === 'loading'
        ? new Promise((r) => doc.addEventListener('DOMContentLoaded', r, { once: true }))
        : Promise.resolve();
    return klaar.then(() => ({ window, doc }));
}

suite('lib-combo: één gedeeld stylesheet');

test('alle combo\'s delen één blad met de CSS; geen <style> in de shadow root', async () => {
    const { doc } = await pagina('<lib-combo id="a"></lib-combo><lib-combo id="b" disabled></lib-combo><lib-combo id="c" multiple></lib-combo>', { metAdoptie: true });
    const [a, b, c] = ['a', 'b', 'c'].map((id) => doc.getElementById(id));
    const blad = a.shadowRoot.adoptedStyleSheets[0];
    assert.waar(Boolean(blad && blad.css && blad.css.includes(':host') && blad.css.includes('.combo-display')), 'het blad heeft de combo-CSS');
    assert.waar(b.shadowRoot.adoptedStyleSheets[0] === blad && c.shadowRoot.adoptedStyleSheets[0] === blad, 'hetzelfde object');
    for (const x of [a, b, c]) {
        assert.gelijk(x.shadowRoot.querySelectorAll('style').length, 0, x.id + ': geen <style>');
    }
});

test('het combo-blad staat vóór de gedeelde stijlen (de plaats van de oude <style> in de cascade)', async () => {
    const { doc } = await pagina('<lib-combo id="a"></lib-combo>', { metAdoptie: true });
    const bladen = doc.getElementById('a').shadowRoot.adoptedStyleSheets;
    assert.waar(bladen.length > 1, 'combo-blad + gedeelde stijlen: ' + bladen.length);
    assert.waar(bladen[0].css.includes('.combo-display'), 'eerste blad is dat van de combo');
    assert.waar(bladen.slice(1).every((b) => !b.css.includes('.combo-display')), 'de rest zijn de gedeelde stijlen');
});

test('verplaatsen (in een lib-field) geeft geen dubbele bladen', async () => {
    const { doc } = await pagina('<lib-field label="Tabel"><lib-combo id="a"></lib-combo></lib-field>', { metAdoptie: true });
    const c = doc.getElementById('a');
    doc.body.appendChild(c);   // nog eens verplaatsen
    const bladen = c.shadowRoot.adoptedStyleSheets;
    assert.gelijk(new Set(bladen).size, bladen.length, 'elk blad één keer: ' + bladen.length);
    assert.waar(bladen[0].css.includes('.combo-display'), 'combo-blad nog steeds vooraan');
});

test('twintig combo\'s: geen nieuw blad meer na de eerste combo', async () => {
    const { window, doc } = await pagina('<lib-combo></lib-combo>', { metAdoptie: true });   // de eerste maakt de bladen
    const voor = window.__gemaakt;
    doc.body.insertAdjacentHTML('beforeend', '<lib-combo></lib-combo>'.repeat(20));
    const bladen = new Set(Array.from(doc.querySelectorAll('lib-combo')).map((x) => x.shadowRoot.adoptedStyleSheets[0]));
    assert.gelijk(bladen.size, 1);
    assert.gelijk(window.__gemaakt - voor, 0, 'nieuwe CSSStyleSheets voor twintig combo\'s');
});

test('zonder constructable stylesheets: een eigen <style> per combo, zoals vroeger', async () => {
    const { doc } = await pagina('<lib-combo id="a"></lib-combo>', { metAdoptie: false });
    const st = doc.getElementById('a').shadowRoot.querySelector('style');
    assert.waar(Boolean(st && st.textContent.includes('.combo-display')), 'inline <style> met de combo-CSS');
});

suite('lib-combo: de CSS in de bron');

test('binnen de guard (twee keer laden geeft geen fout) en met de css-markering', () => {
    const bron = fs.readFileSync(COMBO, 'utf8');
    const guard = bron.indexOf("if (!customElements.get('lib-combo')) {");
    const css = bron.indexOf('const LIB_COMBO_CSS = /* css */ `');
    assert.waar(guard > 0 && css > guard, 'LIB_COMBO_CSS staat na het begin van de guard');
    const ctx = vm.createContext({ customElements: { get: () => true } });
    vm.runInContext(bron, ctx);
    vm.runInContext(bron, ctx);   // gooide met een const op het hoogste niveau: "has already been declared"
    assert.onwaar(/this\.shadowRoot\.innerHTML = `\s*<style>/.test(bron), 'render() zet niet meer altijd een <style>');
});

test('de build verkleint de combo-CSS (minifyJs)', async () => {
    const { minifyJs } = require(path.join(__dirname, '..', '..', 'tools', 'minify-js.js'));
    const r = await minifyJs(fs.readFileSync(COMBO, 'utf8'));
    const code = typeof r === 'string' ? r : r.code;
    assert.waar(code.includes(':host{'), 'CSS zonder spaties');
    assert.onwaar(/:host \{\s*\n/.test(code), 'geen onverkleinde CSS meer');
});

test('het vak is 26px hoog inclusief rand en opvulling (border-box), net als lib-datepicker', () => {
    const bron = fs.readFileSync(COMBO, 'utf8');
    const regel = /\n\s*\.combo-display \{([^}]*)\}/.exec(bron);
    assert.waar(!!regel, 'regel .combo-display');
    assert.waar(/box-sizing:\s*border-box/.test(regel[1]) && /min-height:\s*26px/.test(regel[1]), regel && regel[1]);
});
