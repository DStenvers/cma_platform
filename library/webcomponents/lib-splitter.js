/**
 * lib-splitter Web Component (geen Shadow DOM)
 *
 * Twee vlakken naast elkaar: een hoofdvlak en een zijbalk, met daartussen een greep. De greep is sleepbaar (de breedte van de
 * zijbalk, als percentage van de totale breedte) en heeft een knop die met één klik de hele zijbalk toont of verbergt. Verborgen
 * blijft er een smalle strook over met de naam van de zijbalk, zodat duidelijk is dat er iets te openen is.
 *
 * Gebruik:
 *   <lib-splitter label="Kerngetallen" size="40" storage-key="lokalenplanning">
 *       <div>hoofdvlak</div>
 *       <div data-splitter-side>zijbalk</div>
 *   </lib-splitter>
 *
 * Attributen:
 *   - label:       naam van de zijbalk, voor de strook en de tooltips ("Kerngetallen verbergen"); standaard "Zijbalk"
 *   - side:        right (standaard) of left: aan welke kant de zijbalk staat
 *   - size:        breedte van de zijbalk in procenten van de totale breedte (standaard 40)
 *   - min / max:   grenzen bij het slepen, in procenten (standaard 15 en 75); slepen tot ver onder min verbergt de zijbalk
 *   - collapsed:   de zijbalk is verborgen
 *   - storage-key: onthoudt breedte en open/dicht per gebruiker (localStorage), onder deze naam
 *   - remember:    wat storage-key onthoudt: all (standaard, breedte en open/dicht) of collapsed (alleen open/dicht; de breedte
 *                  begint bij elke keer laden op size)
 *   - stack-below: onder deze breedte (px) van de splitter staan de vlakken onder elkaar en is de greep alleen een knop
 *
 * Eigenschappen en methoden: size, collapsed, toggle().
 *
 * Gebeurtenissen (bubbelen):
 *   - lib-splitter-change: na slepen, klikken of een toets; detail: { size, collapsed }. Gebruik dit om iets dat zijn
 *     breedte zelf berekent (een kalender, een grafiek) opnieuw te laten tekenen.
 *
 * Toetsenbord op de greep: pijl links/rechts verschuift 2%, Home/End naar min/max, Enter of spatie toont of verbergt.
 * De opmaak staat in library/css/lib-components.css; de breedte gaat via de CSS-variabele --lib-splitter-size. Knop en naam blijven
 * bij het scrollen in beeld (sticky); heeft de pagina een vaste kopbalk, zet dan --lib-splitter-sticky-top op zijn hoogte.
 */
