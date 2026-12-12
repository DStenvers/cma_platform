/**
 * Het debug-baken van de shell gaat naar /cma/api/log.php, ook vanaf een
 * schone URL. Relatief ('api/log.php') werd het vanaf /cma/form/opleidingen
 * /cma/form/api/log.php: de rewrite gaf dat aan de shell, die per baken een
 * volledige pagina van 54 KB rendert, en de regel kwam nooit in het log.
 *
 * Run: node tests/js/run.js debugbeacon
 */

const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const MAIN = path.join(__dirname, '..', '..', 'assets', 'js', 'main.js');

function pagina(url, cookie) {
    const src = fs.readFileSync(MAIN, 'utf8');
    const start = src.indexOf('    const debugWachtrij = [];');
    const eind = src.indexOf('    window._cmaDebugLog = debugLog;');
    if (start === -1 || eind === -1) throw new Error('debuglog-blok niet gevonden in main.js');
    const dom = new JSDOM('<!doctype html><html><body></body></html>', { runScripts: 'outside-only', url });
    const win = dom.window;
    if (cookie) win.document.cookie = cookie;
    win.cmaLog = { warn() {} };
    win.bakens = [];
    win.navigator.sendBeacon = (u) => { win.bakens.push(u); return true; };
    win.eval('(function(){\n' + src.slice(start, eind) + '\nwindow.debugLog = debugLog;\n})();');
    return win;
}

suite('Debug-baken van de shell');

test('vanaf een schone URL komt het baken bij /cma/api/log.php uit', () => {
    const win = pagina('https://test-mijn.rino.nl/cma/form/opleidingen/244', 'cma_debug_mode=J');
    win.debugLog('test', { a: 1 });
    win.dispatchEvent(new win.Event('pagehide'));
    assert.gelijk(win.bakens.length, 1, 'één baken verstuurd');
    assert.gelijk(new win.URL(win.bakens[0], win.location.href).pathname, '/cma/api/log.php');
});

test('zonder debugmodus wordt er niets verstuurd, ook niet op test', () => {
    const win = pagina('https://test-mijn.rino.nl/cma/form/opleidingen', '');
    win.CMA_DEBUG = true;
    win.debugLog('test', {});
    win.dispatchEvent(new win.Event('pagehide'));
    assert.gelijk(win.bakens.length, 0);
});
