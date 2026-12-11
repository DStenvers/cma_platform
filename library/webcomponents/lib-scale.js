/**
 * lib-scale Web Component (No Shadow DOM)
 *
 * A rating scale shown as dots on a pill-shaped track: the chosen dot becomes a
 * knob, the track fills up to it, and (optionally) the description of the chosen
 * step is shown below the track. Replaces the jQuery plugin radiosToSlider.
 *
 * Under the hood every step is a real <input type="radio"> with the component's
 * name, so the control works in any form exactly like a plain radio group:
 * native submit, FormData, jQuery serialize(), "required" checks on the radios
 * (data-required) and scripts that set `radio.checked` directly. The visual
 * state (knob, fill, description) is pure CSS on :checked, so a value set by a
 * script without a change event is shown at once, and nothing is measured:
 * the scale also works inside a collapsed section.
 *
 * Three ways to fill it:
 *
 *   1. Options as children (description = the option text, label = its label):
 *        <lib-scale name="score" value="3" required>
 *            <option value="0" label="?">Niet gezien</option>
 *            <option value="1">Ver onder het niveau</option>
 *            ...
 *        </lib-scale>
 *   2. The `options` attribute: "value:label|value:label" (no descriptions).
 *   3. Existing radio + label pairs (progressive enhancement of old markup):
 *        <lib-scale><input type="radio" name="q1" id="q1_1" value="1"><label for="q1_1">1</label>...</lib-scale>
 *      Attributes on the inputs (data-required, data-* ...) and classes/titles on
 *      the labels are kept. A label's title is used as its description.
 *   A server can also render the finished markup (see lib_ScaleHtml() in a
 *   consumer, or the structure below); the component then only takes care of
 *   the column count.
 *
 * Rendered structure:
 *   <lib-scale>
 *     <div class="lib-scale__track" style="--lib-scale-count:N">
 *       <span class="lib-scale__step">
 *         <input type="radio" class="lib-scale__input" ...>
 *         <label class="lib-scale__dot" for="...">1</label>
 *         <span class="lib-scale__text">description</span>
 *       </span> ...
 *     </div>
 *   </lib-scale>
 *
 * Attributes:
 *   - name:        Field name of the radios (options / `options` modes)
 *   - value:       Initially chosen value
 *   - options:     "value:label|value:label" (mode 2)
 *   - required:    The radios get data-required="Y" (form_valid: choose one)
 *   - readonly:    Visible, not changeable (the value is still submitted)
 *   - disabled:    Not changeable and not submitted
 *   - descriptions: "false" hides the description line
 *
 * A step (<span class="lib-scale__step">) with the `hidden` attribute is part of
 * the scale but not shown and takes no column: a script can still choose it.
 *
 * Properties:
 *   - value (string): get/set the chosen value ('' = none)
 *   - inputs (Array<HTMLInputElement>): the radios
 *
 * Events: the radios' own native `change` and `input` events bubble out of the
 *   component (e.target is the radio).
 *
 * CSS custom properties (set them on lib-scale or an ancestor):
 *   --lib-scale-step (44px), --lib-scale-height (32px), --lib-scale-track,
 *   --lib-scale-fill, --lib-scale-knob, --lib-scale-color, --lib-scale-knob-color,
 *   --lib-scale-text-color, --lib-scale-font-size
 */
