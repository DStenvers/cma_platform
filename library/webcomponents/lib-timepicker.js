/**
 * lib-timepicker Web Component
 *
 * A reusable time picker web component with styled input and icon.
 * Generic component that can be used outside of CMA.
 *
 * Usage:
 *   <lib-timepicker name="mytime" value="09:30"></lib-timepicker>
 *
 * Attributes:
 *   - name: Form field name
 *   - value: Time value (HH:mm format)
 *   - min: Minimum time (HH:mm)
 *   - max: Maximum time (HH:mm)
 *   - step: Step in minutes (default: 1)
 *   - required: Field is required
 *   - disabled: Field is disabled
 *   - readonly: Field is readonly
 *
 * Events:
 *   - change: Fired when time changes
 */
// Guard against double registration
if (!customElements.get('lib-timepicker')) {

// De eigen CSS van de timepicker: één gedeeld CSSStyleSheet voor alle exemplaren op de pagina (adoptedStyleSheets), in
// plaats van een <style> per exemplaar; zonder constructable stylesheets toch een <style>. Binnen de guard, zodat een
// tweede keer laden geen SyntaxError geeft. De css-markering laat de bouw (build-minify) de CSS mee verkleinen.
const LIB_TIMEPICKER_CSS = /* css */ `
                @font-face {
                    font-family: 'Linearicons';
                    src: url('../library/fonts/Linearicons/Font/Linearicons.woff2') format('woff2'),
                         url('../library/fonts/Linearicons/Font/Linearicons.woff') format('woff');
                    font-weight: normal;
                    font-style: normal;
                }

                /* De rand van het veld zit op de HOST, niet op de wrapper
                   binnenin. De host is wat de pagina kan aanspreken: de
                   validatie zet daar .invalid op, en een documentregel op het
                   element wint van :host — dus .invalid { border-color } kleurt
                   precies deze lijn rood, zoals bij een gewone input. Met de
                   rand op de wrapper bleef de grijze lijn gewoon staan en
                   verscheen het rood er als tweede rand omheen. */
                :host {
                    display: inline-block;
                    position: relative;
                    border: 1px solid var(--input-border, #ddd);
                    border-radius: 4px;
                    background: var(--input-bg, #fff);
                    font-family: "Trebuchet MS", Verdana, sans-serif;
                    font-size: var(--font-size);
                }

                /* Small variant */
                :host([small]) .timepicker-wrapper {
                    border-radius: 3px;
                }

                :host([small]) .timepicker-input {
                    width: calc(6.75ch + 10px);   /* 6px + 4px padding */
                    height: 22px;
                    line-height: 22px;
                    /* Kleiner dan het gewone veld, relatief: de breedte staat in ch en volgt de letter. Met een vaste
                       --font-size-sm was small op een site zonder die variabele (of met een grotere letter) even groot. */
                    font-size: 0.85em;
                    padding-left: 6px;
                }

                :host([small]) .timepicker-icon {
                    width: 20px;
                }

                :host([small]) .timepicker-icon::before {
                    font-size: var(--font-size-sm);
                }

                .timepicker-wrapper {
                    position: relative;
                    display: inline-flex;
                    align-items: stretch;
                    border: none;
                    border-radius: 4px;
                    background: transparent;
                }

                /* Verplicht en leeg: een rode streep van 3px op de linkerrand, over de rand van :host heen. Getekend
                   met ::before in plaats van een border-left op de wrapper: die kwam naast de rand van 1px en maakte
                   een verplicht veld 3px breder dan een gewoon veld (ook gevuld, dan met een grijze streep). Gevuld of
                   alleen lezen: geen streep, het veld is gelijk aan een gewoon veld. */
                :host([data-required="true"]:not([readonly])) .timepicker-wrapper:not(:has(.timepicker-input:not(:placeholder-shown)))::before {
                    content: '';
                    position: absolute;
                    left: -1px;
                    top: -1px;
                    bottom: -1px;
                    width: 3px;
                    background: var(--color-error, #dc3545);
                    border-radius: 4px 0 0 4px;
                    pointer-events: none;
                }

                /* Same rule as lib-datepicker: the wrapper is the indicator,
                   and Firefox's own red ring on an empty required input would
                   double it. */
                .timepicker-input:invalid {
                    box-shadow: none;
                    outline: none;
                }

                .timepicker-input {
                    padding-left: 8px;
                    padding-right: 4px;
                    border: none;
                    border-radius: 4px 0 0 4px;
                    /* Erven van :host, zoals bij lib-datepicker: een site kan het lettertype
                       dan op het element lib-timepicker zelf zetten.
                       :host houdt dezelfde standaard, dus zonder site-regel verandert er niets. */
                    font-size: inherit;
                    font-family: inherit;
                    /* Breed genoeg voor de hele placeholder en een volledige waarde, in ch zodat het meeschaalt met
                       het lettertype (in Trebuchet, Verdana en de terugval is de placeholder ongeveer 6ch).
                       + 8px/4px padding (border-box). */
                    width: calc(6.75ch + 12px);
                    box-sizing: border-box;
                    color: var(--text-primary, #333);
                    height: 24px;
                    line-height: 24px;
                    background: transparent;
                }

                .timepicker-input:focus {
                    outline: none;
                }

                .timepicker-input:disabled {
                    color: #999;
                    cursor: not-allowed;
                }

                .timepicker-input[readonly] {
                    background-color: var(--input-bg-readonly, transparent);
                    border-color: transparent;
                    color: var(--text-secondary, #666);
                    cursor: default;
                }

                .timepicker-input::placeholder {
                    color: var(--text-muted, #999);
                    font-style: italic;
                }

                /* Readonly mode: hide icon and remove wrapper styling.

                   Ook de HOST zelf: die tekent het kader en de achtergrond (zie :host
                   hierboven), en zonder deze regel bleef dat vakje staan terwijl de
                   binnenkant al kaal was. Gemeld op een readonly datum/tijd-veld: de datum
                   was keurig ontdaan van lijntjes, de tijd ernaast niet.

                   border-color en niet border:none, zodat het veld precies even groot
                   blijft als in de bewerkbare stand - anders verspringt de regel zodra een
                   formulier van lezen naar wijzigen gaat. Dat is ook wat een readonly
                   <input> in de CMA doet: een doorzichtige rand, geen weggehaalde. */
                :host([readonly]) {
                    border-color: transparent;
                    background: transparent;
                }

                :host([readonly]) .timepicker-wrapper {
                    border: none;
                    background: transparent;
                }

                :host([readonly]) .timepicker-icon {
                    display: none;
                }

                :host([readonly]) .timepicker-input {
                    border-radius: 0;
                    width: auto;
                }

                .timepicker-icon {
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    width: 24px;
                    cursor: pointer;
                    background-color: transparent;
                    border-left: 1px solid var(--input-border, #ddd);
                    border-radius: 0 4px 4px 0;
                }

                .timepicker-icon::before {
                    font-family: 'Linearicons';
                    content: "\\e8e6";
                    color: var(--text-secondary, #666);
                    font-size: var(--font-size-md);
                }

                .timepicker-icon:hover {
                    background-color: transparent;
                }

                .timepicker-icon:hover::before {
                    color: var(--color-primary, #204496);
                }

                /* Disabled state */
                :host([disabled]) .timepicker-wrapper {
                    background: transparent;
                }

                :host([disabled]) .timepicker-icon {
                    background: transparent;
                    cursor: not-allowed;
                }

                :host([disabled]) .timepicker-icon::before {
                    color: var(--text-disabled, #999);
                }

                :host([disabled]) .timepicker-icon:hover {
                    background: transparent;
                }

                :host([disabled]) .timepicker-icon:hover::before {
                    color: var(--text-disabled, #999);
                }

                /* Hidden native time input for functionality */
                input[type="time"] {
                    position: absolute;
                    opacity: 0;
                    width: 0;
                    height: 0;
                    pointer-events: none;
                }

                /* Hidden input for form submission */
                input[type="hidden"] {
                    display: none;
                }
`;

class LibTimepicker extends HTMLElement {
    /** Het gedeelde stylesheet; null als de browser geen constructable stylesheets kent. */
    static _sheet() {
        if (LibTimepicker._blad !== undefined) return LibTimepicker._blad;
        LibTimepicker._blad = null;
        if (typeof CSSStyleSheet === 'undefined' || !('adoptedStyleSheets' in Document.prototype)) return null;
        try {
            const sheet = new CSSStyleSheet();
            sheet.replaceSync(LIB_TIMEPICKER_CSS);
            LibTimepicker._blad = sheet;
        } catch (e) { /* blijft null: dan een <style> */ }
        return LibTimepicker._blad;
    }

    /**
     * Het eigen blad vooraan in adoptedStyleSheets, zonder dubbele bladen. Een <style> in de shadow root komt in de
     * cascade vóór de adopted sheets; vooraan staan houdt dus dezelfde volgorde als de vroegere <style> (de gedeelde
     * stijlen van LibSharedStyles winnen bij gelijke specificiteit, zoals altijd). Ook na verplaatsen geen dubbele bladen.
     */
    _eigenBladVoorop(sheet) {
        const rest = this.shadowRoot.adoptedStyleSheets.filter((s, i, a) => s !== sheet && a.indexOf(s) === i);
        this.shadowRoot.adoptedStyleSheets = [sheet, ...rest];
    }

    // Form-associated: the component IS the form field, so its value is included
    // in FormData(form) automatically — consumers never read it out by hand.
    static formAssociated = true;

    /** Het formulier waar het veld bij hoort (zoals bij een <input>); de validatie (formval_nl.js) zoekt daarmee de naam en het vlak. */
    get form() { return (this._internals && this._internals.form) || this.closest('form'); }

    static get observedAttributes() {
        return ['value', 'min', 'max', 'disabled', 'readonly', 'step', 'required'];
    }

    constructor() {
        super();
        this.attachShadow({ mode: 'open' });
        if (typeof this.attachInternals === 'function') {
            try { this._internals = this.attachInternals(); } catch (_) { this._internals = null; }
        }
        this._value = '';
    }

    connectedCallback() {
        this.render();
        this.setupEventListeners();
        this._updateHiddenInput();
    }

    disconnectedCallback() {
        // Clean up if needed
    }

    attributeChangedCallback(name, oldValue, newValue) {
        if (oldValue === newValue) return;

        const input = this.shadowRoot?.querySelector('input[type="time"]');
        if (!input) return;

        switch (name) {
            case 'value':
                this._value = this._normalizeTime(newValue) || '';
                input.value = this._value;
                this._updateHiddenInput();
                this._updateDisplayInput();
                break;
            case 'min':
                input.min = newValue || '';
                break;
            case 'max':
                input.max = newValue || '';
                break;
            case 'step':
                // Convert step attribute (in minutes for backwards compat) to seconds for native input
                const stepMinutes = parseInt(newValue, 10) || 1;
                input.step = stepMinutes * 60;
                break;
            case 'disabled':
                input.disabled = this.hasAttribute('disabled');
                break;
            case 'readonly':
                input.readOnly = this.hasAttribute('readonly');
                break;
            case 'required':
                input.required = this.hasAttribute('required');
                break;
        }
    }

    get value() {
        return this._value;
    }

    set value(val) {
        this._meldingHersteld();
        this._value = this._normalizeTime(val) || '';
        this.setAttribute('value', this._value);
        const input = this.shadowRoot?.querySelector('input[type="time"]');
        if (input) {
            input.value = this._value;
        }
        this._updateHiddenInput();
        this._updateDisplayInput();
    }

    // Een gemelde ongeldige invoer (form_field_melding in formval_nl.js) is hersteld: zijn regel in het foutvlak doorstrepen.
    _meldingHersteld() {
        if (this.formval_eigen && typeof window.form_field_melding === 'function') window.form_field_melding(this, '');
    }

    get name() {
        return this.getAttribute('name') || '';
    }

    set name(val) {
        if (val) {
            this.setAttribute('name', val);
        } else {
            this.removeAttribute('name');
        }
    }

    get type() {
        return 'time';
    }

    /**
     * Normalize time value - extract HH:mm from various formats
     */
    _normalizeTime(value) {
        if (!value) return '';

        // ISO format with 1899 date: "1899-12-30 09:30:00"
        let match = value.match(/^1899-\d{2}-\d{2}\s+(\d{2}):(\d{2})/);
        if (match) return `${match[1]}:${match[2]}`;

        // European format with 1899 date: "30-12-1899 09:30:00"
        match = value.match(/^\d{2}-\d{2}-1899\s+(\d{2}):(\d{2})/);
        if (match) return `${match[1]}:${match[2]}`;

        // Shorthand as the old formval_nl.js accepted it: "9" -> 09:00, "9:" -> 09:00,
        // "9.3"/"9 3" -> 09:30, "9:1" -> 09:15, "9:4" -> 09:45, "930"/"1730" -> 09:30/17:30
        value = String(value).trim().replace(/[.\s]/, ':');
        if (/^\d{1,2}$/.test(value)) value += ':00';
        else if (/^\d{1,2}:$/.test(value)) value += '00';
        else if (/^\d{3,4}$/.test(value)) value = value.slice(0, -2) + ':' + value.slice(-2);
        match = value.match(/^(\d{1,2}):(\d)$/);
        if (match) {
            const quarter = { '1': '15', '3': '30', '4': '45' }[match[2]] || (match[2] + '0');
            value = `${match[1]}:${quarter}`;
        }

        // Already time only: "09:30" or "09:30:00"
        match = value.match(/^(\d{1,2}):(\d{2})(?::\d{2})?$/);
        if (match) {
            if (parseInt(match[1], 10) > 23 || parseInt(match[2], 10) > 59) return '';
            const hours = match[1].padStart(2, '0');
            const minutes = match[2];
            return `${hours}:${minutes}`;
        }

        return '';
    }

    _updateHiddenInput() {
        const hidden = this.shadowRoot?.querySelector('input[type="hidden"]');
        if (hidden) {
            hidden.value = this._value || '';
        }
        // Mirror to the form (form-associated): every value change funnels
        // through here, so the form submission always has the current time.
        if (this._internals && typeof this._internals.setFormValue === 'function') {
            // Empty string (not null) so clearing the time submits an empty value
            // → server writes NULL, rather than omitting the field.
            this._internals.setFormValue(this._value || '');
        }
    }

    _updateDisplayInput() {
        const display = this.shadowRoot?.querySelector('.timepicker-input');
        if (display) {
            display.value = this._value || '';
        }
    }

    render() {
        const name = this.getAttribute('name') || '';
        const disabled = this.hasAttribute('disabled');
        const readonly = this.hasAttribute('readonly');
        const required = this.hasAttribute('required');
        const min = this.getAttribute('min') || '';
        const max = this.getAttribute('max') || '';
        const stepAttr = this.getAttribute('step');
        const stepMinutes = stepAttr ? parseInt(stepAttr, 10) : 1;
        const stepSeconds = stepMinutes * 60;

        // Initialize value from attribute
        this._value = this._normalizeTime(this.getAttribute('value')) || '';

        const sheet = LibTimepicker._sheet();
        if (sheet) this._eigenBladVoorop(sheet);

        this.shadowRoot.innerHTML = `
            ${sheet ? '' : `<style>${LIB_TIMEPICKER_CSS}</style>`}

            <div class="timepicker-wrapper">
                <input type="text" class="timepicker-input"
                       value="${this._value}"
                       placeholder="uu:mm"
                       ${disabled ? 'disabled' : ''}
                       ${readonly ? 'readonly' : ''}>
                <span class="timepicker-icon" title="Tijd selecteren"></span>
                <input type="time"
                       value="${this._value}"
                       ${min ? `min="${min}"` : ''}
                       ${max ? `max="${max}"` : ''}
                       step="${stepSeconds}"
                       ${disabled ? 'disabled' : ''}
                       ${readonly ? 'readonly' : ''}
                       ${required ? 'required' : ''}>
                <input type="hidden" name="${name}" value="${this._value}">
            </div>
        `;
    }

    setupEventListeners() {
        const displayInput = this.shadowRoot.querySelector('.timepicker-input');
        const timeInput = this.shadowRoot.querySelector('input[type="time"]');
        const icon = this.shadowRoot.querySelector('.timepicker-icon');

        // Click on icon opens native time picker
        icon.addEventListener('click', () => {
            if (!this.hasAttribute('disabled') && !this.hasAttribute('readonly')) {
                timeInput.showPicker?.() || timeInput.click();
            }
        });

        // Native time input change
        timeInput.addEventListener('change', (e) => {
            this._meldingHersteld();
            this._value = e.target.value || '';
            this._updateHiddenInput();
            this._updateDisplayInput();

            // Dispatch change event
            this.dispatchEvent(new CustomEvent('change', {
                detail: { value: this._value },
                bubbles: true,
                composed: true
            }));
        });

        // Display input change (manual typing)
        displayInput.addEventListener('change', (e) => {
            const typed = e.target.value || '';
            const normalized = this._normalizeTime(typed);
            // Een eerder gemelde ongeldige invoer is weer goed (of leeg): regel in het foutvlak doorstrepen.
            if (normalized || typed === '') this._meldingHersteld();
            if (normalized) {
                this._value = normalized;
                timeInput.value = normalized;
                this._updateHiddenInput();
                this._updateDisplayInput();

                this.dispatchEvent(new CustomEvent('change', {
                    detail: { value: this._value },
                    bubbles: true,
                    composed: true
                }));
            } else if (typed === '') {
                this._value = '';
                timeInput.value = '';
                this._updateHiddenInput();

                this.dispatchEvent(new CustomEvent('change', {
                    detail: { value: '' },
                    bubbles: true,
                    composed: true
                }));
            } else {
                // Invalid input: say so (old form: "ongeldige uur-indicatie").
                // In een formulier: een regel in het foutvlak van de validatie (formval_nl.js), geen browserballon. De
                // ingetikte tekst blijft dan staan om te verbeteren, en versturen wacht tot hij klopt (form_valid_field).
                const melding = `'${typed}' is geen geldige tijd (uu:mm)`;
                if (typeof window.form_field_melding === 'function' && window.form_field_melding(this, melding)) return;
                // Buiten een formulier: kort de browsermelding, dan terug naar de vorige tijd.
                if (typeof displayInput.setCustomValidity === 'function') {
                    displayInput.setCustomValidity(melding);
                    displayInput.reportValidity?.();
                    setTimeout(() => displayInput.setCustomValidity(''), 2500);
                }
                this._updateDisplayInput();
            }
        });

        // Allow clicking on display input to also open picker
        displayInput.addEventListener('click', () => {
            if (!this.hasAttribute('disabled') && !this.hasAttribute('readonly')) {
                timeInput.showPicker?.() || timeInput.focus();
            }
        });
    }
}

// Register the component
customElements.define('lib-timepicker', LibTimepicker);

} // end guard
