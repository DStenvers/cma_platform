/**
 * Opmaak van de toolpagina's (cma/tools/*.php) staat in cma/assets/css/tools.css, gescoped op body.tool-<naam>:
 * geen <style>-blok, geen style="…" en geen el.style.x = … in de pagina. Zo gaat de opmaak geminified en
 * gecachet mee in de CMA-bundel.
 *
 * Toegestaan (en hieronder met naam uitgezonderd):
 * - opcache_reset.php: een losse pagina zonder de bundel (draait ook als de rest van de CMA niet laadt);
 * - de inhoud van een <textarea> in de storybook: dat is de bewerkbare voorbeeldcode van een playground;
 * - CSS-variabelen die een webcomponent zo verwacht (style="--lib-…");
 * - waarden die pas in de browser bekend zijn op één element dat beweegt of meegroeit: de voortgangsbalk en de
 *   vergelijkingsschuif van de WebP-tool, de meegroeiende chatinvoer van de LLM-tool, de afbeelding als achtergrond;
 * - de storybook-demo van ResponsiveImage::imgTag(), die een style-attribuut als argument laat zien.
 */
const fs = require('fs');
const path = require('path');

const TOOLS = path.join(__dirname, '..', '..', 'tools');
const CSS = path.join(__dirname, '..', '..', 'assets', 'css', 'tools.css');

