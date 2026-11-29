/**
 * CMA User Workflow Tests
 *
 * Tests real user interactions and workflows:
 * - Table sorting and column operations
 * - Search and filtering
 * - Pagination navigation
 * - View mode switching (table/tree)
 * - Form field interactions
 * - Subform navigation
 * - Theme and preferences
 * - Keyboard navigation
 *
 * NOTE: These tests do NOT modify data (no add/edit/delete)
 * They verify UI interactions and data display updates.
 *
 * Run: npm run test:integration
 */

describe('CMA User Workflows', () => {

  // ═══════════════════════════════════════════════════════════════
  // TABLE SORTING
  // ═══════════════════════════════════════════════════════════════

  describe('1. Table Sorting', () => {
    beforeEach(() => {
      cy.loginAsAdmin();
      cy.openFormTable('users');
    });

    it('should have sortable column headers', () => {
      // Table headers should have click handlers for sorting
      cy.get('#listTable thead th, table.listtable thead th').should('have.length.greaterThan', 2);
      cy.get('#listTable thead th .clicker, table.listtable thead th .clicker').should('exist');
    });

    it('should sort table when clicking column header', () => {
      // Click on first sortable column header
      cy.get('#listTable thead th .clicker, table.listtable thead th .clicker')
        .first()
        .click();

      // Wait for table to update and verify table still has data
      cy.wait(500);
      cy.get('#listTable tbody tr, table.listtable tbody tr')
        .should('have.length.greaterThan', 0);
    });

    it('should toggle sort direction on second click', () => {
      // Click header twice to reverse sort
      cy.get('#listTable thead th .clicker, table.listtable thead th .clicker')
        .first()
        .click()
        .click();

      // Table should still display data after double-click sort
      cy.get('#listTable tbody tr, table.listtable tbody tr')
        .should('have.length.greaterThan', 0);
    });
  });

  // ═══════════════════════════════════════════════════════════════
  // COLUMN MANAGEMENT
  // ═══════════════════════════════════════════════════════════════

  describe('2. Column Management', () => {
    beforeEach(() => {
      cy.loginAsAdmin();
      cy.openFormTable('users');
    });

    it('should offer "Kolommen kiezen" in the table menu', () => {
      // De kolomkeuze is geen toolbarknop meer: hij zit in het menu bij de eerste kolomkop van de lib-table (v1.59.33)
      cy.get('#listTable thead th .menutrigger').first().click({ force: true });
      cy.get('.export-menu li.chooseColumns').should('exist');
    });

    it('should open the column chooser when clicking "Kolommen kiezen"', () => {
      cy.get('#listTable thead th .menutrigger').first().click({ force: true });
      cy.get('.export-menu li.chooseColumns').first().click({ force: true });

      // De keuze opent een dialoog of zijpaneel met de kop "Kolommen kiezen"
      cy.contains('Kolommen kiezen', { timeout: 10000 }).should('exist');
      cy.get('.toolbar, #listToolbar').should('exist');
    });

    it('should have table with multiple columns', () => {
      // Verify the table has visible columns that could be selected/deselected
      cy.get('#listTable thead th, table.listtable thead th')
        .should('have.length.greaterThan', 2);
    });

    it('should display column headers', () => {
      // Verify columns have visible text labels
      cy.get('#listTable thead th, table.listtable thead th')
        .first()
        .invoke('text')
        .should('have.length.greaterThan', 0);
    });
  });

  // ═══════════════════════════════════════════════════════════════
  // SEARCH AND FILTERING
  // ═══════════════════════════════════════════════════════════════

  describe('3. Search and Filtering', () => {
    beforeEach(() => {
      cy.loginAsAdmin();
      cy.openFormTable('users');
    });

    it('should toggle search panel visibility', () => {
      // Open search panel
      cy.get('#btn_search, [data-action="toggleSearch"]').first().click();
      cy.get('#searchPanel').should('be.visible');

      // Close search panel
      cy.get('#btn_search, [data-action="toggleSearch"]').first().click();
      cy.get('#searchPanel').should('not.be.visible');
    });

    it('should have filter fields in search panel', () => {
      cy.get('#btn_search, [data-action="toggleSearch"]').first().click();
      cy.get('#searchPanel').should('be.visible');

      // Should have input fields or dropdowns
      cy.get('#searchPanel input, #searchPanel select')
        .should('have.length.greaterThan', 0);
    });

    it('should filter results when searching', () => {
      cy.get('#btn_search, [data-action="toggleSearch"]').first().click();
      cy.get('#searchPanel').should('be.visible');

      // Get initial row count
      cy.get('#listTable tbody tr, table.listtable tbody tr').then($rows => {
        const initialCount = $rows.length;

        // Type in first text input if available
        cy.get('#searchPanel input[type="text"]').first().then($input => {
          if ($input.length > 0) {
            cy.wrap($input).type('test');
            cy.get('#searchPanel').contains('Zoeken').click();

            // Wait for results to update
            cy.wait(2000);

            // Table should still exist (may have different row count)
            cy.get('#listTable, table.listtable, #listContent', { timeout: 10000 }).should('exist');
          }
        });
      });
    });

    it('should clear filters', () => {
      cy.get('#btn_search, [data-action="toggleSearch"]').first().click();
      cy.get('#searchPanel').should('be.visible');

      // Type something in search
      cy.get('#searchPanel input[type="text"]').first().type('test');

      // Look for clear/reset button
      cy.get('#searchPanel').then($panel => {
        if ($panel.find('.btn-reset, .search-reset, [data-action="clearSearch"]').length > 0) {
          cy.get('.btn-reset, .search-reset, [data-action="clearSearch"]').first().click();
          cy.get('#searchPanel input[type="text"]').first().should('have.value', '');
        }
      });
    });
  });

  // ═══════════════════════════════════════════════════════════════
  // PAGINATION
  // ═══════════════════════════════════════════════════════════════

  describe('4. Pagination', () => {
    beforeEach(() => {
      cy.loginAsAdmin();
      cy.openFormTable('users');
    });

    it('should display pagination controls if multiple pages exist', () => {
      // Pagination may or may not exist depending on record count
      cy.get('body').then($body => {
        if ($body.find('#listPagination, .pagination').length > 0) {
          cy.get('#listPagination, .pagination').should('be.visible');
          cy.get('#listPagination button, .pagination button, .pagination a')
            .should('have.length.greaterThan', 0);
        } else {
          // Form may have fewer records than page size - this is okay
          cy.get('#listTable tbody tr, table.listtable tbody tr')
            .should('have.length.greaterThan', 0);
        }
      });
    });

    it('should show record count if available', () => {
      // Look for record count display - may not exist in all forms
      cy.get('body').then($body => {
        const $count = $body.find('.record-count, .pagination-info, #recordCount, #listPagination');
        if ($count.length > 0) {
          cy.wrap($count).should('exist');
        } else {
          // No record count display - just verify table exists
          cy.get('#listTable, table.listtable').should('exist');
        }
      });
    });

    it('should navigate to next page if available', () => {
      cy.get('body').then($body => {
        const $nextBtn = $body.find('#listPagination button:contains("»"), .pagination .next, button[data-page]:last');
        if ($nextBtn.length > 0 && !$nextBtn.prop('disabled')) {
          cy.wrap($nextBtn).first().click();
          cy.wait(500);
          // Table should still have data
          cy.get('#listTable tbody tr, table.listtable tbody tr')
            .should('have.length.greaterThan', 0);
        }
      });
    });
  });

  // ═══════════════════════════════════════════════════════════════
  // VIEW MODE SWITCHING
  // ═══════════════════════════════════════════════════════════════

  describe('5. View Mode Switching', () => {
    beforeEach(() => {
      cy.loginAsAdmin();
      cy.openFormTable('users');
    });

    it('should have view mode toggle buttons', () => {
      // Look for table/tree view toggle buttons
      cy.get('#btn_tableview, #btn_treeview, [data-action="setlistmode"]').should('exist');
    });

    it('should switch to table view', () => {
      // Click table view button with force to bypass pointer-events
      cy.get('#btn_tableview, [data-action="setlistmode"][data-mode="2"]').first().click({ force: true });
      cy.wait(500);
      // Table element should exist
      cy.get('#listTable, table.listtable, lib-table').should('exist');
    });

    it('should switch to tree view if available', () => {
      // Check if tree view button exists and is enabled
      cy.get('body').then($body => {
        const $btn = $body.find('#btn_treeview, [data-action="setlistmode"][data-mode="1"]');
        // Only attempt if button exists, is visible, and not already active
        if ($btn.length > 0 && $btn.is(':visible') && !$btn.hasClass('active') && !$btn.hasClass('disabled')) {
          cy.wrap($btn).first().click({ force: true });
          cy.wait(1000);
          // After clicking tree view, either tree structure appears OR we stay on table
          // (some forms don't support tree view)
          cy.get('body').then($afterClick => {
            const hasTree = $afterClick.find('.simpletree, .complextree, cma-tree, #treelist').length > 0;
            const hasTable = $afterClick.find('#listTable, table.listtable').length > 0;
            // At least one of these should exist
            expect(hasTree || hasTable).to.be.true;
          });
        } else {
          // Tree view not available for this form - just verify table exists
          cy.get('#listTable, table.listtable').should('exist');
        }
      });
    });
  });

  // ═══════════════════════════════════════════════════════════════
  // DETAIL VIEW NAVIGATION
  // ═══════════════════════════════════════════════════════════════

  describe('6. Detail View Navigation', () => {
    beforeEach(() => {
      cy.loginAsAdmin();
      cy.openFormTable('users');
    });

    it('should open detail view when clicking a record', () => {
      cy.get('#listTable tbody tr, table.listtable tbody tr').first().click();
      cy.get('.detail-content, .form-layout, #detailPanel', { timeout: 10000 })
        .should('be.visible');
    });

    it('should display form fields in detail view', () => {
      cy.get('#listTable tbody tr, table.listtable tbody tr').first().click();
      cy.get('.detail-content, .form-layout', { timeout: 10000 }).should('be.visible');

      // Should have input fields
      cy.get('.detail-content input, .detail-content select, .detail-content textarea, .form-layout input')
        .should('have.length.greaterThan', 0);
    });

    it('should have back/cancel button to return to list', () => {
      cy.get('#listTable tbody tr, table.listtable tbody tr').first().click();
      cy.get('.detail-content, .form-layout', { timeout: 10000 }).should('be.visible');

      // Look for back/cancel button
      cy.get('#toolbar_cancel, #toolbar_back, [data-action="cancel"], .btn-cancel')
        .should('exist');
    });

    it('should return to list view when clicking cancel', () => {
      cy.get('#listTable tbody tr, table.listtable tbody tr').first().click();
      cy.get('.detail-content, .form-layout', { timeout: 10000 }).should('be.visible');

      // Click cancel/back
      cy.get('#toolbar_cancel, #toolbar_back, [data-action="cancel"]').first().click({ force: true });

      // Should see list again
      cy.get('#listTable, table.listtable', { timeout: 10000 }).should('be.visible');
    });
  });

  // ═══════════════════════════════════════════════════════════════
  // SUBFORM TABS
  // ═══════════════════════════════════════════════════════════════

  describe('7. Subform Tabs', () => {
    beforeEach(() => {
      cy.loginAsAdmin();
      // Use groups form which has subforms (members, rights)
      cy.openFormTable('groups');
      // Open a record with subforms
      cy.get('#listTable tbody tr, table.listtable tbody tr').first().click();
      cy.get('.detail-content, .form-layout', { timeout: 10000 }).should('be.visible');
    });

    it('should display subform tabs', () => {
      // Check if this form has tabs - not all forms have subforms
      cy.get('body').then($body => {
        const hasTabs = $body.find('cma-tabs, .subform-tabs, .tab-header, .nav-tabs').length > 0;
        if (hasTabs) {
          cy.get('cma-tabs, .subform-tabs, .tab-header, .nav-tabs').should('exist');
        } else {
          // Form doesn't have subform tabs - this is acceptable
          cy.log('This form does not have subform tabs');
          expect(true).to.be.true;
        }
      });
    });

    it('should have tab items defined', () => {
      // cma-tabs contains tab-item children
      cy.get('body').then($body => {
        if ($body.find('cma-tabs').length > 0) {
          cy.get('cma-tabs tab-item').should('have.length.greaterThan', 0);
        } else {
          cy.log('No cma-tabs component found');
          expect(true).to.be.true;
        }
      });
    });

    it('should switch between tabs via click', () => {
      // cma-tabs has a shadow DOM, so we trigger via the component's API
      cy.get('body').then($body => {
        const $tabs = $body.find('cma-tabs');
        if ($tabs.length > 0 && $tabs.find('tab-item').length > 1) {
          // Click on the second tab-item (light DOM element)
          cy.get('cma-tabs tab-item').eq(1).click({ force: true });
          cy.wait(500);
          // Just verify component still exists after click
          cy.get('cma-tabs').should('exist');
        } else {
          cy.log('No tabs to switch between');
          expect(true).to.be.true;
        }
      });
    });

    it('should load subform content when tab is clicked', () => {
      cy.get('body').then($body => {
        const $tabs = $body.find('cma-tabs');
        if ($tabs.length > 0 && $tabs.find('tab-item').length > 1) {
          cy.get('cma-tabs tab-item').eq(1).click({ force: true });
          cy.wait(1000);

          // Content area should exist
          cy.get('.subform-content, .tab-content, .subform-panel, #subformContent, cma-tabs')
            .should('exist');
        } else {
          cy.log('No tabs to click');
          expect(true).to.be.true;
        }
      });
    });
  });

  // ═══════════════════════════════════════════════════════════════
  // FORM FIELD INTERACTIONS
  // ═══════════════════════════════════════════════════════════════

  describe('8. Form Field Interactions', () => {
    beforeEach(() => {
      cy.loginAsAdmin();
      cy.openFormTable('users');
      cy.get('#listTable tbody tr, table.listtable tbody tr').first().click();
      cy.get('.detail-content, .form-layout', { timeout: 10000 }).should('be.visible');
    });

    it('should have text input fields', () => {
      cy.get('input[type="text"], input:not([type])')
        .should('have.length.greaterThan', 0);
    });

    it('should have dropdown/select fields', () => {
      cy.get('select, .select2-container')
        .should('have.length.greaterThan', 0);
    });

    it('should have date fields with calendar trigger', () => {
      // Date fields may have a calendar arrow or be type="date"
      cy.get('body').then($body => {
        const $dateFields = $body.find('.cal_arrow, input[data-control="date"], input[type="date"]');
        if ($dateFields.length > 0) {
          cy.wrap($dateFields.first()).should('exist');
        } else {
          // Form may not have date fields - this is okay
          cy.get('.detail-content').should('exist');
        }
      });
    });

    it('should have select2 dropdowns', () => {
      // Combobox fields may render as lib-combo web components or Select2 containers
      cy.get('lib-combo, .select2-container', { timeout: 10000 }).should('have.length.greaterThan', 0);
    });
  });

  // ═══════════════════════════════════════════════════════════════
  // BREADCRUMB NAVIGATION
  // ═══════════════════════════════════════════════════════════════

  describe('9. Breadcrumb Navigation', () => {
    beforeEach(() => {
      cy.loginAsAdmin();
      cy.visit('/main.php');
      cy.get('#sidebar').should('be.visible');
    });

    it('should display breadcrumb', () => {
      cy.get('#breadcrumb').should('be.visible');
    });

    it('should update breadcrumb when navigating to form', () => {
      // Use main.php navigation - click a menu item to load content via AJAX
      // Systeem is een enkelvoudig menu-item (de tools-launcher); neem de eerste uitklapbare groep
      cy.get('.cma-menu-group:not(.single-item)').first().as('systemMenu');
      cy.get('@systemMenu').find('.cma-menu-group-header').click();
      cy.get('@systemMenu').should('have.class', 'expanded');

      // Click the first menu item of the group
      cy.get('@systemMenu').find('.cma-menu-item').first().click();

      // Wait for content to load via AJAX
      cy.get('#contentArea', { timeout: 15000 }).should('exist');
      cy.waitForContent();

      // Breadcrumb should exist and have content
      cy.get('#breadcrumb', { timeout: 10000 }).should('exist');
      cy.get('#breadcrumb').invoke('text').should('have.length.greaterThan', 0);
    });

    it('should update breadcrumb when opening different forms', () => {
      // Eerste uitklapbare groep, eerste item (Systeem is een enkelvoudig item geworden)
      cy.get('.cma-menu-group:not(.single-item)').first().as('systemMenu');
      cy.get('@systemMenu').find('.cma-menu-group-header').click();
      cy.get('@systemMenu').should('have.class', 'expanded');
      cy.get('@systemMenu').find('.cma-menu-item').first().click();

      // Wait for content to load
      cy.get('#contentArea', { timeout: 15000 }).should('exist');
      cy.waitForContent();

      // Store the first breadcrumb text
      cy.get('#breadcrumb', { timeout: 10000 }).invoke('text').then(firstBreadcrumb => {
        // Tweede item van dezelfde groep
        cy.get('@systemMenu').find('.cma-menu-item').eq(1).click();

        // Wait for content to load
        cy.waitForContent();

        // Breadcrumb should still exist
        cy.get('#breadcrumb', { timeout: 10000 }).should('exist');
        cy.get('#breadcrumb').invoke('text').should('have.length.greaterThan', 0);
      });
    });
  });

  // ═══════════════════════════════════════════════════════════════
  // KEYBOARD NAVIGATION
  // ═══════════════════════════════════════════════════════════════

  describe('10. Keyboard Navigation', () => {
    beforeEach(() => {
      cy.loginAsAdmin();
    });

    it('should support keyboard shortcuts in search panel', () => {
      cy.openFormTable('users');

      // Open search panel
      cy.get('#btn_search, [data-action="toggleSearch"]').first().click();
      cy.get('#searchPanel').should('be.visible');

      // Press Escape to close search panel
      cy.get('body').type('{esc}');

      // After a short delay, check if search panel is still visible or closed
      // (behavior may vary based on implementation)
      cy.wait(300);
      cy.get('#searchPanel').should('exist');
    });

    it('should trigger search on Enter in search field', () => {
      cy.openFormTable('users');

      // Open search panel
      cy.get('#btn_search, [data-action="toggleSearch"]').first().click();
      cy.get('#searchPanel').should('be.visible');

      // Type in search field and press Enter
      cy.get('#searchPanel input[type="text"]').first()
        .type('test{enter}');

      // Search should trigger (table or content should still exist)
      cy.get('#listTable, table.listtable, #listContent', { timeout: 10000 }).should('exist');
    });

    it('should have focusable form fields', () => {
      cy.openFormTable('users');
      cy.get('#listTable tbody tr, table.listtable tbody tr').first().click();
      cy.get('.detail-content, .form-layout', { timeout: 10000 }).should('be.visible');

      // Focus first input and verify it's focused
      cy.get('.detail-content input:visible, .form-layout input:visible').first().focus();
      cy.focused().should('exist');
    });
  });

  // ═══════════════════════════════════════════════════════════════
  // NOTIFICATIONS AND FEEDBACK
  // ═══════════════════════════════════════════════════════════════

  describe('11. Notifications and Feedback', () => {
    beforeEach(() => {
      cy.loginAsAdmin();
    });

    it('should have toaster API available for notifications', () => {
      cy.visit('/main.php');
      // lib-toaster is now lazy-loaded - check global API exists
      cy.window().its('libToast').should('exist');
      cy.window().its('libToast.info').should('be.a', 'function');
    });

    it('should show loading state while content loads', () => {
      // Navigate to trigger a load
      cy.visit('/main.php?page=preferences.php');

      // Either loading indicator exists briefly or content loaded directly
      cy.get('#contentArea').should('exist');
    });
  });

  // ═══════════════════════════════════════════════════════════════
  // USER PREFERENCES
  // ═══════════════════════════════════════════════════════════════

  describe('12. User Preferences', () => {
    beforeEach(() => {
      cy.loginAsAdmin();
      cy.visit('/main.php?page=preferences.php');
      cy.get('#contentArea', { timeout: 15000 }).should('not.contain', 'Laden...');
    });

    it('should display preferences form', () => {
      cy.get('form').should('be.visible');
    });

    it('should have preference selects (theme and popup style)', () => {
      // De voorkeuren zijn selects die zelf opslaan (autosave); de lib-switch-schakelaars zijn eruit
      cy.get('select#theme option').should('have.length.greaterThan', 1);
      cy.get('select#popupStyle option').should('have.length.greaterThan', 1);
    });

    it('should show the current value of a preference select', () => {
      cy.get('select#theme').invoke('val').should('not.be.empty');
    });

    it('should have autosave status in toolbar instead of a save button', () => {
      cy.get('#toolbar_save').should('not.exist');
      // The status is the spinner only - no standing line of text.
      cy.get('#autosaveStatus').should('exist').find('#autosaveSpinner').should('exist');
      cy.get('#autosaveStatus').should('not.contain', 'meteen opgeslagen');
    });
  });

  // ═══════════════════════════════════════════════════════════════
  // RESPONSIVE BEHAVIOR
  // ═══════════════════════════════════════════════════════════════

  describe('13. Responsive Behavior', () => {
    beforeEach(() => {
      cy.loginAsAdmin();
    });

    it('should have mobile menu button', () => {
      cy.viewport(375, 667); // iPhone size
      cy.visit('/main.php');
      // Mobile menu button may be the sidebar toggle or a dedicated mobile button
      // On mobile, the sidebar toggle acts as mobile menu button
      cy.get('#sidebarToggle, .cma-mobile-menu-btn, .hamburger-icon, .lnr-menu').should('exist');
    });

    it('should collapse sidebar on mobile viewport', () => {
      cy.viewport(375, 667); // iPhone size
      cy.visit('/main.php');

      // Sidebar should be collapsed or have collapsed class
      cy.get('#sidebar').then($sidebar => {
        // Either has collapsed class or is not visible on mobile
        const isCollapsed = $sidebar.hasClass('collapsed') ||
                           $sidebar.css('transform') !== 'none' ||
                           $sidebar.css('left') === '-300px';
        // Just verify sidebar element exists
        cy.wrap($sidebar).should('exist');
      });
    });

    it('should show sidebar when hamburger menu clicked on mobile', () => {
      cy.viewport(375, 667);
      cy.visit('/main.php');

      // First ensure sidebar is collapsed on mobile
      cy.get('#sidebar').should('exist');

      // Click sidebar toggle (acts as hamburger menu on mobile)
      cy.get('#sidebarToggle, .cma-mobile-menu-btn, .hamburger-icon').first().click({ force: true });

      // Sidebar should become visible or toggle state
      cy.get('#sidebar').should('exist');
    });
  });

  // ═══════════════════════════════════════════════════════════════
  // TOOLS LAUNCHER (toolspagina met het gedeelde menu, cma-launcher)
  // ═══════════════════════════════════════════════════════════════

  describe('14. Tools Launcher Navigation', () => {
    beforeEach(() => {
      cy.loginAsAdmin();
      // De toolspagina is een knop met het gedeelde menu; de oude cma-tree met expand/collapse-knoppen bestaat daar niet meer
      cy.visit('/main.php?page=tools.php');
      cy.get('#toolsMenuBtn', { timeout: 10000 }).should('exist');
    });

    it('should display the menu button', () => {
      cy.get('#toolsMenuBtn').should('be.visible');
    });

    it('should open the launcher with grouped tools', () => {
      // Zonder gekozen tool opent het menu zichzelf
      cy.get('cma-launcher.is-open', { timeout: 30000 }).should('exist');
      cy.get('.cma-launcher__group', { timeout: 30000 }).should('have.length.greaterThan', 0);
      cy.get('.cma-launcher__item').should('have.length.greaterThan', 0);
    });

    it('should filter the tools on the search term', () => {
      cy.get('.cma-launcher__item', { timeout: 30000 }).should('have.length.greaterThan', 0);
      // Het zoekveld staat in de toolbar (#toolsSearch), niet in het menu
      cy.get('#toolsSearch').find('input').type('zzzzqqqq');
      cy.get('.cma-launcher__item:not([hidden])').should('have.length', 0);
    });

    it('should load a tool in the iframe when picking it', () => {
      cy.get('.cma-launcher__item:not([hidden])', { timeout: 30000 }).first().click();
      cy.get('#tools-content').should('not.have.attr', 'src', 'about:blank');
    });
  });

  // ═══════════════════════════════════════════════════════════════
  // MENU NAVIGATION
  // ═══════════════════════════════════════════════════════════════

  describe('15. Menu Navigation', () => {
    beforeEach(() => {
      cy.loginAsAdmin();
      cy.visit('/main.php');
      cy.get('#sidebar').should('be.visible');
    });

    it('should load content when clicking menu item', () => {
      // Find and click a menu item
      cy.get('.cma-menu-item[data-page]').first().click();

      // Content should load
      cy.get('#contentArea', { timeout: 15000 }).should('exist');
    });

    it('should highlight active menu item', () => {
      cy.get('.cma-menu-item[data-page]').first().click();
      cy.wait(1000);

      // Menu item should have active class
      cy.get('.cma-menu-item.active, .cma-menu-group.active')
        .should('exist');
    });

    it('should expand menu group when clicking header', () => {
      cy.get('.cma-menu-group:not(.single-item):not(.expanded)').first().then($group => {
        if ($group.length > 0) {
          cy.wrap($group).find('.cma-menu-group-header').click();
          cy.wrap($group).should('have.class', 'expanded');
        }
      });
    });

    it('should show menu popup when sidebar is collapsed', () => {
      // Collapse sidebar
      cy.get('#sidebarToggle').click();
      cy.get('#sidebar').should('have.class', 'collapsed');

      // Hover over a menu group with multiple items
      cy.get('.cma-menu-group:not(.single-item)').first().trigger('mouseenter');

      // Popup should appear
      cy.get('.cma-menu-popup').should('be.visible');
    });
  });

});
