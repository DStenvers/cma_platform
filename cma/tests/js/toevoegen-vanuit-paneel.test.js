/**
 * "Nieuw toevoegen" naast een keuzelijst, vanuit een formulier in een zijpaneel (bijvoorbeeld een tabblad): na het opslaan wordt de
 * keuzelijst van dát formulier bijgewerkt, niet die van het scherm eronder. Alle zijpanelen hangen als iframe in het hoofdvenster, dus
 * "parent" is voor elke laag hetzelfde venster. Om dezelfde reden: na het opslaan van een regel in een tabblad wordt het tabblad van het
 * formulier in het paneel eronder bijgewerkt.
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
    const methoden = ['formLayersBelow()', 'findAddRelatedOpener()', 'refreshParentCombobox(', 'refreshParentSubformList()', 'refreshParentList(', 'findParentController()'].map((kop) => knipMethode(src, kop)).join('\n');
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

/** Geeft een laag een formulier met deze tabbladen. */
function formulier(t, w, naam, tabs) {
    w.document.querySelector('.form-layout')._cmaController = {
        loadList() { t.gebeurd.push([naam, 'lijst']); },
        refreshRow(id) { t.gebeurd.push([naam, 'regel', id]); },
        refreshSubformList(id) { if (!tabs.includes(id)) return false; t.gebeurd.push([naam, 'tabblad', id]); return true; },
    };
}

test('een regel uit een tabblad opgeslagen: het tabblad in het paneel eronder wordt bijgewerkt, niet de lijst van het hoofdscherm', () => {
    const t = bouw(2);
    formulier(t, t.window, 'hoofdscherm', []); formulier(t, t.panelen[0], 'uitvoering', ['deelnames']);
    Object.assign(t.controller, { parentID: '7', jsonForm: 'deelnames' });
    t.controller.refreshParentList('42', false);
    assert.gelijk(JSON.stringify(t.gebeurd), '[["uitvoering","tabblad","deelnames"]]');
});

test('hetzelfde tabblad in twee lagen: de bovenste', () => {
    const t = bouw(2);
    formulier(t, t.window, 'hoofdscherm', ['deelnames']); formulier(t, t.panelen[0], 'uitvoering', ['deelnames']);
    Object.assign(t.controller, { parentID: '7', jsonForm: 'deelnames' });
    t.controller.refreshParentList('42', false);
    assert.gelijk(JSON.stringify(t.gebeurd), '[["uitvoering","tabblad","deelnames"]]');
});

test('een gewoon record uit de lijst: alleen die regel in het hoofdscherm', () => {
    const t = bouw(1);
    formulier(t, t.window, 'hoofdscherm', ['deelnames']);
    Object.assign(t.controller, { parentID: null, jsonForm: 'uitvoeringen' });
    t.controller.refreshParentList('42', false);
    assert.gelijk(JSON.stringify(t.gebeurd), '[["hoofdscherm","regel","42"]]');
});
