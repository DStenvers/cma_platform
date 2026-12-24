/**
 * De tekst in de editor (CKEditor) zoals op de site: CMA.editorOpmaak (cma-editor.js) is de ene plek die de opmaak van de editor zet.
 *
 * - contentsCss: eerst de stylesheet(s) van de site uit de instelling Stylesheet in de editor (editor_css, window.CMA.settings.editorCss,
 *   meer gescheiden door een komma), dan /assets/css/cma.css; zonder instelling alleen cma.css.
 * - bodyClass: de klasse die de tekst op de site heeft (editor_body_class), alleen als die is ingevuld.
 * - De editor van het formulier (cma.js, CMA.editor.create) en cma-htmledit gebruiken die functie, niet een eigen vaste stylesheet.
 * - Het formulier (FormTemplate, beide koppen) zet window.CMA.settings in de pagina vóór de bundel; zonder dat kende het formulier de
 *   instelling niet en deed hij niets.
 * - Geen standaard naar /cma/ckeditor/contents.css meer in bootstrap.inc: dat bestand bestaat niet en gaf in elke editor een 404.
 * - De werkbalk: CMA.editorWerkbalk is de ene lijst voor cma.js, CMA.initCKEditor en cma-htmledit. De eenvoudige werkbalk krijgt Tabel
 *   en Tabel bewerken (plugins quicktable en tabelbeheer) alleen met de instelling editor_tables (window.CMA.settings.editorTables);
 *   de volledige werkbalk heeft ze altijd.
 * - cma-editor.js staat in de bundel van de CMA vóór cma.js en cma-htmledit; een pagina buiten de CMA laadt het zelf. Zonder het
 *   bestand zegt cma-htmledit dat het ontbreekt.
 *
 * Run: node tests/js/run.js editor-opmaak
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const CMA = path.join(__dirname, '..', '..');
const UTILS = fs.readFileSync(path.join(CMA, 'assets', 'js', 'cma-utils.js'), 'utf8');
const EDITOR = fs.readFileSync(path.join(CMA, 'assets', 'js', 'cma-editor.js'), 'utf8');
const HTMLEDIT = fs.readFileSync(path.join(CMA, 'webcomponents', 'cma-htmledit.js'), 'utf8');

function laad(settings) {
    const dom = new JSDOM('<!doctype html><html><head></head><body></body></html>', { runScripts: 'dangerously', url: 'http://localhost/cma/form.php' });
    const w = dom.window;
    if (settings) w.eval('window.CMA = { settings: ' + JSON.stringify(settings) + ' };');
    w.eval(EDITOR);
    return w.CMA;
}
function opmaak(settings) {
    return laad(settings).editorOpmaak({});
}
function knoppen(config) {
    return (config.toolbar_Full || []).reduce((alle, groep) => alle.concat(groep.items), []);
}

test('met de stylesheet van de site: eerst die, dan cma.css; en de klasse van de tekst op de body', () => {
    const c = opmaak({ editorCss: '/assets/css/site.css', editorBodyClass: 'tekst' });
    assert.gelijk(JSON.stringify(c.contentsCss), JSON.stringify(['/assets/css/site.css', '/assets/css/cma.css']));
    assert.gelijk(c.bodyClass, 'tekst');
});

test('meer stylesheets gescheiden door een komma, spaties en lege stukken tellen niet', () => {
    const c = opmaak({ editorCss: ' /a.css, ,/b.css ' });
    assert.gelijk(JSON.stringify(c.contentsCss), JSON.stringify(['/a.css', '/b.css', '/assets/css/cma.css']));
});

test('zonder instelling (leeg of zonder window.CMA.settings): alleen cma.css en geen bodyClass', () => {
    for (const s of [null, {}, { editorCss: '', editorBodyClass: '' }]) {
        const c = opmaak(s);
        assert.gelijk(JSON.stringify(c.contentsCss), JSON.stringify(['/assets/css/cma.css']), JSON.stringify(s));
        assert.waar(!('bodyClass' in c), 'geen bodyClass bij ' + JSON.stringify(s));
    }
});

test('de editor van het formulier en cma-htmledit gebruiken CMA.editorOpmaak, geen vaste stylesheet', () => {
    for (const f of [path.join('assets', 'js', 'cma.js'), path.join('webcomponents', 'cma-htmledit.js')]) {
        const bron = fs.readFileSync(path.join(CMA, f), 'utf8');
        assert.waar(bron.includes('window.CMA.editorOpmaak(config)'), f + ' roept CMA.editorOpmaak aan');
        assert.waar(!/contentsCss\s*=\s*'\/assets\/css\/cma\.css'/.test(bron), f + ' zet contentsCss niet zelf vast');
    }
});

test('het formulier zet window.CMA.settings vóór de bundel, in beide koppen van FormTemplate', () => {
    const bron = fs.readFileSync(path.join(CMA, 'classes', 'FormTemplate.php'), 'utf8');
    const delen = bron.split("$html .= '<script src=\"' . $jsUrl . '\"></script>' . PHP_EOL;");
    assert.gelijk(delen.length, 3, 'twee keer de bundel');
    for (const deel of delen.slice(0, 2)) {
        assert.waar(/Settings::clientScript\(\) \. PHP_EOL;\s*$/.test(deel), 'clientScript() direct vóór de bundel');
    }
});

test('geen standaard naar het niet-bestaande ckeditor/contents.css in bootstrap.inc', () => {
    const bron = fs.readFileSync(path.join(CMA, 'bootstrap.inc'), 'utf8');
    assert.waar(!bron.includes('ckeditor/contents.css'), 'geen contents.css meer');
    assert.waar(!fs.existsSync(path.join(CMA, 'ckeditor', 'contents.css')), 'het bestand bestaat inderdaad niet');
});

test('eenvoudige werkbalk: Tabel en Tabel bewerken alleen met de instelling editor_tables', () => {
    for (const s of [null, {}, { editorTables: false }]) {
        const c = laad(s).editorWerkbalk({}, 'eenvoudig', '');
        assert.waar(!knoppen(c).includes('Table') && !knoppen(c).includes('TabelBeheer'), 'geen tabelknoppen bij ' + JSON.stringify(s));
        assert.waar(!/quicktable|tabelbeheer/.test(c.extraPlugins), 'en geen tabelplugins bij ' + JSON.stringify(s));
        assert.waar(!('qtBorder' in c), 'en geen tabelopmaak bij ' + JSON.stringify(s));
    }
    const c = laad({ editorTables: true }).editorWerkbalk({}, 'eenvoudig', ',literatuur');
    const k = knoppen(c);
    assert.gelijk(k.indexOf('TabelBeheer'), k.indexOf('Table') + 1, 'Tabel bewerken direct na Tabel');
    assert.waar(k.indexOf('Table') > k.indexOf('Image'), 'na Afbeelding');
    assert.gelijk(c.extraPlugins, 'myMaximize,myRemoveFormat,stylescombo,quicktable,tabelbeheer,literatuur');
    assert.gelijk(c.qtWidth, '100%');
});

test('volledige werkbalk: altijd Tabel en Tabel bewerken, ook in de korte werkbalk (SwitchBar)', () => {
    const c = laad({}).editorWerkbalk({}, 'volledig', '');
    assert.waar(knoppen(c).includes('Table') && knoppen(c).includes('TabelBeheer'));
    const kort = c.toolbar_Basic.reduce((alle, groep) => alle.concat(groep.items), []);
    assert.waar(kort.includes('Table') && kort.includes('TabelBeheer'));
    assert.waar(/quicktable,tabelbeheer/.test(c.extraPlugins));
    const leeg = laad({ editorTables: true }).editorWerkbalk({}, 'leeg', '');
    assert.gelijk(knoppen(leeg).length, 0, 'zonder werkbalk geen knoppen');
});

test('cma.js, CMA.initCKEditor en cma-htmledit gebruiken CMA.editorWerkbalk, geen eigen knoppenlijst', () => {
    for (const f of [path.join('assets', 'js', 'cma.js'), path.join('webcomponents', 'cma-htmledit.js')]) {
        const bron = fs.readFileSync(path.join(CMA, f), 'utf8');
        assert.waar(bron.includes('window.CMA.editorWerkbalk(config,'), f + ' roept CMA.editorWerkbalk aan');
        assert.waar(!bron.includes('toolbar_Full ='), f + ' zet geen eigen werkbalk');
    }
    const utils = UTILS.slice(UTILS.indexOf('window.CMA.initCKEditor = function'));
    assert.waar(utils.includes('window.CMA.editorWerkbalk(config,') && !utils.includes('toolbar_Full ='), 'initCKEditor ook');
    assert.waar(fs.existsSync(path.join(CMA, 'ckeditor', 'plugins', 'tabelbeheer', 'plugin.js')), 'de plugin tabelbeheer bestaat');
});

test('de bundel van de CMA laadt cma-editor.js na cma-utils.js en vóór cma.js en cma-htmledit', () => {
    const bron = fs.readFileSync(path.join(CMA, 'bootstrap.inc'), 'utf8');
    const lijst = bron.slice(bron.indexOf('function cma_js_bundle()'));
    const plek = (f) => lijst.indexOf("'" + f + "'");
    assert.waar(plek('assets/js/cma-editor.js') > plek('assets/js/cma-utils.js'), 'na cma-utils.js');
    assert.waar(plek('assets/js/cma-editor.js') < plek('assets/js/cma.js'), 'vóór cma.js');
    assert.waar(plek('assets/js/cma-editor.js') < plek('webcomponents/cma-htmledit.js'), 'vóór cma-htmledit.js');
    assert.waar(!UTILS.includes('window.CMA.editorOpmaak = function') && !UTILS.includes('window.CMA.editorWerkbalk = function'), 'niet ook nog in cma-utils.js');
});

/** cma-htmledit op een pagina buiten de CMA: CKEditor wel, cma-utils.js niet; cma-editor.js naar keuze. */
function htmledit(metEditor) {
    const dom = new JSDOM('<!doctype html><html><head></head><body></body></html>', { runScripts: 'dangerously', url: 'http://localhost/draaiboek.php' });
    const w = dom.window;
    w.eval('window.CKEDITOR = { stylesSet: { add: function() {} }, ENTER_BR: 2 }; window.cmaLog = console;');
    if (metEditor) w.eval(EDITOR);
    w.eval(HTMLEDIT);
    return w.document.createElement('cma-htmledit');
}

test('cma-htmledit buiten de CMA: met cma-editor.js de werkbalk en de opmaak, zonder een fout die het bestand noemt', () => {
    const config = htmledit(true)._buildConfig({ height: 300, isSimple: true });
    assert.waar(knoppen(config).includes('Bold'), 'de eenvoudige werkbalk');
    assert.gelijk(JSON.stringify(config.contentsCss), JSON.stringify(['/assets/css/cma.css']));
    let fout = '';
    try { htmledit(false)._buildConfig({ height: 300 }); } catch (e) { fout = String(e.message); }
    assert.waar(fout.includes('cma-editor.js'), 'de fout noemt cma-editor.js: ' + fout);
});
