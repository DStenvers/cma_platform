/**
 * lib-table.js - Table Web Components
 *
 * Contains two components:
 *
 * 1. LibDataTable (<lib-data-table>) - High-Performance JSON Data Table
 *    - Virtual scrolling (only renders visible rows)
 *    - JSON data transport (not HTML)
 *    - Client-side filtering, sorting, pagination
 *    - Column resizing with localStorage persistence
 *    - Column reordering via drag-drop
 *    - Infinite scroll with server-side pagination
 *    - Shadow DOM encapsulation
 *
 * 2. LibTable (<lib-table>) - HTML Table Wrapper
 *    - Wraps existing HTML tables
 *    - Adds filtering, sorting, export
 *    - Consistent styling
 *
 * Usage LibDataTable:
 * <lib-data-table
 *   data-url="api/form_subform.php?formId=12&parentId=34&subform=0"
 *   data-form-id="123"
 *   page-size="50"
 *   density="normal"
 *   sortable
 *   filterable
 *   resizable
 *   reorderable>
 * </lib-data-table>
 *
 * Usage LibTable:
 * <lib-table>
 *   <table>...</table>
 * </lib-table>
 */

// Guard against double registration
// Default page size: LIST_PAGE_SIZE (window.CMA.settings, injected by the CMA), else 50.
function libTableDefaultPageSize() {
    var s = window.CMA && window.CMA.settings;
    return (s && parseInt(s.listPageSize, 10)) || 50;
}

