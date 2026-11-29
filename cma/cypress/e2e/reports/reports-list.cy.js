/**
 * Reports List Tests
 *
 * De rapportenpagina (reports.php) is een launcher: een smalle toolbar met de knop "Alle rapporten" (#reportsMenuBtn) en een zoekveld
 * (#reportsSearch), en het gedeelde menu (cma-launcher, gevoed door api/reports-catalog.php) met een groep per module. Een rapport kiezen
 * laadt reportdetails.php in iframe#reports-content en sluit het menu; de knop opent het menu weer. De oude tweedeling met cma-tree en
 * cma-fold bestaan er niet meer (het oude reports_DEPRECATED.php is verwijderd).
 *
 * Run: npx cypress run --spec "cypress/e2e/reports/reports-list.cy.js"
 */

describe('Reports List', () => {
  beforeEach(() => {
    cy.loginAsAdmin();
    cy.visit('/main.php?page=reports.php');
  });

  // ═════════════════════════════════════════
  // PAGE STRUCTURE
  // ═════════════════════════════════════════

  describe('Page Structure', () => {
    it('should display reports page', () => {
      cy.url().should('include', 'reports.php');
    });

    it('should display the toolbar with the menu button', () => {
      cy.get('.tools-toolbar').should('be.visible');
      cy.get('#reportsMenuBtn').should('be.visible').and('contain.text', 'Alle rapporten');
    });

    it('should have a search field in the toolbar', () => {
      cy.get('#reportsSearch').should('exist');
    });

    it('should NOT render the archived two-pane tree or fold', () => {
      cy.get('cma-tree#reports-tree').should('not.exist');
      cy.get('cma-fold').should('not.exist');
    });
  });

  // ═════════════════════════════════════════
  // LAUNCHER (the menu with all reports)
  // ═════════════════════════════════════════

  describe('Reports Launcher', () => {
    it('should open the menu by itself when no report is chosen', () => {
      cy.get('#reports cma-launcher.is-open', { timeout: 30000 }).should('exist');
      cy.get('.cma-launcher__panel').should('be.visible');
    });

    it('should group reports by module', () => {
      cy.get('.cma-launcher__group', { timeout: 30000 }).should('have.length.at.least', 1);
      cy.get('.cma-launcher__group-title').first().invoke('text').should('not.be.empty');
    });

    it('should list individual reports that open reportdetails.php', () => {
      cy.get('.cma-launcher__item', { timeout: 30000 }).should('have.length.at.least', 1);
      cy.get('.cma-launcher__item').first().should('have.attr', 'data-src').and('include', 'reportdetails.php');
    });

    it('should give every report a link with its RepID', () => {
      cy.get('.cma-launcher__item[data-src*="reportdetails"]', { timeout: 30000 }).each(($a) => {
        expect($a.attr('data-src')).to.match(/RepID=\d+/);
      });
    });

    it('should filter the reports on the search term', () => {
      cy.get('.cma-launcher__item', { timeout: 30000 }).should('have.length.at.least', 1);
      cy.get('.cma-launcher__item').first().invoke('attr', 'data-search').then((term) => {
        cy.get('#reportsSearch').find('input').type(String(term).slice(0, 4));
        cy.get('.cma-launcher__item:not([hidden])').should('have.length.at.least', 1);
      });
      cy.get('#reportsSearch').find('input').clear().type('zzzzqqqq');
      cy.get('.cma-launcher__item:not([hidden])').should('have.length', 0);
    });
  });

  // ═════════════════════════════════════════
  // REPORT NAVIGATION
  // ═════════════════════════════════════════

  describe('Report Navigation', () => {
    it('should load the report in the iframe and close the menu when clicking a report', () => {
      cy.get('.cma-launcher__item[data-src*="reportdetails"]', { timeout: 30000 }).first().click();
      cy.get('#reports-content').should('have.attr', 'src').and('include', 'reportdetails.php');
      cy.get('#reports cma-launcher.is-open').should('not.exist');
    });

    it('should reopen the menu with the toolbar button', () => {
      cy.get('.cma-launcher__item[data-src*="reportdetails"]', { timeout: 30000 }).first().click();
      cy.get('#reports cma-launcher.is-open').should('not.exist');
      cy.get('#reportsMenuBtn').click();
      cy.get('#reports cma-launcher.is-open').should('exist');
    });

    it('should open the report straight away on a RepID deep link', () => {
      cy.get('.cma-launcher__item[data-src*="reportdetails"]', { timeout: 30000 }).first().invoke('attr', 'data-src').then((src) => {
        const repId = (String(src).match(/RepID=(\d+)/) || [])[1];
        cy.visit('/main.php?page=reports.php&RepID=' + repId);
        cy.get('#reports-content').should('have.attr', 'src').and('include', 'RepID=' + repId);
        cy.get('#reports cma-launcher.is-open').should('not.exist');
      });
    });
  });
});

// ══════════════════════════════════════════
// REPORT DETAILS
// ══════════════════════════════════════════

describe('Report Details', () => {
  beforeEach(() => {
    cy.loginAsAdmin();
    cy.visit('/main.php?page=reports.php');
    cy.get('.cma-launcher__item[data-src*="reportdetails"]', { timeout: 30000 }).first().click();
  });

  it('should load report content in the iframe', () => {
    cy.get('#reports-content').its('0.contentDocument.body', { timeout: 30000 }).should('not.be.empty');
  });

  it('should show a toolbar or a results area in the report', () => {
    // Het iframe laadt opnieuw: haal het document steeds vers op (should-callback) in plaats van een element vast te houden
    cy.get('#reports-content').should(($f) => {
      const doc = $f[0].contentDocument;
      expect(doc && doc.querySelectorAll('.toolbar, cma-toolbar, #c, #resultaat, form, table').length, 'een toolbar of resultaat in het rapport').to.be.greaterThan(0);
    });
  });
});