const PATRONEN = [
    { naam: '<style>-blok', re: /<style\b/i },
    { naam: 'style="…"', re: /\sstyle=\\{0,3}["']/i },
    { naam: 'el.style.x =', re: /\.style\.[a-zA-Z]+\s*=(?!=)/ },
    { naam: 'style.cssText', re: /\.style\.cssText/ },
];

const UITZONDERING = [
    (f) => f === 'opcache_reset.php',
    (f, r) => /\sstyle="--[\w-]+\s*:/.test(r) && !/style="(?!--)[^"]*;\s*(?!--)[a-z-]+\s*:/.test(r),
    (f, r) => f === 'tools_webp_convert.php' && /progressBar\.style\.width|fgDiv\.style\.clipPath|splitter\.style\.left|style="background-image:url\(' \+/.test(r),
    (f, r) => f === 'tools_llm.php' && /ta\.style\.height/.test(r),
    (f, r) => f === 'storybook.php' && /\['style' => '/.test(r),
    (f, r) => f === 'tools_serverinfo.php' && /preg_replace\('\/<style/.test(r),   // haalt de opmaak uit de phpinfo()-uitvoer
];

function treffers() {
    const uit = [];
    for (const f of fs.readdirSync(TOOLS).filter((n) => /\.(php|inc)$/.test(n)).sort()) {
        let tekst = fs.readFileSync(path.join(TOOLS, f), 'utf8');
        if (f === 'storybook.php') {
            // De playground-code in een <textarea> blijft letterlijk; regelnummers houden door alleen de inhoud te legen
            tekst = tekst.replace(/(<textarea\b[^>]*>)([\s\S]*?)(<\/textarea>)/g, (m, a, b, c) => a + b.replace(/[^\n]/g, ' ') + c);
        }
        tekst.split('\n').forEach((r, i) => {
            for (const p of PATRONEN) {
                if (!p.re.test(r)) continue;
                if (UITZONDERING.some((u) => u(f, r))) continue;
                uit.push(f + ':' + (i + 1) + '  ' + p.naam + '  ' + r.trim().slice(0, 110));
            }
        });
    }
    return uit;
}

suite('Toolpagina\'s: opmaak in tools.css, niet in de pagina');

test('geen <style>, style="…" of el.style.x = in cma/tools (behalve de uitzonderingen)', () => {
    assert.gelijk(JSON.stringify(treffers(), null, 1), '[]');
});

test('tools.css zit in de CMA-bundel, na main.css (één lijst)', () => {
    const boot = fs.readFileSync(path.join(__dirname, '..', '..', 'bootstrap.inc'), 'utf8');
    const lijsten = boot.match(/'assets\/css\/main\.css',\s*(\/\/[^\n]*\n\s*)?'assets\/css\/tools\.css'/g) || [];
    assert.gelijk(lijsten.length, 1, 'cma_css_bundle() noemt tools.css direct na main.css');
    assert.gelijk(/define\("CMA_CSS_FILES", implode\(',', cma_css_bundle\(\)\)\);/.test(boot), true, 'CMA_CSS_FILES komt uit cma_css_bundle(), de ene lijst');
});

test('elke regel in tools.css is gescoped (body.tool-…, .tool-docs, #c.documentatie, .webp-voorbeeld; @font-face en @keyframes los)', () => {
    const css = fs.readFileSync(CSS, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
    const fout = [];
    let diepte = 0, kop = '';
    for (const c of css) {
        if (c === '{') {
            const sel = kop.trim();
            if (diepte === 0 && !/^@(font-face|media|supports|keyframes)/.test(sel)) {
                for (const deel of sel.split(/,(?![^(]*\))/)) {
                    const d = deel.trim();
                    if (!/^(body\.tool[s-]|html[.\w-]* body\.tool-|\.tool-docs\b|#c\.documentatie\b|body\.contentbody #c\.documentatie\b|\.webp-voorbeeld|html\.dark-mode \.webp-voorbeeld)/.test(d)) fout.push(d);
                }
            }
            diepte++; kop = '';
        } else if (c === '}') { diepte--; kop = ''; } else if (diepte === 0 || c !== ';') { kop += c; if (c === ';' && diepte === 0) kop = ''; }
        if (diepte > 0 && c === ';') kop = '';
    }
    assert.gelijk(JSON.stringify(fout, null, 1), '[]');
});

suite('Toolpagina\'s: één opbouw met de standaardonderdelen');

const TOOLS_CSS = fs.readFileSync(CSS, 'utf8');
const STYLE_CSS = fs.readFileSync(path.join(__dirname, '..', '..', 'assets', 'css', 'style.css'), 'utf8');
const bron = (f) => fs.readFileSync(path.join(TOOLS, f), 'utf8');

// De pagina's die al naar de standaardopbouw zijn omgezet; in stap 2 komen de andere tools erbij.
const OMGEZET = ['tools_formwiz.php', 'tools_phpunit.php', 'tools_query.php'];

test('tools.css heeft de standaardonderdelen bovenaan, vóór de eerste tool', () => {
    const begin = TOOLS_CSS.indexOf('Standaardonderdelen van een toolpagina');
    const eersteTool = TOOLS_CSS.search(/^body\.tool-[a-z]/m);
    assert.waar(Boolean(begin > 0 && begin < eersteTool), 'de sectie staat vóór de secties per tool');
    for (const klasse of ['cma-tool__formulier', 'cma-tool__velden', 'cma-tool__opties', 'cma-tool__acties',
        'cma-tool__teller']) {
        assert.waar(Boolean(new RegExp('body\\.tools \\.' + klasse.replace(/-/g, '\\-') + '[\\s{>]').test(TOOLS_CSS)), klasse + ' ontbreekt');
    }
    // Velden zijn lib-field (label op de rand), met de breedtes als klasse op de lib-field
    for (const breedte of ['--smal', '--breed', '--vol']) {
        assert.waar(TOOLS_CSS.includes('body.tools .cma-tool__velden > lib-field.cma-tool__veld' + breedte + ' {'), 'breedte ' + breedte);
    }
    assert.onwaar(/body\.tools \.cma-tool__veld > label/.test(TOOLS_CSS), 'geen label-boven-veld meer (lib-field)');
    // Schakelaar met tekst: de standaardklasse uit lib-components.css (ook op de front-end), geen eigen klasse in tools.css
    const LIBCSS = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'css', 'lib-components.css'), 'utf8');
    assert.waar(/label\.lib-switch-label \{[^}]*display: inline-flex/.test(LIBCSS), 'label.lib-switch-label in lib-components.css');
    assert.onwaar(/\.cma-tool__optie[ {]/.test(TOOLS_CSS), 'geen eigen cma-tool__optie meer');
});

test('de bovenmarge van #c valt niet meer weg door een lib-table, alleen bij een tabstrip of tabel als eerste element', () => {
    assert.waar(Boolean(!/body\.contentbody #c\.tools:has\(lib-table\) \{padding:0/.test(STYLE_CSS)), 'de oude regel zette alle padding op 0');
    assert.waar(Boolean(/body\.contentbody #c\.tools:has\(> :is\(lib-table, cma-tabs, div\[id\^="tab"\]\):not\(:not\(\[hidden\], script, template\) ~ \*\), > form:first-child > cma-tabs:first-child\) \{padding-top:0\}/.test(STYLE_CSS)),
        'padding-top 0 alleen als de pagina met een tabel of tabstrip begint');
});

test('de storybook heeft het voorbeeld "Toolpagina" en de documentatie beschrijft de opbouw', () => {
    const sb = bron('storybook.php');
    assert.waar(Boolean(sb.includes('<section class="component-section" id="toolpagina">')), 'sectie #toolpagina');
    assert.waar(Boolean(sb.includes("{ label: 'Toolpagina', href: '#toolpagina'")), 'in de navigatie');
    for (const k of ['cma-tool__formulier', '<lib-field label="Tabel"', '<lib-combo', 'class="lib-switch-label"><lib-switch',
        'cma-tool__acties', '<lib-table', 'lib-label', 'ToolbarHelper::tool(']) {
        assert.waar(Boolean(sb.slice(sb.indexOf('id="toolpagina"')).includes(k)), 'het voorbeeld toont ' + k);
    }
    const doc = bron('documentation.php');
    assert.waar(Boolean(doc.includes('<h2>Opbouw: elke tool hetzelfde</h2>')), 'documentatie: Opbouw');
});

for (const f of OMGEZET) {
    test(f + ': standaardtoolbar, geen eigen badges, spinners of formulierrijen', () => {
        const s = bron(f);
        assert.waar(Boolean(s.includes('ToolbarHelper::tool(')), 'ToolbarHelper::tool() (geen Print, geen datum)');
        assert.onwaar(s.includes('ToolbarHelper::report('), 'geen report(): dat is voor rapporten');
        assert.waar(Boolean(!/ToolbarHelper::start\(true\)/.test(s)), 'geen eigen toolbar met start(true)');
        assert.waar(Boolean(!/class=\\?["'][^"']*\bbadge\b/.test(s) && !/'badge badge-/.test(s)), 'status met lib-label, niet met .badge');
        assert.waar(Boolean(!/class=\\*["']loading\\*["']/.test(s)), 'laden met lib-loader, niet met een eigen .loading');
        assert.waar(Boolean(!/class=\\*["']form-row/.test(s)), 'formulier met cma-tool__velden, niet met een eigen .form-row');
        assert.waar(Boolean(!/<h3>Resultaat:|<h3>Beschikbare/.test(s)), 'sectiekoppen zijn h2');
    });
}

test('formulier wizard: velden in lib-field, ja/nee als lib-switch met de tekst ernaast', () => {
    const w = bron('tools_formwiz.php');
    assert.waar(w.includes('<lib-field label="Database"') && w.includes('<lib-field label="Tabel"'), 'database en tabel in lib-field');
    assert.waar(w.includes('<lib-field label="Naam formulier" id="form-name"') && w.includes('<lib-field label="Titel" id="form-title"'), 'naam en titel');
    assert.gelijk((w.match(/<label class=\"lib-switch-label\"><lib-switch id=\"opt-/g) || []).length, 4, 'vier schakelaars');
    assert.onwaar(/type=\\?"checkbox\\?" id=\\?"opt-/.test(w), 'geen kale vinkjes meer');
    assert.onwaar(/class=\"cma-tool__veld[ "]/.test(w), 'geen veld met het label erboven');
});

test('SQL uitvoeren: het SQL-veld in een lib-field, de keuzelijsten blijven compact in de werkbalk', () => {
    const q = bron('tools_query.php');
    assert.waar(/<lib-field label="SQL" class="query-sql"><TEXTAREA id="query" name="query">/.test(q), 'textarea#query in lib-field (houdt zijn id)');
});

test('lange keuzelijsten op de omgezette pagina\'s zijn een lib-combo', () => {
    assert.waar(Boolean(/<lib-combo id="table"/.test(bron('tools_formwiz.php'))), 'wizard: tabel');
    const q = bron('tools_query.php');
    assert.waar(Boolean(/<lib-combo id="tableNames"/.test(q) && /<lib-combo id="fieldNames"/.test(q)), 'SQL: tabel en veld');
    assert.waar(Boolean(!/<select name="(tableNames|fieldNames)"/.test(q)), 'geen select meer voor tabel en veld');
});

test('de databasekeuze van een tool heeft geen inline breedte', () => {
    const repo = fs.readFileSync(path.join(__dirname, '..', '..', 'classes', 'CmaRepository.php'), 'utf8');
    assert.waar(Boolean(!repo.includes('<SELECT style="width:150px"')), 'geen style op de select');
    assert.waar(Boolean(repo.includes('class="cma-database-keuze"') && /select\.cma-database-keuze \{width:150px\}/.test(STYLE_CSS)), 'klasse + regel in style.css');
});
