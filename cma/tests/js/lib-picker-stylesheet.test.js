/**
 * lib-datepicker en lib-timepicker: één gedeeld stylesheet voor alle exemplaren op de pagina (adoptedStyleSheets), geen
 * <style> per exemplaar; zoals lib-combo (lib-combo-stylesheet.test.js).
 *
 * - Alle exemplaren krijgen hetzelfde CSSStyleSheet-object; in de shadow root staat geen <style>.
 * - Het eigen blad staat vóór de gedeelde stijlen van LibSharedStyles: daar stond de <style> in de cascade ook, dus het
 *   uiterlijk blijft gelijk. In de browser nagemeten: de storybook (dicht, open, donker) is pixelgelijk.
 * - Verplaatsen geeft geen dubbele bladen (de datepicker had er na een verplaatsing 6, waarvan 3 dubbel).
 * - Zonder constructable stylesheets: een eigen <style> per exemplaar, zoals vroeger.
 * - Verplicht (data-required): de rode streep ligt over de linkerrand, het veld blijft even groot als een gewoon veld.
 * - Breedte in ch: de hele placeholder en een volledige waarde passen bij elk lettertype.
 * - De CSS staat binnen de guard (twee keer laden geeft geen fout) en heeft de css-markering (de build verkleint hem).
 *
 * jsdom kent geen adoptedStyleSheets: CSSStyleSheet en adoptedStyleSheets worden hier nagebootst.
 *
 * Run: node tests/js/run.js lib-picker-stylesheet
 */
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { JSDOM } = require('jsdom');

const WC = path.join(__dirname, '..', '..', '..', 'library', 'webcomponents');

function pagina(naam, html, { metAdoptie }) {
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
        + ['lib-shared-styles.js', naam + '.js'].map((f) => fs.readFileSync(path.join(WC, f), 'utf8')).join('\n;\n');
    doc.body.appendChild(s);
    const klaar = doc.readyState === 'loading'
        ? new Promise((r) => doc.addEventListener('DOMContentLoaded', r, { once: true }))
        : Promise.resolve();
    return klaar.then(() => ({ window, doc }));
}

const SOORTEN = [
    { naam: 'lib-datepicker', klasse: '.datepicker-input', constante: 'LIB_DATEPICKER_CSS' },
    { naam: 'lib-timepicker', klasse: '.timepicker-input', constante: 'LIB_TIMEPICKER_CSS' },
];

