/**
 * data-confirm (library/library.js): een link, knop of formulier vraagt eerst bevestiging via libConfirm. Een formulier
 * valideert eerst en vraagt daarna; na "ja" wordt het verstuurd met dezelfde knop.
 *
 * Run: node tests/js/run.js data-confirm
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const ROOT = path.join(__dirname, '..', '..', '..', 'library');
const LIB = fs.readFileSync(path.join(ROOT, 'library.js'), 'utf8');
const FORMVAL = fs.readFileSync(path.join(ROOT, 'formval_nl.js'), 'utf8');

/** Pagina met library.js; libConfirm antwoordt met `antwoord` en onthoudt de vragen. Verzonden formulieren tellen. */
function pagina(body, antwoord) {
    const dom = new JSDOM('<!doctype html><html><body>' + body + '</body></html>',
        { runScripts: 'dangerously', url: 'http://localhost/pagina.php' });
    const w = dom.window;
    for (const bron of [LIB, 'function lib_alertbox(){}\n' + FORMVAL]) {
        const s = w.document.createElement('script');
        s.textContent = bron;
        w.document.body.appendChild(s);
    }
    w.vragen = [];
    w.libConfirm = (tekst, opties) => { w.vragen.push({ tekst, opties }); return Promise.resolve(antwoord); };
    w.verzonden = [];
    // Laatste halte van een submit: noteren en de navigatie (niet in jsdom) tegenhouden.
    w.addEventListener('submit', (e) => {
        if (!e.defaultPrevented) { w.verzonden.push(e.submitter ? e.submitter.value : ''); e.preventDefault(); }
    });
    w.geklikt = 0;
    // Een klik die niemand tegenhield: de link volgt (jsdom navigeert zelf niet direct).
    w.doorgelaten = 0;
    w.addEventListener('click', (e) => { if (!e.defaultPrevented && e.target.tagName === 'A') { w.doorgelaten++; e.preventDefault(); } });
    return w;
}
const wacht = (w) => new Promise((klaar) => w.setTimeout(klaar, 0));

suite('data-confirm: eerst bevestigen');

test('link: de klik wacht op de vraag; bij "nee" gebeurt er niets', () => {
    const w = pagina('<a id="a" href="#weg" data-confirm="Verwijderen?" onclick="geklikt++">x</a>', false);
    w.document.getElementById('a').click();
    return wacht(w).then(() => {
        assert.gelijk(w.vragen.length, 1);
        assert.gelijk(w.vragen[0].tekst, 'Verwijderen?');
        assert.gelijk(w.geklikt, 0, 'onclick van de link liep niet');
        assert.gelijk(w.doorgelaten, 0, 'de link volgt niet');
    });
});

test('link: bij "ja" de klik alsnog, met onclick en navigatie', () => {
    const w = pagina('<a id="a" href="#weg" data-confirm="Verwijderen?" onclick="geklikt++">x</a>', true);
    w.document.getElementById('a').click();
    return wacht(w).then(() => {
        assert.gelijk(w.geklikt, 1);
        assert.gelijk(w.doorgelaten, 1, 'de link volgt');
        assert.gelijk(w.vragen.length, 1, 'niet opnieuw gevraagd');
    });
});

test('knop zonder formulier en de opties uit de attributen', () => {
    const w = pagina('<button type="button" id="k" onclick="geklikt++" data-confirm="Zeker?" data-confirm-title="Let op" ' +
        'data-confirm-ok="Verwijderen" data-confirm-cancel="Terug" data-confirm-type="danger" data-confirm-class="btn-delete">x</button>', true);
    w.document.getElementById('k').click();
    return wacht(w).then(() => {
        assert.gelijk(w.geklikt, 1);
        assert.gelijk(JSON.stringify(w.vragen[0].opties), JSON.stringify({ title: 'Let op', confirmText: 'Verwijderen', cancelText: 'Terug', type: 'danger', confirmClass: 'btn-delete' }));
    });
});

test('formulier: eerst de validatie, dan pas de vraag', () => {
    const w = pagina('<form id="f" data-confirm="Versturen?" onsubmit="return form_valid(this)">' +
        '<input name="naam" data-required="J"><button id="b" value="v">Versturen</button></form>', true);
    w.document.getElementById('b').click();
    return wacht(w).then(() => {
        assert.gelijk(w.vragen.length, 0, 'ongeldig formulier: geen vraag');
        assert.gelijk(w.verzonden.length, 0);
        assert.waar(!!w.document.querySelector('div.form_errors'), 'wel het foutvlak');
    });
});

test('formulier: na "ja" verstuurd, met dezelfde knop', () => {
    const w = pagina('<form id="f" data-confirm="Versturen?" onsubmit="return form_valid(this)">' +
        '<input name="naam" value="Jansen" data-required="J"><button name="actie" id="b" value="opslaan">Versturen</button></form>', true);
    w.document.getElementById('b').click();
    return wacht(w).then(() => {
        assert.gelijk(w.vragen.length, 1);
        assert.gelijk(JSON.stringify(w.verzonden), JSON.stringify(['opslaan']));
    });
});

test('formulier: bij "nee" niet verstuurd', () => {
    const w = pagina('<form id="f" data-confirm="Versturen?"><button id="b">Versturen</button></form>', false);
    w.document.getElementById('b').click();
    return wacht(w).then(() => assert.gelijk(w.verzonden.length, 0));
});

test('data-confirm op de verzendknop: de vraag van die knop, de andere knop vraagt niets', () => {
    const w = pagina('<form id="f"><button id="op" value="opslaan">Opslaan</button>' +
        '<button id="del" value="verwijder" data-confirm="Verwijderen?">Verwijderen</button></form>', true);
    w.document.getElementById('op').click();
    w.document.getElementById('del').click();
    return wacht(w).then(() => {
        assert.gelijk(w.vragen.map((v) => v.tekst).join('|'), 'Verwijderen?');
        assert.gelijk(JSON.stringify(w.verzonden), JSON.stringify(['opslaan', 'verwijder']));
    });
});

test('een onsubmit die het versturen zelf tegenhoudt (fetch) krijgt geen vraag', () => {
    const w = pagina('<form id="f" data-confirm="Versturen?" onsubmit="return false"><button id="b">Versturen</button></form>', true);
    w.document.getElementById('b').click();
    return wacht(w).then(() => assert.gelijk(w.vragen.length, 0));
});

test('een invoerveld met data-confirm (instellingen: vragen bij een gewijzigde waarde) wordt bij een klik niet gevraagd', () => {
    const w = pagina('<form id="f"><input id="t" name="x" data-confirm="Zeker?"></form>', true);
    w.document.getElementById('t').click();
    return wacht(w).then(() => assert.gelijk(w.vragen.length, 0));
});
