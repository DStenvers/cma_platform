/**
 * lib-dialog Web Component
 *
 * A unified modal dialog component supporting both declarative and programmatic usage.
 *
 * Declarative Usage (with slots):
 *   <lib-dialog id="myDialog" heading="Dialog Title">
 *       <p>Dialog content goes here</p>
 *       <div slot="footer">
 *           <button onclick="document.getElementById('myDialog').close()">Cancel</button>
 *           <button class="btn-primary">OK</button>
 *       </div>
 *   </lib-dialog>
 *
 * Programmatic Usage (static methods):
 *   // Alert - single button, returns Promise<void>
 *   await LibDialog.alert('Operation completed', { title: 'Success', type: 'success' });
 *
 *   // Confirm - two buttons, returns Promise<boolean>
 *   const confirmed = await LibDialog.confirm('Dit record verwijderen?', { type: 'danger', confirmText: 'Verwijderen' });
 *
 *   // Prompt - input field, returns Promise<string|null>
 *   const name = await LibDialog.prompt('What is your name?', { title: 'Name', defaultValue: 'John' });
 *   if (name !== null) { console.log('Hello', name); }
 *
 *   // Choice - een vraag met meer dan twee knoppen, returns Promise<waarde|null> (null = gesloten met X/Escape)
 *   const keuze = await LibDialog.choice('Wat wil je wijzigen?', { buttons: [
 *       { label: 'Annuleren', value: null, cancel: true }, { label: 'Alleen deze', value: 'deze' },
 *       { label: 'Deze en volgende', value: 'alle', primary: true } ] });
 *
 * Global functions (backward compatibility):
 *   libAlert(message, options)   - Same as LibDialog.alert()
 *   libConfirm(message, options) - Same as LibDialog.confirm()
 *   libPrompt(message, options)  - Same as LibDialog.prompt()
 *   libChoice(message, options)  - Same as LibDialog.choice()
 *
 * Attributes:
 *   - heading: Dialog header title (preferred; 'title' also works for backward compat but causes browser tooltip)
 *   - type: "info" | "warning" | "danger" | "success" (affects icon and button colors)
 *   - width / height: an explicit box in any CSS length ("80%", "900px", "80vh").
 *           Overrides `size`, which is only a named preset. A height is a box to
 *           fill, not a ceiling, so content that sizes itself to its container
 *           (a map) has something to size against.
 *   - size: "small" | "medium" | "large" | "xlarge" | "auto" | "fullscreen" (default: medium)
 *           xlarge is for content that has to be looked at rather than read — a
 *           map, a gallery, a wide table. It takes a fixed 80vw x 90vh and keeps
 *           its footer, which is what separates it from fullscreen.
 *   - closable: If "false", hides close button AND disables Escape/backdrop close (default: true)
 *   - stack: "true" | "false" - overrides LibDialog.stack for this dialog (see Stacking)
 *
 * Stacking:
 *   Opening a dialog while another one is open puts it on top. With LibDialog.stack = true (default: false) the
 *   dialog underneath stays recognisable: every dialog above the first is shifted LibDialog.stackOffset px
 *   (default 24) down and LibDialog.stackOffsetX px (default: the same as stackOffset) to the right per level, so
 *   the edge and title bar of the one below remain visible, and its own backdrop is lighter so the dialogs below
 *   are dimmed instead of blacked out. Straight down by half a title bar: stackOffset = 16, stackOffsetX = 0.
 *   Escape, Enter and a click
 *   next to the dialog always act on the top dialog only, with or without stacking.
 *
 * Keys: Escape closes unconfirmed (unless closable="false"). Enter confirms and closes; with the focus in a <form> in the dialog it
 *   submits that form instead (requestSubmit: validation and the submit handler run). An Enter a control handled itself
 *   (preventDefault, e.g. lib-combo picking an option) or in a textarea or on a button leaves the dialog alone.
 *
 * Styling from outside (::part): content (the box), header (the title bar), title (the heading text), body, footer.
 *   A site can match its other windows with e.g. lib-dialog::part(header) { padding: 4px 8px; }.
 *
 * Events:
 *   - dialog-open: Fired when dialog opens
 *   - dialog-close: Fired when dialog closes (detail: { confirmed: boolean })
 */

