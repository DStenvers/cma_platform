/**
 * lib-toaster Web Component
 *
 * A toast notification system for displaying messages.
 * The element is created automatically on first use - no HTML needed.
 *
 * Usage:
 *   // Show toasts via global function (element created automatically):
 *   libToast.info('This is an info message');
 *   libToast.success('Saved successfully');
 *   libToast.warning('Please check your input');
 *   libToast.error('Something went wrong');
 *   libToast.clear(); // Clear all toasts
 *
 * Options (second argument, or third for show): a number is the duration, an object { duration, html, id }.
 *   libToast.info('Opgeslagen. <a href="/lijst.php">Naar de lijst</a>', { html: true, duration: 8000 });
 *   html: true zet de melding als HTML neer (een link, <strong>); script, style, iframe, on…-attributen en
 *   javascript:-links worden eruit gehaald. Zonder html blijft de melding tekst.
 *   id: een melding met dezelfde id vervangt de vorige, in plaats van eronder te komen. Zo blijft er bij een voorval dat
 *   vaker gemeld wordt één melding staan, en kan een vervolg ("weer beschikbaar") de eerste melding vervangen:
 *   libToast.warning('De website wordt bijgewerkt.', { id: 'onderhoud', duration: 0 }); later
 *   libToast.success('De website is weer beschikbaar.', { id: 'onderhoud' });
 *
 * Configuration (optional, call before first toast):
 *   libToast.configure({ position: 'bottom-right', duration: 5000 });
 *
 * Positions: top-right (default), top-left, bottom-right, bottom-left, top-center, bottom-center
 * Duration: Auto-dismiss duration in ms (default: 4000, 0 = no auto-dismiss)
 */

