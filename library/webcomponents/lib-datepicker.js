/**
 * lib-datepicker Web Component
 *
 * A reusable date picker web component with calendar popup.
 * Generic component that can be used outside of CMA.
 *
 * Usage:
 *   <lib-datepicker name="mydate" value="2024-01-15" format="dd-mm-yyyy"></lib-datepicker>
 *
 * Attributes:
 *   - name: Form field name
 *   - value: Date value (YYYY-MM-DD format)
 *   - format: Display format (dd-mm-yyyy, mm-dd-yyyy, yyyy-mm-dd)
 *   - min: Minimum date
 *   - max: Maximum date
 *   - required: Field is required
 *   - disabled: Field is disabled
 *   - readonly: Field is readonly
 *   - placeholder: Input placeholder (default: the format, in Dutch dd-mm-jjjj; with locale="en" dd-mm-yyyy)
 *   - locale: Language locale (nl, en)
 *
 * Events:
 *   - change: Fired when date changes
 */
// Guard against double registration
if (!customElements.get('lib-datepicker')) {

// De eigen CSS van de datepicker: één gedeeld CSSStyleSheet voor alle exemplaren op de pagina (adoptedStyleSheets), in
// plaats van een <style> per exemplaar; zonder constructable stylesheets toch een <style>. Binnen de guard, zodat een
// tweede keer laden geen SyntaxError geeft. De css-markering laat de bouw (build-minify) de CSS mee verkleinen.
const LIB_DATEPICKER_CSS = /* css */ `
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

                /* Small variant for filters */
                :host([small]) .datepicker-wrapper {
                    border-radius: 3px;
                }

                :host([small]) .datepicker-input {
                    width: calc(11.5ch + 10px);   /* 6px + 4px padding */
                    height: 22px;
                    line-height: 22px;
                    /* Kleiner dan het gewone veld, relatief: de breedte staat in ch en volgt de letter. Met een vaste
                       --font-size-sm was small op een site zonder die variabele (of met een grotere letter) even groot. */
                    font-size: 0.85em;
                    padding-left: 6px;
                }

                :host([small]) .datepicker-icon {
                    width: 20px;
                }

                :host([small]) .datepicker-icon::before {
                    font-size: var(--font-size-sm);
                }

                :host([small]) .datepicker-calendar {
                    min-width: 240px;
                }

                :host([small]) .datepicker-day {
                    font-size: var(--font-size-xs);
                }

                :host([small]) .datepicker-weekday {
                    font-size: var(--font-size-2xs);
                }

                :host([small]) .datepicker-header {
                    padding: 8px;
                }

                :host([small]) .datepicker-title {
                    font-size: var(--font-size-sm);
                }

                .datepicker-wrapper {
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
                :host([data-required="true"]:not([readonly])) .datepicker-wrapper:not(:has(.datepicker-input:not(:placeholder-shown)))::before {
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

                /* The wrapper draws the required indicator; the input inside
                   must not draw a second one. It carries the native required
                   attribute, and Firefox rings a touched empty required input
                   in red on its own (:user-invalid) — inside a wrapper whose
                   left edge is already red, that reads as an extra border
                   around the field. Chrome paints nothing here, so this only
                   switches off the double, never the indicator itself. */
                .datepicker-input:invalid {
                    box-shadow: none;
                    outline: none;
                }

                .datepicker-input {
                    padding-left: 8px;
                    padding-right: 4px;
                    border: none;
                    border-radius: 4px 0 0 4px;
                    /* Erven van :host, zodat een site het lettertype van de datepicker kan
                       meenemen in zijn eigen huisstijl. Stond hier hard op Trebuchet MS;
                       een regel buiten de component kwam daar niet langs, want de
                       shadow-grens laat alleen overerving door. :host houdt dezelfde
                       standaard, dus zonder site-regel verandert er niets. */
                    font-size: inherit;
                    font-family: inherit;
                    /* Breed genoeg voor de hele placeholder en een volledige waarde, in ch zodat het meeschaalt met
                       het lettertype (in Trebuchet, Verdana en de terugval is de placeholder ongeveer 10,5ch).
                       + 8px/4px padding (border-box). */
                    width: calc(11.5ch + 12px);
                    box-sizing: border-box;
                    color: var(--text-primary, #333);
                    height: 24px;
                    line-height: 24px;
                    background: transparent;
                }

                .datepicker-input:focus {
                    outline: none;
                }

                .datepicker-input:disabled {
                    color: #999;
                    cursor: not-allowed;
                }

                .datepicker-input[readonly] {
                    background-color: var(--input-bg-readonly, transparent);
                    border-color: transparent;
                    color: var(--text-secondary, #666);
                    cursor: default;
                }

                .datepicker-input[readonly]:focus {
                    border-color: transparent;
                    outline: none;
                    box-shadow: none;
                }

                .datepicker-input::placeholder {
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

                :host([readonly]) .datepicker-wrapper {
                    border: none;
                    background: transparent;
                }

                :host([readonly]) .datepicker-icon {
                    display: none;
                }

                :host([readonly]) .datepicker-input {
                    border-radius: 0;
                    width: auto;
                }

                .datepicker-icon {
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    width: 24px;
                    cursor: pointer;
                    background-color: transparent;
                    border-left: 1px solid var(--input-border, #ddd);
                    border-radius: 0 4px 4px 0;
                }

                .datepicker-icon::before {
                    font-family: 'Linearicons';
                    content: "\\e789";
                    color: var(--text-secondary, #666);
                    font-size: var(--font-size-md);
                }

                .datepicker-icon:hover {
                    background-color: transparent;
                }

                .datepicker-icon:hover::before {
                    color: var(--color-primary, #204496);
                }

                /* Disabled state */
                :host([disabled]) .datepicker-wrapper {
                    background: var(--bg-disabled, #f5f5f5);
                }

                :host([disabled]) .datepicker-icon {
                    background: transparent;
                    cursor: not-allowed;
                }

                :host([disabled]) .datepicker-icon::before {
                    color: var(--text-disabled, #999);
                }

                :host([disabled]) .datepicker-icon:hover {
                    background: var(--bg-disabled, #f5f5f5);
                }

                :host([disabled]) .datepicker-icon:hover::before {
                    color: var(--text-disabled, #999);
                }

                .datepicker-calendar {
                    position: fixed;
                    background: var(--bg-surface, #fff);
                    border: 1px solid var(--border-color, #ddd);
                    border-radius: 0 8px 8px 8px;
                    box-shadow: 0 4px 12px rgba(0,0,0,0.15);
                    z-index: 10000;
                    display: none;
                    min-width: 280px;
                    overflow: hidden;
                }

                .datepicker-calendar.open {
                    display: block;
                    animation: slideDown 0.15s ease;
                }

                /* Compact variant: used when the regular calendar fits neither below nor above the field
                   (a short popup or iframe). Smaller cells and paddings, same content. */
                .datepicker-calendar.compact { min-width: 224px; }
                .datepicker-calendar.compact .datepicker-header { padding: 4px 8px; }
                .datepicker-calendar.compact .datepicker-weekdays { padding: 4px 8px 0; }
                .datepicker-calendar.compact .datepicker-weekday { padding: 2px; }
                .datepicker-calendar.compact .datepicker-days { gap: 1px; padding: 4px 8px 6px; }
                .datepicker-calendar.compact .datepicker-day {
                    aspect-ratio: auto;
                    height: 24px;
                    font-size: var(--font-size-xs);
                    border-radius: 4px;
                }
                .datepicker-calendar.compact .datepicker-footer { padding: 4px 8px; }
                .datepicker-calendar.compact .datepicker-btn { padding: 2px 6px; }

                @keyframes slideDown {
                    from { opacity: 0; transform: translateY(-8px); }
                    to { opacity: 1; transform: translateY(0); }
                }

                .datepicker-header {
                    display: flex;
                    align-items: center;
                    justify-content: space-between;
                    padding: 12px;
                    background: var(--bg-surface-alt, #f8f9fa);
                    border-bottom: 1px solid var(--border-color, #e0e0e0);
                }

                .datepicker-nav {
                    background: transparent;
                    border: 1px solid transparent;
                    cursor: pointer;
                    padding: 0;
                    width: 24px;
                    height: 24px;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    color: var(--text-muted, #888);
                    border-radius: 4px;
                    font-size: 0;
                }

                .datepicker-nav::before {
                    font-family: 'Linearicons';
                    font-size: var(--font-size-md);
                }

                .datepicker-nav[data-action="prev-month"]::before {
                    content: "\\e93b";
                }

                .datepicker-nav[data-action="next-month"]::before {
                    content: "\\e93c";
                }

                .datepicker-nav:hover {
                    background: var(--bg-hover, #f5f5f5);
                    border-color: var(--color-info, #077ab2);
                    color: var(--color-info, #077ab2);
                }

                .datepicker-title {
                    font-weight: 600;
                    color: var(--text-primary, #333);
                    cursor: pointer;
                }

                .datepicker-title:hover {
                    color: var(--color-primary, #204496);
                }

                .datepicker-weekdays {
                    display: grid;
                    grid-template-columns: repeat(7, 1fr);
                    padding: 8px 12px 4px;
                    background: var(--bg-surface-alt, #fafafa);
                }

                .datepicker-weekday {
                    text-align: center;
                    font-size: var(--font-size-xs);
                    font-weight: 600;
                    color: var(--text-muted, #999);
                    padding: 4px;
                }

                .datepicker-days {
                    display: grid;
                    grid-template-columns: repeat(7, 1fr);
                    gap: 2px;
                    padding: 8px 12px 12px;
                }

                .datepicker-day {
                    aspect-ratio: 1;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    /* Transparant, niet none: de hover kleurt hem alleen in.
                       Een rand die erbíj komt maakt de cel 2px groter en laat
                       elk cijfer verspringen onder de muis. */
                    border: 1px solid transparent;
                    background: none;
                    cursor: pointer;
                    border-radius: 6px;
                    font-size: var(--font-size);
                    color: var(--text-primary, #333);
                    transition: all 0.1s ease;
                }

                .datepicker-day:hover:not(.disabled):not(.selected) {
                    background: var(--bg-hover, #e8f0fe);
                    border-color: var(--color-primary, #204496);
                }

                .datepicker-day.other-month {
                    color: var(--text-disabled, #ccc);
                }

                .datepicker-day.today {
                    font-weight: 700;
                    color: var(--color-primary, #204496);
                }

                .datepicker-day.selected {
                    background: var(--color-primary, #204496);
                    color: var(--text-inverse, #fff);
                }

                .datepicker-day.disabled {
                    color: var(--text-disabled, #ddd);
                    cursor: not-allowed;
                }

                .datepicker-footer {
                    display: flex;
                    justify-content: space-between;
                    padding: 8px 12px;
                    border-top: 1px solid var(--border-color, #e0e0e0);
                    background: var(--bg-surface-alt, #fafafa);
                }

                .datepicker-btn {
                    background: transparent;
                    border: 1px solid transparent;
                    color: var(--text-muted, #888);
                    cursor: pointer;
                    font-size: var(--font-size);
                    font-weight: normal;
                    padding: 4px 8px;
                    border-radius: 4px;
                }

                .datepicker-btn:hover {
                    background: var(--bg-hover, #f5f5f5);
                    border-color: var(--color-info, #077ab2);
                    color: var(--color-info, #077ab2);
                }

                /* Hidden input for form submission */
                input[type="hidden"] {
                    display: none;
                }
`;

class LibDatepicker extends HTMLElement {
    /** Het gedeelde stylesheet; null als de browser geen constructable stylesheets kent. */
    static _sheet() {
        if (LibDatepicker._blad !== undefined) return LibDatepicker._blad;
        LibDatepicker._blad = null;
        if (typeof CSSStyleSheet === 'undefined' || !('adoptedStyleSheets' in Document.prototype)) return null;
        try {
            const sheet = new CSSStyleSheet();
            sheet.replaceSync(LIB_DATEPICKER_CSS);
            LibDatepicker._blad = sheet;
        } catch (e) { /* blijft null: dan een <style> */ }
        return LibDatepicker._blad;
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

    // Form-associated: the component IS the form field. Its value lands in
    // FormData(form) automatically (canonical YYYY-MM-DD), so no consumer has to
    // know how to read it out — picking a date is enough for it to be saved.
    static formAssociated = true;

    static get observedAttributes() {
        return ['value', 'min', 'max', 'disabled', 'readonly', 'format', 'locale', 'required', 'submit-format'];
    }

    constructor() {
        super();
        this.attachShadow({ mode: 'open' });
        // attachInternals may be absent on very old engines; degrade gracefully.
        if (typeof this.attachInternals === 'function') {
            try { this._internals = this.attachInternals(); } catch (_) { this._internals = null; }
        }
        this._value = '';
        this._isOpen = false;
        this._currentMonth = new Date();
        this._locale = 'nl';
        this._format = 'dd-mm-yyyy';
    }

    connectedCallback() {
        this.render();
        this.setupEventListeners();

        // Apply shared styles (adoptedStyleSheets or inline fallback)
        this._applySharedStyles();
        // adopt() zet de gedeelde bladen vooraan; het eigen blad weer vóór die bladen, zoals de vroegere <style>.
        const sheet = LibDatepicker._sheet();
        if (sheet) this._eigenBladVoorop(sheet);

        // Publish the initial value to the form (e.g. value set via attribute).
        this._syncFormValue();
    }

    // Mirror the current value into the form. Called from every place _value
    // changes so the form submission always reflects what the user sees.
    _syncFormValue() {
        if (this._internals && typeof this._internals.setFormValue === 'function') {
            // Always a string (never null) so clearing a date submits an empty
            // value → the server writes NULL, instead of the field being omitted
            // and the old date silently kept.
            this._internals.setFormValue(this._submitValue());
        }
    }

    // Wat het formulier verstuurt: zonder submit-format de waarde zelf (jjjj-mm-dd); met submit-format="dd-mm-yyyy" (of
    // "mm-dd-yyyy", "yyyy-mm-dd") in dat formaat, voor een server die het zo verwacht. .value verandert niet. Een waarde die
    // de server als dd-mm-jjjj in het value-attribuut zette, gaat ook in het gevraagde formaat mee.
    _submitValue() {
        const v = this._value || '';
        let j, m, d, t;
        if ((t = /^(\d{4})-(\d{1,2})-(\d{1,2})$/.exec(v))) { [j, m, d] = [t[1], t[2], t[3]]; }
        else if ((t = /^(\d{1,2})-(\d{1,2})-(\d{4})$/.exec(v))) { [d, m, j] = [t[1], t[2], t[3]]; }
        else return v;
        m = m.padStart(2, '0'); d = d.padStart(2, '0');
        switch (this.getAttribute('submit-format')) {
            case 'dd-mm-yyyy': return `${d}-${m}-${j}`;
            case 'mm-dd-yyyy': return `${m}-${d}-${j}`;
            case 'yyyy-mm-dd': return `${j}-${m}-${d}`;
            default: return v;
        }
    }

    // Een gemelde ongeldige invoer (form_field_melding in formval_nl.js) is hersteld: zijn regel uit het foutvlak halen.
    _meldingHersteld() {
        if (this.formval_eigen && typeof window.form_field_melding === 'function') window.form_field_melding(this, '');
    }

    _applySharedStyles() {
        if (typeof LibSharedStyles !== 'undefined') {
            if (LibSharedStyles.isSupported()) {
                LibSharedStyles.adopt(this.shadowRoot, 'base', 'input', 'button');
            } else {
                // Fallback: inject as inline style
                const css = LibSharedStyles.getInlineCSS('base', 'input', 'button');
                const style = document.createElement('style');
                style.textContent = css;
                this.shadowRoot.insertBefore(style, this.shadowRoot.firstChild);
            }
        }
    }

    disconnectedCallback() {
        this.removeEventListeners();
    }

    attributeChangedCallback(name, oldValue, newValue) {
        if (oldValue === newValue) return;

        switch (name) {
            case 'value':
                this._value = newValue || '';
                this.updateDisplay();
                this._syncFormValue();
                break;
            case 'submit-format': {
                this._syncFormValue();
                const hidden = this.shadowRoot.querySelector('input[type="hidden"]');
                if (hidden) hidden.value = this._submitValue();
                break;
            }
            case 'format':
                this._format = newValue || 'dd-mm-yyyy';
                this.updateDisplay();
                this._zetPlaceholder();
                break;
            case 'locale':
                this._locale = newValue || 'nl';
                if (this._isOpen) this.renderCalendar();
                this._zetPlaceholder();
                break;
            case 'disabled':
            case 'readonly':
                this.updateInputState();
                break;
        }
    }

    get value() {
        return this._value;
    }

    set value(val) {
        this._meldingHersteld();
        this._value = val || '';
        this.setAttribute('value', this._value);
        this.updateDisplay();
        this._syncFormValue();
    }

    // Het formulier waar de kiezer in staat, zoals bij een gewoon veld (formval_nl.js zoekt het vlak via fld.form).
    get form() {
        return (this._internals && this._internals.form) || this.closest('form');
    }

    // Expose name property for form field lookup (web components don't have this by default)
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

    // Expose type property for form field type detection
    get type() {
        return 'date';
    }

    get localeStrings() {
        const locales = {
            nl: {
                months: ['Januari', 'Februari', 'Maart', 'April', 'Mei', 'Juni',
                         'Juli', 'Augustus', 'September', 'Oktober', 'November', 'December'],
                monthsShort: ['Jan', 'Feb', 'Mrt', 'Apr', 'Mei', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dec'],
                days: ['Zo', 'Ma', 'Di', 'Wo', 'Do', 'Vr', 'Za'],
                today: 'Vandaag',
                clear: 'Wissen'
            },
            en: {
                months: ['January', 'February', 'March', 'April', 'May', 'June',
                         'July', 'August', 'September', 'October', 'November', 'December'],
                monthsShort: ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
                days: ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'],
                today: 'Today',
                clear: 'Clear'
            }
        };
        return locales[this._locale] || locales.nl;
    }

    // Zonder eigen placeholder: het formaat zelf, in het Nederlands met j voor jaar (dd-mm-jjjj, zoals de documentatie en de
    // foutmelding het schrijven); bij locale="en" yyyy.
    _placeholder() {
        return this.getAttribute('placeholder') || (this._locale === 'en' ? this._format : this._format.replace(/y/g, 'j'));
    }

    _zetPlaceholder() {
        const input = this.shadowRoot && this.shadowRoot.querySelector('.datepicker-input');
        if (input) input.placeholder = this._placeholder();
    }

    render() {
        const name = this.getAttribute('name') || '';
        const placeholder = this._placeholder();
        const disabled = this.hasAttribute('disabled');
        const readonly = this.hasAttribute('readonly');
        const required = this.hasAttribute('required');

        const sheet = LibDatepicker._sheet();
        if (sheet) this._eigenBladVoorop(sheet);

        this.shadowRoot.innerHTML = `
            ${sheet ? '' : `<style>${LIB_DATEPICKER_CSS}</style>`}

            <div class="datepicker-wrapper">
                <input type="text"
                       class="datepicker-input"
                       autocomplete="off"
                       placeholder="${placeholder}"
                       ${disabled ? 'disabled' : ''}
                       ${readonly ? 'readonly' : ''}
                       ${required ? 'required' : ''}>
                <span class="datepicker-icon"></span>
                <input type="hidden" name="${name}">
                <div class="datepicker-calendar" id="calendar"></div>
            </div>
        `;

        this.updateDisplay();
    }

    setupEventListeners() {
        const input = this.shadowRoot.querySelector('.datepicker-input');
        const icon = this.shadowRoot.querySelector('.datepicker-icon');
        const calendar = this.shadowRoot.querySelector('.datepicker-calendar');

        // Input click (not focus - to allow tabbing through form without opening)
        input.addEventListener('click', () => this.open());

        // Icon click
        icon.addEventListener('click', (e) => {
            e.stopPropagation();
            this.toggle();
        });

        // Input change (manual entry)
        input.addEventListener('change', (e) => {
            this.parseInputValue(e.target.value);
        });

        input.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                this.close();
            } else if (e.key === 'Enter') {
                this.parseInputValue(input.value);
                this.close();
            }
        });

        // Close on outside click
        this._outsideClickHandler = (e) => {
            if (!this.contains(e.target)) {
                this.close();
            }
        };
        document.addEventListener('click', this._outsideClickHandler);
    }

    removeEventListeners() {
        if (this._outsideClickHandler) {
            document.removeEventListener('click', this._outsideClickHandler);
        }
    }

    open() {
        if (this.hasAttribute('disabled') || this.hasAttribute('readonly')) return;

        // Close all other open datepickers
        document.querySelectorAll('lib-datepicker').forEach(dp => {
            if (dp !== this && dp._isOpen) dp.close();
        });

        if (this._value) {
            const date = this.parseDate(this._value);
            if (date) {
                this._currentMonth = new Date(date.getFullYear(), date.getMonth(), 1);
            }
        } else {
            this._currentMonth = new Date();
        }

        this.renderCalendar();
        const calendar = this.shadowRoot.querySelector('.datepicker-calendar');

        // Use unified z-index manager if available
        if (typeof lib_zindex_manager !== 'undefined') {
            this._zIndexId = 'datepicker_' + Date.now();
            const zIndex = lib_zindex_manager.push(this._zIndexId, 'datepicker');
            calendar.style.zIndex = zIndex;
        }

        // Position the calendar BEFORE showing it with the animation.
        // Make it measurable (display:block) but invisible so getBoundingClientRect
        // returns accurate values without interference from the slideDown animation.
        calendar.style.display = 'block';
        calendar.style.visibility = 'hidden';
        calendar.style.animation = 'none';
        this._positionCalendar(calendar);

        // Now show with animation
        calendar.style.display = '';
        calendar.style.visibility = '';
        calendar.style.animation = '';
        calendar.classList.add('open');
        this._isOpen = true;
    }

    close() {
        const calendar = this.shadowRoot.querySelector('.datepicker-calendar');
        calendar.classList.remove('open');
        // Remove from z-index manager
        if (typeof lib_zindex_manager !== 'undefined' && this._zIndexId) {
            lib_zindex_manager.pop(this._zIndexId);
            this._zIndexId = null;
        }
        this._isOpen = false;
    }

    toggle() {
        if (this._isOpen) {
            this.close();
        } else {
            this.open();
        }
    }

    /**
     * Decide where the calendar goes, in viewport coordinates (pure function, no DOM access).
     * Order of preference: regular size below the field, regular size above it, compact size
     * below, compact size above. When none of them fits, the compact calendar goes on the side
     * with the most room and is clamped into the viewport (scrollable if the viewport is even
     * shorter than the compact calendar). The top is never negative.
     *
     * @param {{top:number,bottom:number}} fieldRect  bounding box of the field
     * @param {number} viewportHeight  height of the visible area (window.innerHeight)
     * @param {number} fullHeight      height of the regular calendar
     * @param {number} compactHeight   height of the compact calendar
     * @returns {{placement:string, compact:boolean, top:number, maxHeight:(number|null)}}
     */
    static computePlacement(fieldRect, viewportHeight, fullHeight, compactHeight) {
        // The calendar overlaps the field by 1px so both share one border line.
        const belowTop = fieldRect.bottom - 1;
        const spaceBelow = viewportHeight - belowTop;
        const spaceAbove = fieldRect.top + 1;
        const clamp = (top, height) => Math.max(0, Math.min(top, viewportHeight - height));

        const attempt = (height, compact) => {
            if (height <= spaceBelow) {
                return { placement: 'below', compact, top: clamp(belowTop, height), maxHeight: null };
            }
            if (height <= spaceAbove) {
                return { placement: 'above', compact, top: clamp(fieldRect.top - height + 1, height), maxHeight: null };
            }
            return null;
        };

        const result = attempt(fullHeight, false) || attempt(compactHeight, true);
        if (result) {
            return result;
        }
        // Nothing fits: most room wins, clamped into the viewport.
        const height = Math.min(compactHeight, viewportHeight);
        const below = spaceBelow >= spaceAbove;
        return {
            placement: below ? 'below' : 'above',
            compact: true,
            top: clamp(below ? belowTop : fieldRect.top - height + 1, height),
            maxHeight: compactHeight > viewportHeight ? viewportHeight : null
        };
    }

    _positionCalendar(calendar) {
        // Use the visible wrapper element for positioning (not the host,
        // which may have different dimensions depending on layout context)
        // De host is de zichtbare doos: díe draagt de rand van het veld. De
        // kalender schuift 1px omhoog, zodat zijn bovenrand over de onderrand
        // van het veld valt — twee losse lijnen met een naad lezen als "er
        // hangt iets ónder", één gedeelde lijn als "dit hoort bij het veld".
        const wrapperRect = this.getBoundingClientRect();

        // Reset position to origin to measure the containing block offset.
        // Transforms on ancestors shift the fixed-positioning origin away
        // from the viewport, so we need to detect and compensate for that.
        calendar.style.maxHeight = '';
        calendar.style.overflowY = '';
        calendar.style.boxSizing = '';
        calendar.classList.remove('compact');
        calendar.style.top = '0';
        calendar.style.left = '0';
        calendar.offsetHeight; // force reflow
        const calendarRect = calendar.getBoundingClientRect();
        const offsetX = calendarRect.left;
        const offsetY = calendarRect.top;

        const calendarWidth = calendar.offsetWidth || 280;
        const fullHeight = calendar.offsetHeight || 300;
        calendar.classList.add('compact');
        const compactHeight = calendar.offsetHeight || 250;
        calendar.classList.remove('compact');

        const placement = LibDatepicker.computePlacement(wrapperRect, window.innerHeight, fullHeight, compactHeight);
        if (placement.compact) {
            calendar.classList.add('compact');
        }
        if (placement.maxHeight !== null) {
            calendar.style.boxSizing = 'border-box';   // the max height includes the border
            calendar.style.maxHeight = placement.maxHeight + 'px';
            calendar.style.overflowY = 'auto';
        }
        calendar.style.borderRadius = placement.placement === 'above' ? '8px 8px 0 0' : '0 8px 8px 8px';

        let left = wrapperRect.left - offsetX;
        const widthNow = calendar.offsetWidth || calendarWidth;

        // Prevent overflow right
        if (wrapperRect.left + widthNow > window.innerWidth) {
            left = window.innerWidth - widthNow - 10 - offsetX;
        }

        // Prevent overflow left
        if (left + offsetX < 0) {
            left = 10 - offsetX;
        }

        calendar.style.top = (placement.top - offsetY) + 'px';
        calendar.style.left = left + 'px';
    }

    renderCalendar() {
        const calendar = this.shadowRoot.querySelector('.datepicker-calendar');
        const strings = this.localeStrings;
        const year = this._currentMonth.getFullYear();
        const month = this._currentMonth.getMonth();

        // Build days
        const firstDay = new Date(year, month, 1);
        const lastDay = new Date(year, month + 1, 0);
        const startDay = firstDay.getDay(); // 0 = Sunday
        const daysInMonth = lastDay.getDate();

        const today = new Date();
        today.setHours(0, 0, 0, 0);

        const selectedDate = this._value ? this.parseDate(this._value) : null;
        const minDate = this.getAttribute('min') ? this.parseDate(this.getAttribute('min')) : null;
        const maxDate = this.getAttribute('max') ? this.parseDate(this.getAttribute('max')) : null;

        let daysHtml = '';

        // Previous month days
        const prevMonthDays = startDay;
        const prevMonth = new Date(year, month, 0);
        for (let i = prevMonthDays - 1; i >= 0; i--) {
            const day = prevMonth.getDate() - i;
            daysHtml += `<button class="datepicker-day other-month" data-date="${year}-${month}-${day}">${day}</button>`;
        }

        // Current month days
        for (let day = 1; day <= daysInMonth; day++) {
            const date = new Date(year, month, day);
            let classes = ['datepicker-day'];

            if (date.getTime() === today.getTime()) {
                classes.push('today');
            }

            if (selectedDate && date.getTime() === selectedDate.getTime()) {
                classes.push('selected');
            }

            if ((minDate && date < minDate) || (maxDate && date > maxDate)) {
                classes.push('disabled');
            }

            const dateStr = `${year}-${String(month + 1).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
            daysHtml += `<button class="${classes.join(' ')}" data-date="${dateStr}">${day}</button>`;
        }

        // Next month days
        const totalCells = Math.ceil((prevMonthDays + daysInMonth) / 7) * 7;
        const nextMonthDays = totalCells - prevMonthDays - daysInMonth;
        for (let day = 1; day <= nextMonthDays; day++) {
            daysHtml += `<button class="datepicker-day other-month" data-date="${year}-${month + 2}-${day}">${day}</button>`;
        }

        calendar.innerHTML = `
            <div class="datepicker-header">
                <button class="datepicker-nav" data-action="prev-month"></button>
                <span class="datepicker-title">${strings.months[month]} ${year}</span>
                <button class="datepicker-nav" data-action="next-month"></button>
            </div>
            <div class="datepicker-weekdays">
                ${strings.days.map(d => `<span class="datepicker-weekday">${d}</span>`).join('')}
            </div>
            <div class="datepicker-days">
                ${daysHtml}
            </div>
            <div class="datepicker-footer">
                <button class="datepicker-btn" data-action="today">${strings.today}</button>
                <button class="datepicker-btn" data-action="clear">${strings.clear}</button>
            </div>
        `;

        // Event listeners for calendar
        calendar.querySelectorAll('.datepicker-day:not(.disabled)').forEach(btn => {
            btn.addEventListener('click', (e) => {
                this.selectDate(e.target.dataset.date);
            });
        });

        calendar.querySelector('[data-action="prev-month"]').addEventListener('click', () => {
            this._currentMonth.setMonth(this._currentMonth.getMonth() - 1);
            this.renderCalendar();
        });

        calendar.querySelector('[data-action="next-month"]').addEventListener('click', () => {
            this._currentMonth.setMonth(this._currentMonth.getMonth() + 1);
            this.renderCalendar();
        });

        calendar.querySelector('[data-action="today"]').addEventListener('click', () => {
            const today = new Date();
            this.selectDate(`${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`);
        });

        calendar.querySelector('[data-action="clear"]').addEventListener('click', () => {
            this.selectDate('');
        });

        // A month with five weeks is shorter than one with six: keep the calendar inside the visible area after navigating.
        if (this._isOpen) {
            this._positionCalendar(calendar);
        }
    }

    selectDate(dateStr) {
        // Een eerder gemelde ongeldige invoer is hiermee hersteld.
        this._meldingHersteld();
        this._value = dateStr;
        this.setAttribute('value', dateStr);
        this.updateDisplay();
        this.close();
        this._syncFormValue();

        // Update hidden input
        const hidden = this.shadowRoot.querySelector('input[type="hidden"]');
        hidden.value = this._submitValue();

        // Dispatch change event
        this.dispatchEvent(new CustomEvent('change', {
            detail: { value: dateStr },
            bubbles: true,
            composed: true
        }));
    }

    parseInputValue(inputValue) {
        if (!inputValue) {
            this.selectDate('');
            return;
        }

        // Shorthand as the old formval_nl.js accepted it (dd-mm-yyyy formats):
        // "5" -> 05-<this month>-<this year>, "0101" -> 01-01-<this year>,
        // "010126" -> 01-01-2026, "01012026" -> 01-01-2026; spaces as separators.
        inputValue = String(inputValue).trim().replace(/\s+/g, '-');
        if (this._format !== 'yyyy-mm-dd' && this._format !== 'mm-dd-yyyy') {
            const now = new Date();
            const mm = String(now.getMonth() + 1).padStart(2, '0');
            if (/^\d{1,2}$/.test(inputValue)) {
                inputValue = `${inputValue}-${mm}-${now.getFullYear()}`;
            } else if (/^\d{4}$/.test(inputValue)) {
                inputValue = `${inputValue.slice(0, 2)}-${inputValue.slice(2)}-${now.getFullYear()}`;
            } else if (/^\d{6}$/.test(inputValue) || /^\d{8}$/.test(inputValue)) {
                inputValue = `${inputValue.slice(0, 2)}-${inputValue.slice(2, 4)}-${inputValue.slice(4)}`;
            }
        }

        // Try to parse the input value based on format
        let date = null;
        const parts = inputValue.split(/[-/.]/);
        const currentYear = new Date().getFullYear();
        const input = this.shadowRoot?.querySelector('.datepicker-input');
        const reject = (message) => {
            // Old form named the problem ("ongeldige dag 32"); keep the typed text so it can be fixed
            // In een formulier: een regel in het foutvlak van de validatie (formval_nl.js), geen browserballon.
            if (typeof window.form_field_melding === 'function' && window.form_field_melding(this, message)) return;
            if (input && typeof input.setCustomValidity === 'function') {
                input.setCustomValidity(message);
                input.reportValidity?.();
                setTimeout(() => input.setCustomValidity(''), 2500);
            }
        };

        // Handle partial date (day-month only, no year) - auto-add current year
        if (parts.length === 2) {
            let day, month;

            switch (this._format) {
                case 'mm-dd-yyyy':
                    month = parseInt(parts[0], 10);
                    day = parseInt(parts[1], 10);
                    break;
                default: // dd-mm-yyyy and yyyy-mm-dd (partial makes less sense for yyyy-mm-dd)
                    day = parseInt(parts[0], 10);
                    month = parseInt(parts[1], 10);
                    break;
            }

            if (day >= 1 && day <= 31 && month >= 1 && month <= 12) {
                date = new Date(currentYear, month - 1, day);
                if (!isNaN(date.getTime()) && date.getDate() === day) {
                    const dateStr = `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
                    this.selectDate(dateStr);
                    return;
                }
            }
            reject(month < 1 || month > 12 ? `Ongeldige maand ${month}` : `Ongeldige dag ${day}`);
            return;
        }

        if (parts.length === 3) {
            let day, month, year;

            switch (this._format) {
                case 'mm-dd-yyyy':
                    month = parseInt(parts[0], 10);
                    day = parseInt(parts[1], 10);
                    year = parseInt(parts[2], 10);
                    break;
                case 'yyyy-mm-dd':
                    year = parseInt(parts[0], 10);
                    month = parseInt(parts[1], 10);
                    day = parseInt(parts[2], 10);
                    break;
                default: // dd-mm-yyyy
                    day = parseInt(parts[0], 10);
                    month = parseInt(parts[1], 10);
                    year = parseInt(parts[2], 10);
                    break;
            }

            // Smart year expansion (matching formval_nl.js logic)
            // Years 0-40 become 2000-2040, years 41-99 become 1941-1999
            if (year <= 40) {
                year += 2000;
            } else if (year < 100) {
                year += 1900;
            } else if (year < 1000) {
                year += 1000;
            }

            if (!(month >= 1 && month <= 12)) { reject(`Ongeldige maand ${month}`); return; }
            if (!(day >= 1 && day <= 31)) { reject(`Ongeldige dag ${day}`); return; }
            if (!(year >= 1900 && year <= 2100)) { reject(`Ongeldig jaar ${year}`); return; }
            date = new Date(year, month - 1, day);
            if (!isNaN(date.getTime()) && date.getDate() === day) {
                const dateStr = `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
                this.selectDate(dateStr);
            } else {
                reject(`Ongeldige dag ${day} voor maand ${month}`);
            }
            return;
        }
        reject('Ongeldige datum (dd-mm-jjjj)');
    }

    parseDate(dateStr) {
        if (!dateStr) return null;
        const parts = dateStr.split('-');
        if (parts.length === 3) {
            // Detect format: if first part is 4 digits, it's YYYY-MM-DD, otherwise DD-MM-YYYY
            if (parts[0].length === 4) {
                // YYYY-MM-DD format
                return new Date(parseInt(parts[0]), parseInt(parts[1]) - 1, parseInt(parts[2]));
            } else {
                // DD-MM-YYYY format
                return new Date(parseInt(parts[2]), parseInt(parts[1]) - 1, parseInt(parts[0]));
            }
        }
        return null;
    }

    updateDisplay() {
        const input = this.shadowRoot.querySelector('.datepicker-input');
        const hidden = this.shadowRoot.querySelector('input[type="hidden"]');

        if (!input) return;

        if (this._value) {
            const date = this.parseDate(this._value);
            if (date) {
                const day = String(date.getDate()).padStart(2, '0');
                const month = String(date.getMonth() + 1).padStart(2, '0');
                const year = date.getFullYear();

                switch (this._format) {
                    case 'mm-dd-yyyy':
                        input.value = `${month}-${day}-${year}`;
                        break;
                    case 'yyyy-mm-dd':
                        input.value = `${year}-${month}-${day}`;
                        break;
                    default: // dd-mm-yyyy
                        input.value = `${day}-${month}-${year}`;
                        break;
                }
            }
        } else {
            input.value = '';
        }

        if (hidden) {
            hidden.value = this._submitValue();
        }
    }

    updateInputState() {
        const input = this.shadowRoot.querySelector('.datepicker-input');
        if (input) {
            input.disabled = this.hasAttribute('disabled');
            input.readOnly = this.hasAttribute('readonly');
        }
    }
}

// Register the component
customElements.define('lib-datepicker', LibDatepicker);

} // end guard
