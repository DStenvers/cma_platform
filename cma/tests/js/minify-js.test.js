/**
 * cma/tools/minify-js.js minificeert de CSS die een webcomponent in zijn JavaScript meedraagt (<style>-blokken en
 * literals met /* css *\/ ervoor) met lightningcss, voordat terser de JavaScript doet. terser laat de tekst van een
 * string met rust, dus zonder deze stap ging elk commentaar en elke inspringing van die CSS over de lijn.
 *
 * Getest: wat wel en niet geminificeerd wordt (${...} in een waarde, als heel blok, in een selector of in commentaar),
 * dat de uitkomst dezelfde tekst oplevert als de bron, en dat de .min.js-bestanden in de repo zo gebouwd zijn (geen
 * CSS-commentaar meer in hun <style>-blokken). Build (build-minify.js) en Cache leegmaken gebruiken dezelfde wrapper.
 */
const fs = require('fs');
const path = require('path');

const CMA = path.join(__dirname, '..', '..');
const ROOT = path.join(CMA, '..');
const { minifyCssIn, minifyJs } = require(path.join(CMA, 'tools', 'minify-js.js'));

/** Evalueer een stuk JavaScript dat één waarde teruggeeft. */
function waarde(code, ctx) {
    return new Function(...Object.keys(ctx || {}), 'return (' + code + ');')(...Object.values(ctx || {}));
}

/** De expressie na "x = " in een eenregelig stuk code. */
function rechts(code) {
    return code.slice(code.indexOf('=') + 1).trim().replace(/;$/, '');
}

suite('minify-js: CSS in webcomponenten geminificeerd vóór terser');

test('een <style>-blok in een template literal: commentaar en witruimte weg, HTML eromheen blijft', () => {
    const bron = 'x = `\n  <style>\n    /* uitleg */\n    :host { display: block; }\n    .a  >  .b { color : red ; }\n  </style>\n  <div class="a"></div>`;';
    const r = minifyCssIn(bron);
    const uit = waarde(rechts(r.code));
    assert.gelijk(r.css.minified, 1);
    assert.waar(uit.includes('<style>:host{display:block}.a>.b{color:red}</style>'), uit);
    assert.waar(uit.includes('<div class="a"></div>'), 'de HTML na het blok blijft');
    assert.onwaar(uit.includes('uitleg'), 'commentaar weg');
});

test('${...} in een declaratiewaarde blijft staan en geeft dezelfde uitkomst', () => {
    const bron = 'x = `<style>\n  .a { color: ${kleur}; width: ${b ? 10 : 20}px; }\n</style>`;';
    const r = minifyCssIn(bron);
    assert.gelijk(r.css.minified, 1);
    assert.waar(r.code.includes('${kleur}') && r.code.includes('${b ? 10 : 20}'), r.code);
    assert.gelijk(waarde(rechts(r.code), { kleur: 'red', b: true }), '<style>.a{color:red;width:10px}</style>');
});

test('${...} als heel blok regels (${iconStyles}): de stukken eromheen apart geminificeerd, niets samengevoegd', () => {
    const bron = 'x = `<style>\n  ${iconStyles}\n\n  :host { display: block; }\n  .a { color: red; }\n</style>`;';
    const r = minifyCssIn(bron);
    assert.gelijk(r.css.minified, 1);
    const uit = waarde(rechts(r.code), { iconStyles: '.lnr{font-family:x}' });
    assert.waar(/^<style>\s*\.lnr\{font-family:x\}\s*:host\{display:block\}\.a\{color:red\}<\/style>$/.test(uit), uit);
});

test('${...} in een selector: het blok blijft zoals het is', () => {
    const bron = 'x = `<style>\n  .${naam} { color: red; } /* blijft */\n</style>`;';
    const r = minifyCssIn(bron);
    assert.gelijk(r.css.minified, 0);
    assert.gelijk(r.css.skipped.length, 1);
    assert.gelijk(r.code, bron);
});

test('${...} in CSS-commentaar: weg als de expressie geen bijwerking heeft, anders blijft het blok staan', () => {
    const zuiver = minifyCssIn('x = `<style>.a { content: "x"; /* ${vert ? \'links\' : \'boven\'} */ }</style>`;');
    assert.gelijk(zuiver.css.minified, 1);
    assert.onwaar(zuiver.code.includes('vert'), zuiver.code);
    const aanroep = minifyCssIn('x = `<style>.a { color: red; /* ${tel()} */ }</style>`;');
    assert.gelijk(aanroep.css.minified, 0);
    assert.waar(aanroep.code.includes('${tel()}'));
});

test('/* css */ voor een literal: die hele literal is CSS (een stylesheet in een constante)', () => {
    const bron = 'const x = /* css */ `\n  /* reset */\n  *, *::before { box-sizing: border-box; }\n`;\nconst y = `\n  .geen-css { color: red; }\n`;';
    const r = minifyCssIn(bron);
    assert.gelijk(r.css.minified, 1);
    assert.waar(r.code.includes('`*,:before{box-sizing:border-box}`'), r.code);
    assert.waar(r.code.includes('.geen-css { color: red; }'), 'een literal zonder markering blijft');
});

