/**
 * Debuglog naar de server (main.js, window._cmaDebugLog): alleen met de expliciete debugmodus (cookie cma_debug_mode=J), en gebundeld in
 * één verzoek bij het verlaten of verbergen van de pagina, of bij 20 regels. Eerder ging elke regel als eigen POST naar log.php op elke
 * testomgeving: 6 tot 8 per geopend record, elk een php-cgi-verzoek.
 *
 * Run: node tests/js/run.js debuglog-gebundeld
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

function pagina(cookie) {
    const src = fs.readFileSync(path.join(__dirname, '..', '..', 'assets', 'js', 'main.js'), 'utf8');
    const start = src.indexOf('    const debugWachtrij = [];');
    const eind = src.indexOf('    window._cmaDebugLog = debugLog;');
    if (start < 0 || eind < 0) throw new Error('debuglog-blok niet gevonden in main.js');
    const dom = new JSDOM('<!doctype html><html><body></body></html>', { runScripts: 'dangerously', url: 'http://localhost/cma/form.php' });
    const w = dom.window;
    if (cookie) w.document.cookie = cookie;
    w.verzonden = [];
    w.navigator.sendBeacon = (url, body) => { w.verzonden.push({ url, body: JSON.parse(body) }); return true; };
    w.cmaLog = { warn() {} };
    const s = w.document.createElement('script');
    s.textContent = '(function(){\n' + src.slice(start, eind) + '\nwindow._cmaDebugLog = debugLog;\n})();';
    w.document.body.appendChild(s);
    return w;
}

suite('Debuglog naar de server: alleen in debugmodus, gebundeld');

test('zonder cookie cma_debug_mode=J: niets naar de server', () => {
    const w = pagina('');
    for (let i = 0; i < 25; i++) w._cmaDebugLog('bron', { i });
    w.dispatchEvent(new w.Event('pagehide'));
    assert.gelijk(w.verzonden.length, 0);
});

test('met debugmodus: één verzoek bij het verlaten van de pagina, met alle regels', () => {
    const w = pagina('cma_debug_mode=J');
    w._cmaDebugLog('a', { x: 1 });
    w._cmaDebugLog('b', { x: 2 }, 'warn');
    assert.gelijk(w.verzonden.length, 0, 'nog niets verstuurd');
    w.dispatchEvent(new w.Event('pagehide'));
    assert.gelijk(w.verzonden.length, 1);
    assert.gelijk(w.verzonden[0].url, '/cma/api/log.php?type=debug');
    assert.gelijk(w.verzonden[0].body.entries.length, 2);
    assert.gelijk(w.verzonden[0].body.entries[1].source, 'b');
    assert.gelijk(w.verzonden[0].body.entries[1].level, 'warn');
    w.dispatchEvent(new w.Event('pagehide'));
    assert.gelijk(w.verzonden.length, 1, 'lege wachtrij: geen tweede verzoek');
});

test('met debugmodus: bij 20 regels meteen één verzoek', () => {
    const w = pagina('cma_debug_mode=J');
    for (let i = 0; i < 20; i++) w._cmaDebugLog('bron', { i });
    assert.gelijk(w.verzonden.length, 1);
    assert.gelijk(w.verzonden[0].body.entries.length, 20);
});

test('debugmodus uit (cma_debug_mode=N): niets naar de server', () => {
    const w = pagina('cma_debug_mode=N');
    w._cmaDebugLog('bron', {});
    w.dispatchEvent(new w.Event('pagehide'));
    assert.gelijk(w.verzonden.length, 0);
});
