/**
 * lib-code Web Component (No Shadow DOM)
 *
 * Een code van een vast aantal cijfers (zoals de inlogcode uit een mail) in losse vakjes, één per cijfer. Typen gaat vanzelf naar het
 * volgende vakje; Backspace in een leeg vakje gaat terug en wist het vorige; pijltjes, Home en End verplaatsen. Plakken, of de browser die
 * de code uit een mail of sms voorstelt, vult alle vakjes (alleen de cijfers tellen: "123 456" wordt 123456). Een ander teken dan een
 * cijfer komt er niet in.
 *
 * Hoort bij het formulier als één veld (formAssociated, ook met form="…" buiten het formulier), met de cijfers achter elkaar als waarde.
 * De vakjes zelf hebben geen naam. Enter verstuurt het eigen formulier met requestSubmit(), dus met de validatie (form_valid() in
 * formval_nl.js: data-required, data-length), en niet een formulier eromheen.
 *
 * Usage:
 *   <lib-code name="logincode"></lib-code>                                         zes cijfers
 *   <lib-code name="pin" length="4" data-required="Y" data-length="4"></lib-code>
 *   <lib-code name="logincode" form="codeInlogFrm" aria-label="Inlogcode" autofocus></lib-code>
 *
 * Attributes:
 *   - name: veldnaam bij het versturen
 *   - length: aantal cijfers (standaard 6, hooguit 12)
 *   - value: de begincode
 *   - disabled: niet te bewerken (gaat ook niet mee met het formulier)
 *   - autofocus: de cursor in het eerste lege vakje zodra de component er staat
 *   - aria-label / aria-labelledby: de naam van de groep vakjes; elk vakje heet "Cijfer 1 van 6" enz.
 *
 * Property: value (lezen en zetten), focus() (het eerste lege vakje).
 * Events: input bij elke wijziging (van het vakje, bubbelt door de component heen); change één keer op de component zelf, zoals bij een
 * <input>: als de code compleet is of als de cursor de vakjes verlaat met een andere code. De change-events van de losse vakjes gaan niet
 * verder: een onchange op lib-code (of de validatie, die bij change het veld opnieuw controleert) hoort pas de hele code.
 */
