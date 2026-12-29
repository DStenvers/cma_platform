/**
 * titel-met-actie — de titel van een venster of zijpaneel: de naam van het formulier met wat er gebeurt.
 *
 * WAAROM DEZE TEST ER IS. Een formulier dat zelf al naar een handeling heet (Opleidingcode wijzigen) kreeg er nog een werkwoord
 * achter: "Opleidingcode wijzigen wijzigen". formActionTitle en de titel van het zijpaneel gebruiken nu allebei titelMetActie.
 */

const fs = require('fs');
const path = require('path');

const BRON = path.join(__dirname, '..', '..', 'assets', 'js', 'cma-utils.js');

function laadUtils() {
    const src = fs.readFileSync(BRON, 'utf8');
    const CMA = { utils: {} };
    for (const naam of ['formActionTitle', 'titelMetActie']) {
        const start = src.indexOf('CMA.utils.' + naam + ' = function');
        if (start === -1) { throw new Error(naam + ' niet gevonden in cma-utils.js'); }
        const eind = src.indexOf('\n};', start);
        new Function('CMA', src.slice(start, eind + 3))(CMA);
    }
    return CMA.utils;
}

suite('titel-met-actie');

test('gewone naam: het werkwoord erachter', () => {
    const u = laadUtils();
    assert.gelijk(u.formActionTitle('Opleiding', { recordId: 5, canEdit: true }), 'Opleiding wijzigen');
    assert.gelijk(u.formActionTitle('Opleiding', { recordId: null }), 'Opleiding toevoegen');
    assert.gelijk(u.titelMetActie('Opleiding', 'bekijken'), 'Opleiding bekijken');
});

test('naam die al op een handeling eindigt: geen tweede werkwoord', () => {
    const u = laadUtils();
    assert.gelijk(u.formActionTitle('Opleidingcode wijzigen', { recordId: 5, canEdit: true }), 'Opleidingcode wijzigen');
    assert.gelijk(u.titelMetActie('Opleidingcode wijzigen', 'bekijken'), 'Opleidingcode wijzigen');
    assert.gelijk(u.titelMetActie('Deelnemer toevoegen ', 'toevoegen'), 'Deelnemer toevoegen');
});

test('een woord dat alleen op zo een werkwoord lijkt, telt niet', () => {
    const u = laadUtils();
    assert.gelijk(u.titelMetActie('Wijzigingen', 'wijzigen'), 'Wijzigingen wijzigen');
});