if (!customElements.get('lib-data-table')) {

class LibDataTable extends HTMLElement {
    // Private state
    #state = {
        rows: [],           // All loaded rows (in-memory)
        filteredRows: [],   // Rows after applying filters
        columns: [],        // Column definitions
        filters: {},        // Active filters per column
        sort: { column: null, direction: 'asc' },
        selection: new Set(),
        visibleRange: { start: 0, end: 50 },
        totalCount: 0,
        hasMore: false,
        lastId: null,
        isLoading: false
    };

    // Configuration
    #config = {
        pageSize: libTableDefaultPageSize(),
        rowHeight: 36,
        bufferRows: 10,     // Extra rows to render above/below viewport
        formId: null,
        dataUrl: null,
        sortable: true,
        filterable: true,
        resizable: true,
        reorderable: true,
        selectable: false,
        virtualScroll: true,
        density: 'normal'   // 'compact', 'normal', 'comfortable'
    };

    // Density settings: rowHeight and cellPadding
    #densitySettings = {
        compact: { rowHeight: 28, cellPadding: '4px 8px' },
        normal: { rowHeight: 36, cellPadding: '8px 12px' },
        comfortable: { rowHeight: 48, cellPadding: '12px 16px' }
    };

    // DOM references
    #elements = {
        container: null,
        header: null,
        body: null,
        footer: null,
        scrollContainer: null,
        loadingIndicator: null
    };

    // Preferences (localStorage)
    #preferences = {
        columnWidths: {},
        columnOrder: [],
        hiddenColumns: []
    };

    // Event handlers (for cleanup)
    #handlers = {};

    // Observes container size changes so the table always fills the available
    // space (virtual viewport recomputes its visible range when the container
    // grows/shrinks - e.g. switching the form list from tree to full-width table).
    #resizeObserver = null;

    // Resize state
    #resizeState = null;

    // Drag state
    #dragState = null;

    constructor() {
        super();
        this.attachShadow({ mode: 'open' });
    }

    // =========================================================================
    // Lifecycle
    // =========================================================================

    connectedCallback() {
        this.#parseAttributes();
        this.#loadPreferences();
        this.#render();
        this.#bindEvents();

        // Auto-load data if URL provided
        if (this.#config.dataUrl) {
            this.load();
        }
    }

    disconnectedCallback() {
        this.#cleanup();
    }

    static get observedAttributes() {
        return ['data-url', 'data-form-id', 'page-size'];
    }

    attributeChangedCallback(name, oldValue, newValue) {
        if (oldValue === newValue) return;

        switch (name) {
            case 'data-url':
                this.#config.dataUrl = newValue;
                break;
            case 'data-form-id':
                this.#config.formId = newValue;
                this.#loadPreferences();
                break;
            case 'page-size':
                this.#config.pageSize = parseInt(newValue) || libTableDefaultPageSize();
                break;
        }
    }

    // =========================================================================
    // Public API
    // =========================================================================

    /**
     * Load data from server
     * @param {Object} options - { append: false, filters: {} }
     */
    async load(options = {}) {
        if (this.#state.isLoading) return;

        this.#state.isLoading = true;
        this.#showLoading();

        try {
            const params = new URLSearchParams();
            params.set('pageSize', this.#config.pageSize);

            if (options.append && this.#state.lastId) {
                params.set('lastId', this.#state.lastId);
            }

            if (this.#config.formId) {
                params.set('formId', this.#config.formId);
            }

            // Add filters
            const filters = options.filters || this.#state.filters;
            if (Object.keys(filters).length > 0) {
                params.set('filters', JSON.stringify(filters));
            }

            // Add sort
            if (this.#state.sort.column) {
                params.set('sortColumn', this.#state.sort.column);
                params.set('sortDirection', this.#state.sort.direction);
            }

            const url = `${this.#config.dataUrl}&${params}`;
            const response = await fetch(url);
            const data = await response.json();

            if (data.success) {
                if (options.append) {
                    this.#state.rows = [...this.#state.rows, ...data.rows];
                } else {
                    this.#state.rows = data.rows || [];
                    if (data.columns) {
                        this.#state.columns = this.#applyColumnPreferences(data.columns);
                    }
                }

                this.#state.totalCount = data.totalCount || this.#state.rows.length;
                this.#state.hasMore = data.hasMore || false;
                this.#state.lastId = data.lastId || null;

                this.#applyFiltersAndSort();
                this.#renderContent();

                // Dispatch data-loaded event
                this.#dispatchEvent('data-loaded', {
                    rowCount: this.#state.rows.length,
                    totalCount: this.#state.totalCount,
                    hasMore: this.#state.hasMore
                });
            } else {
                this.#showError(data.error || 'Failed to load data');
            }
        } catch (error) {
            console.error('LibDataTable load error:', error);
            this.#showError('Network error');
        } finally {
            this.#state.isLoading = false;
            this.#hideLoading();
        }
    }

    /**
     * Set data directly (without fetching)
     * @param {Array} rows - Array of row objects
     * @param {Array} columns - Optional column definitions
     */
    setData(rows, columns = null) {
        this.#state.rows = rows || [];
        if (columns) {
            this.#state.columns = this.#applyColumnPreferences(columns);
        }
        this.#state.totalCount = this.#state.rows.length;
        this.#state.hasMore = false;
        this.#applyFiltersAndSort();
        this.#renderContent();
    }

    /**
     * Set column definitions
     * @param {Array} columns - [{name, caption, type, width, sortable, filterable}]
     */
    setColumns(columns) {
        this.#state.columns = this.#applyColumnPreferences(columns);
        this.#renderHeader();
        this.#renderBody();
    }

    /**
     * Apply a filter
     * @param {string} column - Column name
     * @param {*} value - Filter value (null to clear)
     */
    setFilter(column, value) {
        if (value === null || value === undefined || value === '') {
            delete this.#state.filters[column];
        } else {
            this.#state.filters[column] = value;
        }
        this.#applyFiltersAndSort();
        this.#renderBody();
        this.#dispatchEvent('filter-change', { filters: this.#state.filters });
    }

    /**
     * Clear all filters
     */
    clearFilters() {
        this.#state.filters = {};
        this.#applyFiltersAndSort();
        this.#renderBody();
        this.#dispatchEvent('filter-change', { filters: {} });
    }

    /**
     * Set sort column
     * @param {string} column - Column name
     * @param {string} direction - 'asc' or 'desc'
     */
    setSort(column, direction = 'asc') {
        this.#state.sort = { column, direction };
        this.#applyFiltersAndSort();
        this.#renderBody();
        this.#updateSortIndicators();
        this.#dispatchEvent('sort-change', { sort: this.#state.sort });
    }

    /**
     * Get selected row IDs
     * @returns {Array}
     */
    getSelection() {
        return Array.from(this.#state.selection);
    }

    /**
     * Set selection
     * @param {Array} ids - Row IDs to select
     */
    setSelection(ids) {
        this.#state.selection = new Set(ids);
        this.#renderBody();
        this.#dispatchEvent('selection-change', { selection: this.getSelection() });
    }

    /**
     * Refresh data from server
     */
    refresh() {
        this.#state.lastId = null;
        this.load();
    }

    /**
     * Get current state (for debugging/persistence)
     */
    getState() {
        return {
            rowCount: this.#state.rows.length,
            filteredCount: this.#state.filteredRows.length,
            filters: { ...this.#state.filters },
            sort: { ...this.#state.sort },
            selection: this.getSelection(),
            density: this.#config.density
        };
    }

    /**
     * Set display density
     * @param {string} density - 'compact', 'normal', or 'comfortable'
     */
    setDensity(density) {
        if (!this.#densitySettings[density]) return;

        this.#setDensity(density, true);

        // Update button active states
        this.shadowRoot.querySelectorAll('.density-btn').forEach(btn => {
            btn.classList.toggle('active', btn.dataset.density === density);
        });

        this.#dispatchEvent('density-change', { density });
    }

    /**
     * Get current density
     * @returns {string}
     */
    getDensity() {
        return this.#config.density;
    }

    // =========================================================================
    // Private: Initialization
    // =========================================================================

    #parseAttributes() {
        this.#config.dataUrl = this.getAttribute('data-url');
        this.#config.formId = this.getAttribute('data-form-id');
        this.#config.pageSize = parseInt(this.getAttribute('page-size')) || libTableDefaultPageSize();
        this.#config.sortable = this.hasAttribute('sortable');
        this.#config.filterable = this.hasAttribute('filterable');
        this.#config.resizable = this.hasAttribute('resizable');
        this.#config.reorderable = this.hasAttribute('reorderable');
        this.#config.selectable = this.hasAttribute('selectable');
        this.#config.virtualScroll = !this.hasAttribute('no-virtual-scroll');

        // Density: compact, normal, comfortable
        const density = this.getAttribute('density') || 'normal';
        this.#setDensity(density, false);
    }

    #setDensity(density, rerender = true) {
        if (!this.#densitySettings[density]) density = 'normal';
        this.#config.density = density;
        this.#config.rowHeight = this.#densitySettings[density].rowHeight;

        // Save to preferences
        if (this.#config.formId) {
            this.#preferences.density = density;
            this.#savePreferences();
        }

        if (rerender && this.#elements.container) {
            // Update CSS variable for padding
            this.#elements.container.style.setProperty('--cell-padding', this.#densitySettings[density].cellPadding);
            // Re-render body for new row heights
            this.#renderBody();
        }
    }

    #loadPreferences() {
        if (!this.#config.formId) return;

        try {
            const key = `lib_table_prefs_${this.#config.formId}`;
            const stored = localStorage.getItem(key);
            if (stored) {
                const prefs = JSON.parse(stored);
                this.#preferences = { ...this.#preferences, ...prefs };

                // Restore density from preferences
                if (prefs.density && this.#densitySettings[prefs.density]) {
                    this.#config.density = prefs.density;
                    this.#config.rowHeight = this.#densitySettings[prefs.density].rowHeight;
                }
            }
        } catch (e) {
            console.warn('LibDataTable: Failed to load preferences', e);
        }
    }

    #savePreferences() {
        if (!this.#config.formId) return;

        try {
            const key = `lib_table_prefs_${this.#config.formId}`;
            localStorage.setItem(key, JSON.stringify(this.#preferences));
        } catch (e) {
            console.warn('LibDataTable: Failed to save preferences', e);
        }
    }

    #applyColumnPreferences(columns) {
        // Apply stored widths
        columns.forEach(col => {
            if (this.#preferences.columnWidths[col.name]) {
                col.width = this.#preferences.columnWidths[col.name];
            }
        });

        // Apply stored order
        if (this.#preferences.columnOrder.length > 0) {
            const orderMap = {};
            this.#preferences.columnOrder.forEach((name, index) => {
                orderMap[name] = index;
            });

            columns.sort((a, b) => {
                const aIndex = orderMap[a.name] ?? 999;
                const bIndex = orderMap[b.name] ?? 999;
                return aIndex - bIndex;
            });
        }

        // Apply hidden columns
        columns.forEach(col => {
            col.hidden = this.#preferences.hiddenColumns.includes(col.name);
        });

        return columns;
    }

    // =========================================================================
    // Private: Rendering
    // =========================================================================

    #render() {
        const density = this.#config.density;
        this.shadowRoot.innerHTML = `
            <style>${this.#getStyles()}</style>
            <div class="lib-table-container" style="--cell-padding: ${this.#densitySettings[density].cellPadding}">
                <div class="lib-table-header"></div>
                <div class="lib-table-scroll-container">
                    <div class="lib-table-body"></div>
                </div>
                <div class="lib-table-footer">
                    <span class="lib-table-count"></span>
                    <div class="lib-table-density">
                        <button class="density-btn${density === 'compact' ? ' active' : ''}" data-density="compact" title="Compact">
                            <svg width="16" height="16" viewBox="0 0 16 16" fill="currentColor"><rect x="2" y="3" width="12" height="2"/><rect x="2" y="7" width="12" height="2"/><rect x="2" y="11" width="12" height="2"/></svg>
                        </button>
                        <button class="density-btn${density === 'normal' ? ' active' : ''}" data-density="normal" title="Normaal">
                            <svg width="16" height="16" viewBox="0 0 16 16" fill="currentColor"><rect x="2" y="2" width="12" height="3"/><rect x="2" y="7" width="12" height="3"/><rect x="2" y="12" width="12" height="3"/></svg>
                        </button>
                        <button class="density-btn${density === 'comfortable' ? ' active' : ''}" data-density="comfortable" title="Ruim">
                            <svg width="16" height="16" viewBox="0 0 16 16" fill="currentColor"><rect x="2" y="1" width="12" height="4"/><rect x="2" y="6" width="12" height="4"/><rect x="2" y="11" width="12" height="4"/></svg>
                        </button>
                    </div>
                    <span class="lib-table-loading">Laden...</span>
                </div>
            </div>
        `;

        this.#elements.container = this.shadowRoot.querySelector('.lib-table-container');
        this.#elements.header = this.shadowRoot.querySelector('.lib-table-header');
        this.#elements.scrollContainer = this.shadowRoot.querySelector('.lib-table-scroll-container');
        this.#elements.body = this.shadowRoot.querySelector('.lib-table-body');
        this.#elements.footer = this.shadowRoot.querySelector('.lib-table-footer');
        this.#elements.loadingIndicator = this.shadowRoot.querySelector('.lib-table-loading');

        // Bind density button events
        this.shadowRoot.querySelectorAll('.density-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                const newDensity = btn.dataset.density;
                this.setDensity(newDensity);
            });
        });
    }

    #renderContent() {
        this.#renderHeader();
        this.#renderBody();
        this.#updateFooter();
    }

    #renderHeader() {
        const columns = this.#state.columns.filter(c => !c.hidden);
        if (columns.length === 0) return;

        let html = '<div class="lib-table-row lib-table-header-row">';

        // Selection checkbox column
        if (this.#config.selectable) {
            html += `<div class="lib-table-cell lib-table-cell-checkbox">
                <input type="checkbox" class="select-all">
            </div>`;
        }

        columns.forEach((col, index) => {
            const width = col.width ? `width:${col.width}px;min-width:${col.width}px;` : '';
            const sortable = this.#config.sortable && col.sortable !== false ? 'sortable' : '';
            const sortDir = this.#state.sort.column === col.name ? this.#state.sort.direction : '';
            const numericClass = this.#isNumericType(col.type) ? 'numeric' : '';

            html += `
                <div class="lib-table-cell lib-table-header-cell ${sortable} ${numericClass}"
                     data-field="${col.name}"
                     data-index="${index}"
                     style="${width}"
                     draggable="${this.#config.reorderable}">
                    <span class="lib-table-header-text">${this.#escapeHtml(col.caption || col.name)}</span>
                    ${sortable ? `<span class="lib-table-sort-icon" data-dir="${sortDir}"></span>` : ''}
                    ${this.#config.filterable && col.filterable !== false ? this.#renderFilterDropdown(col) : ''}
                    ${this.#config.resizable ? '<div class="lib-table-resize-handle"></div>' : ''}
                </div>
            `;
        });

        html += '</div>';
        this.#elements.header.innerHTML = html;
    }

    #renderFilterDropdown(col) {
        return `
            <div class="lib-table-filter-dropdown">
                <span class="lib-table-filter-icon"></span>
                <div class="lib-table-filter-content">
                    <input type="text" class="lib-table-filter-search" placeholder="Zoeken..." data-field="${col.name}">
                    <div class="lib-table-filter-options"></div>
                </div>
            </div>
        `;
    }

    #renderBody() {
        const rows = this.#state.filteredRows;
        const columns = this.#state.columns.filter(c => !c.hidden);

        if (rows.length === 0) {
            this.#elements.body.innerHTML = '<div class="lib-table-empty">Geen gegevens</div>';
            return;
        }

        if (this.#config.virtualScroll) {
            this.#renderVirtualBody(rows, columns);
        } else {
            this.#renderFullBody(rows, columns);
        }
    }

    #renderVirtualBody(rows, columns) {
        const containerHeight = this.#elements.scrollContainer.clientHeight || 400;
        const rowHeight = this.#config.rowHeight;
        const totalHeight = rows.length * rowHeight;
        const buffer = this.#config.bufferRows;

        // Calculate visible range
        const scrollTop = this.#elements.scrollContainer.scrollTop || 0;
        const startIndex = Math.max(0, Math.floor(scrollTop / rowHeight) - buffer);
        const endIndex = Math.min(rows.length, Math.ceil((scrollTop + containerHeight) / rowHeight) + buffer);

        this.#state.visibleRange = { start: startIndex, end: endIndex };

        // Create spacer for virtual scrolling
        let html = `<div class="lib-table-spacer" style="height:${startIndex * rowHeight}px"></div>`;

        // Render visible rows
        for (let i = startIndex; i < endIndex; i++) {
            html += this.#renderRow(rows[i], columns, i);
        }

        // Bottom spacer
        const bottomSpace = (rows.length - endIndex) * rowHeight;
        html += `<div class="lib-table-spacer" style="height:${bottomSpace}px"></div>`;

        this.#elements.body.innerHTML = html;
    }

    #renderFullBody(rows, columns) {
        let html = '';
        rows.forEach((row, index) => {
            html += this.#renderRow(row, columns, index);
        });
        this.#elements.body.innerHTML = html;
    }

    #renderRow(row, columns, index) {
        const rowId = row.id || row.ID || index;
        const isSelected = this.#state.selection.has(rowId);
        const selectedClass = isSelected ? 'selected' : '';

        let html = `<div class="lib-table-row ${selectedClass}" data-id="${rowId}" data-index="${index}">`;

        // Selection checkbox
        if (this.#config.selectable) {
            html += `<div class="lib-table-cell lib-table-cell-checkbox">
                <input type="checkbox" class="row-select" ${isSelected ? 'checked' : ''}>
            </div>`;
        }

        // Data cells
        columns.forEach(col => {
            const value = row[col.name] ?? '';
            const width = col.width ? `width:${col.width}px;min-width:${col.width}px;` : '';
            const cellContent = this.#formatCellValue(value, col);
            const numericClass = this.#isNumericType(col.type) ? 'numeric' : '';

            html += `<div class="lib-table-cell ${numericClass}" data-field="${col.name}" style="${width}">${cellContent}</div>`;
        });

        html += '</div>';
        return html;
    }

    #formatCellValue(value, column) {
        if (value === null || value === undefined) return '';

        const type = column.type || 'text';

        switch (type) {
            case 'boolean':
            case 'checkbox':
                const checked = value === true || value === 1 || value === '1' || value === -1;
                return `<lib-switch ${checked ? 'checked' : ''} disabled></lib-switch>`;

            case 'date':
                return this.#formatDate(value);

            case 'datetime':
                return this.#formatDateTime(value);

            case 'number':
            case 'decimal':
                return this.#formatNumber(value, column.decimals);

            case 'currency':
                return this.#formatCurrency(value);

            default:
                const strValue = String(value);
                // Truncate long values
                if (strValue.length > 100) {
                    return this.#escapeHtml(strValue.substring(0, 97) + '...');
                }
                return this.#escapeHtml(strValue);
        }
    }

    #isNumericType(type) {
        return ['number', 'decimal', 'currency', 'integer', 'float', 'int'].includes(type);
    }

    #updateFooter() {
        const count = this.#state.filteredRows.length;
        const total = this.#state.totalCount;
        const countEl = this.#elements.footer.querySelector('.lib-table-count');

        if (count === total) {
            countEl.textContent = `${count} items`;
        } else {
            countEl.textContent = `${count} van ${total} items`;
        }
    }

    #updateSortIndicators() {
        const headers = this.#elements.header.querySelectorAll('.lib-table-header-cell');
        headers.forEach(header => {
            const icon = header.querySelector('.lib-table-sort-icon');
            if (icon) {
                const field = header.dataset.field;
                if (field === this.#state.sort.column) {
                    icon.dataset.dir = this.#state.sort.direction;
                } else {
                    icon.dataset.dir = '';
                }
            }
        });
    }

    #showLoading() {
        if (this.#elements.loadingIndicator) {
            this.#elements.loadingIndicator.style.display = 'inline';
        }
    }

    #hideLoading() {
        if (this.#elements.loadingIndicator) {
            this.#elements.loadingIndicator.style.display = 'none';
        }
    }

    #showError(message) {
        this.#elements.body.innerHTML = `<div class="lib-table-error">${this.#escapeHtml(message)}</div>`;
    }

    // =========================================================================
    // Private: Data Processing
    // =========================================================================

    #applyFiltersAndSort() {
        let rows = [...this.#state.rows];

        // Apply filters
        const filters = this.#state.filters;
        if (Object.keys(filters).length > 0) {
            rows = rows.filter(row => {
                return Object.entries(filters).every(([column, filterValue]) => {
                    const cellValue = String(row[column] || '').toLowerCase();
                    const searchValue = String(filterValue).toLowerCase();
                    return cellValue.includes(searchValue);
                });
            });
        }

        // Apply sort
        const { column, direction } = this.#state.sort;
        if (column) {
            rows.sort((a, b) => {
                let aVal = a[column];
                let bVal = b[column];

                // Handle nulls
                if (aVal === null || aVal === undefined) aVal = '';
                if (bVal === null || bVal === undefined) bVal = '';

                // Numeric comparison
                if (typeof aVal === 'number' && typeof bVal === 'number') {
                    return direction === 'asc' ? aVal - bVal : bVal - aVal;
                }

                // String comparison
                aVal = String(aVal).toLowerCase();
                bVal = String(bVal).toLowerCase();

                if (aVal < bVal) return direction === 'asc' ? -1 : 1;
                if (aVal > bVal) return direction === 'asc' ? 1 : -1;
                return 0;
            });
        }

        this.#state.filteredRows = rows;
    }

    // =========================================================================
    // Private: Event Handling
    // =========================================================================

    #bindEvents() {
        // Scroll handler for virtual scrolling and infinite scroll
        this.#handlers.scroll = this.#throttle(() => {
            if (this.#config.virtualScroll) {
                this.#renderBody();
            }
            this.#checkInfiniteScroll();
        }, 16);
        this.#elements.scrollContainer.addEventListener('scroll', this.#handlers.scroll);

        // Re-flow when the table is resized so it always uses all available space.
        // The virtual viewport recomputes its visible range for the new height (a
        // grown container would otherwise leave blank space below the last row),
        // and infinite scroll re-checks whether more rows are needed. Column width
        // is flex-driven so it re-flows via CSS. Benefits every consumer: the form
        // list tree<->table switch, tools panels and any resizable layout.
        if (typeof ResizeObserver !== 'undefined') {
            let rafPending = false;
            this.#resizeObserver = new ResizeObserver(() => {
                // Coalesce bursts into one frame and avoid ResizeObserver feedback loops.
                if (rafPending) return;
                rafPending = true;
                requestAnimationFrame(() => {
                    rafPending = false;
                    if (this.#config.virtualScroll) {
                        this.#renderBody();
                    }
                    this.#checkInfiniteScroll();
                });
            });
            this.#resizeObserver.observe(this.#elements.scrollContainer);
        }

        // Header click (sort)
        this.#handlers.headerClick = (e) => this.#handleHeaderClick(e);
        this.#elements.header.addEventListener('click', this.#handlers.headerClick);

        // Body click (row selection)
        this.#handlers.bodyClick = (e) => this.#handleBodyClick(e);
        this.#elements.body.addEventListener('click', this.#handlers.bodyClick);

        // Resize handles
        if (this.#config.resizable) {
            this.#handlers.resizeStart = (e) => this.#handleResizeStart(e);
            this.#elements.header.addEventListener('mousedown', this.#handlers.resizeStart);
        }

        // Drag reorder
        if (this.#config.reorderable) {
            this.#handlers.dragStart = (e) => this.#handleDragStart(e);
            this.#handlers.dragOver = (e) => this.#handleDragOver(e);
            this.#handlers.drop = (e) => this.#handleDrop(e);
            this.#handlers.dragEnd = (e) => this.#handleDragEnd(e);

            this.#elements.header.addEventListener('dragstart', this.#handlers.dragStart);
            this.#elements.header.addEventListener('dragover', this.#handlers.dragOver);
            this.#elements.header.addEventListener('drop', this.#handlers.drop);
            this.#elements.header.addEventListener('dragend', this.#handlers.dragEnd);
        }

        // Filter input
        if (this.#config.filterable) {
            this.#handlers.filterInput = this.#debounce((e) => this.#handleFilterInput(e), 200);
            this.#elements.header.addEventListener('input', this.#handlers.filterInput);

            // Position filter dropdown when opened (to avoid clipping by overflow:hidden)
            this.#handlers.filterFocus = (e) => this.#handleFilterFocus(e);
            this.#elements.header.addEventListener('focusin', this.#handlers.filterFocus);
        }
    }

    #cleanup() {
        // Stop observing container resizes
        if (this.#resizeObserver) {
            this.#resizeObserver.disconnect();
            this.#resizeObserver = null;
        }

        // Remove all event listeners
        if (this.#elements.scrollContainer) {
            this.#elements.scrollContainer.removeEventListener('scroll', this.#handlers.scroll);
        }
        if (this.#elements.header) {
            this.#elements.header.removeEventListener('click', this.#handlers.headerClick);
            this.#elements.header.removeEventListener('mousedown', this.#handlers.resizeStart);
            this.#elements.header.removeEventListener('dragstart', this.#handlers.dragStart);
            this.#elements.header.removeEventListener('dragover', this.#handlers.dragOver);
            this.#elements.header.removeEventListener('drop', this.#handlers.drop);
            this.#elements.header.removeEventListener('dragend', this.#handlers.dragEnd);
            this.#elements.header.removeEventListener('input', this.#handlers.filterInput);
            this.#elements.header.removeEventListener('focusin', this.#handlers.filterFocus);
        }
        if (this.#elements.body) {
            this.#elements.body.removeEventListener('click', this.#handlers.bodyClick);
        }

        // Clean up document-level listeners
        document.removeEventListener('mousemove', this.#handlers.resizeMove);
        document.removeEventListener('mouseup', this.#handlers.resizeEnd);
    }

    #handleHeaderClick(e) {
        const cell = e.target.closest('.lib-table-header-cell');
        if (!cell) return;

        // Ignore if clicking resize handle or filter
        if (e.target.closest('.lib-table-resize-handle') || e.target.closest('.lib-table-filter-dropdown')) {
            return;
        }

        if (!cell.classList.contains('sortable')) return;

        const column = cell.dataset.field;
        const currentSort = this.#state.sort;

        let direction = 'asc';
        if (currentSort.column === column && currentSort.direction === 'asc') {
            direction = 'desc';
        }

        this.setSort(column, direction);
    }

    #handleBodyClick(e) {
        const row = e.target.closest('.lib-table-row');
        if (!row) return;

        const rowId = row.dataset.id;

        // Handle checkbox click
        if (e.target.classList.contains('row-select')) {
            if (e.target.checked) {
                this.#state.selection.add(rowId);
            } else {
                this.#state.selection.delete(rowId);
            }
            this.#dispatchEvent('selection-change', { selection: this.getSelection() });
            return;
        }

        // Handle row click
        const rowData = this.#state.filteredRows.find(r => String(r.id || r.ID) === rowId);
        this.#dispatchEvent('row-click', { id: rowId, row: rowData, element: row });
    }

    #handleResizeStart(e) {
        const handle = e.target.closest('.lib-table-resize-handle');
        if (!handle) return;

        e.preventDefault();

        const cell = handle.closest('.lib-table-header-cell');
        const field = cell.dataset.field;

        this.#resizeState = {
            cell,
            field,
            startX: e.pageX,
            startWidth: cell.offsetWidth
        };

        this.#handlers.resizeMove = (e) => this.#handleResizeMove(e);
        this.#handlers.resizeEnd = (e) => this.#handleResizeEnd(e);

        document.addEventListener('mousemove', this.#handlers.resizeMove);
        document.addEventListener('mouseup', this.#handlers.resizeEnd);
        document.body.style.cursor = 'col-resize';
        document.body.style.userSelect = 'none';

        // Disable filter dropdowns during resize
        this.#elements.container.classList.add('resizing');
    }

    #handleResizeMove(e) {
        if (!this.#resizeState) return;

        const diff = e.pageX - this.#resizeState.startX;
        const newWidth = Math.max(50, this.#resizeState.startWidth + diff);

        this.#resizeState.cell.style.width = `${newWidth}px`;
        this.#resizeState.cell.style.minWidth = `${newWidth}px`;

        // Update body cells
        const field = this.#resizeState.field;
        this.#elements.body.querySelectorAll(`.lib-table-cell[data-field="${field}"]`).forEach(cell => {
            cell.style.width = `${newWidth}px`;
            cell.style.minWidth = `${newWidth}px`;
        });
    }

    #handleResizeEnd(e) {
        if (!this.#resizeState) return;

        const field = this.#resizeState.field;
        const newWidth = this.#resizeState.cell.offsetWidth;

        // Save to preferences
        this.#preferences.columnWidths[field] = newWidth;
        this.#savePreferences();

        // Update column definition
        const col = this.#state.columns.find(c => c.name === field);
        if (col) col.width = newWidth;

        this.#resizeState = null;

        document.removeEventListener('mousemove', this.#handlers.resizeMove);
        document.removeEventListener('mouseup', this.#handlers.resizeEnd);
        document.body.style.cursor = '';
        document.body.style.userSelect = '';

        // Remove resizing class after a delay to prevent filter menu from opening
        setTimeout(() => {
            this.#elements.container.classList.remove('resizing');
        }, 150);

        this.#dispatchEvent('column-resize', { field, width: newWidth });
    }

    #handleDragStart(e) {
        const cell = e.target.closest('.lib-table-header-cell');
        if (!cell || e.target.closest('.lib-table-resize-handle')) {
            e.preventDefault();
            return;
        }

        this.#dragState = {
            field: cell.dataset.field,
            index: parseInt(cell.dataset.index)
        };

        cell.classList.add('dragging');
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', cell.dataset.field);
    }

    #handleDragOver(e) {
        e.preventDefault();
        const cell = e.target.closest('.lib-table-header-cell');
        if (cell && this.#dragState && cell.dataset.field !== this.#dragState.field) {
            // Clear other drag-over classes
            this.#elements.header.querySelectorAll('.drag-over').forEach(c => c.classList.remove('drag-over'));
            cell.classList.add('drag-over');
        }
    }

    #handleDrop(e) {
        e.preventDefault();
        const targetCell = e.target.closest('.lib-table-header-cell');
        if (!targetCell || !this.#dragState) return;

        targetCell.classList.remove('drag-over');

        const fromField = this.#dragState.field;
        const toField = targetCell.dataset.field;

        if (fromField === toField) return;

        // Reorder columns
        const columns = this.#state.columns;
        const fromIndex = columns.findIndex(c => c.name === fromField);
        const toIndex = columns.findIndex(c => c.name === toField);

        if (fromIndex !== -1 && toIndex !== -1) {
            const [moved] = columns.splice(fromIndex, 1);
            columns.splice(toIndex, 0, moved);

            // Save order to preferences
            this.#preferences.columnOrder = columns.map(c => c.name);
            this.#savePreferences();

            // Re-render
            this.#renderHeader();
            this.#renderBody();

            this.#dispatchEvent('column-reorder', { columns: this.#preferences.columnOrder });
        }
    }

    #handleDragEnd(e) {
        this.#elements.header.querySelectorAll('.dragging, .drag-over').forEach(c => {
            c.classList.remove('dragging', 'drag-over');
        });
        this.#dragState = null;
    }

    #handleFilterInput(e) {
        const input = e.target.closest('.lib-table-filter-search');
        if (!input) return;

        const field = input.dataset.field;
        const value = input.value.trim();

        this.setFilter(field, value || null);
    }

    #handleFilterFocus(e) {
        const dropdown = e.target.closest('.lib-table-filter-dropdown');
        if (!dropdown) return;

        const content = dropdown.querySelector('.lib-table-filter-content');
        if (!content) return;

        // Position the dropdown aligned to the th cell
        const th = dropdown.closest('th') || dropdown.parentElement;
        const thRect = th.getBoundingClientRect();

        // Calculate position
        let top = thRect.bottom + 4;
        let left = thRect.left;

        // Ensure it doesn't go off-screen right
        const contentWidth = 200; // min-width from CSS
        if (left + contentWidth > window.innerWidth - 10) {
            left = window.innerWidth - contentWidth - 10;
        }

        // Ensure it doesn't go off-screen bottom
        const contentHeight = 200; // approximate height
        if (top + contentHeight > window.innerHeight - 10) {
            top = thRect.top - contentHeight - 4;
        }

        content.style.top = top + 'px';
        content.style.left = left + 'px';
    }

    #checkInfiniteScroll() {
        if (this.#state.isLoading || !this.#state.hasMore) return;

        const container = this.#elements.scrollContainer;
        const scrollBottom = container.scrollTop + container.clientHeight;
        const scrollHeight = container.scrollHeight;

        if (scrollBottom >= scrollHeight - 200) {
            this.load({ append: true });
        }
    }

    // =========================================================================
    // Private: Utilities
    // =========================================================================

    #escapeHtml(str) {
        if (str === null || str === undefined) return '';
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }

    #formatDate(value) {
        if (!value) return '';
        try {
            const date = new Date(value);
            // Year 1899 indicates a time-only field (MS Access stores times this way)
            if (date.getFullYear() === 1899) {
                return date.toLocaleTimeString('nl-NL', { hour: '2-digit', minute: '2-digit' });
            }
            // De instelling "Datums in tabellen" (window.CMA.settings.tabelDatum): "lang" = 12 november 2026, anders 12-11-2026.
            const lang = typeof window !== 'undefined' && window.CMA && window.CMA.settings && window.CMA.settings.tabelDatum === 'lang';
            return lang ? date.toLocaleDateString('nl-NL', { day: 'numeric', month: 'long', year: 'numeric' }) : date.toLocaleDateString('nl-NL');
        } catch {
            return value;
        }
    }

    #formatDateTime(value) {
        if (!value) return '';
        try {
            const date = new Date(value);
            // Year 1899 indicates a time-only field (MS Access stores times this way)
            if (date.getFullYear() === 1899) {
                return date.toLocaleTimeString('nl-NL', { hour: '2-digit', minute: '2-digit' });
            }
            const lang = typeof window !== 'undefined' && window.CMA && window.CMA.settings && window.CMA.settings.tabelDatum === 'lang';
            return lang
                ? date.toLocaleDateString('nl-NL', { day: 'numeric', month: 'long', year: 'numeric' }) + ' ' + date.toLocaleTimeString('nl-NL', { hour: '2-digit', minute: '2-digit' })
                : date.toLocaleString('nl-NL');
        } catch {
            return value;
        }
    }

    #formatNumber(value, decimals = 2) {
        if (value === null || value === undefined) return '';
        return Number(value).toLocaleString('nl-NL', {
            minimumFractionDigits: decimals,
            maximumFractionDigits: decimals
        });
    }

    #formatCurrency(value) {
        if (value === null || value === undefined) return '';
        return Number(value).toLocaleString('nl-NL', {
            style: 'currency',
            currency: 'EUR'
        });
    }

    #throttle(fn, wait) {
        let lastTime = 0;
        return (...args) => {
            const now = Date.now();
            if (now - lastTime >= wait) {
                lastTime = now;
                fn.apply(this, args);
            }
        };
    }

    #debounce(fn, wait) {
        let timeout;
        return (...args) => {
            clearTimeout(timeout);
            timeout = setTimeout(() => fn.apply(this, args), wait);
        };
    }

    #dispatchEvent(name, detail) {
        this.dispatchEvent(new CustomEvent(name, {
            detail,
            bubbles: true,
            composed: true
        }));
    }

    // =========================================================================
    // Styles
    // =========================================================================

    #getStyles() {
        return /* css */ `
            :host {
                display: block;
                height: 100%;
                font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
                font-size: var(--font-size);
                --lib-table-border: #ddd;
                --lib-table-header-bg: #f5f5f5;
                --lib-table-row-hover: #f0f7ff;
                --lib-table-row-selected: #e3f2fd;
                --lib-table-row-even: #fafafa;
                --lib-table-primary: #007bff;
            }

            .lib-table-container {
                display: flex;
                flex-direction: column;
                height: 100%;
                border: 1px solid var(--lib-table-border);
                border-radius: 4px;
                overflow: hidden;
                background: #fff;
            }

            .lib-table-header {
                flex-shrink: 0;
                background: var(--lib-table-header-bg);
                border-bottom: 2px solid var(--lib-table-border);
            }

            .lib-table-scroll-container {
                flex: 1;
                overflow: auto;
                position: relative;
            }

            .lib-table-body {
                position: relative;
            }

            .lib-table-footer {
                flex-shrink: 0;
                display: flex;
                justify-content: space-between;
                align-items: center;
                padding: 8px 12px;
                background: var(--lib-table-header-bg);
                border-top: 1px solid var(--lib-table-border);
                font-size: var(--font-size-sm);
                color: #666;
            }

            .lib-table-loading {
                display: none;
                color: var(--lib-table-primary);
            }

            .lib-table-density {
                display: flex;
                gap: 2px;
            }

            .density-btn {
                display: flex;
                align-items: center;
                justify-content: center;
                width: 28px;
                height: 24px;
                padding: 0;
                border: 1px solid var(--lib-table-border);
                border-radius: 4px;
                background: #fff;
                color: #666;
                cursor: pointer;
                transition: all 0.15s ease;
            }

            .density-btn:hover {
                border-color: var(--lib-table-primary);
                color: var(--lib-table-primary);
            }

            .density-btn.active {
                background: var(--lib-table-primary);
                border-color: var(--lib-table-primary);
                color: #fff;
            }

            .lib-table-row {
                display: flex;
                border-bottom: 1px solid #eee;
            }

            .lib-table-row:nth-child(even) {
                background: var(--lib-table-row-even);
            }

            .lib-table-row:hover {
                background: var(--lib-table-row-hover);
            }

            .lib-table-row.selected {
                background: var(--lib-table-row-selected);
            }

            .lib-table-header-row {
                background: var(--lib-table-header-bg);
            }

            .lib-table-header-row:hover {
                background: var(--lib-table-header-bg);
            }

            .lib-table-cell {
                flex: 1;
                padding: var(--cell-padding, 8px 12px);
                overflow: hidden;
                text-overflow: ellipsis;
                white-space: nowrap;
                border-right: 1px solid #eee;
                min-width: 80px;
            }

            .lib-table-cell:last-child {
                border-right: none;
            }

            /* Numeric columns: right-align with monospace font */
            .lib-table-cell.numeric {
                text-align: right;
                font-family: "SF Mono", "Monaco", "Inconsolata", "Roboto Mono", monospace;
                font-variant-numeric: tabular-nums;
            }

            .lib-table-cell-checkbox {
                flex: 0 0 40px;
                min-width: 40px;
                text-align: center;
            }

            .lib-table-header-cell {
                position: relative;
                font-weight: 600;
                color: #333;
                cursor: default;
                user-select: none;
            }

            .lib-table-header-cell.sortable {
                cursor: pointer;
            }

            .lib-table-header-cell.sortable:hover {
                background: #e8e8e8;
            }

            .lib-table-header-cell.dragging {
                opacity: 0.5;
            }

            .lib-table-header-cell.drag-over {
                box-shadow: inset -3px 0 0 var(--lib-table-primary);
            }

            .lib-table-header-cell[draggable="true"] {
                cursor: grab;
            }

            .lib-table-header-text {
                display: inline-block;
                max-width: calc(100% - 40px);
                overflow: hidden;
                text-overflow: ellipsis;
            }

            .lib-table-sort-icon {
                display: inline-block;
                width: 16px;
                margin-left: 4px;
                vertical-align: middle;
            }

            .lib-table-sort-icon[data-dir="asc"]::after {
                content: "▲";
                font-size: var(--font-size-2xs);
                color: var(--lib-table-primary);
            }

            .lib-table-sort-icon[data-dir="desc"]::after {
                content: "▼";
                font-size: var(--font-size-2xs);
                color: var(--lib-table-primary);
            }

            .lib-table-resize-handle {
                position: absolute;
                right: 0;
                top: 0;
                bottom: 0;
                width: 5px;
                cursor: col-resize;
                background: transparent;
            }

            .lib-table-resize-handle:hover {
                background: var(--lib-table-primary);
                opacity: 0.3;
            }

            .lib-table-filter-dropdown {
                display: inline-block;
                position: relative;
                vertical-align: middle;
                margin-left: 4px;
            }

            .lib-table-filter-icon {
                display: inline-block;
                width: 14px;
                height: 14px;
                cursor: pointer;
                opacity: 0.5;
            }

            .lib-table-filter-icon::after {
                content: "▼";
                font-size: 8px;
            }

            .lib-table-filter-icon:hover {
                opacity: 1;
            }

            .lib-table-filter-content {
                display: none;
                position: fixed;
                z-index: 10000;
                background: #fff;
                border: 1px solid var(--lib-table-border);
                border-radius: 4px;
                box-shadow: 0 4px 12px rgba(0,0,0,0.15);
                min-width: 200px;
                padding: 8px;
            }

            .lib-table-filter-dropdown:focus-within .lib-table-filter-content {
                display: block;
            }

            /* Disable filter dropdowns during resize */
            .lib-table-container.resizing .lib-table-filter-dropdown {
                pointer-events: none;
            }

            .lib-table-container.resizing .lib-table-filter-content {
                display: none !important;
            }

            .lib-table-filter-search {
                width: 100%;
                padding: 6px 8px;
                border: 1px solid var(--lib-table-border);
                border-radius: 4px;
                font-size: var(--font-size-sm);
            }

            .lib-table-empty,
            .lib-table-error {
                padding: 40px;
                text-align: center;
                color: #666;
            }

            .lib-table-error {
                color: #c00;
            }

            .lib-table-spacer {
                pointer-events: none;
            }

            /* Dark mode support */
            @media (prefers-color-scheme: dark) {
                :host {
                    --lib-table-border: #444;
                    --lib-table-header-bg: #2a2a2a;
                    --lib-table-row-hover: #333;
                    --lib-table-row-selected: #1a3a5c;
                    --lib-table-row-even: #252525;
                }

                .lib-table-container {
                    background: #1e1e1e;
                    color: #ddd;
                }

                .lib-table-header-cell {
                    color: #eee;
                }

                .lib-table-header-cell.sortable:hover {
                    background: #333;
                }

                .lib-table-filter-content {
                    background: #2a2a2a;
                }
            }
        `;
    }
}