// Guard against double registration
if (!customElements.get('lib-toaster')) {

class LibToaster extends HTMLElement {
    static get observedAttributes() {
        return ['position', 'duration'];
    }

    constructor() {
        super();
        this.attachShadow({ mode: 'open' });
        this._duration = 4000;
        this._position = 'top-right';
        this._toasts = [];
    }

    connectedCallback() {
        // Adopt shared styles if available
        if (typeof LibSharedStyles !== 'undefined' && LibSharedStyles.isSupported()) {
            LibSharedStyles.adopt(this.shadowRoot, 'base', 'animation');
        }

        this._duration = parseInt(this.getAttribute('duration')) || 4000;
        this._position = this.getAttribute('position') || 'top-right';
        this.render();
    }

    attributeChangedCallback(name, oldValue, newValue) {
        if (oldValue === newValue) return;
        if (name === 'duration') {
            this._duration = parseInt(newValue) || 4000;
        } else if (name === 'position') {
            this._position = newValue || 'top-right';
            this.updatePosition();
        }
    }

    render() {
        this.shadowRoot.innerHTML = `
            <style>
                :host {
                    position: fixed;
                    z-index: 9998;
                    pointer-events: none;
                    display: flex;
                    flex-direction: column;
                    gap: 8px;
                    max-width: 400px;
                    padding: 16px;
                    box-sizing: border-box;
                }

                /* Positions */
                :host([position="top-right"]), :host(:not([position])) {
                    top: 0;
                    right: 0;
                }
                :host([position="top-left"]) {
                    top: 0;
                    left: 0;
                }
                :host([position="bottom-right"]) {
                    bottom: 0;
                    right: 0;
                    flex-direction: column-reverse;
                }
                :host([position="bottom-left"]) {
                    bottom: 0;
                    left: 0;
                    flex-direction: column-reverse;
                }
                :host([position="top-center"]) {
                    top: 0;
                    left: 50%;
                    transform: translateX(-50%);
                }
                :host([position="bottom-center"]) {
                    bottom: 0;
                    left: 50%;
                    transform: translateX(-50%);
                    flex-direction: column-reverse;
                }

                .toast {
                    display: flex;
                    align-items: flex-start;
                    gap: 10px;
                    padding: 12px 16px;
                    border-radius: 6px;
                    background: #333;
                    color: #fff;
                    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
                    font-size: var(--font-size-md);
                    line-height: 1.4;
                    box-shadow: 0 4px 12px rgba(0,0,0,0.2);
                    pointer-events: auto;
                    animation: slideIn 0.25s ease-out;
                    max-width: 100%;
                    word-break: break-word;
                    position: relative;
                    overflow: hidden;
                }

                .toast-timer {
                    position: absolute;
                    bottom: 0;
                    left: 0;
                    height: 2px;
                    background: rgba(255,255,255,0.5);
                    animation: timerShrink var(--toast-duration) linear forwards;
                }

                @keyframes timerShrink {
                    from { width: 100%; }
                    to { width: 0%; }
                }

                .toast.removing {
                    animation: slideOut 0.2s ease-in forwards;
                }

                @keyframes slideIn {
                    from {
                        opacity: 0;
                        transform: translateX(100%);
                    }
                    to {
                        opacity: 1;
                        transform: translateX(0);
                    }
                }

                @keyframes slideOut {
                    from {
                        opacity: 1;
                        transform: translateX(0);
                    }
                    to {
                        opacity: 0;
                        transform: translateX(100%);
                    }
                }

                :host([position="top-left"]) .toast,
                :host([position="bottom-left"]) .toast {
                    animation-name: slideInLeft;
                }
                :host([position="top-left"]) .toast.removing,
                :host([position="bottom-left"]) .toast.removing {
                    animation-name: slideOutLeft;
                }

                @keyframes slideInLeft {
                    from {
                        opacity: 0;
                        transform: translateX(-100%);
                    }
                    to {
                        opacity: 1;
                        transform: translateX(0);
                    }
                }

                @keyframes slideOutLeft {
                    from {
                        opacity: 1;
                        transform: translateX(0);
                    }
                    to {
                        opacity: 0;
                        transform: translateX(-100%);
                    }
                }

                :host([position="top-center"]) .toast,
                :host([position="bottom-center"]) .toast {
                    animation-name: slideInCenter;
                }
                :host([position="top-center"]) .toast.removing,
                :host([position="bottom-center"]) .toast.removing {
                    animation-name: slideOutCenter;
                }

                @keyframes slideInCenter {
                    from {
                        opacity: 0;
                        transform: translateY(-20px);
                    }
                    to {
                        opacity: 1;
                        transform: translateY(0);
                    }
                }

                @keyframes slideOutCenter {
                    from {
                        opacity: 1;
                        transform: translateY(0);
                    }
                    to {
                        opacity: 0;
                        transform: translateY(-20px);
                    }
                }

                /* Types */
                .toast.info {
                    background: #0369a1;
                }
                .toast.success {
                    background: #15803d;
                }
                .toast.warning {
                    background: #b45309;
                }
                .toast.error {
                    background: #b91c1c;
                }
                .toast.validation {
                    background: #475569;
                }

                .toast-icon {
                    flex-shrink: 0;
                    width: 20px;
                    height: 20px;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                }

                .toast-icon svg {
                    width: 18px;
                    height: 18px;
                    fill: currentColor;
                }

                .toast-content {
                    flex: 1;
                    min-width: 0;
                }

                /* Een link in een melding met html: dezelfde kleur als de tekst, onderstreept */
                .toast-content a {
                    color: inherit;
                    text-decoration: underline;
                    font-weight: 600;
                }

                .toast-close {
                    flex-shrink: 0;
                    background: none;
                    border: none;
                    color: inherit;
                    cursor: pointer;
                    padding: 0;
                    width: 20px;
                    height: 20px;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    opacity: 0.7;
                    transition: opacity 0.15s;
                }

                .toast-close:hover {
                    opacity: 1;
                }

                .toast-close svg {
                    width: 14px;
                    height: 14px;
                    fill: currentColor;
                }
            </style>
            <div id="container"></div>
        `;
    }

    updatePosition() {
        this.setAttribute('position', this._position);
    }

    /**
     * Get the highest z-index currently in use on the page
     * @returns {number} The highest z-index found
     */
    getHighestZIndex() {
        // De gedeelde zoektocht van library.js telt ook de shadow DOM mee (een open lib-dialog zet zijn z-index daar): zonder die
        // kwam een melding onder een dialoog.
        if (typeof lib_getMaxZIndex === 'function') {
            return Math.min(lib_getMaxZIndex(document), 2147483646);
        }
        let highest = 0;
        const elements = document.querySelectorAll('*');
        elements.forEach(el => {
            const style = getComputedStyle(el);
            const zIndex = parseInt(style.zIndex, 10);
            if (!isNaN(zIndex) && zIndex > highest) {
                highest = zIndex;
            }
        });
        return highest;
    }

    // duration: aantal ms, of een object { duration, html, id } (zie de kop van dit bestand).
    show(message, type = 'info', duration) {
        let html = false;
        let id = '';
        if (duration && typeof duration === 'object') {
            html = !!duration.html;
            id = duration.id ? String(duration.id) : '';
            duration = duration.duration;
        }
        const container = this.shadowRoot.getElementById('container');
        if (!container) return;

        // Ensure toaster is above everything else
        const highestZ = this.getHighestZIndex();
        const newZ = highestZ + 1;
        this.style.zIndex = newZ;

        // Een melding met een id vervangt de vorige met dezelfde id, meteen (zonder de animatie van wegklikken).
        if (id) {
            this._toasts.filter(t => t.dataset.id === id).forEach(t => {
                t.remove();
                this._toasts.splice(this._toasts.indexOf(t), 1);
            });
        }

        const toast = document.createElement('div');
        toast.className = `toast ${type}`;
        if (id) toast.dataset.id = id;

        const icon = this.getIcon(type);
        toast.innerHTML = `
            <span class="toast-icon">${icon}</span>
            <span class="toast-content">${html ? this.sanitizeHtml(message) : this.escapeHtml(message)}</span>
            <button class="toast-close" title="Sluiten">
                <svg viewBox="0 0 24 24"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>
            </button>
        `;

        const closeBtn = toast.querySelector('.toast-close');
        closeBtn.addEventListener('click', () => this.removeToast(toast));

        container.appendChild(toast);
        this._toasts.push(toast);

        // Auto-dismiss with timer gauge
        const dismissDuration = duration !== undefined ? duration : this._duration;
        if (dismissDuration > 0) {
            const timer = document.createElement('div');
            timer.className = 'toast-timer';
            timer.style.setProperty('--toast-duration', dismissDuration + 'ms');
            toast.appendChild(timer);
            setTimeout(() => this.removeToast(toast), dismissDuration);
        }

        return toast;
    }

    removeToast(toast) {
        if (!toast || !toast.parentNode) return;

        toast.classList.add('removing');
        setTimeout(() => {
            if (toast.parentNode) {
                toast.parentNode.removeChild(toast);
            }
            const idx = this._toasts.indexOf(toast);
            if (idx > -1) {
                this._toasts.splice(idx, 1);
            }
        }, 200);
    }

    clear() {
        this._toasts.forEach(toast => this.removeToast(toast));
    }

    getIcon(type) {
        switch (type) {
            case 'success':
                return '<svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>';
            case 'warning':
                return '<svg viewBox="0 0 24 24"><path d="M1 21h22L12 2 1 21zm12-3h-2v-2h2v2zm0-4h-2v-4h2v4z"/></svg>';
            case 'error':
                return '<svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/></svg>';
            case 'validation':
                return '<svg viewBox="0 0 24 24"><path d="M19 3h-4.18C14.4 1.84 13.3 1 12 1s-2.4.84-2.82 2H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-7 0c.55 0 1 .45 1 1s-.45 1-1 1-1-.45-1-1 .45-1 1-1zm2 14H7v-2h7v2zm3-4H7v-2h10v2zm0-4H7V7h10v2z"/></svg>';
            case 'info':
            default:
                return '<svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-6h2v6zm0-8h-2V7h2v2z"/></svg>';
        }
    }

    // HTML van de aanroeper, zonder wat iets uitvoert: script/style/iframe/object/embed, on…-attributen, javascript:-links.
    sanitizeHtml(html) {
        const tpl = document.createElement('template');
        tpl.innerHTML = String(html ?? '');
        tpl.content.querySelectorAll('script, style, iframe, object, embed, link, meta').forEach(el => el.remove());
        tpl.content.querySelectorAll('*').forEach(el => {
            for (const attr of Array.from(el.attributes)) {
                const naam = attr.name.toLowerCase();
                const waarde = attr.value.replace(/[\s\u0000-\u001f]/g, '').toLowerCase();
                if (naam.startsWith('on') || ((naam === 'href' || naam === 'src' || naam === 'xlink:href' || naam === 'formaction') && /^(javascript|vbscript|data):/.test(waarde))) {
                    el.removeAttribute(attr.name);
                }
            }
        });
        const div = document.createElement('div');
        div.appendChild(tpl.content);
        return div.innerHTML;
    }

    escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }
}

