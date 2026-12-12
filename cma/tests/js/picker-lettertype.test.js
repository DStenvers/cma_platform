/**
 * De invoer van lib-datepicker en lib-timepicker erft lettertype en -grootte van het element zelf.
 *
 * Een regel van de site komt niet door de shadow-grens heen, overerving wel. lib-datepicker zette
 * zijn invoerveld al op inherit; lib-timepicker had nog hard "Trebuchet MS" en var(--font-size),
 * waardoor tijdvelden naast datum- en gewone velden een ander lettertype hielden (mijnRINO,
 * boekingsscherm lokalenplanning, 12 december 2026). :host houdt bij beide de standaard.
 *
 * Run: node tests/js/run.js picker-lettertype
 */
const fs = require('fs');
const path = require('path');


for (const naam of ['lib-datepicker', 'lib-timepicker']) {
    test(naam + ': invoerveld erft lettertype en -grootte', () => {
        const src = fs.readFileSync(path.join(__dirname, '../../../library/webcomponents/' + naam + '.js'), 'utf8');
        const kort = naam.replace('lib-', '');
        const regel = src.match(new RegExp('\\n\\s*\\.' + kort + '-input \\{([^}]*)\\}'));
        assert.waar(!!regel, 'regel .' + kort + '-input gevonden');
        assert.waar(/font-family:\s*inherit/.test(regel[1]), 'font-family: inherit');
        assert.waar(/font-size:\s*inherit/.test(regel[1]), 'font-size: inherit');
        assert.waar(/:host \{[^}]*font-family:\s*"Trebuchet MS"/.test(src), ':host houdt de standaard');
    });
}