if (!customElements.get('lib-scale')) {

let libScaleCounter = 0;

class LibScale extends HTMLElement {
    static get observedAttributes() {
        return ['value', 'readonly', 'disabled', 'required'];
    }

    constructor() {
        super();
        this._built = false;
        this._observer = null;
        this._onClick = this._onClick.bind(this);
        this._onKeydown = this._onKeydown.bind(this);
    }

    connectedCallback() {
        // While the page is still being parsed the children (options, radios) are not there yet when the element is
        // connected (the script is loaded before the element): build when the document has been parsed.
        if (!this._built && document.readyState === 'loading' && !this.querySelector(':scope > .lib-scale__track')) {
            if (!this._waitForDom) {
                this._waitForDom = true;
                document.addEventListener('DOMContentLoaded', () => { if (this.isConnected) this.connectedCallback(); }, { once: true });
            }
            return;
        }
        if (!this._built) {
            this._build();
            this._built = true;
        }
        this._applyState();
        this.addEventListener('click', this._onClick, true);
        this.addEventListener('keydown', this._onKeydown, true);
        // Steps that a page script removes (or adds) later: keep the column count right.
        if (!this._observer && typeof MutationObserver !== 'undefined') {
            this._observer = new MutationObserver(() => this._updateCount());
            const track = this.querySelector('.lib-scale__track');
            if (track) this._observer.observe(track, { childList: true, subtree: true });
        }
    }

    disconnectedCallback() {
        this.removeEventListener('click', this._onClick, true);
        this.removeEventListener('keydown', this._onKeydown, true);
        if (this._observer) {
            this._observer.disconnect();
            this._observer = null;
        }
    }

    attributeChangedCallback(name, oldValue, newValue) {
        if (oldValue === newValue || !this._built) return;
        if (name === 'value') {
            this._check(newValue);
        } else {
            this._applyState();
        }
    }

    // ------------------------------------------------------------------
    // Public API
    // ------------------------------------------------------------------

    get inputs() {
        return Array.from(this.querySelectorAll('input[type="radio"]'));
    }

    get value() {
        const r = this.inputs.find((i) => i.checked);
        return r ? r.value : '';
    }

    set value(v) {
        this._check(v == null ? '' : String(v));
    }

    get readonly() { return this.hasAttribute('readonly'); }
    get disabled() { return this.hasAttribute('disabled'); }

    // ------------------------------------------------------------------
    // Static helpers
    // ------------------------------------------------------------------

    /** An attribute value for a selector between double quotes. */
    static escapeAttr(v) {
        return (window.CSS && CSS.escape) ? CSS.escape(v) : String(v).replace(/["\\]/g, '\\$&');
    }

    /** "value:label|value:label" -> [{value,label}]. A segment without ":" is value and label. */
    static parseOptions(spec) {
        if (!spec) return [];
        return spec.split('|').map((seg) => {
            const idx = seg.indexOf(':');
            if (idx === -1) {
                const v = seg.trim();
                return { value: v, label: v, text: '' };
            }
            return { value: seg.slice(0, idx).trim(), label: seg.slice(idx + 1).trim(), text: '' };
        }).filter((o) => o.value !== '' || o.label !== '');
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    _build() {
        // Already rendered (by the server, or a previous connect).
        if (this.querySelector(':scope > .lib-scale__track')) {
            this._updateCount();
            return;
        }
        const name = this.getAttribute('name') || '';
        const value = this.getAttribute('value');
        const prefix = (this.id || 'lib-scale-' + (++libScaleCounter)) + '_';
        const track = document.createElement('div');
        track.className = 'lib-scale__track';

        const optionEls = Array.from(this.querySelectorAll(':scope > option'));
        const radios = Array.from(this.querySelectorAll('input[type="radio"]'));
        if (optionEls.length || this.hasAttribute('options')) {
            const opts = optionEls.length
                ? optionEls.map((o) => ({
                    value: o.value,
                    label: o.getAttribute('label') || o.value,
                    text: (o.textContent || '').trim(),
                    title: o.getAttribute('title') || '',
                    cls: o.className || '',
                }))
                : LibScale.parseOptions(this.getAttribute('options'));
            opts.forEach((o, i) => {
                const input = document.createElement('input');
                input.type = 'radio';
                input.name = name;
                input.id = prefix + i;
                input.value = o.value;
                if (value != null && value === o.value) input.checked = true;
                const dot = document.createElement('label');
                dot.htmlFor = input.id;
                dot.textContent = o.label;
                if (o.cls) dot.className = o.cls;
                if (o.title || o.text) dot.title = o.title || o.text;
                track.appendChild(this._step(input, dot, o.text));
            });
            optionEls.forEach((o) => o.remove());
        } else if (radios.length) {
            // Progressive enhancement: pair every radio with its label (label[for=id], or the next sibling label).
            radios.forEach((input) => {
                let dot = input.id ? this.querySelector(`label[for="${LibScale.escapeAttr(input.id)}"]`) : null;
                if (!dot && input.nextElementSibling && input.nextElementSibling.tagName === 'LABEL') dot = input.nextElementSibling;
                if (!dot) {
                    dot = document.createElement('label');
                    dot.textContent = input.value;
                }
                if (!input.id) input.id = prefix + track.children.length;
                dot.htmlFor = input.id;
                track.appendChild(this._step(input, dot, dot.getAttribute('title') || ''));
            });
            // What is left (wrappers such as div.docent_nvt, line breaks): not part of the scale any more.
            Array.from(this.childNodes).forEach((n) => { if (n !== track) n.remove(); });
            if (value != null) this._checkIn(track, value);
        }
        this.appendChild(track);
        this._updateCount();
    }

    _step(input, dot, text) {
        const step = document.createElement('span');
        step.className = 'lib-scale__step';
        input.classList.add('lib-scale__input');
        dot.classList.add('lib-scale__dot');
        step.appendChild(input);
        step.appendChild(dot);
        if (text) {
            const t = document.createElement('span');
            t.className = 'lib-scale__text';
            t.textContent = text;
            step.appendChild(t);
        }
        return step;
    }

    _updateCount() {
        const track = this.querySelector('.lib-scale__track');
        if (!track) return;
        // Hidden steps (a choice a script can make, such as "not applicable") take no column.
        const n = track.querySelectorAll('.lib-scale__step:not([hidden]) .lib-scale__dot').length;
        if (track.style.getPropertyValue('--lib-scale-count') !== String(n)) {
            track.style.setProperty('--lib-scale-count', String(n));
        }
    }

    _applyState() {
        const required = this.hasAttribute('required');
        const locked = this.readonly || this.disabled;
        this.inputs.forEach((i) => {
            if (required) i.setAttribute('data-required', 'Y');
            if (this.disabled) i.disabled = true;
            // Out of the tab order when it cannot be changed; restored otherwise.
            if (locked) {
                i.tabIndex = -1;
            } else if (i.tabIndex === -1 && !i.hasAttribute('readonly')) {
                i.removeAttribute('tabindex');
            }
        });
        if (this.hasAttribute('descriptions') && this.getAttribute('descriptions') === 'false') {
            this.classList.add('lib-scale--no-text');
        }
    }

    _check(value) {
        const track = this.querySelector('.lib-scale__track');
        if (track) this._checkIn(track, value);
    }

    _checkIn(root, value) {
        root.querySelectorAll('input[type="radio"]').forEach((i) => { i.checked = value !== '' && i.value === value; });
    }

    /** Readonly also when a page script made the radios readonly (input[readonly]): a radio ignores that attribute itself. */
    _locked() {
        return this.readonly || this.disabled || !!this.querySelector('input[type="radio"][readonly]');
    }

    _onClick(e) {
        if (this._locked() && e.target.closest && e.target.closest('.lib-scale__step')) {
            e.preventDefault();
            e.stopPropagation();
        }
    }

    _onKeydown(e) {
        if (this._locked() && ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', ' ', 'Home', 'End'].includes(e.key)) {
            e.preventDefault();
        }
    }
}

customElements.define('lib-scale', LibScale);
window.LibScale = LibScale;

}
