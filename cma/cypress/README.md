# CMA Cypress-tests

De specs staan in `cypress/e2e/` (platform) en `../cypress/e2e/` (de site zelf). Ze draaien tegen een draaiende CMA (`baseUrl` in
`cypress.config.js`, standaard de dev-site) en loggen in als beheerder.

## Benodigde waarden (`cypress.env.json`, niet in git)

Kopieer `cypress.env.example.json` naar `cypress.env.json` en vul in:

| Sleutel | Waarvoor |
|---|---|
| `adminUser`, `adminPass` | beheerder van de CMA; vrijwel alle specs |
| `testUser`, `testPass` | gewone (niet-beheer-)gebruiker, voor de rechten-specs |
| `frontendUser`, `frontendPass` | gebruiker van de **publieke site** (niet de CMA); alleen `forms/frontend-forms` en `forms/frontend-portal` |

Zonder `frontendUser`/`frontendPass` worden de front-end-specs overgeslagen (`describeFrontend` in `support/e2e.js`), met een melding in de
titel. Er staan geen wachtwoorden in de repo en er worden er geen verzonnen.

Overige (optionele) waarden: `reportDatabase` (database-ID voor de rapportontwerper-specs, standaard 6) en per spec enkele `*Form`-sleutels.

## Draaien

```
cd cma
npx cypress run --spec cypress/e2e/tools/tools-page.cy.js      # één spec
npx cypress run                                                  # alles: bijna 4 uur
```

Draai de volledige suite niet tegen een site waar tegelijk iets anders loopt (composer update, onderhoudsstand, DB-metingen): de tests
loggen in en laden pagina's en worden dan onbetrouwbaar.

## De opzet van de pagina's (wat de selectors weten)

- **Toolspagina** (`main.php?page=tools.php`): een knop `#toolsMenuBtn` en het gedeelde menu `cma-launcher` (gevoed door
  `api/tools-catalog.php`; groepen `.cma-launcher__group`, items `.cma-launcher__item`, zoekveld `.cma-launcher__search`). Zonder gekozen
  tool opent het menu zichzelf; de knop schakelt het. Een tool laadt in `iframe#tools-content`. Er is geen `cma-tree` of `#tools-tree` meer.
  Helpers: `cy.openTools()`, `cy.goToTools()`, `cy.clickTool(naam)`; selectors in `fixtures/selectors.json` (`tools`).
- **Rapportenpagina** (`main.php?page=reports.php`): dezelfde opzet (`#reportsMenuBtn`, `#reportsSearch`, iframe `#reports-content`).
- **`cma-tree`** bestaat nog als component en zit in formulieren in boomweergave (bijvoorbeeld `form.php?form=opleidingen&view=tree`). De
  spec `components/cma-tree.cy.js` zet daarom zelf een boom met vaste gegevens in een pagina (`mountTree`).
- **Voorkeuren**: selects (`#theme`, `#popupStyle`) die zelf opslaan; geen `lib-switch` meer.
- **Kolomkeuze**: geen toolbarknop; in het tabelmenu (`li.chooseColumns`, "Kolommen kiezen").
- **Weergave bij een geopend record** komt uit een cookie (`cma_listMode_<form>`, anders `cma_lastViewMode`; 2 = tabel, 1 = boom). Een spec die
  de boomweergave nodig heeft, zet die cookie of gebruikt `cy.openFormTree()`.
- **Gebruikerslogins** zijn maximaal 20 tekens (`userLogin`); testgebruikers krijgen daarom een kort voorvoegsel (`it_...`) en een korte suffix.
- **Testgegevens**: specs maken alleen records met een herkenbaar Cypress-voorvoegsel en ruimen ze op.
- **`cypress/e2e/diag/`** zijn alleen-lezen diagnoses voor een live site (eigen `baseUrl`, `CYPRESS_u`/`CYPRESS_p`), geen regressietests; ze zijn uit de
  standaardrun gehaald (`excludeSpecPattern` in `cypress.config.js`). Op verzoek: `CYPRESS_DIAG=1 npx cypress run --spec cypress/e2e/diag/<naam>.cy.js`.
- **Eén sessie per gebruiker**: een nieuwe login van dezelfde beheerder (een ander script, een andere tester) maakt de CMAG van een lopende
  sessie ongeldig; elke API geeft dan 401. Draai de suite dus niet terwijl iemand anders als dezelfde gebruiker inlogt.