if (!customElements.get('lib-splitter')) {

class LibSplitter extends HTMLElement {
    static get observedAttributes() {
        return ['size', 'collapsed', 'label', 'side'];
    }

    constructor() {
        super();
        this._rendered = false;
        this._size = 40;
        this._sleep = null;
        this._ro = null;
    }

    get label() { return this.getAttribute('label') || 'Zijbalk'; }
    get side() { return this.getAttribute('side') === 'left' ? 'left' : 'right'; }
    get min() { return this._getal('min', 15); }
    get max() { return this._getal('max', 75); }

    _getal(naam, standaard) {
        const v = parseFloat(this.getAttribute(naam));
        return isFinite(v) ? v : standaard;
    }

    get size() { return this._size; }
    set size(v) {
        const n = Math.max(this.min, Math.min(this.max, parseFloat(v)));
        if (!isFinite(n)) return;
        this._size = Math.round(n * 10) / 10;
        this.style.setProperty('--lib-splitter-size', this._size + '%');
        this._werkAriaBij();
    }

    get collapsed() { return this.hasAttribute('collapsed'); }
    set collapsed(v) {
        if (v) this.setAttribute('collapsed', ''); else this.removeAttribute('collapsed');
    }

    connectedCallback() {
        // Staat het script vóór het element (in de head), dan komt connectedCallback al bij de openingstag, nog zonder kinderen:
        // pas na het inlezen van de pagina zijn hoofdvlak en zijbalk er.
        if (!this._rendered && document.readyState === 'loading') {
            if (!this._wacht) {
                this._wacht = true;
                document.addEventListener('DOMContentLoaded', () => { this._wacht = false; if (this.isConnected) this.connectedCallback(); }, { once: true });
            }
            return;
        }
        if (!this._rendered) {
            this._render();
            this._rendered = true;
        }
        const opgeslagen = this._lees();
        const breedteOnthouden = this.getAttribute('remember') !== 'collapsed';
        this.size = breedteOnthouden && opgeslagen && isFinite(opgeslagen.size) ? opgeslagen.size : this._getal('size', 40);
        if (opgeslagen && typeof opgeslagen.collapsed === 'boolean') this.collapsed = opgeslagen.collapsed;
        this._werkAriaBij();
        if (this.hasAttribute('stack-below') && typeof ResizeObserver === 'function' && !this._ro) {
            this._ro = new ResizeObserver(() => this._stapel());
            this._ro.observe(this);
        }
        this._stapel();
    }

    disconnectedCallback() {
        if (this._ro) { this._ro.disconnect(); this._ro = null; }
    }

    attributeChangedCallback(naam, oud, nieuw) {
        if (!this._rendered || oud === nieuw) return;
        if (naam === 'size') this.size = nieuw;
        this._werkAriaBij();
    }

    /** Toont of verbergt de hele zijbalk. */
    toggle() {
        this.collapsed = !this.collapsed;
        this._klaar();
    }

    _render() {
        const kinderen = Array.from(this.children).filter((el) => el.tagName !== 'TEMPLATE');
        this._zij = kinderen.find((el) => el.hasAttribute('data-splitter-side')) || kinderen[1] || null;
        this._hoofd = kinderen.find((el) => el !== this._zij) || null;
        if (this._hoofd) this._hoofd.classList.add('lib-splitter__main');
        if (this._zij) {
            this._zij.classList.add('lib-splitter__side');
            if (!this._zij.id) this._zij.id = 'lib-splitter-zij-' + Math.random().toString(36).slice(2, 9);
        }

        const greep = document.createElement('div');
        greep.className = 'lib-splitter__handle';
        greep.setAttribute('role', 'separator');
        greep.setAttribute('aria-orientation', 'vertical');
        greep.tabIndex = 0;
        if (this._zij) greep.setAttribute('aria-controls', this._zij.id);
        greep.innerHTML = '<button type="button" class="lib-splitter__toggle" tabindex="-1"><span class="lib-splitter__chevron" aria-hidden="true"></span></button>' +
            '<span class="lib-splitter__label"></span>';
        this._greep = greep;
        this._knop = greep.querySelector('.lib-splitter__toggle');
        this._labelEl = greep.querySelector('.lib-splitter__label');
        // De greep staat tussen de vlakken; de volgorde links/rechts regelt de CSS (side="left" draait de rij om).
        if (this._zij) this.insertBefore(greep, this._zij); else this.appendChild(greep);

        this._knop.addEventListener('click', (e) => { e.stopPropagation(); this.toggle(); greep.focus({ preventScroll: true }); });
        greep.addEventListener('pointerdown', (e) => this._begin(e));
        greep.addEventListener('keydown', (e) => this._toets(e));
    }

    _werkAriaBij() {
        if (!this._greep) return;
        const dicht = this.collapsed;
        const tekst = this.label + (dicht ? ' tonen' : ' verbergen');
        this._greep.setAttribute('aria-label', tekst);
        this._greep.setAttribute('aria-valuemin', String(this.min));
        this._greep.setAttribute('aria-valuemax', String(this.max));
        this._greep.setAttribute('aria-valuenow', String(dicht ? 0 : this._size));
        this._greep.setAttribute('aria-expanded', String(!dicht));
        this._greep.title = tekst + (this._gestapeld ? '' : '; sleep om de breedte te veranderen');
        this._knop.setAttribute('aria-label', tekst);
        this._labelEl.textContent = this.label;
        if (this._zij) this._zij.hidden = dicht;
    }

    /** Onder stack-below: onder elkaar, de greep wordt een balk met alleen de knop. */
    _stapel() {
        const grens = this._getal('stack-below', 0);
        const gestapeld = grens > 0 && this.getBoundingClientRect().width > 0 && this.getBoundingClientRect().width < grens;
        if (gestapeld !== this._gestapeld) {
            this._gestapeld = gestapeld;
            this.classList.toggle('lib-splitter--stacked', gestapeld);
            if (this._greep) this._greep.setAttribute('aria-orientation', gestapeld ? 'horizontal' : 'vertical');
            this._werkAriaBij();
        }
    }

    _begin(e) {
        if (e.button !== 0 || e.target.closest('.lib-splitter__toggle')) return;
        e.preventDefault();
        const vak = this.getBoundingClientRect();
        this._sleep = { x: e.clientX, vak: vak, bewogen: false, wasDicht: this.collapsed };
        try { this._greep.setPointerCapture(e.pointerId); } catch (err) { /* jsdom of een oude browser */ }
        const beweeg = (ev) => this._beweeg(ev);
        const los = (ev) => {
            this._greep.removeEventListener('pointermove', beweeg);
            this._greep.removeEventListener('pointerup', los);
            this._greep.removeEventListener('pointercancel', los);
            this._los(ev);
        };
        this._greep.addEventListener('pointermove', beweeg);
        this._greep.addEventListener('pointerup', los);
        this._greep.addEventListener('pointercancel', los);
    }

    _beweeg(e) {
        const s = this._sleep;
        if (!s || this._gestapeld) return;
        if (!s.bewogen && Math.abs(e.clientX - s.x) < 4) return;
        s.bewogen = true;
        this.classList.add('lib-splitter--dragging');
        const pct = this._procent(e.clientX, s.vak);
        // Ver onder het minimum: de zijbalk gaat dicht (bij loslaten); anders volgt de breedte de muis.
        s.dicht = pct < this.min / 2;
        if (!s.dicht) {
            if (this.collapsed) this.collapsed = false;
            this.size = pct;
        } else if (!this.collapsed) {
            this.collapsed = true;
        }
    }

    _los() {
        const s = this._sleep;
        this._sleep = null;
        this.classList.remove('lib-splitter--dragging');
        if (!s) return;
        if (!s.bewogen) {
            // Een klik op de greep zonder te slepen: alles of niets.
            this.toggle();
            return;
        }
        this._klaar();
    }

    /** Breedte van de zijbalk in procenten bij muispositie x. */
    _procent(x, vak) {
        if (!vak.width) return this._size;
        return this.side === 'right' ? (vak.right - x) / vak.width * 100 : (x - vak.left) / vak.width * 100;
    }

    _toets(e) {
        const stap = 2;
        const groter = this.side === 'right' ? 'ArrowLeft' : 'ArrowRight';
        const kleiner = this.side === 'right' ? 'ArrowRight' : 'ArrowLeft';
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            this.toggle();
            return;
        }
        if (this._gestapeld) return;
        let nieuw = null;
        if (e.key === groter) nieuw = this._size + stap;
        else if (e.key === kleiner) nieuw = this._size - stap;
        else if (e.key === 'Home') nieuw = this.min;
        else if (e.key === 'End') nieuw = this.max;
        if (nieuw === null) return;
        e.preventDefault();
        this.collapsed = false;
        this.size = nieuw;
        this._klaar();
    }

    /** Na een wijziging: bewaren en melden. */
    _klaar() {
        this._werkAriaBij();
        this._bewaar();
        this.dispatchEvent(new CustomEvent('lib-splitter-change', { bubbles: true, detail: { size: this._size, collapsed: this.collapsed } }));
    }

    _sleutel() {
        const k = this.getAttribute('storage-key');
        return k ? 'lib-splitter:' + k : null;
    }

    _lees() {
        const k = this._sleutel();
        if (!k) return null;
        try { return JSON.parse(window.localStorage.getItem(k) || 'null'); } catch (e) { return null; }
    }

    _bewaar() {
        const k = this._sleutel();
        if (!k) return;
        try { window.localStorage.setItem(k, JSON.stringify({ size: this._size, collapsed: this.collapsed })); } catch (e) { /* privémodus */ }
    }
}

customElements.define('lib-splitter', LibSplitter);

} // einde guard
