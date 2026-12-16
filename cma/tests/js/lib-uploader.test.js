/**
 * lib-uploader, het gedrag (de bron en de min: cma/tests/LibUploaderTest.php).
 *
 * show-link="false" (voor het bijsnijden in de CMA, cma/imageupload_crop.php): de naam van een geplaatst bestand als tekst.
 *
 * chunk-size: een groot bestand gaat in delen achter elkaar naar de server (het protocol van FineUploader).
 *
 * Aanleiding: een SCORM-pakket van 205 MB kwam nooit aan, want PHP liet per verzoek maar 8 MB toe (post_max_size). Met chunk-size
 * gaat het bestand in delen die elk onder die grens blijven.
 *
 * - Per deel: qqfile (het stuk van het bestand), qquuid (gelijk voor alle delen), qqpartindex (vanaf 0), qqtotalparts, qqfilename
 *   en qqtotalfilesize. De delen samen zijn precies het bestand.
 * - Pas na het antwoord op een deel gaat het volgende; het laatste antwoord geeft upload-complete (met het hele antwoord).
 * - Een fout op een tussendeel stopt het uploaden en meldt de fout van de server.
 * - Zonder chunk-size, of met een bestand kleiner dan één deel: één verzoek zonder de qq-velden, zoals vroeger.
 *
 * XMLHttpRequest wordt nagebootst: de test antwoordt zelf per verzoek.
 *
 * Run: node tests/js/run.js lib-uploader
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const UPLOADER = path.join(__dirname, '..', '..', '..', 'library', 'webcomponents', 'lib-uploader.js');

function pagina(attrs) {
    const dom = new JSDOM('<!doctype html><html><body></body></html>', { runScripts: 'dangerously', url: 'http://localhost/mod/scorm/' });
    const { window } = dom;
    const verzoeken = [];
    window.XMLHttpRequest = class {
        constructor() { this.upload = { addEventListener() {} }; this._l = {}; verzoeken.push(this); }
        addEventListener(n, f) { this._l[n] = f; }
        open(m, url) { this.methode = m; this.url = url; }
        send(data) { this.data = data; }
        antwoord(json) { this.responseText = JSON.stringify(json); this._l.load(); }
    };
    const s = window.document.createElement('script');
    s.textContent = fs.readFileSync(UPLOADER, 'utf8');
    window.document.body.appendChild(s);
    const el = window.document.createElement('lib-uploader');
    for (const [k, v] of Object.entries(attrs)) el.setAttribute(k, v);
    window.document.body.appendChild(el);
    const gebeurtenissen = [];
    el.addEventListener('upload-complete', (e) => gebeurtenissen.push(['klaar', e.detail]));
    el.addEventListener('upload-error', (e) => gebeurtenissen.push(['fout', e.detail]));
    return { window, el, verzoeken, gebeurtenissen };
}

async function tekst(blob) {
    return Buffer.from(await blob.arrayBuffer()).toString('utf8');
}

test('een bestand groter dan chunk-size gaat in delen, achter elkaar, met de qq-velden', async () => {
    const { window, el, verzoeken, gebeurtenissen } = pagina({ endpoint: 'admin/upload.php?csrf=x', extensions: 'zip', 'chunk-size': '4' });
    el._verwerk([new window.File(['abcdefghij'], 'pakket.zip')]);
    assert.gelijk(verzoeken.length, 1, 'eerst alleen het eerste deel');
    const d0 = verzoeken[0].data;
    assert.gelijk(verzoeken[0].methode, 'POST');
    assert.gelijk(verzoeken[0].url, 'admin/upload.php?csrf=x');
    assert.gelijk(d0.get('qqpartindex'), '0');
    assert.gelijk(d0.get('qqtotalparts'), '3');
    assert.gelijk(d0.get('qqfilename'), 'pakket.zip');
    assert.gelijk(d0.get('qqtotalfilesize'), '10');
    assert.gelijk(await tekst(d0.get('qqfile')), 'abcd');
    verzoeken[0].antwoord({ success: true });
    assert.gelijk(verzoeken.length, 2);
    assert.gelijk(verzoeken[1].data.get('qqpartindex'), '1');
    assert.gelijk(verzoeken[1].data.get('qquuid'), d0.get('qquuid'), 'dezelfde uuid voor alle delen');
    assert.gelijk(await tekst(verzoeken[1].data.get('qqfile')), 'efgh');
    verzoeken[1].antwoord({ success: true });
    assert.gelijk(await tekst(verzoeken[2].data.get('qqfile')), 'ij');
    assert.gelijk(gebeurtenissen.length, 0, 'nog niet klaar voor het laatste antwoord');
    verzoeken[2].antwoord({ success: true, filename: 'pakket.zip', id: 7 });
    assert.gelijk(verzoeken.length, 3);
    assert.gelijk(gebeurtenissen.length, 1);
    assert.gelijk(gebeurtenissen[0][0], 'klaar');
    assert.gelijk(gebeurtenissen[0][1].antwoord.id, 7, 'het hele antwoord van de server komt mee');
});

test('een fout op een tussendeel stopt en meldt de fout van de server', () => {
    const { window, el, verzoeken, gebeurtenissen } = pagina({ extensions: 'zip', 'chunk-size': '4' });
    el._verwerk([new window.File(['abcdefghij'], 'pakket.zip')]);
    verzoeken[0].antwoord({ success: false, error: 'Geen ruimte op de server' });
    assert.gelijk(verzoeken.length, 1, 'geen volgend deel');
    assert.gelijk(gebeurtenissen[0][0], 'fout');
    assert.gelijk(gebeurtenissen[0][1].error, 'Geen ruimte op de server');
});

test('zonder chunk-size, of kleiner dan één deel: één verzoek zonder de qq-velden', async () => {
    for (const attrs of [{ extensions: 'zip' }, { extensions: 'zip', 'chunk-size': '100' }]) {
        const { window, el, verzoeken, gebeurtenissen } = pagina(attrs);
        el._verwerk([new window.File(['abcdefghij'], 'pakket.zip')]);
        assert.gelijk(verzoeken.length, 1);
        assert.gelijk(verzoeken[0].data.get('qqpartindex'), null);
        assert.gelijk(await tekst(verzoeken[0].data.get('qqfile')), 'abcdefghij');
        verzoeken[0].antwoord({ success: true, filename: 'pakket.zip' });
        assert.gelijk(gebeurtenissen[0][0], 'klaar');
    }
});

test('show-link="false": de naam van het geplaatste bestand is tekst, geen link; zonder het attribuut een link naar link-base', async () => {
    for (const [attrs, link] of [[{ path: 'uploads/', 'show-link': 'false' }, false], [{ path: 'uploads/' }, true]]) {
        const { el, verzoeken, gebeurtenissen } = pagina(attrs);
        el._verwerk([new (el.ownerDocument.defaultView.File)(['x'], 'foto.jpg')]);
        verzoeken[0].antwoord({ success: true, filename: 'foto_1.jpg' });
        assert.gelijk(gebeurtenissen.length, 1, 'upload-complete');
        const naam = el.shadowRoot.querySelector('li.klaar .naam');
        assert.gelijk(naam.textContent, 'foto.jpg', 'de naam zoals gekozen');
        const a = naam.querySelector('a');
        assert.gelijk(!!a, link, link ? 'een link' : 'geen link');
        if (a) assert.gelijk(a.getAttribute('href'), 'uploads/foto_1.jpg');
    }
});

test('toon(): een al geplaatst bestand staat in de lijst met een link, één keer; een nieuwe upload vervangt het (één bestand)', async () => {
    const { el, verzoeken } = pagina({ path: '/uploads/x/', 'path-extra': 'OPL1/' });
    el.toon('OPL1/cv.pdf');
    el.toon('OPL1/cv.pdf');
    let rijen = el.shadowRoot.querySelectorAll('li.klaar');
    assert.gelijk(rijen.length, 1, 'één rij, ook na twee keer toon()');
    assert.gelijk(rijen[0].querySelector('a').getAttribute('href'), '/uploads/x/OPL1/cv.pdf');
    assert.gelijk(rijen[0].querySelector('.naam').textContent, 'cv.pdf');
    assert.gelijk(el.files.join(), 'cv.pdf');
    el.toon('');
    el.toon(null);
    assert.gelijk(el.shadowRoot.querySelectorAll('li').length, 1, 'leeg en null tonen niets');
    el.toon('ANDER/oud.pdf');
    rijen = el.shadowRoot.querySelectorAll('li.klaar');
    assert.gelijk(rijen.length, 1, 'één bestand: het vorige maakt plaats');
    assert.gelijk(rijen[0].querySelector('a').getAttribute('href'), '/uploads/x/ANDER/oud.pdf', 'een ander voorvoegsel: de link volgt de waarde');
    el.toon('map/OPL1/brief.pdf', '/elders/map/OPL1/brief.pdf');
    assert.gelijk(el.shadowRoot.querySelector('li.klaar a').getAttribute('href'), '/elders/map/OPL1/brief.pdf', 'een eigen href gaat voor');
    el._verwerk([new (el.ownerDocument.defaultView.File)(['x'], 'nieuw.pdf')]);
    verzoeken[0].antwoord({ success: true, filename: 'nieuw.pdf' });
    rijen = el.shadowRoot.querySelectorAll('li.klaar');
    assert.gelijk(rijen.length, 1, 'na een upload alleen het nieuwe bestand');
    assert.gelijk(rijen[0].querySelector('a').getAttribute('href'), '/uploads/x/OPL1/nieuw.pdf');
});

test('removable: het kruisje haalt het bestand weg, leegt het veld en geeft upload-remove', async () => {
    const { window, el } = pagina({ path: '/u/', removable: '', field: 'veld' });
    const veld = window.document.createElement('input'); veld.id = 'veld'; window.document.body.appendChild(veld);
    const weg = [];
    el.addEventListener('upload-remove', (e) => weg.push(e.detail.filename));
    el.toon('a.pdf');
    assert.gelijk(veld.value, 'a.pdf');
    el.shadowRoot.querySelector('li.klaar button.verwijder').click();
    assert.gelijk(el.shadowRoot.querySelectorAll('li').length, 0, 'de rij is weg');
    assert.gelijk(veld.value, '', 'het veld is leeg');
    assert.gelijk(weg.join(), 'a.pdf', 'upload-remove met de naam');
});