// Register the JSON data table component
customElements.define('lib-data-table', LibDataTable);

} // end guard


// =============================================================================
// LibTable - HTML Table Wrapping Mode
// =============================================================================
// This component wraps existing HTML tables with filtering, sorting, and export
// functionality. It provides consistent styling and features for all tables.
//
// Usage:
//   <lib-table>
//     <table>
//       <thead><tr><th>Column</th></tr></thead>
//       <tbody><tr><td>Data</td></tr></tbody>
//     </table>
//   </lib-table>
//
// Attributes:
//   - export="n" - Disable export menu
//   - name="tableName" - Name for exported files
//   - data-type="date|number|text" on TH - Column type for sorting
//   - data-no-sort on TH - Disable sorting for column
//   - data-no-wrap on TH - Cell values in this column never wrap onto a second line
//   - data-no-filter on TH - Disable filter dropdown for column (no icon shown)
//   - data-filter="N" on TH - Alias for data-no-filter (backward compatibility)
//   - resizable - Enable column resizing (requires CmaTableColumnManager)
//   - reorderable - Enable column reordering (requires CmaTableColumnManager)
//   - storage-key="name" - Key for localStorage persistence of column preferences

// Guard against double registration
if (!customElements.get('lib-table')) {

class LibTable extends HTMLElement {
    constructor() {
        super();
        this._initialized = false;
        this._filterMenus = [];
        this._rows = [];
        this._table = null;
        this._documentClickHandler = null;
        this._columnManager = null;
    }

    connectedCallback() {
        // Verplaatst in de pagina: alles staat er nog, alleen wat disconnectedCallback() losmaakte moet terug.
        if (this._initialized) {
            this._hervat();
            return;
        }
        LibTable._ensureStyles();
        LibTable._ensureDependencies();
        // Wait for slotted content
        requestAnimationFrame(() => this._initialize());
    }

    /**
     * Auto-load web component dependencies (lib-datepicker, lib-switch) if not already registered.
     * These are used by date range filters and checkbox column rendering.
     */
    /**
     * The folder of the web components and whether to load .min files, from lib-table's own LOOSE script tag. In a bundle
     * (minify.php?f=…lib-table.js,…) the script tag is the bundle: deriving a path from it would load the whole bundle again
     * for each dependency. Then the fixed folder (base_path + library/webcomponents/) and the source files.
     */
    static _ownFolder() {
        const own = Array.from(document.querySelectorAll('script[src]')).find(s => /\/lib-table(\.min)?\.js(\?|$)/.test(s.src));
        if (own) {
            return { basePath: own.src.replace(/lib-table[^/]*\.js.*$/, ''), isMin: /\.min\.js(\?|$)/.test(own.src) };
        }
        return { basePath: (typeof window.base_path === 'string' && window.base_path ? window.base_path : '/') + 'library/webcomponents/', isMin: false };
    }

    static _ensureDependencies() {
        if (LibTable._depsLoaded) return;
        LibTable._depsLoaded = true;

        const { basePath, isMin } = LibTable._ownFolder();

        const deps = ['lib-datepicker', 'lib-switch', 'lib-timepicker', 'lib-radio-group'];
        deps.forEach(name => {
            if (customElements.get(name)) return;
            if (document.querySelector('script[src*="' + name + '"]')) return;
            const s = document.createElement('script');
            // Met de platformversie erachter (lib_AssetUrl, library.js): anders bleef een oude versie tot een jaar in de browsercache.
            const pad = basePath + name + (isMin ? '.min' : '') + '.js';
            s.src = typeof window.lib_AssetUrl === 'function' ? window.lib_AssetUrl(pad) : pad;
            document.head.appendChild(s);
        });
    }

    /**
     * Auto-inject lib-table.css into <head> if not already present.
     * Detects .min. from own script tag to load minified version.
     */
    static _ensureStyles() {
        if (LibTable._stylesInjected) return;
        LibTable._stylesInjected = true;

        const id = 'lib-table-styles';
        if (document.getElementById(id)) return;

        // Check if lib-table.css is already loaded via a CSS bundle (e.g. minify.php)
        for (const link of document.querySelectorAll('link[rel="stylesheet"]')) {
            if (link.href && link.href.includes('lib-table')) return;
        }

        const { basePath, isMin } = LibTable._ownFolder();
        const pad = basePath + 'lib-table' + (isMin ? '.min' : '') + '.css';

        const link = document.createElement('link');
        link.id = id;
        link.rel = 'stylesheet';
        link.href = typeof window.lib_AssetUrl === 'function' ? window.lib_AssetUrl(pad) : pad;
        document.head.appendChild(link);
    }

    // Shadow under the sticky header while the table scrolls underneath it: the class lt-stuck is set as soon as the header has been pushed
    // away from the top of the table, wherever that scroll happens (the page or a container). Capture phase because scroll does not bubble.
    _initStickyShadow() {
        if (this._stickyScrollHandler) return;
        let pending = false;
        const update = () => {
            pending = false;
            const table = this.querySelector('table');
            const thead = table && table.tHead;
            if (!thead) return;
            const stuck = thead.getBoundingClientRect().top - table.getBoundingClientRect().top > 0.5;
            this.classList.toggle('lt-stuck', stuck);
        };
        this._stickyScrollHandler = () => {
            if (!pending) {
                pending = true;
                requestAnimationFrame(update);
            }
        };
        document.addEventListener('scroll', this._stickyScrollHandler, { capture: true, passive: true });
        // De eerste meting in het volgende frame, niet meteen: getBoundingClientRect() midden in het opbouwen dwingt een volledige
        // layout van de tabel af (bij 2000 rijen ~100 ms), terwijl de rest van de opbouw daarna de layout weer ongeldig maakt.
        this._stickyScrollHandler();
    }

    disconnectedCallback() {
        if (this._stickyScrollHandler) {
            document.removeEventListener('scroll', this._stickyScrollHandler, { capture: true });
            this._stickyScrollHandler = null;
        }
        if (this._documentClickHandler) {
            document.removeEventListener('click', this._documentClickHandler);
        }
        if (this._columnManager && typeof this._columnManager.destroy === 'function') {
            this._columnManager.destroy();
        }
        if (this._kaartMq && this._kaartMqHandler) {
            this._kaartMq.removeEventListener('change', this._kaartMqHandler);
        }
    }

    /**
     * Na verplaatsen in de DOM (disconnected, daarna weer connected): de luisteraars op document en de sleepgrepen van de kolommen.
     * De kolombeheerder zelf blijft bestaan: een nieuwe zou de sleepluisteraars op de kolomkoppen een tweede keer zetten.
     */
    _hervat() {
        this._initStickyShadow();
        document.addEventListener('click', this._documentClickHandler);
        if (this._kaartMq && this._kaartMqHandler) {
            this._kaartMq.addEventListener('change', this._kaartMqHandler);
        }
        if (this._columnManager && typeof this._columnManager.initResizeHandles === 'function') {
            this._columnManager.initResizeHandles();
        }
    }

    _initialize() {
        if (this._initialized) return;

        const table = this.querySelector('table');
        if (!table) {
            requestAnimationFrame(() => this._initialize());
            return;
        }

        this._table = table;
        this._initialized = true;

        // Ensure table has an ID
        if (!table.id) {
            table.id = 'lib_table_' + Math.round(Math.random() * 65000);
        }

        // Add listtable class for generic table styling
        table.classList.add('listtable');

        // Add cellspacing attribute (needed for consistent styling)
        table.setAttribute('cellspacing', '0');
        table.setAttribute('cellpadding', '0');

        // Add listheader class to thead tr (for consistent styling)
        const theadRow = table.querySelector('thead tr');
        if (theadRow) {
            theadRow.classList.add('listheader');
        }

        // Hele rij klikbaar maken wanneer row-href is gezet
        this._initializeRowLinks();
        // Onderliggende regels (data-group / data-group-parent) uitklapbaar onder hun hoofdregel
        this._initializeRowGroups();

        this._restoreColumnOrder();
        this._applyNoWrap();

        // Initialize filtering on each column
        this._initializeFilters();

        // Re-apply the last saved column filters for this list (if any)
        this._restoreFilters();
        // Op een telefoon kaarten in plaats van regels (vóór de verborgen kolommen: die bepalen wat er op de kaart staat).
        this._initKaarten();
        this._restoreHiddenColumns();

        // Initialize export menu
        this._initializeExportMenu();

        this._initStickyShadow();

        this._applyNumericAlignment();

        // Update row striping
        this._updateView();

        // The header cells have been rebuilt by now. Anything the page attached to a
        // th before this point was re-parsed and lost its event listeners, so tell
        // the page it can (re-)attach — the CMA hangs its column resize handles here.
        this._ready = true;
        this.dispatchEvent(new CustomEvent('lib-table-ready', { bubbles: true }));

        // Document click handler for closing menus
        this._documentClickHandler = (e) => {
            if (!e.target.closest('.dropdown-filter-content') && !e.target.closest('.dropdown-filter-icon')) {
                this._closeAllFilterMenus();
            }
            if (!e.target.closest('.menutrigger')) {
                this._closeExportMenu();
            }
        };
        document.addEventListener('click', this._documentClickHandler);

        // Initialize column manager for resize/reorder if enabled
        this._initializeColumnManager();
    }

    /**
     * Initialize column manager for resize and reorder functionality
     * Requires CmaTableColumnManager to be loaded
     */
    _initializeColumnManager() {
        const resizable = this.hasAttribute('resizable');
        const reorderable = this.hasAttribute('reorderable');

        if (!resizable && !reorderable) return;

        if (typeof CmaTableColumnManager === 'undefined') {
            // CmaTableColumnManager not loaded - skip silently
            return;
        }

        // Get storage key for preferences persistence
        const storageKey = this.getAttribute('storage-key') || this.id || this._table.id;

        this._columnManager = new CmaTableColumnManager(this._table, storageKey, {
            resizable: resizable,
            reorderable: reorderable
        });
    }

    /**
     * Hele rij klikbaar maken: <lib-table row-href="/pad.php?code=[guid]">.
     *
     * Plaatshouders tussen blokhaken worden per rij ingevuld uit de data-attributen van
     * die <tr>: [guid] leest data-guid, [id] leest data-id. Zo staat de URL één keer op
     * de tabel in plaats van in elke rij, en hoeft de serverkant alleen de sleutel mee te
     * geven. Onbekende of lege sleutel: die rij blijft gewoon onklikbaar, want een link
     * naar "?code=" levert een leeg scherm op en dat is erger dan geen link.
     *
     * [id] valt terug op het rij-id lt_row_<n> dat class_table.inc al zet, zodat een lijst
     * zonder eigen data-attributen toch werkt.
     *
     * Klikken binnen een cel op iets dat zelf al iets doet (link, knop, invoerveld,
     * schakelaar, het filterbalkje) laat de rijklik met rust; anders zou een druk op een
     * verwijderknop ook nog de rij openen.
     */
    _initializeRowLinks() {
        const sjabloon = this.getAttribute('row-href');
        if (!sjabloon || !this._table) { return; }
        const doelVenster = this.getAttribute('row-target') || '';

        const rijUrl = (tr) => {
            let leeg = false;
            const url = sjabloon.replace(/\[([a-z0-9_-]+)\]/gi, (_, naam) => {
                const sleutel = naam.toLowerCase();
                let waarde = tr.dataset ? tr.dataset[sleutel] : '';
                if ((waarde === undefined || waarde === '') && sleutel === 'id') {
                    const m = /^lt_row_(.+)$/.exec(tr.id || '');
                    if (m) { waarde = m[1]; }
                }
                if (waarde === undefined || waarde === null || waarde === '') { leeg = true; return ''; }
                return encodeURIComponent(waarde);
            });
            return leeg ? '' : url;
        };

        const rijen = Array.from(this._table.querySelectorAll('tbody tr'));
        rijen.forEach((tr) => {
            if (!rijUrl(tr)) { return; }
            // Een data-attribuut, GEEN klasse: de oude hoverafhandeling van class_table.inc
            // zet bij elke muisbeweging x.className opnieuw ('libTableTR_hover' of
            // 'libTableTR') en wist daarmee alles wat wij toevoegen. Daardoor verdween de
            // opmaak én matchte de klikafhandeling niet meer zodra je de rij aanraakte.
            tr.setAttribute('data-row-link', '');
            if (!tr.hasAttribute('tabindex')) { tr.setAttribute('tabindex', '0'); }
            tr.setAttribute('role', 'link');
        });

        const openen = (tr, nieuwVenster) => {
            const url = rijUrl(tr);
            if (!url) { return; }
            // row-target="popup": het venster van de site zelf (lib_OpenWindowCentered uit
            // library.js), zo groot als het scherm toelaat. Dat houdt de lijst eronder
            // zichtbaar en sluit terug naar dezelfde plek in plaats van naar een tabblad.
            // Ctrl/cmd-klik blijft altijd een echt nieuw tabblad: die verwachting wil je
            // niet afpakken. Zonder library.js valt het terug op window.open.
            if (doelVenster === 'popup' && !nieuwVenster && typeof window.lib_OpenWindowCentered === 'function') {
                const breed = (typeof window.lib_window_width === 'function' ? window.lib_window_width() : window.innerWidth) - 60;
                const hoog = (typeof window.lib_window_height === 'function' ? window.lib_window_height() : window.innerHeight) - 60;
                const titel = this.getAttribute('row-popup-title') || '';
                window.lib_OpenWindowCentered(url, 'rijlink', Math.max(640, breed), Math.max(480, hoog), titel);
                return;
            }
            if (nieuwVenster) { window.open(url, '_blank'); return; }
            if (doelVenster && doelVenster !== 'popup') { window.open(url, doelVenster); return; }
            window.location.href = url;
        };

        const eigenGedrag = 'a, button, input, select, textarea, label, lib-switch, .lib-table-filter, .col-resize-handle';

        this._table.addEventListener('click', (e) => {
            const tr = e.target.closest('tbody tr[data-row-link]');
            if (!tr || !this._table.contains(tr)) { return; }
            if (e.target.closest(eigenGedrag)) { return; }
            if (window.getSelection && String(window.getSelection()) !== '') { return; }  // tekst selecteren is geen klik
            openen(tr, e.ctrlKey || e.metaKey || e.shiftKey);
        });

        this._table.addEventListener('keydown', (e) => {
            if (e.key !== 'Enter') { return; }
            const tr = e.target.closest ? e.target.closest('tbody tr[data-row-link]') : null;
            if (!tr || e.target.closest(eigenGedrag)) { return; }
            e.preventDefault();
            openen(tr, e.ctrlKey || e.metaKey);
        });
    }

    /**
     * Onderliggende regels: <tr data-group="k"> is een hoofdregel, <tr data-group-parent="k"> hoort eronder (bijvoorbeeld de blokken
     * van een opleiding). De hoofdregel krijgt vooraan in zijn eerste cel een knop om de onderdelen te tonen of te verbergen en is over
     * de hele regel klikbaar; met row-href opent een klik de regel en klapt alleen de knop. Ingeklapt, tenzij de hoofdregel
     * data-group-open heeft; wat de gebruiker kiest blijft bewaard (localStorage, per tabel en hoofdregel; alleen bij een tabel met een
     * eigen id of storage-key). Een hoofdregel zonder onderdelen krijgt geen knop. Sorteren houdt de onderdelen onder hun hoofdregel,
     * onderling in de gekozen volgorde; bij filteren blijft een hoofdregel staan zolang een van zijn onderdelen past.
     */
    _initializeRowGroups() {
        const kinderen = Array.from(this._table.querySelectorAll(':scope > tbody > tr[data-group-parent]'));
        if (!kinderen.length) { return; }
        const sleutels = new Set(kinderen.map(tr => tr.getAttribute('data-group-parent')));
        this._groepOuders = new Map();
        this._table.querySelectorAll(':scope > tbody > tr[data-group]').forEach(tr => {
            const k = tr.getAttribute('data-group');
            if (sleutels.has(k) && !this._groepOuders.has(k)) { this._groepOuders.set(k, tr); }
        });
        if (!this._groepOuders.size) { return; }
        const opgeslagen = this._groepStand();
        this._groepOuders.forEach((tr, k) => {
            const cel = tr.querySelector(':scope > td, :scope > th');
            if (!cel) { return; }
            const knop = document.createElement('button');
            knop.type = 'button';
            knop.className = 'lt-groep-knop';
            knop.innerHTML = '<span class="lnr lnr-chevron-right" aria-hidden="true"></span>';
            cel.insertBefore(knop, cel.firstChild);
            // Data-attributen, geen klassen: class_table.inc zet bij hover de className van de rij opnieuw.
            tr.setAttribute('data-lt-groep', '');
            const open = Object.prototype.hasOwnProperty.call(opgeslagen, k) ? !!opgeslagen[k] : tr.hasAttribute('data-group-open');
            tr.toggleAttribute('data-lt-open', open);
        });
        const eigenGedrag = 'a, button, input, select, textarea, label, lib-switch, .lib-table-filter, .col-resize-handle';
        this._table.addEventListener('click', (e) => {
            const tr = e.target.closest('tbody tr[data-lt-groep]');
            if (!tr || !this._table.contains(tr)) { return; }
            if (!e.target.closest('.lt-groep-knop')) {
                if (tr.hasAttribute('data-row-link') || e.target.closest(eigenGedrag)) { return; }
                if (window.getSelection && String(window.getSelection()) !== '') { return; }  // tekst selecteren is geen klik
            }
            const open = !tr.hasAttribute('data-lt-open');
            tr.toggleAttribute('data-lt-open', open);
            const stand = this._groepStand();
            stand[tr.getAttribute('data-group')] = open ? 1 : 0;
            this._groepStand(stand);
            this._toonGroepen();
        });
        this._ordenGroepen();
        this._toonGroepen();
    }

    /** De bewaarde uitklapstand van deze tabel lezen ({sleutel: 1|0}), of met een argument bewaren. Zonder vaste naam: niets bewaren. */
    _groepStand(stand) {
        const naam = this.getAttribute('storage-key') || this.id || (this._table.id && !/^lib_table_\d+$/.test(this._table.id) ? this._table.id : '');
        if (!naam) { return stand === undefined ? {} : undefined; }
        const sleutel = 'lib-table-groepen:' + location.pathname + ':' + naam;
        try {
            if (stand === undefined) { return JSON.parse(localStorage.getItem(sleutel) || '{}') || {}; }
            localStorage.setItem(sleutel, JSON.stringify(stand));
        } catch (e) {
            return stand === undefined ? {} : undefined;  // geen opslag (privévenster): de stand geldt alleen voor deze pagina
        }
        return undefined;
    }

    /** Zet de onderdelen direct onder hun hoofdregel, in de volgorde waarin ze nu staan. */
    _ordenGroepen() {
        if (!this._groepOuders || !this._groepOuders.size) { return; }
        const tbody = this._table.tBodies[0];
        const rijen = Array.from(tbody.children);
        const onder = new Map();
        const isKind = (tr) => this._groepOuders.has(tr.getAttribute('data-group-parent'));
        rijen.forEach(tr => {
            if (!isKind(tr)) { return; }
            const k = tr.getAttribute('data-group-parent');
            if (!onder.has(k)) { onder.set(k, []); }
            onder.get(k).push(tr);
        });
        rijen.forEach(tr => {
            if (isKind(tr)) { return; }
            tbody.appendChild(tr);
            const k = tr.getAttribute('data-group');
            if (k !== null && this._groepOuders.get(k) === tr) { (onder.get(k) || []).forEach(kind => tbody.appendChild(kind)); }
        });
    }

    /**
     * Wat er van de groepen te zien is: een hoofdregel als hij door de filters komt of een van zijn onderdelen; een onderdeel als zijn
     * hoofdregel te zien en uitgeklapt is en het zelf door de filters komt (_updateRowVisibility zet _ltFilterOk).
     */
    _toonGroepen() {
        if (!this._groepOuders || !this._groepOuders.size) { return; }
        const past = (tr) => tr._ltFilterOk !== false;
        const kinderen = Array.from(this._table.querySelectorAll(':scope > tbody > tr[data-group-parent]'));
        this._groepOuders.forEach((ouder, k) => {
            const eigen = kinderen.filter(tr => tr.getAttribute('data-group-parent') === k);
            const zichtbaar = past(ouder) || eigen.some(past);
            const open = ouder.hasAttribute('data-lt-open');
            ouder.style.display = zichtbaar ? '' : 'none';
            eigen.forEach(tr => {
                tr.style.display = zichtbaar && open && past(tr) ? '' : 'none';
            });
            const knop = ouder.querySelector('.lt-groep-knop');
            if (knop) {
                knop.setAttribute('aria-expanded', open ? 'true' : 'false');
                knop.title = open ? 'Onderdelen verbergen' : 'Onderdelen tonen';
            }
        });
    }

    _initializeFilters() {
        // Skip if filters already initialized (e.g., from PHP-generated table)
        if (this._table.querySelector('thead .dropdown-filter-dropdown')) {
            this._markInitialSort();
            return;
        }

        // Skip columns with data-filter="N" or data-no-filter attribute
        const ths = this._table.querySelectorAll('thead th:not([data-filter="N"]):not([data-no-filter])');
        this._rows = Array.from(this._table.querySelectorAll('tbody tr'));

        ths.forEach((th, index) => {
            const column = th.cellIndex;
            const filterMenu = this._createFilterMenu(th, column, index);
            this._filterMenus.push(filterMenu);
        });

        this._markInitialSort();
    }

    /**
     * Toon op welke kolom de lijst binnenkomt, zonder te hersorteren.
     *
     * Een lijst komt al gesorteerd uit de database (de ORDER BY van de query), maar dat
     * was in de interface nergens te zien: de aanwijzing verscheen pas als de gebruiker
     * zelf een sorteeroptie aanklikte. Zet <th data-sorted="asc"> (of "desc") op de kolom
     * waarop de query sorteert, dan staat de aanwijzing er meteen.
     *
     * Bewust ALLEEN markeren. Client-side hersorteren zou de rijen opnieuw ordenen terwijl
     * ze al goed staan, en kan een ándere volgorde opleveren dan SQL koos — collatie,
     * NULL-volgorde en meerdere sorteersleutels lopen niet gelijk. Wie dat toch forceerde
     * (bijvoorbeeld door een klik te simuleren op een vaste kolomindex) sorteerde bij een
     * afwijkende kolomindeling op het verkeerde veld.
     */
    _markInitialSort() {
        // :scope > thead — een master-detailtabel draagt een eigen <thead> IN een cel van
        // deze tabel; zonder deze afbakening zou de kop van dat kindtabelletje hier de
        // sortering van de moedertabel bepalen.
        const th = this._table.querySelector(':scope > thead th[data-sorted]');
        if (!th || th.hasAttribute('data-no-sort') || th.getAttribute('data-sort') === 'N') {
            return;
        }
        const richting = (th.getAttribute('data-sorted') || 'asc').toLowerCase();
        const optie = richting === 'desc' || richting === 'z-a' ? 'z---a' : 'a---z';

        const icon = th.querySelector('.dropdown-filter-icon');
        if (icon) {
            icon.classList.add('sorted');
        }
        // Dezelfde actieve optie als na een echte klik, zodat het menu klopt zodra
        // de gebruiker het opent.
        const span = th.querySelector('.dropdown-filter-sort span.' + optie);
        if (span) {
            span.classList.add('active');
        }
    }

    // Cells under a <th data-no-wrap> get the class that keeps their value on one line.
    _applyNoWrap() {
        this._table.querySelectorAll(':scope > thead th').forEach((th, column) => {
            if (!th.hasAttribute('data-no-wrap')) return;
            this._table.querySelectorAll(`:scope > tbody > tr > td:nth-child(${column + 1})`)
                .forEach(td => td.classList.add('no-wrap'));
        });
    }

    // Numeric columns are right-aligned, header and cells alike: a column is numeric when its <th> says so
    // (data-type number/integer/int/decimal/float/currency) or, when the <th> names no type, when every filled
    // cell holds a plain number, amount or percentage. data-type="text" (or any other type) opts out.
    _applyNumericAlignment() {
        const typed = ['number', 'integer', 'int', 'decimal', 'float', 'currency'];
        const looksNumeric = /^[-+\u2212]?\s*(?:[\u20ac$\u00a3]\s*)?(?:\d{1,3}(?:\.\d{3})+|\d+)(?:,\d+)?\s*%?$/;
        const rows = Array.from(this._table.querySelectorAll(':scope > tbody > tr'));
        this._table.querySelectorAll(':scope > thead th').forEach((th, column) => {
            const type = th.dataset.type;
            const cells = rows.map(tr => tr.children[column]).filter(td => td && td.tagName === 'TD' && td.colSpan === 1);
            let numeric = typed.includes(type);
            if (!type) {
                const filled = cells.map(td => td.textContent.replace(/\s+/g, ' ').trim()).filter(t => t !== '');
                numeric = filled.length > 0 && filled.every(t => looksNumeric.test(t));
            }
            th.classList.toggle('lt-num', numeric);
            cells.forEach(td => td.classList.toggle('lt-num', numeric));
        });
    }

    _createFilterMenu(th, column, index) {
        // De cellen van deze kolom uit de rijen die _initializeFilters() al verzamelde (dezelfde rijen en volgorde als
        // 'tbody tr td:nth-child(n)'), zonder per kolom de hele tabel opnieuw met een selector af te zoeken.
        const tds = this._rows.map(tr => tr.children[column]).filter(td => td && td.tagName === 'TD');
        const isDateColumn = th.dataset.type === 'date' || th.dataset.type === 'datetime';
        const isTimeColumn = th.dataset.type === 'time';
        const isNumberColumn = th.dataset.type === 'number' || th.dataset.type === 'decimal' || th.dataset.type === 'currency' || th.dataset.type === 'integer';
        const noSort = th.hasAttribute('data-no-sort');
        const noFilter = th.hasAttribute('data-no-filter');
        const noSearch = th.hasAttribute('data-no-search');
        const isBooleanColumn = this._isBooleanColumn(th, tds);
        if (isBooleanColumn) this._renderBooleanCells(tds);

        const menu = {
            th,
            column,
            index,
            // Original header text, before the header is rebuilt: identifies the column
            // in the saved filter state when the th carries no data-field.
            caption: th.textContent.replace(/\s+/g, ' ').trim(),
            tds,
            isDateColumn,
            isTimeColumn,
            isNumberColumn,
            isBooleanColumn,
            booleanRadio: null,
            inputs: [],
            selectAllCheckbox: null,
            searchFilter: null,
            dateFromInput: null,
            dateToInput: null,
            timeFromInput: null,
            timeToInput: null,
            numberFromInput: null,
            numberToInput: null
        };

        // Wrap header content in clicker inside a nowrap wrapper
        const originalContent = th.innerHTML;
        th.innerHTML = '';

        const wrapper = document.createElement('div');
        wrapper.className = 'th-header-wrapper';

        const clicker = document.createElement('span');
        clicker.className = 'clicker';
        clicker.innerHTML = originalContent;
        // Een kolomnaam uit de database (Naam_deelnemer) leest als gewone tekst: _ wordt een spatie. Alleen de zichtbare
        // tekst, niet de opmaak; menu.caption (de sleutel van de bewaarde filterstand) blijft ongemoeid.
        const kopTekst = document.createTreeWalker(clicker, NodeFilter.SHOW_TEXT);
        for (let n = kopTekst.nextNode(); n; n = kopTekst.nextNode()) {
            if (n.nodeValue.includes('_')) { n.nodeValue = n.nodeValue.replace(/_/g, ' '); }
        }
        // Tooltip is set conditionally below - only when text is truncated
        wrapper.appendChild(clicker);

        // Create dropdown
        const dropdown = document.createElement('div');
        dropdown.className = 'dropdown-filter-dropdown';

        // Create icon using Linearicons
        const icon = document.createElement('span');
        icon.className = 'dropdown-filter-icon';
        icon.innerHTML = '<span class="lnr lnr-chevron-down"></span>';
        dropdown.appendChild(icon);

        // Het menu zelf (sorteren, het oog, het filter) komt uit LibTable.kolomMenu(): dezelfde bouwer als het rooster van een
        // site gebruikt. Hier alleen wat dat menu voor deze tabel betekent: welke soort filter, de waarden uit de cellen, en
        // wat sorteren, filteren en sluiten doen.
        const isContinuousMode = this._table.hasAttribute('data-continuous') || this._table.dataset.continuous === 'true';
        let filterSoort = null;
        if (!noFilter) {
            filterSoort = isDateColumn ? 'datum' : isTimeColumn ? 'tijd' : isNumberColumn ? 'getal' : isBooleanColumn ? 'janee'
                // Continue modus: de server bepaalt welke rijen er zijn. Wat hier in de DOM staat is een venster op de lijst,
                // dus een keuzelijst uit die rijen zou liegen: geen filter.
                : isContinuousMode ? null : 'lijst';
        }
        let oog = null;
        // The eye, next to the sort options: hide this column (kept per list; the "Kolommen kiezen" entry of
        // the export menu brings it back).
        if (!th.hasAttribute('data-no-hide')) {
            oog = document.createElement('div');
            oog.className = 'dropdown-filter-sort lib-table-col-eye-item';
            const eye = document.createElement('span');
            eye.className = 'lib-table-col-eye';
            eye.setAttribute('role', 'button');
            eye.title = 'Kolom verbergen';
            eye.innerHTML = '<span class="lnr lnr-eye"></span>';
            eye.addEventListener('click', (e) => {
                e.stopPropagation();
                this._closeAllFilterMenus();
                this._hideColumn(menu);
            });
            oog.appendChild(eye);
        }
        const gebouwd = LibTable.kolomMenu({
            sorteren: noSort ? null : (isDateColumn || this._isDateSortColumn(column)) ? 'datum' : isNumberColumn ? 'getal' : 'tekst',
            soort: filterSoort,
            // De verschillende waarden van de kolom: een Set over de cellen van één kolom, ook bij duizenden rijen goedkoop.
            waarden: filterSoort === 'lijst' ? [...new Set(tds.map(td => this._getCellValue(td).trim()))] : [],
            zoeken: !noSearch,
            naam: menu.caption,
            extra: oog ? [oog] : [],
            kolom: column,
            index: index,
            opSorteer: (richting) => this._sort(column, richting),
            // Zoeken in de lijst filtert de rijen, maar wordt niet onthouden.
            opFilter: (stand, info) => {
                if (info.zoeken) { this._restoringFilters = true; }
                this._updateRowVisibility();
                if (info.zoeken) { this._restoringFilters = false; }
            },
            opSluit: () => { content.style.display = 'none'; }
        });
        const content = gebouwd.content;
        const v = gebouwd.velden;
        menu.inputs = v.inputs;
        menu.selectAllCheckbox = v.selectAllCheckbox;
        menu.searchFilter = v.searchFilter;
        menu.textFilter = v.textFilter;
        menu.isTextFilterMode = v.isTextFilterMode;
        menu.booleanRadio = v.booleanRadio;
        if (isDateColumn) { menu.dateFromInput = v.van; menu.dateToInput = v.tot; }
        if (isTimeColumn) { menu.timeFromInput = v.van; menu.timeToInput = v.tot; }
        if (isNumberColumn) { menu.numberFromInput = v.van; menu.numberToInput = v.tot; }

        dropdown.appendChild(content);

        // For numeric columns, place dropdown before the clicker (left side)
        if (isNumberColumn) {
            wrapper.insertBefore(dropdown, clicker);
        } else {
            wrapper.appendChild(dropdown);
        }

        // Append wrapper to th
        th.appendChild(wrapper);

        // Alleen een tooltip als de kop is afgekapt. Alle koppen in één frame: eerst alles meten, dan schrijven (een klasse of attribuut
        // tussen twee metingen dwingt een nieuwe layout van de hele tabel af, per kolom).
        (this._kopMeting || (this._kopMeting = [])).push([th, clicker]);
        if (this._kopMeting.length === 1) {
            requestAnimationFrame(() => {
                const lijst = this._kopMeting;
                this._kopMeting = [];
                lijst.filter(([, c]) => c.scrollWidth > c.clientWidth).forEach(([kop, c]) => {
                    kop.classList.add('truncated');
                    kop.dataset.tooltip = c.textContent.trim().replace(/_/g, ' ');
                });
            });
        }

        // Click handlers
        th.addEventListener('click', (e) => {
            if (e.target.closest('.close') || e.target.closest('.dropdown-filter-content')) {
                return;
            }
            e.stopPropagation();

            // Toggle this menu (capture state before closing others)
            const isVisible = content.style.display === 'block';

            // Close other menus
            this._closeAllFilterMenus();
            this._closeExportMenu();

            if (isVisible) return; // Was open, now closed — done

            // Open this menu, under the header (or above it when there is no room below)
            content.style.display = 'block';
            LibTable.plaatsKolomMenu(content, th);
        });

        return menu;
    }

    // A yes/no column: the <th> says so (data-type boolean/checkbox), every cell says so, or (a complete list, no
    // other type on the <th>) every filled cell reads Ja or Nee.
    _isBooleanColumn(th, tds) {
        const type = th.dataset.type;
        if (type === 'boolean' || type === 'checkbox') return true;
        // Een andere soort, ook data-type="text": geen ja/nee-kolom. Zo blijven Ja en Nee tekst waar dat de bedoeling is (zoals
        // data-type="text" ook de herkenning van getallen en datums uitzet).
        if (type) return false;
        if (!tds.length) return false;
        if (tds.every(td => td.dataset.type === 'boolean')) return true;
        if (this._table.hasAttribute('data-continuous') || this._table.dataset.continuous === 'true') return false;
        // Stopt bij de eerste gevulde cel die geen Ja/Nee is: een gewone tekstkolom hoeft niet helemaal uitgelezen te worden.
        let gevuld = false;
        for (const td of tds) {
            const v = this._getCellValue(td).trim();
            if (v === '') continue;
            if (!/^(ja|nee)$/i.test(v)) return false;
            gevuld = true;
        }
        return gevuld;
    }

    // Plain-text Ja/Nee cells of a yes/no column become a check mark or a cross. The value stays Ja/Nee in data-filter
    // (filter, sorting and export read that), so only the display changes. Cells with controls (switch, checkbox, link) stay.
    _renderBooleanCells(tds) {
        tds.forEach(td => {
            if (td.children.length || td.querySelector('.lib-bool')) return;
            const value = this._booleanCellValue(td);
            if (!value) return;
            const ja = value === 'Ja';
            td.dataset.filter = value;
            td.textContent = '';
            const mark = document.createElement('span');
            mark.className = 'lib-bool ' + (ja ? 'lib-bool--ja' : 'lib-bool--nee');
            mark.title = value;
            mark.textContent = ja ? '\u2713' : '\u2717';
            td.appendChild(mark);
        });
    }

    // 'Ja', 'Nee' or '' (empty or unknown) for a cell of a yes/no column.
    _booleanCellValue(td) {
        const value = this._getCellValue(td).trim().toLowerCase();
        if (['ja', 'j', '1', '-1', 'true'].includes(value)) return 'Ja';
        return ['nee', 'n', '0', 'false'].includes(value) ? 'Nee' : '';
    }

    // Alles / Ja / Nee as a segmented radio group. The value goes through the attribute, so it also holds while
    // lib-radio-group is still loading.
    _booleanFilterValue(menu) {
        return (menu.booleanRadio && menu.booleanRadio.getAttribute('value')) || '';
    }

    _setBooleanFilterValue(menu, value) {
        if (!menu.booleanRadio) return;
        if (value) {
            menu.booleanRadio.setAttribute('value', value);
        } else {
            menu.booleanRadio.removeAttribute('value');
        }
    }

    _toggleAll(menu, checked) {
        menu.inputs.forEach(input => {
            input.checked = checked;
        });
    }

    _updateSelectAll(menu) {
        // Clear search filter if it exists
        if (menu.searchFilter) {
            menu.searchFilter.value = '';
        }
        // Update select-all checkbox state
        if (menu.selectAllCheckbox) {
            menu.selectAllCheckbox.checked = menu.inputs.every(input => input.checked);
        }
    }

    _sort(column, order) {
        const flip = order === 'z---a' ? -1 : 1;
        const tbody = this._table.querySelector('tbody');
        const rows = Array.from(tbody.querySelectorAll('tr'));

        // A date column sorts on the date itself, whatever way it is written (24-11-2026, 2026-11-24,
        // 24 november 2026, with or without a time); rows without a date always go last.
        const datumKolom = this._isDateSortColumn(column);
        if (datumKolom) {
            const key = (row) => {
                const cell = row.children[column];
                if (!cell) return null;
                return this._dateSortKey(cell.dataset && cell.dataset.sort ? cell.dataset.sort : this._getCellValue(cell));
            };
            const keyed = rows.map((row, i) => ({ row, i, k: key(row) }));
            keyed.sort((a, b) => {
                if (a.k === null || b.k === null) return a.k === b.k ? a.i - b.i : (a.k === null ? 1 : -1);
                return (a.k - b.k) * flip || a.i - b.i;
            });
            keyed.forEach(x => tbody.appendChild(x.row));
            this._ordenGroepen();
        } else {
            // De sleutel per rij één keer uitrekenen in plaats van bij elke vergelijking (n log n keer) de cel opnieuw te lezen.
            const sleutel = (row) => {
                const cell = row.children[column];
                const s = cell?.dataset?.sort
                    ? cell.dataset.sort
                    : (cell ? this._getCellValue(cell).toUpperCase().replace(/[%€£$]/g, '') : '');
                const getal = Number(s);
                const datum = /(\d{1,2})-(\d{1,2})-(\d{2,4})/.test(s);
                return { row, s, getal, isGetal: !isNaN(getal), datum, datumSleutel: datum ? this._sortableDate(s) : '' };
            };
            const keyed = rows.map(sleutel);
            keyed.sort((a, b) => {
                // Numeric comparison
                if (a.isGetal && b.isGetal) {
                    return (a.getal - b.getal) * flip;
                }
                // Date comparison (DD-MM-YYYY format)
                if (a.datum && b.datum) {
                    if (a.datumSleutel < b.datumSleutel) return -1 * flip;
                    if (a.datumSleutel > b.datumSleutel) return 1 * flip;
                    return 0;
                }
                // String comparison
                return LibTable._collator.compare(a.s, b.s) * flip;
            });
            keyed.forEach(x => tbody.appendChild(x.row));
            this._ordenGroepen();
        }

        // Update active state
        this._table.querySelectorAll('.dropdown-filter-sort span.active').forEach(el => {
            el.classList.remove('active');
        });
        this._table.querySelectorAll(`.dropdown-filter-sort span.${order}`).forEach(el => {
            if (parseInt(el.dataset.column) === column) {
                el.classList.add('active');
            }
        });

        this._table.querySelectorAll('.dropdown-filter-icon').forEach(el => {
            el.classList.remove('sorted');
        });
        const th = this._table.querySelector(`thead th:nth-child(${column + 1})`);
        if (th) {
            const icon = th.querySelector('.dropdown-filter-icon');
            if (icon) icon.classList.add('sorted');
        }

        const sorted = this._filterMenus.find(fm => fm.column === column);
        this._sortState = sorted ? { c: this._filterColumnId(sorted), o: order } : null;

        this._updateView();
        this._saveFilters();
    }

    /**
     * Is this a date column for sorting? Yes when the <th> says so (data-type date / datetime), no when it names any other
     * type, and for a column without a type: when every filled cell holds a date.
     */
    _isDateSortColumn(column) {
        const th = this._table.querySelector(`:scope > thead th:nth-child(${column + 1})`);
        const type = th && th.dataset ? th.dataset.type : undefined;
        if (type === 'date' || type === 'datetime') return true;
        if (type) return false;
        let gevonden = 0;
        for (const row of this._table.querySelectorAll(':scope > tbody > tr')) {
            const cell = row.children[column];
            if (!cell) continue;
            const waarde = (cell.dataset && cell.dataset.sort ? cell.dataset.sort : this._getCellValue(cell)).trim();
            if (waarde === '') continue;
            if (this._dateSortKey(waarde) === null) return false;
            gevonden++;
        }
        return gevonden > 0;
    }

    /**
     * A sortable number for a date written as 24-11-2026, 24/11/2026, 24.11.26, 2026-11-24, 24 november 2026 or 24 nov. 2026,
     * optionally with a weekday in front and a time behind it (14:30 or 14:30:15), or null when the text is not a date.
     */
    _dateSortKey(tekst) {
        if (tekst === null || tekst === undefined) return null;
        const t = String(tekst).replace(/\u00a0/g, ' ').trim().toLowerCase();
        if (t === '') return null;
        // De drie patronen één keer gemaakt (LibTable._datumPatronen), niet bij elke cel opnieuw.
        const [numeriek, iso, voluit] = LibTable._datumPatronen;
        let d, m, y, uu, mm, ss;
        let r = numeriek.exec(t);
        if (r) {
            [, d, m, y, uu, mm, ss] = r;
        } else if ((r = iso.exec(t))) {
            [, y, m, d, uu, mm, ss] = r;
        } else if ((r = voluit.exec(t))) {
            let maand;
            [, d, maand, y, uu, mm, ss] = r;
            m = LibTable._maanden[maand];
            if (!m) return null;
        } else {
            return null;
        }
        d = Number(d); m = Number(m); y = Number(y);
        if (y < 100) y += 2000;
        if (m < 1 || m > 12 || d < 1 || d > 31) return null;
        uu = Number(uu || 0); mm = Number(mm || 0); ss = Number(ss || 0);
        if (uu > 23 || mm > 59 || ss > 59) return null;
        return y * 1e10 + m * 1e8 + d * 1e6 + uu * 1e4 + mm * 1e2 + ss;
    }

    _sortableDate(dateStr) {
        if (!dateStr || dateStr.length < 8) return '';

        // Handle YYYY-MM-DD format (ISO, from lib-datepicker), with or without a time behind it
        const iso = dateStr.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T].*)?$/);
        if (iso) {
            return iso[1] + iso[2] + iso[3];
        }

        // Handle DD-MM-YYYY format (Dutch display format)
        const parts = dateStr.split('-');
        if (parts.length === 3 && parts[0].length <= 2) {
            return parts[2] + parts[1].padStart(2, '0') + parts[0].padStart(2, '0');
        }

        return dateStr;
    }

    _updateRowVisibility() {
        // Build filter criteria for checkbox columns
        // Een kolom waarin alles is aangevinkt, filtert niets: die hoeft niet per rij bekeken te worden (bij elke toets in een ander
        // filter liep anders elke lijstkolom van elke rij mee). De gekozen waarden in een Set: opzoeken zonder de lijst af te lopen.
        const checkboxFilters = this._filterMenus.filter(fm => !fm.isDateColumn && !fm.isNumberColumn && !fm.isTextFilterMode && fm.inputs.length > 0
            && !fm.inputs.every(input => input.checked)).map(fm => ({
            column: fm.column,
            selected: new Set(fm.inputs.filter(input => input.checked).map(input => input.value.trim().replace(/ +(?= )/g, '')))
        }));

        // Build filter criteria for text filter columns (> 30 unique values)
        const textFilters = this._filterMenus.filter(fm => fm.isTextFilterMode && fm.textFilter?.value).map(fm => ({
            column: fm.column,
            searchText: fm.textFilter.value.toLowerCase().trim()
        }));

        // Build filter criteria for yes/no columns
        const booleanFilters = this._filterMenus.filter(fm => fm.isBooleanColumn && this._booleanFilterValue(fm)).map(fm => ({
            column: fm.column,
            value: this._booleanFilterValue(fm)
        }));

        // Build filter criteria for date columns
        const dateFilters = this._filterMenus.filter(fm => fm.isDateColumn).map(fm => ({
            column: fm.column,
            from: fm.dateFromInput?.value ? this._sortableDate(fm.dateFromInput.value.trim()) : null,
            to: fm.dateToInput?.value ? this._sortableDate(fm.dateToInput.value.trim()) : null
        }));

        // Build filter criteria for time columns
        const timeFilters = this._filterMenus.filter(fm => fm.isTimeColumn).map(fm => ({
            column: fm.column,
            from: fm.timeFromInput?.value || null,
            to: fm.timeToInput?.value || null
        }));

        // Build filter criteria for number columns
        const numberFilters = this._filterMenus.filter(fm => fm.isNumberColumn).map(fm => ({
            column: fm.column,
            from: fm.numberFromInput?.value !== '' ? parseFloat(fm.numberFromInput.value) : null,
            to: fm.numberToInput?.value !== '' ? parseFloat(fm.numberToInput.value) : null
        }));

        // Eerst voor elke rij uitrekenen of hij zichtbaar blijft, daarna pas verbergen: innerText (datum-, tijd- en getalfilter) na
        // een gewijzigde display dwingt per rij een nieuwe layout af.
        const zichtbaar = this._rows.map(row => {
            const tds = row.children;
            let visible = true;

            // Check checkbox filters
            for (const filter of checkboxFilters) {
                if (tds[filter.column]) {
                    const content = this._getCellValue(tds[filter.column]).trim().replace(/ +(?= )/g, '');
                    if (!filter.selected.has(content)) {
                        visible = false;
                        break;
                    }
                }
            }

            // Check text filters (for columns with > 30 unique values)
            if (visible) {
                for (const tf of textFilters) {
                    if (tds[tf.column]) {
                        const content = this._getCellValue(tds[tf.column]).trim().toLowerCase();
                        if (!content.includes(tf.searchText)) {
                            visible = false;
                            break;
                        }
                    }
                }
            }

            // Check yes/no filters
            if (visible) {
                visible = booleanFilters.every(bf => !tds[bf.column] || this._booleanCellValue(tds[bf.column]) === bf.value);
            }

            // Check date filters
            if (visible) {
                for (const df of dateFilters) {
                    if (df.from || df.to) {
                        if (tds[df.column]) {
                            // Dezelfde datum als bij sorteren: data-sort, anders de tekst, in elke schrijfwijze (ook 14 januari 2027), als
                            // jjjjmmdd zoals van en tot. _sortableDate() kende alleen 2026-11-24 en 24-11-2026 en vergeleek een datum
                            // voluit als tekst, zodat het filter op de datums van een site met datums voluit niet klopte.
                            const cel = tds[df.column];
                            const dateContent = this._getCellValue(cel).trim();
                            const sleutel = this._dateSortKey(cel.dataset && cel.dataset.sort ? cel.dataset.sort : dateContent);
                            const rowDate = sleutel === null ? '' : String(Math.floor(sleutel / 1e6));
                            if (rowDate) {
                                if (df.from && rowDate < df.from) {
                                    visible = false;
                                    break;
                                }
                                if (df.to && rowDate > df.to) {
                                    visible = false;
                                    break;
                                }
                            } else if (!dateContent && (df.from || df.to)) {
                                visible = false;
                                break;
                            }
                        }
                    }
                }
            }

            // Check time filters
            if (visible) {
                for (const tf of timeFilters) {
                    if (tf.from || tf.to) {
                        if (tds[tf.column]) {
                            const timeContent = tds[tf.column].innerText.trim();
                            if (timeContent) {
                                if (tf.from && timeContent < tf.from) {
                                    visible = false;
                                    break;
                                }
                                if (tf.to && timeContent > tf.to) {
                                    visible = false;
                                    break;
                                }
                            } else if (tf.from || tf.to) {
                                visible = false;
                                break;
                            }
                        }
                    }
                }
            }

            // Check number filters
            if (visible) {
                for (const nf of numberFilters) {
                    if (nf.from !== null || nf.to !== null) {
                        if (tds[nf.column]) {
                            const numContent = tds[nf.column].innerText.trim().replace(/[€$£%,\s]/g, '').replace(',', '.');
                            const rowNum = parseFloat(numContent);
                            if (!isNaN(rowNum)) {
                                if (nf.from !== null && rowNum < nf.from) {
                                    visible = false;
                                    break;
                                }
                                if (nf.to !== null && rowNum > nf.to) {
                                    visible = false;
                                    break;
                                }
                            } else if (numContent === '' && (nf.from !== null || nf.to !== null)) {
                                // Empty cells are hidden when a number filter is active
                                visible = false;
                                break;
                            }
                        }
                    }
                }
            }

            return visible;
        });
        this._rows.forEach((row, i) => {
            row.style.display = zichtbaar[i] ? '' : 'none';
            row._ltFilterOk = zichtbaar[i];
        });
        this._toonGroepen();

        this._updateView();
        this._saveFilters();
    }

    _getCellValue(cell) {
        // Check for data-filter attribute first
        if (cell.dataset && cell.dataset.filter) {
            return cell.dataset.filter;
        }
        // For boolean columns, use data-value and convert to Ja/Nee
        if (cell.dataset && cell.dataset.type === 'boolean' && cell.dataset.value !== undefined) {
            const val = cell.dataset.value;
            // Convert boolean values: 1/-1/true/J → Ja, 0/false/N → Nee
            return (val === '1' || val === '-1' || val === 'true' || val === 'J') ? 'Ja' : 'Nee';
        }
        // Then check for inputs
        const input = cell.querySelector('input, select');
        if (input) {
            return input.value || '';
        }
        // Finally use text content. innerText geeft alleen de zichtbare tekst, maar
        // levert een lege string zodra de cel niet gerenderd wordt — een tabblad dat
        // nog niet gekozen is, een dichtgeklapt paneel. Dan valt hij terug op
        // textContent, en die telt ook tekst mee van elementen die bediening zijn en
        // geen inhoud: het rijmenu (⋮) staat in de eerste cel van elke rij, dus élke
        // filterwaarde en élke sorteersleutel van die kolom begon met dat teken.
        // Die elementen gaan er hier expliciet af, zodat het niet uitmaakt of de
        // tabel op dat moment zichtbaar is.
        return this._tekstZonderBediening(cell);
    }

    /**
     * De tekst van een cel zonder de elementen die er alleen zitten om te bedienen.
     * Loopt de directe kinderen langs in plaats van de cel te klonen: dit draait per
     * cel over de hele tabel, en een kloon per cel is bij duizenden rijen merkbaar.
     */
    _tekstZonderBediening(cell) {
        let tekst = '';
        for (const knoop of cell.childNodes) {
            if (knoop.nodeType === 1 && knoop.classList
                && (knoop.classList.contains('row-menu-trigger')
                    || knoop.classList.contains('menutrigger')
                    || knoop.classList.contains('lt-groep-knop')
                    || knoop.classList.contains('lt-kaart-meer')
                    || knoop.classList.contains('dropdown-filter-dropdown'))) {
                continue;
            }
            tekst += knoop.textContent || '';
        }
        return tekst;
    }

    /**
     * Does this column currently filter anything away? Covers all five kinds of
     * filter, not just the checkbox list — a date, time, number or text filter
     * left the column looking untouched.
     * @param {Object} menu - Entry from _filterMenus
     * @returns {boolean}
     */
    _isColumnFiltered(menu) {
        const gevuld = (input) => !!(input && String(input.value).trim() !== '');
        if (menu.isTextFilterMode) return gevuld(menu.textFilter);
        if (menu.isDateColumn) return gevuld(menu.dateFromInput) || gevuld(menu.dateToInput);
        if (menu.isTimeColumn) return gevuld(menu.timeFromInput) || gevuld(menu.timeToInput);
        if (menu.isNumberColumn) return gevuld(menu.numberFromInput) || gevuld(menu.numberToInput);
        if (menu.isBooleanColumn) return this._booleanFilterValue(menu) !== '';
        return !!(menu.selectAllCheckbox && !menu.selectAllCheckbox.checked);
    }

    _updateView() {
        // Note: Even/odd striping now handled by CSS :nth-child selectors
        // No manual class manipulation needed - CSS handles visibility changes natively

        // A filtered column swaps its chevron for a funnel. Sorted and filtered
        // used the same chevron in the same colour, so the header could not tell
        // you which of the two was on.
        let ergensGefilterd = false;
        this._filterMenus.forEach(menu => {
            const gefilterd = this._isColumnFiltered(menu);
            if (gefilterd) ergensGefilterd = true;
            const icon = menu.th.querySelector('.dropdown-filter-icon');
            if (!icon) return;
            icon.classList.toggle('active', gefilterd);
            const glyph = icon.querySelector('.lnr');
            if (glyph) {
                glyph.classList.toggle('lnr-funnel', gefilterd);
                glyph.classList.toggle('lnr-chevron-down', !gefilterd);
            }
        });

        // Tell the page when the table goes from unfiltered to filtered or back,
        // e.g. so the list can hide its record counter while a filter is on.
        if (ergensGefilterd !== !!this._kolomFilterActief) {
            this._kolomFilterActief = ergensGefilterd;
            this.dispatchEvent(new CustomEvent('column-filter-change', {
                bubbles: true,
                detail: { active: ergensGefilterd }
            }));
        }

        this._updateFilterEmptyNotice(ergensGefilterd);

        // Update totals if present
        this._updateTotals();
    }

    /**
     * When the rows are there but every one of them is hidden by a column filter, say so and offer
     * to switch the filter off: an empty list with a filter funnel in a header reads as "nothing
     * found". With no rows at all (a search without matches) the table stays as it is.
     * @param {boolean} ergensGefilterd - whether any column filter is on
     */
    _updateFilterEmptyNotice(ergensGefilterd) {
        // The rows in the DOM right now, not the snapshot in this._rows: a list that loads more rows while scrolling has more of them.
        const rijen = this._table ? Array.from(this._table.querySelectorAll('tbody tr')) : [];
        const alleenFilterVerbergt = ergensGefilterd && rijen.length > 0
            && !rijen.some(row => row.style.display !== 'none');
        let notice = this._filterEmptyNotice;
        if (!alleenFilterVerbergt) {
            if (notice) notice.remove();
            this._filterEmptyNotice = null;
            return;
        }
        if (notice && notice.isConnected) return;
        if (!this._table) return;
        notice = document.createElement('div');
        notice.className = 'lib-table-filter-empty';
        const tekst = document.createElement('p');
        tekst.textContent = 'Geen resultaten: een kolomfilter verbergt alle gevonden regels.';
        const knop = document.createElement('button');
        knop.type = 'button';
        knop.className = 'lib-table-filter-empty__button';
        knop.textContent = 'Filter uitzetten';
        knop.addEventListener('click', () => {
            this.clearFilters();
            this._saveFilters();
        });
        notice.append(tekst, knop);
        this._table.insertAdjacentElement('afterend', notice);
        this._filterEmptyNotice = notice;
    }

    // Totalenrij: <lib-table sum> (of data-sum="y" op de component of de <table>) telt de getalkolommen van de zichtbare rijen op in een rij in de
    // <tfoot>. Per kolom uit met data-sum="n" op de <th>; data-sum="y" op de <th> telt ook een kolom op die niet vanzelf meedoet.
    // Vanzelf doen niet mee: kolommen zonder getallen, percentages, data-type="text" en koppen die een nummer zijn (ID, nr, nummer, volgnummer,
    // jaar, code, postcode). Een cel met data-sum="12.5" levert die waarde in plaats van de zichtbare tekst.
    static get observedAttributes() {
        return ['sum', 'data-sum', 'kaarten'];
    }

    attributeChangedCallback(name) {
        if (!this._ready) return;
        if (name === 'kaarten') { this._kaartenBijwerken(); return; }
        this._updateSumRow();
    }

    _sumEnabled() {
        const aan = (el) => {
            if (!el) return null;
            const v = el.getAttribute('data-sum') ?? el.getAttribute('sum');
            return v === null ? null : !/^(n|no|nee|false|0)$/i.test(v.trim());
        };
        return aan(this) ?? aan(this._table) ?? false;
    }

    // "€ 1.234,50", "-3", "12.5" -> getal met het aantal decimalen; null als het geen getal is.
    static _parseAmount(tekst) {
        let s = String(tekst).replace(/[\s\u00a0]/g, '').replace(/\u2212/g, '-');
        if (/^[-+]?0\d/.test(s)) return null; // voorloopnul: een nummer (telefoon, code), geen aantal
        const euro = s.includes('\u20ac');
        s = s.replace('\u20ac', '');
        if (/^[-+]?(\d{1,3}(\.\d{3})+|\d+)(,\d+)?$/.test(s)) s = s.replace(/\./g, '').replace(',', '.');
        else if (!/^[-+]?\d+\.\d+$/.test(s)) return null;
        const punt = s.indexOf('.');
        return { value: Number(s), decimals: punt < 0 ? 0 : s.length - punt - 1, euro };
    }

    _columnSum(th, cells) {
        const keuze = (th.getAttribute('data-sum') || '').trim().toLowerCase();
        if (keuze === 'n') return null;
        const geforceerd = keuze === 'y';
        if (!geforceerd) {
            const type = th.dataset.type;
            if (type && !['number', 'integer', 'int', 'decimal', 'float', 'currency'].includes(type)) return null;
            // na het opbouwen van het filtermenu bevat de th ook de menuteksten: de koptekst staat bij het menu
            const menu = this._filterMenus.find(m => m.th === th);
            const kop = (menu ? menu.caption : th.textContent).replace(/\s+/g, ' ').trim();
            if (/^(id|jaar|code|postcode)$|\bid$|nr\.?$|nummer$/i.test(kop)) return null;
        }
        let som = 0, decimalen = 0, aantal = 0, euro = true;
        for (const td of cells) {
            const ruw = td.hasAttribute('data-sum') ? td.getAttribute('data-sum') : td.textContent;
            if (ruw.replace(/[\s\u00a0]/g, '') === '' || /^[-\u2013\u2014]$/.test(ruw.trim())) continue;
            const g = LibTable._parseAmount(ruw);
            if (!g) {
                if (geforceerd) continue;
                return null;
            }
            som += g.value;
            decimalen = Math.max(decimalen, Math.min(g.decimals, 4));
            euro = euro && g.euro;
            aantal++;
        }
        if (!aantal) return geforceerd ? '0' : null;
        const tekst = som.toLocaleString('nl-NL', { minimumFractionDigits: decimalen, maximumFractionDigits: decimalen });
        return euro ? '\u20ac ' + tekst : tekst;
    }

    _updateSumRow() {
        if (!this._table) return;
        let rij = this._table.querySelector(':scope > tfoot > tr.lt-sum-row');
        // Zonder totalenrij hoeven de rijen niet langsgelopen te worden (dat gebeurt na elke sortering en elk filter).
        if (!this._sumEnabled()) {
            if (rij) rij.remove();
            return;
        }
        const koppen = Array.from(this._table.querySelectorAll(':scope > thead > tr:first-child > th'));
        // alleen echte gegevensrijen: geen groepskoppen, detailrijen of eigen totaalregels
        const rijen = Array.from(this._table.querySelectorAll(':scope > tbody > tr')).filter(tr => tr.children.length === koppen.length
            && !tr.classList.contains('sortbottom') && !tr.hasAttribute('data-group-parent') && tr.style.display !== 'none' && Array.from(tr.children).every(td => td.tagName === 'TD' && td.colSpan === 1));
        const sommen = this._sumEnabled() && rijen.length ? koppen.map((th, i) => this._columnSum(th, rijen.map(tr => tr.children[i]))) : [];
        if (!sommen.some(s => s !== null)) {
            if (rij) rij.remove();
            return;
        }
        if (!rij || rij.children.length !== koppen.length) {
            if (rij) rij.remove();
            const voet = this._table.tFoot || this._table.createTFoot();
            rij = document.createElement('tr');
            rij.className = 'lt-sum-row sortbottom';
            // kolommen kunnen al herschikt zijn: de nieuwe rij staat in de volgorde van de kop
            const volgorde = koppen[0].parentElement.dataset.ltOrder;
            if (volgorde) rij.dataset.ltOrder = volgorde;
            koppen.forEach(() => rij.appendChild(document.createElement('td')));
            voet.insertBefore(rij, voet.firstChild);
        }
        const label = sommen[0] === null;
        Array.from(rij.children).forEach((td, i) => {
            td.textContent = sommen[i] ?? (i === 0 && label ? 'Totaal' : '');
            td.classList.toggle('lt-num', sommen[i] !== null);
        });
    }

    _updateTotals() {
        this._updateSumRow();
        const totalCells = this._table.querySelectorAll('tfoot td[data-total="Y"]');
        totalCells.forEach(cell => {
            const colIndex = cell.cellIndex;
            let total = 0;
            this._table.querySelectorAll(`tbody tr:not([style*="display: none"]):not([data-group-parent]) td:nth-child(${colIndex + 1})`).forEach(td => {
                const val = td.textContent.replace(/[%€£$]/g, '');
                total += parseInt(val) || 0;
            });

            let value = '';
            if (cell.dataset.totalPreText) value += cell.dataset.totalPreText + '  ';
            value += total;
            if (cell.dataset.totalPostText) value += '  ' + cell.dataset.totalPostText;
            cell.textContent = value;
        });
    }

    _closeAllFilterMenus() {
        const menus = this.querySelectorAll('.dropdown-filter-content');
        menus.forEach((el) => {
            el.style.display = 'none';
        });
    }

    _initializeExportMenu() {
        // Check if export is disabled or no data rows
        // Check both 'export' and 'data-export' attributes on both the component and the table
        if (this.getAttribute('export')?.toLowerCase() === 'n') return;
        if (this.getAttribute('data-export')?.toLowerCase() === 'n') return;
        if (this._table.getAttribute('data-export')?.toLowerCase() === 'n') return;

        // Note: export menu is shown even for empty tables (thead is always present)

        const firstTh = this._table.querySelector('thead th');
        if (!firstTh) return;

        // Skip if export menu already exists (e.g., from PHP-generated table). It may sit in another column than the
        // first: it moves to the first visible column when its own column is hidden (_placeExportMenu).
        if (this._table.querySelector(':scope > thead .menutrigger, :scope > thead .export-menu, :scope > thead .cma-context-menu')) {
            this._placeExportMenu();
            this._kaartenBijwerken();
            return;
        }

        const tableName = this.getAttribute('name') || this._table.dataset.name || this._table.id;

        const trigger = document.createElement('div');
        trigger.className = 'menutrigger';
        trigger.innerHTML = `
            <div class="cma-context-menu export-menu">
                <ul>
                    <li class="exportXLS"><span class="lnr lnr-excel"></span>Export naar Excel</li>
                    <li class="exportCSV"><span class="lnr lnr-csv"></span>Export naar CSV</li>
                    <li class="exportDOC"><span class="lnr lnr-word"></span>Export naar Word</li>
                    <li class="separator" role="separator"></li>
                    <li class="chooseColumns"><span class="lnr lnr-eye"></span>Kolommen kiezen</li>
                </ul>
            </div>
        `;

        trigger.addEventListener('click', (e) => {
            e.stopPropagation();
            // Close all filter dropdowns and other export menus
            this._closeAllFilterMenus();
            // Remember current state before closing all export menus
            const wasOpen = trigger.classList.contains('open');
            this._closeExportMenu();
            // Toggle: if it was open, it's now closed (done above); if it was closed, open it
            if (!wasOpen) {
                trigger.classList.add('open');
            }

            // Het menu hangt vast aan het scherm, niet aan de tabel. Absoluut
            // gepositioneerd werd het namelijk afgeknipt door de eerste ouder met
            // overflow — bij een lijst met één rij is die container maar een paar
            // tientallen pixels hoog, en dan zag je alleen de eerste regel van het
            // menu. Dezelfde aanpak als het filterpaneel van de kolomkop.
            if (trigger.classList.contains('open')) {
                const menu = trigger.querySelector('.cma-context-menu');
                if (menu) {
                    // Het oog lijnt het paneel uit op de KOLOMKOP, niet op het
                    // knopje: links gelijk met de kolomrand, bovenrand over de
                    // koplijn heen (één gedeelde lijn leest als "hoort bij de
                    // kop", een naad als "zweeft eronder"). Anker dus op de th
                    // — de trigger staat een paar pixels bínnen die kop, en op
                    // de trigger ankeren bakte precies die pixels als fout in.
                    // Deze inline waarden winnen van de stylesheetregel voor
                    // dit menu in style.css (die bedient het absolute pad van
                    // form-controller, met zijn eigen anker); fixed is hier
                    // nodig om aan overflow-clipping te ontsnappen.
                    const kop = trigger.closest('th');
                    const anker = (kop || trigger).getBoundingClientRect();
                    menu.style.position = 'fixed';
                    menu.style.left = anker.left + 'px';
                    menu.style.top = (anker.bottom - 1) + 'px';
                    menu.style.bottom = 'auto';
                    requestAnimationFrame(() => {
                        const menuRect = menu.getBoundingClientRect();
                        // Past hij niet onder de knop, dan erboven.
                        if (menuRect.bottom > window.innerHeight) {
                            menu.style.top = Math.max(4, anker.top - menuRect.height - 4) + 'px';
                        }
                        // En binnen de rechterrand blijven.
                        if (menuRect.right > window.innerWidth) {
                            menu.style.left = Math.max(4, window.innerWidth - menuRect.width - 4) + 'px';
                        }
                    });
                }
            }
        });

        // Export handlers
        trigger.querySelector('.exportXLS').addEventListener('click', () => {
            this._export('xlsx', tableName);
        });
        trigger.querySelector('.exportCSV').addEventListener('click', () => {
            this._export('csv', tableName);
        });
        trigger.querySelector('.exportDOC').addEventListener('click', () => {
            this._export('doc', tableName);
        });
        trigger.querySelector('.chooseColumns').addEventListener('click', () => {
            this._closeExportMenu();
            // A host page can take over (the CMA opens its side panel): cancel the event and the built-in dialog stays closed.
            const ev = new CustomEvent('lib-table-choose-columns', { bubbles: true, cancelable: true, detail: { table: this } });
            if (this.dispatchEvent(ev)) this.openFieldChooser();
        });

        // The menu column is usually an action/id column whose header is just a
        // non-breaking space; strip that whitespace/nbsp-only label so it doesn't
        // render as a stray gap right after the menu trigger.
        const menuLabel = firstTh.querySelector('.th-header-wrapper .clicker') || firstTh;
        if (menuLabel && !menuLabel.querySelector('*')
            && !(menuLabel.textContent || '').replace(/ /g, '').trim()) {
            menuLabel.textContent = '';
        }

        // Insert inside th-header-wrapper if it exists, otherwise as first child of th
        const headerWrapper = firstTh.querySelector('.th-header-wrapper');
        if (headerWrapper) {
            headerWrapper.insertBefore(trigger, headerWrapper.firstChild);
        } else {
            firstTh.insertBefore(trigger, firstTh.firstChild);
        }
        this._placeExportMenu();
        this._kaartenBijwerken();   // het vinkje Kaartweergave in het menu
    }

    /**
     * Het exportmenu staat in de eerste zichtbare kolom. Elke kolom kan verborgen worden, ook die van het menu: dan schuift
     * het menu naar de eerstvolgende zichtbare kolom, en terug zodra de eerdere kolom weer zichtbaar is.
     */
    _placeExportMenu() {
        if (!this._table) return;
        const trigger = this._table.querySelector(':scope > thead .menutrigger');
        if (!trigger) return;
        // Alle kopcellen, ook een zonder naam (die kan niet verborgen worden): de eerste die niet verborgen is.
        const hidden = this._hiddenCols || [];
        const verborgen = new Set(this._columnInfo().filter(c => hidden.includes(c.id)).map(c => c.th));
        const doel = Array.from(this._table.querySelectorAll(':scope > thead th')).find(th => !verborgen.has(th));
        if (!doel || doel.contains(trigger)) return;
        const wrapper = doel.querySelector('.th-header-wrapper');
        (wrapper || doel).insertBefore(trigger, (wrapper || doel).firstChild);
    }

    _export(format, tableName) {
        // Lazy load table_functions.js if needed
        if (typeof window.lib_LoadTableFunctions === 'function') {
            window.lib_LoadTableFunctions(() => {
                this._doExport(format, tableName);
            });
        } else {
            this._doExport(format, tableName);
        }
    }

    /**
     * Extract a cell's export value from its content.
     * Handles: <a href>, <input>, <select>, <lib-switch>, checkbox, and falls back to innerText.
     */
    _extractCellValue(cell) {
        var link = cell.querySelector('a[href]');
        if (link) {
            var href = link.getAttribute('href');
            if (href && href !== '#' && href !== 'javascript:void(0)') {
                return href;
            }
        }

        if (cell.querySelector('.lib-bool')) {
            return cell.dataset.filter || cell.querySelector('.lib-bool').title || '';
        }

        var libSwitch = cell.querySelector('lib-switch');
        if (libSwitch) {
            return libSwitch.checked ? (libSwitch.getAttribute('label-on') || 'Ja') : (libSwitch.getAttribute('label-off') || 'Nee');
        }

        var checkbox = cell.querySelector('input[type="checkbox"]');
        if (checkbox) {
            return checkbox.checked ? 'Ja' : 'Nee';
        }

        var select = cell.querySelector('select');
        if (select) {
            var opt = select.options[select.selectedIndex];
            return opt ? opt.text : '';
        }

        var input = cell.querySelector('input, textarea');
        if (input) {
            return input.value || '';
        }

        return cell.innerText.trim();
    }

    _doExport(format, tableName) {
        if (typeof window.TableExport === 'undefined') {
            console.error('TableExport library not available');
            return;
        }

        var table = this._table;

        // Create clean copy of the table
        var clone = table.cloneNode(true);
        clone.id = 'export_' + Math.random().toString(36).substr(2, 9);

        // Remove UI elements that shouldn't be exported
        clone.querySelectorAll('.menutrigger, .dropdown-filter-dropdown, .column-resize-handle').forEach(function(el) { el.remove(); });
        clone.querySelectorAll('.clicker').forEach(function(el) { el.classList.remove('clicker'); });

        // Verborgen (weggefilterde) rijen gaan eruit; elke rij die blijft, houdt zijn eigen bronrij. Na het weghalen telt de index van de
        // kopie niet meer gelijk op met die van de bron, dus de paren worden vóór het weghalen gemaakt.
        var sourceRows = table.querySelectorAll('tbody tr');
        var cloneRows = clone.querySelectorAll('tbody tr');
        var paren = [];
        for (var i = 0; i < cloneRows.length; i++) {
            if (sourceRows[i] && sourceRows[i].style.display === 'none') {
                cloneRows[i].remove();
            } else {
                paren.push([cloneRows[i], sourceRows[i] || null]);
            }
        }

        // Replace cell contents with extracted values (form controls, links, etc.)
        var self = this;
        paren.forEach(function(paar) {
            var cloneRow = paar[0];
            var sourceRow = paar[1];

            cloneRow.querySelectorAll('td').forEach(function(td, colIndex) {
                var sourceCell = sourceRow ? sourceRow.children[colIndex] : null;
                var cellToRead = sourceCell || td;

                var hasControls = cellToRead.querySelector('a[href], input, select, textarea, lib-switch, .lib-bool');
                if (hasControls) {
                    td.textContent = self._extractCellValue(cellToRead);
                }
            });
        });

        // Append to body for TableExport to read
        clone.style.position = 'absolute';
        clone.style.left = '-9999px';
        document.body.appendChild(clone);

        TableExport.prototype.charset = 'charset=utf-8';

        var formatMap = {
            'xlsx': 'xlsx',
            'csv': 'csv',
            'doc': 'txt'
        };

        var instance = new TableExport(clone, {
            formats: [formatMap[format]],
            exportButtons: false,
            trimWhitespace: true
        });

        var formatKey = format === 'xlsx' ? 'XLSX' : format === 'csv' ? 'CSV' : 'TXT';
        var exportData = instance.getExportData()[clone.id][instance.CONSTANTS.FORMAT[formatKey]];

        clone.remove();
        instance.export2file(exportData.data, exportData.mimeType, tableName, exportData.fileExtension);
        // Meteen laten zien dat de download is gestart (de bibliotheek laadt bij de eerste export, dat duurt even)
        if (window.libToast && typeof window.libToast.success === 'function') {
            window.libToast.success('Download gestart: ' + (tableName || 'tabel_export') + exportData.fileExtension);
        }
    }

    _closeExportMenu() {
        this.querySelectorAll('.menutrigger.open').forEach(el => {
            el.classList.remove('open');
        });
    }

    // Public API
    refresh() {
        if (!this._table) return;
        // Remove old filter menus from header
        this._filterMenus = [];
        this._table.querySelectorAll('thead th').forEach(th => {
            const wrapper = th.querySelector('.th-header-wrapper');
            if (wrapper) {
                // Restore original header text
                const clicker = wrapper.querySelector('.clicker');
                th.innerHTML = clicker ? clicker.innerHTML : '';
                th.classList.remove('truncated');
                delete th.dataset.tooltip;
            }
        });
        // Re-collect rows and rebuild filters
        this._rows = Array.from(this._table.querySelectorAll('tbody tr'));
        this._restoreColumnOrder();
        this._applyNoWrap();
        this._initializeFilters();
        this._restoreFilters();
        this._restoreHiddenColumns();
        this._applyNumericAlignment();
        // Resetting th.innerHTML above also wiped the export menu (it lives in the
        // first th's .th-header-wrapper); rebuild it like the first initialisation does.
        this._initializeExportMenu();
        this._updateView();
        // The header cells were rebuilt again: let the page re-attach what it hangs on
        // a th (the CMA's column resize handles), same as after the first build.
        this.dispatchEvent(new CustomEvent('lib-table-ready', { bubbles: true }));
    }

    // Reset the filter of one column to "everything".
    _clearMenuFilter(menu) {
        if (menu.selectAllCheckbox) {
            menu.selectAllCheckbox.checked = true;
        }
        this._toggleAll(menu, true);
        this._setBooleanFilterValue(menu, '');
        if (menu.searchFilter) {
            menu.searchFilter.value = '';
        }
        if (menu.textFilter) {
            menu.textFilter.value = '';
        }
        if (menu.dateFromInput) {
            menu.dateFromInput.value = '';
        }
        if (menu.dateToInput) {
            menu.dateToInput.value = '';
        }
        if (menu.timeFromInput) {
            menu.timeFromInput.value = '';
        }
        if (menu.timeToInput) {
            menu.timeToInput.value = '';
        }
        if (menu.numberFromInput) {
            menu.numberFromInput.value = '';
        }
        if (menu.numberToInput) {
            menu.numberToInput.value = '';
        }
    }

    clearFilters() {
        this._filterMenus.forEach(menu => this._clearMenuFilter(menu));
        this._updateRowVisibility();
    }

    // --- Column visibility (the eye per column + the field chooser) -----------
    // Hidden columns are remembered per list (same key scheme as the column filters, prefix
    // cma_tableCols_) and hidden with one generated <style> rule per column index, so rows that
    // load later (scrolling, refresh) are hidden too and the column indexes the filters work
    // on do not shift. Every column can be hidden, also the one holding the export menu: the menu
    // then moves to the first visible column (_placeExportMenu).

    _colsStorageKey() {
        const key = this._filterStorageKey();
        return key ? key.replace('cma_tableFilter_', 'cma_tableCols_') : null;
    }

    // One entry per header cell that can be identified: {id, th, column, caption, menu}.
    _columnInfo() {
        if (!this._table) return [];
        const out = [];
        this._table.querySelectorAll(':scope > thead th').forEach((th) => {
            const menu = this._filterMenus.find(fm => fm.th === th) || null;
            const clicker = th.querySelector('.clicker');
            const caption = ((menu && menu.caption) || (clicker ? clicker.textContent : th.textContent) || '')
                .replace(/\s+/g, ' ').trim();
            const id = (th.dataset && th.dataset.field) || caption;
            if (!id) return;
            out.push({ id, th, column: th.cellIndex, caption, menu });
        });
        return out;
    }

    _restoreHiddenColumns() {
        this._hiddenCols = [];
        const key = this._colsStorageKey();
        if (key) {
            try {
                const raw = localStorage.getItem(key);
                const list = raw ? JSON.parse(raw) : [];
                if (Array.isArray(list)) this._hiddenCols = list.filter(x => typeof x === 'string');
            } catch (e) { /* no localStorage: nothing remembered */ }
        }
        this._applyHiddenColumns();
    }

    _saveHiddenColumns() {
        const key = this._colsStorageKey();
        if (!key) return;
        try {
            if (this._hiddenCols.length) localStorage.setItem(key, JSON.stringify(this._hiddenCols));
            else localStorage.removeItem(key);
        } catch (e) { /* quota / unavailable: non-fatal */ }
    }

    _applyHiddenColumns() {
        if (!this._table) return;
        const hidden = this._hiddenCols || [];
        if (!this._table.dataset.ltId) {
            LibTable._colSeq = (LibTable._colSeq || 0) + 1;
            this._table.dataset.ltId = 'lt' + LibTable._colSeq;
        }
        let style = this._colStyle;
        if (!style || !style.isConnected) {
            style = document.createElement('style');
            style.setAttribute('data-lib-table-cols', '');
            this.appendChild(style);
            this._colStyle = style;
        }
        const base = 'table[data-lt-id="' + this._table.dataset.ltId + '"] > ';
        const rules = [];
        let verborgen = 0;
        const kolommen = this._columnInfo();
        kolommen.forEach((c) => {
            if (!hidden.includes(c.id)) return;
            verborgen++;
            ['thead', 'tbody', 'tfoot'].forEach(sec => rules.push(base + sec + ' > tr > :nth-child(' + (c.column + 1) + ')'));
        });
        style.textContent = rules.length ? rules.join(',\n') + ' { display: none !important; }' : '';
        // The last visible column cannot be hidden: with one left, the eyes go away.
        this._table.classList.toggle('lib-table-one-col', kolommen.length - verborgen <= 1);
        this._placeExportMenu();
        this._updateHiddenColumnsNotice(verborgen);
        this._kaartenBijwerken();
    }

    /**
     * Kaarten op een telefoon (smaller dan 768px én een aanraakscherm, dezelfde voorwaarde als het telefoonblok van de site): elke
     * regel een kaart in plaats van een regel die opzij schuift. Op de kaart de eerste ingevulde velden in de volgorde van de kolommen
     * (kaart-velden, standaard 3; het eerste is de kop van de kaart), de andere onder het pijltje rechtsboven; lege velden vallen weg, elk veld met zijn
     * kolomnaam ervoor (data-kop). Welke velden vooraan staan, kies je met Kolommen kiezen (volgorde en zichtbaarheid); daar wijst de
     * regel boven de kaarten naar. De kolomkoppen staan als een rij knoppen boven de kaarten: daarmee sorteer en filter je zoals
     * altijd. Uit met het attribuut geen-kaarten (een tabel om kolommen te vergelijken, of een lijst met een eigen telefoonweergave).
     */
    _initKaarten() {
        if (this._kaartMq !== undefined) return;
        this._kaartMq = window.matchMedia ? window.matchMedia('(max-width: 767.98px) and (pointer: coarse)') : null;
        if (!this._kaartMq) return;
        this._kaartMqHandler = () => this._kaartenBijwerken();
        this._kaartMq.addEventListener('change', this._kaartMqHandler);
        // Het pijltje: openklappen zonder de regel te openen (een button telt in _initializeRowLinks als eigen gedrag).
        this._table.addEventListener('click', (e) => {
            const knop = e.target.closest('.lt-kaart-meer');
            if (!knop || !this._table.contains(knop)) return;
            e.preventDefault();
            e.stopPropagation();
            const tr = knop.closest('tr');
            const open = tr.classList.toggle('lt-kaart-open');
            knop.setAttribute('aria-expanded', open ? 'true' : 'false');
            knop.setAttribute('aria-label', open ? 'Minder velden' : 'Alle velden');
            knop.dataset.tooltip = open ? 'Minder velden' : 'Alle velden';
        });
    }

    // De keuze Kaartweergave in het exportmenu, per lijst in localStorage ('0' = als tabel). Zonder keuze: kaarten.
    _kaartStorageKey() {
        const key = this._filterStorageKey();
        return key ? key.replace('cma_tableFilter_', 'cma_tableKaarten_') : null;
    }

    _kaartKeuze() {
        const key = this._kaartStorageKey();
        try { return !(key && localStorage.getItem(key) === '0'); } catch (e) { return true; }
    }

    _kaartKeuzeBewaren(aan) {
        const key = this._kaartStorageKey();
        if (!key) return;
        try {
            if (aan) localStorage.removeItem(key); else localStorage.setItem(key, '0');
        } catch (e) { /* geen opslag (privévenster): de keuze geldt tot de pagina opnieuw laadt */ }
    }

    // Het vinkje Kaartweergave onder Kolommen kiezen, alleen op een telefoon.
    _kaartMenuBijwerken(telefoon) {
        const lijst = this._table.querySelector(':scope > thead .export-menu ul');
        if (!lijst) return;
        let item = lijst.querySelector(':scope > li.lt-kaart-keuze');
        if (!item && telefoon) {
            item = document.createElement('li');
            item.className = 'lt-kaart-keuze';
            item.setAttribute('role', 'menuitemcheckbox');
            const vinkje = document.createElement('input');
            vinkje.type = 'checkbox';
            vinkje.tabIndex = -1;
            vinkje.setAttribute('aria-hidden', 'true');
            item.append(vinkje, document.createTextNode('Kaartweergave'));
            item.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                const aan = !this._kaartKeuze();
                this._kaartKeuzeBewaren(aan);
                this._kaartUit = !aan;
                this._closeExportMenu();
                this._kaartenBijwerken();
            });
            lijst.appendChild(item);
        }
        if (!item) return;
        item.hidden = !telefoon;
        const aan = !this._kaartUit && this._kaartKeuze();
        item.setAttribute('aria-checked', aan ? 'true' : 'false');
        item.querySelector('input').checked = aan;
    }

    _kaartenBijwerken() {
        if (!this._table) return;
        // kaarten: altijd kaarten, ook op een computer (een voorbeeld, zoals in de storybook).
        const telefoon = (!!(this._kaartMq && this._kaartMq.matches) || this.hasAttribute('kaarten')) && !this.hasAttribute('geen-kaarten');
        this._kaartMenuBijwerken(telefoon);
        const aan = telefoon && !this._kaartUit && this._kaartKeuze();
        this.classList.toggle('lt-kaarten', aan);
        if (!aan) {
            if (this._kaartHint) this._kaartHint.hidden = true;
            return;
        }
        const verborgen = this._hiddenCols || [];
        const kolommen = this._columnInfo();
        const kop = new Map(kolommen.map(c => [c.column, c.caption]));
        const zichtbaar = kolommen.filter(c => !verborgen.includes(c.id)).map(c => c.column).sort((a, b) => a - b);
        const aantal = Math.max(1, parseInt(this.getAttribute('kaart-velden'), 10) || 3);
        const leeg = (td) => !this._tekstZonderBediening(td).trim()
            && !td.querySelector('img, svg, input, select, textarea, button:not(.lt-kaart-meer), lib-switch, .lib-bool, [class*="lnr-"]:not(.lt-kaart-meer)');
        this._table.querySelectorAll(':scope > tbody > tr, :scope > tfoot > tr').forEach((tr) => {
            // Per regel: de eerste ingevulde velden in de volgorde van de kolommen. Is een veld leeg, dan schuift het volgende op, zodat
            // een kaart nooit leeg is als er verderop wél iets staat.
            const cellen = Array.from(tr.cells);
            cellen.forEach((td) => {
                td.dataset.kop = kop.get(td.cellIndex) || '';
                td.classList.toggle('lt-leeg', leeg(td));
            });
            const gevuld = cellen.filter(td => zichtbaar.includes(td.cellIndex) && !td.classList.contains('lt-leeg'))
                .sort((a, b) => a.cellIndex - b.cellIndex);
            const voor = new Set(gevuld.slice(0, aantal));
            const kopCel = gevuld[0] || cellen.find(td => td.cellIndex === zichtbaar[0]) || cellen[0];
            cellen.forEach((td) => {
                td.classList.toggle('lt-kaart-kop', td === kopCel);
                td.classList.toggle('lt-kaart-voor', voor.has(td));
            });
            const meer = gevuld.length > voor.size;
            // Het pijltje staat in de kop van de kaart (die staat er altijd, ook leeg): een cel die verborgen is, verbergt ook zijn knop.
            let knop = tr.querySelector(':scope > td > .lt-kaart-meer');
            if (meer && kopCel) {
                if (!knop) {
                    knop = document.createElement('button');
                    knop.type = 'button';
                    knop.className = 'lt-kaart-meer lnr lnr-chevron-down';
                    knop.setAttribute('aria-expanded', 'false');
                    knop.setAttribute('aria-label', 'Alle velden');
                    knop.dataset.tooltip = 'Alle velden';
                }
                if (knop.parentElement !== kopCel) kopCel.appendChild(knop);
            } else if (knop) {
                knop.remove();
                tr.classList.remove('lt-kaart-open');
            }
        });
        // De regel boven de kaarten: wat er op de kaart staat, met de weg naar Kolommen kiezen. Alleen als er iets te kiezen valt.
        if (!this._kaartHint || !this._kaartHint.isConnected) {
            const hint = document.createElement('p');
            hint.className = 'lt-kaart-hint toelichting';
            const tekst = document.createElement('span');
            const knop = document.createElement('button');
            knop.type = 'button';
            knop.className = 'lib-table-cols-link';
            knop.textContent = 'Kolommen kiezen';
            knop.addEventListener('click', () => this.openFieldChooser());
            hint.append(tekst, document.createTextNode(' '), knop);
            this._table.insertAdjacentElement('beforebegin', hint);
            this._kaartHint = hint;
        }
        const opKaart = Math.min(aantal, zichtbaar.length);
        this._kaartHint.querySelector('span').textContent = (opKaart === 1 ? 'Het eerste ingevulde veld staat' : 'De eerste ' + opKaart + ' ingevulde velden staan') + ' op de kaart.';
        this._kaartHint.hidden = kolommen.length <= 1;
    }

    // Under the table: how many columns are hidden, with a way back.
    _updateHiddenColumnsNotice(aantal) {
        let notice = this._colsNotice;
        if (!aantal) {
            if (notice) notice.remove();
            this._colsNotice = null;
            return;
        }
        const tekst = aantal === 1 ? '1 kolom verborgen' : aantal + ' kolommen verborgen';
        if (notice && notice.isConnected) {
            notice.querySelector('span').textContent = tekst;
            return;
        }
        notice = document.createElement('p');
        notice.className = 'lib-table-cols-notice toelichting';
        const span = document.createElement('span');
        span.textContent = tekst;
        const knop = document.createElement('button');
        knop.type = 'button';
        knop.className = 'lib-table-cols-link';
        knop.textContent = 'Kolommen kiezen';
        knop.addEventListener('click', () => this.openFieldChooser());
        notice.append(span, document.createTextNode('. '), knop);
        this._table.insertAdjacentElement('afterend', notice);
        this._colsNotice = notice;
    }

    // Which of these column ids has an active filter? Returns the column infos.
    _filteredColumns(ids) {
        const state = this._serializeFilters();
        return this._columnInfo().filter(c => ids.includes(c.id) && state[c.id] && c.menu);
    }

    /**
     * Ask before hiding columns that carry an active filter: a filter on a column you can no
     * longer see keeps hiding rows without any sign of why. Confirming also switches those
     * filters off. Resolves to false when the user backs out.
     */
    async _confirmHideFiltered(ids) {
        const gefilterd = this._filteredColumns(ids);
        if (!gefilterd.length) return true;
        const namen = gefilterd.map(c => "'" + c.caption + "'").join(', ');
        const vraag = (gefilterd.length === 1 ? 'Op de kolom ' + namen + ' staat een filter.' : 'Op de kolommen ' + namen + ' staat een filter.')
            + ' Verbergen en het filter uitzetten?';
        let ok;
        if (window.LibDialog && typeof window.LibDialog.confirm === 'function') {
            ok = await window.LibDialog.confirm(vraag, { title: 'Kolom verbergen', confirmText: 'Verbergen', cancelText: 'Annuleren' });
        } else {
            ok = window.confirm(vraag);
        }
        if (!ok) return false;
        gefilterd.forEach(c => this._clearMenuFilter(c.menu));
        this._updateRowVisibility();
        this._saveFilters();
        return true;
    }

    async _hideColumn(menu) {
        const info = this._columnInfo().find(c => c.th === menu.th);
        if (!info) return;
        // Never hide the last visible column (the export menu moves to the next visible one: _placeExportMenu).
        const zichtbaar = this._columnInfo().filter(c => !(this._hiddenCols || []).includes(c.id)).length;
        if (zichtbaar <= 1) return;
        if (!(await this._confirmHideFiltered([info.id]))) return;
        this._hiddenCols = (this._hiddenCols || []).filter(x => x !== info.id).concat(info.id);
        this._saveHiddenColumns();
        this._applyHiddenColumns();
    }

    /** Public: show every column again. */
    showAllColumns() {
        this._hiddenCols = [];
        this._saveHiddenColumns();
        this._applyHiddenColumns();
    }

    // --- Column order ---------------------------------------------------------
    // The chosen order is remembered per list (cma_tableColOrder_*). Cells are moved in the header and in every
    // row; each row carries the order it is in now (data-lt-order), so rows that arrive later in the server's
    // order (scrolling, refresh) are brought in line too. The first column (export menu / row actions) stays put.

    _headerIds() {
        return Array.from(this._table.querySelectorAll(':scope > thead th')).map((th) => {
            const clicker = th.querySelector('.clicker');
            const caption = ((clicker ? clicker.textContent : th.textContent) || '').replace(/\s+/g, ' ').trim();
            return (th.dataset && th.dataset.field) || caption;
        });
    }

    _colOrderKey() {
        const key = this._filterStorageKey();
        return key ? key.replace('cma_tableFilter_', 'cma_tableColOrder_') : null;
    }

    _restoreColumnOrder() {
        if (!this._table) return;
        if (!this._colOrigIds) this._colOrigIds = this._headerIds();
        this._colOrder = [];
        const key = this._colOrderKey();
        if (key) {
            try {
                const raw = localStorage.getItem(key);
                const list = raw ? JSON.parse(raw) : [];
                if (Array.isArray(list)) this._colOrder = list.filter(x => typeof x === 'string');
            } catch (e) { /* nothing remembered */ }
        }
        this._applyColumnOrder();
    }

    _saveColumnOrder() {
        const key = this._colOrderKey();
        if (!key) return;
        try {
            if (this._colOrder.length) localStorage.setItem(key, JSON.stringify(this._colOrder));
            else localStorage.removeItem(key);
        } catch (e) { /* non-fatal */ }
    }

    _applyColumnOrder() {
        if (!this._table) return;
        const ids = this._headerIds();
        const n = ids.length;
        const orig = this._colOrigIds || ids;
        // The columns that may move: identified ones, not the first.
        const slots = [];
        ids.forEach((id, i) => { if (i > 0 && id) slots.push(i); });
        const movable = slots.map(i => ids[i]);
        const origMovable = orig.filter(id => id && movable.includes(id) && orig.indexOf(id) > 0);
        const saved = (this._colOrder || []).filter(id => movable.includes(id));
        const wanted = saved.concat(origMovable.filter(id => !saved.includes(id)));
        const target = ids.slice();
        slots.forEach((slot, k) => { target[slot] = wanted[k]; });
        const sig = target.join('\u0001');
        const rows = this._table.querySelectorAll(':scope > thead > tr, :scope > tbody > tr, :scope > tfoot > tr');
        rows.forEach((row) => {
            const cells = Array.from(row.children);
            if (cells.length !== n) return;
            const rowIds = row.dataset.ltOrder ? row.dataset.ltOrder.split('\u0001') : (row.parentElement.tagName === 'THEAD' ? ids : orig);
            if (rowIds.length !== n) return;
            if (rowIds.join('\u0001') === sig) { row.dataset.ltOrder = sig; return; }
            const byId = {};
            rowIds.forEach((id, i) => { if (id) byId[id] = cells[i]; });
            const next = cells.slice();
            for (const slot of slots) {
                if (!byId[target[slot]]) return;
                next[slot] = byId[target[slot]];
            }
            next.forEach(c => row.appendChild(c));
            row.dataset.ltOrder = sig;
        });
    }

    /** Public: the field chooser, a standard <lib-dialog>: show/hide per column and drag to reorder. */
    async openFieldChooser() {
        if (!this._table || document.querySelector('lib-dialog[data-lt-chooser]')) return;
        const hidden = this._hiddenCols || [];
        const kolommen = this._columnInfo();
        const esc = (t) => String(t).replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
        const dialog = document.createElement('lib-dialog');
        dialog.setAttribute('data-lt-chooser', '');
        dialog.setAttribute('no-maximize', '');
        dialog.setAttribute('heading', 'Kolommen kiezen');
        dialog.setAttribute('size', 'small');
        const vast = (c) => c.column === 0;
        const rij = (c, i) => '<div class="lt-chooser-item' + (vast(c) ? ' fixed' : '') + '" data-i="' + i + '"' + (vast(c) ? '' : ' draggable="true"') + '>'
            + '<span class="lt-chooser-handle">' + (vast(c) ? '&nbsp;' : '&#9776;') + '</span>'
            + '<label><input type="checkbox"' + (hidden.includes(c.id) ? '' : ' checked') + '> <span class="lt-chooser-name">' + esc(c.caption || c.id) + '</span></label></div>';
        dialog.innerHTML = '<div class="lt-chooser-toolbar"><label><input type="checkbox" class="lt-chooser-allcb"> Alles</label>'
            + '<span class="lt-chooser-spacer"></span>'
            + '<a href="javascript:void(0)" class="lt-chooser-up" title="Omhoog"><span class="lnr lnr-chevron-up"></span></a>'
            + '<a href="javascript:void(0)" class="lt-chooser-down" title="Omlaag"><span class="lnr lnr-chevron-down"></span></a></div>'
            + '<div class="lt-chooser-list" tabindex="0">' + kolommen.map(rij).join('') + '</div>'
            + '<div slot="footer" style="display:flex;gap:8px;justify-content:flex-end;width:100%">'
            // Zoals de kolommenkiezer van de CMA (form-controller.js): Standaard en Toon, geen Annuleren (het kruis in de kop en Esc sluiten zonder iets te veranderen).
            + '<button type="button" class="btn-secondary lt-chooser-reset">Standaard</button>'
            + '<button type="button" class="btn-primary" onclick="this.closest(\'lib-dialog\').close(true)">Toon</button>'
            + '</div>';
        const lijst = dialog.querySelector('.lt-chooser-list');
        const allCb = dialog.querySelector('.lt-chooser-allcb');
        const items = () => Array.from(lijst.querySelectorAll('.lt-chooser-item'));
        const boxes = () => items().map(it => it.querySelector('input')).filter(cb => !cb.disabled);
        const syncAll = () => { const b = boxes(); allCb.checked = b.length > 0 && b.every(cb => cb.checked); };
        syncAll();
        // At least one column stays checked: a table without columns is useless.
        const minstensEen = (laatste) => {
            const alle = items().map(it => it.querySelector('input'));
            if (alle.some(cb => cb.checked)) return;
            (laatste || alle[0]).checked = true;
        };
        allCb.addEventListener('change', () => { boxes().forEach(cb => { cb.checked = allCb.checked; }); minstensEen(); syncAll(); });
        lijst.addEventListener('change', (e) => { minstensEen(e.target); syncAll(); });
        // Select a row (click outside the checkbox) to move it with the arrows.
        let gekozen = null;
        const kies = (it) => { items().forEach(x => x.classList.remove('focused')); gekozen = it; if (it) it.classList.add('focused'); };
        lijst.addEventListener('click', (e) => { const it = e.target.closest('.lt-chooser-item'); if (it && !e.target.closest('input')) kies(it); });
        const verplaats = (richting) => {
            if (!gekozen || gekozen.classList.contains('fixed')) return;
            const buur = richting < 0 ? gekozen.previousElementSibling : gekozen.nextElementSibling;
            if (!buur || buur.classList.contains('fixed')) return;
            if (richting < 0) lijst.insertBefore(gekozen, buur); else lijst.insertBefore(buur, gekozen);
            gekozen.scrollIntoView({ block: 'nearest' });
        };
        dialog.querySelector('.lt-chooser-up').addEventListener('click', () => verplaats(-1));
        dialog.querySelector('.lt-chooser-down').addEventListener('click', () => verplaats(1));
        // Drag and drop.
        let sleep = null;
        lijst.addEventListener('dragstart', (e) => { const it = e.target.closest('.lt-chooser-item'); if (!it || it.classList.contains('fixed')) return; sleep = it; it.classList.add('dragging'); e.dataTransfer.effectAllowed = 'move'; });
        lijst.addEventListener('dragend', () => { if (sleep) sleep.classList.remove('dragging'); sleep = null; lijst.querySelectorAll('.drag-over').forEach(x => x.classList.remove('drag-over')); });
        lijst.addEventListener('dragover', (e) => { const it = e.target.closest('.lt-chooser-item'); if (!sleep || !it || it === sleep) return; e.preventDefault(); lijst.querySelectorAll('.drag-over').forEach(x => x.classList.remove('drag-over')); if (!it.classList.contains('fixed')) it.classList.add('drag-over'); });
        lijst.addEventListener('drop', (e) => {
            const it = e.target.closest('.lt-chooser-item');
            if (!sleep || !it || it === sleep || it.classList.contains('fixed')) return;
            e.preventDefault();
            const alle = items();
            if (alle.indexOf(sleep) < alle.indexOf(it)) lijst.insertBefore(sleep, it.nextSibling); else lijst.insertBefore(sleep, it);
        });
        let standaard = false;
        dialog.querySelector('.lt-chooser-reset').addEventListener('click', () => { standaard = true; dialog.close(true); });
        document.body.appendChild(dialog);
        const ok = await dialog.open();
        const nieuwVerborgen = [];
        const nieuweVolgorde = [];
        items().forEach((it) => {
            const c = kolommen[parseInt(it.dataset.i, 10)];
            if (!vast(c)) nieuweVolgorde.push(c.id);
            const cb = it.querySelector('input');
            if (!cb.checked && !cb.disabled) nieuwVerborgen.push(c.id);
        });
        dialog.remove();
        if (!ok) return;
        const verborgen = standaard ? [] : nieuwVerborgen;
        const volgorde = standaard ? [] : nieuweVolgorde;
        const erbijVerborgen = verborgen.filter(id => !hidden.includes(id));
        if (!(await this._confirmHideFiltered(erbijVerborgen))) return;
        const huidig = kolommen.filter(c => !vast(c)).map(c => c.id);
        const doel = standaard ? (this._colOrigIds || huidig).filter(id => huidig.includes(id)) : volgorde;
        const orderChanged = huidig.join('\u0001') !== doel.join('\u0001');
        this._hiddenCols = verborgen;
        this._saveHiddenColumns();
        if (orderChanged) {
            this._saveFilters();
            this._colOrder = volgorde;
            this._saveColumnOrder();
            this._applyColumnOrder();
            this.refresh();
        } else {
            this._applyHiddenColumns();
        }
    }

    // --- Column-filter persistence (localStorage) --------------------------
    // The last applied column filters are remembered per form and re-applied on
    // the next render, matching the existing cma_* persistence pattern
    // (cma_filter_field_, cma_lastRecord_, cma_lastViewMode), together with the
    // chosen sort order. Keyed on the table's data-json-form / data-name so it is
    // stable per list. A table without either (most front-end lists) is keyed on
    // page path + column captions instead: table ids can be random per render,
    // the captions are not.

    _filterStorageKey() {
        if (!this._table) return null;
        var form = this._table.getAttribute('data-json-form') ||
                   this._table.getAttribute('data-name') || '';
        if (form) return 'cma_tableFilter_' + form;
        // Captions from the header cells (the menus may not exist yet), sorted: moving a column must not change the key.
        var caps = Array.from(this._table.querySelectorAll(':scope > thead th')).map(function(th) {
            var c = th.querySelector('.clicker') || th;
            return (c.textContent || '').replace(/\s+/g, ' ').trim();
        }).sort().join('|');
        if (!caps.replace(/\|/g, '')) return null;
        return 'cma_tableFilter_' + location.pathname + '::' + caps;
    }

    // Column identity inside the saved state: data-field when present, else the caption.
    _filterColumnId(fm) {
        var field = (fm.th && fm.th.dataset) ? (fm.th.dataset.field || '') : '';
        return field || fm.caption || '';
    }

    _normalizeFilterValue(v) {
        return String(v == null ? '' : v).trim().replace(/ +(?= )/g, '');
    }

    // Serialize only the ACTIVE filters. Checkbox columns store the excluded
    // (unchecked) values — usually the short list — so a value that only appears
    // in a later dataset defaults to included.
    _serializeFilters() {
        var state = {};
        var self = this;
        this._filterMenus.forEach(function(fm) {
            var field = self._filterColumnId(fm);
            if (!field || field === '__sort') return;
            if (fm.isDateColumn) {
                var df = fm.dateFromInput ? fm.dateFromInput.value : '';
                var dt = fm.dateToInput ? fm.dateToInput.value : '';
                if (df || dt) state[field] = { t: 'd', f: df, to: dt };
            } else if (fm.isTimeColumn) {
                var tf = fm.timeFromInput ? fm.timeFromInput.value : '';
                var tt = fm.timeToInput ? fm.timeToInput.value : '';
                if (tf || tt) state[field] = { t: 'ti', f: tf, to: tt };
            } else if (fm.isNumberColumn) {
                var nf = fm.numberFromInput ? fm.numberFromInput.value : '';
                var nt = fm.numberToInput ? fm.numberToInput.value : '';
                if (nf !== '' || nt !== '') state[field] = { t: 'n', f: nf, to: nt };
            } else if (fm.isBooleanColumn) {
                var bv = self._booleanFilterValue(fm);
                if (bv) state[field] = { t: 'b', v: bv };
            } else if (fm.isTextFilterMode) {
                var tv = fm.textFilter ? fm.textFilter.value : '';
                if (tv) state[field] = { t: 'x', v: tv };
            } else if (fm.inputs && fm.inputs.length) {
                var excluded = fm.inputs.filter(function(i) { return !i.checked; })
                    .map(function(i) { return self._normalizeFilterValue(i.value); });
                if (excluded.length) state[field] = { t: 'c', ex: excluded };
            }
        });
        if (this._sortState && this._sortState.c) {
            state.__sort = this._sortState;
        }
        return state;
    }

    _saveFilters() {
        if (this._restoringFilters) return;
        // No rows (a search without matches): there are no values to build the filter menus from, so the
        // state read from them is empty. Keep the saved filter; it is applied again when rows come back.
        if (!this._rows || this._rows.length === 0) return;
        var key = this._filterStorageKey();
        if (!key) return;
        try {
            var state = this._serializeFilters();
            if (Object.keys(state).length) {
                localStorage.setItem(key, JSON.stringify(state));
            } else {
                localStorage.removeItem(key);
            }
        } catch (e) { /* localStorage unavailable / quota — non-fatal */ }
    }

    _restoreFilters() {
        var key = this._filterStorageKey();
        if (!key || !this._filterMenus.length) return;
        var state;
        try {
            var raw = localStorage.getItem(key);
            if (!raw) return;
            state = JSON.parse(raw);
        } catch (e) { return; }
        if (!state || typeof state !== 'object') return;

        var self = this;
        this._restoringFilters = true;
        var applied = false;
        this._filterMenus.forEach(function(fm) {
            var field = self._filterColumnId(fm);
            var s = field && field !== '__sort' && state[field];
            if (!s) return;
            if (s.t === 'b' && fm.isBooleanColumn) {
                self._setBooleanFilterValue(fm, s.v);
                applied = true;
            } else if (s.t === 'c' && fm.isBooleanColumn) {
                // A saved tick list with exactly one of Ja/Nee unticked means the other one
                var uit = (s.ex || []).filter(function(v) { return v === 'Ja' || v === 'Nee'; });
                if (uit.length === 1) {
                    self._setBooleanFilterValue(fm, uit[0] === 'Ja' ? 'Nee' : 'Ja');
                    applied = true;
                }
            } else if (s.t === 'c' && fm.inputs && fm.inputs.length) {
                var ex = s.ex || [];
                fm.inputs.forEach(function(i) {
                    i.checked = ex.indexOf(self._normalizeFilterValue(i.value)) === -1;
                });
                self._updateSelectAll(fm);
                applied = true;
            } else if (s.t === 'x' && fm.textFilter) {
                fm.textFilter.value = s.v || '';
                applied = true;
            } else if (s.t === 'd') {
                if (fm.dateFromInput) fm.dateFromInput.value = s.f || '';
                if (fm.dateToInput) fm.dateToInput.value = s.to || '';
                applied = true;
            } else if (s.t === 'ti') {
                if (fm.timeFromInput) fm.timeFromInput.value = s.f || '';
                if (fm.timeToInput) fm.timeToInput.value = s.to || '';
                applied = true;
            } else if (s.t === 'n') {
                if (fm.numberFromInput) fm.numberFromInput.value = s.f || '';
                if (fm.numberToInput) fm.numberToInput.value = s.to || '';
                applied = true;
            }
        });
        var sortMenu = state.__sort && state.__sort.c
            ? this._filterMenus.find(function(fm) { return self._filterColumnId(fm) === state.__sort.c; })
            : null;
        if (sortMenu && (state.__sort.o === 'a---z' || state.__sort.o === 'z---a')) {
            this._sort(sortMenu.column, state.__sort.o);
        }
        this._restoringFilters = false;
        if (applied) this._updateRowVisibility();
    }
}

