/**
 * Shared helpers of the text editor dialogs html_edit_image.php and html_edit_table.php (look: assets/css/editor-dialog.css).
 *
 * Placeholders in the page are built into fields on DOMContentLoaded:
 *   <span data-ed-kleur="naam"></span>    a colour: <input type=color id=naam> plus a "Geen" checkbox (id naam_geen), because a
 *                                         native colour input cannot be empty
 *   <span data-ed-marges="prefix"></span> four numbers prefix_t, prefix_r, prefix_b, prefix_l (top, right, bottom, left) in px
 */
var EdDialog = (function () {
    'use strict';

    var ZIJDEN = [['t', 'Boven'], ['r', 'Rechts'], ['b', 'Onder'], ['l', 'Links']];

    function el(id) { return document.getElementById(id); }

    // "12px" -> "12"; anything else as typed
    function px(waarde) {
        return String(waarde == null ? '' : waarde).trim().replace(/px$/i, '');
    }

    // Any CSS colour (rgb(), a name, #abc) -> #rrggbb; '' for none or transparent
    function hex(kleur) {
        kleur = String(kleur || '').trim();
        if (kleur === '' || /^transparent$/i.test(kleur) || /^rgba\([^)]*,\s*0\)$/i.test(kleur)) return '';
        var ctx = document.createElement('canvas').getContext('2d');
        ctx.fillStyle = '#000000';
        ctx.fillStyle = kleur;
        var uit = String(ctx.fillStyle);
        var m = uit.match(/^rgba?\((\d+),\s*(\d+),\s*(\d+)/i);
        if (m) {
            uit = '#' + [m[1], m[2], m[3]].map(function (n) { return ('0' + parseInt(n, 10).toString(16)).slice(-2); }).join('');
        }
        return /^#[0-9a-f]{6}$/i.test(uit) ? uit.toLowerCase() : '';
    }

    function bouwKleur(plek) {
        var naam = plek.getAttribute('data-ed-kleur');
        plek.className = 'ed-kleur';
        plek.innerHTML = '<input type="color" id="' + naam + '" value="#000000" aria-label="Kleur">' +
            '<label><input type="checkbox" id="' + naam + '_geen" checked> Geen</label>';
        el(naam).disabled = true;
        el(naam + '_geen').addEventListener('change', function () { el(naam).disabled = this.checked; });
        // A click on the disabled swatch means: I want a colour
        plek.addEventListener('click', function (e) {
            if (e.target === el(naam) && el(naam).disabled) { el(naam + '_geen').checked = false; el(naam).disabled = false; }
        });
    }

    function bouwMarges(plek) {
        var prefix = plek.getAttribute('data-ed-marges');
        plek.className = 'ed-marges';
        plek.innerHTML = ZIJDEN.map(function (z) {
            return '<label for="' + prefix + '_' + z[0] + '">' + z[1] + '</label>';
        }).join('') + ZIJDEN.map(function (z) {
            return '<input type="number" min="0" max="999" id="' + prefix + '_' + z[0] + '">';
        }).join('');
    }

    document.addEventListener('DOMContentLoaded', function () {
        Array.prototype.forEach.call(document.querySelectorAll('[data-ed-kleur]'), bouwKleur);
        Array.prototype.forEach.call(document.querySelectorAll('[data-ed-marges]'), bouwMarges);
    });

    return {
        px: px,
        hex: hex,
        zetKleur: function (naam, kleur) {
            var h = hex(kleur);
            el(naam).value = h || '#000000';
            el(naam + '_geen').checked = !h;
            el(naam).disabled = !h;
        },
        kleur: function (naam) {
            return el(naam + '_geen').checked ? '' : el(naam).value;
        },
        // stijl: a style object (element.style); eigenschap: 'margin' or 'padding'
        zetMarges: function (prefix, stijl, eigenschap) {
            el(prefix + '_t').value = px(stijl[eigenschap + 'Top']);
            el(prefix + '_r').value = px(stijl[eigenschap + 'Right']);
            el(prefix + '_b').value = px(stijl[eigenschap + 'Bottom']);
            el(prefix + '_l').value = px(stijl[eigenschap + 'Left']);
        },
        marges: function (prefix) {
            return { top: el(prefix + '_t').value, right: el(prefix + '_r').value, bottom: el(prefix + '_b').value, left: el(prefix + '_l').value };
        },
        // Says in the dialog what is wrong and puts the cursor in the field; this page has no lib-dialog
        fout: function (tekst, veld) {
            var melding = el('edFout');
            melding.textContent = tekst;
            melding.hidden = false;
            if (veld) { veld.focus(); if (veld.select) veld.select(); }
        },
        sluit: function () {
            if (window.parent && typeof window.parent.lib_OpenWindowCenteredClose === 'function') {
                window.parent.lib_OpenWindowCenteredClose(true);
            }
        }
    };
})();
