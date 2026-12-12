/**
 * Huisregels voor wat de CMA en de library op het scherm zetten, als bronscan:
 * - geen ingebouwde alert(): libAlert/libToast (lib-dialog houdt alleen een terugval als hij niet laadt);
 * - geen <b>, <strong>, <i>, <em> (platform-CLAUDE.md): een nadrukklasse (cma-tool__strong …); mailteksten mogen wel;
 * - een vraag is kort ("Deze backup verwijderen?"), geen "Weet je zeker dat …";
 * - een datum als tekst via Date::displayDate() ("12 november 2026"), niet date('d-m-Y') in de tools.
 */
const fs = require('fs');
const path = require('path');

const PLATFORM = path.join(__dirname, '..', '..', '..');
const OVERSLAAN = /(node_modules|\.min\.|[\\/]tests[\\/]|cypress|ckeditor|[\\/]vendor[\\/]|select2|jquery|table_functions\.js|codemirror|jcrop)/i;

function bestanden(map, uit = []) {
    for (const naam of fs.readdirSync(map, { withFileTypes: true })) {
        const vol = path.join(map, naam.name);
        if (OVERSLAAN.test(vol)) continue;
        if (naam.isDirectory()) bestanden(vol, uit);
        else if (/\.(js|php|inc)$/.test(naam.name)) uit.push(vol);
    }
    return uit;
}
const ALLE = bestanden(path.join(PLATFORM, 'cma')).concat(bestanden(path.join(PLATFORM, 'library')));
const rel = (f) => path.relative(PLATFORM, f).replace(/\\/g, '/');
const commentaar = (r) => /^\s*(\/\/|\*|\/\*|#)/.test(r);

function treffers(patroon, uitzondering) {
    const uit = [];
    for (const f of ALLE) {
        const regels = fs.readFileSync(f, 'utf8').split('\n');
        regels.forEach((r, i) => {
            if (commentaar(r) || !patroon.test(r)) return;
            if (uitzondering && uitzondering(rel(f), r)) return;
            uit.push(rel(f) + ':' + (i + 1) + '  ' + r.trim().slice(0, 120));
        });
    }
    return uit;
}

suite('Platformteksten: huisregels in de bron');

test('geen ingebouwde alert()', () => {
    const t = treffers(/(^|[^.\w$])alert\s*\(/, (f, r) =>
        /static alert\(|Logger::alert|function alert|libAlert|modal_alert|window\.alert = function/.test(r));
    assert.gelijk(JSON.stringify(t, null, 1), '[]');
});

test('geen <b>, <strong>, <i> of <em> (behalve in mailteksten)', () => {
    const t = treffers(/<(b|strong|i|em)(\s[^>]*)?>/, (f, r) =>
        /lib_formtext\.inc|LoginCodeService\.php|lib-toaster\.js/.test(f)
        || (/FormDataProvider\.php/.test(f) && /\$notification/.test(r))   // de wijzigingsmail
        || (/blockedit\.js/.test(f) && /<i class=\\"(accordeon__trigger|icon icon--)/.test(r))   // inhoud van een blok op de site
        || /NO <strong>/.test(r)
        || /&lt;(b|strong|i|em)&gt;/.test(r));
    assert.gelijk(JSON.stringify(t, null, 1), '[]');
});

test('geen "Weet je zeker" in een vraag', () => {
    assert.gelijk(JSON.stringify(treffers(/Weet (je|u) (het )?zeker/), null, 1), '[]');
});

test('tools tonen een datum niet als d-m-Y', () => {
    const t = treffers(/date\(\s*['"]d-m-Y/, (f) => !/^cma\/tools\//.test(f) || /documentation\.php/.test(f));
    assert.gelijk(JSON.stringify(t, null, 1), '[]');
});
