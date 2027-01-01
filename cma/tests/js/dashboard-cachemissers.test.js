/**
 * De kaart Cache prestaties (renderCacheStats in dashboard.php): rechts van de grafiek de soorten met de meeste misses.
 *
 * Run: node tests/js/run.js dashboard-cachemissers
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

suite('Dashboard: cachemissers per soort');

function kaart(soorten) {
    const src = fs.readFileSync(path.join(__dirname, '..', '..', 'dashboard.php'), 'utf8').replace(/\r\n/g, '\n');
    const start = src.indexOf('        function renderCacheStats(cache) {');
    const eind = src.indexOf('\n        }\n', start) + 11;
    const w = new JSDOM('<!doctype html><body><div class="stats-card"><div id="cacheStats"></div></div></body>', { runScripts: 'dangerously' }).window;
    const s = w.document.createElement('script');
    s.textContent = "var cacheStats = document.getElementById('cacheStats'); function escapeHtml(t) { return String(t).replace(/&/g, '&amp;').replace(/</g, '&lt;'); }" + src.slice(start, eind);
    w.document.body.appendChild(s);
    w.renderCacheStats({ apcu: {}, hits: 90, misses: 10, hit_ratio: 90, backend: 'file', missers_per_soort: soorten });
    return w.document;
}

test('per soort de naam, de misses en het aantal keer lezen', () => {
    const d = kaart([{ naam: 'combo_opts', hits: 1500, misses: 500 }, { naam: 'a<b', hits: 0, misses: 2 }]);
    const regels = [...d.querySelectorAll('.cache-miss-item')].map(r => [...r.children].map(c => c.textContent).join('|'));
    assert.gelijk(regels.join(' ; '), 'combo_opts|500 van 2.000 (25%) ; a<b|2 van 2 (100%)');
});

test('geen misses per soort: geen lege lijst', () => {
    assert.gelijk(kaart([]).querySelectorAll('.cache-misses-list').length, 0);
    assert.gelijk(kaart(undefined).querySelectorAll('.cache-misses-list').length, 0);
});
