/**
 * De melding op het dashboard dat uitgebreide logging aan staat (checkVerboseLogging in dashboard.php): de performancelog alleen als hij
 * alles logt (notice uit api/dashboard_stats.php), de cache- en debuglog zoals altijd.
 *
 * Run: node tests/js/run.js dashboard-logmelding
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

suite('Dashboard: melding uitgebreide logging');

function melding(settings) {
    const src = fs.readFileSync(path.join(__dirname, '..', '..', 'dashboard.php'), 'utf8').replace(/\r\n/g, '\n');
    const start = src.indexOf('        function checkVerboseLogging(settings) {');
    const eind = src.indexOf('\n        }\n', start) + 11;
    const w = new JSDOM('<!doctype html><body><div id="loggingNotice" style="display:none"><span id="loggingNoticeText"></span></div></body>', { runScripts: 'dangerously' }).window;
    const s = w.document.createElement('script');
    s.textContent = src.slice(start, eind);
    w.document.body.appendChild(s);
    w.checkVerboseLogging(settings);
    return w.document.getElementById('loggingNotice').style.display === 'none' ? '' : w.document.getElementById('loggingNoticeText').textContent;
}

test('performancelog met een drempel: geen melding; op alles: wel', () => {
    assert.gelijk(melding({ perf_log: { enabled: true, notice: false } }), '');
    assert.gelijk(melding({ perf_log: { enabled: true, notice: true } }), 'Performance logging is ingeschakeld.');
    assert.gelijk(melding({ perf_log: { enabled: false, notice: false } }), '');
});

test('een andere log blijft gemeld, zonder de performancelog met een drempel', () => {
    assert.gelijk(melding({ perf_log: { enabled: true, notice: false }, debug_log: { enabled: true } }), 'Debug logging is ingeschakeld.');
    assert.gelijk(melding({ perf_log: { enabled: true, notice: true }, debug_log: { enabled: true } }), 'Performance logging en Debug logging zijn ingeschakeld.');
});
