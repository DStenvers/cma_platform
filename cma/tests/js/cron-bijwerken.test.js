/**
 * Geplande taken (tools/tools_cron.php): loopt er een taak of wacht er een op de volgende tik, dan werkt het scherm elke 10 seconden
 * de lijst bij met cmaCronBijwerken(). Dat gebeurt in de cellen zelf (sortering, filter en een open zijpaneel blijven staan), en de
 * status per taak blijft tussen twee keer bewaard, zodat een taak die klaar is één keer zijn uitkomst meldt. De functie komt
 * rechtstreeks uit tools_cron.php.
 */

const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const BRON = fs.readFileSync(path.join(__dirname, '..', '..', 'tools', 'tools_cron.php'), 'utf8');
const FUNCTIE = BRON.split('// cmaCronBijwerken:begin')[1].split('// cmaCronBijwerken:eind')[0];

/** Een rij zoals tools_cron.php hem schrijft. */
function rij(taak, status, laatste, resultaat) {
    return '<tr data-task="' + taak + '"><td><a class="cron-details" data-naam="Taak ' + taak + '">Taak ' + taak + '</a></td>'
        + '<td class="cma-cron__aan"><span class="cma-cron__status">' + (status ? ' <lib-label type="information">' + status + '</lib-label>' : '') + '</span></td>'
        + '<td class="cma-cron__volgende" data-sort="100">morgen</td>'
        + '<td class="cma-cron__laatste" data-sort="' + laatste + '">' + laatste + '</td>'
        + '<td class="cma-cron__resultaat">' + resultaat + '</td></tr>';
}
function lijst(...rijen) {
    const w = new JSDOM('<table><tbody>' + rijen.join('') + '</tbody></table>', { runScripts: 'outside-only' }).window;
    w.eval(FUNCTIE);
    return w;
}
function vers(...rijen) {
    return new JSDOM('<table><tbody>' + rijen.join('') + '</tbody></table>').window.document;
}

suite('Geplande taken: de lijst bijwerken zolang een taak loopt of wacht');

test('niets loopt of wacht: niet bijwerken', () => {
    const w = lijst(rij('a', '', 1, ''), rij('b', '', 1, ''));
    assert.onwaar(w.cmaCronBijwerken(w.document, w.document, {}).actief);
});

test('een taak wacht op de klok of loopt: bijwerken', () => {
    const w = lijst(rij('a', 'Start bij de volgende tik', 1, ''), rij('b', '', 1, ''));
    assert.waar(w.cmaCronBijwerken(w.document, w.document, {}).actief);
    const w2 = lijst(rij('a', 'Bezig', 1, ''));
    assert.waar(w2.cmaCronBijwerken(w2.document, w2.document, {}).actief);
});

test('van wachten via bezig naar klaar: de cellen bijgewerkt, één keer een melding met de uitkomst, daarna stoppen', () => {
    const w = lijst(rij('a', 'Start bij de volgende tik', 1, ''), rij('b', '', 1, ''));
    const stand = {};
    w.cmaCronBijwerken(w.document, w.document, stand);

    let uit = w.cmaCronBijwerken(w.document, vers(rij('a', 'Bezig', 2, ''), rij('b', '', 1, '')), stand);
    assert.diepgelijk(uit.klaar, [], 'nog bezig: geen melding');
    assert.waar(uit.actief);
    assert.gelijk(w.document.querySelector('tr[data-task="a"] .cma-cron__status').textContent.trim(), 'Bezig');

    const fout = '<lib-label type="error">Fout</lib-label> Gestopt met exitcode 1';
    uit = w.cmaCronBijwerken(w.document, vers(rij('a', '', 2, fout), rij('b', '', 1, '')), stand);
    assert.diepgelijk(uit.klaar, [{ naam: 'Taak a', type: 'error', tekst: 'Fout: Gestopt met exitcode 1' }]);
    assert.onwaar(uit.actief, 'niets loopt meer');
    assert.gelijk(w.document.querySelector('tr[data-task="a"] .cma-cron__status').textContent, '');
    assert.gelijk(w.document.querySelector('tr[data-task="a"] .cma-cron__resultaat').innerHTML, fout);
    assert.gelijk(w.document.querySelector('tr[data-task="a"] .cma-cron__laatste').getAttribute('data-sort'), '2', 'sorteerwaarde mee');

    uit = w.cmaCronBijwerken(w.document, vers(rij('a', '', 2, fout), rij('b', '', 1, '')), stand);
    assert.diepgelijk(uit.klaar, [], 'geen tweede melding');
});

test('de rij zelf blijft staan (dezelfde elementen), dus ook de volgorde na sorteren', () => {
    const w = lijst(rij('b', 'Bezig', 1, ''), rij('a', '', 1, ''));
    const eerste = w.document.querySelector('tr');
    w.cmaCronBijwerken(w.document, vers(rij('a', '', 1, ''), rij('b', 'Bezig', 2, '')), {});
    assert.gelijk(w.document.querySelector('tr'), eerste);
    assert.gelijk(eerste.dataset.task, 'b');
});

test('een taak die in de tussentijd verschijnt of verdwijnt, breekt niets', () => {
    const w = lijst(rij('a', 'Bezig', 1, ''));
    const uit = w.cmaCronBijwerken(w.document, vers(rij('c', 'Bezig', 1, '')), {});
    assert.diepgelijk(uit.klaar, []);
});

test('het scherm roept het elke 10 seconden aan, met de bewaarde stand, en meldt klaar met een toast', () => {
    assert.waar(/setTimeout\(bijwerken, 10000\)/.test(BRON), 'elke 10 seconden');
    assert.waar(/cmaCronBijwerken\(document, new DOMParser\(\)\.parseFromString\([^)]*\), 'text\/html'\), stand\)/.test(BRON), 'met de bewaarde stand');
    assert.waar(/libToast\.show\(k\.naam/.test(BRON), 'toast bij klaar');
    assert.waar(/<tr data-task="/.test(BRON) && /class="cma-cron__status"/.test(BRON), 'de rijen en de status zijn te herkennen');
});
