/**
 * minify-js.js — minify one JavaScript file: first the CSS inside it, then the JavaScript with terser.
 *
 * Web components carry their CSS in the JavaScript (a <style> block in a template literal for the shadow root).
 * terser leaves the text of a string alone, so without this step every comment, indent and line break of that CSS
 * went over the line: in lib-dialog 28 of the 44 kB. Here the CSS of such a block goes through lightningcss first.
 * The source stays readable, with its comments; only the .min.js gets smaller.
 *
 * Which CSS is minified:
 *   - the content of every <style ...>...</style> in a template literal or string;
 *   - a template literal with the comment /* css *\/ right before it (a stylesheet held in a constant, for
 *     adoptedStyleSheets): const baseCSS = /* css *\/ `...`.
 * A ${...} in that CSS may stand in a declaration value (color: ${kleur}), or on the top level as a whole block of
 * rules (${iconStyles}): then the CSS is minified in pieces around it, so lightningcss cannot merge or reorder rules
 * across it. One in a CSS comment disappears with the comment, but only when its expression has no side effects.
 * Anywhere else (in a selector, between declarations) the block is left as it is, as it is when lightningcss
 * refuses it or a placeholder does not come back unchanged and in the same order.
 * The JavaScript is parsed with acorn (a dependency of terser), so a "<style>" in a comment or regex is never touched.
 *
 * Library: const { minifyJs, minifyCssIn } = require('./minify-js.js');
 *   await minifyJs(code)  -> { code, css: { blocks, minified, skipped: [{reason}], saved } }
 *   minifyCssIn(code)     -> the same JavaScript with only the CSS minified (no terser), plus the statistics
 * Command line, like minify-css.js (used by the cache-clear tool):
 *   node minify-js.js <source.js> <output.min.js>
 *   Exit: 0 ok · 1 minify error · 2 bad args · 3 terser not installed
 * Without lightningcss the CSS step is skipped and only terser runs.
 */
'use strict';

const fs = require('fs');

function optioneel(pkg) {
    try { return require(pkg); } catch (e) { return null; }
}

const acorn = optioneel('acorn');
const lightningcss = optioneel('lightningcss');

const PLAATS = (i) => 'tplx' + i + 'x';               // a placeholder for ${...}: a plain identifier, valid in a value
// A new RegExp each time: a shared /g regex carries lastIndex from one call into the next (matchAll copies it)
const plaatsRe = () => /tplx(\d+)x/g;

/** Parse as a script, and as a module when the file uses import/export. */
function parse(code) {
    const opties = { ecmaVersion: 'latest', allowHashBang: true, allowReturnOutsideFunction: true, locations: false };
    const commentaar = [];
    try {
        const ast = acorn.parse(code, Object.assign({ sourceType: 'script', onComment: commentaar }, opties));
        return { ast, commentaar };
    } catch (e) {
        commentaar.length = 0;
        const ast = acorn.parse(code, Object.assign({ sourceType: 'module', onComment: commentaar }, opties));
        return { ast, commentaar };
    }
}

/** All TemplateLiteral nodes (not tagged) and string Literals, in source order. */
function letterlijk(ast) {
    const uit = [];
    (function loop(node, ouder) {
        if (!node || typeof node.type !== 'string') return;
        if (node.type === 'TemplateLiteral' && !(ouder && ouder.type === 'TaggedTemplateExpression')) uit.push(node);
        if (node.type === 'Literal' && typeof node.value === 'string') uit.push(node);
        for (const k of Object.keys(node)) {
            const v = node[k];
            if (Array.isArray(v)) v.forEach((n) => loop(n, node));
            else if (v && typeof v.type === 'string') loop(v, node);
        }
    })(ast, null);
    return uit.sort((a, b) => a.start - b.start);
}

