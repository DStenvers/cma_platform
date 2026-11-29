/**
 * Lichte JS-bundel voor tool-pagina's (cma_js_bundle_light): de pagina laadt zonder select2, blockedit, inline-edit en tours, geeft geen
 * JS-fout, en heeft het vangnet (CMA.loadExtras). Een gewone pagina houdt de volledige bundel.
 *
 * Let op: nog niet gedraaid tegen de dev-site toen dit werd geschreven (de dev-site was bezet met een andere meting).
 */
describe('Lichte JS-bundel', () => {
    beforeEach(() => {
        cy.loginAsAdmin();
    });

    it('een tool-pagina is licht, zonder select2 en zonder JS-fout', () => {
        cy.visit('/tools/tools_serverinfo.php', {
            onBeforeLoad(win) {
                cy.stub(win.console, 'error').as('consoleError');
            },
        });
        cy.window().then((win) => {
            expect(win.CMA.jsProfile).to.eq('light');
            expect(win.CMA.loadExtras).to.be.a('function');
            expect(win.jQuery.fn.select2, 'select2 is niet geladen').to.be.undefined;
            expect(win.cmaResetInlineEditState).to.be.a('function');
        });
        cy.get('@consoleError').should('not.have.been.called');
    });

    it('CMA.loadExtras() laadt de weggelaten onderdelen alsnog', () => {
        cy.visit('/tools/tools_serverinfo.php');
        cy.window().then((win) => win.CMA.loadExtras().then(() => {
            expect(win.jQuery.fn.select2, 'select2 na loadExtras').to.be.a('function');
        }));
    });

    it('een formulierpagina houdt de volledige bundel', () => {
        cy.visit('/main.php');
        cy.window().then((win) => {
            expect(win.CMA && win.CMA.jsProfile).to.not.eq('light');
            expect(win.jQuery.fn.select2).to.be.a('function');
        });
    });
});