// Guard against double declaration when script is loaded multiple times
if (!customElements.get('lib-dialog')) {

/**
 * Get the top window body element for rendering overlays.
 * When inside an iframe (e.g. sidepanel), this returns top.document.body
 * so dialogs cover the entire screen instead of just the iframe.
 */
function _getTopBody() {
    try {
        if (window.self !== window.top && top.document && top.document.body
            // Only hoist when the TOP window can actually upgrade a <lib-dialog>.
            // customElements is per-window: creating the element in a document whose
            // registry lacks lib-dialog yields a plain unknown element, and the very
            // next call — dialog.open() — throws "open is not a function". A top
            // frame that never loaded this component (a bare frameset/wrapper page)
            // is exactly that case, so render inside our own document instead.
            && top.customElements && top.customElements.get('lib-dialog')) {
            return top.document.body;
        }
    } catch (e) { /* cross-origin iframe - fall back to current document */ }
    return document.body;
}

class LibDialog extends HTMLElement {
    static get observedAttributes() {
        return ['heading', 'title', 'type', 'size', 'width', 'height', 'max-height', 'maximizable', 'no-maximize', 'maximized']; // 'heading' preferred, 'title' for backward compat
    }

    constructor() {
        super();
        this.attachShadow({ mode: 'open' });
        this._isOpen = false;
        this._resolvePromise = null;
    }

    connectedCallback() {
        // Adopt shared styles if available
        // Wrapped in try-catch: when dialog is rendered in top window from an iframe,
        // constructed stylesheets can't be shared across documents (NotAllowedError)
        if (typeof LibSharedStyles !== 'undefined' && LibSharedStyles.isSupported()) {
            try {
                LibSharedStyles.adopt(this.shadowRoot, 'base', 'button', 'input', 'animation');
            } catch (e) { /* cross-document stylesheet sharing not allowed - inline styles suffice */ }
        }

        this.render();
        this._applyBox();
        this._bindEvents();
    }

    /**
     * The width / height attributes: an explicit box, in any CSS length the
     * browser understands ("80%", "900px", "80vh"). Percentages resolve against
     * the backdrop, which is fixed to the viewport.
     *
     * They are written as custom properties on the host rather than onto the
     * content element, because that element lives in the shadow root where a
     * consumer cannot reach it — the same properties a stylesheet may already
     * be setting, so one mechanism covers both and the attribute wins by being
     * inline. Absent attributes clear only what this method set; a value coming
     * from a stylesheet stays.
     */
    _applyBox() {
        const box = { '--lib-dialog-max-width': this.getAttribute('width') };
        const height = this.getAttribute('height');
        // A height is a box to fill, not just a ceiling: content that sizes
        // itself to its container needs something to size against.
        box['--lib-dialog-height'] = height;
        // max-height: alleen een plafond (de inhoud bepaalt de hoogte, daarboven scrollt hij); height wint.
        box['--lib-dialog-max-height'] = height || this.getAttribute('max-height');
        for (const [prop, value] of Object.entries(box)) {
            if (value) {
                this.style.setProperty(prop, value);
            } else {
                this.style.removeProperty(prop);
            }
        }
    }

    disconnectedCallback() {
        if (this._keydownHandler && this._keydownDoc) {
            this._keydownDoc.removeEventListener('keydown', this._keydownHandler);
            this._keydownHandler = null;
            this._keydownDoc = null;
        }
    }

    attributeChangedCallback(name, oldValue, newValue) {
        if (oldValue !== newValue && this.shadowRoot && this.shadowRoot.querySelector('.dialog-content')) {
            if (name === 'heading' || name === 'title') {
                const titleEl = this.shadowRoot.querySelector('.dialog-title-text');
                if (titleEl) {
                    // Prefer heading over title
                    const heading = this.getAttribute('heading') || this.getAttribute('title') || '';
                    titleEl.textContent = heading;
                }
            } else if (name === 'type') {
                this._updateType(newValue);
            } else if (name === 'width' || name === 'height' || name === 'max-height') {
                this._applyBox();
            }
        }
    }

    get isOpen() {
        return this._isOpen;
    }

    get isClosable() {
        return this.getAttribute('closable') !== 'false';
    }

    get isMaximized() {
        return this.hasAttribute('maximized');
    }

    /**
     * Maximize the dialog to near-fullscreen
     */
    maximize() {
        if (this.hasAttribute('no-maximize')) return;
        this.setAttribute('maximized', '');
        this._resetDragPosition();
        this._updateMaximizeButton(true);
    }

    /**
     * Restore the dialog to its original size
     */
    restore() {
        this.removeAttribute('maximized');
        this._resetDragPosition();
        this._updateMaximizeButton(false);
    }

    _updateMaximizeButton(maximized) {
        const btn = this.shadowRoot.querySelector('.dialog-maximize');
        if (!btn) return;
        const icon = btn.querySelector('.lnr');
        if (icon) {
            icon.classList.toggle('lnr-frame-expand', !maximized);
            icon.classList.toggle('lnr-frame-contract', maximized);
        }
        btn.setAttribute('title', maximized ? 'Herstellen venstergrootte' : 'Maximaliseren venstergrootte');
        btn.setAttribute('aria-label', maximized ? 'Herstellen' : 'Maximaliseren');
    }

    /**
     * Open the dialog
     * @returns {Promise} Resolves when closed (with boolean for confirm dialogs)
     */
    open() {
        this._isOpen = true;
        this.setAttribute('open', '');
        this._resetDragPosition();

        // Put this dialog above every overlay currently on screen. Two sources,
        // combined so neither gap bites:
        //   - lib_zindex_manager: the registered-overlay counter (windows,
        //     sidepanels, other dialogs).
        //   - lib_getMaxZIndex: a live DOM+shadow-DOM walk for the highest applied
        //     z-index, which also catches overlays that never registered with the
        //     manager (site chrome, or an active dialog that fell back to the CSS
        //     max-int default). This is why a libConfirm opened over an already-
        //     active lib-dialog/window landed *behind* it: the two used different
        //     z-index sources. max(manager, walker+1) reconciles them.
        // With no library.js loaded at all, the CSS default (max int) still wins.
        this._dialogId = 'lib-dialog-' + Date.now();
        LibDialog._register(this);
        const backdrop = this.shadowRoot.querySelector('.dialog-backdrop');
        if (backdrop) {
            // Neutralise our own backdrop first so the walker doesn't count it.
            backdrop.style.zIndex = '0';
            let zIndex = 0;
            if (typeof lib_zindex_manager !== 'undefined') {
                zIndex = lib_zindex_manager.push(this._dialogId, 'dialog');
            }
            if (typeof lib_getMaxZIndex === 'function') {
                zIndex = Math.max(zIndex, lib_getMaxZIndex(this.ownerDocument || document) + 1);
            }
            // >0 → apply computed value; 0 → restore the CSS max-int fallback.
            backdrop.style.zIndex = zIndex > 0 ? zIndex : '';
        } else if (typeof lib_zindex_manager !== 'undefined') {
            lib_zindex_manager.push(this._dialogId, 'dialog');
        }

        this.dispatchEvent(new CustomEvent('dialog-open', { bubbles: true }));

        // Focus: the first editable field of the dialog (see _focusInitial).
        requestAnimationFrame(() => this._focusInitial());

        return new Promise(resolve => {
            this._resolvePromise = resolve;
        });
    }

    /**
     * Initial focus when the dialog opens: the first editable field (text input, textarea, select,
     * contenteditable; not disabled, read-only or hidden), otherwise the first focusable element,
     * otherwise the confirm/cancel button.
     *
     * The focus always moves into the dialog. A field outside it that still has the focus (a search
     * box, the cell editor of a spreadsheet) would otherwise receive what the user types, which made
     * a form in a dialog hard to fill in. With nothing focusable inside, that field is blurred.
     */
    _focusInitial() {
        if (!this._isOpen) return;
        const doc = this.ownerDocument || document;
        const target = LibDialog._firstEditable(this) ||
                       this.querySelector('input, button, select, textarea, [tabindex]:not([tabindex="-1"])') ||
                       this.shadowRoot.querySelector('.dialog-btn-confirm, .dialog-btn-cancel');
        const active = doc.activeElement;
        if (!target && active && active !== doc.body && !this.contains(active) && LibDialog._isEditable(active)) {
            active.blur();
        }
        if (target) target.focus();
    }

    /** Can the user type into or choose in this element? */
    static _isEditable(el) {
        if (!el || el.disabled || el.readOnly) return false;
        if (el.isContentEditable) return true;
        const tag = el.tagName;
        if (tag === 'TEXTAREA' || tag === 'SELECT') return true;
        return tag === 'INPUT' && !/^(hidden|button|submit|reset|image|checkbox|radio|file|range|color)$/i.test(el.type || 'text');
    }

    /** The first visible editable field in root (document order), or null. */
    static _firstEditable(root) {
        const velden = root.querySelectorAll('input, textarea, select, [contenteditable]:not([contenteditable="false"])');
        for (const el of velden) {
            if (!LibDialog._isEditable(el) || el.closest('[hidden], [inert]')) continue;
            if (typeof el.checkVisibility === 'function' && !el.checkVisibility()) continue;
            return el;
        }
        return null;
    }

    /**
     * Close the dialog
     * @param {boolean} confirmed - Whether the dialog was confirmed (for confirm dialogs)
     */
    close(confirmed = false) {
        if (!this._isOpen) return;

        this._isOpen = false;

        // Reset maximized state so dialog opens normal next time
        if (this.hasAttribute('maximized')) {
            this.removeAttribute('maximized');
            this._updateMaximizeButton(false);
        }

        LibDialog._unregister(this);

        // Remove from z-index manager
        if (this._dialogId && typeof lib_zindex_manager !== 'undefined') {
            lib_zindex_manager.pop(this._dialogId);
        }

        const backdrop = this.shadowRoot.querySelector('.dialog-backdrop');
        if (backdrop) {
            backdrop.classList.add('closing');
            setTimeout(() => {
                this.removeAttribute('open');
                backdrop.classList.remove('closing');
            }, 200);
        } else {
            this.removeAttribute('open');
        }

        this.dispatchEvent(new CustomEvent('dialog-close', { bubbles: true, detail: { confirmed } }));

        if (this._resolvePromise) {
            this._resolvePromise(confirmed);
            this._resolvePromise = null;
        }
    }

    // --- stacking ----------------------------------------------------------------------------------

    /** Does this dialog show itself as part of a stack? The attribute wins over LibDialog.stack. */
    get _stacks() {
        const attr = this.getAttribute('stack');
        if (attr === 'false') return false;
        if (attr === 'true') return true;
        return LibDialog.stack === true;
    }

    static _register(dialog) {
        const open = LibDialog._open;
        const i = open.indexOf(dialog);
        if (i >= 0) open.splice(i, 1);
        open.push(dialog);
        LibDialog._refreshStack();
    }

    static _unregister(dialog) {
        const open = LibDialog._open;
        const i = open.indexOf(dialog);
        if (i >= 0) open.splice(i, 1);
        LibDialog._refreshStack();
        dialog._applyStack(0);
    }

    static _isTop(dialog) {
        const open = LibDialog._open;
        return open.length === 0 || open[open.length - 1] === dialog;
    }

    /** Give every open dialog its level in the stack (0 = the bottom one, or not stacked). */
    static _refreshStack() {
        LibDialog._open.forEach((d, level) => d._applyStack(level));
    }

    _applyStack(level) {
        const backdrop = this.shadowRoot && this.shadowRoot.querySelector('.dialog-backdrop');
        if (!backdrop) return;
        const stacked = level > 0 && this._stacks;
        backdrop.classList.toggle('stacked', stacked);
        // Een stap in px; leeg of ongeldig: de standaard. 0 is een geldige stap (stackOffsetX = 0: alleen omlaag).
        const stap = (v, standaard) => (v === null || v === undefined || v === '' || !Number.isFinite(Number(v)) ? standaard : Number(v));
        const omlaag = stap(LibDialog.stackOffset, 24);
        const rechts = stap(LibDialog.stackOffsetX, omlaag);
        backdrop.style.setProperty('--lib-dialog-stack-offset', stacked ? omlaag * level + 'px' : '0px');
        backdrop.style.setProperty('--lib-dialog-stack-offset-x', stacked ? rechts * level + 'px' : '0px');
    }

    _updateType(type) {
        if (type === 'error') type = 'danger';   // 'error' (lib_alertbox, libToast) is hier 'danger'
        const content = this.shadowRoot.querySelector('.dialog-content');
        if (content) {
            content.className = 'dialog-content' + (type ? ' dialog-' + type : '');
        }
        const icon = this.shadowRoot.querySelector('.dialog-icon');
        if (icon) {
            icon.textContent = this._getIcon(type);
        }
    }

    _getIcon(type) {
        switch (type) {
            case 'danger': return '\ue95a';    // lnr-cross-circle
            case 'warning': return '\ue955';   // lnr-warning (triangle !)
            case 'success': return '\ue959';   // lnr-checkmark-circle
            case 'info':
            default: return 'i';               // serif italic i in circle
        }
    }

    _bindEvents() {
        const backdrop = this.shadowRoot.querySelector('.dialog-backdrop');

        // Close on backdrop click (only if closable)
        backdrop.addEventListener('click', (e) => {
            if (e.target.classList.contains('dialog-backdrop') && this.isClosable) {
                this.close(false);
            }
        });

        // Close button
        const closeBtn = this.shadowRoot.querySelector('.dialog-close');
        if (closeBtn) {
            closeBtn.addEventListener('click', () => this.close(false));
        }

        // Footer buttons (for programmatic dialogs)
        const confirmBtn = this.shadowRoot.querySelector('.dialog-btn-confirm');
        const cancelBtn = this.shadowRoot.querySelector('.dialog-btn-cancel');
        if (confirmBtn) confirmBtn.addEventListener('click', () => this.close(true));
        if (cancelBtn) cancelBtn.addEventListener('click', () => this.close(false));

        // Drag by header
        this._bindDrag();

        // Maximize button
        this._bindMaximize();

        // Escape key closes with false (cancel), Enter confirms. An Enter a control already handled itself (lib-combo picking an option,
        // the prompt field) is left alone; an Enter in a form in the dialog submits that form, so its validation and submit handler run
        // instead of the dialog closing as if confirmed.
        // Use ownerDocument so the listener works when dialog is rendered in top window from an iframe
        this._keydownDoc = this.ownerDocument || document;
        this._keydownHandler = (e) => {
            if (!this._isOpen) return;
            // Only the top dialog reacts: with several open, Escape/Enter must not close them all at once.
            if (!LibDialog._isTop(this)) return;
            // An Escape a control already handled (lib-combo closing its list) only closes that control.
            if (e.key === 'Escape' && this.isClosable && !e.defaultPrevented) {
                e.preventDefault();
                e.stopPropagation();
                this.close(false);
            } else if (e.key === 'Enter' && !e.defaultPrevented && !e.target.matches('textarea, button')) {
                e.preventDefault();
                const form = this.contains(e.target) ? e.target.closest('form') : null;
                if (form) {
                    form.requestSubmit();
                } else {
                    this.close(true);
                }
            }
        };
        this._keydownDoc.addEventListener('keydown', this._keydownHandler);

        // An Escape typed in a page shown in an iframe in this dialog (the image upload, a form) stays in that page's document.
        // Listen there too, for Escape only, each time an iframe loads (load does not bubble, so capture). Decided after the
        // page's own handlers: an Escape that closed something in the page (a libAlert, a lib-combo list) is left alone.
        this._iframeKeydown = (e) => {
            if (e.key !== 'Escape') return;
            setTimeout(() => { if (!e.defaultPrevented && this._isOpen && this.isClosable && LibDialog._isTop(this)) this.close(false); }, 0);
        };
        if (!this._iframeLoadBound) {
            this._iframeLoadBound = true;
            this.addEventListener('load', (e) => {
                if (e.target.tagName !== 'IFRAME') return;
                try {
                    e.target.contentDocument.addEventListener('keydown', (k) => this._iframeKeydown(k));
                } catch (err) { /* another origin: its keys are not ours to read */ }
            }, true);
        }
    }

    _bindMaximize() {
        const maximizeBtn = this.shadowRoot.querySelector('.dialog-maximize');
        if (!maximizeBtn) return;
        maximizeBtn.addEventListener('click', () => {
            if (this.isMaximized) {
                this.restore();
            } else {
                this.maximize();
            }
        });
    }

    _resetDragPosition() {
        var content = this.shadowRoot.querySelector('.dialog-content');
        if (content) {
            content.style.left = '';
            content.style.top = '';
            content.style.animation = '';
        }
    }

    _bindDrag() {
        const header = this.shadowRoot.querySelector('.dialog-header');
        const content = this.shadowRoot.querySelector('.dialog-content');
        if (!header || !content) return;

        let isDragging = false;
        let startX = 0, startY = 0, origLeft = 0, origTop = 0;

        header.addEventListener('mousedown', (e) => {
            // Don't drag when clicking buttons/links inside header
            if (e.target.closest('.dialog-close, .dialog-maximize, a, button, input, select, textarea')) return;
            if (this.isMaximized) return;

            isDragging = true;
            startX = e.clientX;
            startY = e.clientY;
            origLeft = parseInt(content.style.left || '0', 10);
            origTop = parseInt(content.style.top || '0', 10);

            // Disable animation during drag
            content.style.animation = 'none';

            e.preventDefault();
        });

        // Use ownerDocument for mouse events (works across iframes)
        const doc = this.ownerDocument || document;

        // De luisteraars op het document staan er alleen tijdens het slepen: anders bleven er per dialoog (elke libConfirm is een nieuwe)
        // twee achter die bij elke muisbeweging liepen en de losgekoppelde dialoog vasthielden.
        const verplaats = (e) => {
            content.style.left = (origLeft + e.clientX - startX) + 'px';
            content.style.top = (origTop + e.clientY - startY) + 'px';
        };
        const stop = () => {
            isDragging = false;
            doc.removeEventListener('mousemove', verplaats);
            doc.removeEventListener('mouseup', stop);
        };
        header.addEventListener('mousedown', () => {
            if (!isDragging) return;   // de eerste luisteraar hierboven besliste of er gesleept wordt
            doc.addEventListener('mousemove', verplaats);
            doc.addEventListener('mouseup', stop);
        });
    }

    render() {
        // Support both 'heading' (preferred) and 'title' (backward compat) attributes
        const title = this.getAttribute('heading') || this.getAttribute('title') || '';
        const type = (this.getAttribute('type') === 'error') ? 'danger' : (this.getAttribute('type') || '');
        const closable = this.isClosable;
        const maximizable = !this.hasAttribute('no-maximize');
        const icon = this._getIcon(type);

        // Build HTML without title interpolation to avoid timing issues
        this.shadowRoot.innerHTML = `
            <style>
                :host {
                    display: none;
                }

                :host([open]) {
                    display: block;
                }

                .dialog-backdrop {
                    position: fixed;
                    inset: 0;
                    background: rgba(0, 0, 0, 0.5);
                    /* Top-of-stack by default for when lib_zindex_manager isn't loaded
                       (consumer front-ends). Some sites use very high z-indexes (karaat
                       goes up to 10000000) which otherwise cover the dialog + its close
                       button when maximized. When the manager IS present it sets an inline
                       z-index that overrides this default, so no CMA regression. */
                    z-index: 2147483647;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    animation: dialogFadeIn 0.15s ease;
                }

                /* Stacked (LibDialog.stack): a lighter backdrop so the dialog below is dimmed rather than blacked out,
                   and the content shifted down and to the right so the edge of the dialog below stays visible.
                   'translate' is separate from 'transform', so the slide-in animation and dragging are unaffected. */
                .dialog-backdrop.stacked {
                    background: rgba(0, 0, 0, 0.18);
                }

                .dialog-backdrop.stacked .dialog-content {
                    translate: var(--lib-dialog-stack-offset-x, var(--lib-dialog-stack-offset, 0px)) var(--lib-dialog-stack-offset, 0px);
                }

                .dialog-backdrop.closing {
                    animation: dialogFadeOut 0.2s ease forwards;
                }

                .dialog-backdrop.closing .dialog-content {
                    animation: dialogSlideOut 0.2s ease forwards;
                }

                @keyframes dialogFadeIn {
                    from { opacity: 0; }
                    to { opacity: 1; }
                }

                @keyframes dialogFadeOut {
                    from { opacity: 1; }
                    to { opacity: 0; }
                }

                @keyframes dialogSlideIn {
                    from { transform: translateY(-20px); opacity: 0; }
                    to { transform: translateY(0); opacity: 1; }
                }

                @keyframes dialogSlideOut {
                    from { transform: translateY(0); opacity: 1; }
                    to { transform: translateY(-20px); opacity: 0; }
                }

                .dialog-content {
                    position: relative;
                    background: var(--bg-surface, #fff);
                    border-radius: 8px;
                    box-shadow: 0 8px 32px rgba(0, 0, 0, 0.3);
                    width: 100%;
                    max-height: var(--lib-dialog-max-height, 90vh);
                    height: var(--lib-dialog-height, auto);
                    display: flex;
                    flex-direction: column;
                    animation: dialogSlideIn 0.2s ease;
                    font-family: var(--font-family);
                }

                /* Size variants - can be overridden with --lib-dialog-max-width */
                :host([size="small"]) .dialog-content { max-width: var(--lib-dialog-max-width, 320px); }
                :host([size="medium"]) .dialog-content,
                .dialog-content { max-width: var(--lib-dialog-max-width, 420px); }
                :host([size="large"]) .dialog-content { max-width: var(--lib-dialog-max-width, 640px); }
                /* A fixed box, not a cap: content that sizes itself to its
                   container (a map) needs to know how tall it may be, and a
                   max-height alone leaves it collapsing to nothing. */
                :host([size="xlarge"]) .dialog-content {
                    max-width: var(--lib-dialog-max-width, 80vw);
                    max-height: var(--lib-dialog-max-height, 90vh);
                    height: var(--lib-dialog-height, 90vh);
                }
                :host([size="auto"]) .dialog-content { max-width: 90vw; width: fit-content; min-width: 280px; }
                :host([size="fullscreen"]) .dialog-content { max-width: 95vw; min-width: 800px; height: 95vh; }
                :host([size="fullscreen"]) .dialog-body { padding: 0; flex: 1; overflow: hidden; border-radius: 0 0 8px 8px; }
                :host([size="fullscreen"]) .dialog-body ::slotted(iframe) { border-radius: 0 0 8px 8px; }
                :host([size="fullscreen"]) .dialog-footer { display: none; }

                .dialog-header {
                    display: flex;
                    align-items: center;
                    gap: 12px;
                    padding: 12px 16px;
                    background: var(--popup-caption-bg, #eef6ff);
                    border-radius: 8px 8px 0 0;
                    cursor: move;
                    user-select: none;
                }

                .dialog-header ::slotted(input) { cursor: text; user-select: text; }

                .dialog-header .dialog-close,
                .dialog-header .dialog-maximize {
                    cursor: pointer;
                }

                .dialog-icon {
                    font-family: 'Linearicons';
                    font-size: var(--font-size-2xl);
                    font-weight: normal;
                    font-style: normal;
                    line-height: 1;
                    flex-shrink: 0;
                }

                .dialog-info .dialog-icon {
                    color: #ffffff;
                    background-color: var(--color-info, #077ab2);
                    border: 1px solid var(--color-info, #077ab2);
                    width: 18px;
                    height: 18px;
                    border-radius: 50%;
                    text-align: center;
                    font-style: italic;
                    line-height: 18px;
                    font-family: serif;
                    font-size: var(--font-size-md);
                }
                .dialog-warning .dialog-icon { color: #f0ad40; }
                .dialog-danger .dialog-icon { color: var(--color-error, #e01f3d); }
                .dialog-success .dialog-icon { color: var(--color-success, #5cb85c); }

                .dialog-title {
                    flex: 1;
                    display: flex;
                    align-items: center;
                    gap: 12px;
                    min-width: 0;
                }

                .dialog-title-text {
                    margin: 0;
                    font-size: 15px;
                    font-weight: 600;
                    font-family: "Trebuchet MS", Verdana, Arial, sans-serif;
                    color: var(--popup-caption-text, #204496);
                    overflow: hidden;
                    text-overflow: ellipsis;
                    white-space: nowrap;
                }

                /* Close button - styled like lib_window_close */
                .dialog-close {
                    position: relative;
                    width: 24px;
                    height: 24px;
                    background: transparent;
                    cursor: pointer;
                    border-radius: 50%;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    flex-shrink: 0;
                    text-decoration: none;
                    transition: background 0.15s ease;
                }

                .dialog-close-x {
                    position: relative;
                    width: 14px;
                    height: 14px;
                }

                .dialog-close-x::before,
                .dialog-close-x::after {
                    content: '';
                    position: absolute;
                    height: 2px;
                    width: 100%;
                    top: 50%;
                    left: 0;
                    margin-top: -1px;
                    background: var(--popup-close-bg, #bbbbbb);
                    transition: background 0.15s ease;
                }

                .dialog-close-x::before {
                    transform: rotate(45deg);
                }

                .dialog-close-x::after {
                    transform: rotate(-45deg);
                }

                .dialog-close:hover {
                    background: var(--popup-close-hover, #E01F3D);
                }

                .dialog-close:hover .dialog-close-x::before,
                .dialog-close:hover .dialog-close-x::after {
                    background: var(--text-inverse, white);
                }

                .dialog-body {
                    padding: 20px;
                    overflow-y: auto;
                    flex: 1;
                }

                .dialog-body p {
                    margin: 0;
                    font-size: var(--font-size-md);
                    line-height: 1.5;
                    color: var(--text-secondary, #666);
                }

                .dialog-footer {
                    padding: 16px 20px;
                    border-top: 0px;
                    display: flex;
                    gap: 10px;
                    justify-content: flex-end;
                }

                .dialog-footer:empty {
                    display: none;
                }

                /* Cancel buttons align left (push to left using margin-right: auto) */
                .dialog-footer ::slotted(.btn-cancel),
                .dialog-footer ::slotted([class*="cancel"]),
                .dialog-footer .dialog-btn-cancel {
                    margin-right: auto;
                }

                /* Style slotted buttons */
                .dialog-footer ::slotted(button) {
                    min-width: 80px;
                    height: 22px;
                    border-radius: 4px;
                    font-family: var(--font-family);
                    font-size: var(--font-size-sm);
                    font-weight: 500;
                    cursor: pointer;
                    border: 1px solid var(--border-color, #ccc);
                    background: var(--bg-surface, #f5f5f5);
                    color: var(--text-primary, #333);
                    transition: background 0.15s ease, border-color 0.15s ease;
                    box-sizing: border-box;
                }

                .dialog-footer ::slotted(button:hover) {
                    background: var(--bg-hover, #e9e9e9);
                }

                .dialog-footer ::slotted(.btn-primary) {
                    background: var(--bg-button-primary, #204496);
                    border-color: var(--bg-button-primary, #204496);
                    color: #fff;
                }

                .dialog-footer ::slotted(.btn-primary:hover) {
                    background: var(--bg-button-primary-hover, #1a3a7d);
                    border-color: var(--bg-button-primary-hover, #1a3a7d);
                }

                .dialog-footer ::slotted(.btn-primary:active) {
                    background: var(--bg-button-primary-active, #152c5c);
                    box-shadow: inset 0 2px 4px rgba(0, 0, 0, 0.35);
                }

                .dialog-footer ::slotted(.btn-secondary) {
                    background: var(--bg-button-secondary, #204496);
                    border-color: var(--bg-button-secondary, #204496);
                    color: #fff;
                }

                .dialog-footer ::slotted(.btn-secondary:hover) {
                    background: var(--bg-button-secondary-hover, #1a3a7d);
                    border-color: var(--bg-button-secondary-hover, #1a3a7d);
                }

                .dialog-footer ::slotted(.btn-secondary:active) {
                    background: var(--bg-button-secondary-active, #152c5c);
                    box-shadow: inset 0 2px 4px rgba(0, 0, 0, 0.35);
                }

                .dialog-footer ::slotted(.btn-cancel) {
                    background: var(--bg-button-cancel, #c4c4c4);
                    border-color: var(--bg-button-cancel, #c4c4c4);
                    color: var(--text-primary, #333);
                }

                .dialog-footer ::slotted(.btn-cancel:hover) {
                    background: var(--bg-button-cancel-hover, #e8e8e8);
                }

                .dialog-footer ::slotted(.btn-cancel:active) {
                    background: var(--bg-button-cancel-active, #aaa);
                    box-shadow: inset 0 2px 4px rgba(0, 0, 0, 0.25);
                }

                /* Built-in buttons for programmatic dialogs */
                .dialog-btn {
                    min-width: 80px;
                    height: 22px;
                    padding: 0 16px;
                    border-radius: 4px;
                    font-family: var(--font-family);
                    font-size: var(--font-size-sm);
                    font-weight: 500;
                    cursor: pointer;
                    border: 1px solid transparent;
                    transition: background 0.15s ease, border-color 0.15s ease;
                    box-sizing: border-box;
                }

                .dialog-btn-cancel {
                    background: var(--color-error, #dc3545);
                    border-color: var(--color-error, #dc3545);
                    color: #fff;
                }

                .dialog-btn-cancel:hover {
                    background: #c82333;
                    border-color: #bd2130;
                }

                .dialog-btn-confirm {
                    background: var(--color-success, #28a745);
                    border-color: var(--color-success, #28a745);
                    color: #fff;
                }

                .dialog-btn-confirm:hover {
                    background: #218838;
                    border-color: #1e7e34;
                }

                .dialog-danger .dialog-btn-confirm {
                    background: var(--color-error, #dc3545);
                    border-color: var(--color-error, #dc3545);
                }

                .dialog-danger .dialog-btn-confirm:hover {
                    background: #c82333;
                    border-color: #bd2130;
                }

                .dialog-btn:focus {
                    outline: none;
                    box-shadow: 0 0 0 3px rgba(40, 167, 69, 0.3);
                }

                .dialog-btn-cancel:focus {
                    box-shadow: 0 0 0 3px rgba(220, 53, 69, 0.3);
                }

                /* Slotted content styles */
                ::slotted(input),
                ::slotted(textarea),
                ::slotted(select) {
                    width: 100%;
                    padding: 10px 12px;
                    margin-bottom: 12px;
                    border: 1px solid var(--border-color, #ddd);
                    border-radius: 4px;
                    font-family: var(--font-family);
                    font-size: var(--font-size-md);
                    font-weight: normal;
                    background: var(--input-bg, #fff);
                    color: var(--text-primary, #333);
                    box-sizing: border-box;
                }

                ::slotted(input:focus),
                ::slotted(textarea:focus),
                ::slotted(select:focus) {
                    outline: none;
                    border-color: var(--color-primary, #204496);
                }

                ::slotted(button) {
                    min-width: 80px;
                    height: 22px;
                    padding: 0 16px;
                    border-radius: 4px;
                    font-family: var(--font-family);
                    font-size: var(--font-size-sm);
                    font-weight: 500;
                    cursor: pointer;
                    box-sizing: border-box;
                }

                ::slotted(.btn-primary) {
                    background: var(--bg-button-primary, #204496);
                    color: #fff;
                    border: 1px solid var(--bg-button-primary, #204496);
                }

                ::slotted(.btn-secondary) {
                    background: var(--bg-button-secondary, #204496);
                    color: #fff;
                    border: 1px solid var(--bg-button-secondary, #204496);
                }

                ::slotted(.btn-cancel) {
                    background: var(--bg-button-cancel, #c4c4c4);
                    border: 1px solid var(--bg-button-cancel, #c4c4c4);
                    color: var(--text-primary, #333);
                }

                ::slotted(.dialog-message) {
                    padding: 10px 12px;
                    border-radius: 4px;
                    margin-bottom: 12px;
                    font-size: var(--font-size);
                }

                ::slotted(.dialog-message.error) {
                    background: var(--color-error-bg, #f8d7da);
                    color: var(--color-error-text, #721c24);
                }

                ::slotted(.dialog-message.success) {
                    background: var(--color-success-bg, #d4edda);
                    color: var(--color-success-text, #155724);
                }

                /* Maximize button */
                .dialog-maximize {
                    width: 24px;
                    height: 24px;
                    background: transparent;
                    cursor: pointer;
                    border-radius: 4px;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    flex-shrink: 0;
                    text-decoration: none;
                    color: var(--text-muted, #999);
                    transition: color 0.15s ease, background 0.15s ease;
                }

                /* Wit icoon op een gevulde knop, net als het kruisje van sluiten.
                   De vorige stand kleurde de knop lichtgrijs en het icoon
                   donkergrijs; valt de ene kleur samen met de andere — en dat
                   gebeurt zodra een site --border-color of --text-primary
                   bijstelt — dan lijkt het icoon bij hover te verdwijnen. Het
                   icoon is een masker op currentColor, dus color stuurt hem. */
                .dialog-maximize:hover {
                    background: var(--popup-maximize-hover, #777777);
                    color: #ffffff;
                }

                .dialog-maximize .lnr {
                    font-family: 'Linearicons';
                    font-style: normal;
                    font-weight: normal;
                    font-size: 20px;
                    line-height: 1;
                    width: auto;
                    height: auto;
                    display: inline-block;
                }

                /* Single-arrow maximize/restore icons (inline SVG mask): expand keeps
                   only the top-right arrow, contract only the bottom-left. Scoped to
                   .dialog-maximize so the shared lnr-frame-* glyphs stay untouched. */
                .dialog-maximize .lnr-frame-expand::before,
                .dialog-maximize .lnr-frame-contract::before {
                    content: "";
                    display: inline-block;
                    width: 20px;
                    height: 20px;
                    background-color: currentColor;
                    -webkit-mask-repeat: no-repeat; mask-repeat: no-repeat;
                    -webkit-mask-position: center calc(50% + 2px); mask-position: center calc(50% + 2px);
                    -webkit-mask-size: contain; mask-size: contain;
                }
                .dialog-maximize .lnr-frame-expand::before {
                    -webkit-mask-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='black' stroke-width='1' stroke-linecap='round' stroke-linejoin='round'%3E%3Crect x='3' y='3' width='18' height='18' rx='2'/%3E%3Cpath d='M12 12 L17 7 M17 7 L13 7 M17 7 L17 11'/%3E%3C/svg%3E");
                    mask-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='black' stroke-width='1' stroke-linecap='round' stroke-linejoin='round'%3E%3Crect x='3' y='3' width='18' height='18' rx='2'/%3E%3Cpath d='M12 12 L17 7 M17 7 L13 7 M17 7 L17 11'/%3E%3C/svg%3E");
                }
                .dialog-maximize .lnr-frame-contract::before {
                    -webkit-mask-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='black' stroke-width='1' stroke-linecap='round' stroke-linejoin='round'%3E%3Crect x='3' y='3' width='18' height='18' rx='2'/%3E%3Cpath d='M12 12 L7 17 M7 17 L11 17 M7 17 L7 13'/%3E%3C/svg%3E");
                    mask-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='black' stroke-width='1' stroke-linecap='round' stroke-linejoin='round'%3E%3Crect x='3' y='3' width='18' height='18' rx='2'/%3E%3Cpath d='M12 12 L7 17 M7 17 L11 17 M7 17 L7 13'/%3E%3C/svg%3E");
                }

                /* Maximized state */
                :host([maximized]) .dialog-content {
                    max-width: 95vw !important;
                    width: 95vw;
                    max-height: 95vh;
                    height: 95vh;
                    transition: width 0.2s ease, height 0.2s ease, max-width 0.2s ease, max-height 0.2s ease;
                }

                :host([maximized]) .dialog-body {
                    flex: 1;
                    overflow-y: auto;
                }

                :host([maximized]) .dialog-header {
                    border-radius: 8px 8px 0 0;
                    cursor: default;
                }

                /* Dark mode */
                @media (prefers-color-scheme: dark) {
                    .dialog-content {
                        background: var(--bg-surface, #2a2a2a);
                        /* Tekstkleur óók licht maken: anders zwarte/donkere tekst op de
                           donkere achtergrond -> onleesbaar (bv. een "uitloggen?"-bevestiging). */
                        color: var(--text-primary, #e8e8e8);
                    }

                    .dialog-header {
                        background: var(--popup-caption-bg, #333);
                    }

                    .dialog-title-text {
                        color: var(--popup-caption-text, #e8eefc);
                    }

                    .dialog-body,
                    .dialog-message {
                        color: var(--text-primary, #e8e8e8);
                    }

                    .dialog-footer {
                        border-color: var(--border-color, #444);
                    }

                    .dialog-btn-cancel {
                        background: var(--bg-surface-alt, #333);
                        border-color: var(--border-color, #555);
                        color: var(--text-secondary, #cccccc);
                    }
                }

                /* Op een telefoon.
                 *
                 * Twee dingen gaan hier mis die op een bureaublad niet bestaan.
                 *
                 * "vh" is op een mobiele browser niet de zichtbare hoogte maar
                 * de hoogte zónder adresbalk. Een venster van 95vh steekt er dus
                 * onderuit, en wat er onderuit steekt is precies de voettekst
                 * met de knoppen — de dialoog ziet er goed uit en is
                 * onbedienbaar. "dvh" is wél wat je ziet; de regel ervoor blijft
                 * staan voor browsers die dat niet kennen.
                 *
                 * En "gemaximaliseerd" betekent op een telefoon niet 95% van het
                 * scherm met een marge eromheen, want die marge is dan een derde
                 * van de breedte kwijt aan niets. Van rand tot rand dus, en de
                 * kop en de voet krimpen niet mee als de inhoud te groot is:
                 * die scrollt, en de knoppen blijven staan.
                 */
                @media (max-width: 640px) {
                    .dialog-content {
                        max-width: 100vw;
                        max-height: 90vh;
                        max-height: 100dvh;
                    }
                    :host([maximized]) .dialog-content,
                    :host([size="fullscreen"]) .dialog-content {
                        max-width: 100vw !important;
                        width: 100vw;
                        /* fullscreen staat op 800px minimum: op 360 px breed is
                           dat een pagina die horizontaal scrollt. */
                        min-width: 0;
                        height: 95vh;
                        height: 100dvh;
                        max-height: 100dvh;
                        border-radius: 0;
                    }
                    :host([size="xlarge"]) .dialog-content {
                        max-width: 100vw;
                        height: auto;
                        max-height: 100dvh;
                    }
                    :host([size="auto"]) .dialog-content { max-width: 100vw; min-width: 0; }
                    /* De inhoud scrollt; kop en voet zijn geen rekbare ruimte. */
                    .dialog-header, .dialog-footer { flex: 0 0 auto; }
                    /* Drie knoppen naast elkaar passen niet op 360 px, en dan
                       valt de laatste buiten beeld. Onderaan zit bovendien de
                       systeembalk van de telefoon. */
                    .dialog-footer {
                        flex-wrap: wrap;
                        padding-bottom: calc(16px + env(safe-area-inset-bottom, 0px));
                    }
                    .dialog-footer ::slotted(button),
                    .dialog-footer ::slotted(a),
                    .dialog-footer .dialog-btn { flex: 1 1 auto; }
                    /* Een fullscreen-dialoog verbergt zijn voet; op een telefoon
                       is dat de enige plek waar de knoppen konden staan. */
                    :host([size="fullscreen"]) .dialog-footer:not(:empty) { display: flex; }
                }
            </style>
            <div class="dialog-backdrop">
                <div class="dialog-content${type ? ' dialog-' + type : ''}" part="content">
                    <div class="dialog-header" part="header">
                        <div class="dialog-title">
                            ${type ? '<span class="dialog-icon">' + icon + '</span>' : ''}
                            <h3 class="dialog-title-text" part="title"></h3>
                        </div>
                        <slot name="header"></slot>
                        ${maximizable ? '<a href="javascript:void(0)" class="dialog-maximize" aria-label="Maximaliseren" title="Maximaliseren venstergrootte"><span class="lnr lnr-frame-expand"></span></a>' : ''}
                        ${closable ? '<a href="javascript:void(0)" class="dialog-close" aria-label="Sluiten" title="Sluiten"><span class="dialog-close-x"></span></a>' : ''}
                    </div>
                    <div class="dialog-body" part="body">
                        <slot></slot>
                    </div>
                    <div class="dialog-footer" part="footer">
                        <slot name="footer"></slot>
                    </div>
                </div>
            </div>
        `;

        // Set title via DOM manipulation to ensure it's set correctly
        // (template literal interpolation can have timing issues with custom elements)
        const titleEl = this.shadowRoot.querySelector('.dialog-title-text');
        if (titleEl) {
            titleEl.textContent = title;
        }

        // Hide the footer entirely when nothing is slotted into it. A
        // `.dialog-footer:empty` CSS rule can't do this — the <slot> is always a
        // child element, so the footer would otherwise render as an empty padded
        // bar. Re-checked on slotchange so footers added after creation (e.g.
        // programmatic dialogs that set innerHTML afterwards) are handled too.
        const footerEl = this.shadowRoot.querySelector('.dialog-footer');
        const footerSlot = this.shadowRoot.querySelector('slot[name="footer"]');
        if (footerEl && footerSlot) {
            const syncFooter = () => {
                const hasContent = footerSlot.assignedNodes({ flatten: true }).some(n =>
                    n.nodeType === Node.ELEMENT_NODE ||
                    (n.nodeType === Node.TEXT_NODE && n.textContent.trim() !== '')
                );
                footerEl.style.display = hasContent ? '' : 'none';
            };
            footerSlot.addEventListener('slotchange', syncFooter);
            syncFooter();
        }
    }

    _escapeHtml(str) {
        if (str === null || str === undefined) return '';
        const div = document.createElement('div');
        div.textContent = str;
        // Escape quotes too: this value is interpolated into attribute context
        // (placeholder="", value="", data-*="") as well as text.
        return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }

    // =========================================================================
    // Static Methods for Programmatic Usage
    // =========================================================================

    /**
     * options.width / options.maxHeight van alert, confirm en prompt: een getal is pixels, anders een CSS-lengte ("80vw").
     * Zelfde attributen als op het element (width, max-height).
     */
    static _applyOptionBox(dialog, options) {
        const lengte = (v) => (typeof v === 'number' ? v + 'px' : String(v));
        if (options.width) dialog.setAttribute('width', lengte(options.width));
        if (options.maxHeight) dialog.setAttribute('max-height', lengte(options.maxHeight));
    }

    /**
     * Show an alert dialog (single button, closable)
     * @param {string} message - The message to display
     * @param {Object} options - Configuration options
     * @param {string} options.title - Dialog title (default: 'Melding')
     * @param {string} options.buttonText - Button text (default: 'OK')
     * @param {string} options.type - 'info' | 'warning' | 'danger' | 'success' (default: 'info')
     * @param {string} options.size - 'small' | 'medium' | 'large' | … (default: small, medium met details)
     * @param {number|string} options.width - breedte (getal = px), bv. 560 of '80vw'
     * @param {number|string} options.maxHeight - hoogste hoogte; daarboven scrollt de inhoud
     * @param {string} options.details - Technical details (shown in collapsible section, admin/dev only)
     * @returns {Promise<void>}
     */
    static alert(message, options = {}) {
        const title = options.title || 'Melding';
        const buttonText = options.buttonText || 'OK';
        const type = options.type || 'info';
        const details = options.details || '';
        // Auto-detect HTML if not explicitly specified
        const html = options.html !== undefined ? options.html : LibDialog._containsHtml(message);

        // Remove any existing programmatic dialog
        const targetBody = _getTopBody();
        const existing = targetBody.querySelector('lib-dialog[data-programmatic]');
        if (existing) { existing.close(false); existing.remove(); }   // close(): de vorige vraag krijgt zijn antwoord (false) en verlaat de stapel

        // Create element in the target document (important for cross-document/iframe scenarios)
        const dialog = (targetBody.ownerDocument || document).createElement('lib-dialog');
        dialog.setAttribute('data-programmatic', '');
        dialog.setAttribute('no-maximize', '');
        dialog.setAttribute('heading', title);
        dialog.setAttribute('type', type === 'error' ? 'danger' : type);
        dialog.setAttribute('size', options.size || (details ? 'medium' : 'small'));
        LibDialog._applyOptionBox(dialog, options);

        // Build dialog content - escape HTML unless html option is true
        let content = html ? message : `<p>${LibDialog._escapeHtml(message)}</p>`;

        // Add details section if provided (collapsible)
        if (details) {
            content += `
                <details class="lib-dialog-details">
                    <summary>Details</summary>
                    <pre class="lib-dialog-details-content">${LibDialog._escapeHtml(details)}</pre>
                </details>
                <style>
                    .lib-dialog-details { margin-top: 12px; font-size: var(--font-size-sm); }
                    .lib-dialog-details summary { cursor: pointer; color: var(--text-secondary, #666); padding: 4px 0; }
                    .lib-dialog-details summary:hover { color: var(--text-primary, #333); }
                    .lib-dialog-details-content {
                        margin-top: 8px;
                        padding: 10px;
                        background: var(--bg-code, #f5f5f5);
                        border: 1px solid var(--border-color, #ddd);
                        border-radius: 4px;
                        overflow-x: auto;
                        font-family: monospace;
                        font-size: var(--font-size-xs);
                        line-height: 1.4;
                        max-height: 200px;
                        overflow-y: auto;
                        white-space: pre-wrap;
                        word-break: break-word;
                    }
                </style>
            `;
        }

        content += `
            <div slot="footer">
                <button class="btn-primary" onclick="this.closest('lib-dialog').close(true)">${LibDialog._escapeHtml(buttonText)}</button>
            </div>
        `;

        dialog.innerHTML = content;

        targetBody.appendChild(dialog);

        return dialog.open().then(() => {
            dialog.remove();
        });
    }

    /**
     * Show a confirm dialog (two buttons, NOT closable - must choose)
     * @param {string} message - The message to display
     * @param {Object} options - Configuration options
     * @param {string} options.title - Dialog title (default: 'Bevestigen')
     * @param {string} options.confirmText - de actie op de knop, bv. 'Verwijderen' (default: 'Doorgaan'; geen Ja/OK)
     * @param {string} options.cancelText - de knop die niets doet (default: 'Annuleren'), links en grijs
     * @param {string} options.type - 'info' | 'warning' | 'danger' (default: 'warning')
     * @param {boolean} options.html - If true, message is treated as HTML (default: false)
     * @param {string} options.confirmClass - extra klasse op de actieknop, voor de opmaak van de site (bv. 'btn-delete')
     * @returns {Promise<boolean>}
     */
    static confirm(message, options = {}) {
        const title = options.title || 'Bevestigen';
        // Geen Ja/Nee: de knop zegt wat er gebeurt. Geef confirmText altijd mee ('Verwijderen', 'Indienen'); 'Doorgaan'
        // is alleen de terugval. De knop die niets doet heet Annuleren.
        const confirmText = options.confirmText || 'Doorgaan';
        const cancelText = options.cancelText || 'Annuleren';
        const type = options.type || 'warning';
        // Auto-detect HTML if not explicitly specified
        const allowHtml = options.html !== undefined ? options.html : LibDialog._containsHtml(message);

        // Remove any existing programmatic dialog
        const targetBody = _getTopBody();
        const existing = targetBody.querySelector('lib-dialog[data-programmatic]');
        if (existing) { existing.close(false); existing.remove(); }   // close(): de vorige vraag krijgt zijn antwoord (false) en verlaat de stapel

        // Create element in the target document (important for cross-document/iframe scenarios)
        const dialog = (targetBody.ownerDocument || document).createElement('lib-dialog');
        dialog.setAttribute('data-programmatic', '');
        dialog.setAttribute('no-maximize', '');
        dialog.setAttribute('heading', title);
        dialog.setAttribute('type', type === 'error' ? 'danger' : type);
        dialog.setAttribute('size', options.size || 'small');
        LibDialog._applyOptionBox(dialog, options);
        // Confirm is NOT closable - user MUST click a button
        dialog.setAttribute('closable', 'false');

        // Handle message - allow HTML if explicitly requested
        const messageHtml = allowHtml ? message : LibDialog._escapeHtml(message);
        dialog.innerHTML = `
            <div>${messageHtml}</div>
            <div slot="footer">
                <button class="btn-cancel" onclick="this.closest('lib-dialog').close(false)">${LibDialog._escapeHtml(cancelText)}</button>
                <button class="${LibDialog._knopKlasse('btn-primary', options.confirmClass)}" onclick="this.closest('lib-dialog').close(true)">${LibDialog._escapeHtml(confirmText)}</button>
            </div>
        `;

        targetBody.appendChild(dialog);

        return dialog.open().then(confirmed => {
            dialog.remove();
            return confirmed;
        });
    }

    /**
     * Een vraag met meer dan twee antwoorden: één knop per antwoord.
     * @param {string} message - De vraag
     * @param {Object} options
     * @param {Array<Object|string>} options.buttons - in de volgorde van links naar rechts: { label, value, primary, cancel, class }.
     *        primary = de knop onder Enter, cancel = de grijze annuleerknop (altijd links); de andere knoppen zijn
     *        actieknoppen (rechts, in de kleur van .btn-primary, in de opgegeven volgorde). Een tekst is
     *        { label: tekst, value: tekst }. Zonder value is de waarde het label.
     * @param {string} [options.title='Kiezen'] - Titel
     * @param {string} [options.type='info'] - info | warning | danger | success (icoon en kleur)
     * @param {boolean} [options.closable=true] - false: geen X en geen Escape, er moet een knop gekozen worden
     * @param {boolean} [options.html] - bericht als HTML (standaard: zelf herkend, zoals bij confirm)
     * @param {string} [options.size] / options.width / options.maxHeight - zoals bij alert
     * @returns {Promise<*>} de value van de gekozen knop; null bij sluiten met X of Escape
     */
    static choice(message, options = {}) {
        const title = options.title || 'Kiezen';
        const type = options.type || 'info';
        const allowHtml = options.html !== undefined ? options.html : LibDialog._containsHtml(message);
        const knoppen = (options.buttons && options.buttons.length ? options.buttons : ['OK']).map(b =>
            (b && typeof b === 'object') ? Object.assign({}, b, { value: ('value' in b) ? b.value : b.label }) : { label: String(b), value: b });

        const targetBody = _getTopBody();
        const existing = targetBody.querySelector('lib-dialog[data-programmatic]');
        if (existing) { existing.close(false); existing.remove(); }   // close(): de vorige vraag krijgt zijn antwoord (false) en verlaat de stapel

        const doc = targetBody.ownerDocument || document;
        const dialog = doc.createElement('lib-dialog');
        dialog.setAttribute('data-programmatic', '');
        dialog.setAttribute('no-maximize', '');
        dialog.setAttribute('heading', title);
        dialog.setAttribute('type', type === 'error' ? 'danger' : type);
        dialog.setAttribute('size', options.size || (knoppen.length > 2 ? 'medium' : 'small'));
        LibDialog._applyOptionBox(dialog, options);
        if (options.closable === false) dialog.setAttribute('closable', 'false');

        const tekst = doc.createElement('div');
        tekst.innerHTML = allowHtml ? message : LibDialog._escapeHtml(message);
        const voet = doc.createElement('div');
        voet.setAttribute('slot', 'footer');
        let gekozen;   // undefined tot er een knop gekozen is
        knoppen.forEach(k => {
            const knop = doc.createElement('button');
            knop.type = 'button';
            // Annuleren grijs (links), elke actie in de kleur van de hoofdknop (rechts); primary bepaalt alleen Enter.
            knop.className = LibDialog._knopKlasse(k.cancel ? 'btn-cancel' : 'btn-primary', k.class);
            knop.textContent = k.label;
            knop.addEventListener('click', () => { gekozen = k.value; dialog.close(true); });
            voet.appendChild(knop);
        });
        dialog.appendChild(tekst);
        dialog.appendChild(voet);
        targetBody.appendChild(dialog);

        return dialog.open().then(bevestigd => {
            dialog.remove();
            if (gekozen !== undefined) return gekozen;
            // Enter (close(true) zonder knop): de hoofdknop. X of Escape: null.
            const hoofd = knoppen.find(k => k.primary);
            return bevestigd && hoofd ? hoofd.value : null;
        });
    }

    /**
     * Show a prompt dialog with an input field
     * @param {string} message - The message/question to display
     * @param {Object} options - Configuration options
     * @param {string} [options.title='Invoer'] - Dialog title
     * @param {string} [options.defaultValue=''] - Default input value
     * @param {string} [options.placeholder=''] - Input placeholder text
     * @param {string} [options.confirmText='Doorgaan'] - de actie op de knop, bv. 'Opslaan' (geen OK)
     * @param {string} [options.cancelText='Annuleren'] - Cancel button text
     * @param {string} [options.type='info'] - Dialog type (info, warning, danger, success)
     * @param {string} [options.inputType='text'] - Input type (text, number, email, etc.)
     * @param {boolean} [options.required=false] - Whether input is required
     * @param {boolean} [options.multiline=false] - Use textarea instead of input
     * @param {string} [options.confirmClass] - extra klasse op de actieknop, voor de opmaak van de site (bv. 'btn-save')
     * @returns {Promise<string|null>} The input value, or null if cancelled
     */
    static prompt(message, options = {}) {
        const title = options.title || 'Invoer';
        const defaultValue = options.defaultValue || '';
        const placeholder = options.placeholder || '';
        const confirmText = options.confirmText || 'Doorgaan';
        const cancelText = options.cancelText || 'Annuleren';
        const type = options.type || 'info';
        const inputType = options.inputType || 'text';
        const required = options.required === true;
        const multiline = options.multiline === true;

        // Remove any existing programmatic dialog
        const targetBody = _getTopBody();
        const existing = targetBody.querySelector('lib-dialog[data-programmatic]');
        if (existing) { existing.close(false); existing.remove(); }   // close(): de vorige vraag krijgt zijn antwoord (false) en verlaat de stapel

        // Create element in the target document (important for cross-document/iframe scenarios)
        const dialog = (targetBody.ownerDocument || document).createElement('lib-dialog');
        dialog.setAttribute('data-programmatic', '');
        dialog.setAttribute('no-maximize', '');
        dialog.setAttribute('heading', title);
        dialog.setAttribute('type', type === 'error' ? 'danger' : type);
        dialog.setAttribute('size', options.size || 'small');
        LibDialog._applyOptionBox(dialog, options);
        // Prompt is closable - close/Escape treated as cancel (returns null)

        const inputId = 'lib-dialog-prompt-input-' + Date.now();
        const reqAttrs = required ? 'required data-required="true"' : '';
        const inputHtml = multiline
            ? `<textarea id="${inputId}" class="lib-dialog-prompt-input" placeholder="${LibDialog._escapeHtml(placeholder)}" ${reqAttrs}>${LibDialog._escapeHtml(defaultValue)}</textarea>`
            : `<input type="${inputType}" id="${inputId}" class="lib-dialog-prompt-input" value="${LibDialog._escapeHtml(defaultValue)}" placeholder="${LibDialog._escapeHtml(placeholder)}" ${reqAttrs}>`;

        dialog.innerHTML = `
            <style>
                .lib-dialog-prompt-input {
                    width: 100%;
                    padding: 8px 10px;
                    font-family: var(--font-family);
                    font-size: var(--font-size-md);
                    font-weight: normal;
                    border: 1px solid var(--border-color, #ccc);
                    border-radius: 4px;
                    margin-top: 8px;
                    box-sizing: border-box;
                }
                .lib-dialog-prompt-input:focus {
                    outline: none;
                    border-color: var(--primary-color, #0066cc);
                    box-shadow: 0 0 0 2px rgba(0, 102, 204, 0.2);
                }
                .lib-dialog-prompt-input.invalid {
                    border-color: var(--color-error, #dc3545) !important;
                    box-shadow: 0 0 0 2px rgba(220, 53, 69, 0.25);
                }
                .validation-error {
                    color: var(--color-error, #dc3545);
                    font-size: var(--font-size-xs);
                    margin-top: 2px;
                    display: none;
                }
                .validation-error.visible {
                    display: block;
                }
                textarea.lib-dialog-prompt-input {
                    min-height: 80px;
                    resize: vertical;
                }
            </style>
            <div>
                <p style="margin: 0 0 4px 0;">${LibDialog._escapeHtml(message)}</p>
                ${inputHtml}
                ${required ? '<div class="validation-error">Dit veld is verplicht</div>' : ''}
            </div>
            <div slot="footer">
                <button class="btn-cancel" data-action="cancel">${LibDialog._escapeHtml(cancelText)}</button>
                <button class="${LibDialog._knopKlasse('btn-primary', options.confirmClass)}" data-action="confirm">${LibDialog._escapeHtml(confirmText)}</button>
            </div>
        `;

        targetBody.appendChild(dialog);

        // Store input reference
        const input = dialog.querySelector('#' + inputId);
        const validationMsg = dialog.querySelector('.validation-error');

        // Handle button clicks
        const cancelBtn = dialog.querySelector('[data-action="cancel"]');
        const confirmBtn = dialog.querySelector('[data-action="confirm"]');

        cancelBtn.addEventListener('click', () => {
            dialog._promptValue = null;
            dialog.close(false);
        });

        confirmBtn.addEventListener('click', () => {
            if (required && !input.value.trim()) {
                input.classList.add('invalid');
                if (validationMsg) validationMsg.classList.add('visible');
                input.focus();
                return;
            }
            dialog._promptValue = input.value;
            dialog.close(true);
        });

        // Clear validation on input
        if (required) {
            input.addEventListener('input', () => {
                if (input.value.trim()) {
                    input.classList.remove('invalid');
                    if (validationMsg) validationMsg.classList.remove('visible');
                }
            });
        }

        // Handle Enter key in input
        input.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' && !multiline) {
                e.preventDefault();
                confirmBtn.click();
            }
        });

        // Focus input when dialog opens
        return dialog.open().then(confirmed => {
            const value = confirmed ? dialog._promptValue : null;
            dialog.remove();
            return value;
        }).finally(() => {
            // Focus input after open animation
            setTimeout(() => {
                if (input && (document.body.contains(input) || targetBody.contains(input))) {
                    input.focus();
                    input.select();
                }
            }, 50);
        });
    }

    /**
     * De klassen van een knop in een vraag: de vaste (btn-primary, btn-cancel) plus wat de aanroeper meegeeft (confirmClass, de
     * class van een knop bij choice), zodat de site per soort knop een eigen opmaak of icoon kan geven. Alleen letters, cijfers,
     * - en _ (het komt in een attribuut).
     */
    static _knopKlasse(vast, extra) {
        const eigen = String(extra || '').split(/\s+/).filter(k => /^[A-Za-z][\w-]*$/.test(k));
        return [vast].concat(eigen).join(' ');
    }

    static _escapeHtml(str) {
        if (str === null || str === undefined) return '';
        const div = document.createElement('div');
        div.textContent = str;
        // Escape quotes too: this value is interpolated into attribute context
        // (placeholder="", value="", data-*="") as well as text.
        return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }

    /**
     * Detect if a string contains HTML tags
     * @param {string} str - The string to check
     * @returns {boolean} True if string appears to contain HTML
     */
    static _containsHtml(str) {
        if (!str || typeof str !== 'string') return false;
        // Match common HTML tags (opening tags with optional attributes)
        return /<[a-z][\s\S]*?>/i.test(str);
    }
}