/** A ${...} that may disappear (it stood in a CSS comment): only an expression without side effects. */
function zuiver(n) {
    if (!n) return false;
    switch (n.type) {
        case 'Identifier': case 'Literal': case 'ThisExpression': return true;
        case 'TemplateLiteral': return n.expressions.every(zuiver);
        case 'MemberExpression': return zuiver(n.object) && (!n.computed || zuiver(n.property));
        case 'ConditionalExpression': return zuiver(n.test) && zuiver(n.consequent) && zuiver(n.alternate);
        case 'BinaryExpression': case 'LogicalExpression': return zuiver(n.left) && zuiver(n.right);
        case 'UnaryExpression': return n.operator !== 'delete' && zuiver(n.argument);
        default: return false;
    }
}

/** Minify CSS without placeholders at the top level; every placeholder in it must stand in a declaration value. */
function minifyStuk(css) {
    let m;
    const re = plaatsRe();
    while ((m = re.exec(css)) !== null) {
        const voor = css.slice(0, m.index).replace(/\/\*[\s\S]*?\*\//g, '');
        const teken = voor.match(/[{};:](?=[^{};:]*$)/);
        if (!teken || teken[0] !== ':') return { overslaan: 'een ${...} buiten een waarde (in een selector of tussen declaraties)' };
    }
    if (!/\S/.test(css)) return { code: '' };
    let code;
    try {
        code = lightningcss.transform({ filename: 'inline.css', code: Buffer.from(css), minify: true }).code.toString();
    } catch (e) {
        return { overslaan: 'lightningcss: ' + String(e.message || e).split('\n')[0] };
    }
    // lightningcss writes an escape such as "\e93b" (an icon in the private use area) as the character itself. In a
    // .min.js that depends on the charset the script is served with, so every non-ASCII character goes back to a CSS
    // escape; the space after it ends the escape and is no part of the value. Valid in strings and identifiers alike.
    code = code.replace(/[^\x00-\x7e]/gu, (ch) => '\\' + ch.codePointAt(0).toString(16) + ' ');
    if ((css.match(plaatsRe()) || []).join(',') !== (code.match(plaatsRe()) || []).join(',')) {
        return { overslaan: 'een ${...} kwam niet ongewijzigd terug' };
    }
    return { code };
}

/**
 * Minify one piece of CSS in which every ${...} stands as tplx<i>x (expressions[i] is its node).
 *   - a placeholder in a CSS comment goes away with the comment, when its expression has no side effects;
 *   - a placeholder at the top level, after the start or a '}' (a whole block of rules: ${iconStyles}), splits the
 *     CSS: the pieces in between are minified each on their own, so nothing is merged across it;
 *   - any other placeholder must stand in a declaration value.
 * Returns { code } or { overslaan: reason }.
 */
function minifyCss(css, expressions) {
    // 1. Comments with a placeholder in them
    let weg = false;
    css = css.replace(/\/\*[\s\S]*?\*\//g, (c) => {
        const hier = [...c.matchAll(plaatsRe())].map((x) => Number(x[1]));
        if (hier.length === 0) return c;
        if (!hier.every((i) => zuiver(expressions[i]))) { weg = null; return c; }
        weg = weg === null ? null : true;
        return '';
    });
    if (weg === null) return { overslaan: 'een ${...} met een mogelijke bijwerking in CSS-commentaar' };

    // 2. Split at placeholders on the top level (depth 0, after the start or a '}')
    const stukken = [];                       // [{ css }, { plaats: 'tplx0x', voor: ws, na: ws }, ...]
    let diepte = 0, begin = 0, i = 0, str = null;
    while (i < css.length) {
        const c = css[i];
        if (str) { if (c === '\\') { i += 2; continue; } if (c === str) str = null; i++; continue; }
        if (c === '"' || c === "'") { str = c; i++; continue; }
        if (c === '/' && css[i + 1] === '*') { const e = css.indexOf('*/', i + 2); i = e < 0 ? css.length : e + 2; continue; }
        if (c === '{') diepte++;
        else if (c === '}') diepte = Math.max(0, diepte - 1);
        else if (diepte === 0 && css.startsWith('tplx', i)) {
            const m = /^tplx\d+x/.exec(css.slice(i));
            const ervoor = css.slice(begin, i).replace(/\/\*[\s\S]*?\*\//g, '').trimEnd();
            if (m && (ervoor === '' || ervoor.endsWith('}'))) {
                const tekst = css.slice(begin, i);
                const witVoor = /\s$/.test(tekst) ? '\n' : '';
                stukken.push({ css: tekst });
                let j = i + m[0].length;
                const witNa = /^\s/.test(css.slice(j)) ? '\n' : '';
                stukken.push({ plaats: m[0], voor: witVoor, na: witNa });
                begin = j; i = j; continue;
            }
        }
        i++;
    }
    stukken.push({ css: css.slice(begin) });

    let uit = '';
    for (const s of stukken) {
        if (s.plaats) { uit += s.voor + s.plaats + s.na; continue; }
        const r = minifyStuk(s.css);
        if (r.overslaan) return r;
        uit += r.code;
    }
    return { code: uit.trim() };
}

/** Write text back as the inside of a template literal (raw). */
function rauwTemplate(tekst) {
    return tekst.replace(/\\/g, '\\\\').replace(/`/g, '\\`').replace(/\$\{/g, '\\${');
}

/** Write text back as a string literal with the given quote. */
function rauwString(tekst, quote) {
    return tekst.replace(/\\/g, '\\\\').replace(/\r/g, '\\r').replace(/\n/g, '\\n')
        .replace(new RegExp(quote, 'g'), '\\' + quote);
}

/**
 * Minify the CSS in one literal. `tekst` is the cooked text of the literal with tplx<i>x for every ${...}.
 * Returns the new text (with placeholders) or null if nothing changed. A placeholder that stood in a CSS comment is
 * gone from the result; the caller writes back only the expressions that are still there.
 */
function verwerkTekst(tekst, expressions, heelCss, stat) {
    const doe = (css) => {
        stat.blocks++;
        const r = minifyCss(css, expressions);
        if (r.overslaan) { stat.skipped.push({ reason: r.overslaan }); return null; }
        stat.minified++;
        stat.saved += css.length - r.code.length;
        return r.code;
    };
    if (heelCss) return doe(tekst);
    let veranderd = false;
    const uit = tekst.replace(/(<style\b[^>]*>)([\s\S]*?)(<\/style>)/gi, (alles, open, css, dicht) => {
        // Only ${...} and white space (<style>${sharedCSS}</style>): no CSS of its own, only the white space between
        // the blocks of rules gets shorter
        if (!/\S/.test(css.replace(/tplx\d+x/g, ''))) {
            const kort = css.trim().replace(/\s+/g, '\n');
            if (kort === css) return alles;
            veranderd = true;
            return open + kort + dicht;
        }
        const r = doe(css);
        if (r === null) return alles;
        veranderd = true;
        return open + r + dicht;
    });
    return veranderd ? uit : null;
}

/**
 * Parse the rewritten literal again and compare what it evaluates to (with tplx<i>x for each expression, matched by
 * its source text) with the intended text.
 */
function zelfde(bron, bedoeld, expressions, code) {
    let n;
    try { n = acorn.parseExpressionAt(bron, 0, { ecmaVersion: 'latest' }); } catch (e) { return false; }
    if (n.end !== bron.length) return false;
    if (n.type === 'Literal') return n.value === bedoeld;
    if (n.type !== 'TemplateLiteral') return false;
    // The expressions of the rewritten literal stand for the placeholders that remain in the intended text, in order
    const volgorde = [...bedoeld.matchAll(plaatsRe())].map((m) => Number(m[1]));
    if (volgorde.length !== n.expressions.length) return false;
    for (let i = 0; i < volgorde.length; i++) {
        const e = expressions[volgorde[i]];
        if (!e || bron.slice(n.expressions[i].start, n.expressions[i].end) !== code.slice(e.start, e.end)) return false;
    }
    const tekst = n.quasis.map((q, i) => q.value.cooked + (i < volgorde.length ? PLAATS(volgorde[i]) : '')).join('');
    return tekst === bedoeld;
}

/** The JavaScript with only its CSS minified. */
function minifyCssIn(code) {
    const stat = { blocks: 0, minified: 0, skipped: [], saved: 0 };
    if (!acorn || !lightningcss || !/<style\b|\/\*\s*css\s*\*\//i.test(code)) return { code, css: stat };
    const { ast, commentaar } = parse(code);
    const vervangingen = [];
    for (const node of letterlijk(ast)) {
        const markering = commentaar.some((c) => c.type === 'Block' && /^\s*css\s*$/i.test(c.value) && c.end <= node.start
            && /^\s*$/.test(code.slice(c.end, node.start)));
        if (node.type === 'TemplateLiteral') {
            if (node.quasis.some((q) => q.value.cooked === null)) continue;     // an invalid escape: leave it
            const tekst = node.quasis.map((q, i) => q.value.cooked + (i < node.expressions.length ? PLAATS(i) : '')).join('');
            if (!markering && !/<style\b/i.test(tekst)) continue;
            const nieuw = verwerkTekst(tekst, node.expressions, markering, stat);
            if (nieuw === null) continue;
            // Back to source: the text between placeholders raw, the expressions as they were written
            const stukken = nieuw.split(/tplx(\d+)x/);
            let bron = '`';
            for (let i = 0; i < stukken.length; i++) {
                if (i % 2 === 0) bron += rauwTemplate(stukken[i]);
                else { const e = node.expressions[Number(stukken[i])]; bron += '${' + code.slice(e.start, e.end) + '}'; }
            }
            bron += '`';
            // Self-check: the rewritten literal must evaluate to exactly the intended text
            if (!zelfde(bron, nieuw, node.expressions, code)) { stat.minified--; stat.skipped.push({ reason: 'zelfcontrole: de herschreven tekst wijkt af' }); continue; }
            vervangingen.push({ start: node.start, end: node.end, bron });
        } else {
            if (!/<style\b/i.test(node.value) || /tplx\d+x/.test(node.value)) continue;
            const nieuw = verwerkTekst(node.value, [], false, stat);
            if (nieuw === null) continue;
            const quote = code[node.start] === '"' ? '"' : "'";
            const bron = quote + rauwString(nieuw, quote) + quote;
            if (!zelfde(bron, nieuw, [], code)) { stat.minified--; stat.skipped.push({ reason: 'zelfcontrole: de herschreven tekst wijkt af' }); continue; }
            vervangingen.push({ start: node.start, end: node.end, bron });
        }
    }
    let uit = code;
    for (const v of vervangingen.sort((a, b) => b.start - a.start)) uit = uit.slice(0, v.start) + v.bron + uit.slice(v.end);
    return { code: uit, css: stat };
}

/** CSS first, then terser (compress + mangle, as before). */
async function minifyJs(code) {
    const terser = require('terser');
    let metCss = { code, css: { blocks: 0, minified: 0, skipped: [], saved: 0 } };
    try {
        metCss = minifyCssIn(code);
    } catch (e) {
        // A file acorn cannot parse: terser decides whether it is valid JavaScript; the CSS stays as it is
        metCss.css.skipped.push({ reason: 'acorn: ' + e.message });
    }
    const out = await terser.minify(metCss.code, { compress: true, mangle: true });
    return { code: out.code, css: metCss.css };
}

module.exports = { minifyJs, minifyCssIn };

if (require.main === module) {
    const src = process.argv[2];
    const doel = process.argv[3];
    if (!src || !doel) {
        console.error('usage: node minify-js.js <source.js> <output.min.js>');
        process.exit(2);
    }
    if (!optioneel('terser')) {
        console.error('terser not installed (cd cma && npm install)');
        process.exit(3);
    }
    minifyJs(fs.readFileSync(src, 'utf8')).then((r) => {
        fs.writeFileSync(doel, r.code);
    }).catch((e) => {
        console.error('minify failed for ' + src + ': ' + (e && e.message ? e.message : e));
        process.exit(1);
    });
}