if (!customElements.get('lib-code')) {

class LibCode extends HTMLElement {
    static formAssociated = true;

    static get observedAttributes() {
        return ['length', 'disabled', 'value'];
    }

    /**
     * Het formulier van het veld (zoals bij een <input>), ook met form="…"; de validatie zoekt daarmee de naam en het vlak. Zonder
     * ElementInternals (of als die het attribuut form niet kent) hetzelfde: eerst het formulier met dat id, anders het formulier eromheen.
     */
    get form() {
        if (this._internals && this._internals.form) return this._internals.form;
        const id = this.getAttribute('form');
        if (id) {
            const f = this.getRootNode().getElementById ? this.getRootNode().getElementById(id) : document.getElementById(id);
            return f && f.tagName === 'FORM' ? f : null;
        }
        return this.closest('form');
    }

    constructor() {
        super();
        this._internals = this.attachInternals ? this.attachInternals() : null;
        this._vakjes = [];
        // Een klik op het label (<label for>) komt bij de component zelf: dan het eerste lege vakje.
        this.addEventListener('click', (e) => { if (e.target === this) this.focus(); });
    }

    connectedCallback() {
        if (!this._vakjes.length) this._bouw();
        if (this.hasAttribute('autofocus')) requestAnimationFrame(() => this.focus());
    }

    attributeChangedCallback(naam, oud, nieuw) {
        if (!this._vakjes.length || oud === nieuw) return;
        if (naam === 'length') {
            const waarde = this.value;
            this._bouw();
            this.value = waarde;
        } else if (naam === 'disabled') {
            this._vakjes.forEach((v) => { v.disabled = nieuw !== null; });
            this._bijwerken();
        } else if (naam === 'value') {
            this.value = nieuw || '';
        }
    }

    get length() {
        const n = parseInt(this.getAttribute('length'), 10);
        return n > 0 && n <= 12 ? n : 6;
    }

    /** Het soort veld, zoals .type bij een <input>: form_valid() (formval_nl.js) controleert alleen een veld met een type (verplicht, data-length). */
    get type() { return 'lib-code'; }

    get name() { return this.getAttribute('name') || ''; }

    get disabled() { return this.hasAttribute('disabled'); }
    set disabled(v) { this.toggleAttribute('disabled', !!v); }

    get value() { return this._vakjes.map((v) => v.value).join(''); }
    set value(v) {
        this._vakjes.forEach((vak) => { vak.value = ''; });
        this._vul(String(v == null ? '' : v).replace(/\D/g, ''), 0);
        this._bijwerken();
        this._gemeld = this.value;   // zetten vanuit een script geeft geen change, zoals bij een <input>
    }

    /** De cursor in het eerste lege vakje, of in het laatste als alles gevuld is. */
    focus(opties) {
        const vak = this._vakjes.find((v) => v.value === '') || this._vakjes[this._vakjes.length - 1];
        if (vak) vak.focus(opties);
    }

    formResetCallback() { this.value = this.getAttribute('value') || ''; }

    formDisabledCallback(uit) { this._vakjes.forEach((v) => { v.disabled = uit || this.disabled; }); }

    _bouw() {
        const groep = document.createElement('div');
        groep.className = 'lib-code';
        groep.setAttribute('role', 'group');
        ['aria-label', 'aria-labelledby'].forEach((a) => { if (this.hasAttribute(a)) groep.setAttribute(a, this.getAttribute(a)); });
        for (let i = 0; i < this.length; i++) {
            const vak = document.createElement('input');
            vak.type = 'text';
            vak.className = 'lib-code__cijfer';
            vak.inputMode = 'numeric';
            // Het eerste vakje krijgt de code die de browser voorstelt; daarom mag er de hele code in (de invoer verdeelt hem).
            vak.autocomplete = i === 0 ? 'one-time-code' : 'off';
            vak.maxLength = this.length;
            vak.disabled = this.disabled;
            vak.setAttribute('aria-label', 'Cijfer ' + (i + 1) + ' van ' + this.length);
            groep.appendChild(vak);
        }
        this.replaceChildren(groep);
        this._vakjes = Array.from(groep.querySelectorAll('input'));
        groep.addEventListener('keydown', (e) => this._toets(e));
        groep.addEventListener('input', (e) => this._invoer(e));
        groep.addEventListener('paste', (e) => this._plakken(e));
        groep.addEventListener('focusin', (e) => { if (e.target.select) e.target.select(); });
        groep.addEventListener('change', (e) => { if (e.target !== this) e.stopPropagation(); });
        groep.addEventListener('focusout', (e) => { if (!e.relatedTarget || !this.contains(e.relatedTarget)) this._wijziging(); });
        this.value = this.getAttribute('value') || '';
    }

    /** Zet de cijfers vanaf vakje start; geeft het vakje daarna (of het laatste). */
    _vul(cijfers, start) {
        let j = start;
        for (const c of cijfers) {
            if (j >= this._vakjes.length) break;
            this._vakjes[j++].value = c;
        }
        return Math.min(j, this._vakjes.length - 1);
    }

    _naar(i) {
        const vak = this._vakjes[Math.max(0, Math.min(i, this._vakjes.length - 1))];
        if (vak) vak.focus();
    }

    _bijwerken() {
        if (this._internals && typeof this._internals.setFormValue === 'function') {
            this._internals.setFormValue(this.disabled ? null : this.value);
        }
    }

    _toets(e) {
        const i = this._vakjes.indexOf(e.target);
        if (i < 0) return;
        if (e.key === 'Enter') {
            // Alleen het eigen formulier, met de validatie; niet de handler of het standaardgedrag van een formulier eromheen.
            e.preventDefault();
            e.stopPropagation();
            const form = this.form;
            if (form) {
                if (typeof form.requestSubmit === 'function') form.requestSubmit(); else form.submit();
            }
        } else if (e.key === 'Backspace' && e.target.value === '' && i > 0) {
            e.preventDefault();
            this._vakjes[i - 1].value = '';
            this._naar(i - 1);
            this._bijwerken();
            this._meld(this._vakjes[i - 1]);
        } else if (e.key === 'ArrowLeft' || e.key === 'ArrowRight' || e.key === 'Home' || e.key === 'End') {
            e.preventDefault();
            this._naar({ ArrowLeft: i - 1, ArrowRight: i + 1, Home: 0, End: this._vakjes.length - 1 }[e.key]);
        } else if (e.key && e.key.length === 1 && !/\d/.test(e.key) && !e.ctrlKey && !e.metaKey && !e.altKey) {
            e.preventDefault();   // geen letters of leestekens
        }
    }

    _invoer(e) {
        const i = this._vakjes.indexOf(e.target);
        if (i < 0 || this._zelf) return;
        // Getypt: alleen het nieuwe cijfer, ook als er al een stond. Voorgesteld door de browser (of ingevuld zonder toetsen): verdelen.
        const getypt = e.inputType === 'insertText' && e.data != null;
        const cijfers = (getypt ? e.data : e.target.value).replace(/\D/g, '');
        if (cijfers.length <= 1) {
            e.target.value = cijfers;
            if (cijfers) this._naar(i + 1);
        } else {
            this._naar(this._vul(cijfers, cijfers.length >= this._vakjes.length ? 0 : i));
        }
        this._bijwerken();
        this._compleet();
    }

    _plakken(e) {
        const i = this._vakjes.indexOf(e.target);
        if (i < 0) return;
        e.preventDefault();
        const tekst = (e.clipboardData || window.clipboardData || { getData: () => '' }).getData('text') || '';
        const cijfers = tekst.replace(/\D/g, '');
        if (!cijfers) return;
        // Een hele code vult vanaf het begin, een stukje vanaf het vakje waarin geplakt wordt.
        this._naar(this._vul(cijfers, cijfers.length >= this._vakjes.length ? 0 : i));
        this._bijwerken();
        this._meld(e.target);
        this._compleet();
    }

    /** Is de code compleet, dan change (één keer per nieuwe code). */
    _compleet() {
        if (this.value.length === this._vakjes.length) this._wijziging();
    }

    /** change op de component als de code anders is dan bij de vorige change (of bij het laatste zetten van value). */
    _wijziging() {
        if (this.value === this._gemeld) return;
        this._gemeld = this.value;
        this.dispatchEvent(new Event('change', { bubbles: true }));
    }

    /** Een input-event voor wie luistert, als de component zelf de vakjes veranderde (zonder dat _invoer() het opnieuw verwerkt). */
    _meld(vak) {
        this._zelf = true;
        try { vak.dispatchEvent(new Event('input', { bubbles: true })); } finally { this._zelf = false; }
    }
}

customElements.define('lib-code', LibCode);
window.LibCode = LibCode;

}
