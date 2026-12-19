/**
 * lib-switch Web Component (No Shadow DOM)
 *
 * A toggle switch component for boolean values matching the CMA detail form style.
 * Uses shared CSS classes for styling (see lib-components.css).
 *
 * Usage:
 *   <lib-switch name="fieldName" checked></lib-switch>
 *   <lib-switch name="active" disabled></lib-switch>
 *   <lib-switch name="enabled" value="J"></lib-switch>
 *   <lib-switch name="field" labels="on:off"></lib-switch>
 *   <lib-switch name="lid" value="Ja" value-off="Nee" labels="Ja:Nee" show-labels required unanswered></lib-switch>
 *
 * Attributes:
 *   - name: Field name for form submission
 *   - checked: Boolean state (presence = true)
 *   - disabled: Prevent interaction
 *   - value: Value when checked (default: "J")
 *   - value-off: Value when not checked (default: "N")
 *   - labels: Custom labels as "on:off" (default: "Ja:Nee")
 *   - show-labels: Show the current label inside the switch; --lib-switch-width sets the width (default 52px)
 *   - unanswered: No answer yet: the thumb is in the middle between both labels and nothing is submitted. A click on the
 *     left half answers "off", on the right half "on"; after that it is an ordinary switch
 *   - required: With unanswered: form_valid() (formval_nl.js) reports "… is niet geselecteerd"
 *   - data-field: Field name for inline editing (same as name if not set)
 *
 * Events:
 *   - change: Fired when value changes, detail: { checked: boolean, value: string, field: string }
 */
