const { defineConfig } = require('cypress');

module.exports = defineConfig({
    e2e: {
        // Base configuration
        baseUrl: 'http://172.30.208.1:8090/cma',
        supportFile: 'cypress/support/e2e.js',
        // Twee bronnen: de specs van het platform (hier) en die van de site
        // (../cypress/e2e/). Dat tweede pad is er omdat cma/ door de Installer
        // wordt overschreven en in de consumer-repo genegeerd hoort te zijn —
        // een site-eigen spec die hier zou staan, is bij de volgende deploy weg.
        specPattern: ['cypress/e2e/**/*.cy.js', '../cypress/e2e/**/*.cy.js'],
        // cypress/e2e/diag/ zijn alleen-lezen diagnoses voor een LIVE site (andere baseUrl, eigen CYPRESS_u/CYPRESS_p), geen regressietests: ze
        // horen niet in de standaardrun (ze liepen tegen de dev-site vast of faalden op ontbrekende gegevens). Op verzoek: CYPRESS_DIAG=1
        // npx cypress run --spec cypress/e2e/diag/<naam>.cy.js
        excludeSpecPattern: process.env.CYPRESS_DIAG ? [] : ['cypress/e2e/diag/**'],

        // Viewport settings
        viewportWidth: 1280,
        viewportHeight: 800,

        // Timeouts
        defaultCommandTimeout: 10000,
        requestTimeout: 10000,
        responseTimeout: 30000,
        pageLoadTimeout: 60000,

        // Media settings
        video: false,
        screenshotOnRunFailure: true,
        screenshotsFolder: 'cypress/screenshots',

        // Reporter configuration
        reporter: 'spec',

        // Retry configuration
        retries: {
            runMode: 2,
            openMode: 0
        },

        // Experimental features
        experimentalRunAllSpecs: true,

        // Shadow DOM support for web components
        includeShadowDom: true,

        // Environment variables. The credentials are NOT here: they come from
        // cypress.env.json (untracked, see cypress.env.example.json), which
        // Cypress merges over this block. A password in this file ships with
        // the package to every site's webroot.
        env: {

            // API endpoints
            apiEndpoint: '/form_api.php',

            // Test configuration
            testRecords: [],

            // Timeouts for custom commands
            shortTimeout: 5000,
            mediumTimeout: 10000,
            longTimeout: 30000
        },

        setupNodeEvents(on, config) {
            // Console logging task
            on('task', {
                log(message) {
                    console.log(message);
                    return null;
                },
                table(data) {
                    console.table(data);
                    return null;
                },
                getTestResults() {
                    const fs = require('fs');
                    const path = require('path');
                    const resultsPath = path.join(__dirname, 'cypress/reports/results.json');
                    if (fs.existsSync(resultsPath)) {
                        return JSON.parse(fs.readFileSync(resultsPath, 'utf8'));
                    }
                    return null;
                },
                clearTestData() {
                    // Reset test records
                    config.env.testRecords = [];
                    return null;
                }
            });

            // Browser launch options
            on('before:browser:launch', (browser = {}, launchOptions) => {
                if (browser.name === 'chrome') {
                    launchOptions.args.push('--disable-dev-shm-usage');
                    launchOptions.args.push('--no-sandbox');
                }
                return launchOptions;
            });

            return config;
        }
    }
});
