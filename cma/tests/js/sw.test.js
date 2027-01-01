/**
 * sw.js: de service worker die lege formulierschermen bewaart. Een gewijzigd formulier moet na het laden van de CMA (F5) meteen te
 * zien zijn, en anders bij de volgende keer openen; de browsercache mag de oude versie niet teruggeven.
 *
 * Draait de echte bron in cma/sw.js met nagemaakte caches en fetch.
 */

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const BRON = fs.readFileSync(path.join(__dirname, '..', '..', 'sw.js'), 'utf8');

function maakWorker() {
    const opslag = new Map(), luister = {}, w = { versie: 'oud', opties: [] };
    const caches = {
        open: async (naam) => {
            if (!opslag.has(naam)) opslag.set(naam, new Map());
            const c = opslag.get(naam);
            return { match: async (r) => c.get(r.url), put: async (r, a) => { c.set(r.url, a); }, keys: async () => [...c.keys()] };
        },
        delete: async (naam) => opslag.delete(naam),
        keys: async () => [...opslag.keys()],
    };
    const fetch = async (verzoek, opties) => {
        w.opties.push(opties);
        const antwoord = { ok: true, status: 200, tekst: w.versie };
        antwoord.clone = () => antwoord;
        return antwoord;
    };
    vm.runInNewContext(BRON, { self: { addEventListener: (n, f) => { luister[n] = f; }, skipWaiting() {}, clients: { claim() {} } }, caches, fetch, URL, console, Promise });
    w.vraag = async (url, destination) => {
        let antwoord = null;
        const wacht = [];
        luister.fetch({ request: { url, mode: 'navigate', destination }, respondWith: (p) => { antwoord = p; }, waitUntil: (p) => wacht.push(p) });
        const uit = antwoord && (await antwoord).tekst;
        await Promise.all(wacht);
        await new Promise((r) => setTimeout(r, 0));   // het ophalen op de achtergrond
        return uit;
    };
    return w;
}

const FORM = 'https://site.example/cma/form.php?form=trainingen', CMA = 'https://site.example/cma/main.php';

suite('sw.js: gewijzigde formulieren');

test('na het laden van de CMA (F5) staat een gewijzigd formulier er meteen', async () => {
    const w = maakWorker();
    await w.vraag(CMA, 'document');
    assert.gelijk(await w.vraag(FORM, 'iframe'), 'oud');
    w.versie = 'nieuw';
    await w.vraag(CMA, 'document');
    assert.gelijk(await w.vraag(FORM, 'iframe'), 'nieuw');
});

test('zonder F5 bij de tweede keer openen', async () => {
    const w = maakWorker();
    await w.vraag(FORM, 'iframe');
    w.versie = 'nieuw';
    assert.gelijk(await w.vraag(FORM, 'iframe'), 'oud', 'eerst het bewaarde scherm, dat is snel');
    assert.gelijk(await w.vraag(FORM, 'iframe'), 'nieuw');
});

test('de browsercache antwoordt niet in plaats van de server', async () => {
    const w = maakWorker();
    await w.vraag(FORM, 'iframe');
    assert.gelijk(w.opties[0] && w.opties[0].cache, 'no-cache');
});
