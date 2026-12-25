/**
 * libToast met { html: true }: een melding met een link kan een toast zijn in plaats van een dialoog. Wat iets uitvoert
 * (script, on…-attributen, javascript:-links) gaat eruit; zonder html blijft de melding tekst. Met { id } vervangt een melding de
 * vorige met dezelfde id (de wachter bij onderhoud in error-handler.js: één melding, en daarna "weer beschikbaar").
 *
 * Run: node tests/js/run.js toast-html
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');
const TOASTER = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'webcomponents', 'lib-toaster.js'), 'utf8');

function pagina() {
    const dom = new JSDOM('<!doctype html><html><body></body></html>', { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/' });
    const s = dom.window.document.createElement('script');
    s.textContent = TOASTER;
    dom.window.document.body.appendChild(s);
    return dom.window;
}
const inhoud = (toast) => toast.querySelector('.toast-content');

suite('libToast: opties html en id');

test('zonder html is de melding tekst', () => {
    const w = pagina();
    const t = w.libToast.info('<a href="/x">link</a>');
    assert.gelijk(inhoud(t).querySelector('a'), null);
    assert.gelijk(inhoud(t).textContent, '<a href="/x">link</a>');
});

test('met { html: true } staat er een echte link', () => {
    const w = pagina();
    const t = w.libToast.success('Opgeslagen. <a href="/lijst.php">Naar de lijst</a>', { html: true, duration: 0 });
    const a = inhoud(t).querySelector('a');
    assert.waar(!!a, 'link aanwezig');
    assert.gelijk(a.getAttribute('href'), '/lijst.php');
    assert.gelijk(t.className, 'toast success');
    assert.gelijk(t.querySelector('.toast-timer'), null, 'duration 0 uit het object: blijft staan');
});

test('show(bericht, type, { html, duration }) werkt ook', () => {
    const w = pagina();
    const t = w.libToast.show('<strong>Let op</strong>', 'warning', { html: true, duration: 6000 });
    assert.gelijk(inhoud(t).querySelector('strong').textContent, 'Let op');
    assert.gelijk(t.querySelector('.toast-timer').style.getPropertyValue('--toast-duration'), '6000ms');
});

test('een getal blijft de duur, zoals voorheen', () => {
    const w = pagina();
    const t = w.libToast.info('Tekst', 0);
    assert.gelijk(t.querySelector('.toast-timer'), null);
});

test('een melding met dezelfde id vervangt de vorige, een andere id of geen id niet', () => {
    const w = pagina();
    const doos = () => w.document.querySelector('lib-toaster').shadowRoot.getElementById('container');
    w.libToast.info('Los');
    const eerste = w.libToast.warning('De website wordt bijgewerkt.', { id: 'onderhoud', duration: 0 });
    w.libToast.warning('De website wordt bijgewerkt.', { id: 'onderhoud', duration: 0 });
    w.libToast.info('Ander voorval', { id: 'iets-anders', duration: 0 });
    assert.gelijk(doos().querySelectorAll('.toast[data-id="onderhoud"]').length, 1, 'tweede keer: nog één melding');
    assert.gelijk(eerste.parentNode, null, 'de eerste is weg');
    assert.gelijk(doos().querySelectorAll('.toast').length, 3, 'de melding zonder id en die met een andere id blijven');
    const terug = w.libToast.success('De website is weer beschikbaar.', { id: 'onderhoud' });
    const metId = doos().querySelectorAll('.toast[data-id="onderhoud"]');
    assert.gelijk(metId.length, 1);
    assert.gelijk(metId[0], terug);
    assert.gelijk(terug.className, 'toast success', 'het vervolg vervangt de waarschuwing');
    assert.waar(!!terug.querySelector('.toast-timer'), 'zonder duration: de standaardduur');
});

test('script, on…-attributen en javascript:-links gaan eruit', () => {
    const w = pagina();
    const t = w.libToast.info('<a href="javascript:alert(1)" onclick="x()">a</a><img src="x" onerror="y()"><script>z()</script><a href=" JaVa\tscript:1">b</a>', { html: true });
    const c = inhoud(t);
    assert.gelijk(c.querySelector('script'), null);
    assert.gelijk(c.querySelector('a').getAttribute('href'), null);
    assert.gelijk(c.querySelector('a').getAttribute('onclick'), null);
    assert.gelijk(c.querySelector('img').getAttribute('onerror'), null);
    assert.gelijk(c.querySelectorAll('a')[1].getAttribute('href'), null);
});
