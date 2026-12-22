/**
 * lib-password-strength: hoe sterk een nieuw wachtwoord is, onder het veld, met een minimum om door te gaan.
 *
 *   <input type="password" id="nieuw" name="nieuw" autocomplete="new-password">
 *   <lib-password-strength for="nieuw" min="medium"></lib-password-strength>
 *
 * Attributen:
 *   for  het id van het wachtwoordveld (in hetzelfde document); zonder for het wachtwoordveld vlak ervoor (een gegenereerd formulier)
 *   min  weak | medium | strong | very-strong (standaard medium): lager kan het formulier niet versturen
 *
 * Onder het veld een balk van vier stukken en de sterkte (Zwak, Matig, Sterk, Zeer sterk); onder het minimum ook wat helpt.
 * Tegenhouden: het veld krijgt data-validation-type="password" en data-password-min, dus form_valid() (formval_nl.js) meldt een
 * te zwak wachtwoord in het gewone foutvlak. Zonder formval op de pagina houdt de browser het formulier tegen (setCustomValidity);
 * met formval niet, want dan komt de browser vóór form_valid() en zijn foutvlak. Een scherm met een eigen controle leest
 * element.melding: leeg als het wachtwoord leeg is of het minimum haalt.
 *
 * De regels staan in LibPasswordStrength.niveau() en, gelijk, in App\Library\WachtwoordSterkte (PHP), want de server controleert
 * altijd zelf. cma/tests/fixtures/wachtwoordsterkte.json houdt ze gelijk: beide tests rekenen dezelfde voorbeelden na.
 */
