/**
 * libTooltip (library/library.js): de tooltip van data-tooltip staat altijd bovenop. Een ::after uit CSS komt niet boven
 * een stapelcontext van een voorouder uit; libTooltip zet de tekst in één element met position:fixed in body, met een
 * z-index boven de hoogste op de pagina (lib_getMaxZIndex). De CSS-regels (terugval zonder JS) staan in
 * lib-components.css, zodat de front-end ze zonder eigen kopie heeft.
 *
 * Run: node tests/js/run.js lib-tooltip
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const ROOT = path.join(__dirname, '..', '..', '..', 'library');
const LIB = fs.readFileSync(path.join(ROOT, 'library.js'), 'utf8');

function pagina(body) {
    const dom = new JSDOM('<!doctype html><html><body>' + body + '</body></html>',
        { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/pagina.php' });
    const s = dom.window.document.createElement('script');
    s.textContent = LIB;
    dom.window.document.body.appendChild(s);
    // jsdom staat hier nog op readyState "loading": libTooltip start pas bij DOMContentLoaded. Nu meteen.
    dom.window.libTooltip.init();
    return dom.window;
}
const tip = (w) => w.document.querySelector('body > .lib-tooltip');
const enter = (w, el) => el.dispatchEvent(new w.MouseEvent('mouseenter', { bubbles: false }));
const leave = (w, el) => el.dispatchEvent(new w.MouseEvent('mouseleave', { bubbles: false }));

suite('libTooltip: altijd bovenop');

test('de tekst in een eigen element in body, boven de hoogste z-index van de pagina', () => {
    const w = pagina('<div style="position:relative; z-index:1"><span id="s" data-tooltip="Uitleg">x</span></div>' +
        '<div style="position:fixed; z-index:50000">overlay</div>');
    const el = w.document.getElementById('s');
    enter(w, el);
    assert.waar(!!tip(w), 'element in body');
    assert.gelijk(tip(w).textContent, 'Uitleg');
    assert.waar(parseInt(tip(w).style.zIndex, 10) > 50000, 'z-index ' + tip(w).style.zIndex);
    assert.waar(tip(w).classList.contains('visible'));
    assert.waar(el.classList.contains('js-tooltip-active'), 'de eigen ::after gaat weg');
});

test('telt zichzelf niet mee: de z-index groeit niet bij elke hover', () => {
    const w = pagina('<span id="s" data-tooltip="a">x</span><div style="position:fixed; z-index:700">o</div>');
    const el = w.document.getElementById('s');
    enter(w, el);
    const eerste = tip(w).style.zIndex;
    leave(w, el);
    w.libTooltip.hide();
    // Cache verlopen laten: de meting opnieuw.
    const nu = Date.now; w.Date.now = () => nu() + 1000;
    enter(w, el);
    assert.gelijk(tip(w).style.zIndex, eerste);
});

test('weg bij het verlaten van het element, niet bij het verlaten van een kind erin', () => {
    const w = pagina('<span id="s" data-tooltip="Uitleg"><b id="kind">x</b></span>');
    const el = w.document.getElementById('s');
    enter(w, el);
    leave(w, w.document.getElementById('kind'));
    assert.waar(el.classList.contains('js-tooltip-active'), 'nog actief');
    leave(w, el);
    assert.onwaar(el.classList.contains('js-tooltip-active'));
    return new Promise((klaar) => w.setTimeout(klaar, 80)).then(() => assert.onwaar(tip(w).classList.contains('visible')));
});

test('regels in de tekst blijven regels', () => {
    const w = pagina('<span id="s" data-tooltip="Regel 1\nRegel 2">x</span>');
    w.document.getElementById('s').setAttribute('data-tooltip', 'Regel 1\nRegel 2');
    enter(w, w.document.getElementById('s'));
    assert.gelijk(tip(w).style.whiteSpace, 'pre-line');
});

test('cmaTooltips (cma-utils.js) geeft door aan libTooltip: één tooltip', () => {
    const w = pagina('<span id="s" data-tooltip="Uitleg">x</span>');
    const UTILS = fs.readFileSync(path.join(__dirname, '..', '..', 'assets', 'js', 'cma-utils.js'), 'utf8');
    try { w.eval(UTILS); } catch (e) { /* de rest van cma-utils doet hier niet ter zake */ }
    w.cmaTooltips.init();
    enter(w, w.document.getElementById('s'));
    assert.gelijk(w.document.querySelectorAll('.lib-tooltip').length, 1);
    assert.gelijk(w.document.querySelectorAll('.cma-tooltip').length, 0);
});

suite('data-tooltip in lib-components.css');

test('de standaardtooltip, zijn posities en .lib-tooltip staan in lib-components.css', () => {
    const css = fs.readFileSync(path.join(ROOT, 'css', 'lib-components.css'), 'utf8');
    assert.waar(css.indexOf('[data-tooltip]:not(input):not(select):not(textarea):hover::after') > -1, 'basisregel');
    for (const pos of ['top', 'right', 'left']) {
        assert.waar(css.indexOf('[data-tooltip-pos="' + pos + '"][data-tooltip]') > -1, 'positie ' + pos);
    }
    assert.waar(css.indexOf('content: attr(data-tooltip)') > -1);
    assert.waar(css.indexOf('.tooltip-wrap') > -1);
    assert.waar(css.indexOf('.lib-tooltip {') > -1 && css.indexOf('[data-tooltip].js-tooltip-active:hover::after') > -1);
});
