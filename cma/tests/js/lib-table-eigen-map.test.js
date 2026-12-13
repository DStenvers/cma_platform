/**
 * lib-table laadt zijn afhankelijkheden (lib-switch, lib-timepicker …) en zijn stylesheet uit zijn eigen map. Staat lib-table in een
 * bundel (minify.php?f=…lib-table.js,…), dan is die map niet uit de scripttag af te leiden: dat laadde voor elke afhankelijkheid de
 * hele bundel opnieuw (gezien in mijnRINO: dezelfde bundel vier keer in de head). Dan de vaste map.
 *
 * Run: node tests/js/run.js lib-table-eigen-map
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const LIBTABLE = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'webcomponents', 'lib-table.js'), 'utf8');

/** Een pagina met de gegeven scripttags in de head (niet geladen) en lib-table zelf als inline script. */
function venster(kop, basePath) {
    const dom = new JSDOM('<!doctype html><html><head>' + kop + '</head><body></body></html>', { runScripts: 'dangerously', url: 'http://localhost/index.php' });
    const w = dom.window;
    if (basePath !== undefined) { w.base_path = basePath; }
    const s = w.document.createElement('script');
    s.textContent = LIBTABLE;
    w.document.body.appendChild(s);
    return w;
}

const nieuweScripts = (w) => [...w.document.head.querySelectorAll('script[src]')].map((s) => s.getAttribute('src')).filter((s) => !/minify\.php|\/x\//.test(s));

test('in een bundel: afhankelijkheden uit de vaste map, niet de bundel opnieuw', () => {
    const w = venster('<script src="/cma/minify.php?f=../library/formval_nl.js,../library/webcomponents/lib-table.js,../x.js&v=1" defer></script>');
    w.LibTable._ensureDependencies();
    const srcs = nieuweScripts(w);
    assert.waar(srcs.length >= 3, 'afhankelijkheden geladen: ' + srcs.join(', '));
    assert.waar(srcs.every((s) => /^\/library\/webcomponents\/lib-[a-z-]+\.js$/.test(s)), 'uit /library/webcomponents/: ' + srcs.join(', '));
    assert.gelijk(w.document.querySelectorAll('script[src*="minify.php"]').length, 1);
});

test('in een bundel met een base_path: die map', () => {
    const w = venster('<script src="/site/cma/minify.php?f=../library/webcomponents/lib-table.js&v=1"></script>', '/site/');
    assert.gelijk(w.LibTable._ownFolder().basePath, '/site/library/webcomponents/');
});

test('los geladen: de eigen map, met .min als lib-table zelf .min is', () => {
    const w = venster('<script src="/lib/webcomponents/lib-table.min.js?v=3"></script>');
    assert.gelijk(JSON.stringify(w.LibTable._ownFolder()), JSON.stringify({ basePath: 'http://localhost/lib/webcomponents/', isMin: true }));
    const w2 = venster('<script src="/lib/webcomponents/lib-table.js"></script>');
    assert.gelijk(JSON.stringify(w2.LibTable._ownFolder()), JSON.stringify({ basePath: 'http://localhost/lib/webcomponents/', isMin: false }));
});
