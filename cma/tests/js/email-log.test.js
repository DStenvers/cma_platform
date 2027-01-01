/**
 * Het mailvenster van de e-mail log (assets/js/email-log.js): een record opent als bericht in een lib-dialog, tekst uit de log
 * komt er als tekst in (geen HTML), de mail zelf in een iframe zonder scripts, en doorsturen meldt wat er echt gebeurde.
 *
 * Run: node tests/js/run.js email-log
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const CMA = path.join(__dirname, '..', '..');
const DIALOG = fs.readFileSync(path.join(CMA, '..', 'library', 'webcomponents', 'lib-dialog.js'), 'utf8');
const BRON = fs.readFileSync(path.join(CMA, 'assets', 'js', 'email-log.js'), 'utf8');
const UTILS = fs.readFileSync(path.join(CMA, 'assets', 'js', 'cma-utils.js'), 'utf8');

const MAIL = { id: 7, date: '2026-12-30 09:05:00', from: 'info@example.test', fromName: 'De <img src=x> Site', to: 'a@example.test', cc: '', bcc: '',
    subject: '<script>1</script>Hallo', body: '<p>Dag</p>', status: 'sent', error: '', environment: 'P', user: '',
    attachments: [{ name: 'weg.pdf', size: null, available: false }] };

function pagina(antwoorden) {
    const w = new JSDOM('<!doctype html><html><body></body></html>', { runScripts: 'dangerously', pretendToBeVisual: true, url: 'http://localhost/cma/form/emaillog' }).window;
    w.gestuurd = []; w.meldingen = []; w.adres = []; w.herladen = 0;
    w.fetch = (url, opties) => {
        const data = Object.fromEntries(opties.body);
        w.gestuurd.push(data);
        const a = antwoorden[data.action];
        return a instanceof Error ? Promise.reject(a) : Promise.resolve({ json: () => Promise.resolve(JSON.parse(JSON.stringify(a))) });
    };
    ['success', 'warning', 'error'].forEach((soort) => { w.libToast = w.libToast || {}; w.libToast[soort] = (t) => w.meldingen.push(soort + ': ' + t); });
    w.CMA = { utils: {}, url: { update: (s) => w.adres.push(s) }, FormController: { getController: () => ({ loadList: () => { w.herladen++; } }) } };
    w.eval(DIALOG);
    w.eval(BRON);
    return w;
}
const wacht = (w, ms) => new Promise((klaar) => w.setTimeout(klaar, ms || 20));
const q = (w, s) => w.document.querySelector('lib-dialog.mail-dialog ' + s);
const knop = (w, tekst) => Array.from(w.document.querySelectorAll('.mail-window button')).find((b) => b.textContent === tekst);

suite('e-mail log: mailvenster');

test('toont het bericht; gegevens uit de log zijn tekst en de mail kan geen scripts draaien', async () => {
    const w = pagina({ get: { success: true, message: MAIL } });
    w.CMA.recordWindows.emaillog(7);
    await wacht(w);
    assert.gelijk(q(w, '.mail-window__subject').textContent, '<script>1</script>Hallo');
    assert.gelijk(q(w, '.mail-window__from').textContent, 'De <img src=x> Site <info@example.test>');
    assert.gelijk(q(w, '.mail-window img'), null);
    assert.gelijk(q(w, '.mail-window__status').textContent, 'Verzonden');
    assert.gelijk(q(w, '.mail-window__attachment--gone').textContent, 'weg.pdfniet meer aanwezig');
    const frame = q(w, 'iframe');
    assert.gelijk(frame.getAttribute('sandbox').includes('allow-scripts'), false);
    assert.gelijk(frame.getAttribute('srcdoc').includes('<p>Dag</p>'), true);
    assert.gelijk(['CC', 'BCC'].some((l) => q(w, '.mail-window__names').textContent.includes(l)), false);
});

test('een door de mailserver geweigerde mail (bounced) zegt dat, met de reden eronder', async () => {
    const w = pagina({ get: { success: true, message: Object.assign({}, MAIL, { status: 'bounced', error: 'Niet afgeleverd bij a@example.test: het adres bestaat niet' }) } });
    w.CMA.recordWindows.emaillog(7);
    await wacht(w);
    assert.gelijk(q(w, '.mail-window__status').textContent, 'Geweigerd door de mailserver');
    assert.gelijk(q(w, '.mail-window__status').className.includes('--error'), true);
    assert.gelijk(q(w, '.mail-window__error').textContent, 'Niet afgeleverd bij a@example.test: het adres bestaat niet');
});

test('medewerker en datum staan naast het onderwerp, Aan/CC/BCC samen op een rij, zonder omgeving', async () => {
    const w = pagina({ get: { success: true, message: Object.assign({}, MAIL, { user: 'Jan Jansen', cc: 'c@example.test', bcc: 'b@example.test' }) } });
    w.CMA.recordWindows.emaillog(7);
    await wacht(w);
    const kop = q(w, '.mail-window__top');
    assert.gelijk(['.mail-window__subject', '.mail-window__user', '.mail-window__date'].every((c) => kop.querySelector(c)), true);
    assert.gelijk(kop.querySelector('.mail-window__user').textContent, 'Jan Jansen');
    assert.gelijk(q(w, '.mail-window__recipients').textContent, 'Aana@example.testCCc@example.testBCCb@example.test');
    assert.gelijk(q(w, '.mail-window__head').textContent.includes('omgeving'), false);
});

test('is de organisatie zelf de afzender, dan staat het favicon in plaats van de initialen', async () => {
    const w = pagina({ get: { success: true, message: Object.assign({}, MAIL, { fromName: 'Voorbeeld Site', fromCompany: true }) } });
    const iconen = [];
    const maak = w.document.createElement.bind(w.document);
    w.document.createElement = (tag) => { const n = maak(tag); if (tag === 'img') iconen.push(n); return n; };
    w.CMA.emailLog.open(7);
    await wacht(w);
    assert.gelijk(q(w, '.mail-window__avatar').textContent, 'VS');   // tot het icoon er is, en als het er niet is
    assert.gelijk(iconen[0].getAttribute('src'), '/favicon.ico');
    iconen[0].dispatchEvent(new w.Event('load'));
    assert.gelijk(q(w, '.mail-window__avatar').textContent, '');
    assert.gelijk(q(w, '.mail-window__avatar--icon img') === iconen[0], true);
});

test('een mail die niet te lezen is geeft een melding in het venster', async () => {
    const w = pagina({ get: { success: false, error: 'E-mail niet gevonden' } });
    w.CMA.emailLog.open(7);
    await wacht(w);
    assert.gelijk(q(w, '.mail-window__error').textContent, 'De e-mail is niet te openen: E-mail niet gevonden');
});

test('doorsturen: een fout blijft bij het formulier staan, daarna meldt hij dat de mail gesimuleerd is', async () => {
    const antwoorden = { get: { success: true, message: MAIL }, forward: { success: false, error: 'Geen geldig e-mailadres: x' } };
    const w = pagina(antwoorden);
    w.CMA.emailLog.open(7);
    await wacht(w);
    const paneel = q(w, '.mail-window__forward');
    assert.gelijk(paneel.hidden, true);
    w.document.querySelector('.mail-window__command .lnr-arrow-right').parentNode.click();
    assert.gelijk(paneel.hidden, false);
    paneel.elements.to.value = 'x';
    paneel.dispatchEvent(new w.Event('submit', { cancelable: true }));
    await wacht(w);
    assert.gelijk(q(w, '.mail-window__forward-error').textContent, 'Geen geldig e-mailadres: x');
    assert.gelijk(paneel.elements.to.value, 'x');

    antwoorden.forward = { success: true, error: '', mode: 'simulated', warnings: [] };
    paneel.dispatchEvent(new w.Event('submit', { cancelable: true }));
    await wacht(w);
    assert.gelijk(paneel.hidden, true);
    assert.gelijk(w.meldingen.join('|'), 'warning: Lokale omgeving: de e-mail is gesimuleerd en niet echt verzonden');
    assert.gelijk(w.herladen, 1);
});

test('de vraag bij opnieuw verzenden noemt elk adres, ook met een naam erbij, en voert er geen HTML uit', async () => {
    const w = pagina({ get: { success: true, message: Object.assign({}, MAIL, { to: 'Anna <anna@example.test>, <img src=x onerror=1>' }) } });
    w.CMA.emailLog.open(7);
    await wacht(w);
    knop(w, 'Opnieuw verzenden').click();
    await wacht(w);
    const vraag = w.document.querySelector('lib-dialog[data-programmatic]');
    assert.gelijk(vraag.textContent.includes('Anna (anna@example.test)'), true);
    assert.gelijk(vraag.querySelector('img'), null);
});

test('elk icoon van het venster zit in het lettertype van het CMA', () => {
    const css = fs.readFileSync(path.join(CMA, 'assets', 'css', 'style.css'), 'utf8');
    const ontbreekt = Array.from(new Set(BRON.match(/lnr-[a-z0-9-]+/g))).filter((i) => !css.includes('.' + i + '::before'));
    assert.gelijk(ontbreekt.join(' '), '');
});

test('verwijderen vraagt eerst en sluit het venster; sluiten zet het adres terug op de lijst', async () => {
    const w = pagina({ get: { success: true, message: MAIL }, delete: { success: true, error: '' } });
    w.CMA.emailLog.open(7);
    await wacht(w);
    knop(w, 'Verwijderen').click();
    await wacht(w);
    assert.gelijk(w.gestuurd.length, 1);
    w.document.querySelector('lib-dialog[data-programmatic] .btn-primary, lib-dialog[data-programmatic] [data-action="confirm"]').click();
    await wacht(w, 400);
    assert.gelijk(w.gestuurd[1].action, 'delete');
    assert.gelijk(w.document.querySelector('lib-dialog.mail-dialog'), null);
    assert.gelijk(w.adres[0].recordId, null);
});

test('openFormPopup geeft een bestaand record aan het eigen venster, een ander formulier niet', () => {
    const w = new JSDOM('<!doctype html><html><body></body></html>', { runScripts: 'dangerously', url: 'http://localhost/cma/' }).window;
    w.eval(UTILS);
    const geopend = [];
    w.CMA.recordWindows.emaillog = (id) => geopend.push('mail ' + id);
    w.CMA.url = { toPageUrl: (o) => { geopend.push('paneel ' + o.form); return '#'; }, parse: () => ({}), getDepth: () => 1, update: () => {} };
    w.lib_IsOpenUrl = () => true;
    w.CMA.utils.openFormPopup({ formId: 'emaillog', recordId: 0 });
    w.CMA.utils.openFormPopup({ formId: 'users', recordId: 3 });
    assert.gelijk(geopend.join('|'), 'mail 0|paneel users');
});
