/**
 * LibTip bewaart weggeklikte tips/rondleidingen in de CMA op de server (/cma/api/user_tips.php); op een front-end bestaat
 * die gebruiker niet (401), daar alleen localStorage.
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');
const BRON = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'webcomponents', 'lib-tip.js'), 'utf8');

function pagina(url) {
    const dom = new JSDOM('<!doctype html><html><body></body></html>', { runScripts: 'outside-only', url });
    const w = dom.window;
    w.__fetches = [];
    w.fetch = (u) => { w.__fetches.push(String(u)); return Promise.resolve({ ok: true, json: () => Promise.resolve({ skipList: [] }) }); };
    w.eval(BRON);
    return w;
}

suite('LibTip: waar weggeklikte tips bewaard worden');

test('front-end: geen aanroep van de CMA-API, wel localStorage', async () => {
    const w = pagina('http://localhost/index.php');
    assert.onwaar(await w.LibTip.isSkipped('rondleiding'));
    await w.LibTip.dismiss('rondleiding');
    assert.gelijk(w.__fetches.length, 0, w.__fetches.join(', '));
    assert.waar(w.localStorage.getItem(Object.keys(w.localStorage)[0]).indexOf('rondleiding') > -1);
    assert.waar(await w.LibTip.isSkipped('rondleiding'));
});

test('CMA: de server', async () => {
    const w = pagina('http://localhost/cma/form.php');
    await w.LibTip.isSkipped('x');
    assert.waar(w.__fetches.some((u) => u.indexOf('/cma/api/user_tips.php') > -1));
});

test('configure({serverUrl}) zet het anders', async () => {
    const w = pagina('http://localhost/index.php');
    w.LibTip.configure({ serverUrl: '/api/tips.php' });
    await w.LibTip.isSkipped('x');
    assert.waar(w.__fetches.some((u) => u.indexOf('/api/tips.php') > -1));
});
