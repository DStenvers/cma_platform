/**
 * "Nieuw toevoegen" naast een keuzelijst, vanuit een formulier in een zijpaneel (bijvoorbeeld een tabblad): na het opslaan wordt de
 * keuzelijst van dát formulier bijgewerkt, niet die van het scherm eronder. Alle zijpanelen hangen als iframe in het hoofdvenster, dus
 * "parent" is voor elke laag hetzelfde venster.
 *
 * De test draait de echte methoden uit form-controller.js in jsdom.
 *
 * Run: node tests/js/run.js toevoegen-vanuit-paneel
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const CONTROLLER = path.join(__dirname, '..', '..', 'assets', 'js', 'form-controller.js');

function knipMethode(src, kop) {
    const start = src.indexOf('\n    ' + kop);
    if (start === -1) throw new Error(kop + ' niet gevonden in form-controller.js');
    let i = src.indexOf('{', src.indexOf(')', start)), diepte = 0;
    for (; i < src.length; i++) {
        if (src[i] === '{') diepte++;
        else if (src[i] === '}' && --diepte === 0) return src.slice(start + 1, i + 1);
    }
    throw new Error('einde van ' + kop + ' niet gevonden');
}

/** Hoofdvenster met een formulier en per laag een paneel; het laatste paneel is het toevoegscherm zelf. */
function bouw(lagen) {
    const src = fs.readFileSync(CONTROLLER, 'utf8');
    const methoden = ['findAddRelatedOpener()', 'refreshParentCombobox('].map((kop) => knipMethode(src, kop)).join('\n');
    const { window } = new JSDOM('<!doctype html><div class="form-layout"></div>' + '<iframe></iframe>'.repeat(lagen), { runScripts: 'dangerously', url: 'http://localhost/cma/main.php' });
    const panelen = Array.from(window.document.getElementsByTagName('iframe')).map((f) => f.contentWindow);
    panelen.forEach((w) => { w.document.body.innerHTML = '<div class="form-layout"></div>'; });
    const gebeurd = [];
    window.cmaForm = { refreshComboOptions: (veld, id) => gebeurd.push(['hoofdscherm', veld, id]) };
    const zelf = panelen[panelen.length - 1];
    zelf.cmaLog = { log() {}, warn(...a) { throw new Error(a.join(' ')); } };
    const controller = zelf.eval(`(new (class { ${methoden} })())`);
    const wacht = (w, naam) => { const l = w.document.querySelector('.form-layout'); l._addRelatedCallback = (id) => { gebeurd.push([naam, id]); delete l._addRelatedCallback; }; };
    return { window, panelen, gebeurd, controller, wacht };
}

suite('Nieuw toevoegen naast een keuzelijst: de juiste laag');

test('vanuit een tabbladformulier in een paneel: dat paneel, niet het hoofdscherm', () => {
    const t = bouw(3);
    t.wacht(t.panelen[1], 'tabblad');
    t.controller.refreshParentCombobox('fkDeelnemer', '42');
    assert.gelijk(JSON.stringify(t.gebeurd), '[["tabblad","42"]]');
});

test('een eerder afgebroken toevoegen in een onderliggend scherm telt niet mee', () => {
    const t = bouw(3);
    t.wacht(t.window, 'hoofdscherm'); t.wacht(t.panelen[0], 'uitvoering'); t.wacht(t.panelen[1], 'tabblad');
    t.controller.refreshParentCombobox('fkDeelnemer', '42');
    assert.gelijk(JSON.stringify(t.gebeurd), '[["tabblad","42"]]');
});

test('vanuit het hoofdscherm zelf (ook bij bewerken in de lijst): het hoofdscherm', () => {
    const t = bouw(1);
    t.wacht(t.window, 'hoofdscherm');
    t.controller.refreshParentCombobox('fkMerk', '3');
    assert.gelijk(JSON.stringify(t.gebeurd), '[["hoofdscherm","3"]]');
});

test('zonder terugroepfunctie: het formulier van het bovenliggende venster', () => {
    const t = bouw(1);
    t.controller.refreshParentCombobox('fkMerk', '3');
    assert.gelijk(JSON.stringify(t.gebeurd), '[["hoofdscherm","fkMerk","3"]]');
});
