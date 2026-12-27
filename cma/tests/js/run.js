#!/usr/bin/env node
/**
 * Testloper voor de JavaScript-kant van de CMA.
 *
 * Cypress test tegen een draaiende site; deze loper niet. Hij bouwt met jsdom
 * een document in het geheugen, laadt de te testen functies erin en controleert
 * de afspraken. Dat is wat "bewijzen" hier kan betekenen zonder site: elke
 * bewering is een uitvoerbare test die ook op een kale werkplek draait.
 *
 *   node tests/js/run.js            alle tests
 *   node tests/js/run.js formstate  alleen tests/js/formstate.test.js
 */

const fs = require('fs');
const path = require('path');

const TEST_DIR = __dirname;
const filter = process.argv[2] || '';

let huidigeSuite = '';
let geslaagd = 0;
const gefaald = [];

global.suite = (naam) => { huidigeSuite = naam; console.log('\n  ' + naam); };

// Een test mag een Promise teruggeven. Dat is nodig zodra het te bewijzen gedrag pas na een
// timer of een microtask klaar is - een web component bouwt zijn inhoud bijvoorbeeld niet in
// dezelfde tik als waarin het document wordt opgebouwd. Zulke tests worden afgewacht voordat
// de samenvatting wordt getrokken; hun regel verschijnt dus later in de uitvoer.
const lopend = [];
function noteerGeslaagd(naam) {
    geslaagd++;
    console.log('    \u001b[32m\u2713\u001b[39m ' + naam);
}
function noteerFout(suite, naam, e) {
    gefaald.push({ suite: suite, naam: naam, fout: e });
    console.log('    \u001b[31m\u2717\u001b[39m ' + naam);
    console.log('      ' + String(e && e.message ? e.message : e).split('\n')[0]);
}

global.test = (naam, fn) => {
    const suiteNu = huidigeSuite;
    try {
        const uitkomst = fn();
        if (uitkomst && typeof uitkomst.then === 'function') {
            lopend.push(uitkomst.then(function () { noteerGeslaagd(naam); },
                                      function (e) { noteerFout(suiteNu, naam, e); }));
            return;
        }
        noteerGeslaagd(naam);
    } catch (e) {
        noteerFout(suiteNu, naam, e);
    }
};

global.assert = {
    gelijk(werkelijk, verwacht, bericht) {
        if (werkelijk !== verwacht) {
            throw new Error((bericht ? bericht + ': ' : '') +
                'verwacht ' + JSON.stringify(verwacht) + ', kreeg ' + JSON.stringify(werkelijk));
        }
    },
    diepgelijk(werkelijk, verwacht, bericht) {
        const a = JSON.stringify(werkelijk);
        const b = JSON.stringify(verwacht);
        if (a !== b) {
            throw new Error((bericht ? bericht + ': ' : '') + 'verwacht ' + b + ', kreeg ' + a);
        }
    },
    waar(waarde, bericht) {
        if (waarde !== true) {
            throw new Error((bericht || 'verwacht true') + ', kreeg ' + JSON.stringify(waarde));
        }
    },
    onwaar(waarde, bericht) {
        if (waarde !== false) {
            throw new Error((bericht || 'verwacht false') + ', kreeg ' + JSON.stringify(waarde));
        }
    },
    gooit(fn, bericht) {
        let gegooid = false;
        try { fn(); } catch (e) { gegooid = true; }
        if (!gegooid) throw new Error(bericht || 'verwachtte een fout, maar er kwam er geen');
    }
};

/**
 * Wacht tot voorwaarde() waar is (elke 7 ms, hoogstens maxStappen keer) en geeft de uitkomst. Voor een test die op een timer of een
 * gebeurtenis wacht: een vaste wachttijd is onder belasting (de hele suite) soms te kort.
 */
global.wachtTot = async (voorwaarde, maxStappen = 400) => {
    for (let i = 0; i < maxStappen && !voorwaarde(); i++) {
        await new Promise((r) => setTimeout(r, 7));
    }
    return voorwaarde();
};

const bestanden = fs.readdirSync(TEST_DIR)
    .filter(f => f.endsWith('.test.js'))
    .filter(f => !filter || f.includes(filter));

if (bestanden.length === 0) {
    console.error('Geen tests gevonden' + (filter ? ' voor "' + filter + '"' : ''));
    process.exit(1);
}

console.log('JS-tests');
// Een testbestand sluit de loper niet zelf af: process.exit() midden in de reeks stopte alles erna, met "geslaagd"
// voor wat er tot dan toe liep. Tijdens het laden van de bestanden is het daarom een fout van dat bestand.
const echteExit = process.exit;
for (const bestand of bestanden) {
    process.exit = function () {
        throw new Error(bestand + ' roept process.exit() aan; gebruik suite()/test()/assert van run.js');
    };
    try {
        require(path.join(TEST_DIR, bestand));
    } catch (e) {
        noteerFout(huidigeSuite || bestand, bestand + ' (laden)', e);
    }
}
process.exit = echteExit;

Promise.all(lopend).then(samenvatting);

function samenvatting() {
console.log('\n' + '-'.repeat(60));
if (gefaald.length === 0) {
    console.log('Tests: ' + geslaagd + ', [32mallemaal geslaagd[39m');
    process.exit(0);
}
console.log('Tests: ' + (geslaagd + gefaald.length) + ', geslaagd: ' + geslaagd +
            ', [31mgefaald: ' + gefaald.length + '[39m');
for (const f of gefaald) {
    console.log('\n  ' + f.suite + ' → ' + f.naam);
    console.log('  ' + f.fout.stack.split('\n').slice(0, 3).join('\n  '));
}
process.exit(1);
}
