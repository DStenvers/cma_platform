/**
 * error-handler.js: een fout zonder leesbare melding krijgt de omstandigheden mee. Op productie (30 december 2026) stonden "Script error."
 * en "{}" in het log: het eerste is een script van een ander domein of een browserextensie, het tweede een foutobject dat
 * JSON.stringify leeg maakt.
 *
 * Run: node tests/js/run.js foutmelding-details
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');
const BRON = path.join(__dirname, '..', '..', '..', 'library', 'assets', 'js');

function pagina(bestand, html = '') {
    const dom = new JSDOM('<!doctype html><html><head></head><body>' + html + '</body></html>', { runScripts: 'outside-only', url: 'http://localhost/pagina?id=1' });
    const w = dom.window, verstuurd = [];
    w.navigator.sendBeacon = (url, fd) => { verstuurd.push({ message: fd.get('message'), stack: fd.get('stack'), extra: JSON.parse(fd.get('extraInfo')) }); return true; };
    w.eval(fs.readFileSync(path.join(BRON, bestand), 'utf8'));
    return {
        w, verstuurd,
        reden(r) { const e = new w.Event('unhandledrejection'); e.reason = r; w.dispatchEvent(e); return verstuurd[verstuurd.length - 1]; },
        fout(init) { w.dispatchEvent(new w.ErrorEvent('error', init)); return verstuurd[verstuurd.length - 1]; }
    };
}

for (const bestand of ['error-handler.js', 'error-handler.min.js']) {
    suite('error-handler: een fout zonder leesbare melding (' + bestand + ')');

    test('een foutobject uit een ander venster houdt zijn melding en stack', () => {
        const p = pagina(bestand);
        // Error van Node: voor het venster van jsdom een andere wereld, zoals een iframe of een extensie
        const v = p.reden(new TypeError('kan niet laden'));
        assert.gelijk(v.message, 'kan niet laden');
        assert.waar(v.stack.includes('TypeError'), 'stack mee');
        assert.gelijk(v.extra.soort, 'TypeError');
    });

    // Een verzoek dat de server niet bereikt; opties.vooraf krijgt het venster na de start van het verzoek
    async function mislukt(melding, start, vooraf) {
        const dom = new JSDOM('<!doctype html><body></body>', { runScripts: 'outside-only', url: 'http://localhost/cma/main.php' });
        const w = dom.window, verstuurd = [];
        w.navigator.sendBeacon = (url, fd) => { verstuurd.push({ message: fd.get('message'), extra: JSON.parse(fd.get('extraInfo')) }); return true; };
        let breek;
        w.fetch = () => new w.Promise((ok, nee) => { breek = () => nee(new w.TypeError(melding)); });
        w.eval(fs.readFileSync(path.join(BRON, bestand), 'utf8'));
        const p = start(w).then(() => null, (e) => e);
        if (vooraf) vooraf(w);
        breek();
        const e = new w.Event('unhandledrejection');
        e.reason = await p;
        w.dispatchEvent(e);
        return verstuurd;
    }

    test('een verzoek zonder antwoord zegt welk verzoek het was, in elke browser', async () => {
        for (const melding of ['Load failed', 'Failed to fetch']) {
            const v = await mislukt(melding, (w) => w.fetch('/cma/api/form_api.php?action=lijst', { method: 'post' }));
            assert.gelijk(v.length, 1);
            assert.gelijk(v[0].message, 'Geen antwoord van de server op POST /cma/api/form_api.php?action=lijst (' + melding + ')');
            assert.waar('secondenOnderweg' in v[0].extra && 'internet' in v[0].extra, 'duur en verbinding mee');
        }
    });

    test('ging de bezoeker zelf weg of naar een andere app, dan is het geen fout', async () => {
        for (const naam of ['pagehide', 'beforeunload']) {
            assert.gelijk((await mislukt('Load failed', (w) => w.fetch('/x'), (w) => w.dispatchEvent(new w.Event(naam)))).length, 0);
        }
        assert.gelijk((await mislukt('Load failed', (w) => w.fetch('/x'), (w) => w.document.dispatchEvent(new w.Event('visibilitychange')))).length, 0);
    });

    test('een leeg object is geen "{}" meer', () => {
        const v = pagina(bestand).reden({});
        assert.gelijk(v.message, 'Promise afgewezen zonder foutmelding (Object)');
        assert.gelijk(v.extra.scriptsAndereDomeinen, 'geen');
    });

    test('niets, lege tekst, tekst, een getal en een gevuld object', () => {
        const p = pagina(bestand);
        assert.gelijk(p.reden(undefined).message, 'Promise afgewezen zonder foutmelding (undefined)');
        assert.gelijk(p.reden(null).message, 'Promise afgewezen zonder foutmelding (null)');
        assert.gelijk(p.reden('').message, 'Promise afgewezen zonder foutmelding (lege tekst)');
        assert.gelijk(p.reden(0).message, 'Promise afgewezen zonder foutmelding (0)');
        assert.gelijk(p.reden('mislukt').message, 'mislukt');
        assert.gelijk(p.reden({ code: 5 }).message, '{"code":5}');
        const kring = {}; kring.zelf = kring;
        assert.gelijk(p.reden(kring).message, 'Promise afgewezen zonder foutmelding (Object)');
    });

    test('"Script error." noemt de scripts van andere domeinen en de laatste klik, zonder tekst of waarde', () => {
        const p = pagina(bestand, '<script src="/eigen.js"></script><script src="https://chat.voorbeeld.nl/w.js?sleutel=geheim"></script>'
            + '<script src="https://cdn.voorbeeld.nl/x.js" crossorigin="anonymous"></script><button id="bewaar" class="knop groot">Jan Jansen</button>');
        p.w.document.getElementById('bewaar').click();
        const v = p.fout({ message: 'Script error.' });
        assert.gelijk(v.message, 'Script error.');
        assert.gelijk(v.extra.scriptsAndereDomeinen, 'chat.voorbeeld.nl (zonder crossorigin), cdn.voorbeeld.nl');
        assert.waar(v.extra.laatsteKlik.startsWith('button#bewaar.knop.groot, '), v.extra.laatsteKlik);
        assert.waar(typeof v.extra.secondenNaLaden === 'number', 'tijd na het laden');
        assert.onwaar(/Jansen|geheim/.test(JSON.stringify(v)), 'geen tekst van de pagina en geen sleutel uit een adres');
    });

    test('een gewone fout met een foutobject krijgt geen omstandigheden', () => {
        const p = pagina(bestand);
        const v = p.fout({ message: 'x is not defined', error: new p.w.Error('x is not defined') });
        assert.diepgelijk(v.extra, { type: 'window.error' });
    });
}
