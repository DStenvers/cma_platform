/**
 * De rode streep van een leeg verplicht veld verandert niets aan de maat of de plek van de tekst.
 *
 * Een border-left van 3px in plaats van 1px schoof de tekst 2px op ten opzichte van een gewoon veld eronder, maakte
 * velden die hun rand niet meetellen breder (CKEditor 304 tegen 302 px) en zette bij groepen en lib-switch 8px
 * binnenruimte erbij (lib-switch 65 tegen 54 px). Nu:
 * - velden (input, select, textarea, select2, lib-combo, blokeditor): rand blijft 1px (rood), de andere 2px zijn een
 *   inset box-shadow;
 * - groepen, lib-switch en CKEditor: een ::before, buiten de opbouw.
 * In Chrome nagemeten op de storybooktabel Formulierelementen: breedte en tekstbegin gelijk aan een gewoon veld.
 *
 * Run: node tests/js/run.js verplicht-streep
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..', '..');
const lees = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');
const regels = (css, zoek) => {
    // alle regels {selectors, body} waarvan de selector `zoek` bevat (commentaar eruit)
    const schoon = css.replace(/\/\*[\s\S]*?\*\//g, '');
    const uit = [];
    for (const m of schoon.matchAll(/([^{}]+)\{([^{}]*)\}/g)) if (m[1].includes(zoek)) uit.push({ sel: m[1].trim(), body: m[2] });
    return uit;
};

suite('verplichte velden: streep zonder verschuiving');

test('form.css: geen border-left van 3px en geen compenserende padding meer', () => {
    const css = lees('cma/assets/css/form.css');
    for (const r of regels(css, 'data-required')) {
        assert.onwaar(/border-left\s*:\s*3px/.test(r.body), 'border-left 3px in: ' + r.sel.slice(0, 80));
        assert.onwaar(/padding-left/.test(r.body), 'padding-left in: ' + r.sel.slice(0, 80));
    }
});

test('form.css: leeg verplicht veld = rode rand van 1px + 2px inset, alleen bij een leeg, bewerkbaar veld', () => {
    const css = lees('cma/assets/css/form.css');
    const r = regels(css, 'input[data-required="true"]:not(:valid)').find((x) => /inset 2px 0 0 var\(--color-error\)/.test(x.body));
    assert.waar(Boolean(r), 'regel met inset 2px');
    assert.waar(/border-left-color\s*:\s*var\(--color-error\)/.test(r.body), 'randkleur rood');
    for (const s of ['textarea[data-required="true"]:not(:valid)', 'select[data-required="true"]:not(:valid) + .select2-container .select2-selection', 'cma-combo[data-required="true"]:not(.has-value)']) {
        assert.waar(r.sel.includes(s), 'ook: ' + s);
    }
    assert.waar(/:not\(\[readonly\]\):not\(\[disabled\]\)/.test(r.sel), 'niet bij alleen lezen of uitgeschakeld');
    assert.waar(/:not\(\[type="checkbox"\]\):not\(\[type="radio"\]\)/.test(r.sel), 'geen schaduw op vinkjes en rondjes');
});

test('form.css: groepen en CKEditor krijgen een ::before, absoluut, groepen op hun eigen linkerrand', () => {
    const css = lees('cma/assets/css/form.css');
    const voor = regels(css, '::before').filter((x) => x.sel.includes('data-required') && !x.sel.includes('data-loading'));
    const sel = voor.map((x) => x.sel).join(',');
    for (const s of ['.radiocontrolgroup[data-required="true"]', '.checkboxcontrolgroup[data-required="true"]', 'textarea[data-required="true"] + .cke']) {
        assert.waar(sel.includes(s), '::before voor ' + s);
    }
    for (const r of voor) assert.waar(/position\s*:\s*absolute/.test(r.body) && /width\s*:\s*3px/.test(r.body), 'absoluut en 3px: ' + r.sel.slice(0, 60));
    // De streep van een groep op de lijn van de rand van een tekstveld, niet ernaast in de cel (daar viel hij buiten het veld).
    const groep = voor.find((x) => x.sel.includes('.checkboxcontrolgroup[data-required="true"]'));
    assert.waar(/left\s*:\s*0\s*;/.test(groep.body), 'groep: left 0, niet -4px');
});

test('form.css: lib-switch krijgt een rode rand om de baan, geen streep over het schuifje', () => {
    const css = lees('cma/assets/css/form.css');
    const r = regels(css, 'lib-switch[data-required="true"]').find((x) => / \.lib-switch$/.test(x.sel.trim()) && !x.sel.includes('data-loading'));
    assert.waar(Boolean(r) && /box-shadow\s*:\s*0 0 0 1px var\(--color-error\)/.test(r.body), 'rode rand om de baan');
    assert.onwaar(regels(css, '::before').some((x) => x.sel.includes('lib-switch[data-required') && !x.sel.includes('data-loading')), 'geen ::before op lib-switch');
});

test('form.css: tijdens het laden geen streep (schaduw en ::before uit)', () => {
    const css = lees('cma/assets/css/form.css');
    const laden = regels(css, 'body.data-loading');
    assert.waar(laden.some((r) => /box-shadow\s*:\s*none/.test(r.body) && r.sel.includes('input[data-required="true"]')), 'schaduw uit');
    assert.waar(laden.some((r) => /display\s*:\s*none/.test(r.body) && r.sel.includes('.checkboxcontrolgroup[data-required="true"]::before')), '::before uit');
    assert.waar(laden.some((r) => /box-shadow\s*:\s*none/.test(r.body) && r.sel.includes('lib-switch[data-required="true"] .lib-switch')), 'rand van lib-switch uit');
});

test('style.css (blokeditor) en lib-combo: ook rand 1px + inset, geen 3px', () => {
    const style = regels(lees('cma/assets/css/style.css'), 'blockedit_elt table.frm td.field').filter((x) => /required/.test(x.sel));
    assert.waar(style.length > 0, 'blokeditorregels gevonden');
    for (const r of style) assert.onwaar(/border-left\s*:\s*3px/.test(r.body), 'blokeditor: ' + r.sel.slice(0, 60));
    assert.waar(style.some((r) => /inset 2px 0 0/.test(r.body)), 'blokeditor met inset');
    const combo = lees('library/webcomponents/lib-combo.js');
    assert.onwaar(/:host\(\[required\][^{]*\{\s*border-left\s*:\s*3px/.test(combo), 'lib-combo zonder border-left 3px');
    assert.waar(/:host\(\[required\]:not\(\[readonly\]\)\) \.combo-display:not\(\.has-value\) \{[^}]*inset 2px 0 0/.test(combo), 'lib-combo met inset');
});