// Guard against double registration
if (!customElements.get('lib-switch')) {

class LibSwitch extends HTMLElement {
    static get observedAttributes() {
        return ['checked', 'disabled', 'readonly', 'name', 'value', 'value-off', 'labels', 'unanswered'];
    }

    static formAssociated = true;

    /** Het formulier waar het veld bij hoort (zoals bij een <input>); de validatie (formval_nl.js) zoekt daarmee de naam en het vlak. */
    get form() { return (this._internals && this._internals.form) || this.closest('form'); }

    constructor() {
        super();
        this._checked = false;
        this._rendered = false;
        this._internals = this.attachInternals ? this.attachInternals() : null;
        // A click on its <label> (<label><lib-switch></lib-switch> Tekst</label>, or <label for>) reaches the element
        // itself: toggle as a checkbox does. A click on the switch stops at the switch (see render()), so never twice.
        this.addEventListener('click', (e) => {
            if (e.target !== this) return;
            if (!this.unanswered) this.toggle();   // a click on the text does not choose an answer, it only moves the focus
            const switchEl = this.querySelector('.lib-switch');
            if (switchEl && !this.disabled && !this.readonly) switchEl.focus();
        });
    }

    connectedCallback() {
        this._checked = this.hasAttribute('checked');
        if (!this._rendered) {
            this.render();
            this._rendered = true;
        }
        this.updateFormValue();
    }

    attributeChangedCallback(name, oldValue, newValue) {
        if (name === 'checked') this._checked = newValue !== null;
        if (name !== 'disabled' && name !== 'readonly') this.updateFormValue();
        if (oldValue !== newValue && this._rendered) {
            this.updateClasses();
        }
    }

    get checked() {
        return this._checked;
    }

    set checked(val) {
        const wasChecked = this._checked;
        this._checked = !!val;
        if (val) {
            this.setAttribute('checked', '');
        } else {
            this.removeAttribute('checked');
        }
        this.updateFormValue();
        // Only update classes if state actually changed
        if (wasChecked !== this._checked && this._rendered) {
            // Disable animation for programmatic changes
            this._setNoAnimate(true);
            this.updateClasses();
            // Re-enable animation after a frame (for future user clicks)
            requestAnimationFrame(() => {
                this._setNoAnimate(false);
            });
        }
    }

    // Helper to toggle animation class
    _setNoAnimate(disable) {
        const switchEl = this.querySelector('.lib-switch');
        if (switchEl) {
            switchEl.classList.toggle('lib-switch--no-animate', disable);
        }
    }

    get name() {
        return this.getAttribute('name') || '';
    }

    get field() {
        return this.getAttribute('data-field') || this.name;
    }

    get value() {
        return this.getAttribute('value') || 'J';
    }

    /** The value when the switch is off. */
    get valueOff() {
        return this.hasAttribute('value-off') ? this.getAttribute('value-off') : 'N';
    }

    /** No answer yet (attribute unanswered, see above). */
    get unanswered() {
        return this.hasAttribute('unanswered');
    }

    set unanswered(val) {
        this.toggleAttribute('unanswered', !!val);
    }

    /** What the form submits: value, value-off, or '' without an answer. */
    get answer() {
        return this.unanswered ? '' : (this._checked ? this.value : this.valueOff);
    }

    /** Only for a required switch: form_valid_field() (formval_nl.js) checks a field that has a type. */
    get type() {
        return this.hasAttribute('required') ? 'lib-switch' : undefined;
    }

    focus(options) {
        const switchEl = this.querySelector('.lib-switch');
        if (switchEl) switchEl.focus(options);
    }

    /** Disabled by a <fieldset disabled> around it. */
    formDisabledCallback(disabled) {
        this._formDisabled = disabled;
        if (this._rendered) this.updateClasses();
    }

    /** Disabled, also through the fieldset around it. */
    get isDisabled() {
        return this.disabled || !!this._formDisabled;
    }

    get disabled() {
        return this.hasAttribute('disabled');
    }

    get readonly() {
        return this.hasAttribute('readonly');
    }

    set disabled(val) {
        if (val) {
            this.setAttribute('disabled', '');
        } else {
            this.removeAttribute('disabled');
        }
        if (this._rendered) {
            this.updateClasses();
        }
    }

    get labels() {
        const labelsAttr = this.getAttribute('labels') || 'Ja:Nee';
        const parts = labelsAttr.split(':');
        return {
            on: parts[0] || 'Ja',
            off: parts[1] || 'Nee'
        };
    }

    updateFormValue() {
        if (this._internals && typeof this._internals.setFormValue === 'function') {
            this._internals.setFormValue(this.unanswered ? null : this.answer);
        }
    }

    toggle() {
        this.choose(!this._checked);
    }

    /** The user chooses on (true) or off (false); also the first answer of an unanswered switch. */
    choose(on) {
        if (this.isDisabled || this.readonly || (!this.unanswered && this._checked === !!on)) return;
        this.unanswered = false;
        this.checked = on;
        this.dispatchEvent(new CustomEvent('change', {
            bubbles: true,
            detail: {
                checked: this._checked,
                value: this.answer,
                field: this.field
            }
        }));
    }

    // For external saving state indication
    setSaving(saving) {
        const switchEl = this.querySelector('.lib-switch');
        if (switchEl) {
            switchEl.classList.toggle('lib-switch--saving', saving);
        }
    }

    updateClasses() {
        const switchEl = this.querySelector('.lib-switch');
        if (!switchEl) return;

        const unanswered = this.unanswered;
        const checked = this._checked && !unanswered;
        const disabled = this.isDisabled;
        const readonly = this.readonly;
        const { on, off } = this.labels;

        // Update switch classes
        switchEl.classList.toggle('lib-switch--unanswered', unanswered);
        switchEl.setAttribute('data-on', on);
        switchEl.setAttribute('data-off', off);
        switchEl.classList.toggle('lib-switch--checked', checked);
        switchEl.classList.toggle('lib-switch--disabled', disabled);
        switchEl.classList.toggle('lib-switch--readonly', readonly);
        switchEl.setAttribute('aria-checked', String(checked));
        switchEl.setAttribute('aria-label', unanswered ? `${off} / ${on}` : (checked ? on : off));
        switchEl.setAttribute('aria-readonly', String(readonly));
        switchEl.setAttribute('tabindex', (disabled || readonly) ? '-1' : '0');
    }

    render() {
        this.innerHTML = `
            <span class="lib-switch" role="switch">
                <span class="lib-switch__track"></span>
                <span class="lib-switch__thumb"></span>
            </span>
        `;
        this.updateClasses();

        // Add event listeners
        const switchEl = this.querySelector('.lib-switch');
        if (switchEl) {
            switchEl.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                if (!this.unanswered) { this.toggle(); return; }
                const box = switchEl.getBoundingClientRect();
                this.choose(e.clientX >= box.left + box.width / 2);
            });
            switchEl.addEventListener('keydown', (e) => {
                if (e.key === ' ' || e.key === 'Enter') {
                    e.preventDefault();
                    if (this.unanswered) this.choose(true); else this.toggle();
                } else if (e.key === 'ArrowRight' || e.key === 'ArrowUp') {
                    // Arrow right/up = check (on)
                    e.preventDefault();
                    this.choose(true);
                } else if (e.key === 'ArrowLeft' || e.key === 'ArrowDown') {
                    // Arrow left/down = uncheck (off)
                    e.preventDefault();
                    this.choose(false);
                }
            });
        }
    }
}

// Register the component
customElements.define('lib-switch', LibSwitch);

} // end guard
