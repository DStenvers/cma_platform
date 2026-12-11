/**
 * Formuliervelden als webcomponent kennen hun formulier via .form, zoals een <input>: de validatie (formval_nl.js) zoekt
 * daarmee de naam van het veld en het meldingsvlak. Zonder .form meldde ze "null is niet ingevuld".
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');
const WC = path.join(__dirname, '..', '..', '..', 'library', 'webcomponents');

suite('Webcomponenten in een formulier: .form');

for (const [bestand, tag] of [['lib-datepicker.js', 'lib-datepicker'], ['lib-timepicker.js', 'lib-timepicker'], ['lib-switch.js', 'lib-switch'], ['lib-radio-group.js', 'lib-radio-group']]) {
    test(tag + ' heeft .form', () => {
        const dom = new JSDOM('<!doctype html><html><body><form id="f"><div><' + tag + ' name="x"></' + tag + '></div></form></body></html>', { runScripts: 'outside-only', url: 'http://localhost/' });
        const w = dom.window;
        try { w.eval(fs.readFileSync(path.join(WC, bestand), 'utf8')); } catch (e) { /* render-fouten in jsdom doen hier niet ter zake */ }
        const el = w.document.querySelector(tag);
        assert.gelijk(el.form, w.document.getElementById('f'));
    });
}
