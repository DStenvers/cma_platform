/**
 * Laadtijd linksonder in de CMA, alleen op test en lokaal (body.toont-laadtijd uit form.php, FormController.toonLaadtijd()).
 * Daarnaast: action=combos krijgt het record mee, voor keuzelijsten waarvan de SQL [ID] gebruikt.
 *
 * Run: node tests/js/run.js laadtijd
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const CONTROLLER = path.join(__dirname, '..', '..', 'assets', 'js', 'form-controller.js');

suite('Laadtijd linksonder (test en lokaal)');

function laadtijdPagina(klasse) {
    const src = fs.readFileSync(CONTROLLER, 'utf8');
    const start = src.indexOf('    toonLaadtijd(ms) {');
    const eind = src.indexOf('\n    }', start) + 6;
    const dom = new JSDOM(`<!doctype html><html><body class="${klasse}"></body></html>`, { runScripts: 'dangerously' });
    const s = dom.window.document.createElement('script');
    s.textContent = 'window.Fc = class {\n' + src.slice(start, eind) + '\n};';
    dom.window.document.body.appendChild(s);
    return dom.window;
}

test('met body.toont-laadtijd: vak met de milliseconden, klik haalt het weg', () => {
    const w = laadtijdPagina('toont-laadtijd');
    const fc = new w.Fc();
    fc.toonLaadtijd(412.6);
    const vak = w.document.getElementById('cmaLaadtijd');
    assert.gelijk(vak.textContent, '413 ms');
    assert.gelijk(vak.className, 'cma-laadtijd');
    assert.waar(fc._laadtijdGetoond, 'volgende record meet vanaf het openen');
    fc.toonLaadtijd(90);
    assert.gelijk(w.document.querySelectorAll('.cma-laadtijd').length, 1, 'één vak');
    vak.dispatchEvent(new w.MouseEvent('click'));
    assert.gelijk(w.document.getElementById('cmaLaadtijd'), null);
});

test('zonder body.toont-laadtijd (productie): geen vak', () => {
    const w = laadtijdPagina('');
    new w.Fc().toonLaadtijd(100);
    assert.gelijk(w.document.getElementById('cmaLaadtijd'), null);
});

test('form.php zet toont-laadtijd alleen op test en lokaal; geen inline opmaak', () => {
    const php = fs.readFileSync(path.join(__dirname, '..', '..', 'form.php'), 'utf8');
    assert.waar(/if \(Application::get\('local', false\) \|\| Application::get\('test', false\)\) \{\s*\$bodyClasses\[\] = 'toont-laadtijd';/.test(php));
    const css = fs.readFileSync(path.join(__dirname, '..', '..', 'assets', 'css', 'form.css'), 'utf8');
    assert.waar(css.includes('.cma-laadtijd {'), 'opmaak in form.css');
});

test('action=combos krijgt het record mee (keuzelijsten met [ID])', () => {
    const src = fs.readFileSync(CONTROLLER, 'utf8');
    assert.waar(/action=combos&\$\{this\.getFormParam\(\)\}&fields=[^\n]*\n\s*\+ \(recordId \? `&ID=/.test(src), 'form-controller.js stuurt &ID= mee');
    const api = fs.readFileSync(path.join(__dirname, '..', '..', 'form_api.php'), 'utf8');
    assert.waar(api.includes("['_recordId' => Request::queryId('ID')]"), 'form_api.php geeft het record door');
});
