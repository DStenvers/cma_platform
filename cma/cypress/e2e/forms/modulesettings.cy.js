/**
 * Module-instellingen (formulier modulesettings, data/module_settings.json)
 *
 * Het scherm vervangt de tool "Module-parameters". Waarden staan in een JSON-bestand; hier wordt alleen met testrecords gewerkt
 * (module "CypressTest") die na afloop worden verwijderd. Echte instellingen blijven ongemoeid.
 */

describe('Module-instellingen', () => {
    const FORM = 'modulesettings';
    const created = [];

    const apiSave = (payload) =>
        cy.request({
            method: 'POST',
            url: 'form_api.php',
            form: true,
            body: { action: 'save', jsonForm: FORM, ...payload },
            failOnStatusCode: false,
        });

    const apiDelete = (id) =>
        cy.request({
            method: 'POST',
            url: 'form_api.php',
            form: true,
            body: { action: 'delete', jsonForm: FORM, id },
            failOnStatusCode: false,
        });

    beforeEach(() => {
        cy.loginAsAdmin();
    });

    after(() => {
        cy.loginAsAdmin();
        created.forEach((id) => apiDelete(id));
    });

    it('staat in de toolscatalogus als Module-instellingen en niet meer als Module-parameters', () => {
        cy.request('api/tools-catalog.php').then((resp) => {
            const tekst = JSON.stringify(resp.body);
            expect(tekst).to.contain('Module-instellingen');
            expect(tekst).not.to.contain('Module-parameters');
        });
    });

    it('opent het formulier', () => {
        cy.openForm(FORM);
        cy.get('#simpletree, cma-tree, .titel', { timeout: 15000 }).should('exist');
    });

    it('maakt een instelling aan, werkt hem bij en laat een dubbele module + sleutel niet toe', () => {
        const payload = { moduleName: 'CypressTest', name: 'kop', caption: 'Kop', paramType: 'TEKST', value: 'eerste', sortorder: '10' };
        apiSave(payload).then((resp) => {
            expect(resp.body.success, 'aanmaken').to.be.true;
            created.push(resp.body.id);
            apiSave({ ...payload, id: resp.body.id, value: 'tweede' }).then((upd) => {
                expect(upd.body.success, 'bijwerken').to.be.true;
            });
        });
        apiSave({ ...payload, name: 'KOP', caption: 'Dubbel' }).then((dup) => {
            expect(dup.body.success, 'dubbele module + sleutel').to.be.false;
            expect(JSON.stringify(dup.body)).to.contain('heeft al een instelling');
        });
    });

    it('verwijdert zijn testrecord weer', () => {
        apiSave({ moduleName: 'CypressTest', name: 'weg', caption: 'Weg', paramType: 'TEKST', value: 'x' }).then((resp) => {
            expect(resp.body.success).to.be.true;
            apiDelete(resp.body.id).then((del) => {
                expect(del.body.success, 'verwijderen').to.be.true;
            });
        });
    });
});
