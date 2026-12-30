/**
 * E-mail log form tests
 *
 * The emaillog form is read-mostly: allowAdd=false, allowEdit=false,
 * allowDelete=true. Rows are inserted server-side as a side-effect of the
 * mail-send hook. Coverage focuses on:
 *   - Load: always as a table (lib-table), also when the user prefers the tree
 *   - Toolbar shape: NO add/copy
 *   - List management: sort, search, lazy loading
 *   - Mail window: opens on a click, commands, forward panel
 *   - Delete API end-to-end
 *
 * Identity tripwire (verifyIdentity → form_identity_mismatch) watched throughout.
 */

describe('E-mail log form', () => {
    const FORM = 'emaillog';

    beforeEach(() => {
        cy.loginAsDeveloper();
        cy.startIdentityWatcher();
    });

    afterEach(() => {
        cy.assertNoIdentityMismatch();
    });

    describe('Form load', () => {
        it('shows the table when the user prefers the tree, without view buttons', () => {
            cy.openFormTree(FORM);
            cy.get('lib-table #listTable', { timeout: 15000 }).should('be.visible');
            cy.get('#btn_treeview').should('not.be.visible');
        });

        it('loads the emaillog form in table mode', () => {
            cy.openFormTable(FORM);
            cy.get('#listTable, table.listtable', { timeout: 15000 }).should('be.visible');
        });

        it('displays the configured listColumns (Datum, Aan, Onderwerp, Status, Fout)', () => {
            cy.openFormTable(FORM);
            cy.get('#listTable thead, table.listtable thead').within(() => {
                cy.contains(/Datum/i).should('exist');
                cy.contains(/Aan/i).should('exist');
                cy.contains(/Onderwerp/i).should('exist');
                cy.contains(/Status/i).should('exist');
                cy.contains(/Fout/i).should('exist');
            });
        });
    });

    describe('Toolbar shape (allowAdd:false, allowEdit:false, allowDelete:true)', () => {
        it('does NOT show add/copy buttons', () => {
            cy.openFormTable(FORM);
            cy.get('[data-action="add"]:visible, [data-action="addInline"]:visible').should('not.exist');
            cy.get('[data-action="copy"]:visible').should('not.exist');
        });
    });

    describe('List management', () => {
        it('loads a batch and says whether there is more (lazy loading)', () => {
            cy.request('/form_api.php?action=tree&displayMode=2&limit=2&jsonForm=' + FORM).then(({ body }) => {
                const first = typeof body === 'string' ? JSON.parse(body) : body;
                expect(first.success).to.eq(true);
                expect(first.count).to.be.at.most(2);
                expect(!!first.hasMore).to.eq(first.totalCount > 2);
            });
        });

        it('orders by ID DESC (newest first) — datestamp column non-increasing', () => {
            cy.openFormTable(FORM);
            cy.get('#listTable, table.listtable').then(($table) => {
                const $rows = $table.find('tbody tr');
                if ($rows.length < 2) {
                    cy.log('Skipping ordering check — fewer than 2 rows');
                    return;
                }
                const dates = $rows.toArray().map((tr) => tr.cells[0]?.innerText?.trim() || '');
                const parsed = dates.map((d) => Date.parse(d.replace(/-/g, '/')) || 0);
                for (let i = 0; i < parsed.length - 1; i++) {
                    expect(parsed[i], `row ${i} >= row ${i + 1}`).to.be.gte(parsed[i + 1]);
                }
            });
        });

        it('filters rows when typing a substring of a "mail_to" value', () => {
            cy.openFormTable(FORM);
            cy.get('#listTable, table.listtable', { timeout: 15000 }).then(($table) => {
                const $rows = $table.find('tbody tr');
                if ($rows.length === 0) {
                    cy.log('Skipping search — no rows present');
                    return;
                }
                // Column 1 is mail_to ("Aan").
                const cell = $rows.first().find('td').eq(1).text().trim();
                if (!cell) {
                    cy.log('Skipping search — first row mail_to is empty');
                    return;
                }
                const needle = cell.substring(0, Math.min(5, cell.length));
                cy.get('lib-search-input#searchfor', { timeout: 10000 }).find('input')
                    .first()
                    .clear()
                    .type(needle);
                cy.get('#listTable tbody tr:visible, table.listtable tbody tr:visible')
                    .should('have.length.at.least', 1);
            });
        });
    });

    describe('Mail window', () => {
        it('opens a record as a mail, with resend, forward, print and delete', () => {
            cy.openFormTable(FORM);
            cy.get('#listTable', { timeout: 15000 }).then(($table) => {
                if ($table.find('tbody tr[data-id]').length === 0) {
                    cy.log('Skipping mail window — no rows');
                    return;
                }
                cy.get('#listTable tbody tr[data-id]').first().find('td').eq(1).click();
                cy.get('lib-dialog.mail-dialog .mail-window__subject', { timeout: 10000 }).should('be.visible');
                ['Opnieuw verzenden', 'Doorsturen', 'Afdrukken', 'Verwijderen'].forEach((text) => {
                    cy.contains('.mail-window__command', text).should('be.visible');
                });

                // An invalid address is refused by the server: nothing is sent
                cy.contains('.mail-window__command', 'Doorsturen').click();
                cy.get('.mail-window__forward input[name="to"]').type('geenadres');
                cy.get('.mail-window__forward .btn-primary').click();
                cy.get('.mail-window__forward-error').should('contain.text', 'Geen geldig e-mailadres');
            });
        });
    });

    describe('Delete API', () => {
        it('returns valid JSON (not a 500) for a non-existent record', () => {
            cy.request({
                method: 'GET',
                url: '/form_api.php?action=delete&form=emaillog&id=999999',
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.eq(200);
                const body = typeof response.body === 'string'
                    ? JSON.parse(response.body)
                    : response.body;
                expect(body).to.have.property('success');
                expect(body.success).to.eq(false);
            });
        });

        it('returns valid JSON from the tree API', () => {
            cy.request({
                method: 'GET',
                url: '/form_api.php?action=tree&jsonForm=emaillog',
                failOnStatusCode: false,
            }).then((response) => {
                expect(response.status).to.eq(200);
                const body = typeof response.body === 'string'
                    ? JSON.parse(response.body)
                    : response.body;
                expect(body).to.have.property('success');
            });
        });
    });
});