test('een gewone string met een <style>-blok, en tekens die in de literal een escape nodig hebben', () => {
    const r = minifyCssIn("x = '<style>\\n  .a::before { content: \"\\\\e93b\"; }\\n  .b { content: \\'`\\'; }\\n</style>';");
    assert.gelijk(r.css.minified, 1);
    const uit = waarde(rechts(r.code));
    // lightningcss maakt van "\e93b" het teken zelf; de minifier zet het terug als escape (ASCII, los van de tekenset)
    assert.waar(uit.startsWith('<style>.a:before{content:"\\e93b "}'), uit);
    assert.onwaar(/[^\x00-\x7e]/.test(r.code), 'alleen ASCII');
    assert.waar(uit.includes('`'), 'de backtick blijft');
    const t = minifyCssIn('x = `<style>.a::before { content: "\\\\e93b"; } .b { content: "\\`"; }</style>`;');
    assert.gelijk(waarde(rechts(t.code)), '<style>.a:before{content:"\\e93b "}.b{content:"`"}</style>');
});

test('alleen ${...} in een <style>: alleen de witruimte ertussen wordt korter', () => {
    const r = minifyCssIn('x = `<style>\n    ${a}\n    ${b}\n  </style>`;');
    assert.gelijk(r.code, 'x = `<style>${a}\n${b}</style>`;');
});

test('<style> in een JS-commentaar of een tagged template blijft onaangeroerd', () => {
    const bron = '// voorbeeld: <style> .a { color: red; } </style>\nx = css`<style> .a { color: red; } </style>`;';
    const r = minifyCssIn(bron);
    assert.gelijk(r.code, bron);
});

test('minifyJs: eerst de CSS, dan terser', async () => {
    const r = await minifyJs('function f(kleur) {\n  return `<style>\n  /* uitleg */\n  .a { color: ${kleur}; }\n</style>`;\n}\nwindow.f = f;');
    assert.onwaar(r.code.includes('uitleg'));
    assert.waar(r.code.includes('<style>.a{color:${'), r.code);
});

suite('minify-js: de gebouwde .min.js-bestanden');

const MAPPEN = [path.join(ROOT, 'library', 'webcomponents'), path.join(CMA, 'webcomponents'),
    path.join(ROOT, 'library', 'assets', 'js'), path.join(CMA, 'assets', 'js')];

// Bewust niet geminificeerd: een <style>-stuk dat in delen wordt opgebouwd (geen volledige CSS).
const NIET_VOLLEDIG = ['table_functions.js'];

test('elk <style>-blok en elke /* css */-literal in de bronnen is minificeerbaar', () => {
    const fouten = [];
    for (const map of MAPPEN) {
        for (const f of fs.readdirSync(map).filter((n) => n.endsWith('.js') && !n.endsWith('.min.js'))) {
            if (NIET_VOLLEDIG.includes(f)) continue;
            const r = minifyCssIn(fs.readFileSync(path.join(map, f), 'utf8'));
            r.css.skipped.forEach((s) => fouten.push(f + ': ' + s.reason));
        }
    }
    assert.diepgelijk(fouten, []);
});

test('geen CSS-commentaar en geen inspringing meer in de <style>-blokken van de .min.js', () => {
    const fouten = [];
    for (const map of MAPPEN) {
        for (const f of fs.readdirSync(map).filter((n) => n.endsWith('.min.js'))) {
            if (NIET_VOLLEDIG.includes(f.replace('.min.js', '.js'))) continue;
            const code = fs.readFileSync(path.join(map, f), 'utf8');
            for (const m of code.matchAll(/<style\b[^>]*>([\s\S]*?)<\/style>/gi)) {
                if (/\/\*/.test(m[1]) || /\\n\s{4}|\n\s{4}/.test(m[1])) fouten.push(f + ': ' + m[1].slice(0, 60).replace(/\s+/g, ' '));
            }
        }
    }
    assert.diepgelijk(fouten, []);
});

test('build-minify.js en Cache leegmaken gebruiken minify-js.js', () => {
    const build = fs.readFileSync(path.join(CMA, 'tools', 'build-minify.js'), 'utf8');
    assert.waar(/require\('\.\/minify-js\.js'\)/.test(build) && /await minifyJs\(code\)/.test(build), 'build-minify.js');
    assert.onwaar(/terser\.minify\(/.test(build), 'build-minify.js roept terser niet meer rechtstreeks aan');
    const cc = fs.readFileSync(path.join(CMA, 'tools', 'tools_clearcache.php'), 'utf8');
    assert.waar(/\/tools\/minify-js\.js'/.test(cc) && /\$_jsViaWrapper/.test(cc), 'tools_clearcache.php');
});