for (const { naam, klasse, constante } of SOORTEN) {
    const tag = (id, attr = '') => `<${naam} id="${id}" ${attr}></${naam}>`;

    suite(naam + ': één gedeeld stylesheet');

    test('alle exemplaren delen één blad met de CSS; geen <style> in de shadow root', async () => {
        const { doc } = await pagina(naam, tag('a') + tag('b', 'disabled') + tag('c', 'readonly value="10:00"'), { metAdoptie: true });
        const [a, b, c] = ['a', 'b', 'c'].map((id) => doc.getElementById(id));
        const blad = a.shadowRoot.adoptedStyleSheets[0];
        assert.waar(Boolean(blad && blad.css && blad.css.includes(':host') && blad.css.includes(klasse)), 'het blad heeft de eigen CSS');
        assert.waar(b.shadowRoot.adoptedStyleSheets[0] === blad && c.shadowRoot.adoptedStyleSheets[0] === blad, 'hetzelfde object');
        for (const x of [a, b, c]) assert.gelijk(x.shadowRoot.querySelectorAll('style').length, 0, x.id + ': geen <style>');
    });

    test('het eigen blad staat vóór de gedeelde stijlen (de plaats van de oude <style> in de cascade)', async () => {
        const { doc } = await pagina(naam, tag('a'), { metAdoptie: true });
        const bladen = doc.getElementById('a').shadowRoot.adoptedStyleSheets;
        assert.waar(bladen[0].css.includes(klasse), 'eerste blad is het eigen blad');
        assert.waar(bladen.slice(1).every((b) => !b.css.includes(klasse)), 'de rest zijn de gedeelde stijlen');
    });

    test('verplaatsen geeft geen dubbele bladen', async () => {
        const { doc } = await pagina(naam, '<div id="d">' + tag('a') + '</div>', { metAdoptie: true });
        const x = doc.getElementById('a');
        const aantal = x.shadowRoot.adoptedStyleSheets.length;
        doc.body.appendChild(x);
        doc.getElementById('d').appendChild(x);
        const bladen = x.shadowRoot.adoptedStyleSheets;
        assert.gelijk(new Set(bladen).size, bladen.length, 'elk blad één keer: ' + bladen.length);
        assert.gelijk(bladen.length, aantal, 'evenveel bladen als vóór het verplaatsen');
        assert.waar(bladen[0].css.includes(klasse), 'eigen blad nog steeds vooraan');
    });

    test('twintig exemplaren: geen nieuw blad meer na het eerste', async () => {
        const { window, doc } = await pagina(naam, tag('eerste'), { metAdoptie: true });
        const voor = window.__gemaakt;
        doc.body.insertAdjacentHTML('beforeend', `<${naam}></${naam}>`.repeat(20));
        const bladen = new Set(Array.from(doc.querySelectorAll(naam)).map((x) => x.shadowRoot.adoptedStyleSheets[0]));
        assert.gelijk(bladen.size, 1);
        assert.gelijk(window.__gemaakt - voor, 0, 'nieuwe CSSStyleSheets voor twintig exemplaren');
    });

    test('zonder constructable stylesheets: een eigen <style>, zoals vroeger', async () => {
        const { doc } = await pagina(naam, tag('a'), { metAdoptie: false });
        const st = Array.from(doc.getElementById('a').shadowRoot.querySelectorAll('style')).find((x) => x.textContent.includes(klasse));
        assert.waar(Boolean(st), 'inline <style> met de eigen CSS');
    });

    test('de CSS staat binnen de guard (twee keer laden geeft geen fout) met de css-markering', () => {
        const bron = fs.readFileSync(path.join(WC, naam + '.js'), 'utf8');
        const guard = bron.indexOf(`if (!customElements.get('${naam}')) {`);
        const css = bron.indexOf(`const ${constante} = /* css */ \``);
        assert.waar(guard > 0 && css > guard, constante + ' staat na het begin van de guard');
        const ctx = vm.createContext({ customElements: { get: () => true } });
        vm.runInContext(bron, ctx);
        vm.runInContext(bron, ctx);
        assert.onwaar(/this\.shadowRoot\.innerHTML = `\s*<style>/.test(bron), 'render() zet niet meer altijd een <style>');
    });

    test('verplicht: de rode streep ligt over de rand, het veld wordt er niet breder van', () => {
        // Een border-left van 3px op de wrapper kwam naast de rand van 1px van :host: een verplicht veld was 3px breder
        // dan een gewoon veld (gemeten 116 tegen 119 px), ook gevuld. Nu een ::before over de rand heen.
        const bron = fs.readFileSync(path.join(WC, naam + '.js'), 'utf8');
        const wrapper = klasse.replace('-input', '-wrapper');
        assert.onwaar(new RegExp(':host\\(\\[data-required="true"\\]\\)\\s*\\' + wrapper + '[^{]*\\{\\s*border-left').test(bron), 'geen border-left op de wrapper');
        const regel = new RegExp(':host\\(\\[data-required="true"\\]:not\\(\\[readonly\\]\\)\\)\\s*\\' + wrapper + ':not\\(:has\\(\\' + klasse + ':not\\(:placeholder-shown\\)\\)\\)::before\\s*\\{([^}]*)\\}').exec(bron);
        assert.waar(Boolean(regel), 'streep als ::before, alleen leeg en niet alleen-lezen');
        assert.waar(/position:\s*absolute/.test(regel[1]) && /left:\s*-1px/.test(regel[1]) && /width:\s*3px/.test(regel[1]), 'absoluut, over de rand: ' + regel[1].replace(/\s+/g, ' '));
    });

    test('breedte in ch: de hele placeholder en een volledige waarde passen, ook bij een ander lettertype', () => {
        // Was 90/75px (datum) en 55/50px (tijd): op de site (16px) werd "dd-mm-yyyy" afgesneden tot "dd-mm-yyy" en
        // "uu:mm" tot "uu:mr". In Chrome nagemeten met Trebuchet MS (13 en 16px) en het terugvallettertype: past.
        const bron = fs.readFileSync(path.join(WC, naam + '.js'), 'utf8');
        const ch = naam === 'lib-datepicker' ? '11.5' : '6.75';
        const invoer = new RegExp('\\n\\s*\\' + klasse + ' \\{[^}]*width: calc\\(' + ch.replace('.', '\\.') + 'ch \\+ 12px\\)');
        const klein = new RegExp(':host\\(\\[small\\]\\) \\' + klasse + ' \\{[^}]*width: calc\\(' + ch.replace('.', '\\.') + 'ch \\+ 10px\\)');
        assert.waar(invoer.test(bron), 'invoerveld calc(' + ch + 'ch + 12px)');
        assert.waar(klein.test(bron), 'small calc(' + ch + 'ch + 10px)');
        // small: kleinere letter relatief aan het veld, dus ook smaller (met --font-size-sm was small op de site even groot)
        assert.waar(new RegExp(':host\\(\\[small\\]\\) \\' + klasse + ' \\{[^}]*font-size: 0\\.85em').test(bron), 'small font-size 0.85em');
    });

    test('de build verkleint de CSS (minifyJs)', async () => {
        const { minifyJs } = require(path.join(__dirname, '..', '..', 'tools', 'minify-js.js'));
        const r = await minifyJs(fs.readFileSync(path.join(WC, naam + '.js'), 'utf8'));
        const code = typeof r === 'string' ? r : r.code;
        assert.waar(code.includes(':host{'), 'CSS zonder spaties');
        assert.onwaar(/:host \{\s*\n/.test(code), 'geen onverkleinde CSS meer');
    });
}