// Register the HTML table wrapper component
// Month names for _dateSortKey (Dutch, with the usual abbreviations, and the English ones that differ).
// Eén vergelijker voor tekst: hetzelfde als String.prototype.localeCompare() zonder argumenten, maar zonder per aanroep
// de taalregels opnieuw op te zoeken (sorteren vergelijkt n log n keer).
LibTable._collator = new Intl.Collator();

/**
 * Het kolommenu: sorteren en het filter van één kolom, met dezelfde opbouw, klassen en bediening overal. lib-table gebruikt het
 * voor elke kolomkop; een site met een eigen blad gebruikt het ook (het rooster van mijnRINO, assets/js/rooster.js), zodat er
 * één menu is in plaats van een nabouwsel. Alleen het filteren zelf verschilt: lib-table leest de cellen in de DOM, het
 * rooster zijn eigen document. Daarom maakt deze functie het menu en meldt hij een filterstand; wat die stand met de rijen doet,
 * beslist de aanroeper.
 *
 *   const { content, velden, stand } = LibTable.kolomMenu({
 *       sorteren: 'tekst' | 'datum' | 'getal' | null,   // de labels: A - Z, Oud - Nieuw, Laag - Hoog; null: geen sorteren
 *       soort: 'lijst' | 'datum' | 'tijd' | 'getal' | 'janee' | null,   // het filter; null: geen filter
 *       waarden: [...],        // bij 'lijst': de verschillende waarden ('' = leeg); meer dan max: een tekstfilter
 *       zoeken: true,          // bij 'lijst': een zoekveld boven de vinkjes (of het tekstfilter)
 *       max: 30,               // standaard CMA.settings.tableFilterMaxCheckboxes, anders 30
 *       naam: 'Kolomnaam',     // voor de schermlezer (Ja/Nee)
 *       stand: { weg } | { tekst } | { janee } | { van, tot },   // het filter waarmee het menu opent
 *       extra: [element],      // na de sorteerknoppen (lib-table: het oog)
 *       klasse: 'eigen-klasse',   // om het menu terug te vinden; de opmaak staat al in lib-table.css (.lib-kolommenu)
 *       opSorteer(richting),   // 'a---z' of 'z---a'
 *       opFilter(stand, { zoeken }),   // stand: zie hierboven, of null; zoeken: tijdelijk (zoeken in de lijst)
 *       opSluit()              // het kruisje, Esc, of Enter in een veld
 *   });
 *
 * De stand: { weg: { waarde: true } } (de uitgevinkte waarden van de lijst), { tekst } (het tekstfilter, zoals getypt),
 * { janee: 'Ja' | 'Nee' }, of { van, tot } (de tekst van de velden, zoals getypt). velden geeft de invoervelden (lib-table
 * leest en zet ze zelf: filteren, bewaarde filters). LibTable.plaatsKolomMenu(content, kop) zet het menu onder de kop.
 */
