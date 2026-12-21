/**
 * lib-table op een telefoon: elke regel een kaart (lib-table.js, _kaartenBijwerken). Op de kaart de eerste ingevulde velden in de
 * volgorde van de kolommen (kaart-velden, standaard 3; het eerste is de kop), lege velden niet, de andere onder het pijltje; het
 * pijltje opent de regel niet. Verborgen kolommen (Kolommen kiezen) staan niet op de kaart; de regel boven de kaarten zegt wat er op
 * de kaart staat en opent Kolommen kiezen. In het menu (drie puntjes) zet Kaartweergave de kaarten uit en aan, onthouden in localStorage.
 * Op de computer en met geen-kaarten verandert er niets.
 *
 * Run: node tests/js/run.js lib-table-kaarten
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const LIBTABLE = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'webcomponents', 'lib-table.js'), 'utf8');

const KOP = '<thead><tr><th>Groep</th><th>Deelnemer</th><th>Instelling</th><th>Uitkomst</th><th>Status</th></tr></thead>';
const RIJEN = '<tr data-id="1"><td>GZ2025-E</td><td>Mark Bakker</td><td>Voorbeeldinstelling</td><td>Akkoord</td><td>Uitgevoerd</td></tr>'
    + '<tr data-id="2"><td></td><td> </td><td>Tweede instelling</td><td>Nog niet beoordeeld</td><td></td></tr>'
    + '<tr data-id="3"><td>KP2026-A</td><td>Sanne Jansen</td><td></td><td></td><td></td></tr>';

function tabel({ telefoon = true, attrs = '', verborgen = null, opslag = null } = {}) {
    const dom = new JSDOM('<!doctype html><html><head></head><body><lib-table row-href="detail.php?id=[id]"' + attrs + '><table id="dispensaties">' + KOP
        + '<tbody>' + RIJEN + '</tbody></table></lib-table></body></html>', { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/rapport.php' });
    const w = dom.window;
    const luisteraars = [];
    const mq = { matches: telefoon, addEventListener: (t, f) => luisteraars.push(f), removeEventListener: () => {} };
    w.matchMedia = (q) => { mq.query = q; return mq; };
    const s = w.document.createElement('script');
    s.textContent = LIBTABLE;
    w.document.head.appendChild(s);
    const lt = w.document.querySelector('lib-table');
    if (verborgen) {
        const sleutel = lt._colsStorageKey && (lt._table = lt.querySelector('table'), lt._colsStorageKey());
        lt._table = null;
        w.localStorage.setItem(sleutel, JSON.stringify(verborgen));
    }
    if (opslag) Object.entries(opslag).forEach(([k, v]) => w.localStorage.setItem(k, v));
    let geopend = 0;
    lt.openFieldChooser = () => { geopend++; };
    lt._initialize();
    const rij = (id) => w.document.querySelector('tbody tr[data-id="' + id + '"]');
    const voor = (id) => [...rij(id).cells].filter((td) => td.classList.contains('lt-kaart-voor')).map((td) => td.dataset.kop).join(', ');
    const kop = (id) => ([...rij(id).cells].find((td) => td.classList.contains('lt-kaart-kop')) || {}).textContent;
    return { w, lt, mq, luisteraars, rij, voor, kop, geopend: () => geopend };
}

test('telefoon: kaarten met de eerste drie ingevulde velden, de eerste als kop', () => {
    const t = tabel();
    assert.waar(t.lt.classList.contains('lt-kaarten'), 'de klasse lt-kaarten staat op lib-table');
    assert.gelijk(t.mq.query, '(max-width: 767.98px) and (pointer: coarse)');
    assert.gelijk(t.rij(1).cells[3].dataset.kop, 'Uitkomst', 'elk veld draagt zijn kolomnaam');
    assert.gelijk(t.voor(1), 'Groep, Deelnemer, Instelling');
    assert.gelijk(t.kop(1).trim(), 'GZ2025-E');
    // Lege velden schuiven op: de kaart is nooit leeg als er verderop iets staat
    assert.gelijk(t.voor(2), 'Instelling, Uitkomst');
    assert.gelijk(t.kop(2).trim(), 'Tweede instelling');
    assert.waar(t.rij(2).cells[0].classList.contains('lt-leeg') && t.rij(2).cells[1].classList.contains('lt-leeg'), 'een leeg veld (ook alleen een spatie) is leeg');
});

test('het pijltje alleen bij meer velden; het klapt open zonder de regel te openen', () => {
    const t = tabel();
    const knop = t.rij(1).querySelector('.lt-kaart-meer');
    assert.waar(!!knop, 'regel 1 heeft vijf velden: een pijltje');
    assert.waar(knop.parentElement.classList.contains('lt-kaart-kop'), 'het pijltje staat in de kop van de kaart');
    assert.waar(!t.rij(2).querySelector('.lt-kaart-meer') && !t.rij(3).querySelector('.lt-kaart-meer'), 'twee velden: geen pijltje');
    const voor = t.w.location.href;
    knop.click();
    assert.waar(t.rij(1).classList.contains('lt-kaart-open'), 'open na een tik');
    assert.gelijk(knop.getAttribute('aria-expanded'), 'true');
    assert.gelijk(t.w.location.href, voor, 'het pijltje opende de regel');
    knop.click();
    assert.waar(!t.rij(1).classList.contains('lt-kaart-open'), 'weer dicht');
    assert.gelijk(t.lt._getCellValue(t.rij(1).cells[0]), 'GZ2025-E', 'het pijltje telt niet mee bij sorteren en filteren');
});

test('kaart-velden en verborgen kolommen bepalen wat er op de kaart staat', () => {
    const t = tabel({ attrs: ' kaart-velden="2"', verborgen: ['Deelnemer'] });
    assert.gelijk(t.voor(1), 'Groep, Instelling', 'Deelnemer is verborgen, Instelling schuift op');
    assert.gelijk(t.voor(3), 'Groep', 'een verborgen kolom komt ook niet als enige gevulde op de kaart');
    assert.waar(!t.rij(3).querySelector('.lt-kaart-meer'), 'en niet onder het pijltje');
});

test('de regel boven de kaarten: wat er op de kaart staat, en Kolommen kiezen', () => {
    const t = tabel();
    const hint = t.w.document.querySelector('lib-table > p.lt-kaart-hint');
    assert.waar(!!hint && !hint.hidden, 'de regel staat boven de tabel');
    assert.gelijk(hint.textContent, 'De eerste 3 ingevulde velden staan op de kaart. Kolommen kiezen');
    hint.querySelector('button').click();
    assert.gelijk(t.geopend(), 1, 'de knop opent Kolommen kiezen');
});

test('op de computer en met geen-kaarten verandert er niets; draait de telefoon, dan wel', () => {
    const pc = tabel({ telefoon: false });
    assert.waar(!pc.lt.classList.contains('lt-kaarten') && !pc.rij(1).querySelector('.lt-kaart-meer'), 'computer: geen kaarten');
    const uit = tabel({ attrs: ' geen-kaarten' });
    assert.waar(!uit.lt.classList.contains('lt-kaarten') && !uit.rij(1).querySelector('.lt-kaart-meer'), 'geen-kaarten: geen kaarten');
    pc.mq.matches = true;
    pc.luisteraars.forEach((f) => f());
    assert.waar(pc.lt.classList.contains('lt-kaarten') && !!pc.rij(1).querySelector('.lt-kaart-meer'), 'na de wissel naar telefoonformaat wel');
});

test('kaarten: ook op de computer kaarten (een voorbeeld, zoals in de storybook), en het attribuut weghalen geeft weer een tabel', () => {
    const pc = tabel({ telefoon: false, attrs: ' kaarten' });
    assert.waar(pc.lt.classList.contains('lt-kaarten') && !!pc.rij(1).querySelector('.lt-kaart-meer'), 'kaarten op de computer');
    pc.lt.removeAttribute('kaarten');
    assert.waar(!pc.lt.classList.contains('lt-kaarten'), 'zonder kaarten: een tabel');
    pc.lt.setAttribute('kaarten', '');
    assert.waar(pc.lt.classList.contains('lt-kaarten'), 'weer aan');
    const uit = tabel({ telefoon: false, attrs: ' kaarten geen-kaarten' });
    assert.waar(!uit.lt.classList.contains('lt-kaarten'), 'geen-kaarten gaat voor');
});

test('het menu (drie puntjes): na de export een scheidingslijn, dan Kolommen kiezen en op een telefoon Kaartweergave', () => {
    const t = tabel();
    const items = [...t.w.document.querySelectorAll('lib-table .export-menu ul > li')];
    const namen = items.filter((li) => !li.hidden).map((li) => (li.classList.contains('separator') ? '—' : li.textContent.trim()));
    const sep = namen.indexOf('—');
    assert.waar(sep > 0, 'er is een scheidingslijn: ' + namen.join(' | '));
    assert.waar(namen.slice(sep + 1).includes('Kolommen kiezen') && namen[namen.length - 1] === 'Kaartweergave', 'na de lijn Kolommen kiezen en Kaartweergave: ' + namen.join(' | '));
    assert.waar(namen.slice(0, sep).every((n) => n !== 'Kolommen kiezen' && n !== 'Kaartweergave'), 'vóór de lijn alleen de export');
    const keuze = t.w.document.querySelector('lib-table li.lt-kaart-keuze');
    assert.gelijk(keuze.getAttribute('aria-checked'), 'true', 'de kaarten staan aan');
    const pc = tabel({ telefoon: false });
    const pcKeuze = pc.w.document.querySelector('lib-table li.lt-kaart-keuze');
    assert.waar(!pcKeuze || pcKeuze.hidden, 'op de computer geen Kaartweergave');
});

test('Kaartweergave uitzetten: een gewone tabel, onthouden in localStorage, ook na opnieuw laden; weer aan haalt de keuze weg', () => {
    const t = tabel();
    t.w.document.querySelector('lib-table li.lt-kaart-keuze').click();
    assert.waar(!t.lt.classList.contains('lt-kaarten'), 'na de tik geen kaarten');
    assert.gelijk(t.w.document.querySelector('lib-table li.lt-kaart-keuze').getAttribute('aria-checked'), 'false');
    const sleutel = Object.keys(t.w.localStorage).find((k) => k.startsWith('cma_tableKaarten_'));
    assert.waar(!!sleutel && t.w.localStorage.getItem(sleutel) === '0', 'de keuze staat in localStorage');
    // Opnieuw laden: dezelfde pagina leest de keuze terug
    const weer = tabel({ opslag: { [sleutel]: '0' } });
    assert.waar(!weer.lt.classList.contains('lt-kaarten'), 'na opnieuw laden nog steeds een tabel');
    assert.gelijk(weer.w.document.querySelector('lib-table li.lt-kaart-keuze').getAttribute('aria-checked'), 'false', 'en het vinkje staat uit');
    t.w.document.querySelector('lib-table li.lt-kaart-keuze').click();
    assert.waar(t.lt.classList.contains('lt-kaarten'), 'weer kaarten');
    assert.gelijk(t.w.localStorage.getItem(sleutel), null, 'aan is de standaard: de sleutel is weg');
});
