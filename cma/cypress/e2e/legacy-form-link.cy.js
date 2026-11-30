/**
 * Legacy formulierlink: default.php?formID=<id>
 *
 * Oude links (mails, bookmarks, de ASP-site) wijzen met een numeriek formulier-id naar de CMA. Cma\LegacyFormLink zet dat id om naar de
 * formuliernaam en stuurt door naar /cma/form/<naam>[/<recordId>]. Een onbekend id geeft een 404 met melding, nooit een leeg of verkeerd formulier.
 *
 * Een formulier met een sourceFormId bestaat alleen op sites met legacy-formulieren. Geef er een op met
 *   CYPRESS_legacyFormId=<id> CYPRESS_legacyFormName=<naam>
 * (de tests die dat nodig hebben worden anders overgeslagen). Deze spec is geschreven maar nog niet gedraaid.
 */

describe('Legacy formulierlink (default.php?formID=)', () => {
    beforeEach(() => {
        cy.loginAsAdmin();
    });

    it('geeft een 404 met melding voor een onbekend formulier-id', () => {
        cy.request({ url: '/cma/default.php?formID=2000000000', followRedirect: false, failOnStatusCode: false }).then(res => {
            expect(res.status).to.eq(404);
            expect(res.headers).to.not.have.property('location');
        });
    });

    it('negeert een ongeldig id (geen cijfers) zonder door te sturen naar een vreemde plek', () => {
        cy.request({ url: '/cma/default.php?formID=abc', followRedirect: false, failOnStatusCode: false }).then(res => {
            const loc = res.headers.location || '';
            expect(loc).to.not.match(/^(https?:)?\/\//);
        });
    });

    const id = Cypress.env('legacyFormId');
    const naam = Cypress.env('legacyFormName');
    const metForm = id && naam ? it : it.skip;

    metForm('stuurt een bestaand id door naar /cma/form/<naam>', () => {
        cy.request({ url: `/cma/default.php?formID=${id}`, followRedirect: false }).then(res => {
            expect(res.status).to.eq(302);
            expect(res.headers.location).to.match(new RegExp(`^/cma/form/${naam}(\\?|$)`, 'i'));
        });
    });

    metForm('behoudt het record-id en de overige parameters bij het doorsturen', () => {
        cy.request({ url: `/cma/default.php?formID=${id}&ID=42&tab=2`, followRedirect: false }).then(res => {
            expect(res.status).to.eq(302);
            expect(res.headers.location).to.match(new RegExp(`^/cma/form/${naam}/42\\?.*tab=2`, 'i'));
        });
    });

    metForm('opent het formulier na het volgen van de doorverwijzing', () => {
        cy.visit(`/cma/default.php?formID=${id}`);
        cy.location('pathname').should('match', new RegExp(`/cma/form/${naam}`, 'i'));
    });
});