(function () {
    'use strict';

    if (window.customElements && customElements.get('lib-password-strength')) {
        return;
    }

    const NIVEAUS = ['weak', 'medium', 'strong', 'very-strong'];
    const LABELS = { 'weak': 'Zwak', 'medium': 'Matig', 'strong': 'Sterk', 'very-strong': 'Zeer sterk' };
    // Woorden die iedereen als eerste probeert; met cijfers of tekens ervoor of erachter blijft het zwak (Wachtwoord1!).
    const BEKEND = ['password', 'wachtwoord', 'welkom', 'welcome', 'qwerty', 'qwertyuiop', 'azerty', 'asdfgh', 'asdfghjkl', 'zxcvbn',
        'geheim', 'secret', 'letmein', 'admin', 'administrator', 'beheerder', 'iloveyou', 'monkey', 'dragon', 'sunshine', 'football',
        'voetbal', 'hallo', 'hello', 'test', 'changeme', 'default', 'gebruiker', 'user', 'login', 'inloggen', 'master', 'abc'];

    function tekens(wachtwoord) {
        return Array.from(String(wachtwoord == null ? '' : wachtwoord));
    }

    /** Alle tekens gelijk, of een reeks die steeds één opschuift (12345678, abcdefgh, 87654321). */
    function eenvoudigPatroon(wachtwoord) {
        const t = tekens(wachtwoord.toLowerCase());
        if (t.length < 2) return true;
        if (t.every((c) => c === t[0])) return true;
        const stap = t[1].codePointAt(0) - t[0].codePointAt(0);
        if (Math.abs(stap) !== 1) return false;
        for (let i = 2; i < t.length; i++) {
            if (t[i].codePointAt(0) - t[i - 1].codePointAt(0) !== stap) return false;
        }
        return true;
    }

    /** De sterkte: weak, medium, strong of very-strong. */
    function niveau(wachtwoord) {
        const w = String(wachtwoord == null ? '' : wachtwoord);
        const n = tekens(w).length;
        const kern = w.toLowerCase().replace(/^[^\p{L}]+|[^\p{L}]+$/gu, '');
        if (n < 8 || eenvoudigPatroon(w) || BEKEND.indexOf(kern) > -1) return 'weak';
        const k = [/\p{Ll}/u, /\p{Lu}/u, /\p{Nd}/u, /[^\p{L}\p{Nd}]/u].filter((re) => re.test(w)).length;
        if ((n >= 16 && k >= 3) || n >= 20 || (n >= 12 && k === 4)) return 'very-strong';
        if ((n >= 10 && k >= 3) || (n >= 14 && k >= 2) || n >= 16) return 'strong';
        if (k >= 2 || n >= 12) return 'medium';
        return 'weak';
    }

    function geldigMinimum(min) {
        return NIVEAUS.indexOf(min) > -1 ? min : 'medium';
    }

    /** Haalt dit wachtwoord het minimum? */
    function haalt(wachtwoord, min) {
        return NIVEAUS.indexOf(niveau(wachtwoord)) >= NIVEAUS.indexOf(geldigMinimum(min));
    }

    /** De melding als het minimum niet gehaald is (zonder de naam van het veld); wat helpt, staat al onder de balk. */
    function melding(min) {
        return 'Te zwak: minimaal ' + LABELS[geldigMinimum(min)].toLowerCase();
    }

    class LibPasswordStrength extends HTMLElement {
        static get observedAttributes() { return ['for', 'min']; }

        static niveau(wachtwoord) { return niveau(wachtwoord); }
        static haalt(wachtwoord, min) { return haalt(wachtwoord, min); }
        static melding(min) { return melding(min); }
        static label(nv) { return LABELS[nv] || ''; }
        static get NIVEAUS() { return NIVEAUS.slice(); }

        constructor() {
            super();
            this._veld = null;
            this._bijInvoer = () => this._toon();
            // Even breed als het veld (ook als dat pas later zichtbaar wordt, in een venster): --lib-password-strength-breedte.
            this._maat = typeof ResizeObserver === 'function' ? new ResizeObserver(() => this._volgBreedte()) : null;
        }

        get min() { return geldigMinimum(this.getAttribute('min') || 'medium'); }

        /** De melding als het wachtwoord te zwak is; leeg als het leeg is of het minimum haalt. */
        get melding() {
            const waarde = this._veld ? this._veld.value : '';
            return waarde !== '' && !haalt(waarde, this.min) ? melding(this.min) : '';
        }

        connectedCallback() {
            if (!this.querySelector('.lib-password-strength__balk')) {
                // Eigen tags, geen div en span: een site die elke div of span in een tabelcel opmaakt (hoogte, regelafstand), raakt de balk niet.
                this.innerHTML = '<sterkte-balk class="lib-password-strength__balk" aria-hidden="true"><sterkte-stuk></sterkte-stuk><sterkte-stuk></sterkte-stuk>'
                    + '<sterkte-stuk></sterkte-stuk><sterkte-stuk></sterkte-stuk></sterkte-balk><sterkte-tekst class="lib-password-strength__tekst" aria-live="polite"></sterkte-tekst>';
            }
            this._koppel();
            // Het veld kan na dit element in de pagina staan.
            if (!this._veld && document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', () => this._koppel(), { once: true });
            }
        }

        disconnectedCallback() {
            this._ontkoppel();
        }

        attributeChangedCallback() {
            if (this.isConnected) this._koppel();
        }

        _koppel() {
            const id = this.getAttribute('for');
            const root = this.getRootNode && this.getRootNode();
            let veld = id ? ((root && root.getElementById ? root.getElementById(id) : null) || document.getElementById(id)) : null;
            if (!id) {
                // Zonder for: het wachtwoordveld vlak ervoor (met daartussen hooguit iets als het oogje om het te tonen).
                for (let el = this.previousElementSibling; el && !veld; el = el.previousElementSibling) {
                    if (el.tagName === 'INPUT') veld = el;
                }
            }
            if (veld !== this._veld) {
                this._ontkoppel();
                this._veld = veld;
                if (veld) {
                    veld.addEventListener('input', this._bijInvoer);
                    if (this._maat) this._maat.observe(veld);
                }
            }
            if (veld) {
                veld.setAttribute('data-validation-type', 'password');
                veld.setAttribute('data-password-min', this.min);
            }
            this._toon();
        }

        _ontkoppel() {
            if (this._veld) {
                this._veld.removeEventListener('input', this._bijInvoer);
                if (this._maat) this._maat.unobserve(this._veld);
            }
            this._veld = null;
        }

        _volgBreedte() {
            const breedte = this._veld ? this._veld.offsetWidth : 0;
            if (breedte > 0) this.style.setProperty('--lib-password-strength-breedte', breedte + 'px');
        }

        _toon() {
            const veld = this._veld;
            const waarde = veld ? veld.value : '';
            const tekst = this.querySelector('.lib-password-strength__tekst');
            if (waarde === '') {
                this.removeAttribute('data-niveau');
                this.removeAttribute('data-voldoet');
                if (tekst) tekst.textContent = '';
                if (veld && veld.setCustomValidity) veld.setCustomValidity('');
                return;
            }
            const nv = niveau(waarde);
            const goed = haalt(waarde, this.min);
            this.setAttribute('data-niveau', nv);
            this.setAttribute('data-voldoet', goed ? 'ja' : 'nee');
            if (tekst) {
                tekst.textContent = 'Sterkte: ' + LABELS[nv].toLowerCase()
                    + (goed ? '' : '. Minimaal ' + LABELS[this.min].toLowerCase() + ': maak het langer, of gebruik ook hoofdletters, cijfers of leestekens.');
            }
            if (veld && veld.setCustomValidity) veld.setCustomValidity(goed || typeof window.form_valid === 'function' ? '' : melding(this.min));
        }
    }

    customElements.define('lib-password-strength', LibPasswordStrength);
    window.LibPasswordStrength = LibPasswordStrength;
})();