LibTable._kolomMenuTeller = 0;
// Volgorde van de waarden in de lijst: getallen als getal, anders tekst (Nederlands), leeg onderaan.
LibTable._waardeVolgorde = new Intl.Collator('nl');
LibTable.waardeVolgorde = function (a, b) {
    const A = String(a).toLowerCase(), B = String(b).toLowerCase();
    if (A === '' || B === '') { return A === B ? 0 : A === '' ? 1 : -1; }
    if (!isNaN(Number(A)) && !isNaN(Number(B))) { return Number(A) - Number(B); }
    return LibTable._waardeVolgorde.compare(A, B);
};
LibTable.kolomMenu = function (o) {
    const stand = o.stand || {};
    const content = document.createElement('div');
    content.className = 'dropdown-filter-content lib-kolommenu' + (o.klasse ? ' ' + o.klasse : '');   // lib-kolommenu: de opmaak in lib-table.css, ook buiten een lib-table
    const velden = { inputs: [], selectAllCheckbox: null, searchFilter: null, textFilter: null, isTextFilterMode: false, booleanRadio: null, van: null, tot: null };
    const metKolom = (el) => {
        if (o.kolom !== undefined) { el.dataset.column = o.kolom; el.dataset.index = o.index; }
        return el;
    };
    const tekstVeld = (placeholder, waarde) => {
        const div = document.createElement('div');
        div.className = 'dropdown-filter-search';
        const input = metKolom(document.createElement('input'));
        input.type = 'text';
        input.className = 'dropdown-filter-menu-search form-control';
        input.placeholder = placeholder;
        if (waarde) { input.value = waarde; }
        div.appendChild(input);
        content.appendChild(div);
        return input;
    };

    // Een getypte datum of tijd telt pas als het veld wordt losgelaten (change van lib-datepicker/lib-timepicker): eerst loslaten.
    const sluit = () => {
        const a = document.activeElement;
        if (a && content.contains(a)) { const binnen = a.shadowRoot && a.shadowRoot.activeElement; (binnen || a).blur(); }
        if (o.opSluit) { o.opSluit(); }
    };
    const meld = (zoeken) => { if (o.opFilter) { o.opFilter(huidigeStand(), { zoeken: !!zoeken }); } };

    // Sorteren: de knoppen zeggen wat er gebeurt (oud-nieuw, laag-hoog, A-Z); de sleutels a---z (oplopend) en z---a (aflopend).
    if (o.sorteren) {
        const labels = o.sorteren === 'datum' ? ['Oud - Nieuw', 'Nieuw - Oud'] : o.sorteren === 'getal' ? ['Laag - Hoog', 'Hoog - Laag'] : ['A - Z', 'Z - A'];
        [['a---z', labels[0]], ['z---a', labels[1]]].forEach(([richting, label]) => {
            const div = document.createElement('div');
            div.className = 'dropdown-filter-sort';
            const span = metKolom(document.createElement('span'));
            span.className = richting;
            span.textContent = label;
            span.addEventListener('click', () => { if (o.opSorteer) { o.opSorteer(richting); } });
            div.appendChild(span);
            content.appendChild(div);
        });
    }
    (o.extra || []).forEach((el) => content.appendChild(el));

    if (o.soort === 'datum' || o.soort === 'tijd' || o.soort === 'getal') {
        // Van/tot: lib-datepicker, lib-timepicker of een getalveld.
        const div = document.createElement('div');
        div.className = o.soort === 'datum' ? 'date-range-filter' : o.soort === 'tijd' ? 'time-range-filter' : 'number-range-filter';
        ['van', 'tot'].forEach((rand) => {
            const label = document.createElement('label');
            label.textContent = rand === 'van' ? 'Van:' : 'Tot:';
            let veld;
            if (o.soort === 'datum') {
                veld = document.createElement('lib-datepicker');
                veld.setAttribute('placeholder', 'dd-mm-jjjj');
                veld.setAttribute('format', 'dd-mm-yyyy');
                veld.setAttribute('locale', 'nl');
            } else if (o.soort === 'tijd') {
                veld = document.createElement('lib-timepicker');
                veld.setAttribute('placeholder', 'uu:mm');
            } else {
                veld = document.createElement('input');
                veld.type = 'number';
                veld.className = 'number-range-input';
                veld.placeholder = rand === 'van' ? 'min' : 'max';
                veld.step = 'any';
            }
            veld.setAttribute('data-rand', rand);
            if (stand[rand]) {
                if (veld.tagName === 'INPUT') { veld.value = stand[rand]; } else { veld.setAttribute('value', stand[rand]); }
            }
            veld.addEventListener(veld.tagName === 'INPUT' ? 'input' : 'change', () => meld(false));
            velden[rand] = veld;
            div.appendChild(label);
            div.appendChild(veld);
        });
        content.appendChild(div);
    } else if (o.soort === 'janee') {
        // Alles / Ja / Nee als radiogroep. De waarden blijven Ja/Nee; de knoppen tonen een vinkje en een kruisje, net als de
        // cellen. De waarde gaat via het attribuut, zodat hij ook geldt terwijl lib-radio-group nog laadt.
        const div = document.createElement('div');
        div.className = 'lib-table-boolean-filter';
        const radio = document.createElement('lib-radio-group');
        radio.setAttribute('options', ':Alles|Ja:✓|Nee:✗');
        radio.setAttribute('aria-label', o.naam || '');
        if (stand.janee) { radio.setAttribute('value', stand.janee); }
        radio.addEventListener('change', (e) => { e.stopPropagation(); meld(false); });
        velden.booleanRadio = radio;
        div.appendChild(radio);
        content.appendChild(div);
    } else if (o.soort === 'lijst') {
        const waarden = (o.waarden || []).slice().sort(LibTable.waardeVolgorde);
        const max = o.max || (window.CMA && window.CMA.settings && parseInt(window.CMA.settings.tableFilterMaxCheckboxes, 10)) || 30;
        if (waarden.length > max) {
            // Te veel verschillende waarden voor vinkjes: een tekstfilter op de inhoud.
            velden.isTextFilterMode = true;
            if (o.zoeken !== false) {
                velden.textFilter = metKolom(tekstVeld('Filter tekst...', stand.tekst));
                velden.textFilter.addEventListener('input', () => meld(false));
            }
        } else {
            if (o.zoeken !== false) { velden.searchFilter = metKolom(tekstVeld('Zoek', '')); }
            const weg = stand.weg || {};
            const container = document.createElement('div');
            container.className = 'checkbox-container';
            const vinkje = (waarde, soortVink, aan) => {
                const div = document.createElement('div');
                div.className = 'dropdown-filter-item';
                const id = 'lib_kolommenu_' + (++LibTable._kolomMenuTeller);
                const input = metKolom(document.createElement('input'));
                input.type = 'checkbox';
                input.id = id;
                // De waarde met enkele spaties (zoals lib-table de cellen vergelijkt); de stand houdt de waarde zoals hij is.
                input.value = waarde.trim().replace(/ +(?= )/g, '');
                input._kolomWaarde = waarde;
                input.checked = aan;
                input.className = 'dropdown-filter-menu-item ' + soortVink;
                const label = document.createElement('label');
                label.htmlFor = id;
                label.textContent = soortVink === 'select-all' ? 'Alles' : waarde === '' ? '(Leeg)' : waarde;
                div.appendChild(input);
                div.appendChild(label);
                container.appendChild(div);
                return input;
            };
            velden.selectAllCheckbox = vinkje('', 'select-all', !waarden.some((w) => weg[w]));
            waarden.forEach((w) => velden.inputs.push(vinkje(w, 'item', !weg[w])));
            content.appendChild(container);
            const items = velden.inputs, alles = velden.selectAllCheckbox, zoek = velden.searchFilter;
            items.forEach((i) => i.addEventListener('change', () => {
                if (zoek) { zoek.value = ''; }
                alles.checked = items.every((x) => x.checked);
                meld(false);
            }));
            alles.addEventListener('change', () => {
                items.forEach((i) => { i.checked = alles.checked; });
                meld(false);
            });
            // Zoeken: alleen de waarden waar de zoektekst in staat, aangevinkt; leeg = weer alles. Tijdelijk (zoeken: true).
            if (zoek) {
                zoek.addEventListener('input', () => {
                    const z = zoek.value.trim().toLowerCase();
                    items.forEach((i) => { i.checked = !z || i.value.toLowerCase().includes(z); });
                    alles.checked = items.every((x) => x.checked);
                    meld(z !== '');
                });
            }
        }
    }

    const sluitKnop = document.createElement('div');
    sluitKnop.className = 'close';
    sluitKnop.title = 'Sluiten';
    sluitKnop.addEventListener('click', (e) => { e.stopPropagation(); sluit(); });
    content.appendChild(sluitKnop);

    // Wat in het menu getypt wordt, is niet voor de pagina eromheen (een blad of sneltoetsen luisteren op het document).
    content.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' || (e.key === 'Enter' && e.target.matches('input, lib-datepicker, lib-timepicker'))) {
            e.preventDefault();
            sluit();
        }
        e.stopPropagation();
    });

    function huidigeStand() {
        if (o.soort === 'lijst') {
            if (velden.isTextFilterMode) {
                const t = velden.textFilter ? velden.textFilter.value.trim() : '';
                return t ? { tekst: t } : null;
            }
            const weg = {};
            let iets = false;
            velden.inputs.forEach((i) => { if (!i.checked) { weg[i._kolomWaarde] = true; iets = true; } });
            return iets ? { weg: weg } : null;
        }
        if (o.soort === 'janee') {
            const w = velden.booleanRadio.getAttribute('value') || '';
            return w ? { janee: w } : null;
        }
        if (velden.van) {
            const van = String(velden.van.value || '').trim(), tot = String(velden.tot.value || '').trim();
            return van || tot ? { van: van, tot: tot } : null;
        }
        return null;
    }
    return { content: content, velden: velden, stand: huidigeStand };
};
/** Het kolommenu onder zijn kop, links gelijk met de kop; past het er niet onder, dan erboven. Vaste positie (een zwevend menu). */
LibTable.plaatsKolomMenu = function (content, kop) {
    const r = kop.getBoundingClientRect(), breed = 220, onder = window.innerHeight - r.bottom, boven = r.top;
    content.style.left = Math.max(10, Math.min(r.left, window.innerWidth - breed - 10)) + 'px';
    if (onder < 200 && boven > onder) {
        content.classList.add('flip-up');
        content.style.top = 'auto';
        content.style.bottom = (window.innerHeight - r.top + 4) + 'px';
        content.style.maxHeight = Math.max(150, boven - 20) + 'px';
    } else {
        content.classList.remove('flip-up');
        content.style.top = (r.bottom + 2) + 'px';
        content.style.bottom = 'auto';
        content.style.maxHeight = Math.max(150, onder - 20) + 'px';
    }
};
// Datumpatronen voor _dateSortKey(): 24-11-2026 (ook / of .), 2026-11-24 en 24 november 2026, elk met een eventuele tijd erachter.
(() => {
    const tijd = '(?:[ t,]+(?:om\\s+)?(\\d{1,2})[:.](\\d{2})(?::(\\d{2}))?(?:\\s*u(?:ur)?)?)?';
    LibTable._datumPatronen = [
        new RegExp('^(?:[a-z]+\\.?\\s+)?(\\d{1,2})[-/.](\\d{1,2})[-/.](\\d{4}|\\d{2})' + tijd + '$'),
        new RegExp('^(\\d{4})-(\\d{2})-(\\d{2})' + tijd + '$'),
        new RegExp('^(?:[a-z]+\\.?\\s+)?(\\d{1,2})\\s+([a-z]+)\\.?\\s+(\\d{4})' + tijd + '$'),
    ];
})();
LibTable._maanden = {
    januari: 1, jan: 1, februari: 2, feb: 2, maart: 3, mrt: 3, mar: 3, maa: 3, march: 3, april: 4, apr: 4, mei: 5, may: 5,
    juni: 6, jun: 6, juli: 7, jul: 7, augustus: 8, aug: 8, september: 9, sep: 9, sept: 9, oktober: 10, okt: 10, oct: 10,
    november: 11, nov: 11, december: 12, dec: 12
};

window.LibTable = LibTable;   // LibTable.kolomMenu() voor andere scripts (een eigen blad)
customElements.define('lib-table', LibTable);

} // end guard

// Export for module systems
if (typeof module !== 'undefined' && module.exports) {
    module.exports = { LibDataTable, LibTable };
}