customElements.define('lib-toaster', LibToaster);

} // End guard against double registration

// Lazy initialization - create element on first use
(function() {
    'use strict';

    let _instance = null;
    let _config = { position: 'top-right', duration: 4000 };

    function getInstance() {
        if (!_instance) {
            // Check if one already exists in DOM (backward compatibility)
            _instance = document.querySelector('lib-toaster');
            if (!_instance) {
                _instance = document.createElement('lib-toaster');
                _instance.setAttribute('position', _config.position);
                _instance.setAttribute('duration', _config.duration);
                document.body.appendChild(_instance);
            }
        }
        return _instance;
    }

    const TYPES = ['info', 'success', 'warning', 'error', 'validation'];

    // Global API - available immediately, creates element on first use
    window.libToast = {
        // Entry point for callers whose type is a variable. A type outside the four
        // known ones would render an unstyled toast, so it lands on 'info'.
        show: function(msg, type, duration) {
            return getInstance().show(msg, TYPES.includes(type) ? type : 'info', duration);
        },
        // duration: aantal ms, of { duration, html, id } (zie de kop van dit bestand).
        info: function(msg, duration) { return getInstance().show(msg, 'info', duration); },
        success: function(msg, duration) { return getInstance().show(msg, 'success', duration); },
        warning: function(msg, duration) { return getInstance().show(msg, 'warning', duration); },
        error: function(msg, duration) { return getInstance().show(msg, 'error', duration); },
        validation: function(msg, duration) { return getInstance().show(msg, 'validation', duration); },
        clear: function() { if (_instance) _instance.clear(); },
        configure: function(options) {
            if (options.position) _config.position = options.position;
            if (options.duration !== undefined) _config.duration = options.duration;
            // Apply to existing instance if already created
            if (_instance) {
                if (options.position) _instance.setAttribute('position', options.position);
                if (options.duration !== undefined) _instance.setAttribute('duration', options.duration);
            }
        }
    };
})();
