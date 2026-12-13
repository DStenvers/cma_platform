/**
 * De stubs in library/library.js: libAlert/libConfirm/libPrompt en libToast laden hun webcomponent pas bij de eerste aanroep.
 * Het pad komt van het script-element van library.js; zit library.js in een bundel (minify.php), dan de vaste plek
 * /library/webcomponents/.
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const LIB = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'library.js'), 'utf8');

// jsdom kent document.currentScript alleen bij een script met src; we zetten het voor de evaluatie zelf.
function pagina(src, assetVersie) {
    const dom = new JSDOM('<!doctype html><html><head></head><body></body></html>', { runScripts: 'outside-only', url: 'http://localhost/a/b.php' });
    const w = dom.window;
    if (assetVersie) w.libAssetVersie = assetVersie;
    const el = w.document.createElement('script');
    el.src = src;
    Object.defineProperty(w.document, 'currentScript', { configurable: true, get: () => el });
    w.eval(LIB);
    return w;
}
const geladen = (w) => Array.from(w.document.querySelectorAll('head script[src]')).map((s) => new URL(s.src).pathname);

suite('library.js: stubs voor dialogen en toasts');

test('los geladen library.js: de webcomponent naast library.js', () => {
    const w = pagina('http://localhost/library/library.js?v=1');
    w.libAlert('x');
    assert.gelijk(JSON.stringify(geladen(w)), JSON.stringify(['/library/webcomponents/lib-dialog.js']));
});

test('library.min.js: de min-variant', () => {
    const w = pagina('http://localhost/library/library.min.js');
    w.libToast.success('x');
    assert.gelijk(JSON.stringify(geladen(w)), JSON.stringify(['/library/webcomponents/lib-toaster.min.js']));
});

test('in een bundel (minify.php): de vaste plek /library/webcomponents/', () => {
    const w = pagina('http://localhost/cma/minify.php?b=front');
    w.libConfirm('x');
    w.libToast.info('y');
    assert.gelijk(JSON.stringify(geladen(w)), JSON.stringify(['/library/webcomponents/lib-dialog.js', '/library/webcomponents/lib-toaster.js']));
});

test('libToast laadt één keer, ook bij meer meldingen tegelijk', () => {
    const w = pagina('http://localhost/library/library.js');
    w.libToast.info('a'); w.libToast.error('b');
    assert.gelijk(geladen(w).length, 1);
});

// Wat JS zelf laadt, krijgt een versie (lib_AssetUrl): zonder ?v= bleef een oude lib-toaster of lib-dialog tot een jaar in de browsercache.
const volledig = (w) => Array.from(w.document.querySelectorAll('head script[src]')).map((s) => { const u = new URL(s.src); return u.pathname + u.search; });

test('lib_AssetUrl: de platformversie van de pagina (window.libAssetVersie) achter het pad', () => {
    const w = pagina('http://localhost/library/library.js?v=111', 'abc123');
    assert.gelijk(w.lib_AssetUrl('/library/webcomponents/lib-switch.js'), '/library/webcomponents/lib-switch.js?v=abc123');
    assert.gelijk(w.lib_AssetUrl('x.js?a=1'), 'x.js?a=1&v=abc123');
    assert.gelijk(w.lib_AssetUrl('x.js?v=9'), 'x.js?v=9', 'een pad met een eigen v= blijft zoals het is');
    assert.gelijk(w.lib_AssetUrl(''), '');
    w.libToast.info('x'); w.libAlert('y');
    assert.gelijk(JSON.stringify(volledig(w)), JSON.stringify(['/library/webcomponents/lib-toaster.js?v=abc123', '/library/webcomponents/lib-dialog.js?v=abc123']));
});

test('lib_AssetUrl zonder window.libAssetVersie: de ?v= van library.js zelf; zonder beide het kale pad', () => {
    const w = pagina('http://localhost/library/library.js?v=111');
    assert.gelijk(w.lib_AssetUrl('/library/webcomponents/lib-switch.js'), '/library/webcomponents/lib-switch.js?v=111');
    const kaal = pagina('http://localhost/cma/minify.php?b=front');
    assert.gelijk(kaal.lib_AssetUrl('/library/x.js'), '/library/x.js');
});