// Register the component
// Open dialogs, bottom to top (see Stacking in the header). stack: show a dialog on top of another one as a stack.
LibDialog._open = [];
LibDialog.stack = false;
LibDialog.stackOffset = 24;
LibDialog.stackOffsetX = null;   // null: gelijk aan stackOffset

customElements.define('lib-dialog', LibDialog);

// Expose LibDialog globally for programmatic usage
window.LibDialog = LibDialog;

// =========================================================================
// Global Functions for Backward Compatibility
// =========================================================================
// Assigned to window, and through window.LibDialog: Safari 16 loses the class of this block inside a function declaration in the
// same block. The source then still finds window.LibDialog, but in the .min the class has another name ("Can't find variable: t").

/**
 * Display a styled confirm dialog
 * @param {string} message - The message to display
 * @param {Object} options - Configuration options
 * @returns {Promise<boolean>}
 */
window.libConfirm = function (message, options) {
    return window.LibDialog.confirm(message, options);
};

/**
 * Display a styled alert dialog
 * @param {string} message - The message to display
 * @param {Object} options - Configuration options
 * @returns {Promise<void>}
 */
window.libAlert = function (message, options) {
    return window.LibDialog.alert(message, options);
};

/**
 * Display a styled prompt dialog with an input field
 * @param {string} message - The message/question to display
 * @param {Object} options - Configuration options
 * @param {string} [options.title='Invoer'] - Dialog title
 * @param {string} [options.defaultValue=''] - Default input value
 * @param {string} [options.placeholder=''] - Input placeholder text
 * @param {string} [options.confirmText='Doorgaan'] - de actie op de knop, bv. 'Opslaan' (geen OK)
 * @param {string} [options.cancelText='Annuleren'] - Cancel button text
 * @param {string} [options.type='info'] - Dialog type (info, warning, danger, success)
 * @param {string} [options.inputType='text'] - Input type (text, number, email, etc.)
 * @param {boolean} [options.required=false] - Whether input is required
 * @param {boolean} [options.multiline=false] - Use textarea instead of input
 * @returns {Promise<string|null>} The input value, or null if cancelled
 */
window.libPrompt = function (message, options) {
    return window.LibDialog.prompt(message, options);
};

/**
 * Een vraag met meer dan twee knoppen; zie LibDialog.choice().
 * @returns {Promise<*>} de value van de gekozen knop, of null
 */
window.libChoice = function (message, options) {
    return window.LibDialog.choice(message, options);
};

} // End of LibDialog guard
