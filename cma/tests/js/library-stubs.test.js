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
function pagina(src) {
    const dom = new JSDOM('<!doctype html><html><head></head><body></body></html>', { runScripts: 'outside-only', url: 'http://localhost/a/b.php' });
    const w = dom.window;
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
