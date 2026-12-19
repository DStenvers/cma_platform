/**
 * libTooltip (library/library.js): de tooltip van site en CMA, voor data-tooltip én title. Eén element met position:fixed
 * in body, altijd bovenop; binnen beeld (omslaan en schuiven, met het pijltje naar het element); muis, toetsenbord en
 * aanraken; tekst of eenvoudige HTML. De CSS-regels (terugval zonder JS) staan in lib-components.css.
 * Dat hij zich vanuit een popup in het hoofdvenster tekent, test de site in een echte browser.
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
const zichtbaar = (w) => !!tip(w) && tip(w).classList.contains('visible');
const over = (w, el) => el.dispatchEvent(new w.MouseEvent('mouseover', { bubbles: true }));
const uit = (w, el, naar) => el.dispatchEvent(new w.MouseEvent('mouseout', { bubbles: true, relatedTarget: naar || null }));
const wacht = (w, ms) => new Promise((klaar) => w.setTimeout(klaar, ms));
// jsdom kent geen PointerEvent: een MouseEvent met pointerType doet hetzelfde voor libTooltip.
function wijs(w, el, soort, type) {
    const e = new w.MouseEvent(soort, { bubbles: true, clientX: 5, clientY: 5 });
    Object.defineProperty(e, 'pointerType', { value: type });
    el.dispatchEvent(e);
}
const tik = (w, el) => { wijs(w, el, 'pointerdown', 'touch'); wijs(w, el, 'pointerup', 'touch'); };
// jsdom rekent geen opmaak: de maten van het element, de tooltip en het venster zelf zetten.
function maat(el, r) {
    el.getBoundingClientRect = () => Object.assign({ x: r.left, y: r.top, right: r.left + r.width, bottom: r.top + r.height }, r);
}

suite('libTooltip: altijd bovenop');

test('de tekst in een eigen element in body, met de hoogste z-index', async () => {
    const w = pagina('<div style="position:relative; z-index:1"><span id="s" data-tooltip="Uitleg">x</span></div>' +
        '<div style="position:fixed; z-index:50000">overlay</div>');
    const el = w.document.getElementById('s');
    over(w, el);
    assert.onwaar(zichtbaar(w), 'eerst een korte pauze');
    await wacht(w, 300);
    assert.waar(zichtbaar(w), 'na de pauze zichtbaar');
    assert.gelijk(tip(w).textContent, 'Uitleg');
    assert.waar(parseInt(tip(w).style.zIndex, 10) > 50000, 'z-index ' + tip(w).style.zIndex);
    assert.waar(el.classList.contains('js-tooltip-active'), 'de eigen ::after gaat weg');
    assert.waar(w.document.documentElement.classList.contains('lib-tooltip-js'), 'ook tijdens de pauze geen ::after');
    assert.gelijk(el.getAttribute('aria-describedby'), tip(w).id);
});

test('weg bij het verlaten van het element, niet bij het verlaten van een kind erin', async () => {
    const w = pagina('<span id="s" data-tooltip="Uitleg"><b id="kind">x</b></span><i id="buiten">y</i>');
    const el = w.document.getElementById('s'), kind = w.document.getElementById('kind');
    w.libTooltip.show(el);
    uit(w, kind, el);
    await wacht(w, 120);
    assert.waar(zichtbaar(w), 'nog zichtbaar');
    uit(w, el, w.document.getElementById('buiten'));
    await wacht(w, 120);
    assert.onwaar(zichtbaar(w));
    assert.onwaar(el.classList.contains('js-tooltip-active'));
    assert.onwaar(el.hasAttribute('aria-describedby'));
});

test('van de ene tooltip naar de volgende: meteen, zonder pauze', async () => {
    const w = pagina('<span id="a" data-tooltip="Een">a</span><span id="b" data-tooltip="Twee">b</span>');
    const a = w.document.getElementById('a'), b = w.document.getElementById('b');
    w.libTooltip.show(a);
    uit(w, a, b);
    over(w, b);
    assert.gelijk(tip(w).textContent, 'Twee');
    assert.waar(zichtbaar(w));
});

test('regels in de tekst blijven regels', () => {
    const w = pagina('<span id="s">x</span>');
    const el = w.document.getElementById('s');
    el.setAttribute('data-tooltip', 'Regel 1\nRegel 2');
    w.libTooltip.show(el);
    assert.gelijk(tip(w).querySelector('.lib-tooltip__tekst').style.whiteSpace, 'pre-line');
});

suite('libTooltip: title');

// Het echte attribuut, langs wat libTooltip zolang op het element zet.
const echt = (w, el) => w.Element.prototype.getAttribute.call(el, 'title');

test('een title krijgt dezelfde tooltip; zolang hij staat is title weg, daarna terug', async () => {
    const w = pagina('<a id="s" href="#" title="Verwijder dit bestand">x</a><i id="buiten">y</i>');
    const el = w.document.getElementById('s');
    over(w, el);
    assert.gelijk(echt(w, el), 'Verwijder dit bestand', 'tijdens de pauze blijft title staan (de browser wacht langer)');
    await wacht(w, 300);
    assert.gelijk(tip(w).textContent, 'Verwijder dit bestand');
    assert.gelijk(echt(w, el), null, 'zolang hij staat is title weg: geen tooltip van de browser ernaast');
    uit(w, el, w.document.getElementById('buiten'));
    await wacht(w, 120);
    assert.gelijk(echt(w, el), 'Verwijder dit bestand', 'title staat er weer');
    assert.onwaar(el.hasAttribute('data-lib-titel'));
    assert.onwaar(Object.prototype.hasOwnProperty.call(el, 'getAttribute'), 'niets van libTooltip blijft op het element');
});

test('zolang hij staat: code leest en zet title gewoon, een nieuwe title staat meteen in de tooltip', async () => {
    const w = pagina('<span id="s" title="Oud">x</span><i id="buiten">y</i>');
    const el = w.document.getElementById('s');
    over(w, el);
    await wacht(w, 300);
    assert.gelijk(el.title, 'Oud');
    assert.gelijk(el.getAttribute('title'), 'Oud');
    assert.waar(el.hasAttribute('title'));
    el.title = 'Dubbel geboekt';
    assert.gelijk(tip(w).textContent, 'Dubbel geboekt', 'el.title = … werkt de tooltip bij');
    el.setAttribute('title', 'Nog eens anders');
    assert.gelijk(tip(w).textContent, 'Nog eens anders', 'setAttribute ook');
    assert.gelijk(echt(w, el), null, 'en de browser toont er nog steeds geen naast');
    uit(w, el, w.document.getElementById('buiten'));
    await wacht(w, 120);
    assert.gelijk(echt(w, el), 'Nog eens anders', 'na het verlaten de laatst gezette title, niet de oude');
});

test('zolang hij staat: removeAttribute(title) sluit hem, en de title komt niet terug', async () => {
    const w = pagina('<span id="s" title="Dubbel geboekt">x</span><i id="buiten">y</i>');
    const el = w.document.getElementById('s');
    over(w, el);
    await wacht(w, 300);
    el.removeAttribute('title');
    assert.onwaar(zichtbaar(w));
    assert.onwaar(el.hasAttribute('title'));
    uit(w, el, w.document.getElementById('buiten'));
    await wacht(w, 120);
    assert.gelijk(echt(w, el), null, 'geen oude title terug');
});

test('een klik met de muis op iets met een title: weg, title terug, en pas weer na verlaten', async () => {
    const w = pagina('<span id="s" title="Klik om te wijzigen">x</span><i id="buiten">y</i>');
    const el = w.document.getElementById('s');
    over(w, el);
    await wacht(w, 300);
    assert.waar(zichtbaar(w));
    wijs(w, el, 'pointerdown', 'mouse');
    assert.onwaar(zichtbaar(w));
    assert.gelijk(echt(w, el), 'Klik om te wijzigen');
    el.title = 'Bijgewerkt';
    assert.gelijk(echt(w, el), 'Bijgewerkt', 'code zet de title gewoon');
    over(w, el);   // de muis staat er nog (de browser stuurt een mouseover na een wijziging)
    await wacht(w, 300);
    assert.onwaar(zichtbaar(w), 'niet opnieuw zolang de muis er staat');
    uit(w, el, w.document.getElementById('buiten'));
    over(w, el);
    await wacht(w, 300);
    assert.gelijk(tip(w).textContent, 'Bijgewerkt', 'na verlaten en terugkomen weer, met de nieuwe tekst');
});

test('een klik tijdens de pauze: geen tooltip', async () => {
    const w = pagina('<span id="s" title="Uitleg">x</span>');
    const el = w.document.getElementById('s');
    over(w, el);
    wijs(w, el, 'pointerdown', 'mouse');
    await wacht(w, 300);
    assert.onwaar(zichtbaar(w));
});

test('een klik met de muis op een uitleg-icoon (data-tooltip) laat hem staan', async () => {
    const w = pagina('<span id="s" class="uitleg-icoon" role="button" tabindex="0" data-tooltip="Uitleg">?</span>');
    const el = w.document.getElementById('s');
    over(w, el);
    await wacht(w, 300);
    wijs(w, el, 'pointerdown', 'mouse');
    assert.waar(zichtbaar(w));
});

test('weggaan tijdens de pauze: geen tooltip, title terug', async () => {
    const w = pagina('<span id="s" title="Uitleg">x</span><i id="buiten">y</i>');
    const el = w.document.getElementById('s');
    over(w, el);
    uit(w, el, w.document.getElementById('buiten'));
    await wacht(w, 300);
    assert.onwaar(zichtbaar(w));
    assert.gelijk(el.getAttribute('title'), 'Uitleg');
});

test('een webcomponent houdt zijn eigen title; een lege title geeft niets', async () => {
    const w = pagina('<lib-dialog id="d" title="Kop"><span id="in">x</span></lib-dialog><span id="leeg" title="">y</span>');
    over(w, w.document.getElementById('in'));
    over(w, w.document.getElementById('leeg'));
    await wacht(w, 300);
    assert.onwaar(zichtbaar(w));
    assert.gelijk(w.document.getElementById('d').getAttribute('title'), 'Kop');
});

suite('libTooltip: inhoud');

test('eenvoudige HTML blijft opmaak, de rest wordt tekst; een link opent in een nieuw tabblad', () => {
    const w = pagina('<span id="s">x</span>');
    const el = w.document.getElementById('s');
    el.setAttribute('data-tooltip', 'Let op:<br><b>vet</b> <img src=x onerror="window.fout=1"><script>window.fout=2</script>' +
        '<a href="javascript:alert(1)">kwaad</a> <a href="/uitleg.pdf">uitleg</a> <table><tr><td>cel</td></tr></table>');
    w.libTooltip.show(el);
    const t = tip(w).querySelector('.lib-tooltip__tekst');
    assert.gelijk(t.querySelectorAll('br').length, 1);
    assert.gelijk(t.querySelector('b').textContent, 'vet');
    assert.gelijk(t.querySelectorAll('img, script, table').length, 0, 'geen img, script of table');
    assert.onwaar(!!w.fout, 'niets uitgevoerd');
    const links = t.querySelectorAll('a[href]');
    assert.gelijk(links.length, 1, 'alleen de veilige link');
    assert.gelijk(links[0].getAttribute('href'), 'http://localhost/uitleg.pdf');
    assert.gelijk(links[0].getAttribute('target'), '_blank');
    assert.waar(t.textContent.indexOf('kwaad') > -1 && t.textContent.indexOf('cel') > -1, 'de tekst blijft');
    assert.waar(tip(w).classList.contains('interactief'), 'met een link aan te wijzen');
});

test('met data-tooltip-tekst altijd tekst: wat iemand zelf typte, ook met een tag erin', () => {
    const w = pagina('<span id="s" data-tooltip-tekst>x</span>');
    const el = w.document.getElementById('s');
    el.setAttribute('data-tooltip', 'Graag <b>na</b> 1 maart\nbellen');
    w.libTooltip.show(el);
    const t = tip(w).querySelector('.lib-tooltip__tekst');
    assert.gelijk(t.querySelectorAll('b').length, 0);
    assert.gelijk(t.textContent, 'Graag <b>na</b> 1 maart\nbellen');
    assert.gelijk(t.style.whiteSpace, 'pre-line');
});

test('tekst met een < die geen tag is, blijft tekst', () => {
    const w = pagina('<span id="s">x</span>');
    const el = w.document.getElementById('s');
    el.setAttribute('data-tooltip', 'Minder dan 5 < 6 punten');
    w.libTooltip.show(el);
    assert.gelijk(tip(w).textContent, 'Minder dan 5 < 6 punten');
});

suite('libTooltip: plaats');

test('onderaan het scherm: boven het element, het pijltje naar het element', () => {
    const w = pagina('<span id="s" data-tooltip="Uitleg">x</span>');
    const el = w.document.getElementById('s');
    maat(el, { left: 100, top: 750, width: 16, height: 16 });
    w.innerWidth = 1000; w.innerHeight = 768;
    const div = w.HTMLDivElement.prototype, oud = div.getBoundingClientRect;
    div.getBoundingClientRect = function () { return this.classList.contains('lib-tooltip') ? { left: 0, top: 0, width: 120, height: 30, right: 120, bottom: 30 } : oud.call(this); };
    w.libTooltip.show(el);
    assert.waar(tip(w).classList.contains('pos-top'), tip(w).className);
    assert.gelijk(tip(w).style.top, (750 - 30 - 9) + 'px');
    assert.gelijk(tip(w).style.left, (108 - 60) + 'px');
    assert.gelijk(tip(w).style.getPropertyValue('--lib-tooltip-pijl'), '60px');
});

test('rechts tegen de rand: naar links geschoven, het pijltje blijft op het element', () => {
    const w = pagina('<span id="s" data-tooltip="Uitleg">x</span>');
    const el = w.document.getElementById('s');
    maat(el, { left: 980, top: 100, width: 16, height: 16 });
    w.innerWidth = 1000; w.innerHeight = 768;
    const div = w.HTMLDivElement.prototype, oud = div.getBoundingClientRect;
    div.getBoundingClientRect = function () { return this.classList.contains('lib-tooltip') ? { left: 0, top: 0, width: 200, height: 30, right: 200, bottom: 30 } : oud.call(this); };
    w.libTooltip.show(el);
    assert.waar(tip(w).classList.contains('pos-bottom'));
    assert.gelijk(tip(w).style.left, (1000 - 200 - 6) + 'px', 'binnen beeld');
    // Het midden van het element (988) ligt 194px van de linkerkant, maar het pijltje blijft binnen de tooltip: 200 - 10.
    assert.gelijk(tip(w).style.getPropertyValue('--lib-tooltip-pijl'), '190px');
});

test('rechts gevraagd maar geen ruimte: links', () => {
    const w = pagina('<span id="s" data-tooltip="Uitleg" data-tooltip-pos="right">x</span>');
    const el = w.document.getElementById('s');
    maat(el, { left: 900, top: 100, width: 16, height: 16 });
    w.innerWidth = 1000; w.innerHeight = 768;
    const div = w.HTMLDivElement.prototype, oud = div.getBoundingClientRect;
    div.getBoundingClientRect = function () { return this.classList.contains('lib-tooltip') ? { left: 0, top: 0, width: 200, height: 30, right: 200, bottom: 30 } : oud.call(this); };
    w.libTooltip.show(el);
    assert.waar(tip(w).classList.contains('pos-left'), tip(w).className);
    assert.gelijk(tip(w).style.left, (900 - 200 - 9) + 'px');
});

suite('libTooltip: aanraken en toetsenbord');

test('een tik op een uitleg-icoon toont hem, nog een tik of ernaast sluit hem', () => {
    const w = pagina('<span id="i" data-tooltip="Uitleg">?</span><p id="ernaast">tekst</p>');
    const i = w.document.getElementById('i');
    tik(w, i);
    assert.waar(zichtbaar(w), 'zichtbaar na een tik');
    // De nagebootste muis van de tik sluit hem niet.
    uit(w, i, w.document.getElementById('ernaast'));
    assert.waar(zichtbaar(w), 'blijft staan');
    tik(w, i);
    assert.onwaar(zichtbaar(w), 'nog een tik: weg');
    tik(w, i);
    assert.waar(zichtbaar(w));
    wijs(w, w.document.getElementById('ernaast'), 'pointerdown', 'touch');
    assert.onwaar(zichtbaar(w), 'een tik ernaast: weg');
});

test('een tik op een knop met een title doet wat de knop doet: geen tooltip; een uitleg-icoon in een label wel', () => {
    const w = pagina('<button id="k" title="Verwijderen" onclick="window.geklikt=1">x</button><a id="l" href="#"><span id="in" title="Naar de pagina">y</span></a>');
    tik(w, w.document.getElementById('k'));
    tik(w, w.document.getElementById('in'));
    assert.onwaar(zichtbaar(w));
    const w2 = pagina('<label for="v">Naam <span id="i" data-tooltip="Uitleg">?</span></label><input id="v">');
    tik(w2, w2.document.getElementById('i'));
    assert.waar(zichtbaar(w2), 'het icoon staat binnen el, het label erbuiten');
});

test('een tik en dan scrollen: weg', () => {
    const w = pagina('<span id="i" data-tooltip="Uitleg">?</span>');
    tik(w, w.document.getElementById('i'));
    w.document.dispatchEvent(new w.Event('scroll'));
    assert.onwaar(zichtbaar(w));
});

test('Esc sluit; Enter op een uitleg-icoon met role="button" toont hem', () => {
    const w = pagina('<span id="i" role="button" tabindex="0" data-tooltip="Uitleg">?</span>');
    const i = w.document.getElementById('i');
    i.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    assert.waar(zichtbaar(w));
    i.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    assert.onwaar(zichtbaar(w));
});

suite('cmaTooltips en lib-components.css');

test('cmaTooltips (cma-utils.js) geeft door aan libTooltip: één tooltip, title wordt niet omgezet', () => {
    const w = pagina('<span id="s" data-tooltip="Uitleg">x</span><a id="t" title="Titel">y</a>');
    const UTILS = fs.readFileSync(path.join(__dirname, '..', '..', 'assets', 'js', 'cma-utils.js'), 'utf8');
    try { w.eval(UTILS); } catch (e) { /* de rest van cma-utils doet hier niet ter zake */ }
    w.cmaTooltips.init();
    w.cmaTooltips.show(w.document.getElementById('s'));
    assert.gelijk(w.document.querySelectorAll('.lib-tooltip').length, 1);
    assert.gelijk(w.document.querySelectorAll('.cma-tooltip').length, 0);
    assert.gelijk(w.document.getElementById('t').getAttribute('title'), 'Titel', 'title blijft staan');
});

test('de standaardtooltip, zijn posities, het pijltje en .lib-tooltip staan in lib-components.css', () => {
    const css = fs.readFileSync(path.join(ROOT, 'css', 'lib-components.css'), 'utf8');
    assert.waar(css.indexOf('[data-tooltip]:not(input):not(select):not(textarea):hover::after') > -1, 'basisregel');
    for (const pos of ['top', 'right', 'left']) {
        assert.waar(css.indexOf('[data-tooltip-pos="' + pos + '"][data-tooltip]') > -1, 'positie ' + pos);
    }
    for (const pos of ['top', 'bottom', 'right', 'left']) {
        assert.waar(css.indexOf('.lib-tooltip.pos-' + pos + ' .lib-tooltip__pijl') > -1, 'pijltje ' + pos);
    }
    assert.waar(css.indexOf('content: attr(data-tooltip)') > -1);
    assert.waar(css.indexOf('.tooltip-wrap') > -1);
    assert.waar(css.indexOf('.lib-tooltip {') > -1 && css.indexOf('html.lib-tooltip-js [data-tooltip]:hover::after') > -1);
    assert.waar(css.indexOf('var(--lib-tooltip-bg') > -1, 'kleur via een variabele');
});
