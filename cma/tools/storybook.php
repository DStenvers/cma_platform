<?php
/**
 * Web Components Storybook
 *
 * Visual showcase of all web components available in CMA and the library.
 * Useful for testing, documentation, and design consistency.
 */

require_once __DIR__ . '/../bootstrap.inc';

use Cma\SecurityHelper;
use Cma\ToolbarHelper;

// Developer access required
if (!SecurityHelper::isDeveloper()) {
    http_response_code(403);
    echo '<lib-message type="error">Alleen toegankelijk voor developers</lib-message>';
    exit;
}

cma_html_header('Storybook');
?>
<script src="/cma/ckeditor/ckeditor.js" defer></script>
</HEAD>
<BODY class="contentbody cma-form tools storybook tool-storybook">

<?php
ToolbarHelper::start(true);
ToolbarHelper::title('Storybook');
ToolbarHelper::end();
// lib-log.js zit bewust niet in de bundel (het neemt console.* over); de sectie "libLog"
// hieronder demonstreert precies dat, dus hier hoort het wél te laden. Zonder dit script
// viel de sectie terug op de kale libLog uit library.js en gaven flush(), getRequestId()
// en isDebug() "is not a function".
// Absoluut pad: deze pagina staat in /cma/tools/, dus '../library/…' zou naar /cma/library/ wijzen (404).
cma_script('/library/webcomponents/lib-log.js');
?>
<div class="sb-positifixed-top6-right32-z1000">
    <button class="btn btn-secondary" id="darkModeToggle" onclick="document.documentElement.classList.toggle('dark-mode'); this.querySelector('.lnr').className = document.documentElement.classList.contains('dark-mode') ? 'lnr lnr-sun' : 'lnr lnr-moon'; localStorage.setItem('storybook-darkmode', document.documentElement.classList.contains('dark-mode') ? '1' : '0');">
        <span class="lnr lnr-moon"></span> Dark mode
    </button>
</div>
<script>
if (localStorage.getItem('storybook-darkmode') === '1') {
    document.documentElement.classList.add('dark-mode');
    document.addEventListener('DOMContentLoaded', function() {
        var icon = document.querySelector('#darkModeToggle .lnr');
        if (icon) icon.className = 'lnr lnr-sun';
    });
}
</script>


<!-- Navigatie zijbalk -->
<nav class="nav-sidebar">
    <cma-tree id="storybook-nav" storage-key="storybook_nav"></cma-tree>
</nav>
<script>
(function() {
    const navData = [
        {
            type: 'folder',
            label: 'Library componenten',
            children: [
                { label: 'lib-code', href: '#lib-code', icon: 'lnr-lock' },
                { label: 'lib-combo', href: '#lib-combo', icon: 'lnr-list' },
                { label: 'lib-data-table', href: '#lib-data-table', icon: 'lnr-database' },
                { label: 'lib-datepicker', href: '#lib-datepicker', icon: 'lnr-history' },
                { label: 'lib-dialog', href: '#lib-dialog', icon: 'lnr-layers' },
                { label: 'lib-uploader', href: '#lib-uploader', icon: 'lnr-upload' },
                { label: 'lib-gauge', href: '#lib-gauge', icon: 'lnr-chart-bars' },
                { label: 'lib-histogram', href: '#lib-histogram', icon: 'lnr-chart-bars' },
                { label: 'lib-label', href: '#lib-label', icon: 'lnr-tag' },
                { label: 'lib-loader', href: '#lib-loader', icon: 'lnr-hourglass' },
                { label: 'lib-message', href: '#lib-message', icon: 'lnr-bubble' },
                { label: 'lib-pagination', href: '#lib-pagination', icon: 'lnr-chevron-right-circle' },
                { label: 'lib-password-strength', href: '#lib-password-strength', icon: 'lnr-lock' },
                { label: 'lib-search-input', href: '#lib-search-input', icon: 'lnr-magnifier' },
                { label: 'lib-sheet', href: '#lib-sheet', icon: 'lnr-arrow-up' },
                { label: 'lib-splitter', href: '#lib-splitter', icon: 'lnr-frame-expand' },
                { label: 'lib-statusbars', href: '#lib-statusbars', icon: 'lnr-chart-bars' },
                { label: 'lib-switch', href: '#lib-switch', icon: 'lnr-sync' },
                { label: 'lib-radio-group', href: '#lib-radio-group', icon: 'lnr-list' },
                { label: 'lib-scale', href: '#lib-scale', icon: 'lnr-star-half' },
                { label: 'lib-field', href: '#lib-field', icon: 'lnr-pencil' },
                { label: 'lib-table', href: '#lib-table', icon: 'lnr-table' },
                { label: 'lib-table: totalenrij', href: '#lib-table-sum', icon: 'lnr-table' },
                { label: 'lib-table: onderliggende regels', href: '#lib-table-groep', icon: 'lnr-table' },
                { label: 'lib-table: kaarten op een telefoon', href: '#lib-table-kaarten', icon: 'lnr-table' },
                { label: 'lib-timepicker', href: '#lib-timepicker', icon: 'lnr-clock' },
                { label: 'lib-tip', href: '#lib-tip', icon: 'lnr-question-circle' },
                { label: 'lib-toaster', href: '#lib-toaster', icon: 'lnr-bubble' },
                { label: 'lib-arrowsteps', href: '#lib-arrowsteps', icon: 'lnr-chevron-right' }
            ]
        },
        {
            type: 'folder',
            label: 'Library functies',
            icon: 'lnr-code',
            children: [
                { label: 'Formuliervalidatie', href: '#formuliervalidatie', icon: 'lnr-checkmark-circle' },
                { label: 'libAlert', href: '#libAlert', icon: 'lnr-warning' },
                { label: 'libConfirm', href: '#libConfirm', icon: 'lnr-question-circle' },
                { label: 'libPrompt', href: '#libPrompt', icon: 'lnr-text-format' },
                { label: 'libChoice', href: '#libChoice', icon: 'lnr-list' },
                { label: 'data-confirm', href: '#data-confirm', icon: 'lnr-checkmark-circle' },
                { label: 'libLog', href: '#liblog', icon: 'lnr-bug' }
            ]
        },
        {
            type: 'folder',
            label: 'CMA componenten',
            icon: 'lnr-layers',
            children: [
                { label: 'blockeditor (CKEditor)', href: '#blockeditor', icon: 'lnr-text-format' },
                { label: 'cma-blockeditor (experimenteel)', href: '#cma-blockeditor', icon: 'lnr-pencil2' },
                { label: 'cma-fold', href: '#cma-fold', icon: 'lnr-folder' },
                { label: 'cma-groupbox', href: '#cma-groupbox', icon: 'lnr-layers' },
                { label: 'cma-htmledit', href: '#cma-htmledit', icon: 'lnr-code' },
                { label: 'cma-launcher', href: '#cma-launcher', icon: 'lnr-menu' },
                { label: 'cma-sortlist', href: '#cma-sortlist', icon: 'lnr-list' },
                { label: 'cma-combo', href: '#cma-combo', icon: 'lnr-list' },
                { label: 'cma-tabs', href: '#cma-tabs', icon: 'lnr-layers' },
                { label: 'cma-tabs light', href: '#cma-tabs-light', icon: 'lnr-layers' },
                { label: 'cma-toolbar', href: '#cma-toolbar', icon: 'lnr-wrench' },
                { label: 'cma-tree', href: '#cma-tree', icon: 'lnr-layers' }
            ]
        },
        {
            type: 'folder',
            label: 'Rapportgenerator',
            icon: 'lnr-chart-bars',
            children: [
                { label: 'cma-schema-canvas', href: '#cma-schema-canvas', icon: 'lnr-database' },
                { label: 'cma-param-config', href: '#cma-param-config', icon: 'lnr-cog' },
                { label: 'cma-field-config', href: '#cma-field-config', icon: 'lnr-list' },
                { label: 'cma-conditions-panel', href: '#cma-conditions-panel', icon: 'lnr-funnel' },
                { label: 'cma-sort-config', href: '#cma-sort-config', icon: 'lnr-sort-amount-asc' },
                { label: 'cma-group-config', href: '#cma-group-config', icon: 'lnr-layers' },
                { label: 'cma-query-preview', href: '#cma-query-preview', icon: 'lnr-eye' },
                { label: 'cma-sql-editor', href: '#cma-sql-editor', icon: 'lnr-code' }
            ]
        },
        {
            type: 'folder',
            label: 'Ontwerpsysteem',
            icon: 'lnr-palette',
            children: [
                { label: 'Badges', href: '#badges', icon: 'lnr-tag' },
                { label: 'Formuliervelden', href: '#form-controls', icon: 'lnr-document' },
                { label: 'Kleuren', href: '#colors', icon: 'lnr-palette' },
                { label: 'Knoppen', href: '#buttons', icon: 'lnr-rocket' },
                { label: 'Linearicons', href: '#linearicons', icon: 'lnr-palette' },
                { label: 'Tabelstijlen', href: '#table-styling', icon: 'lnr-table' },
                { label: 'Tooltips', href: '#tooltips', icon: 'lnr-pointer-up' },
                { label: 'Toolpagina', href: '#toolpagina', icon: 'lnr-construction' },
                { label: 'Typografie', href: '#typography', icon: 'lnr-text-format' }
            ]
        },
        {
            type: 'folder',
            label: 'PHP Helpers',
            icon: 'lnr-code',
            children: [
                { label: 'ResponsiveImage', href: '#responsive-image', icon: 'lnr-picture' }
            ]
        },
        {
            type: 'folder',
            label: 'Wizards',
            icon: 'lnr-magic-wand',
            children: [
                { label: 'Bestandsbrowser', href: '#file-browser', icon: 'lnr-folder' }
            ]
        }
    ];

    var tree = document.getElementById('storybook-nav');
    tree.setData(navData);

    // Handle item clicks - scroll to section (works immediately)
    var isClickNavigation = false;
    var clickTimeout = null;

    tree.addEventListener('item-click', function(e) {
        var href = e.detail.href;
        if (href && href.charAt(0) === '#') {
            // Pause scroll-spy during click navigation
            isClickNavigation = true;
            clearTimeout(clickTimeout);
            clickTimeout = setTimeout(function() {
                isClickNavigation = false;
            }, 1000);

            var target = document.getElementById(href.substring(1));
            if (target) {
                target.scrollIntoView({ behavior: 'smooth', block: 'start' });
                history.pushState(null, '', href);
            }
        }
    });

    // Select current item based on URL hash
    if (window.location.hash) {
        tree.selectByHref(window.location.hash);
    }

    // Expand all folders by default
    tree.expandAll();

    // Wait for DOM to be fully loaded before setting up scroll-spy
    document.addEventListener('DOMContentLoaded', function() {
        // Add dark mode toggle to each component header
        document.querySelectorAll('.component-header').forEach(function(header) {
            var section = header.closest('.component-section');
            if (!section) return;
            var btn = document.createElement('button');
            btn.className = 'dark-toggle';
            btn.innerHTML = '<span class="lnr lnr-sun"></span> Dark';
            btn.title = 'Schakel donkere modus in/uit voor dit component';
            btn.addEventListener('click', function() {
                section.classList.toggle('section-dark');
                btn.innerHTML = section.classList.contains('section-dark')
                    ? '<span class="lnr lnr-sun"></span> Light'
                    : '<span class="lnr lnr-sun"></span> Dark';
            });
            header.appendChild(btn);
        });

        var sections = document.querySelectorAll('.component-section[id]');
        var currentSection = null;

        // Scroll-spy: highlight tree item when component-header is visible
        function updateActiveSection() {
            if (isClickNavigation) {
                return;
            }

            var bestSection = null;
            var lastAbove = null;
            var viewportHeight = window.innerHeight;

            for (var i = 0; i < sections.length; i++) {
                var section = sections[i];
                var header = section.querySelector('.component-header');
                if (header) {
                    var rect = header.getBoundingClientRect();
                    // Header is visible in viewport
                    if (rect.top >= 0 && rect.top < viewportHeight) {
                        bestSection = section;
                        break; // First visible header wins
                    }
                    // Track last header that scrolled above viewport
                    if (rect.top < 0) {
                        lastAbove = section;
                    }
                }
            }

            // If no header visible, use the last one that scrolled past
            if (!bestSection) {
                bestSection = lastAbove || sections[0];
            }

            if (bestSection && bestSection.id !== currentSection) {
                currentSection = bestSection.id;
                tree.selectByHref('#' + bestSection.id);
            }
        }

        var ticking = false;

        function onScroll() {
            if (!ticking) {
                requestAnimationFrame(function() {
                    updateActiveSection();
                    ticking = false;
                });
                ticking = true;
            }
        }

        // Try multiple scroll targets
        window.addEventListener('scroll', onScroll, true);
        document.addEventListener('scroll', onScroll, true);

        // Initial update
        updateActiveSection();
    });
})();
</script>

<div class="main-content">
<div class="storybook">

    <!-- ================================================================ -->
    <!-- BIBLIOTHEEK COMPONENTEN -->
    <!-- ================================================================ -->

    <!-- lib-combo -->

    <section class="component-section" id="lib-code">
        <div class="component-header">
            <h2>lib-code</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Een code in losse vakjes, één per cijfer: de inlogcode van het inlogscherm. Typen gaat door naar het volgende vakje, Backspace terug; een geplakte code (of die de browser uit een sms of mail voorstelt) wordt over de vakjes verdeeld. Het formulier krijgt één veld met de hele code.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">Zes cijfers (standaard):</span>
    <lib-code name="code1" aria-label="Inlogcode"></lib-code>
</div>
<div class="demo-row">
    <span class="demo-label">Vier cijfers:</span>
    <lib-code name="code2" length="4" aria-label="Pincode"></lib-code>
</div>
<div class="demo-row">
    <span class="demo-label">Met een waarde:</span>
    <lib-code name="code3" value="123456" aria-label="Code"></lib-code>
</div>
<div class="demo-row">
    <span class="demo-label">Disabled:</span>
    <lib-code name="code4" value="12" disabled aria-label="Code"></lib-code>
</div>

<p><span class="storybook__strong">In een formulier, met de validatie</span></p>
<form onsubmit="if (form_valid(this)) { libToast.success('Code: ' + this.elements.code5.value); } return false">
    <div class="demo-row">
        <span class="demo-label" id="code5_label">Inlogcode:</span>
        <lib-code name="code5" data-required="Y" data-length="6" data-label="Inlogcode" aria-labelledby="code5_label"></lib-code>
    </div>
    <div class="demo-row"><button type="submit" class="btn btn-primary">Inloggen met code</button></div>
</form></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>name</dt>
                    <dd>Veldnaam voor het formulier (formAssociated): de hele code als één veld; de vakjes zelf gaan niet mee.</dd>
                    <dt>length</dt>
                    <dd>Aantal vakjes (standaard 6, hooguit 12).</dd>
                    <dt>value</dt>
                    <dd>Beginwaarde; alleen de cijfers tellen.</dd>
                    <dt>form</dt>
                    <dd>Het id van het formulier, zoals bij een <code>&lt;input&gt;</code>: het veld mag buiten dat formulier staan.</dd>
                    <dt>autofocus</dt>
                    <dd>De cursor staat bij het openen in het eerste lege vakje.</dd>
                    <dt>disabled</dt>
                    <dd>Geen invoer; gaat niet mee met het formulier.</dd>
                    <dt>aria-label, aria-labelledby</dt>
                    <dd>De naam van de groep voor een schermlezer; elk vakje heet "Cijfer 1 van 6" enzovoort.</dd>
                    <dt>data-required, data-length, data-label</dt>
                    <dd>Voor <code>form_valid()</code>: "[data-label] is niet ingevuld" of "[data-label] moet 6 karakters lang zijn".</dd>
                </dl>
                <h4>Properties</h4>
                <dl>
                    <dt>value</dt>
                    <dd>String — get/set de code; zetten vult de vakjes van voren af.</dd>
                    <dt>form</dt>
                    <dd>Het formulier waar het veld bij hoort.</dd>
                </dl>
                <h4>Toetsenbord</h4>
                <dl>
                    <dt>0 – 9</dt>
                    <dd>Cijfer in het vakje, door naar het volgende; andere tekens komen er niet in.</dd>
                    <dt>Backspace</dt>
                    <dd>In een leeg vakje: terug en het vorige cijfer weg.</dd>
                    <dt>← / → / Home / End</dt>
                    <dd>Naar een ander vakje.</dd>
                    <dt>Enter</dt>
                    <dd>Verstuurt het eigen formulier (met de validatie in <code>onsubmit</code>), niet een formulier eromheen.</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-combo">
        <div class="component-header">
            <h2>lib-combo</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Keuzelijst met zoekfunctie en async laden</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">Standaard:</span>
    <div style="width: 250px;">
        <lib-combo placeholder="Selecteer een optie..."></lib-combo>
    </div>
</div>
<div class="demo-row">
    <span class="demo-label">Met waarde:</span>
    <div style="width: 250px;">
        <lib-combo placeholder="Selecteer..." value="2"></lib-combo>
    </div>
</div>
<div class="demo-row">
    <span class="demo-label">Readonly:</span>
    <div style="width: 250px;">
        <lib-combo placeholder="Alleen lezen" value="1" readonly></lib-combo>
    </div>
</div>
<div class="demo-row">
    <span class="demo-label">Disabled:</span>
    <div style="width: 250px;">
        <lib-combo placeholder="Niet beschikbaar" value="2" disabled></lib-combo>
    </div>
</div>
<div class="demo-row">
    <span class="demo-label">Verplicht (leeg):</span>
    <div style="width: 250px;">
        <lib-combo placeholder="Verplicht veld..." required></lib-combo>
    </div>
</div>
<div class="demo-row">
    <span class="demo-label">Verplicht (met waarde):</span>
    <div style="width: 250px;">
        <lib-combo placeholder="Verplicht veld..." value="1" required></lib-combo>
    </div>
</div>
<div class="demo-row">
    <span class="demo-label">Multiple:</span>
    <div style="width: 350px;">
        <lib-combo id="comboMulti" placeholder="Selecteer meerdere..." multiple></lib-combo>
    </div>
</div>
<div class="demo-row">
    <span class="demo-label">Multiple, readonly:</span>
    <div style="width: 350px;">
        <lib-combo placeholder="Alleen lezen" value="1,2" multiple readonly></lib-combo>
    </div>
</div>

<p><span class="storybook__strong">In een formulier</span> (de waarde gaat mee met het formulier; form_valid controleert <code>required</code>)</p>
<form class="demo-row" onsubmit="if (form_valid(this)) libAlert('Verstuurd: ' + new URLSearchParams(new FormData(this)).toString()); return false;">
    <label for="comboForm" class="demo-label">Land</label>
    <div style="width: 250px;">
        <lib-combo id="comboForm" name="land" placeholder="Kies een land" required>
            <option value="nl">Nederland</option>
            <option value="be">België</option>
            <option value="de">Duitsland</option>
        </lib-combo>
    </div>
    <button class="btn btn-primary">Versturen</button>
</form>

<p><span class="storybook__strong">Nieuwe waarde toestaan</span> (<code>allow-new</code>: typ een naam die er niet in staat)</p>
<form class="demo-row" onsubmit="libAlert('Verstuurd: ' + new URLSearchParams(new FormData(this)).toString()); return false;">
    <label for="comboNieuw" class="demo-label">Werkbegeleider</label>
    <div style="width: 250px;">
        <lib-combo id="comboNieuw" name="werkbegeleider" placeholder="Zoek of typ een naam" allow-new="Nieuwe werkbegeleider">
            <option value="1">Jan Jansen</option>
            <option value="2">Piet Pieters</option>
        </lib-combo>
    </div>
    <button class="btn btn-primary">Versturen</button>
</form>

<p><span class="storybook__strong">Methodes</span></p>
<div class="demo-row">
    <span class="demo-label">setOptions:</span>
    <div style="width: 250px;">
        <lib-combo id="comboMethods" placeholder="Klik een knop..."></lib-combo>
    </div>
</div>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#comboMethods').setOptions([{value:'nl',label:'Nederland'},{value:'be',label:'België'},{value:'de',label:'Duitsland'},{value:'fr',label:'Frankrijk'}])">setOptions()</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#comboMethods').addOption('uk','Verenigd Koninkrijk')">addOption()</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#comboMethods').removeOption('fr')">removeOption('fr')</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#comboMethods').clearOptions()">clearOptions()</button>
    <button class="btn btn-cancel" onclick="var c=this.closest('.playground-preview').querySelector('#comboMethods'); libAlert('value: '+JSON.stringify(c.value)+'\nselectedOptions: '+JSON.stringify(c.selectedOptions))">getValue()</button>
</div>

<p><span class="storybook__strong">Multiple methodes</span></p>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#comboMulti').setOptions([{value:'a',label:'Appel'},{value:'b',label:'Banaan'},{value:'c',label:'Citroen'},{value:'d',label:'Druif'},{value:'e',label:'Aardbei'}])">setOptions()</button>
    <button class="btn btn-secondary" onclick="var c=this.closest('.playground-preview').querySelector('#comboMulti'); c.value=['a','c','e']">Selecteer 3</button>
    <button class="btn btn-cancel" onclick="var c=this.closest('.playground-preview').querySelector('#comboMulti'); libAlert('value: '+JSON.stringify(c.value))">getValue()</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>name</dt>
                    <dd>Veldnaam. lib-combo is een formulierveld (formAssociated): in een <code>&lt;form&gt;</code> gaat de waarde mee bij versturen en in <code>new FormData(form)</code>, bij <code>multiple</code> als één kommalijst (<code>5,8</code>). Een verborgen veld ernaast is niet nodig.</dd>
                    <dt>value</dt>
                    <dd>Geselecteerde waarde; een formulier-reset zet hem terug op dit attribuut</dd>
                    <dt>placeholder</dt>
                    <dd>Placeholder tekst (default: <code>"Selecteer..."</code>)</dd>
                    <dt>disabled</dt>
                    <dd>Schakel component uit (default: <code>false</code>). Toont de waarde, zonder wis-kruisje en zonder verwijderknopjes bij een meervoudige keuze.</dd>
                    <dt>readonly</dt>
                    <dd>Alleen lezen modus (default: <code>false</code>). De waarde blijft zichtbaar maar is niet te wijzigen of te wissen: geen wis-kruisje, en bij <code>multiple</code> geen verwijderknopje per tag. Ook als het attribuut later wordt gezet.</dd>
                    <dt>required, data-required, data-label</dt>
                    <dd>Verplicht veld, rode rand zolang het leeg is. <code>form_valid()</code> (formval_nl.js) ziet de combo in <code>form.elements</code> (type <code>lib-combo</code>) en meldt <span class="storybook__em">… is niet geselecteerd</span>, met de naam uit <code>&lt;label for&gt;</code> of <code>data-label</code>; het foute veld krijgt <code>aria-invalid</code> en een rode rand.</dd>
                    <dt>multiple</dt>
                    <dd>Meerdere selectie toestaan (default: <code>false</code>)</dd>
                    <dt>allow-new</dt>
                    <dd>Wat getypt is en nergens precies in staat, is als nieuwe waarde te kiezen: de laatste keuze is <span class="storybook__em">&lt;allow-new&gt;: &lt;getypte tekst&gt;</span> (bv. <code>allow-new="Nieuwe werkbegeleider"</code>). De waarde wordt dan <code>new:</code> + de tekst (<code>new:Jan de Vries</code>), het veld toont alleen de tekst; de server maakt het nieuwe record. Ook met <code>ajax-url</code>, onder de zoekresultaten. Na het typen is de eerste keuze aangewezen: Enter kiest hem (de treffer, of de nieuwe waarde), ook als de zoekresultaten nog onderweg waren.</dd>
                </dl>
                <h4>Toetsen</h4>
                <dl>
                    <dt>Delete, Backspace</dt>
                    <dd>Maakt het veld leeg, dichtgeklapt of met een leeg zoekveld; bij <code>multiple</code> gaat de laatste keuze eraf. Niet bij een verplicht veld (<code>required</code>, <code>data-required</code>), <code>readonly</code> of <code>disabled</code>.</dd>
                </dl>
                <h4>AJAX attributen</h4>
                <dl>
                    <dt>ajax-url</dt>
                    <dd>URL voor asynchroon laden van opties</dd>
                    <dt>ajax-id</dt>
                    <dd>Property naam voor waarde in response (default: "id")</dd>
                    <dt>ajax-text</dt>
                    <dd>Property naam voor label in response (default: "text")</dd>
                    <dt>min-search</dt>
                    <dd>Minimum tekens voor zoeken (default: 0)</dd>
                    <dt>empty-text</dt>
                    <dd>Tekst als niets past (default: "Geen resultaten"): waar gezocht is en wat te doen, bv. "Geen praktijkopleider gevonden. Praktijkopleiders komen uit Eudonet."</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>setOptions(array)</dt>
                    <dd>Stel opties in: <code>[{value, label, disabled, group}]</code></dd>
                    <dt>addOption(value, label, group)</dt>
                    <dd>Voeg een optie toe</dd>
                    <dt>removeOption(value)</dt>
                    <dd>Verwijder een optie op waarde</dd>
                    <dt>clearOptions()</dt>
                    <dd>Verwijder alle opties</dd>
                </dl>
                <h4>Properties</h4>
                <dl>
                    <dt>value</dt>
                    <dd>Geselecteerde waarde (string of array bij multiple)</dd>
                    <dt>selectedOptions</dt>
                    <dd>Array van geselecteerde optie-objecten</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>change</dt>
                    <dd>Bij wijziging. Detail: <code>{value, selectedOptions}</code></dd>
                    <dt>search</dt>
                    <dd>Bij zoekterm wijziging. Detail: <code>{term}</code></dd>
                </dl>
                <h4>Shadow parts en opmaak</h4>
                <dl>
                    <dt>display, placeholder</dt>
                    <dd>Het veld en de placeholdertekst, voor <code>lib-combo::part(display)</code> vanuit de pagina (zo geeft <code>lib-field</code> de combo zijn rand en label).</dd>
                    <dt>Eén stylesheet voor alle combo's</dt>
                    <dd>De CSS staat één keer op de pagina (<code>adoptedStyleSheets</code>, gedeeld door alle combo's), niet als <code>&lt;style&gt;</code> in elke combo. Een formulier met veel combo's bouwt daardoor sneller op; zonder constructable stylesheets krijgt elke combo een eigen <code>&lt;style&gt;</code>.</dd>
                </dl>
            </div>
        </div>
    </section>

    <!-- lib-datepicker -->

    <section class="component-section" id="lib-datepicker">
        <div class="component-header">
            <h2>lib-datepicker</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Datumkiezer met kalender popup. De kalender blijft binnen het zichtbare vlak (ook in een kort popup of iframe): onder het veld, anders erboven, en past hij dan nog niet, dan wordt hij compact weergegeven.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">Standaard:</span>
    <lib-datepicker name="datum1"></lib-datepicker>
</div>
<div class="demo-row">
    <span class="demo-label">Engels (locale="en"):</span>
    <lib-datepicker name="datum1en" locale="en"></lib-datepicker>
</div>
<div class="demo-row">
    <span class="demo-label">Met waarde:</span>
    <lib-datepicker name="datum2" value="2026-01-15"></lib-datepicker>
</div>
<div class="demo-row">
    <span class="demo-label">Met bereik:</span>
    <lib-datepicker name="datum3" min="2026-01-01" max="2026-12-31"></lib-datepicker>
</div>
<div class="demo-row">
    <span class="demo-label">Readonly:</span>
    <lib-datepicker name="datum4" value="2026-01-15" readonly></lib-datepicker>
</div>
<div class="demo-row">
    <span class="demo-label">Disabled:</span>
    <lib-datepicker name="datum5" value="2026-01-15" disabled></lib-datepicker>
</div>
<div class="demo-row">
    <span class="demo-label">Verplicht (leeg):</span>
    <lib-datepicker name="datum6" data-required="true" required></lib-datepicker>
</div>
<div class="demo-row">
    <span class="demo-label">Verplicht (met waarde):</span>
    <lib-datepicker name="datum7" value="2026-01-15" data-required="true" required></lib-datepicker>
</div>
<div class="demo-row">
    <span class="demo-label">Small:</span>
    <lib-datepicker name="datum9" small></lib-datepicker>
    <lib-datepicker name="datum10" small value="2028-08-28"></lib-datepicker>
</div>
<div class="demo-row">
    <span class="demo-label">submit-format:</span>
    <lib-datepicker id="dpSubmit" name="datum8" value="2026-11-12" submit-format="dd-mm-yyyy"></lib-datepicker>
    <button class="btn btn-cancel" onclick="var dp=this.closest('.playground-preview').querySelector('#dpSubmit'); libAlert('value: '+dp.value+', verstuurd: '+dp._submitValue())">Wat wordt verstuurd?</button>
</div>

<p><span class="storybook__strong">In een formulier: ongeldige invoer</span> &mdash; tik <code>32-01-2026</code> en verlaat het veld: de melding komt in het foutvlak van de validatie, niet in een ballon</p>
<form onsubmit="form_valid(this); return false">
    <div class="demo-row">
        <label class="demo-label" for="sbDpForm">Begindatum</label>
        <lib-datepicker id="sbDpForm" name="begindatum"></lib-datepicker>
        <button class="btn btn-primary">Bewaren</button>
    </div>
</form>

<p><span class="storybook__strong">Methodes</span></p>
<div class="demo-row">
    <span class="demo-label">Methode demo:</span>
    <lib-datepicker id="dpMethods" name="datumMethods" value="2026-01-15"></lib-datepicker>
</div>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#dpMethods').open()">open()</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#dpMethods').close()">close()</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#dpMethods').toggle()">toggle()</button>
    <button class="btn btn-cancel" onclick="var dp=this.closest('.playground-preview').querySelector('#dpMethods'); libAlert('value: '+dp.value)">getValue()</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#dpMethods').value='2026-06-15'">set 15-06-2026</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#dpMethods').value=''">clear</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>name</dt>
                    <dd>Veldnaam voor formulier</dd>
                    <dt>value</dt>
                    <dd>Datumwaarde (YYYY-MM-DD formaat)</dd>
                    <dt>min</dt>
                    <dd>Minimum datum</dd>
                    <dt>max</dt>
                    <dd>Maximum datum</dd>
                    <dt>format</dt>
                    <dd>Weergaveformaat: <code>dd-mm-yyyy</code> (default), <code>mm-dd-yyyy</code>, <code>yyyy-mm-dd</code></dd>
                    <dt>locale</dt>
                    <dd>Taal: <code>nl</code> (default) of <code>en</code></dd>
                    <dt>submit-format</dt>
                    <dd>Formaat waarin het formulier de datum verstuurt, voor een server die geen <code>yyyy-mm-dd</code> verwacht: <code>dd-mm-yyyy</code>, <code>mm-dd-yyyy</code> of <code>yyyy-mm-dd</code>. Zonder dit attribuut gaat de waarde zoals hij is (<code>yyyy-mm-dd</code>). <code>.value</code> blijft <code>yyyy-mm-dd</code></dd>
                    <dt>placeholder</dt>
                    <dd>Placeholder tekst voor invoerveld (default: <code>"dd-mm-yyyy"</code>)</dd>
                    <dt>small</dt>
                    <dd>Kleine variant voor filters (default: <code>false</code>)</dd>
                    <dt>Breedte</dt>
                    <dd>Het invoerveld is <code>11.5ch</code> breed (plus de binnenruimte): de hele placeholder <code>dd-mm-yyyy</code> en een volledige datum passen, ook als de site een ander lettertype of een grotere letter op het element zet. Bij 13px Trebuchet MS 93px, bij 16px 104px. <code>small</code> heeft een letter van 0,85 keer die van het veld en is daardoor ook smaller (13px: 79px, 16px: 91px).</dd>
                    <dt>disabled</dt>
                    <dd>Schakel component uit (default: <code>false</code>)</dd>
                    <dt>readonly</dt>
                    <dd>Alleen lezen modus (default: <code>false</code>)</dd>
                    <dt>required</dt>
                    <dd>Verplicht veld (default: <code>false</code>)</dd>
                    <dt>data-required="true"</dt>
                    <dd>Verplicht met de rode streep links zolang het veld leeg is, zoals bij een gewone input. De streep ligt over de linkerrand: een verplicht veld is even groot als een gewoon veld.</dd>
                </dl>
                <h4>Verkorte invoer</h4>
                <dl>
                    <dt>Dag-eerst formaten</dt>
                    <dd>Bij <code>dd-mm-yyyy</code> (default) leidt het veld de rest af: <code>5</code> wordt de 5e van deze maand, <code>0101</code> wordt 1 januari van dit jaar, <code>010126</code> en <code>01012026</code> zijn volledige datums. Een spatie telt als scheidingsteken. Bij <code>yyyy-mm-dd</code> en <code>mm-dd-yyyy</code> geldt dit niet.</dd>
                    <dt>Foutmelding</dt>
                    <dd>Een ongeldige invoer blijft in het veld staan en het veld noemt het probleem ("Ongeldige maand 13", "Ongeldige dag 31 voor maand 2", "Ongeldig jaar"), zodat de gebruiker het kan corrigeren. In een formulier komt de melding als regel in het foutvlak van de validatie (<code>form_field_melding()</code>, <code>formval_nl.js</code>) en houdt <code>form_valid()</code> het versturen tegen tot de datum klopt. Buiten een formulier: een melding van de browser die na 2,5 seconde verdwijnt.</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>open()</dt>
                    <dd>Open de kalender popup</dd>
                    <dt>close()</dt>
                    <dd>Sluit de kalender popup</dd>
                    <dt>toggle()</dt>
                    <dd>Schakel open/dicht</dd>
                </dl>
                <h4>Properties</h4>
                <dl>
                    <dt>value</dt>
                    <dd>Datumwaarde (YYYY-MM-DD)</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>change</dt>
                    <dd>Bij wijziging van datum. Detail: <code>{value}</code></dd>
                </dl>
                <h4>Opmaak</h4>
                <dl>
                    <dt>Eén stylesheet voor alle datumvelden</dt>
                    <dd>De CSS staat één keer op de pagina (<code>adoptedStyleSheets</code>, gedeeld door alle datumvelden), niet als <code>&lt;style&gt;</code> in elk veld. Een scherm met veel datum- en tijdvelden bouwt daardoor sneller op; zonder constructable stylesheets krijgt elk veld een eigen <code>&lt;style&gt;</code>.</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-dialog">
        <div class="component-header">
            <h2>lib-dialog</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Modaal dialoogvenster met grootte, sluitknop en footer</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <button class="btn btn-primary" onclick="document.getElementById('demoDialog1').open()">
        <span class="lnr lnr-frame-expand"></span> Kleine dialoog
    </button>
    <button class="btn btn-primary" onclick="document.getElementById('demoDialog2').open()">
        <span class="lnr lnr-frame-expand"></span> Medium dialoog
    </button>
    <button class="btn btn-primary" onclick="document.getElementById('demoDialog3').open()">
        <span class="lnr lnr-frame-expand"></span> Grote dialoog
    </button>
    <button class="btn btn-secondary" onclick="document.getElementById('demoDialog4').open()">
        <span class="lnr lnr-frame-expand"></span> Auto (schaalt mee)
    </button>
    <button class="btn btn-primary" onclick="document.getElementById('demoDialog5').open()">
        <span class="lnr lnr-frame-expand"></span> Maximaliseerbaar
    </button>
    <button class="btn btn-secondary" onclick="LibDialog.stackOffset = 16; LibDialog.stackOffsetX = 0; document.getElementById('demoStapel1').open()">
        <span class="lnr lnr-layers"></span> Gestapeld (alleen omlaag)
    </button>
</div>
<lib-dialog id="demoStapel1" heading="Eerste venster" size="medium" stack="true">
    <p>Open nog een venster van hetzelfde formaat: het schuift 16px omlaag (<code>stackOffset</code>; op de site een halve titelbalk), zodat je ziet dat dit venster eronder ligt.</p>
    <div slot="footer">
        <button class="btn btn-cancel" onclick="this.closest('lib-dialog').close()">Sluiten</button>
        <button class="btn btn-primary" onclick="document.getElementById('demoStapel2').open()">Nog een venster</button>
    </div>
</lib-dialog>
<lib-dialog id="demoStapel2" heading="Tweede venster" size="medium" stack="true">
    <p>16px lager dan het eerste.</p>
    <div slot="footer">
        <button class="btn btn-cancel" onclick="this.closest('lib-dialog').close()">Sluiten</button>
        <button class="btn btn-primary" onclick="document.getElementById('demoStapel3').open()">Nog een venster</button>
    </div>
</lib-dialog>
<lib-dialog id="demoStapel3" heading="Derde venster" size="medium" stack="true">
    <p>En weer 16px lager.</p>
    <div slot="footer">
        <button class="btn btn-cancel" onclick="this.closest('lib-dialog').close()">Sluiten</button>
    </div>
</lib-dialog>
<lib-dialog id="demoDialog1" heading="Kleine dialoog" size="small">
    <p>Dit is een klein dialoogvenster.</p>
    <div slot="footer">
        <button class="btn btn-cancel" onclick="this.closest('lib-dialog').close()">Annuleren</button>
        <button class="btn btn-primary" onclick="this.closest('lib-dialog').close()">OK</button>
    </div>
</lib-dialog>
<lib-dialog id="demoDialog2" heading="Medium dialoog" size="medium">
    <p>Dit is een medium dialoogvenster met meer ruimte voor inhoud.</p>
    <div slot="footer">
        <button class="btn btn-cancel" onclick="this.closest('lib-dialog').close()">Annuleren</button>
        <button class="btn btn-primary" onclick="this.closest('lib-dialog').close()">Opslaan</button>
    </div>
</lib-dialog>
<lib-dialog id="demoDialog3" heading="Grote dialoog" size="large">
    <p>Dit is een groot dialoogvenster voor complexe formulieren.</p>
    <div slot="footer">
        <button class="btn btn-cancel" onclick="this.closest('lib-dialog').close()">Annuleren</button>
        <button class="btn btn-primary" onclick="this.closest('lib-dialog').close()">Publiceren</button>
    </div>
</lib-dialog>
<lib-dialog id="demoDialog4" heading="Auto-schaling" size="auto">
    <p>Dit dialoog schaalt automatisch mee met de inhoud.</p>
    <p>Korte tekst? Kleine dialoog. Lange tekst? Grotere dialoog.</p>
    <div slot="footer">
        <button class="btn btn-cancel" onclick="this.closest('lib-dialog').close()">Sluiten</button>
        <button class="btn btn-primary" onclick="this.closest('lib-dialog').close()">OK</button>
    </div>
</lib-dialog>
<lib-dialog id="demoDialog5" heading="Maximaliseerbaar" size="large" maximizable>
    <p>Dit dialoog kan gemaximaliseerd worden via de knop in de header.</p>
    <p>Klik op het maximaliseer-icoon om het venster te vergroten naar bijna volledig scherm.</p>
    <div slot="footer">
        <button class="btn btn-cancel" onclick="this.closest('lib-dialog').close()">Sluiten</button>
        <button class="btn btn-primary" onclick="this.closest('lib-dialog').close()">OK</button>
    </div>
</lib-dialog></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>id</dt>
                    <dd>Element ID voor JavaScript referentie</dd>
                    <dt>heading</dt>
                    <dd>Titel in de header (gebruik <code>heading</code> i.p.v. <code>title</code> om tooltip te vermijden)</dd>
                    <dt>type</dt>
                    <dd>Type: <code>info</code>, <code>warning</code>, <code>danger</code>, <code>success</code> (default: geen)</dd>
                    <dt>size</dt>
                    <dd>Grootte: <code>small</code>, <code>medium</code>, <code>large</code>, <code>xlarge</code>, <code>auto</code>, <code>fullscreen</code> (default: <code>"medium"</code>). <code>xlarge</code> is een vaste 80vw bij 90vh met behoud van de footer — voor inhoud die je bekijkt in plaats van leest (een kaart, een galerij, een brede tabel). <code>fullscreen</code> gaat verder (95vw bij 95vh) maar verbergt de footer.</dd>
                    <dt>width / height</dt>
                    <dd><code>width</code> / <code>height</code>: een expliciete maat in elke CSS-lengte (<code>80%</code>, <code>900px</code>, <code>80vh</code>). Gaat vóór <code>size</code>, dat alleen een naam voor een voorinstelling is. Een <code>height</code> is een maat om te vullen, geen plafond — inhoud die zich naar zijn container schaalt (een kaart) heeft anders niets om zich naar te richten.</dd>
                    <dt>max-height</dt>
                    <dd>Alleen een plafond: de inhoud bepaalt de hoogte, daarboven scrollt hij (<code>height</code> gaat voor)</dd>
                    <dt>closable</dt>
                    <dd>Toon sluitknop. Stel in op <code>"false"</code> om te verbergen (default: <code>true</code>)</dd>
                    <dt>no-maximize</dt>
                    <dd>Verberg de maximaliseerknop. Standaard is de knop zichtbaar (default: <code>false</code>)</dd>
                    <dt>maximized</dt>
                    <dd>Staat de dialoog gemaximaliseerd. Wordt gezet en verwijderd door <code>maximize()</code> / <code>restore()</code> en de maximaliseerknop; zet het zelf om de dialoog meteen groot te openen. Werkt niet samen met <code>no-maximize</code>.</dd>
                    <dt>stack</dt>
                    <dd><code>"true"</code> of <code>"false"</code>: voor dit dialoog de stapelweergave aan of uit, ongeacht <code>LibDialog.stack</code>.</dd>
                </dl>
                <h4>Stapelen</h4>
                <dl>
                    <dt>LibDialog.stack</dt>
                    <dd><code>true</code> laat een dialoog dat boven een ander dialoog opent zien dat er een dialoog onder ligt: per niveau schuift het <code>LibDialog.stackOffset</code> pixels (default 24) naar rechts en omlaag, zodat de rand en titelbalk van het dialoog eronder zichtbaar blijven, en de achtergrond is lichter zodat de dialogen eronder gedimd worden in plaats van zwart. Default <code>false</code>: dan ligt een nieuw dialoog gewoon midden op het scherm. Zet het één keer voor de hele site, bijvoorbeeld in je eigen script: <code>LibDialog.stack = true;</code></dd>
                    <dt>LibDialog.stackOffsetX</dt>
                    <dd>De stap naar rechts per niveau, apart van de stap omlaag (<code>stackOffset</code>). Default <code>null</code>: even ver als omlaag. Recht omlaag met een halve titelbalk (bij een titelbalk van 32px): <code>LibDialog.stackOffset = 16; LibDialog.stackOffsetX = 0;</code></dd>
                    <dt>Escape, Enter, klik ernaast</dt>
                    <dd>Werken altijd alleen op het bovenste dialoog, met of zonder stapelen. Sluit je een dialoog midden in de stapel, dan schuiven de andere dialogen mee op.</dd>
                </dl>
                <h4>Slots</h4>
                <dl>
                    <dt>(default)</dt>
                    <dd>Inhoud van het dialoog</dd>
                    <dt>footer</dt>
                    <dd>Footer met knoppen</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>open()</dt>
                    <dd>Open het dialoog. Retourneert <code>Promise</code></dd>
                    <dt>close(confirmed)</dt>
                    <dd>Sluit het dialoog. <code>confirmed</code> = true/false</dd>
                    <dt>maximize()</dt>
                    <dd>Maximaliseer het dialoog (niet beschikbaar met <code>no-maximize</code>)</dd>
                    <dt>restore()</dt>
                    <dd>Herstel het dialoog naar originele grootte</dd>
                </dl>
                <h4>Statische methodes</h4>
                <dl>
                    <dt>LibDialog.alert(message, options)</dt>
                    <dd>Toon melding. Retourneert <code>Promise&lt;void&gt;</code></dd>
                    <dt>LibDialog.confirm(message, options)</dt>
                    <dd>Bevestigingsdialoog. Retourneert <code>Promise&lt;boolean&gt;</code></dd>
                    <dt>LibDialog.prompt(message, options)</dt>
                    <dd>Invoerdialoog. Retourneert <code>Promise&lt;string|null&gt;</code></dd>
                </dl>
                <h4>Properties</h4>
                <dl>
                    <dt>isOpen</dt>
                    <dd>Of het dialoog open is (boolean)</dd>
                    <dt>isClosable</dt>
                    <dd>Of het dialoog sluitbaar is (boolean)</dd>
                    <dt>isMaximized</dt>
                    <dd>Of het dialoog gemaximaliseerd is (boolean)</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>dialog-open</dt>
                    <dd>Bij openen</dd>
                    <dt>dialog-close</dt>
                    <dd>Bij sluiten. Detail: <code>{confirmed}</code></dd>
                </dl>
                <h4>Toetsen</h4>
                <dl>
                    <dt>Escape</dt>
                    <dd>Sluit (niet bevestigd), behalve met <code>closable="false"</code></dd>
                    <dt>Enter</dt>
                    <dd>Bevestigt en sluit. Staat de focus in een <code>&lt;form&gt;</code> in het venster, dan verstuurt Enter dat formulier (validatie en submit-handler lopen, het venster blijft open tot de handler het sluit). Een Enter die een control zelf afhandelt (een keuze in <code>lib-combo</code>, een textarea, een knop) doet niets met het venster.</dd>
                </dl>
            </div>
        </div>
    </section>

    <!-- lib-uploader -->
    <section class="component-section" id="lib-uploader">
        <div class="component-header">
            <h2>lib-uploader</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Bestanden plaatsen in de standaardopmaak (lichtpaars, dropzone, bestandsnaam als link). Voor nieuwe schermen; met chunk-size gaat een groot bestand in delen naar de server.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><p><span class="storybook__strong">Standaard</span></p>
<input type="hidden" id="demo-uploader-field" value="">
<lib-uploader field="demo-uploader-field" path="uploads/" extensions="pdf,doc,docx" max-size="10485760" button-text="Selecteer bestand (max. 10 MB)"></lib-uploader>

<p style="margin-top: 20px"><span class="storybook__strong">Meerdere bestanden, te verwijderen</span></p>
<input type="hidden" id="demo-uploader-multi" value="">
<lib-uploader field="demo-uploader-multi" path="uploads/" extensions="pdf,jpg,jpeg,png" multiple removable></lib-uploader>

<p style="margin-top: 20px"><span class="storybook__strong">Uitgeschakeld</span></p>
<lib-uploader disabled button-text="Plaats bestand"></lib-uploader></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>field</dt>
                    <dd>ID van het verborgen invoerveld voor de bestandsnaam</dd>
                    <dt>endpoint</dt>
                    <dd>Adres van de upload-handler (standaard <code>upload_handler.php</code>); het antwoord is JSON <code>{success, filename, error}</code></dd>
                    <dt>path, path-extra</dt>
                    <dd>Map op de server en voorvoegsel voor de bestandsnaam</dd>
                    <dt>extensions</dt>
                    <dd>Toegestane extensies (standaard <code>pdf,doc,docx,rtf,jpg,jpeg</code>)</dd>
                    <dt>max-size</dt>
                    <dd>Maximale grootte in bytes (standaard 10 MB)</dd>
                    <dt>chunk-size</dt>
                    <dd>Bytes per deel: een groter bestand gaat in delen achter elkaar, met <code>qquuid</code>, <code>qqpartindex</code>, <code>qqtotalparts</code>, <code>qqfilename</code> en <code>qqtotalfilesize</code> (het protocol van FineUploader). De server moet de delen samenvoegen; zie <code>mod/scorm/admin/upload.php</code> in mijnRINO.</dd>
                    <dt>button-text, drop-text, type-error</dt>
                    <dd>Eigen teksten</dd>
                    <dt>multiple, removable, disabled</dt>
                    <dd>Meerdere bestanden, een kruisje per bestand, geen upload</dd>
                    <dt>link-base, show-link</dt>
                    <dd>Waar een geplaatst bestand te openen is (standaard <code>path</code>); <code>show-link="false"</code> toont de naam als tekst, zonder link</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>reset()</dt>
                    <dd>Lijst en veld leegmaken</dd>
                    <dt>toon(waarde, href)</dt>
                    <dd>Een bestand tonen dat al geplaatst is (bij het openen van een formulier): <code>waarde</code> zoals in het veld (met <code>path-extra</code>), <code>href</code> optioneel (standaard <code>link-base</code> + waarde). Staat het er al, dan gebeurt er niets.</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>upload-start</dt>
                    <dd><code>detail: { fileName }</code></dd>
                    <dt>upload-complete</dt>
                    <dd><code>detail: { filename, originalName, path, antwoord }</code></dd>
                    <dt>upload-error</dt>
                    <dd><code>detail: { error, fileName }</code></dd>
                    <dt>upload-remove</dt>
                    <dd><code>detail: { filename }</code>, na een klik op het kruisje (<code>removable</code>)</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-field">
        <div class="component-header">
            <h2>lib-field</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Material-style tekstveld met floating label.  Het label staat in het veld als het leeg is en zweeft omhoog zodra het focus krijgt of inhoud heeft.  Wikkelt een echte &lt;input&gt; / &lt;textarea&gt; zodat formulierlogica, autofill en validatie native blijven.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div style="max-width:32rem;">
    <lib-field label="Naam"></lib-field>
    <lib-field label="E-mailadres" type="email" autocomplete="email" required></lib-field>
    <lib-field label="Wachtwoord" type="password" minlength="12" helper="Minimaal 12 tekens"></lib-field>
    <lib-field label="Telefoon" type="tel" inputmode="tel" autocomplete="tel"></lib-field>
    <lib-field label="Land" value="Nederland" readonly></lib-field>
    <lib-field label="Aantal" type="number" min="1" max="50" value="4"></lib-field>
    <lib-field label="Bio" multiline rows="4" maxlength="500" helper="Vertel iets over jezelf — max 500 tekens"></lib-field>
    <lib-field label="Disabled veld" value="Niet bewerkbaar" disabled></lib-field>
    <lib-field label="Met fout" value="ongeldig@@@" type="email" error="Vul een geldig e-mailadres in"></lib-field>
</div>

<p><span class="storybook__strong">Om een bestaande control</span>: select, lib-combo, input, textarea (Controleren draait form_valid)</p>
<form onsubmit="form_valid(this); return false;" style="max-width:32rem;">
    <lib-field label="Database"><select name="database"><option value="1">data</option><option value="2">users</option></select></lib-field>
    <lib-field label="Tabel" helper="Doorzoekbaar: typ een deel van de naam">
        <lib-combo name="tabel" placeholder="Kies een tabel" required>
            <option value="tblAfspraak">tblAfspraak</option>
            <option value="tblDeelname">tblDeelname</option>
            <option value="tblOpleidingen">tblOpleidingen</option>
        </lib-combo>
    </lib-field>
    <lib-field label="Formuliernaam"><input type="text" name="formulier" data-required="J"></lib-field>
    <lib-field label="SQL">&lt;textarea name="sql" rows="3"&gt;SELECT * FROM tblAfspraak&lt;/textarea&gt;</lib-field>
    <button class="btn btn-primary">Controleren</button>
</form></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>label</dt>
                    <dd>Floating label tekst (verplicht)</dd>
                    <dt>name, type, value</dt>
                    <dd>Standaard form-attributen.  Worden doorgegeven aan het interne &lt;input&gt; / &lt;textarea&gt;.</dd>
                    <dt>helper</dt>
                    <dd>Hint-tekst onder het veld</dd>
                    <dt>error</dt>
                    <dd>Foutmelding onder het veld; veld kleurt rood en krijgt class <code>has-error</code></dd>
                    <dt>multiline</dt>
                    <dd>Boolean — schakelt naar &lt;textarea&gt;.  Combineer met <code>rows</code></dd>
                    <dt>Om een bestaande control</dt>
                    <dd>Staat er een <code>&lt;select&gt;</code>, <code>&lt;lib-combo&gt;</code>, <code>&lt;input&gt;</code> of <code>&lt;textarea&gt;</code> in de lib-field, dan maakt hij geen eigen veld maar zet hij zijn box, label, helper en error om die control. De control houdt zijn id, naam, waarde, events en formuliergedrag; het label wordt een <code>&lt;label for&gt;</code>, dus <code>form_valid()</code> noemt het veld bij die naam. Bij een keuze (select, lib-combo) staat het label altijd klein op de rand: daar staat altijd iets in het veld.</dd>
                    <dt>placeholder</dt>
                    <dd>Optioneel.  Meestal niet nodig — de label fungeert als placeholder als het veld leeg en niet-gefocused is</dd>
                    <dt>required, disabled, readonly, autofocus</dt>
                    <dd>Standaard input attributen</dd>
                    <dt>minlength, maxlength, min, max, step, pattern</dt>
                    <dd>Validatie-attributen — door HTML native afgehandeld</dd>
                    <dt>autocomplete, inputmode</dt>
                    <dd>Autofill / mobiele toetsenbord-hints</dd>
                </dl>
                <h4>CSS variabelen</h4>
                <dl>
                    <dt>--lib-field-border / --lib-field-focus / --lib-field-focus-ring</dt>
                    <dd>Rand-, focus- en focus-ring kleuren</dd>
                    <dt>--lib-field-label / --lib-field-label-bg</dt>
                    <dd>Label kleur en achtergrond (achtergrond moet matchen met de pagina-achtergrond zodat de label "in" de rand zit)</dd>
                    <dt>--lib-field-helper / --lib-field-error</dt>
                    <dd>Hint- en fout-tekst kleuren</dd>
                    <dt>--lib-field-readonly-bg / --lib-field-readonly-color</dt>
                    <dd>Disabled / readonly stijl</dd>
                </dl>
                <h4>Notities</h4>
                <dl>
                    <dt>CSS-only floating label</dt>
                    <dd>Werkt via <code>:placeholder-shown</code>.  We zetten standaard een spatie als placeholder zodat het selectorgedrag matcht.</dd>
                    <dt>Native input</dt>
                    <dd>Geen Shadow DOM — autofill, password managers, screen readers en form submit werken zoals altijd.</dd>
                    <dt>Properties</dt>
                    <dd><code>field.value</code>, <code>field.name</code>, <code>field.focus()</code>, <code>field.blur()</code>, <code>field.select()</code></dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-gauge">
        <div class="component-header">
            <h2>lib-gauge</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Ratio/percentage gauge bar voor het vergelijken van twee waarden</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">Auto kleur (bestandsgrootte):</span>
</div>
<div style="display:flex;gap:24px;flex-wrap:wrap;margin-bottom:16px;">
    <lib-gauge value="20000" max="50000" format="size" label="WebP" min-width="150"></lib-gauge>
    <lib-gauge value="42000" max="50000" format="size" label="WebP" min-width="150"></lib-gauge>
    <lib-gauge value="60000" max="50000" format="size" label="WebP" min-width="150"></lib-gauge>
</div>

<div class="demo-row">
    <span class="demo-label">Vaste kleuren:</span>
</div>
<div style="display:flex;gap:24px;flex-wrap:wrap;margin-bottom:16px;">
    <lib-gauge value="30" max="100" type="info" format="raw" label="30/100" min-width="120"></lib-gauge>
    <lib-gauge value="25" max="100" type="success" format="raw" label="25/100" min-width="120"></lib-gauge>
    <lib-gauge value="70" max="100" type="warning" format="raw" label="70/100" min-width="120"></lib-gauge>
    <lib-gauge value="95" max="100" type="error" format="raw" label="95/100" min-width="120"></lib-gauge>
</div>

<div class="demo-row">
    <span class="demo-label">Zonder balk:</span>
</div>
<lib-gauge value="15000" max="50000" format="size" label="WebP" show-bar="false" min-width="150"></lib-gauge>

<div class="demo-row" style="margin-top:16px;">
    <span class="demo-label">Breed (tabel stijl):</span>
</div>
<div style="max-width:300px;">
    <lib-gauge value="12500" max="75000" format="size" min-width="200"></lib-gauge>
</div>

<div class="demo-row" style="margin-top:16px;">
    <span class="demo-label">Groot (voortgang):</span>
</div>
<div style="max-width:500px;display:flex;flex-direction:column;gap:12px;">
    <lib-gauge value="37" max="403" size="lg" type="info" format="raw" label="37 / 403 endpoints" min-width="300"></lib-gauge>
    <lib-gauge value="350" max="403" size="lg" type="success" format="raw" label="350 / 403 geconverteerd" min-width="300"></lib-gauge>
    <lib-gauge value="8" max="403" size="lg" type="error" format="raw" label="8 / 403 fouten" min-width="300"></lib-gauge>
</div>

<p><span class="storybook__strong">Methodes</span></p>
<div class="demo-row">
    <span class="demo-label">update() demo:</span>
    <lib-gauge id="gaugeMethods" value="30" max="100" type="info" format="raw" label="Voortgang" min-width="200"></lib-gauge>
</div>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#gaugeMethods').update(25, 100)">update(25, 100)</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#gaugeMethods').update(50, 100)">update(50, 100)</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#gaugeMethods').update(75, 100)">update(75, 100)</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#gaugeMethods').update(100, 100)">update(100, 100)</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>value</dt>
                    <dd>Huidige waarde (teller)</dd>
                    <dt>max</dt>
                    <dd>Referentiewaarde (noemer)</dd>
                    <dt>type</dt>
                    <dd>auto | info | success | warning | error (default: auto)</dd>
                    <dt>size</dt>
                    <dd>sm | lg (default: sm) — sm: compact 6px balk, lg: grote 20px balk</dd>
                    <dt>format</dt>
                    <dd>percent | size | raw (default: percent)</dd>
                    <dt>label</dt>
                    <dd>Label links naast de waarde</dd>
                    <dt>show-bar</dt>
                    <dd>Toon de balk (default: true)</dd>
                    <dt>show-pct</dt>
                    <dd>Toon het percentage rechts; <code>"false"</code> verbergt het (default: true)</dd>
                    <dt>min-width</dt>
                    <dd>Minimale breedte in px (default: 100)</dd>
                </dl>
                <h4>Properties</h4>
                <dl>
                    <dt>ratio</dt>
                    <dd>(readonly) value / max</dd>
                    <dt>percentage</dt>
                    <dd>(readonly) besparingspercentage</dd>
                </dl>
                <h4>Methoden</h4>
                <dl>
                    <dt>update(value, max)</dt>
                    <dd>Waarden programmatisch bijwerken</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-histogram">
        <div class="component-header">
            <h2>lib-histogram</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Histogram voor frequentieverdelingen</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">Frequentiemodus:</span>
</div>
<lib-histogram
    data="3,4,5,4,3,4,5,5,4,3,2,4,5,4,3"
    min-value="1"
    max-value="5"
    show-stats="right"
    labels="Slecht,Matig,Voldoende,Goed,Uitstekend"
    style="height: 180px;">
</lib-histogram>

<div class="demo-row" style="margin-top: 20px;">
    <span class="demo-label">Waardenmodus:</span>
</div>
<lib-histogram
    mode="values"
    data="120,150,130,140,125,135,145,128,132,138"
    show-stats="bottom"
    unit="ms"
    title="Responstijden"
    style="height: 180px;">
</lib-histogram>

<p><span class="storybook__strong">Methodes</span></p>
<lib-histogram id="histMethods"
    data="3,4,5,4,3,4,5,5,4,3"
    min-value="1"
    max-value="5"
    show-stats="right"
    labels="Slecht,Matig,Voldoende,Goed,Uitstekend"
    style="height: 180px;">
</lib-histogram>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap; margin-top: 10px;">
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#histMethods').setData([1,2,3,4,5,5,4,3,2,1,3,4,5,3,4], {minValue:1, maxValue:5, labels:'Slecht,Matig,Voldoende,Goed,Uitstekend'})">setData(nieuw)</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#histMethods').setData([2,3,3,4,4,4,5,5,5,5], {minValue:1, maxValue:5})">setData(hoog)</button>
    <button class="btn btn-cancel" onclick="var h=this.closest('.playground-preview').querySelector('#histMethods'); libAlert('data: '+JSON.stringify(h.getData()))">getData()</button>
    <button class="btn btn-cancel" onclick="var h=this.closest('.playground-preview').querySelector('#histMethods'); libAlert(JSON.stringify(h.getStats(), null, 2))">getStats()</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>mode</dt>
                    <dd>frequency | values (default: frequency)</dd>
                    <dt>data</dt>
                    <dd>Komma-gescheiden waarden (verplicht)</dd>
                    <dt>min-value</dt>
                    <dd>Minimum waarde op x-as (default: 1)</dd>
                    <dt>max-value</dt>
                    <dd>Maximum waarde op x-as (default: 5)</dd>
                    <dt>height</dt>
                    <dd>Hoogte in pixels (default: 140)</dd>
                    <dt>show-stats</dt>
                    <dd>right | bottom | none (default: right)</dd>
                    <dt>labels</dt>
                    <dd>Komma-gescheiden labels per staaf</dd>
                    <dt>colors</dt>
                    <dd>Komma-gescheiden kleuren per staaf (<code>success</code>, <code>error</code>, <code>warning</code> of hex)</dd>
                    <dt>bar-color</dt>
                    <dd>Standaard staafkleur (default: var(--color-primary))</dd>
                    <dt>bar-hover-color</dt>
                    <dd>Hover kleur (default: var(--color-primary-dark))</dd>
                    <dt>title</dt>
                    <dd>Grafiek titel</dd>
                    <dt>unit</dt>
                    <dd>Eenheid suffix (bijv. "ms", "%")</dd>
                    <dt>nvt-value</dt>
                    <dd>Waarde voor "niet van toepassing" (default: 0)</dd>
                    <dt>show-average-line</dt>
                    <dd>Toon gemiddelde lijn (default: true)</dd>
                    <dt>show-labels</dt>
                    <dd>Toon labels onder staven (default: true)</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>setData(values, options)</dt>
                    <dd>Stel data in. <code>values</code>: array van getallen. <code>options</code>: <code>{mode, minValue, maxValue, labels, colors, showStats, title, unit}</code></dd>
                    <dt>getData()</dt>
                    <dd>Geeft array van huidige waarden</dd>
                    <dt>getStats()</dt>
                    <dd>Geeft statistieken (excl. nvt-waarden)</dd>
                    <dt>calculateStats(values)</dt>
                    <dd>Bereken: <code>{count, mean, deviation, modus, modusCount, min, max}</code></dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-statusbars">
        <div class="component-header">
            <h2>lib-statusbars</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Gestapelde horizontale statusbalken: één rij per categorie, gekleurde segmenten per toestand — de grafiek achter site-eigen dashboardkaarten</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">Declaratief (data-attribuut):</span>
</div>
<div style="max-width:560px;">
    <lib-statusbars title="Casa pijplijn" data='{
        "rows": [
            { "label": "Huizen", "segments": [
                { "label": "actief", "value": 348, "kind": "success" },
                { "label": "verkocht", "value": 15, "kind": "info" },
                { "label": "verborgen", "value": 3130, "kind": "muted" } ] },
            { "label": "Foto&apos;s", "segments": [
                { "label": "lokaal", "value": 3200, "kind": "success" },
                { "label": "te doen", "value": 640, "kind": "warning" },
                { "label": "dood", "value": 12, "kind": "error" } ] },
            { "label": "Vertalingen", "segments": [
                { "label": "vertaald", "value": 2100, "kind": "success" },
                { "label": "te doen", "value": 1400, "kind": "warning" } ] }
        ],
        "legend": true
    }'></lib-statusbars>
</div>

<div class="demo-row">
    <span class="demo-label">Meter (max en text per rij, note eronder): normaal, traag, overbelast</span>
</div>
<div style="max-width:560px;">
    <lib-statusbars data='{"rows":[{"label":"Normaal","max":2000,"text":"120 ms","segments":[{"label":"Normaal","value":120,"kind":"success"}]}],"legend":false,"note":"Drempel 1000 ms"}'></lib-statusbars>
    <lib-statusbars data='{"rows":[{"label":"Traag","max":2000,"text":"1300 ms","segments":[{"label":"Traag","value":1300,"kind":"warning"}]}],"legend":false}'></lib-statusbars>
    <lib-statusbars data='{"rows":[{"label":"Overbelast","max":2000,"text":"2600 ms","segments":[{"label":"Overbelast","value":2600,"kind":"error"}]}],"legend":false,"note":"Drempel 1000 ms, overbelast sinds 14:05"}'></lib-statusbars>
</div>

<p><span class="storybook__strong">Methodes</span></p>
<div class="demo-row">
    <span class="demo-label">update() demo:</span>
</div>
<div style="max-width:560px;">
    <lib-statusbars id="statusbarsMethods" data='{"rows":[{"label":"Wachtrij","segments":[{"label":"te doen","value":100,"kind":"warning"}]}]}'></lib-statusbars>
</div>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#statusbarsMethods').update({rows:[{label:'Wachtrij',segments:[{label:'klaar',value:80,kind:'success'},{label:'te doen',value:20,kind:'warning'}]}]})">update() — 80 klaar</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#statusbarsMethods').update({rows:[{label:'Wachtrij',segments:[{label:'klaar',value:100,kind:'success'}]}]})">update() — alles klaar</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#statusbarsMethods').update({rows:[]})">update() — leeg</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>data</dt>
                    <dd>JSON: <code>{rows:[{label, link?, max?, text?, segments:[{label, value, kind}]}], legend?, note?}</code>. <code>max</code>: de schaal van de balk (een meter: de segmenten vullen value/max, de rest blijft leeg); <code>text</code>: rechts in plaats van het totaal; <code>note</code>: een korte regel onder de rijen</dd>
                    <dt>bar-height</dt>
                    <dd>Balkhoogte in px (default: 18)</dd>
                    <dt>show-legend</dt>
                    <dd>Toon de gededupliceerde legenda (default: true; <code>data.legend</code> wint)</dd>
                    <dt>show-totals</dt>
                    <dd>Toon het rijtotaal rechts (default: true)</dd>
                    <dt>title</dt>
                    <dd>Titel boven de rijen (optioneel)</dd>
                </dl>
                <h4>Properties</h4>
                <dl>
                    <dt>data</dt>
                    <dd>get/set van het data-object — de programmatische route, zonder JSON-escaping in attributen</dd>
                </dl>
                <h4>Methoden</h4>
                <dl>
                    <dt>update(data)</dt>
                    <dd>Vervang het data-object en render opnieuw</dd>
                </dl>
                <h4>Kinds</h4>
                <dl>
                    <dt>success | info | warning | error | muted</dt>
                    <dd>→ <code>var(--color-*)</code>; onbekende kind valt terug op muted. Onbekende sleutels in de payload worden genegeerd — dat is het compatibiliteitscontract.</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-label">
        <div class="component-header">
            <h2>lib-label</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Pure CSS label/badge voor status en categorieën. Bewust geen JavaScript-component: een custom element wordt opgebouwd voordat zijn tekst is ingelezen, zodat de inhoud op dat moment nog ontbreekt. Puur CSS heeft dat probleem niet.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">Types:</span>
    <lib-label type="information">Informatie</lib-label>
    <lib-label type="success">Succes</lib-label>
    <lib-label type="warning">Waarschuwing</lib-label>
    <lib-label type="error">Fout</lib-label>
</div>
<div class="demo-row">
    <span class="demo-label">Formaten:</span>
    <lib-label type="information" size="small">Klein</lib-label>
    <lib-label type="information" size="normal">Normaal</lib-label>
    <lib-label type="information" size="large">Groot</lib-label>
</div>
<div class="demo-row">
    <span class="demo-label">Met icoon:</span>
    <lib-label type="warning"><span class="lnr lnr-lock"></span> Alleen lezen</lib-label>
    <lib-label type="success"><span class="lnr lnr-checkmark-circle"></span> Actief</lib-label>
    <lib-label type="error"><span class="lnr lnr-cross-circle"></span> Geblokkeerd</lib-label>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>type</dt>
                    <dd><code>information</code>, <code>success</code>, <code>warning</code>, <code>error</code> (default: geen, neutrale stijl)</dd>
                    <dt>size</dt>
                    <dd><code>small</code> (10px, 2px 8px), <code>normal</code> (12px, 4px 12px), <code>large</code> (14px, 6px 16px, vet) (default: <code>"normal"</code>)</dd>
                </dl>
                <h4>CSS variabelen</h4>
                <dl>
                    <dt>--label-info-bg / --label-info-text</dt>
                    <dd>Overschrijf informatie kleuren</dd>
                    <dt>--label-success-bg / --label-success-text</dt>
                    <dd>Overschrijf succes kleuren</dd>
                    <dt>--label-warning-bg / --label-warning-text</dt>
                    <dd>Overschrijf waarschuwing kleuren</dd>
                    <dt>--label-error-bg / --label-error-text</dt>
                    <dd>Overschrijf fout kleuren</dd>
                </dl>
                <h4>Notities</h4>
                <dl>
                    <dt>Pure CSS</dt>
                    <dd>Geen JavaScript nodig. Verbergt zichzelf als leeg (<code>:empty { display: none }</code>)</dd>
                    <dt>Iconen</dt>
                    <dd>Voeg <code>&lt;span class="lnr lnr-*"&gt;</code> toe als child, kleur wordt automatisch overgenomen</dd>
                    <dt>Achtergrond</dt>
                    <dd>Gradient (135deg), kleur aanpasbaar via CSS variabelen</dd>
                    <dt>Alternatief</dt>
                    <dd>Type kan ook als class: <code>&lt;lib-label class="success"&gt;</code></dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-loader">
        <div class="component-header">
            <h2>lib-loader</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Laadspinner met vertraagde weergave</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">Standaard:</span>
    <button class="btn btn-secondary" onclick="showLoader('loaderDefault')">Toon loader</button>
    <lib-loader id="loaderDefault" text="Laden..."></lib-loader>
</div>
<div class="demo-row">
    <span class="demo-label">Klein:</span>
    <button class="btn btn-secondary" onclick="showLoader('loaderSmall')">Toon loader</button>
    <lib-loader id="loaderSmall" size="small"></lib-loader>
</div>

<p><span class="storybook__strong">Methodes</span></p>
<div class="demo-row">
    <span class="demo-label">Methode demo:</span>
    <lib-loader id="loaderMethods" text="Bezig..."></lib-loader>
</div>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#loaderMethods').show()">show()</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#loaderMethods').showImmediately()">showImmediately()</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#loaderMethods').hide()">hide()</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>active</dt>
                    <dd>Toon de loader (aanwezigheid = actief)</dd>
                    <dt>delay</dt>
                    <dd>Wachttijd in ms voordat loader verschijnt (default: 500)</dd>
                    <dt>size</dt>
                    <dd>small | medium | large (default: medium)</dd>
                    <dt>text</dt>
                    <dd>Optionele tekst onder de spinner</dd>
                    <dt>overlay</dt>
                    <dd>Toon als volledige overlay</dd>
                </dl>
                <h4>Methoden</h4>
                <dl>
                    <dt>show()</dt>
                    <dd>Start tonen (met delay)</dd>
                    <dt>hide()</dt>
                    <dd>Verberg direct</dd>
                    <dt>showImmediately()</dt>
                    <dd>Toon zonder delay</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>show</dt>
                    <dd>Bij tonen van loader</dd>
                    <dt>hide</dt>
                    <dd>Bij verbergen van loader</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-message">
        <div class="component-header">
            <h2>lib-message</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Inline berichten voor status, waarschuwingen en fouten</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><lib-message type="info">Dit is een informatief bericht.</lib-message>
<lib-message type="success">Actie succesvol uitgevoerd!</lib-message>
<lib-message type="warning" closable>Let op: deze actie kan niet ongedaan worden gemaakt.</lib-message>
<lib-message type="error" closable>Er is een fout opgetreden bij het opslaan.</lib-message>
<lib-message type="validation" closable>Vul alle verplichte velden in: Opleidingsmedewerker, Manager</lib-message>

<p><span class="storybook__strong">Methodes</span></p>
<lib-message id="msgDemo" type="info" closable>Dit bericht kan gesloten en weer getoond worden.</lib-message>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap; margin-top: 10px;">
    <!-- close() haalt het bericht uit de DOM; show() hoort bij een met `hidden` verborgen bericht.
         Na close() is er dus niets meer om te tonen: de knop maakt het bericht dan opnieuw aan,
         anders viel hij om met "Cannot read properties of null (reading 'show')". -->
    <button class="btn btn-secondary" onclick="var p=this.closest('.playground-preview'), m=p.querySelector('#msgDemo'); if(!m){ m=document.createElement('lib-message'); m.id='msgDemo'; m.setAttribute('type','info'); m.setAttribute('closable',''); m.textContent='Dit bericht kan gesloten en weer getoond worden.'; this.parentNode.before(m); } m.show()">show()</button>
    <button class="btn btn-secondary" onclick="var m=this.closest('.playground-preview').querySelector('#msgDemo'); if(m){ m.close(); } else { libToast.info('Al gesloten: close() heeft het bericht uit de DOM gehaald'); }">close()</button>
    <button class="btn btn-secondary" onclick="var m=this.closest('.playground-preview').querySelector('#msgDemo'); if(m){ m.hidden=true; } else { libToast.info('Al gesloten'); }">hidden = true</button>
</div>

<p><span class="storybook__strong">JavaScript API</span></p>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="if(typeof libMessage!=='undefined') libMessage.info('Info bericht via JavaScript API'); else libToast.info('libMessage niet beschikbaar')">libMessage.info()</button>
    <button class="btn btn-secondary" onclick="if(typeof libMessage!=='undefined') libMessage.success('Succes bericht via API'); else libToast.success('libMessage niet beschikbaar')">libMessage.success()</button>
    <button class="btn btn-secondary" onclick="if(typeof libMessage!=='undefined') libMessage.error('Fout bericht via API'); else libToast.error('libMessage niet beschikbaar')">libMessage.error()</button>
    <button class="btn btn-secondary" onclick="if(typeof libMessage!=='undefined') libMessage.validation('Vul alle verplichte velden in: Naam'); else libToast.validation('libMessage niet beschikbaar')">libMessage.validation()</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>type</dt>
                    <dd>Type: <code>info</code>, <code>success</code>, <code>warning</code>, <code>error</code>, <code>validation</code> (default: <code>"info"</code>). <code>validation</code> is neutraal met een formulier-icoon: de invoer vraagt aandacht, er ging niets mis</dd>
                    <dt>closable</dt>
                    <dd>Toon sluitknop (default: <code>false</code>)</dd>
                    <dt>auto-dismiss</dt>
                    <dd>Auto-sluiten na X ms, bijv. <code>"5000"</code> (default: geen)</dd>
                    <dt>icon</dt>
                    <dd>Toon icoon (default: <code>true</code>)</dd>
                    <dt>compact</dt>
                    <dd>Compacte styling (default: <code>false</code>)</dd>
                    <dt>details</dt>
                    <dd>Technische details, inklapbaar (default: geen)</dd>
                    <dt>static</dt>
                    <dd>De server schrijft de opmaak al (<code>div.lib-message</code> met icoon, inhoud en acties), zodat er niets verspringt; het component bouwt niets. Een <code>button.lib-message__close</code> in die acties sluit het bericht</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>close()</dt>
                    <dd>Sluit het bericht en haalt het uit de DOM (na de animatie; event <code>lib-message-close</code>)</dd>
                    <dt>show(tekst?, type?)</dt>
                    <dd>Toon een met <code>hidden</code> verborgen bericht; met argumenten ook nieuwe tekst en type. Na <code>close()</code> is er niets meer om te tonen</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>lib-message-close</dt>
                    <dd>Bij sluiten van bericht</dd>
                </dl>
                <h4>JavaScript API</h4>
                <dl>
                    <dt>libMessage.info(msg)</dt>
                    <dd>Creëer info bericht</dd>
                    <dt>libMessage.success(msg)</dt>
                    <dd>Creëer succes bericht</dd>
                    <dt>libMessage.error(msg)</dt>
                    <dd>Creëer fout bericht</dd>
                    <dt>libMessage.validation(msg)</dt>
                    <dd>Creëer validatiebericht (neutraal, formulier-icoon)</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-password-strength">
        <div class="component-header">
            <h2>lib-password-strength</h2>
            <span class="tag lib">library</span>
            <p class="component-description">De sterkte van een nieuw wachtwoord, onder het veld: een balk van vier stukken en de sterkte (zwak, matig, sterk, zeer sterk). Onder het minimum kan het formulier niet versturen: <code>form_valid()</code> meldt het in het foutvlak, zonder formval houdt de browser het tegen. De server controleert hetzelfde met <code>App\Library\WachtwoordSterkte</code>; het minimum is de instelling <span class="storybook__em">Minimale sterkte wachtwoord</span> (standaard matig).</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><form onsubmit="if (form_valid(this)) { libToast.success('Sterk genoeg'); } return false">
    <div class="demo-row">
        <label class="demo-label" for="pw1">Nieuw wachtwoord (minimaal matig):</label>
        <div>
            <input type="password" id="pw1" name="pw1" data-required="Y" data-label="Nieuw wachtwoord" autocomplete="new-password">
            <lib-password-strength for="pw1" min="medium"></lib-password-strength>
        </div>
    </div>
    <div class="demo-row"><button type="submit" class="btn btn-primary">Wachtwoord instellen</button></div>
</form>

<div class="demo-row">
    <label class="demo-label" for="pw2">Minimaal sterk:</label>
    <div>
        <input type="password" id="pw2" name="pw2" autocomplete="new-password" value="kat8hond">
        <lib-password-strength for="pw2" min="strong"></lib-password-strength>
    </div>
</div>
<div class="demo-row">
    <label class="demo-label" for="pw3">Zonder eis (alleen tonen):</label>
    <div>
        <input type="password" id="pw3" name="pw3" autocomplete="new-password" value="Zb7!kq9xMw2#">
        <lib-password-strength for="pw3" min="weak"></lib-password-strength>
    </div>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>for</dt>
                    <dd>Het id van het wachtwoordveld. De component zet daarop <code>data-validation-type="password"</code> en <code>data-password-min</code>.</dd>
                    <dt>min</dt>
                    <dd><code>weak</code> (geen eis), <code>medium</code> (standaard), <code>strong</code> of <code>very-strong</code>; een onbekende waarde telt als medium.</dd>
                </dl>
                <h4>Sterkte</h4>
                <dl>
                    <dt>Zwak</dt>
                    <dd>Korter dan 8 tekens, alles hetzelfde of een reeks (12345678, abcdefgh), een bekend woord (wachtwoord, welkom, qwerty …, ook met cijfers erachter), of 8 tot 11 tekens van één soort.</dd>
                    <dt>Matig</dt>
                    <dd>Minstens 8 tekens met twee soorten (kleine letters, hoofdletters, cijfers, leestekens), of minstens 12 tekens.</dd>
                    <dt>Sterk</dt>
                    <dd>10 tekens met drie soorten, 14 met twee, of 16 tekens.</dd>
                    <dt>Zeer sterk</dt>
                    <dd>16 tekens met drie soorten, 12 met alle vier, of 20 tekens.</dd>
                </dl>
                <h4>Statische methoden</h4>
                <dl>
                    <dt>LibPasswordStrength.niveau(wachtwoord)</dt>
                    <dd>weak, medium, strong of very-strong; gelijk aan <code>WachtwoordSterkte::niveau()</code> (PHP), bewaakt met dezelfde voorbeelden.</dd>
                    <dt>LibPasswordStrength.haalt(wachtwoord, min)</dt>
                    <dd>true als het wachtwoord het minimum haalt.</dd>
                </dl>
                <h4>CSS-variabelen</h4>
                <dl>
                    <dt>--lib-password-strength-breedte</dt>
                    <dd>Zet de component zelf: de breedte van het veld, zodat de balk niet breder is.</dd>
                    <dt>--lib-password-strength-zwak, -matig, -sterk</dt>
                    <dd>De kleur van de balk per niveau (standaard <code>--color-error</code>, <code>--color-warning</code>, <code>--color-success</code>); een site zet zijn huisstijl.</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-pagination">
        <div class="component-header">
            <h2>lib-pagination</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Bladerknoppen voor een gepagineerde lijst: eerste, vorige, een venster van nummers, volgende, laatste. Links (server-side) of een event (client-side)</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">Met links (href):</span>
    <lib-pagination page="3" pages="16" href="#lib-pagination?p={page}"></lib-pagination>
</div>
<div class="demo-row">
    <span class="demo-label">Uit total/page-size:</span>
    <lib-pagination page="1" total="3085" page-size="200" href="#lib-pagination?p={page}"></lib-pagination>
</div>
<div class="demo-row">
    <span class="demo-label">Zonder eerste/laatste, venster 2:</span>
    <lib-pagination page="8" pages="16" window="2" no-ends href="#lib-pagination?p={page}"></lib-pagination>
</div>
<div class="demo-row">
    <span class="demo-label">Eén pagina (rendert niets):</span>
    <lib-pagination page="1" pages="1" href="#p={page}"></lib-pagination><span class="storybook__muted">(leeg)</span>
</div>
<div class="demo-row">
    <span class="demo-label">Eigen kleur:</span>
    <lib-pagination page="2" pages="5" href="#lib-pagination?p={page}" style="--lib-pagination-accent: #5e2d79; --lib-pagination-radius: 12px;"></lib-pagination>
</div>

<p><span class="storybook__strong">Client-side: event in plaats van links</span></p>
<div class="demo-row">
    <lib-pagination id="pagerEvent" page="1" pages="9"></lib-pagination>
    <span id="pagerEventUit" style="margin-left: 12px; color: var(--text-muted)">pagina 1</span>
</div>
<script>
    (function () {
        var el = document.getElementById('pagerEvent');
        if (el) { el.addEventListener('page-change', function (e) {
            document.getElementById('pagerEventUit').textContent = 'pagina ' + e.detail.page + ' (page-change)';
        }); }
    })();
</script>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#pagerEvent').page = 5">page = 5</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#pagerEvent').pages = 20">pages = 20</button>
    <button class="btn btn-cancel" onclick="var p=this.closest('.playground-preview').querySelector('#pagerEvent'); libAlert('page: ' + p.page + ' van ' + p.pages)">page / pages</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>page</dt>
                    <dd>Huidige pagina, 1-gebaseerd (default: <code>1</code>)</dd>
                    <dt>pages</dt>
                    <dd>Aantal pagina's; óf <code>total</code> + <code>page-size</code></dd>
                    <dt>total</dt>
                    <dd>Aantal records; pages = ceil(total / page-size)</dd>
                    <dt>page-size</dt>
                    <dd>Records per pagina (default: <code>50</code>)</dd>
                    <dt>href</dt>
                    <dd>Sjabloon voor de link per pagina, <code>{page}</code> wordt vervangen. Zonder href zijn de knoppen client-side en vuurt <code>page-change</code></dd>
                    <dt>window</dt>
                    <dd>Aantal nummers links en rechts van de huidige (default: <code>3</code>)</dd>
                    <dt>no-ends</dt>
                    <dd>Laat de knoppen eerste/laatste weg</dd>
                </dl>
                <h4>Properties</h4>
                <dl>
                    <dt>page, pages, total, pageSize</dt>
                    <dd>Lezen en zetten; zetten rendert opnieuw</dd>
                    <dt>hrefFor(page)</dt>
                    <dd>De link voor een pagina, of <code>null</code> zonder href</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>page-change</dt>
                    <dd>detail: <code>{ page, href }</code>. Met href annuleerbaar: <code>preventDefault()</code> houdt de navigatie tegen</dd>
                </dl>
                <h4>CSS variabelen</h4>
                <dl>
                    <dt>--lib-pagination-accent</dt>
                    <dd>Kleur van de huidige pagina en hover (default: <code>--color-accent</code>)</dd>
                    <dt>--lib-pagination-color</dt>
                    <dd>Tekstkleur van de knoppen (default: de accentkleur)</dd>
                    <dt>--lib-pagination-border, -radius, -gap, -min-width, -font-size</dt>
                    <dd>Rand, hoekradius, tussenruimte, minimale knopbreedte, lettergrootte</dd>
                </dl>
                <h4>Shadow parts</h4>
                <dl>
                    <dt>nav, button, current, disabled</dt>
                    <dd>Aangrijpingspunten voor <code>::part()</code></dd>
                </dl>
                <h4>Gedrag</h4>
                <dl>
                    <dt>Eén pagina</dt>
                    <dd>Bij <code>pages &lt;= 1</code> rendert het component niets</dd>
                    <dt>Toegankelijkheid</dt>
                    <dd><code>&lt;nav aria-label="Paginering"&gt;</code>, <code>aria-current="page"</code> op de huidige, <code>aria-disabled</code> op eerste/vorige aan het begin en volgende/laatste aan het eind</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-search-input">
        <div class="component-header">
            <h2>lib-search-input</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Zoekveld met clear-knop en Enter/Escape ondersteuning</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">Standaard:</span>
    <lib-search-input placeholder="Zoeken..." style="width: 200px;"></lib-search-input>
</div>
<div class="demo-row">
    <span class="demo-label">Met waarde:</span>
    <lib-search-input value="Test waarde" placeholder="Zoeken..." style="width: 200px;"></lib-search-input>
</div>
<div class="demo-row">
    <span class="demo-label">Icoon rechts:</span>
    <lib-search-input icon="right" placeholder="Zoeken..." style="width: 200px;"></lib-search-input>
</div>
<div class="demo-row">
    <span class="demo-label">Geen icoon:</span>
    <lib-search-input icon="none" placeholder="Zoeken..." style="width: 200px;"></lib-search-input>
</div>
<div class="demo-row">
    <span class="demo-label">Readonly:</span>
    <lib-search-input value="Readonly waarde" readonly placeholder="Zoeken..." style="width: 200px;"></lib-search-input>
</div>
<div class="demo-row">
    <span class="demo-label">Disabled:</span>
    <lib-search-input disabled placeholder="Zoeken..." style="width: 200px;"></lib-search-input>
</div>

<p><span class="storybook__strong">Methodes</span></p>
<div class="demo-row">
    <span class="demo-label">Methode demo:</span>
    <lib-search-input id="searchMethods" value="Test waarde" placeholder="Zoeken..." style="width: 200px;"></lib-search-input>
</div>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#searchMethods').focus()">focus()</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#searchMethods').clear()">clear()</button>
    <button class="btn btn-cancel" onclick="var s=this.closest('.playground-preview').querySelector('#searchMethods'); libAlert('value: '+s.value)">getValue()</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>name</dt>
                    <dd>Veldnaam voor form submission</dd>
                    <dt>placeholder</dt>
                    <dd>Placeholder tekst (default: <code>"Zoeken..."</code>)</dd>
                    <dt>value</dt>
                    <dd>Huidige waarde</dd>
                    <dt>disabled</dt>
                    <dd>Schakel interactie uit (default: <code>false</code>)</dd>
                    <dt>readonly</dt>
                    <dd>Toon de waarde zonder bewerken: geen wisknop, Escape en <code>clear()</code> laten de waarde staan; Enter geeft nog wel <code>search</code></dd>
                    <dt>icon</dt>
                    <dd><code>"left"</code>, <code>"right"</code>, of <code>"none"</code> (default: <code>"left"</code>)</dd>
                    <dt>autocomplete</dt>
                    <dd>Waarde voor het <code>autocomplete</code>-attribuut van het invoerveld (default: <code>"off"</code>, zodat de browser geen eerdere zoektermen voorstelt)</dd>
                </dl>
                <h4>Methods</h4>
                <dl>
                    <dt>focus()</dt>
                    <dd>Focus het invoerveld</dd>
                    <dt>clear()</dt>
                    <dd>Wis de waarde</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>input</dt>
                    <dd>Bij elke toetsaanslag, detail: { value }</dd>
                    <dt>change</dt>
                    <dd>Bij blur of Enter, detail: { value }</dd>
                    <dt>search</dt>
                    <dd>Bij Enter toets, detail: { value }</dd>
                    <dt>clear</dt>
                    <dd>Bij klik op wis-knop, detail: { previousValue }</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-sheet">
        <div class="component-header">
            <h2>lib-sheet</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Onderaan opklappend paneel (bottom/action sheet) met backdrop en slot-inhoud</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <button class="btn btn-primary" onclick="document.getElementById('demoSheet1').open()">
        <span class="lnr lnr-arrow-up"></span> Open sheet (met heading)
    </button>
    <button class="btn btn-primary" onclick="document.getElementById('demoSheet2').open()">
        <span class="lnr lnr-arrow-up"></span> Chrome-loos (geen header)
    </button>
    <button class="btn btn-secondary" onclick="document.getElementById('demoSheet3').open()">
        <span class="lnr lnr-arrow-up"></span> Niet-sluitbaar (closable=false)
    </button>
    <button class="btn btn-secondary" onclick="document.getElementById('demoSheet4').open()">
        <span class="lnr lnr-arrow-up"></span> Met formulier
    </button>
</div>

<lib-sheet id="demoSheet1" heading="Acties">
    <p style="margin: 0 0 0.5rem;">Kies een actie voor dit item:</p>
    <div style="display: flex; flex-direction: column; gap: 6px;">
        <button class="btn btn-secondary" onclick="this.closest('lib-sheet').close()">
            <span class="lnr lnr-pencil"></span> Bewerken
        </button>
        <button class="btn btn-secondary" onclick="this.closest('lib-sheet').close()">
            <span class="lnr lnr-box"></span> Archiveren
        </button>
        <button class="btn btn-cancel" onclick="this.closest('lib-sheet').close()">
            <span class="lnr lnr-trash"></span> Verwijderen
        </button>
    </div>
</lib-sheet>

<lib-sheet id="demoSheet2">
    <div style="padding: 0.5rem 0;">
        <p>Een sheet zonder heading rendert geen header-balk.  Sluit via Escape, klik op de backdrop, of:</p>
        <button class="btn btn-primary" onclick="this.closest('lib-sheet').close()">Sluiten</button>
    </div>
</lib-sheet>

<lib-sheet id="demoSheet3" heading="Bevestiging vereist" closable="false">
    <p>Deze sheet sluit niet via Escape of backdrop-klik — je moet een knop kiezen.</p>
    <div style="display: flex; gap: 6px; justify-content: flex-end;">
        <button class="btn btn-cancel" onclick="this.closest('lib-sheet').close()">Annuleren</button>
        <button class="btn btn-primary" onclick="this.closest('lib-sheet').close()">Bevestigen</button>
    </div>
</lib-sheet>

<lib-sheet id="demoSheet4" heading="Nieuwe notitie">
    <div style="display: flex; flex-direction: column; gap: 12px;">
        <lib-field label="Titel"></lib-field>
        <lib-field label="Inhoud" multiline rows="4"></lib-field>
        <div style="display: flex; gap: 6px; justify-content: flex-end;">
            <button class="btn btn-cancel" onclick="this.closest('lib-sheet').close()">Annuleren</button>
            <button class="btn btn-primary" onclick="this.closest('lib-sheet').close()">Opslaan</button>
        </div>
    </div>
</lib-sheet>

<p><span class="storybook__strong">Methodes</span></p>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <lib-sheet id="sheetMethods" heading="Methode-demo">
        <p>Open via <code>open()</code>, sluit via <code>close()</code>, of wissel met <code>toggle()</code>.</p>
        <button class="btn btn-primary" onclick="this.closest('lib-sheet').close()">Sluiten</button>
    </lib-sheet>
    <button class="btn btn-secondary" onclick="document.getElementById('sheetMethods').open()">open()</button>
    <button class="btn btn-secondary" onclick="document.getElementById('sheetMethods').close()">close()</button>
    <button class="btn btn-secondary" onclick="document.getElementById('sheetMethods').toggle()">toggle()</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>heading</dt>
                    <dd>Titel in de header. Laat weg voor een chrome-loos paneel (geen header-balk)</dd>
                    <dt>open</dt>
                    <dd>Boolean — weerspiegelt de zichtbare staat. Zetten triggert de slide-in, verwijderen de slide-out</dd>
                    <dt>closable</dt>
                    <dd>Zet op <code>"false"</code> om de sluitknop te verbergen en Escape / backdrop-klik uit te schakelen (default: <code>true</code>)</dd>
                </dl>
                <h4>Slots</h4>
                <dl>
                    <dt>(default)</dt>
                    <dd>Inhoud van het paneel — wordt door de host pagina gestyled (geen scoping via shadow DOM)</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>open()</dt>
                    <dd>Open het paneel</dd>
                    <dt>close()</dt>
                    <dd>Sluit het paneel</dd>
                    <dt>toggle()</dt>
                    <dd>Wissel open/dicht</dd>
                </dl>
                <h4>Properties</h4>
                <dl>
                    <dt>isClosable</dt>
                    <dd>Of het paneel sluitbaar is (boolean)</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>sheet-open</dt>
                    <dd>Bij openen (bubbles)</dd>
                    <dt>sheet-close</dt>
                    <dd>Bij sluiten (bubbles)</dd>
                </dl>
                <h4>CSS variabelen</h4>
                <dl>
                    <dt>--lib-sheet-bg</dt>
                    <dd>Achtergrondkleur paneel (default: <code>#ffffff</code>)</dd>
                    <dt>--lib-sheet-color</dt>
                    <dd>Tekstkleur paneel (default: <code>inherit</code>)</dd>
                    <dt>--lib-sheet-backdrop</dt>
                    <dd>Backdrop kleur (default: <code>rgba(0,0,0,0.45)</code>)</dd>
                    <dt>--lib-sheet-radius</dt>
                    <dd>Bovenhoek-radius (default: <code>14px</code>)</dd>
                    <dt>--lib-sheet-max-height</dt>
                    <dd>Max hoogte van het paneel (default: <code>80vh</code>)</dd>
                    <dt>--lib-sheet-max-width</dt>
                    <dd>Max breedte (default: <code>none</code> — vult viewport op mobiel, op brede schermen centreren door hier b.v. <code>520px</code> te zetten)</dd>
                    <dt>--lib-sheet-shadow</dt>
                    <dd>Schaduw boven het paneel</dd>
                    <dt>--lib-sheet-z</dt>
                    <dd>Z-index van de host (default: <code>1000</code>)</dd>
                    <dt>--lib-sheet-border</dt>
                    <dd>Bovenrand van het paneel (default: <code>none</code>)</dd>
                </dl>
                <h4>Shadow parts</h4>
                <dl>
                    <dt>backdrop, panel, header, title, close, body</dt>
                    <dd>Aangrijpingspunten voor <code>::part()</code> styling vanuit de host</dd>
                </dl>
                <h4>Toegankelijkheid</h4>
                <dl>
                    <dt>Focus</dt>
                    <dd>Bij open: focus gaat naar het eerste focusbare element (of de sluitknop). Bij close: focus keert terug naar het element dat vóór openen actief was</dd>
                    <dt>Scroll-lock</dt>
                    <dd>Body-scroll wordt vastgezet zolang de sheet open is</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-splitter">
        <div class="component-header">
            <h2>lib-splitter</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Hoofdvlak met een zijbalk: sleep de greep voor de breedte, klik voor alles of niets</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><p><span class="storybook__strong">Zijbalk rechts, 40% (standaard)</span></p>
<lib-splitter label="Kerngetallen" size="40" class="storybook-splitter">
    <div class="storybook-splitter__vlak">Hoofdvlak, bijvoorbeeld een kalender. Sleep de greep om de zijbalk breder of smaller te maken; klik op de greep of het pijltje om de hele zijbalk te tonen of te verbergen.</div>
    <div class="storybook-splitter__vlak" data-splitter-side>Zijbalk met kerngetallen.</div>
</lib-splitter>

<p><span class="storybook__strong">Zijbalk links, verborgen</span></p>
<lib-splitter label="Filters" side="left" size="30" collapsed class="storybook-splitter">
    <div class="storybook-splitter__vlak">Hoofdvlak. De strook links opent de zijbalk.</div>
    <div class="storybook-splitter__vlak" data-splitter-side>Filters.</div>
</lib-splitter>

<p><span class="storybook__strong">Onder elkaar onder 600 px (stack-below)</span></p>
<lib-splitter label="Details" stack-below="600" class="storybook-splitter storybook-splitter--smal">
    <div class="storybook-splitter__vlak">Hoofdvlak.</div>
    <div class="storybook-splitter__vlak" data-splitter-side>Details: onder het hoofdvlak, met een balk om ze te tonen of te verbergen.</div>
</lib-splitter>

<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('lib-splitter').toggle()">toggle()</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('lib-splitter').size = 25">size = 25</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Opbouw</h4>
                <dl>
                    <dt>Kinderen</dt>
                    <dd>Twee elementen: het hoofdvlak en de zijbalk (<code>data-splitter-side</code>; zonder dat attribuut is het tweede kind de zijbalk). De component zet de greep ertussen.</dd>
                </dl>
                <h4>Attributen</h4>
                <dl>
                    <dt>label</dt>
                    <dd>Naam van de zijbalk: op de strook als hij verborgen is en in de tooltips ("Kerngetallen verbergen" / "tonen"). Standaard "Zijbalk"</dd>
                    <dt>side</dt>
                    <dd><code>right</code> (standaard) of <code>left</code></dd>
                    <dt>size</dt>
                    <dd>Breedte van de zijbalk in procenten van de hele splitter (standaard 40)</dd>
                    <dt>min / max</dt>
                    <dd>Grenzen bij het slepen in procenten (standaard 15 en 75); ver onder min slepen verbergt de zijbalk</dd>
                    <dt>collapsed</dt>
                    <dd>Zijbalk verborgen (boolean attribuut)</dd>
                    <dt>storage-key</dt>
                    <dd>Onthoudt breedte en open/dicht per gebruiker in <code>localStorage</code> onder deze naam</dd>
                    <dt>remember</dt>
                    <dd>Wat <code>storage-key</code> onthoudt: <code>all</code> (standaard: breedte en open/dicht) of <code>collapsed</code> (alleen open/dicht; de breedte begint elke keer op <code>size</code>)</dd>
                    <dt>stack-below</dt>
                    <dd>Onder deze breedte (px) van de splitter staan de vlakken onder elkaar; de greep is dan een balk om te klikken</dd>
                </dl>
                <h4>Toetsenbord (greep)</h4>
                <dl>
                    <dt>Pijl links/rechts</dt>
                    <dd>Breedte 2% groter of kleiner</dd>
                    <dt>Home / End</dt>
                    <dd>Naar min / max</dd>
                    <dt>Enter / spatie</dt>
                    <dd>Zijbalk tonen of verbergen</dd>
                </dl>
                <h4>Methodes en properties</h4>
                <dl>
                    <dt>toggle()</dt>
                    <dd>Hele zijbalk tonen of verbergen</dd>
                    <dt>size</dt>
                    <dd>Breedte in procenten</dd>
                    <dt>collapsed</dt>
                    <dd>Boolean: verborgen</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>lib-splitter-change</dt>
                    <dd>Na slepen, klikken of een toets. Detail: <code>{size, collapsed}</code>. Laat hiermee een kalender of grafiek die zijn breedte zelf berekent opnieuw tekenen.</dd>
                </dl>
                <h4>Kleuren</h4>
                <dl>
                    <dt>--color-primary</dt>
                    <dd>Pijltje, naam en de lijn bij hover; een site zet hem op het element (<code>lib-splitter {--color-primary: …}</code>)</dd>
                    <dt>--lib-splitter-sticky-top</dt>
                    <dd>Knop en naam blijven bij het scrollen in beeld; zet dit op de hoogte van een vaste kopbalk (standaard 8px)</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-switch">
        <div class="component-header">
            <h2>lib-switch</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Schakelaar voor aan/uit waarden</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">Standaard:</span>
    <lib-switch name="switch1"></lib-switch>
</div>
<div class="demo-row">
    <span class="demo-label">Ingeschakeld:</span>
    <lib-switch name="switch2" checked></lib-switch>
</div>
<div class="demo-row">
    <span class="demo-label">Readonly:</span>
    <lib-switch name="switch3" readonly></lib-switch>
    <lib-switch name="switch3b" readonly checked></lib-switch>
</div>
<div class="demo-row">
    <span class="demo-label">Disabled:</span>
    <lib-switch name="switch4" disabled></lib-switch>
    <lib-switch name="switch4b" disabled checked></lib-switch>
</div>
<div class="demo-row">
    <span class="demo-label">Met tekst (label):</span>
    <label class="lib-switch-label"><lib-switch name="switch5"></lib-switch> Kopiëren toegestaan</label>
</div>
<div class="demo-row">
    <span class="demo-label">In een lijst:</span>
    <lib-table><table><thead><tr><th>Standaard</th><th>slider</th></tr></thead>
        <tbody><tr><td><lib-switch checked></lib-switch> <lib-switch></lib-switch></td><td><lib-switch slider checked></lib-switch> <lib-switch slider></lib-switch></td></tr></tbody></table></lib-table>
</div>

<p><span class="storybook__strong">Methodes</span></p>
<div class="demo-row">
    <span class="demo-label">Methode demo:</span>
    <lib-switch id="switchMethods" name="switchDemo"></lib-switch>
</div>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#switchMethods').toggle()">toggle()</button>
    <button class="btn btn-secondary" onclick="var s=this.closest('.playground-preview').querySelector('#switchMethods'); s.setSaving(true); setTimeout(function(){s.setSaving(false)},2000)">setSaving(2s)</button>
    <button class="btn btn-cancel" onclick="var s=this.closest('.playground-preview').querySelector('#switchMethods'); libAlert('checked: '+s.checked+'\nfield: '+s.field)">getState()</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>name</dt>
                    <dd>Veldnaam voor formulier</dd>
                    <dt>In een &lt;label&gt;</dt>
                    <dd>De standaard voor een schakelaar met tekst, in de CMA én op de front-end (klasse in <code>lib-components.css</code>; geen eigen schakelknop per scherm). Met de tekst ernaast in een label (<code>&lt;label class="lib-switch-label"&gt;&lt;lib-switch …&gt;&lt;/lib-switch&gt; Tekst&lt;/label&gt;</code>, of <code>&lt;label for&gt;</code>): een klik op de tekst zet hem om, zoals bij een vinkje.</dd>
                    <dt>checked</dt>
                    <dd>Ingeschakeld (boolean attribuut)</dd>
                    <dt>disabled</dt>
                    <dd>Schakel component uit</dd>
                    <dt>readonly</dt>
                    <dd>Alleen lezen modus</dd>
                    <dt>value</dt>
                    <dd>Waarde bij checked (default: "J", unchecked: "N")</dd>
                    <dt>labels</dt>
                    <dd>Labels formaat "aan:uit" (default: "Ja:Nee")</dd>
                    <dt>slider</dt>
                    <dd>In een lijst (<code>lib-table</code>, <code>.listtable</code>) toont een schakelaar standaard een vinkje of kruisje; met <code>slider</code> blijft het de schuifknop. Voor een actie per regel, zoals aan of uit in Geplande taken.</dd>
                    <dt>data-field</dt>
                    <dd>Veldnaam voor inline editing (default: <code>name</code>)</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>toggle()</dt>
                    <dd>Schakel de status om</dd>
                    <dt>setSaving(saving)</dt>
                    <dd>Toon/verberg opslaan-indicator</dd>
                </dl>
                <h4>Properties</h4>
                <dl>
                    <dt>checked</dt>
                    <dd>Boolean voor huidige status</dd>
                    <dt>field</dt>
                    <dd>Veldnaam (uit <code>data-field</code> of <code>name</code>)</dd>
                    <dt>labels</dt>
                    <dd>Object: <code>{on, off}</code></dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>change</dt>
                    <dd>Bij wijziging. Detail: <code>{checked, value, field}</code></dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-scale">
        <div class="component-header">
            <h2>lib-scale</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Beoordelingsschaal: bolletjes op een balk; het gekozen bolletje is een knop, de balk is gevuld tot daar, en eronder staat de omschrijving van de keuze. Elke stap is een echt keuzerondje, dus het werkt in elk formulier als een gewone groep rondjes. Vervangt de jQuery-plugin radiosToSlider.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">Met omschrijving (opties als kinderen):</span>
    <lib-scale name="sc1" value="3" required>
        <option value="0" label="?">Niet gezien/niet te evalueren</option>
        <option value="1">Ver onder het vereiste eindniveau</option>
        <option value="2">Onder het vereiste eindniveau</option>
        <option value="3">Bijna op het vereiste eindniveau</option>
        <option value="4">Op/boven het vereiste eindniveau</option>
    </lib-scale>
</div>
<div class="demo-row">
    <span class="demo-label">options-attribuut (1-10):</span>
    <lib-scale name="sc2" options="1|2|3|4|5|6|7|8|9|10"></lib-scale>
</div>
<div class="demo-row">
    <span class="demo-label">Bestaande rondjes (title = omschrijving):</span>
    <lib-scale>
        <input type="radio" name="sc3" id="sc3_1" value="1"><label for="sc3_1" title="Slecht">1</label>
        <input type="radio" name="sc3" id="sc3_2" value="2"><label for="sc3_2" title="Matig">2</label>
        <input type="radio" name="sc3" id="sc3_3" value="3" checked><label for="sc3_3" title="Goed">3</label>
        <input type="radio" name="sc3" id="sc3_nvt" value="nvt"><label for="sc3_nvt" title="Niet van toepassing">nvt</label>
    </lib-scale>
</div>
<div class="demo-row">
    <span class="demo-label">Readonly:</span>
    <lib-scale name="sc4" value="2" readonly options="1|2|3|4"></lib-scale>
</div>
<div class="demo-row">
    <span class="demo-label">Disabled:</span>
    <lib-scale name="sc5" value="4" disabled options="1|2|3|4|5"></lib-scale>
</div>
<div class="demo-row">
    <span class="demo-label">Eigen kleuren en maat:</span>
    <lib-scale name="sc6" value="2" options="1|2|3" style="--lib-scale-step: 60px; --lib-scale-knob: #00a04a; --lib-scale-color: #00a04a; --lib-scale-fill: #c9ecd6"></lib-scale>
</div>

<p><span class="storybook__strong">Methodes / Properties</span></p>
<div class="demo-row">
    <span class="demo-label">Demo:</span>
    <lib-scale id="scMethods" name="scDemo" options="1|2|3|4|5"></lib-scale>
</div>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#scMethods').value='1'">value='1'</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#scMethods').value='4'">value='4'</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#scMethods input[value=&quot;2&quot;]').checked=true">radio.checked (zonder event)</button>
    <button class="btn btn-cancel" onclick="libAlert('value: '+this.closest('.playground-preview').querySelector('#scMethods').value)">getValue()</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>name</dt>
                    <dd>Veldnaam van de rondjes (bij opties als kinderen of <code>options</code>).</dd>
                    <dt>value</dt>
                    <dd>De gekozen waarde bij het opbouwen; daarna zet het attribuut de keuze.</dd>
                    <dt>options</dt>
                    <dd>Stappen als <code>value:label|value:label</code>, zonder omschrijving. Zonder dubbele punt is value gelijk aan label.</dd>
                    <dt>&lt;option&gt;-kinderen</dt>
                    <dd><code>value</code>, <code>label</code> (op het bolletje, standaard de value) en als tekst de omschrijving.</dd>
                    <dt>rondjes als kinderen</dt>
                    <dd>Bestaande <code>&lt;input type="radio"&gt;</code> met hun <code>&lt;label for&gt;</code> worden de stappen; attributen (zoals <code>data-required</code>) en klassen blijven staan, de <code>title</code> van een label is de omschrijving.</dd>
                    <dt>required</dt>
                    <dd>De rondjes krijgen <code>data-required="Y"</code>: de formuliercontrole eist een keuze.</dd>
                    <dt>readonly</dt>
                    <dd>Zichtbaar, niet te wijzigen; de waarde wordt wel verstuurd. Ook als een script de rondjes zelf <code>readonly</code> maakt.</dd>
                    <dt>disabled</dt>
                    <dd>Niet te wijzigen en niet verstuurd.</dd>
                    <dt>descriptions="false"</dt>
                    <dd>Geen omschrijving onder de balk.</dd>
                </dl>
                <h4>Properties</h4>
                <dl>
                    <dt>value</dt>
                    <dd>String — get/set de gekozen waarde (<code>''</code> = niets).</dd>
                    <dt>inputs</dt>
                    <dd>De rondjes (array).</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>change / input</dt>
                    <dd>De gewone events van de rondjes; <code>e.target</code> is het rondje.</dd>
                </dl>
                <h4>CSS-variabelen</h4>
                <dl>
                    <dt>--lib-scale-step / --lib-scale-height</dt>
                    <dd>Breedte van een stap (44px) en hoogte van de balk (32px).</dd>
                    <dt>--lib-scale-track / --lib-scale-fill</dt>
                    <dd>Kleur van de balk en van het gevulde deel.</dd>
                    <dt>--lib-scale-knob / --lib-scale-color / --lib-scale-knob-color</dt>
                    <dd>Knop, cijfers en het cijfer op de knop.</dd>
                    <dt>--lib-scale-text-color / --lib-scale-text-size</dt>
                    <dd>De omschrijving.</dd>
                    <dt>--lib-scale-knob-readonly / --lib-scale-fill-readonly</dt>
                    <dd>Kleuren bij readonly en disabled.</dd>
                </dl>
                <h4>Toetsenbord</h4>
                <dl>
                    <dt>Tab, ← / →</dt>
                    <dd>Zoals een gewone groep rondjes.</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-radio-group">
        <div class="component-header">
            <h2>lib-radio-group</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Gesegmenteerde radioknopgroep — één omrande container, geselecteerde optie staat ingedrukt.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">Drie opties (tri-state):</span>
    <lib-radio-group name="rg1" value="2" options="1:Open|2:Bezig|3:Gesloten"></lib-radio-group>
</div>
<div class="demo-row">
    <span class="demo-label">Twee opties (Ja/Nee):</span>
    <lib-radio-group name="rg2" value="ja" options="ja:Ja|nee:Nee"></lib-radio-group>
</div>
<div class="demo-row">
    <span class="demo-label">Vier opties:</span>
    <lib-radio-group name="rg3" value="m" options="xs:XS|s:S|m:M|l:L"></lib-radio-group>
</div>
<div class="demo-row">
    <span class="demo-label">Geen selectie (default):</span>
    <lib-radio-group name="rg4" options="a:Een|b:Twee|c:Drie"></lib-radio-group>
</div>
<div class="demo-row">
    <span class="demo-label">Readonly:</span>
    <lib-radio-group name="rg5" value="b" readonly options="a:Een|b:Twee|c:Drie"></lib-radio-group>
</div>
<div class="demo-row">
    <span class="demo-label">Disabled:</span>
    <lib-radio-group name="rg6" value="a" disabled options="a:Een|b:Twee|c:Drie"></lib-radio-group>
</div>

<p><span class="storybook__strong">Methodes / Properties</span></p>
<div class="demo-row">
    <span class="demo-label">Demo:</span>
    <lib-radio-group id="rgMethods" name="rgDemo" options="1:Een|2:Twee|3:Drie"></lib-radio-group>
</div>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#rgMethods').value='1'">value='1'</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#rgMethods').value='2'">value='2'</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#rgMethods').value='3'">value='3'</button>
    <button class="btn btn-cancel" onclick="var r=this.closest('.playground-preview').querySelector('#rgMethods'); libAlert('value: '+r.value+'\nfield: '+r.field)">getValue()</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>name</dt>
                    <dd>Veldnaam voor formulier-submit (formAssociated).</dd>
                    <dt>value</dt>
                    <dd>Waarde van de momenteel geselecteerde optie.</dd>
                    <dt>options</dt>
                    <dd>Opties als <code>value1:label1|value2:label2|…</code>. Zonder dubbele punt is value gelijk aan label.</dd>
                    <dt>disabled</dt>
                    <dd>Geen interactie mogelijk.</dd>
                    <dt>readonly</dt>
                    <dd>Zichtbaar maar niet selecteerbaar.</dd>
                    <dt>data-field</dt>
                    <dd>Veldnaam voor inline editing (default: <code>name</code>).</dd>
                    <dt>data-required, data-label</dt>
                    <dd>Verplicht kiezen: <code>form_valid()</code> meldt zonder keuze "[data-label] is niet geselecteerd" en zet de focus op de keuzegroep.</dd>
                </dl>
                <h4>Properties</h4>
                <dl>
                    <dt>value</dt>
                    <dd>String — get/set de geselecteerde waarde.</dd>
                    <dt>options</dt>
                    <dd>Array <code>[{value,label},…]</code> — get/set de optielijst.</dd>
                    <dt>field</dt>
                    <dd>Veldnaam (<code>data-field</code> of <code>name</code>).</dd>
                </dl>
                <h4>Toetsenbord</h4>
                <dl>
                    <dt>← / →</dt>
                    <dd>Vorige / volgende optie (navigeert + selecteert).</dd>
                    <dt>Home / End</dt>
                    <dd>Eerste / laatste optie.</dd>
                    <dt>Spatie / Enter</dt>
                    <dd>Selecteer de gefocuste optie.</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>change</dt>
                    <dd>Bij selectie. Detail: <code>{value, field}</code>.</dd>
                </dl>
            </div>
        </div>
    </section>

    <!-- lib-data-table -->
    <section class="component-section" id="lib-data-table">
        <div class="component-header">
            <h2>lib-data-table</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Tabel op JSON-data met virtueel scrollen: alleen de zichtbare rijen staan in de DOM. De CMA gebruikt hem voor subformulieren (<code>cma/subform.php</code>). Voor een bestaande HTML-tabel is er <a href="#lib-table">lib-table</a>.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div style="height: 260px;">
    <lib-data-table id="demoDataTable" sortable filterable selectable density="compact"></lib-data-table>
</div>
<script>
(function () {
    var namen = ['Jansen', 'de Vries', 'Bakker', 'Visser', 'Smit', 'Meijer'];
    var plaatsen = ['Utrecht', 'Zwolle', 'Breda'];
    var rijen = [];
    for (var i = 1; i <= 500; i++) {
        rijen.push({ id: i, naam: namen[i % 6] + ' ' + i, plaats: plaatsen[i % 3], uren: (i * 7) % 40 });
    }
    document.getElementById('demoDataTable').setData(rijen, [
        { name: 'naam', caption: 'Naam' },
        { name: 'plaats', caption: 'Plaats' },
        { name: 'uren', caption: 'Uren', type: 'number' }
    ]);
})();
</script></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>data-url</dt>
                    <dd>Endpoint dat de rijen levert. Moet al een <code>?</code> bevatten: de tabel plakt er <code>&amp;pageSize=…</code> (en <code>lastId</code>, <code>formId</code>, <code>filters</code>, <code>sortColumn</code>, <code>sortDirection</code>) achter. Staat het attribuut er bij het plaatsen, dan laadt de tabel meteen.</dd>
                    <dt>data-form-id</dt>
                    <dd>Sleutel voor de voorkeuren in <code>localStorage</code> (<code>lib_table_prefs_&lt;waarde&gt;</code>): kolombreedtes, volgorde, verborgen kolommen en dichtheid. Zonder dit attribuut wordt niets onthouden. Gaat ook als <code>formId</code> mee naar <code>data-url</code>.</dd>
                    <dt>page-size</dt>
                    <dd>Rijen per verzoek (default: de instelling <code>LIST_PAGE_SIZE</code>, anders 50)</dd>
                    <dt>density</dt>
                    <dd>Rijhoogte: <code>compact</code> (28px), <code>normal</code> (36px) of <code>comfortable</code> (48px) (default: <code>normal</code>). De gebruiker kan wisselen met de knoppen onder de tabel; met <code>data-form-id</code> wordt die keuze onthouden.</dd>
                    <dt>sortable / filterable / resizable / reorderable</dt>
                    <dd>Sorteren op kolomkop, filtermenu per kolom, kolombreedte slepen, kolommen verplaatsen. Elk staat uit zonder het attribuut.</dd>
                    <dt>selectable</dt>
                    <dd>Selectievakje per rij; zie <code>getSelection()</code></dd>
                    <dt>no-virtual-scroll</dt>
                    <dd>Alle rijen renderen in plaats van alleen de zichtbare</dd>
                </dl>
                <h4>Antwoord van data-url</h4>
                <dl>
                    <dt>JSON</dt>
                    <dd><code>{ success, rows, columns, totalCount, hasMore, lastId }</code>. Bij <code>success: false</code> toont de tabel <code>error</code>. Een rij wordt herkend aan <code>id</code> of <code>ID</code>.</dd>
                    <dt>columns</dt>
                    <dd><code>[{ name, caption, type, width }]</code>; <code>type</code> <code>number</code>, <code>decimal</code>, <code>currency</code> of <code>integer</code> lijnt rechts uit</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>load({ append, filters })</dt>
                    <dd>Haal rijen op van <code>data-url</code>; <code>append</code> laadt de volgende pagina erbij</dd>
                    <dt>setData(rows, columns)</dt>
                    <dd>Rijen direct zetten, zonder server</dd>
                    <dt>setColumns(columns)</dt>
                    <dd>Alleen de kolomdefinities vervangen</dd>
                    <dt>setFilter(column, value) / clearFilters()</dt>
                    <dd>Filter zetten of wissen; een lege waarde wist het filter van die kolom</dd>
                    <dt>setSort(column, direction)</dt>
                    <dd>Sorteer op een kolom, <code>asc</code> of <code>desc</code></dd>
                    <dt>getSelection() / setSelection(ids)</dt>
                    <dd>Geselecteerde rij-id's lezen of zetten</dd>
                    <dt>setDensity(density) / getDensity()</dt>
                    <dd>Dichtheid wisselen of lezen</dd>
                    <dt>refresh()</dt>
                    <dd>Opnieuw laden vanaf de eerste pagina</dd>
                    <dt>getState()</dt>
                    <dd>Aantallen, filters, sortering, selectie en dichtheid in één object</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>data-loaded</dt>
                    <dd>Na een geslaagde <code>load()</code>: <code>{ rowCount, totalCount, hasMore }</code></dd>
                    <dt>row-click</dt>
                    <dd><code>{ id, row, element }</code></dd>
                    <dt>selection-change</dt>
                    <dd><code>{ selection }</code></dd>
                    <dt>filter-change / sort-change / density-change</dt>
                    <dd><code>{ filters }</code>, <code>{ sort }</code>, <code>{ density }</code></dd>
                    <dt>column-resize / column-reorder</dt>
                    <dd><code>{ field, width }</code>, <code>{ columns }</code></dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-table">
        <div class="component-header">
            <h2>lib-table</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Tabel wrapper met filtering, sortering en export.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><lib-table resizable reorderable row-href="#bekeken-[id]">
    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>Naam</th>
                <th>E-mail</th>
                <th data-type="text">Status</th>
            </tr>
        </thead>
        <tbody>
            <tr data-id="1">
                <td>1</td>
                <td>Jan Jansen</td>
                <td>jan@voorbeeld.nl</td>
                <td>Actief</td>
            </tr>
            <tr data-id="2">
                <td>2</td>
                <td>Piet Pieters</td>
                <td>piet@voorbeeld.nl</td>
                <td>Inactief</td>
            </tr>
            <tr>
                <td>3</td>
                <td>Klaas Kansen (geen data-id, dus niet klikbaar)</td>
                <td>klaas@voorbeeld.nl</td>
                <td>Actief</td>
            </tr>
        </tbody>
    </table>
</lib-table></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>resizable</dt>
                    <dd>Kolommen kunnen in breedte worden aangepast (default: <code>false</code>)</dd>
                    <dt>reorderable</dt>
                    <dd>Kolommen kunnen worden herschikt via drag & drop (default: <code>false</code>)</dd>
                    <dt>storage-key</dt>
                    <dd>Sleutel voor opslaan van kolomvoorkeuren in localStorage (default: geen)</dd>
                    <dt>row-href</dt>
                    <dd>Maakt de <span class="storybook__strong">hele rij</span> klikbaar. De waarde is een URL met plaatshouders tussen blokhaken die per rij uit de <code>data-</code>attributen van die <code>&lt;tr&gt;</code> worden gevuld: <code>[guid]</code> leest <code>data-guid</code>, <code>[id]</code> leest <code>data-id</code> (en valt terug op het rij-id <code>lt_row_&lt;n&gt;</code> dat <code>LibTable</code> al zet). Zo staat de URL één keer op de tabel in plaats van in elke rij. Een rij waarvoor een plaatshouder leeg blijft wordt <span class="storybook__em">niet</span> klikbaar — een link naar <code>?code=</code> levert een leeg scherm op. Klikken op iets dat zelf al werkt (link, knop, invoerveld, schakelaar, filterbalkje) laat de rijklik met rust, tekst selecteren telt niet als klik, en ctrl/cmd-klik opent in een nieuw tabblad. De rij is met Tab bereikbaar en reageert op Enter. Voorbeeld: <code>row-href="formulier_dispensatie.php?pagepreview=Y&amp;code=[guid]"</code></dd>
                    <dt>row-target</dt>
                    <dd>Waar <code>row-href</code> opent: leeg = hetzelfde venster, <code>_blank</code> = nieuw tabblad, of <code>popup</code> = het venster van de site zelf (<code>lib_OpenWindowCentered</code>), zo groot als het scherm toelaat. Bij <code>popup</code> blijft de lijst eronder zichtbaar en kom je bij sluiten terug op dezelfde plek. Ctrl/cmd-klik geeft altijd een echt nieuw tabblad, ongeacht deze instelling.</dd>
                    <dt>row-popup-title</dt>
                    <dd>Titel boven het venster bij <code>row-target="popup"</code> (default: geen)</dd>
                    <dt>export="n"</dt>
                    <dd>Geen exportmenu. Ook als <code>data-export="n"</code>, op de component of op de <code>&lt;table&gt;</code> zelf.</dd>
                </dl>
                <h4>Vanuit PHP</h4>
                <dl>
                    <dt>LibTable</dt>
                    <dd>De gedeelde PHP-klasse zet deze attributen voor je: <code>$oTable-&gt;RowHref = 'formulier_dispensatie.php?pagepreview=Y&amp;code=[guid]';</code> en desgewenst <code>$oTable-&gt;RowTarget = '_blank';</code>. De velden uit het sjabloon worden automatisch als <code>data-</code>attribuut op elke rij gezet — ze hoeven dus geen zichtbare kolom te zijn: neem het veld op in de recordset en zet het in <code>HideFields</code>.</dd>
                </dl>
                <h4>Kolom attributen (th)</h4>
                <dl>
                    <dt>data-type</dt>
                    <dd>Kolomtype: <code>text</code>, <code>number</code>, <code>date</code>, <code>currency</code>. Getalkolommen (<code>number</code>, <code>integer</code>, <code>decimal</code>, <code>currency</code>) staan rechts uitgelijnd, kop en cellen. Heeft de kop geen <code>data-type</code>, dan is de kolom ook rechts uitgelijnd als alle gevulde cellen een getal, bedrag of percentage zijn. <code>data-type="text"</code> zet dat uit.</dd>
                    <dt>Datumkolommen</dt>
                    <dd>Een kolom met <code>data-type="date"</code> of <code>datetime</code> sorteert op de datum zelf. Heeft de kop geen <code>data-type</code>, dan herkent lib-table zelf een datumkolom: alle gevulde cellen zijn een datum, geschreven als <code>24-11-2026</code>, <code>2026-11-24</code> of <code>24 november 2026</code> (ook met weekdag ervoor en een tijd erachter, zoals <code>14:30</code>). De sorteerknoppen heten dan "Oud - Nieuw" en "Nieuw - Oud". Cellen zonder datum staan altijd onderaan. Een <code>data-sort</code> op de cel (bijvoorbeeld <code>2026-11-24</code>) gaat voor de zichtbare tekst. <code>data-type="text"</code> zet de herkenning uit.</dd>
                    <dt>Ja/nee-kolom</dt>
                    <dd>Een kolom met <code>data-type="boolean"</code> of <code>checkbox</code>, of (in een volledige lijst) met alleen Ja en Nee, filtert met <span class="cma-tool__strong">Alles / Ja / Nee</span> in een <code>lib-radio-group</code>. Lege cellen staan alleen bij Alles. <code>data-type="text"</code> zet de herkenning uit: Ja en Nee blijven tekst, zonder vinkje of kruisje.</dd>
                    <dt>data-no-sort</dt>
                    <dd>Schakel sorteren uit voor deze kolom</dd>
                    <dt>data-no-wrap</dt>
                    <dd>De waarden in deze kolom breken nooit af naar een tweede regel</dd>
                    <dt>data-no-filter</dt>
                    <dd>Schakel filteren uit voor deze kolom</dd>
                    <dt>data-filter="N"</dt>
                    <dd>Alternatief voor data-no-filter</dd>
                    <dt>data-no-search</dt>
                    <dd>Het filtermenu van deze kolom krijgt geen zoekveld; de keuzevakjes en het sorteren blijven</dd>
                    <dt>data-sorted</dt>
                    <dd>Deze kolom is de sortering waarop de rijen al binnenkomen: <code>asc</code> of <code>desc</code>. De tabel zet alleen de indicatie in de kop en herschikt de rijen niet — gebruik het dus wanneer de query een <code>ORDER BY</code> heeft, zodat de gebruiker ziet waarop de lijst staat. Zonder dit attribuut toont de kop pas iets nadat er zelf gesorteerd is. Tabellen die via de gedeelde PHP-klasse <code>LibTable</code> gerenderd worden krijgen het attribuut vanzelf: die leest de <code>ORDER BY</code> uit de query met <code>SQL::sortedColumn()</code> en markeert de bijbehorende kolom, of laat het weg als die kolom niet getoond wordt.</dd>
                </dl>
                <h4>Functies</h4>
                <dl>
                    <dt>Filtering</dt>
                    <dd>Klik op kolomkop voor sorteer/filter opties</dd>
                    <dt>Sorteerknoppen</dt>
                    <dd>De twee knoppen bovenin het kolommenu volgen het kolomtype (<code>data-type</code> op de kop): <code>Oud - Nieuw</code> / <code>Nieuw - Oud</code> bij een datum, <code>Laag - Hoog</code> / <code>Hoog - Laag</code> bij een getal, anders <code>A - Z</code> / <code>Z - A</code>. Zonder <code>data-type</code> staat er dus altijd A - Z; de PHP-klasse <code>LibTable</code> zet het type vanuit de veldtypes.</dd>
                    <dt>Vinkjes of zoekveld</dt>
                    <dd>Per kolom beslist het aantal verschillende waarden: tot 30 krijgt de kolom een lijst met vinkjes, daarboven een zoekveld. Het aantal rijen speelt daarbij geen rol, dus ook een lange lijst houdt de vinkjes bij een kolom als ja/nee. In een tabel met <code>data-continuous="true"</code> (de server bepaalt de rijen) is er geen kolomfilter.</dd>
                    <dt>Filter en sortering onthouden</dt>
                    <dd>De actieve kolomfilters en de gekozen sortering staan in <code>localStorage</code> (sleutel <code>cma_tableFilter_&hellip;</code>) en worden bij de volgende opbouw teruggezet. Zoeken in een filtermenu wordt niet bewaard.</dd>
                    <dt>Export</dt>
                    <dd>Rechtsklik op tabel voor export naar Excel, CSV of Word</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>lib-table-ready</dt>
                    <dd>Na het opbouwen van de kolomkoppen, en opnieuw na <code>refresh()</code></dd>
                    <dt>column-filter-change</dt>
                    <dd>De tabel gaat van ongefilterd naar gefilterd of terug: <code>{ active }</code>. Een tweede filter erbij meldt niets nieuws. De CMA-lijst verbergt hiermee zijn recordteller.</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-table-sum">
        <div class="component-header">
            <h2>lib-table: totalenrij</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Met <code>sum</code> telt de tabel de getalkolommen van de zichtbare rijen op in een rij onderaan; bij filteren rekent hij mee. Zet de schakelaar om, of filter op Plaats.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><label class="demo-row"><lib-switch checked onchange="this.closest('.playground-preview').querySelector('lib-table').toggleAttribute('sum', this.checked)"></lib-switch> Totalenrij tonen</label>
<lib-table sum export="n">
    <table>
        <thead>
            <tr>
                <th data-type="text">Plaats</th>
                <th data-type="number">Aantal</th>
                <th data-type="currency">Bedrag</th>
                <th data-sum="n" data-type="number">Gemiddeld cijfer</th>
                <th>Jaar</th>
            </tr>
        </thead>
        <tbody>
            <tr><td>Amsterdam</td><td>3</td><td>&euro; 1.250,00</td><td>7,5</td><td>2025</td></tr>
            <tr><td>Utrecht</td><td>-1</td><td>&euro; 340,50</td><td>8,1</td><td>2026</td></tr>
            <tr><td>Amsterdam</td><td>5</td><td>&euro; 99,95</td><td>6,9</td><td>2026</td></tr>
        </tbody>
    </table>
</lib-table></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>sum</dt>
                    <dd>Op <code>&lt;lib-table&gt;</code>: totalenrij aan. Ook <code>data-sum="y"</code> op de component of de <code>&lt;table&gt;</code>; <code>data-sum="n"</code> zet hem uit. Het attribuut mag tijdens het gebruik worden gezet of weggehaald.</dd>
                    <dt>data-sum="n" op de th</dt>
                    <dd>Deze kolom niet optellen (bijvoorbeeld een gemiddelde of een cijfer).</dd>
                    <dt>data-sum="y" op de th</dt>
                    <dd>Wel optellen, ook als de kolom niet vanzelf meedoet; cellen zonder getal tellen als niets.</dd>
                    <dt>data-sum op een td</dt>
                    <dd>De op te tellen waarde als de zichtbare tekst iets anders is, bv. <code>data-sum="12.5"</code>.</dd>
                    <dt>Vanzelf niet opgeteld</dt>
                    <dd>Kolommen met tekst of percentages, <code>data-type="text"</code> of datum, koppen die een nummer zijn (ID, jaar, code, postcode of eindigend op nr of nummer) en waarden met een voorloopnul.</dd>
                </dl>
                <h4>Vanuit PHP</h4>
                <dl>
                    <dt>LibTable</dt>
                    <dd><code>$oTable-&gt;Sum = true;</code> en per kolomindex <code>$oTable-&gt;FieldSum = [3 =&gt; 'n'];</code></dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-table-groep">
        <div class="component-header">
            <h2>lib-table: onderliggende regels</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Regels die bij een hoofdregel horen (de blokken van een opleiding) staan eronder en klappen in en uit met het pijltje of een klik op de hoofdregel. Bij sorteren en filteren blijven ze bij hun hoofdregel.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><lib-table id="storybook_groepen" export="n" sum>
    <table>
        <thead>
            <tr>
                <th>Opleiding / groep</th>
                <th>Code</th>
                <th data-type="date">Start</th>
                <th>Cursus</th>
                <th data-type="number">Deelnemers</th>
            </tr>
        </thead>
        <tbody>
            <tr data-group="gz" data-group-open><td>Opleiding GZ-psycholoog</td><td>GZ2026-Z</td><td>8 juni 2026</td><td>Bezig</td><td>24</td></tr>
            <tr data-group-parent="gz"><td>Groepsdynamica</td><td>GZ2026-Z_GRDY</td><td>14 december 2026</td><td>Bezig</td><td>24</td></tr>
            <tr data-group-parent="gz"><td>Diagnostiek I</td><td>GZ2026-Z_DIA1</td><td>17 augustus 2026</td><td>Afgelopen</td><td>23</td></tr>
            <tr data-group-parent="gz"><td>Introductiedag</td><td>GZ2026-Z_INTR</td><td>8 juni 2026</td><td>Afgelopen</td><td>24</td></tr>
            <tr data-group="kp"><td>Opleiding Klinisch Psycholoog</td><td>KP2023</td><td>1 september 2023</td><td>Afgelopen</td><td>18</td></tr>
            <tr data-group-parent="kp"><td>Neuropsychologie</td><td>KP2023_NEUR</td><td>4 maart 2024</td><td>Afgelopen</td><td>18</td></tr>
            <tr><td>Schematherapie</td><td>ST-2025</td><td>4 februari 2025</td><td>Afgelopen</td><td>12</td></tr>
        </tbody>
    </table>
</lib-table></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>data-group="sleutel" op een tr</dt>
                    <dd>Deze regel is een hoofdregel. Zonder regels met dezelfde sleutel in <code>data-group-parent</code> krijgt hij geen pijltje.</dd>
                    <dt>data-group-parent="sleutel" op een tr</dt>
                    <dd>Deze regel hoort onder de hoofdregel met die sleutel; zet hem in de HTML direct onder die hoofdregel.</dd>
                    <dt>data-group-open op de hoofdregel</dt>
                    <dd>Uitgeklapt beginnen (het lopende onderdeel); anders ingeklapt. Wat de gebruiker kiest, gaat voor en blijft bewaard als de tabel een eigen <code>id</code> of <code>storage-key</code> heeft.</dd>
                    <dt>Met row-href</dt>
                    <dd>Een klik op de hoofdregel opent de link; alleen het pijltje klapt.</dd>
                    <dt>Totalen (sum)</dt>
                    <dd>De totalenrij telt alleen de hoofdregels en losse regels, niet de onderdelen: hier 24 + 18 + 12 = 54 deelnemers.</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-table-kaarten">
        <div class="component-header">
            <h2>lib-table: kaarten op een telefoon</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Op een telefoon (smaller dan 768px en een aanraakscherm) wordt elke regel een kaart: de eerste ingevulde velden, met het eerste als kop, de andere onder het pijltje. Erboven de kolomkoppen als knoppen (sorteren en filteren) en een regel naar <span class="storybook__em">Kolommen kiezen</span>, waar je kiest welke velden vooraan staan. Hier staat het voorbeeld met <code>kaarten</code> aan, zodat je het ook op de computer ziet; zonder dat attribuut blijft het daar een tabel.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><label class="demo-row"><lib-switch checked onchange="this.closest('.playground-preview').querySelector('lib-table').toggleAttribute('kaarten', this.checked)"></lib-switch> Als op een telefoon</label>
<lib-table id="storybook_kaarten" kaart-velden="3" kaarten>
    <table>
        <thead>
            <tr>
                <th>Deelnemer</th>
                <th>Groep</th>
                <th>Uitkomst</th>
                <th data-type="date">Datum verzoek</th>
                <th>Beoordelaar</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            <tr><td>Mark Bakker</td><td>GZ2025-E</td><td>Akkoord</td><td>12 maart 2026</td><td>Lisa Visser</td><td>Uitgevoerd</td></tr>
            <tr><td>Sanne Jansen</td><td>GZ2025-M</td><td>Nog niet beoordeeld</td><td>4 augustus 2026</td><td></td><td></td></tr>
            <tr><td></td><td>KP2026-A</td><td>Akkoord</td><td>5 december 2025</td><td>Anne de Vries</td><td>Uitgevoerd</td></tr>
        </tbody>
    </table>
</lib-table></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>kaart-velden="3"</dt>
                    <dd>Hoeveel velden er op de kaart staan, het eerste als kop (standaard 3). Een leeg veld telt niet: het volgende schuift op.</dd>
                    <dt>kaarten</dt>
                    <dd>Altijd kaarten, ook op een computer: voor een voorbeeld zoals hier (zet de schakelaar om). Op een telefoon is het niet nodig.</dd>
                    <dt>geen-kaarten</dt>
                    <dd>Ook op een telefoon een tabel die opzij schuift: voor een tabel waarin je kolommen vergelijkt, of een lijst met een eigen telefoonweergave.</dd>
                    <dt>Kolommen kiezen</dt>
                    <dd>Volgorde en zichtbaarheid van de kolommen bepalen welke velden vooraan op de kaart staan; een verborgen kolom staat er niet op, ook niet onder het pijltje.</dd>
                    <dt>Kaartweergave</dt>
                    <dd>In het menu achter de drie puntjes, onder een lijn na de export en na Kolommen kiezen, alleen op een telefoon: zet de kaarten uit (een tabel die opzij schuift) en weer aan. De keuze geldt per tabel en wordt onthouden (localStorage).</dd>
                    <dt>Met row-href</dt>
                    <dd>Een tik op de kaart opent de link; het pijltje klapt alleen open.</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-timepicker">
        <div class="component-header">
            <h2>lib-timepicker</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Tijdkiezer met uur/minuut selectie</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">Standaard:</span>
    <lib-timepicker name="tijd1"></lib-timepicker>
</div>
<div class="demo-row">
    <span class="demo-label">Met waarde:</span>
    <lib-timepicker name="tijd2" value="14:30"></lib-timepicker>
</div>
<div class="demo-row">
    <span class="demo-label">Met bereik:</span>
    <lib-timepicker name="tijd3" min="09:00" max="17:00" step="15"></lib-timepicker>
</div>
<div class="demo-row">
    <span class="demo-label">Readonly:</span>
    <lib-timepicker name="tijd4" value="09:00" readonly></lib-timepicker>
</div>
<div class="demo-row">
    <span class="demo-label">Disabled:</span>
    <lib-timepicker name="tijd5" value="09:00" disabled></lib-timepicker>
</div>
<div class="demo-row">
    <span class="demo-label">Verplicht (leeg):</span>
    <lib-timepicker name="tijd6" data-required="true" required></lib-timepicker>
</div>
<div class="demo-row">
    <span class="demo-label">Verplicht (met waarde):</span>
    <lib-timepicker name="tijd7" value="14:30" data-required="true" required></lib-timepicker>
</div>
<div class="demo-row">
    <span class="demo-label">Small:</span>
    <lib-timepicker name="tijd9" small></lib-timepicker>
    <lib-timepicker name="tijd10" small value="20:48"></lib-timepicker>
</div>

<p><span class="storybook__strong">In een formulier: ongeldige invoer</span> &mdash; tik <code>25:00</code> en verlaat het veld: de melding komt in het foutvlak, de ingetikte tekst blijft staan</p>
<form onsubmit="form_valid(this); return false">
    <div class="demo-row">
        <label class="demo-label" for="sbTpForm">Begintijd</label>
        <lib-timepicker id="sbTpForm" name="begintijd" value="09:00"></lib-timepicker>
        <button class="btn btn-primary">Bewaren</button>
    </div>
</form>

<p><span class="storybook__strong">Properties</span></p>
<div class="demo-row">
    <span class="demo-label">Property demo:</span>
    <lib-timepicker id="tpMethods" name="tijdMethods" value="14:30"></lib-timepicker>
</div>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#tpMethods').value='09:00'">set 09:00</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#tpMethods').value='17:45'">set 17:45</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#tpMethods').value=''">clear</button>
    <button class="btn btn-cancel" onclick="var tp=this.closest('.playground-preview').querySelector('#tpMethods'); libAlert('value: '+tp.value)">getValue()</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>name</dt>
                    <dd>Veldnaam voor formulier</dd>
                    <dt>value</dt>
                    <dd>Tijdwaarde (HH:mm formaat)</dd>
                    <dt>min</dt>
                    <dd>Minimum tijd</dd>
                    <dt>max</dt>
                    <dd>Maximum tijd</dd>
                    <dt>step</dt>
                    <dd>Stap in minuten (default: 1)</dd>
                    <dt>disabled</dt>
                    <dd>Schakel component uit (default: <code>false</code>)</dd>
                    <dt>readonly</dt>
                    <dd>Alleen lezen modus (default: <code>false</code>)</dd>
                    <dt>required</dt>
                    <dd>Verplicht veld (default: <code>false</code>)</dd>
                    <dt>data-required="true"</dt>
                    <dd>Verplicht met de rode streep links zolang het veld leeg is, zoals bij een gewone input. De streep ligt over de linkerrand: een verplicht veld is even groot als een gewoon veld.</dd>
                    <dt>small</dt>
                    <dd>Compacte variant (default: <code>false</code>)</dd>
                    <dt>Breedte</dt>
                    <dd>Het invoerveld is <code>6.75ch</code> breed (plus de binnenruimte): de hele placeholder <code>uu:mm</code> en een volledige tijd passen, ook bij een ander lettertype of een grotere letter. Bij 13px Trebuchet MS 59px, bij 16px 66px. <code>small</code> heeft een letter van 0,85 keer die van het veld en is daardoor ook smaller (13px: 51px, 16px: 57px).</dd>
                </dl>
                <h4>Verkorte invoer</h4>
                <dl>
                    <dt>Uur en minuten</dt>
                    <dd><code>9</code> en <code>9:</code> worden 09:00; <code>930</code> en <code>1730</code> worden 09:30 en 17:30; <code>9.3</code> en <code>9 3</code> worden 09:30. Een enkel cijfer als minuten telt als kwartier: <code>9:1</code> is 09:15, <code>9:3</code> is 09:30, <code>9:4</code> is 09:45.</dd>
                    <dt>Foutmelding</dt>
                    <dd>Een tijd buiten 00:00-23:59 of onleesbare invoer geeft de melding "'&lt;invoer&gt;' is geen geldige tijd (uu:mm)". In een formulier komt die als regel in het foutvlak van de validatie (<code>form_field_melding()</code>, <code>formval_nl.js</code>): de ingetikte tekst blijft staan en <code>form_valid()</code> houdt het versturen tegen tot de tijd klopt. Buiten een formulier gaat het veld terug naar de vorige waarde, met een melding van de browser die na 2,5 seconde verdwijnt.</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>change</dt>
                    <dd>Wordt getriggerd bij wijziging van tijd</dd>
                </dl>
                <h4>Opmaak</h4>
                <dl>
                    <dt>Eén stylesheet voor alle tijdvelden</dt>
                    <dd>De CSS staat één keer op de pagina (<code>adoptedStyleSheets</code>, gedeeld door alle tijdvelden), niet als <code>&lt;style&gt;</code> in elk veld. Een scherm met veel datum- en tijdvelden bouwt daardoor sneller op; zonder constructable stylesheets krijgt elk veld een eigen <code>&lt;style&gt;</code>.</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-tip">
        <div class="component-header">
            <h2>lib-tip</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Tips en tours met element highlighting en navigatie. Een weggeklikte tip of rondleiding blijft weg: in de CMA bewaard op de server (<code>/cma/api/user_tips.php</code>, per CMA-gebruiker), op een front-end in <code>localStorage</code> (daar is geen CMA-gebruiker). Anders instellen met <code>LibTip.configure({serverUrl: '…'})</code>.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <!-- Live demo -->
                <div class="component-demo">
                    <div class="demo-row">
                        <span class="demo-label">Enkele tip:</span>
                        <button class="btn btn-secondary" id="btnShowTip">Toon tip</button>
                    </div>
                    <div class="demo-row">
                        <span class="demo-label">Tour (3 stappen):</span>
                        <button class="btn btn-secondary" id="btnShowTour">Start tour</button>
                    </div>
                    <div class="demo-row">
                        <span class="demo-label">Sluiten/Reset:</span>
                        <button class="btn btn-secondary" id="btnCloseTip">Sluit huidige</button>
                        <button class="btn btn-secondary" id="btnResetTips">Reset skip list</button>
                    </div>
                </div>
                <!-- Code example -->
                <div class="code-block sb-pre">// Enkele tip tonen
LibTip.show({
    id: 'my-tip-id',
    target: '.my-element',
    title: 'Tip titel',
    content: 'Uitleg over de functie.',
    position: 'bottom'
});

// Tour starten
LibTip.tour('my-tour-id', [
    { target: '.step1', title: 'Stap 1', content: '...', position: 'right' },
    { target: '.step2', title: 'Stap 2', content: '...', position: 'bottom' }
]);

// Sluiten en resetten
LibTip.close();
LibTip.dismiss('my-tip-id');
LibTip.reset();</div>
            </div>
            <div class="component-options">
                <h4>API - LibTip.show(options)</h4>
                <dl>
                    <dt>id</dt>
                    <dd>Unieke ID voor skip/dismiss tracking</dd>
                    <dt>target</dt>
                    <dd>CSS selector voor doelelement (verplicht)</dd>
                    <dt>title</dt>
                    <dd>Tip titel</dd>
                    <dt>content</dt>
                    <dd>HTML inhoud van de tip</dd>
                    <dt>position</dt>
                    <dd>top | bottom | left | right (default: bottom)</dd>
                </dl>
                <h4>API - LibTip.tour(id, steps)</h4>
                <dl>
                    <dt>id</dt>
                    <dd>Unieke tour ID voor skip tracking</dd>
                    <dt>steps</dt>
                    <dd>Array van stappen met target, title, content, position</dd>
                </dl>
                <h4>API - Overige methoden</h4>
                <dl>
                    <dt>LibTip.close()</dt>
                    <dd>Sluit huidige tip/tour</dd>
                    <dt>LibTip.dismiss(id)</dt>
                    <dd>Markeer tip/tour als permanent gesloten</dd>
                    <dt>LibTip.isSkipped(id)</dt>
                    <dd>Check of tip/tour is overgeslagen (async)</dd>
                    <dt>LibTip.reset(id?)</dt>
                    <dd>Reset skip status (optioneel specifieke ID)</dd>
                </dl>
                <h4>Keyboard shortcuts</h4>
                <dl>
                    <dt>Escape</dt>
                    <dd>Sluit tip/tour</dd>
                    <dt>→ / Enter</dt>
                    <dd>Volgende stap (tour)</dd>
                    <dt>←</dt>
                    <dd>Vorige stap (tour)</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>tip-close</dt>
                    <dd>Wanneer tip/tour wordt gesloten</dd>
                </dl>
                <h4>Kenmerken</h4>
                <ul class="sb-pl16-m8-0-fsfssm-kleursecondary">
                    <li>Element highlighting met pulserende rand</li>
                    <li>Automatische viewport aanpassing</li>
                    <li>Skip list opslag per gebruiker (database)</li>
                    <li>Tour met stappen gauge en navigatie</li>
                    <li>Scroll target automatisch in view</li>
                </ul>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-toaster">
        <div class="component-header">
            <h2>lib-toaster</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Toast notificaties via libToast.info/success/warning/error/validation(). <code>libToast</code> bestaat op elke pagina met <code>library.js</code>: de eerste aanroep laadt <code>lib-toaster.js</code> zelf (net als <code>libAlert</code> en <code>lib-dialog.js</code>), dus een pagina hoeft het script niet zelf te laden.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <button class="btn btn-primary" onclick="libToast.info('Dit is een informatie toast')">Info toast</button>
    <button class="btn btn-primary" onclick="libToast.success('Succesvol opgeslagen!')">Succes toast</button>
    <button class="btn btn-primary" onclick="libToast.warning('Waarschuwing!')">Waarschuwing toast</button>
    <button class="btn btn-primary" onclick="libToast.error('Fout bij opslaan')">Fout toast</button>
    <button class="btn btn-primary" onclick="libToast.validation('Vul alle verplichte velden in: Naam')">Validatie toast</button>
</div>

<p><span class="storybook__strong">Methodes</span></p>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="libToast.info('Persistent toast', 0)">Persistent (0ms)</button>
    <button class="btn btn-secondary" onclick="libToast.success('Opgeslagen. <a href=\'#lib-toaster\'>Naar de lijst</a>', {html: true, duration: 8000})">Met link (html)</button>
    <button class="btn btn-secondary" onclick="libToast.warning('De website wordt bijgewerkt.', {id: 'demo', duration: 0})">Met id: waarschuwing</button>
    <button class="btn btn-secondary" onclick="libToast.success('De website is weer beschikbaar.', {id: 'demo'})">Met id: vervolg</button>
    <button class="btn btn-secondary" onclick="libToast.configure({position:'bottom-right'}); libToast.info('Rechtsonder!')">Positie: bottom-right</button>
    <button class="btn btn-secondary" onclick="libToast.configure({position:'top-right'}); libToast.info('Rechtsboven (standaard)')">Positie: top-right</button>
    <button class="btn btn-cancel" onclick="libToast.clear()">clear()</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Posities</h4>
                <dl>
                    <dt>top-right</dt>
                    <dd>Rechtsboven (standaard)</dd>
                    <dt>top-left</dt>
                    <dd>Linksboven</dd>
                    <dt>top-center</dt>
                    <dd>Midden boven</dd>
                    <dt>bottom-right</dt>
                    <dd>Rechtsonder</dd>
                    <dt>bottom-left</dt>
                    <dd>Linksonder</dd>
                    <dt>bottom-center</dt>
                    <dd>Midden onder</dd>
                </dl>
                <h4>Methoden (libToast)</h4>
                <dl>
                    <dt>show(msg, type, duration?)</dt>
                    <dd>Toon een toast waarvan het type een variabele is (een onbekend type wordt info). Gebruik dit in plaats van een eigen <code>libToast[type]</code>-omhulling.</dd>
                    <dt>duration of { duration, html, id }</dt>
                    <dd>Bij elke methode mag in plaats van de duur een object staan. <code>html: true</code> zet de melding als HTML neer, bijvoorbeeld met een link: <code>libToast.success('Opgeslagen. &lt;a href="…"&gt;Naar de lijst&lt;/a&gt;', {html: true, duration: 8000})</code>. Script, style, iframe, <code>on…</code>-attributen en <code>javascript:</code>-links gaan eruit. Geef een melding met een link een langere duur (of <code>0</code>), anders is hij weg voor iemand kan klikken. Zonder <code>html</code> blijft de melding tekst. Een melding met <code>id</code> vervangt de vorige met dezelfde id: bij een voorval dat vaker gemeld wordt blijft er één staan, en een vervolg vervangt de eerste melding (<code>libToast.warning('De website wordt bijgewerkt.', {id: 'onderhoud', duration: 0})</code>, later <code>libToast.success('De website is weer beschikbaar.', {id: 'onderhoud'})</code>).</dd>
                    <dt>info(msg, duration?)</dt>
                    <dd>Toon info toast</dd>
                    <dt>success(msg, duration?)</dt>
                    <dd>Toon succes toast</dd>
                    <dt>warning(msg, duration?)</dt>
                    <dd>Toon waarschuwing toast</dd>
                    <dt>error(msg, duration?)</dt>
                    <dd>Toon fout toast</dd>
                    <dt>validation(msg, duration?)</dt>
                    <dd>Toon validatie toast: neutraal, formulier-icoon — de invoer vraagt aandacht, er ging niets mis</dd>
                    <dt>clear()</dt>
                    <dd>Verwijder alle toasts</dd>
                    <dt>configure(options)</dt>
                    <dd>Configureer positie en duur</dd>
                </dl>
                <h4>Opties</h4>
                <dl>
                    <dt>duration</dt>
                    <dd>Auto-dismiss in ms (default: 4000, 0 = blijft)</dd>
                </dl>
            </div>
        </div>
    </section>


    <!-- ================================================================ -->
    <!-- LIBRARY FUNCTIES -->
    <!-- ================================================================ -->

    <section class="component-section" id="formuliervalidatie">
        <div class="component-header">
            <h2>Formuliervalidatie</h2>
            <span class="tag lib">library</span>
            <p class="component-description">De ene validatie van invoerformulieren, ook op de front-end: <code>form_valid(form)</code> uit <code>library/formval_nl.js</code>. Bij versturen maakt hij zelf een vlak met wat nog aandacht vraagt, boven de rij van het eerste invoerveld (in een tabel een eigen rij over alle kolommen), en haalt het weg als alles klopt. Er staat niets voor klaar in de pagina. Geen eigen controles in JS, geen <code>libAlert('Vul … in')</code>, geen foutvakjes per veld.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><p><span class="storybook__strong">Tabelformulier: verplichte velden en een soort controle</span> &mdash; druk op Bewaren zonder iets in te vullen, vul dan een veld in en verlaat het: zijn regel verdwijnt</p>
<form onsubmit="form_valid(this); return false">
    <table>
        <tr><td><label for="sb_fv_naam">Naam</label></td><td><input id="sb_fv_naam" name="naam" required></td></tr>
        <tr><td><label for="sb_fv_mail">E-mailadres</label></td><td><input id="sb_fv_mail" name="mail" type="email" required></td></tr>
        <tr><td><label for="sb_fv_pc">Postcode</label></td><td><input id="sb_fv_pc" name="postcode" data-validation-type="postcode"></td></tr>
        <tr><td><span id="sb_fv_soort">Soort</span></td><td role="radiogroup" aria-labelledby="sb_fv_soort">
            <label><input type="radio" name="soort" value="a" required> Supervisor</label>
            <label><input type="radio" name="soort" value="b" required> Leertherapeut</label></td></tr>
        <tr><td></td><td><button class="btn btn-primary">Bewaren</button></td></tr>
    </table>
</form>

<p><span class="storybook__strong">Controle over meer velden</span> &mdash; <code>data-validation</code> op het formulier met <code>form_valid_add_error()</code>; een eigen tekst omdat hij iets zegt wat de standaard niet zegt</p>
<form onsubmit="form_valid(this); return false" data-validation="sbFvDatums(form)">
    <p><label for="sb_fv_van">Startdatum</label> <input id="sb_fv_van" name="van" data-validation-type="datum" value="12-11-2026" required></p>
    <p><label for="sb_fv_tot">Einddatum</label> <input id="sb_fv_tot" name="tot" data-validation-type="datum" value="01-11-2026" required></p>
    <p><button class="btn btn-primary">Bewaren</button></p>
</form>
<script>
window.sbFvDatums = function (form) {
    var d = function (v) { var p = v.split('-'); return new Date(p[2], p[1] - 1, p[0]); };
    if (form.van.value && form.tot.value && d(form.tot.value) < d(form.van.value)) {
        form_valid_add_error(form.tot, '<span class="libval__strong">Einddatum</span> ligt vóór de startdatum', 'Einddatum vóór startdatum');
    }
};
</script>

<p><span class="storybook__strong">Fouten van de server</span> (formulier dat met fetch bewaart) &mdash; <code>form_errors_show(form, fouten)</code>, ook meer meldingen voor één veld en een melding zonder veld</p>
<form id="sb_fv_server" onsubmit="return false">
    <p><label for="sb_fv_big">BIG-nummer</label> <input id="sb_fv_big" name="big" value="1234"></p>
    <p><label for="sb_fv_plaats">Plaats</label> <input id="sb_fv_plaats" name="plaats" value="Amsterdam"></p>
    <p><button type="button" class="btn btn-primary" onclick="form_errors_show(this.form, {big: ['Een BIG-nummer heeft 11 cijfers.', 'BIG-nummer is niet gevonden in het BIG-register.'], '': 'Bewaren is mislukt; probeer het later opnieuw.'})">Bewaren (server meldt fouten)</button>
    <button type="button" class="btn btn-secondary" onclick="form_errors_show(this.form, {})">Wissen</button></p>
</form></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Op het veld</h4>
                <dl>
                    <dt>required / data-required="J"</dt>
                    <dd>Verplicht. Met <code>required</code> zet de validatie <code>novalidate</code> en neemt het versturen over (alleen als het formulier verplichte velden heeft)</dd>
                    <dt>&lt;label for&gt; / aria-labelledby / data-label</dt>
                    <dd>De naam in de melding: het label van het veld, bij een keuzegroep de kop van de groep (<code>aria-labelledby</code>), een label om het veld heen, of <code>data-label</code></dd>
                    <dt>data-validation-type</dt>
                    <dd><code>number</code>, <code>email</code> (ook <code>type="email"</code>), <code>datum</code>, <code>time</code>/<code>tijd</code>, <code>postcode</code>, <code>huisnummer_met_toevoeging</code>, <code>adres</code>, <code>url</code> …</dd>
                    <dt>data-length / data-length-max</dt>
                    <dd>Precies of hoogstens zoveel tekens</dd>
                    <dt>disabled / fieldset[disabled]</dt>
                    <dd>Wordt overgeslagen: gaat niet mee met het formulier</dd>
                </dl>
                <h4>Functies</h4>
                <dl>
                    <dt>form_valid(form)</dt>
                    <dd>Valideert, toont het vlak (of haalt het weg) en zet de focus op het eerste foute veld; geeft true/false</dd>
                    <dt>form_valid_add_error(veld, html, kort)</dt>
                    <dd>Een eigen melding, in <code>data-validation="fn(form)"</code> op het formulier. <code>veld</code> mag <code>null</code> zijn (regel zonder veld)</dd>
                    <dt>form_errors_show(form, fouten)</dt>
                    <dd>Meldingen van de server: <code>{veld: 'melding'}</code>, <code>{veld: ['melding 1', 'melding 2']}</code>, <code>{'': 'zonder veld'}</code>. Tekst, geen HTML. <code>{}</code> haalt het vlak weg</dd>
                    <dt>form_field_melding(veld, melding)</dt>
                    <dd>Een veld (webcomponent) meldt zelf ongeldige invoer, buiten <code>form_valid</code> om: een regel in het vlak, en versturen wacht tot hij hersteld is. <code>''</code> = weer goed (de regel verdwijnt). Gebruikt door <code>lib-datepicker</code> en <code>lib-timepicker</code></dd>
                    <dt>form_single_submit(form, knopId)</dt>
                    <dd>Met <code>data-validate="true"</code> op de knop: eerst <code>form_valid</code>, en geen dubbele verzending (front-end, <code>general.js</code>)</dd>
                </dl>
                <h4>Gedrag</h4>
                <ul class="sb-fsfont-size-kleurseconda-124b5">
                    <li>Het vlak komt pas bij versturen, niet tijdens het eerste invullen</li>
                    <li>Een veld kan meer meldingen hebben: elke melding een eigen regel</li>
                    <li>Na het verlaten van een hersteld veld verdwijnt zijn regel (met de laatste het hele vlak); bij een klik direct erna, zodat die klik de knop niet mist. Bij opnieuw versturen wordt de lijst opnieuw opgebouwd</li>
                    <li>Een regel is een knop: hij brengt het veld in beeld (ook in een ander tabblad)</li>
                    <li>Een ongeldig veld krijgt alleen een rode rand, geen icoon</li>
                    <li>Meldingen zijn de standaardtekst (<span class="storybook__em">Naam is niet ingevuld</span>, <span class="storybook__em">… is niet geselecteerd</span>, <span class="storybook__em">… is niet aangevinkt</span>), behalve als een eigen tekst iets toevoegt (<span class="storybook__em">Een BIG-nummer heeft 11 cijfers</span>). Niet: <span class="storybook__em">Vul dit in</span>, <span class="storybook__em">Maak een keuze</span></li>
                    <li>De server controleert altijd zelf ook</li>
                </ul>
            </div>
        </div>
    </section>

    <section class="component-section" id="libAlert">
        <div class="component-header">
            <h2>libAlert</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Toon een melding aan de gebruiker. Retourneert een Promise die resolved wanneer de gebruiker de dialoog sluit.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><p><span class="storybook__strong">Type varianten</span></p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libAlert('Bestand opgeslagen')">Info (standaard)</button>
    <button class="btn btn-primary" onclick="libAlert('Actie voltooid', {type:'success', title:'Gelukt'})">Success</button>
    <button class="btn btn-primary" onclick="libAlert('Let op: sessie verloopt over 5 minuten', {type:'warning', title:'Waarschuwing'})">Warning</button>
    <button class="btn btn-primary" onclick="libAlert('Fout bij opslaan van het formulier', {type:'danger', title:'Fout'})">Danger</button>
</div>

<p><span class="storybook__strong">Aangepaste knoptekst</span></p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libAlert('Export is gereed', {title:'Download', buttonText:'Sluiten', type:'success'})">Aangepaste knop</button>
</div>

<p><span class="storybook__strong">HTML inhoud</span></p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libAlert('&lt;p&gt;Gebruik &lt;strong&gt;Ctrl+S&lt;/strong&gt; om op te slaan.&lt;/p&gt;&lt;p&gt;Of klik op de &lt;em&gt;Opslaan&lt;/em&gt; knop in de toolbar.&lt;/p&gt;', {title:'Tip', html:true})">HTML melding</button>
</div>

<p><span class="storybook__strong">Technische details (inklapbaar)</span></p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libAlert('Kan het bestand niet opslaan', {type:'danger', title:'Fout', details:'Error: EPERM - permission denied\nPath: /var/data/export.csv\nTimestamp: 2026-02-09T08:42:00Z'})">Met details</button>
</div>

<p><span class="storybook__strong">Breder venster</span> (<code>width</code>)</p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libAlert('&lt;p&gt;Ingelezen:&lt;/p&gt;&lt;ul&gt;&lt;li&gt;12 rijen bijgewerkt&lt;/li&gt;&lt;li&gt;3 rijen nieuw&lt;/li&gt;&lt;li&gt;1 rij overgeslagen: de datum 31-02-2027 bestaat niet&lt;/li&gt;&lt;/ul&gt;', {title:'Excel ingelezen', width:560, html:true})">Breed (560px)</button>
</div>

<p><span class="storybook__strong">Await / chaining</span></p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libAlert('Stap 1: Eerste melding').then(() => libAlert('Stap 2: Tweede melding', {type:'success', title:'Voltooid'}))">Chained alerts</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Signatuur</h4>
                <dl>
                    <dt>libAlert(message, options?)</dt>
                    <dd>Alias voor LibDialog.alert()</dd>
                </dl>
                <h4>Parameters</h4>
                <dl>
                    <dt>message</dt>
                    <dd>De melding die wordt getoond (string of HTML)</dd>
                    <dt>options.title</dt>
                    <dd>Titel van de dialoog (default: 'Melding')</dd>
                    <dt>options.type</dt>
                    <dd>'info' | 'warning' | 'danger' | 'success' (default: 'info')</dd>
                    <dt>options.buttonText</dt>
                    <dd>Tekst op de knop (default: 'OK')</dd>
                    <dt>options.html</dt>
                    <dd>true = message als HTML renderen (auto-detect als niet opgegeven)</dd>
                    <dt>options.details</dt>
                    <dd>Technische details in een inklapbare sectie</dd>
                    <dt>options.size / options.width / options.maxHeight</dt>
                    <dd>Grootte van het venster (ook bij libConfirm en libPrompt): <code>size</code> zoals op <code>lib-dialog</code>, <code>width</code> en <code>maxHeight</code> als getal (px) of CSS-lengte, bv. <code>{width: 560}</code> voor een melding met een lijst</dd>
                </dl>
                <h4>Return</h4>
                <dl>
                    <dt>Promise&lt;void&gt;</dt>
                    <dd>Resolved wanneer de gebruiker op OK klikt of Escape drukt</dd>
                </dl>
                <h4>Gedrag</h4>
                <ul class="sb-fsfont-size-kleurseconda-124b5">
                    <li>Dialoog is <span class="storybook__strong">closable</span> &mdash; sluitbaar via Escape, backdrop-klik of knop</li>
                    <li>HTML in message wordt automatisch gedetecteerd, tenzij <code>html</code> expliciet is opgegeven</li>
                    <li>Bij <code>details</code> wordt de dialoog groter (size: medium i.p.v. small)</li>
                </ul>
            </div>
        </div>
    </section>

    <section class="component-section" id="libConfirm">
        <div class="component-header">
            <h2>libConfirm</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Toon een bevestigingsdialoog. Retourneert een Promise met true (bevestigd) of false (geannuleerd).</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><p><span class="storybook__strong">De knop zegt wat er gebeurt</span> &mdash; geen Ja/Nee: <code>confirmText</code> is de actie, Annuleren staat links en grijs, de actie rechts</p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libConfirm('Deze export starten?', {title:'Exporteren', confirmText:'Exporteren', cancelText:'Annuleren'}).then(ok => libToast.info(ok ? 'Geëxporteerd' : 'Geannuleerd'))">Met actieknop</button>
    <button class="btn btn-secondary" onclick="libConfirm('Zonder confirmText: de terugval.').then(ok => libToast.info(ok ? 'Doorgegaan' : 'Geannuleerd'))">Zonder confirmText (Doorgaan)</button>
</div>

<p><span class="storybook__strong">Type varianten</span></p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libConfirm('Dit record verwijderen?', {type:'danger', title:'Verwijderen', confirmText:'Verwijderen', cancelText:'Annuleren'}).then(ok => libAlert(ok ? 'Verwijderd' : 'Geannuleerd'))">Danger</button>
    <button class="btn btn-primary" onclick="libConfirm('De deelnemers een herinnering sturen?', {type:'info', title:'Herinnering', confirmText:'Versturen', cancelText:'Annuleren'}).then(ok => libAlert(ok ? 'Verstuurd' : 'Geannuleerd'))">Info</button>
</div>

<p><span class="storybook__strong">Aangepaste knopteksten</span></p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libConfirm('De aanvraag indienen? Daarna kun je hem niet meer wijzigen.', {title:'Indienen', confirmText:'Indienen', cancelText:'Annuleren'}).then(ok => libAlert(ok ? 'Ingediend' : 'Geannuleerd'))">Indienen</button>
    <button class="btn btn-primary" onclick="libConfirm('Alle geselecteerde items archiveren?', {title:'Archiveren', confirmText:'Archiveren', cancelText:'Annuleren', type:'info'}).then(ok => libAlert(ok ? 'Gearchiveerd' : 'Geannuleerd'))">Archiveren</button>
</div>

<p><span class="storybook__strong">HTML inhoud</span></p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libConfirm('&lt;p&gt;U staat op het punt &lt;strong&gt;3 records&lt;/strong&gt; te verwijderen.&lt;/p&gt;&lt;p style=\'color:var(--color-error)\'&gt;Dit kan niet ongedaan worden gemaakt.&lt;/p&gt;', {type:'danger', title:'Definitief verwijderen', html:true, confirmText:'Verwijderen', cancelText:'Annuleren'}).then(ok => libAlert(ok ? 'Verwijderd' : 'Geannuleerd'))">HTML bevestiging</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Signatuur</h4>
                <dl>
                    <dt>libConfirm(message, options?)</dt>
                    <dd>Alias voor LibDialog.confirm()</dd>
                </dl>
                <h4>Parameters</h4>
                <dl>
                    <dt>message</dt>
                    <dd>De vraag die wordt getoond (string of HTML)</dd>
                    <dt>options.title</dt>
                    <dd>Titel van de dialoog (default: 'Bevestigen')</dd>
                    <dt>options.confirmText</dt>
                    <dd>De actie op de knop: 'Verwijderen', 'Indienen', 'Opslaan' &mdash; geen Ja/OK. Rechts, in de kleur van de hoofdknop. Zonder: 'Doorgaan'</dd>
                    <dt>options.cancelText</dt>
                    <dd>De knop die niets doet (default: 'Annuleren'), links en grijs</dd>
                    <dt>options.type</dt>
                    <dd>'info' | 'warning' | 'danger' (default: 'warning')</dd>
                    <dt>options.html</dt>
                    <dd>true = message als HTML renderen (auto-detect als niet opgegeven)</dd>
                    <dt>options.confirmClass</dt>
                    <dd>Extra klasse op de actieknop, voor de opmaak van de site: een icoon per soort knop (bv. <code>btn-delete</code>, <code>btn-save</code>). Ook bij libPrompt; bij libChoice <code>class</code> per knop</dd>
                </dl>
                <h4>Return</h4>
                <dl>
                    <dt>Promise&lt;boolean&gt;</dt>
                    <dd>true bij bevestigen, false bij annuleren</dd>
                </dl>
                <h4>Gedrag</h4>
                <ul class="sb-fsfont-size-kleurseconda-124b5">
                    <li>Dialoog is <span class="storybook__strong">niet closable</span> &mdash; Escape en backdrop-klik zijn uitgeschakeld</li>
                    <li>Gebruiker <span class="storybook__em">moet</span> een keuze maken via een van de twee knoppen</li>
                    <li>Enter-toets bevestigt de actie</li>
                </ul>
            </div>
        </div>
    </section>

    <section class="component-section" id="libPrompt">
        <div class="component-header">
            <h2>libPrompt</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Toon een invoerdialoog met een tekstveld. Retourneert de ingevoerde waarde of null bij annuleren.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><p><span class="storybook__strong">Standaard tekstinvoer</span></p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libPrompt('Wat is je naam?', {title:'Naam', placeholder:'Typ je naam…', confirmText:'Opslaan'}).then(v => v !== null ? libAlert('Hallo, ' + v + '!', {type:'success'}) : libAlert('Geannuleerd'))">Tekst prompt</button>
</div>

<p><span class="storybook__strong">Met standaardwaarde</span></p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libPrompt('Bestandsnaam:', {title:'Hernoemen', defaultValue:'document.pdf', placeholder:'Bestandsnaam...'}).then(v => v !== null ? libAlert('Hernoemd naar: ' + v, {type:'success'}) : libAlert('Geannuleerd'))">Met defaultValue</button>
</div>

<p><span class="storybook__strong">Verplicht veld (required)</span></p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libPrompt('E-mailadres:', {title:'Inschrijven', inputType:'email', required:true, placeholder:'naam@voorbeeld.nl', confirmText:'Inschrijven', cancelText:'Annuleren'}).then(v => v !== null ? libAlert('Ingeschreven: ' + v, {type:'success'}) : libAlert('Geannuleerd'))">Verplicht e-mail</button>
</div>

<p><span class="storybook__strong">Multiline (textarea)</span></p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libPrompt('Opmerking:', {title:'Notitie toevoegen', multiline:true, placeholder:'Typ je opmerking…', confirmText:'Toevoegen'}).then(v => v !== null ? libAlert('Opmerking opgeslagen', {type:'success'}) : libAlert('Geannuleerd'))">Multiline</button>
</div>

<p><span class="storybook__strong">Numerieke invoer</span></p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libPrompt('Aantal:', {title:'Hoeveelheid', inputType:'number', defaultValue:'1', confirmText:'Toepassen'}).then(v => v !== null ? libAlert('Aantal: ' + v) : libAlert('Geannuleerd'))">Nummer invoer</button>
</div>

<p><span class="storybook__strong">Aangepaste knopteksten en type</span></p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libPrompt('Reden van afwijzing:', {title:'Afwijzen', type:'danger', multiline:true, required:true, confirmText:'Afwijzen', cancelText:'Annuleren', placeholder:'Geef een reden op...'}).then(v => v !== null ? libAlert('Afgewezen met reden: ' + v, {type:'danger'}) : libAlert('Geannuleerd'))">Danger prompt</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Signatuur</h4>
                <dl>
                    <dt>libPrompt(message, options?)</dt>
                    <dd>Alias voor LibDialog.prompt()</dd>
                </dl>
                <h4>Parameters</h4>
                <dl>
                    <dt>message</dt>
                    <dd>De vraag/label boven het invoerveld (string)</dd>
                    <dt>options.title</dt>
                    <dd>Titel van de dialoog (default: 'Invoer')</dd>
                    <dt>options.defaultValue</dt>
                    <dd>Vooraf ingevulde waarde (default: '')</dd>
                    <dt>options.placeholder</dt>
                    <dd>Placeholder tekst in het veld (default: '')</dd>
                    <dt>options.confirmText</dt>
                    <dd>De actie op de knop, bv. 'Opslaan', 'Hernoemen' (default: 'Doorgaan'; geen OK)</dd>
                    <dt>options.cancelText</dt>
                    <dd>Tekst annuleerknop (default: 'Annuleren')</dd>
                    <dt>options.type</dt>
                    <dd>'info' | 'warning' | 'danger' | 'success' (default: 'info')</dd>
                    <dt>options.inputType</dt>
                    <dd>'text' | 'number' | 'email' | 'password' | etc. (default: 'text')</dd>
                    <dt>options.required</dt>
                    <dd>true = veld moet ingevuld zijn om te bevestigen (default: false)</dd>
                    <dt>options.multiline</dt>
                    <dd>true = textarea i.p.v. input (default: false)</dd>
                </dl>
                <h4>Return</h4>
                <dl>
                    <dt>Promise&lt;string|null&gt;</dt>
                    <dd>De ingevoerde waarde, of null bij annuleren</dd>
                </dl>
                <h4>Gedrag</h4>
                <ul class="sb-fsfont-size-kleurseconda-124b5">
                    <li>Dialoog is <span class="storybook__strong">closable</span> &mdash; Escape, sluitknop en backdrop-klik sluiten de dialoog (retourneert null)</li>
                    <li>Enter-toets in het invoerveld bevestigt (behalve bij multiline)</li>
                    <li>Bij <code>required:true</code> wordt het veld rood gemarkeerd met foutmelding bij leeg bevestigen</li>
                    <li>Het invoerveld krijgt automatisch focus bij openen</li>
                </ul>
            </div>
        </div>
    </section>

    <section class="component-section" id="libChoice">
        <div class="component-header">
            <h2>libChoice</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Een vraag met meer dan twee antwoorden: één knop per antwoord. Retourneert een Promise met de <code>value</code> van de gekozen knop, of <code>null</code> bij sluiten. Voor twee antwoorden is <code>libConfirm</code> er.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><p><span class="storybook__strong">Drie keuzes en annuleren</span></p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libChoice('Deze afspraak hoort bij een reeks. Wat wil je wijzigen?', {title:'Herhalende afspraak', buttons:[{label:'Annuleren', value:null, cancel:true}, {label:'Alleen deze', value:'deze'}, {label:'Deze en volgende', value:'volgende'}, {label:'Alle', value:'alle', primary:true}]}).then(v => libToast.info('Gekozen: ' + v))">Herhalende afspraak</button>
</div>

<p><span class="storybook__strong">Twee acties en annuleren</span> &mdash; Annuleren links en grijs, de acties rechts</p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libChoice('In welk formaat wil je de documenten downloaden?', {title:'Downloaden', buttons:[{label:'Annuleren', value:null, cancel:true}, {label:'ZIP archief', value:'zip', primary:true}, {label:'Word bestand', value:'word'}]}).then(v => libToast.info('Gekozen: ' + v))">Downloadformaat</button>
</div>

<p><span class="storybook__strong">Teksten als knoppen, verplicht kiezen</span> &mdash; <code>closable:false</code>: geen X en geen Escape</p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libChoice('In welk formaat exporteren?', {title:'Exporteren', buttons:['Excel', 'CSV', 'PDF'], closable:false}).then(v => libToast.info('Gekozen: ' + v))">Exportformaat</button>
</div>

<p><span class="storybook__strong">Breder venster</span> &mdash; <code>width</code>, zoals bij libAlert en libConfirm</p>
<div class="demo-row">
    <button class="btn btn-primary" onclick="libChoice('Er staan al 3 deelnemers op deze plek ingeschreven. Wat wil je met de nieuwe inschrijving doen?', {title:'Dubbele inschrijving', type:'warning', width:560, buttons:[{label:'Annuleren', value:null, cancel:true}, {label:'Op de wachtlijst', value:'wachtlijst'}, {label:'Toch inschrijven', value:'inschrijven', primary:true}]}).then(v => libToast.info('Gekozen: ' + v))">Met breedte</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Signatuur</h4>
                <dl>
                    <dt>libChoice(message, options)</dt>
                    <dd>Alias voor LibDialog.choice(); bestaat op elke pagina met <code>library.js</code> (laadt lib-dialog zelf)</dd>
                </dl>
                <h4>Parameters</h4>
                <dl>
                    <dt>options.buttons</dt>
                    <dd><code>{label, value, primary, cancel}</code>, of een tekst (dan is de waarde de tekst). <code>cancel</code> = Annuleren: grijs en altijd links. De andere knoppen zijn acties: rechts, in de kleur van de hoofdknop, in de opgegeven volgorde. <code>primary</code> = de knop onder Enter</dd>
                    <dt>options.title</dt>
                    <dd>Titel (default: 'Kiezen')</dd>
                    <dt>options.type</dt>
                    <dd>'info' | 'warning' | 'danger' | 'success' (default: 'info')</dd>
                    <dt>options.closable</dt>
                    <dd>false = geen X en geen Escape: er moet een knop gekozen worden (default: true)</dd>
                    <dt>options.size / width / maxHeight</dt>
                    <dd>Zoals bij libAlert; meer dan drie knoppen: standaard <code>medium</code></dd>
                    <dt>options.html</dt>
                    <dd>Bericht als HTML (default: zelf herkend, zoals bij libConfirm)</dd>
                </dl>
                <h4>Return</h4>
                <dl>
                    <dt>Promise&lt;*&gt;</dt>
                    <dd>De <code>value</code> van de gekozen knop; Enter = de hoofdknop; X of Escape = null</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="data-confirm">
        <div class="component-header">
            <h2>data-confirm</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Eerst bevestigen, dan pas de link, de knop of het formulier: <code>data-confirm="vraag"</code>, zonder eigen JavaScript. De vraag is een libConfirm. <code>library.js</code> regelt het op elke pagina.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><p><span class="storybook__strong">Link</span></p>
<div class="demo-row">
    <a href="#data-confirm" data-confirm="Deze afspraak verwijderen?" data-confirm-type="danger" data-confirm-ok="Verwijderen" data-confirm-cancel="Annuleren" onclick="libToast.success('De link wordt gevolgd')">Afspraak verwijderen</a>
</div>

<p><span class="storybook__strong">Formulier</span> &mdash; eerst de validatie (laat Naam leeg), daarna de vraag</p>
<form class="sb-dc-form" onsubmit="return form_valid(this)" data-confirm="De aanvraag versturen?" data-confirm-ok="Versturen" data-confirm-cancel="Annuleren">
    <div class="demo-row">
        <label class="demo-label" for="sbDcNaam">Naam</label>
        <input id="sbDcNaam" name="naam" required>
        <button class="btn btn-primary">Versturen</button>
    </div>
</form>

<p><span class="storybook__strong">Alleen op één knop</span> &mdash; Opslaan vraagt niets, Verwijderen wel</p>
<form class="sb-dc-form">
    <div class="demo-row">
        <button class="btn btn-primary" name="actie" value="opslaan">Opslaan</button>
        <button class="btn btn-cancel" name="actie" value="verwijderen" data-confirm="Dit record verwijderen?" data-confirm-ok="Verwijderen" data-confirm-type="danger">Verwijderen</button>
    </div>
</form>
<script>
// Alleen voor het voorbeeld: wat echt verstuurd zou worden als toast, in plaats van de pagina te verlaten (op window: ná data-confirm).
if (!window.sbDcVoorbeeld) {
    window.sbDcVoorbeeld = true;
    window.addEventListener('submit', function (e) {
        if (!e.target.classList.contains('sb-dc-form') || e.defaultPrevented) return;
        e.preventDefault();
        libToast.success('Verstuurd' + (e.submitter && e.submitter.value ? ' met: ' + e.submitter.value : ''));
    });
}
</script></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>data-confirm</dt>
                    <dd>De vraag. Op <code>&lt;a&gt;</code>, <code>&lt;button&gt;</code>, <code>&lt;input type="submit|button"&gt;</code> of <code>&lt;form&gt;</code></dd>
                    <dt>data-confirm-ok / data-confirm-cancel</dt>
                    <dd>Knopteksten: de actie ('Verwijderen', 'Indienen') en de knop die niets doet (default: 'Doorgaan' / 'Annuleren'). Geef <code>data-confirm-ok</code> altijd mee</dd>
                    <dt>data-confirm-title</dt>
                    <dd>Titel (default: 'Bevestigen')</dd>
                    <dt>data-confirm-type</dt>
                    <dd>'info' | 'warning' | 'danger' (default: 'warning')</dd>
                    <dt>data-confirm-class</dt>
                    <dd>Extra klasse op de actieknop (confirmClass), bv. <code>btn-delete</code>: de site geeft een knop per soort een icoon</dd>
                </dl>
                <h4>Gedrag</h4>
                <ul class="sb-fsfont-size-kleurseconda-124b5">
                    <li>Een formulier valideert eerst; de vraag komt alleen als het verstuurd zou worden. Na "ja" gaat het opnieuw door de <code>onsubmit</code> en wordt het verstuurd met dezelfde knop</li>
                    <li>Een <code>onsubmit</code> die het versturen zelf tegenhoudt (bewaren via fetch) krijgt geen vraag: roep daar zelf <code>libConfirm</code> aan</li>
                    <li><code>form.submit()</code> uit JavaScript gaat buiten de vraag om (de browser geeft dan geen submit-event)</li>
                    <li>Een link of gewone knop: de klik (en een <code>onclick</code> erop) wacht op het antwoord</li>
                </ul>
            </div>
        </div>
    </section>

    <section class="component-section" id="liblog">
        <div class="component-header">
            <h2>libLog</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Gecentraliseerde logging-API: onderschept console.*, batched naar de server (log.php), respecteert debug-mode</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><p><span class="storybook__strong">Basis-logging</span></p>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="libLog.debug('Debug-bericht uit de storybook', {source:'storybook'}); libToast.info('libLog.debug() aangeroepen — bekijk de console en /cma/api/log.php')">libLog.debug()</button>
    <button class="btn btn-secondary" onclick="libLog.info('Info-bericht', {action:'demo'}); libToast.info('libLog.info() aangeroepen')">libLog.info()</button>
    <button class="btn btn-secondary" onclick="libLog.warning('Trage query gedetecteerd', {ms:850}); libToast.warning('libLog.warning() aangeroepen')">libLog.warning()</button>
    <button class="btn btn-cancel" onclick="libLog.error('Demo-fout ter illustratie', {context:'storybook button'}); libToast.error('libLog.error() aangeroepen — verschijnt ook in het error-paneel')">libLog.error()</button>
</div>

<p><span class="storybook__strong">Server-buffer beheren</span></p>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="libLog.flush(); libToast.info('Buffer naar server geflusht')">flush()</button>
    <button class="btn btn-secondary" onclick="libAlert('Request-ID: ' + libLog.getRequestId())">getRequestId()</button>
    <button class="btn btn-secondary" onclick="libAlert('Debug-mode: ' + (libLog.isDebug() ? 'aan' : 'uit'))">isDebug()</button>
    <button class="btn btn-secondary" onclick="libAlert('Config:\n' + JSON.stringify(libLog.getConfig(), null, 2))">getConfig()</button>
</div>

<p><span class="storybook__strong">Bypass de interceptor (originele console)</span></p>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="libLog.console.log('Direct naar de echte console — niet via libLog'); libToast.info('Direct naar console.log()')">libLog.console.log()</button>
</div>

<p><span class="storybook__strong">Niveau wijzigen</span></p>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="libLog.setDebug(true); libToast.success('Debug-mode aangezet (deze sessie)')">setDebug(true)</button>
    <button class="btn btn-secondary" onclick="libLog.setDebug(false); libToast.success('Debug-mode uitgezet (deze sessie)')">setDebug(false)</button>
    <button class="btn btn-secondary" onclick="libAlert('Debug-mode: ' + libLog.refreshFromCookie())">refreshFromCookie()</button>
</div></textarea>
                </div>
                <div class="code-block sb-pre">// Direct gebruik
libLog.info('Gebruiker ingelogd', { userId: 123 });
libLog.warning('Trage query', { ms: 500 });
libLog.error('Opslaan mislukt', { error: err.message });

// Aliassen voor compatibiliteit
window.cmaLog === libLog;  // CMA context
window.LibLog;             // oude naam: dun laagje dat elke aanroep doorgeeft aan libLog

// Console-onderschepping: deze calls lopen automatisch
// door libLog heen (debug-niveau, geen server-flush tenzij
// debug-mode aan staat)
console.log('foo');     // → libLog.debug
console.warn('bar');    // → libLog.warning
console.error('boom');  // → libLog.error

// Eigen configuratie vooraf zetten (vóór lib-log.js laadt)
window.LIBLOG_CONFIG = {
    apiEndpoint: '/cma/api/log.php',
    sendToServer: true,
    batchSize: 10,
    flushInterval: 5000,
    interceptConsole: true,
    minLevelForServer: 'error'
};</div>
            </div>
            <div class="component-options">
                <h4>Niveaus</h4>
                <dl>
                    <dt>libLog.error(msg, ctx?)</dt>
                    <dd>Hoogste prioriteit. Altijd naar server, altijd in console. Toont ook in het CMA-foutenpaneel</dd>
                    <dt>libLog.warning(msg, ctx?)</dt>
                    <dd>Alias: <code>libLog.warn</code>. Toont in foutenpaneel als debug-mode aan staat</dd>
                    <dt>libLog.info(msg, ctx?)</dt>
                    <dd>Informatief. Alleen naar server wanneer debug-mode aan staat</dd>
                    <dt>libLog.debug(msg, ctx?)</dt>
                    <dd>Alias: <code>libLog.log</code>. Laagste prioriteit, alleen console output in debug-mode</dd>
                </dl>
                <h4>Beheer-methodes</h4>
                <dl>
                    <dt>libLog.flush()</dt>
                    <dd>Stuur de huidige buffer direct naar <code>/cma/api/log.php</code></dd>
                    <dt>libLog.getRequestId()</dt>
                    <dd>Het correlatie-ID dat aan elke log-regel in deze pageview hangt</dd>
                    <dt>libLog.configure(opts)</dt>
                    <dd>Wijzig config at runtime (endpoint, batchSize, interceptConsole, etc.)</dd>
                    <dt>libLog.setDebug(bool)</dt>
                    <dd>Schakel debug-mode aan/uit (sessie-lokaal — geen cookie-schrijven)</dd>
                    <dt>libLog.refreshFromCookie()</dt>
                    <dd>Herlees <code>cma_debug_mode</code> cookie zonder page-reload. Aanroepen na opslaan van voorkeuren</dd>
                    <dt>libLog.isDebug() / isEnabled()</dt>
                    <dd>Of debug-mode actief is</dd>
                    <dt>libLog.getConfig()</dt>
                    <dd>Effectieve configuratie (alleen-lezen snapshot)</dd>
                    <dt>libLog.console.{log,info,warn,error,debug}</dt>
                    <dd>Originele console-methodes vóór onderschepping — voor wanneer je echt direct naar DevTools wilt</dd>
                </dl>
                <h4>Configuratie (window.LIBLOG_CONFIG)</h4>
                <dl>
                    <dt>apiEndpoint</dt>
                    <dd>Server-endpoint voor batched logs (default: <code>/cma/api/log.php</code>)</dd>
                    <dt>sendToServer</dt>
                    <dd>Server-logging in-/uitschakelen (default: <code>true</code>)</dd>
                    <dt>batchSize</dt>
                    <dd>Aantal entries voordat auto-flush triggert (default: <code>10</code>)</dd>
                    <dt>flushInterval</dt>
                    <dd>Periodieke flush in ms (default: <code>5000</code>)</dd>
                    <dt>interceptConsole</dt>
                    <dd>console.* methodes overschrijven (default: <code>true</code>)</dd>
                    <dt>minLevelForServer</dt>
                    <dd>Niveaus &le; deze worden naar de server gestuurd (default: <code>"error"</code> — buiten debug-mode dus alleen errors)</dd>
                </dl>
                <h4>Gedrag</h4>
                <ul class="sb-fsfssm-kleursecondary-m0-pl18">
                    <li>Errors gaan <span class="storybook__em">altijd</span> naar de server, ongeacht debug-mode — productie-incidenten verliezen we niet</li>
                    <li>Warnings/info/debug alleen naar server wanneer <code>cma_debug_mode</code> cookie op <code>J</code> staat</li>
                    <li>Bij <code>beforeunload</code> wordt de buffer via <code>navigator.sendBeacon</code> geflusht zodat pageviews niet verloren gaan</li>
                    <li>Bron-detectie via stack-trace parsing — log-regel toont <code>file.js:lineno</code> van de aanroeper</li>
                    <li>Errors triggeren ook <code>window.CmaErrorHandler.report()</code> wanneer beschikbaar</li>
                </ul>
            </div>
        </div>
    </section>

    <!-- ================================================================ -->
    <!-- CMA COMPONENTEN -->
    <!-- ================================================================ -->

    <section class="component-section" id="blockeditor">
        <div class="component-header">
            <h2>blockeditor (CKEditor)</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">Contentblok-editor met CKEditor rich text editing en drag-and-drop herordening</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <h4 class="sb-m0-0-10">Demo</h4>
                <div id="blockeditor-demo">
                    <div class="blockedit" data-field="demo-blockeditor">
                        <textarea hidden name="demo-blockeditor"><!--BLOCK{"type":"Beeldblok","variables":{"beeldblock_url":"/images/html/-300_cube_series_2019500px.jpg","beeldblock_titel":"Cube Series","beeldblock_tekst":"<p>Een serie kubussen uit 2019.</p>"},"visible":true}--><div class="row"><div class="imgBlock col-xs-12 col-lg-8"><div class="imgBlock__img" role="img" style="background-image:url(/images/html/-300_cube_series_2019500px.jpg)"></div><div class="imgBlock__container"><h3 class="sectionSubTitle__title">Cube Series</h3><div class="text imgBlock__description"><p>Een serie kubussen uit 2019.</p></div></div></div></div><!--BLOCK{"type":"Anker","variables":{"anker_naam":"ankertje"},"visible":true}--><div class="row"><a name="ankertje"></a></div></textarea>
                    </div>
                </div>

                <h4 class="sb-m15-0-10">Resultaat (ruwe HTML)</h4>
                <div class="sb-flex-gap8-mb8">
                    <button class="btn btn-secondary" id="blockeditor-show-result">Toon resultaat</button>
                </div>
                <pre id="blockeditor-result" hidden></pre>

                <script>
                (function() {
                    // Wait for CKEditor to be fully loaded + blockedit available
                    function initBlockEditor() {
                        if (typeof CKEDITOR === 'undefined' || typeof blockedit_init !== 'function') {
                            setTimeout(initBlockEditor, 100);
                            return;
                        }
                        // CKEditor script is loaded but may not be fully initialized yet
                        function doInit() {
                            // Set editor config if available
                            if (typeof SetFKEditorConfig === 'function') {
                                SetFKEditorConfig({ customCSS: '/cma/ckeditor/contents.css', allowBR: false });
                            } else if (typeof CMA !== 'undefined' && CMA.editor && CMA.editor.setConfig) {
                                CMA.editor.setConfig({ customCSS: '/cma/ckeditor/contents.css', allowBR: false });
                            }
                            blockedit_init();
                        }
                        if (CKEDITOR.status === 'loaded') {
                            doInit();
                        } else {
                            CKEDITOR.on('loaded', doInit);
                        }
                    }
                    jQuery(initBlockEditor);

                    // Format HTML for display with indentation
                    // Show result button - collect block data first, then read textarea
                    jQuery(document).on('click', '#blockeditor-show-result', function() {
                        if (typeof blockedit_collect_htmls === 'function') {
                            blockedit_collect_htmls();
                        }
                        var textarea = jQuery('textarea[name="demo-blockeditor"]');
                        var resultEl = document.getElementById('blockeditor-result');
                        if (textarea.length && resultEl) {
                            resultEl.textContent = CMA.utils.formatHtml(textarea.val());
                            resultEl.hidden = false;
                        }
                    });
                })();
                </script>
            </div>
            <div class="component-options">
                <h4>Gebruik</h4>
                <dl>
                    <dt>.blockedit</dt>
                    <dd>Wrapper div met <code>data-field</code> attribuut rond een textarea</dd>
                    <dt>data-field</dt>
                    <dd>Naam van het formulierveld</dd>
                </dl>
                <h4>Dataformaat</h4>
                <dl>
                    <dt>Blokken</dt>
                    <dd>HTML met <code>&lt;!--BLOCK{json}--&gt;</code> comment markers tussen blokken</dd>
                    <dt>contentblocks.json</dt>
                    <dd>Bloktemplates worden geladen uit <code>assets/contentblocks/contentblocks.json</code> (met fallback naar <code>/cma_contentblocks.json</code>, de site-root-locatie van oudere CMA-versies). Deze templates zijn te beheren via het formulier <a class="sb-kleurprimary" href="/cma/form.php?form=contentblocks" target="_blank">Contentblocks</a> in CMA.</dd>
                </dl>
                <h4>Bloktemplate velden</h4>
                <dl>
                    <dt>text / longtext</dt>
                    <dd>Tekstveld / CKEditor rich text</dd>
                    <dt>image / file</dt>
                    <dd>Afbeelding of bestandsupload</dd>
                    <dt>url</dt>
                    <dd>URL invoer</dd>
                    <dt>boolean / switch</dt>
                    <dd>Aan/uit schakelaar</dd>
                    <dt>array</dt>
                    <dd>Herhaalbare items</dd>
                </dl>
                <h4>Functies</h4>
                <dl>
                    <dt>blockedit_init()</dt>
                    <dd>Initialiseert alle <code>.blockedit</code> containers op de pagina</dd>
                    <dt>blockedit_add_new_element()</dt>
                    <dd>Voegt een nieuw blok toe aan een container</dd>
                </dl>
                <h4>Afhankelijkheden</h4>
                <dl>
                    <dt>jQuery</dt>
                    <dd>Vereist voor DOM-manipulatie</dd>
                    <dt>CKEditor</dt>
                    <dd>Rich text editing per veld</dd>
                    <dt>blockedit.js</dt>
                    <dd><code>assets/js/blockedit.js</code></dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-combo">
        <div class="component-header">
            <h2>cma-combo</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">Alias voor <a href="#lib-combo"><code>lib-combo</code></a> — zelfde klasse, beide tag-namen werken</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">cma-combo:</span>
    <div style="width: 250px;">
        <cma-combo id="cmaComboDemo" placeholder="Selecteer..."></cma-combo>
    </div>
</div>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap;">
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#cmaComboDemo').setOptions([{value:'1',label:'Optie 1'},{value:'2',label:'Optie 2'},{value:'3',label:'Optie 3'}])">setOptions()</button>
    <button class="btn btn-cancel" onclick="var c=this.closest('.playground-preview').querySelector('#cmaComboDemo'); libAlert('value: '+JSON.stringify(c.value))">getValue()</button>
</div>
<p style="margin-top: 12px; font-size: var(--font-size-sm); color: var(--text-secondary);">
    De API is identiek aan <a href="#lib-combo"><code>lib-combo</code></a> — attributen, methodes, properties en events zijn dezelfde.
    Er is geen apart <code>cma-combo.js</code>: <code>lib-combo.js</code> registreert <span class="storybook__em">beide</span> tag-namen, dus laad dat bestand.
</p></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Status</h4>
                <dl>
                    <dt>Achterwaartse compatibiliteit</dt>
                    <dd>Bestaande templates / forms die <code>&lt;cma-combo&gt;</code> gebruiken blijven werken. Nieuw werk: gebruik <code>&lt;lib-combo&gt;</code></dd>
                    <dt>Implementatie</dt>
                    <dd><code>library/webcomponents/lib-combo.js</code> roept <code>customElements.define('cma-combo', ...)</code> aan met dezelfde klasse</dd>
                </dl>
                <h4>API</h4>
                <dl>
                    <dt>Volledige documentatie</dt>
                    <dd>Zie <a href="#lib-combo">lib-combo</a> voor attributen, AJAX-config, methodes, properties en events</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-blockeditor">
        <div class="component-header">
            <h2>cma-blockeditor</h2>
            <span class="tag cma">CMA</span>
            <lib-label type="warning">Experimenteel — niet in productie</lib-label>
            <p class="component-description"><span class="storybook__strong">Let op:</span> dit component wordt <span class="storybook__strong">niet</span> in formulieren gebruikt. De echte content-block editor in de CMA is <code>blockedit.js</code> (een CKEditor per blok, aangehaakt door <code>FormRenderer::renderMemo()</code> — zie de sectie <code>blockeditor (CKEditor)</code> hierboven). <code>cma-blockeditor</code> is een op zichzelf staand experiment: een vanilla-JS web component dat zijn inhoud opslaat als JSON-array van getypeerde blokken (paragraph, heading, image, list, quote, divider, html). Alleen hier in de storybook levend; nog niet form-associated en zonder data-migratie, dus (nog) niet inzetbaar in een formulier.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">Lege editor (begint met 1 lege paragraaf):</span>
</div>
<cma-blockeditor name="demo-blockeditor-empty"></cma-blockeditor>

<div class="demo-row" style="margin-top: 20px;">
    <span class="demo-label">Met initiële inhoud (value-attribuut, JSON):</span>
</div>
<cma-blockeditor name="demo-blockeditor-prefilled" value='[{"type":"heading","level":2,"content":"Titel boven"},{"type":"paragraph","content":"Een alinea met tekst."},{"type":"list","style":"bullet","items":["Eerste","Tweede","Derde"]},{"type":"quote","content":"Citaat hier.","citation":"— Bron"},{"type":"divider"},{"type":"paragraph","content":"Alinea onder de divider."}]'></cma-blockeditor>

<div class="demo-row" style="margin-top: 20px;">
    <span class="demo-label">Beperkte block-types (alleen paragraph + heading):</span>
</div>
<cma-blockeditor name="demo-blockeditor-limited" blocks="paragraph,heading" placeholder="Typ hier…"></cma-blockeditor>

<div class="demo-row" style="margin-top: 20px;">
    <span class="demo-label">Disabled (alleen-lezen):</span>
</div>
<cma-blockeditor name="demo-blockeditor-disabled" disabled value='[{"type":"paragraph","content":"Deze inhoud is niet bewerkbaar."}]'></cma-blockeditor></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>name</dt>
                    <dd>Veldnaam voor form-submit</dd>
                    <dt>value</dt>
                    <dd>Initiële inhoud als JSON-string (array van block-objecten)</dd>
                    <dt>disabled</dt>
                    <dd>Schakel naar readonly modus</dd>
                    <dt>placeholder</dt>
                    <dd>Placeholder-tekst voor lege blokken</dd>
                    <dt>blocks</dt>
                    <dd>Comma-separated toegestane block-types. Default: alle. Mogelijk: <code>paragraph</code>, <code>heading</code>, <code>image</code>, <code>list</code>, <code>quote</code>, <code>divider</code>, <code>html</code>.</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>change</dt>
                    <dd>Inhoud gewijzigd. Detail bevat de nieuwe block-array.</dd>
                    <dt>block-add</dt>
                    <dd>Block toegevoegd. Detail: <code>{type, index}</code>.</dd>
                    <dt>block-remove</dt>
                    <dd>Block verwijderd. Detail: <code>{index}</code>.</dd>
                </dl>
                <h4>Opslag</h4>
                <dl>
                    <dt>Formaat</dt>
                    <dd>JSON-array van blokken. Elk block heeft minstens <code>type</code>. Specifieke velden per type (heading: <code>level</code> + <code>content</code>, image: <code>src</code> + <code>alt</code> + <code>caption</code>, list: <code>style</code> + <code>items[]</code>, quote: <code>content</code> + <code>citation</code>, html: <code>content</code>).</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-fold">
        <div class="component-header">
            <h2>cma-fold</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">Scheidingslijn voor paneelgroottes</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div style="display: flex; height: 150px; border: 1px solid var(--border-color);">
    <div class="fold-left-panel" style="width: 200px; min-width: 100px; max-width: 400px; background: var(--bg-surface-alt); padding: 10px; overflow: auto;">
        <span class="storybook__strong">Links paneel</span>
        <p style="font-size: var(--font-size-sm);">Sleep de scheidingslijn om dit paneel te vergroten of verkleinen.</p>
    </div>
    <cma-fold
        orientation="vertical"
        target=".fold-left-panel"
        min-size="100"
        max-size="400">
    </cma-fold>
    <div style="flex: 1; background: var(--bg-surface); padding: 10px; overflow: auto;">
        <span class="storybook__strong">Rechts paneel</span>
        <p style="font-size: var(--font-size-sm);">Dit paneel groeit/krimpt automatisch mee.</p>
    </div>
</div>

<!-- Met reverse attribuut (target rechts van fold) -->
<div style="display: flex; height: 150px; border: 1px solid var(--border-color); margin-top: 15px;">
    <div style="flex: 1; background: var(--bg-surface); padding: 10px; overflow: auto;">
        <span class="storybook__strong">Links paneel</span>
        <p style="font-size: var(--font-size-sm);">Dit paneel groeit/krimpt automatisch mee.</p>
    </div>
    <cma-fold
        orientation="vertical"
        target=".fold-right-panel"
        min-size="100"
        max-size="400"
        reverse>
    </cma-fold>
    <div class="fold-right-panel" style="width: 200px; min-width: 100px; max-width: 400px; background: var(--bg-surface-alt); padding: 10px; overflow: auto;">
        <span class="storybook__strong">Rechts paneel (met reverse)</span>
        <p style="font-size: var(--font-size-sm);">Target staat NA de fold, dus reverse is nodig.</p>
    </div>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>orientation</dt>
                    <dd>vertical (breedte) | horizontal (hoogte)</dd>
                    <dt>target</dt>
                    <dd>CSS selector voor te resizen element</dd>
                    <dt>min-size</dt>
                    <dd>Minimum breedte/hoogte in px (default: 150)</dd>
                    <dt>max-size</dt>
                    <dd>Maximum breedte/hoogte in px (default: 600)</dd>
                    <dt>storage-key</dt>
                    <dd>localStorage key voor opslaan staat</dd>
                    <dt>collapsed-size</dt>
                    <dd>Grootte bij ingeklapt (default: 0)</dd>
                    <dt>reverse</dt>
                    <dd>Keer sleeprichting om (gebruik als target NA de fold staat)</dd>
                    <dt>min-voor</dt>
                    <dd>Horizontaal met <code>reverse</code>: ruimte in px die vóór de balk (het hoofdscherm) altijd overblijft (default: 50)</dd>
                    <dt>default-size</dt>
                    <dd>Startmaat in px zolang er nog nooit aan de balk gesleept is. Zonder dit attribuut krijgt het doel geen maat en beslist de CSS; een subformulier met veel rijen kan het formulier erboven dan van het scherm duwen.</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>fold-resize</dt>
                    <dd>Tijdens resize (detail: size, collapsed)</dd>
                    <dt>fold-collapse</dt>
                    <dd>Bij in-/uitklappen (detail: collapsed)</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-groupbox">
        <div class="component-header">
            <h2>cma-groupbox</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">Inklapbare groepskop. Werkt standalone (toggelt volgende element) of in formuliermodus (toggelt rijen op ID).</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <h4>Standalone modus</h4>
                <p class="sb-fsfssm-kleurmuted-mb8">De groupbox toggelt automatisch het volgende element. Gebruik <code>count</code> voor een badge en <code>storage-key</code> voor persistente staat.</p>
                <div class="playground">
                    <textarea><cma-groupbox caption="Sectiename" count="5" storage-key="sb_demo1"></cma-groupbox>
<div style="padding: 12px; border: 1px solid var(--border-color); border-top: 0; border-radius: 0 0 6px 6px;">
    <p>Inhoud die in- en uitgeklapt kan worden.</p>
    <p>Staat wordt onthouden via localStorage.</p>
</div>

<div style="margin-top: 16px;">
<cma-groupbox caption="Ingeklapt voorbeeld" count="3" storage-key="sb_demo2" collapsed></cma-groupbox>
<div style="padding: 12px; border: 1px solid var(--border-color); border-top: 0; border-radius: 0 0 6px 6px;">
    <p>Deze sectie start ingeklapt.</p>
</div>
</div></textarea>
                </div>
                <h4 class="sb-mt20">Formulier modus</h4>
                <p class="sb-fsfssm-kleurmuted-mb8">Met <code>group-id</code> en <code>form-id</code> worden rijen met <code>id="_g{groupId}_{index}"</code> automatisch getoond/verborgen.</p>
                <div class="playground">
                    <textarea><table class="frm" style="width: 100%; border-collapse: collapse;">
    <tbody>
        <tr class="groupbox-row">
            <td colspan="2" style="padding: 0;">
                <cma-groupbox group-id="101" form-id="0" caption="Persoonlijke gegevens"></cma-groupbox>
            </td>
        </tr>
        <tr id="_g101_1" data-group-row="101">
            <td class="c1_g">Naam:</td>
            <td class="c2_g">Jan Jansen</td>
        </tr>
        <tr id="_g101_2" data-group-row="101">
            <td class="c1_g">E-mail:</td>
            <td class="c2_g">jan@voorbeeld.nl</td>
        </tr>
        <tr class="groupbox-end" data-group-row="101"><td colspan="2"></td></tr>
    </tbody>
</table></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>caption</dt>
                    <dd>Titel van de groep</dd>
                    <dt>count</dt>
                    <dd>Optionele badge achter de titel (bijv. aantal items)</dd>
                    <dt>collapsed</dt>
                    <dd>Initieel ingeklapt (aanwezigheid = true)</dd>
                    <dt>storage-key</dt>
                    <dd>localStorage key voor persistente staat. Auto-gegenereerd uit caption als niet opgegeven.</dd>
                    <dt>group-id</dt>
                    <dd>Formuliermodus: unieke groep ID</dd>
                    <dt>form-id</dt>
                    <dd>Formuliermodus: formulier ID</dd>
                </dl>
                <h4>Properties</h4>
                <dl>
                    <dt>isOpen</dt>
                    <dd>Get/set de open staat (boolean)</dd>
                </dl>
                <h4>Methoden</h4>
                <dl>
                    <dt>toggle()</dt>
                    <dd>Wissel open/dicht</dd>
                    <dt>open(persist)</dt>
                    <dd>Open de groep. <code>open(false)</code> klapt alleen nu open en laat de bewaarde stand in localStorage staan — voor het geval dat de groep om de inhoud open moet, niet omdat de gebruiker dat wil.</dd>
                    <dt>close()</dt>
                    <dd>Sluit de groep</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>groupbox-toggle</dt>
                    <dd>Vuurt bij statusverandering. <code>detail: { open: boolean }</code></dd>
                </dl>
                <h4>Modi</h4>
                <p class="sb-fsfsxs-kleurmuted">
                    <span class="storybook__strong">Standalone:</span> Zonder group-id. Toggelt het volgende sibling element.<br>
                    <span class="storybook__strong">Formulier:</span> Met group-id/form-id. Toggelt rijen met <code>id="_g{groupId}_{index}"</code>.
                </p>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-htmledit">
        <div class="component-header">
            <h2>cma-htmledit</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">CKEditor wrapper met full/simple/minimal modus</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <script>
                // Set editor config for cma-htmledit demos (CKEditor loaded in blockeditor section)
                if (typeof CMA !== 'undefined' && CMA.editor && CMA.editor.setConfig) {
                    CMA.editor.setConfig({ customCSS: '/cma/ckeditor/contents.css', allowBR: false });
                }
                </script>
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">Full modus:</span>
</div>
<cma-htmledit name="demo-htmledit-full" height="200">
    <textarea name="demo-htmledit-full"><p>Voorbeeld tekst in <span class="storybook__strong">full</span> modus.</p></textarea>
</cma-htmledit>

<div class="demo-row sb-mt20">
    <span class="demo-label">Simple modus:</span>
</div>
<cma-htmledit name="demo-htmledit-simple" height="150" mode="simple">
    <textarea name="demo-htmledit-simple"><p>Voorbeeld tekst in <span class="storybook__em">simple</span> modus.</p></textarea>
</cma-htmledit>

<div class="demo-row sb-mt20">
    <span class="demo-label">Minimal modus:</span>
</div>
<cma-htmledit name="demo-htmledit-minimal" height="100" mode="minimal">
    <textarea name="demo-htmledit-minimal"><p>Minimale editor zonder toolbar.</p></textarea>
</cma-htmledit></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>name</dt>
                    <dd>Veldnaam (verplicht)</dd>
                    <dt>height</dt>
                    <dd>Editor hoogte in pixels (default: 300)</dd>
                    <dt>mode</dt>
                    <dd><code>full</code> (default), <code>simple</code>, of <code>minimal</code></dd>
                    <dt>custom-css</dt>
                    <dd>Pad naar eigen CSS voor editor-inhoud</dd>
                    <dt>allow-br</dt>
                    <dd>Gebruik BR voor Enter i.p.v. P (boolean)</dd>
                    <dt>value</dt>
                    <dd>Initiële HTML-waarde (alternatief voor textarea child)</dd>
                    <dt>disabled</dt>
                    <dd>Schakel naar readonly modus</dd>
                </dl>
                <h4>Properties</h4>
                <dl>
                    <dt>editor</dt>
                    <dd>CKEditor instantie (readonly)</dd>
                    <dt>value</dt>
                    <dd>HTML-inhoud (getter/setter)</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>editor-ready</dt>
                    <dd>CKEditor geïnitialiseerd. Detail: <code>{editor}</code></dd>
                    <dt>editor-change</dt>
                    <dd>Inhoud gewijzigd. Detail: <code>{value}</code></dd>
                </dl>
                <h4>Gebruik</h4>
                <dl>
                    <dt>Met textarea child</dt>
                    <dd><code>&lt;cma-htmledit name="x"&gt;&lt;textarea name="x"&gt;HTML&lt;/textarea&gt;&lt;/cma-htmledit&gt;</code></dd>
                    <dt>Met value attribuut</dt>
                    <dd><code>&lt;cma-htmledit name="x" value="&lt;p&gt;...&lt;/p&gt;"&gt;&lt;/cma-htmledit&gt;</code></dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-launcher">
        <div class="component-header">
            <h2>cma-launcher</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">Doorzoekbaar menu over de volle breedte, gevuld uit een catalogus. Het menu "Alle tools" (<code>tools.php</code>) en "Alle rapporten" (<code>reports.php</code>) zijn allebei deze component; een keuze laadt de pagina in een iframe eronder, met een laadindicator erover, en meldt de deeplink voor de adresbalk.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <pre class="storybook__code"><code>&lt;div id="tools" class="launcher-host"&gt;
    &lt;cma-launcher
        catalog-url="/cma/api/tools-catalog.php"
        target="#tools-content"
        search-placeholder="Zoek een tool…"
        aria-label="Alle beheerstools"
        empty-text="Geen tools beschikbaar."&gt;&lt;/cma-launcher&gt;
    &lt;iframe name="R" id="tools-content" class="tools-content-area"&gt;&lt;/iframe&gt;
&lt;/div&gt;
&lt;script&gt;
document.querySelector('#tools cma-launcher').open();
&lt;/script&gt;</code></pre>
                <p>Geen live voorbeeld: de component haalt een echte catalogus op en navigeert de pagina weg. Open <a href="../tools.php">Alle beheerstools</a> om hem te zien.</p>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>catalog-url</dt>
                    <dd>Endpoint van de catalogus (default: <code>/cma/api/tools-catalog.php</code>; voor rapporten <code>/cma/api/reports-catalog.php</code>)</dd>
                    <dt>target</dt>
                    <dd>CSS-selector van het iframe waarin een keuze laadt. Het menu vult zijn houder (<code>.launcher-host</code>) en ligt over dat iframe.</dd>
                    <dt>search-placeholder</dt>
                    <dd>Placeholder van het zoekveld (default: <code>"Zoek een tool…"</code>)</dd>
                    <dt>aria-label</dt>
                    <dd>Naam van het paneel voor schermlezers (default: <code>"Alle beheerstools"</code>)</dd>
                    <dt>empty-text</dt>
                    <dd>Tekst bij een lege catalogus (default: <code>"Geen items beschikbaar."</code>)</dd>
                </dl>
                <h4>Catalogus</h4>
                <dl>
                    <dt>JSON</dt>
                    <dd><code>{ success: true, groups: [...] }</code>. Een groep is <code>{ type: 'folder', label, icon, children }</code>; een item is <code>{ type: 'item', label, href, url, icon, badge }</code>. Submappen worden platgeslagen tot eigen secties ("Developer · Testen").</dd>
                    <dt>href / url</dt>
                    <dd><code>href</code> is wat het iframe laadt, <code>url</code> de deeplink voor de adresbalk (zonder <code>url</code>: <code>/cma/tools?tool=…</code> of <code>/cma/tools?form=…</code>). Een <code>href</code> buiten <code>/cma/</code> of een volledige URL opent in een nieuw tabblad, behalve een <code>href</code> vanaf de site-root met <code>target: 'R'</code>: die laadt in het iframe, met <code>/cma/tools?tool=&lt;pad&gt;</code> als deeplink.</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>open() / close() / toggle()</dt>
                    <dd>Menu tonen of verbergen. De eerste <code>open()</code> haalt de catalogus op.</dd>
                    <dt>isOpen()</dt>
                    <dd>Of het menu nu zichtbaar is</dd>
                </dl>
                <h4>Gebeurtenissen</h4>
                <dl>
                    <dt>cma-navigatie</dt>
                    <dd>Na een keuze met een deeplink: <code>detail.url</code>. Bubbelt en is annuleerbaar. De CMA-schil (<code>main.js</code>) annuleert hem en zet een stap in de geschiedenis, zodat Terug de vorige keuze laadt; niemand die hem annuleert, dan vervangt de launcher alleen het adres.</dd>
                </dl>
                <h4>Toetsenbord</h4>
                <dl>
                    <dt>Enter</dt>
                    <dd>Opent het eerste item dat bij de zoekterm past</dd>
                    <dt>Escape</dt>
                    <dd>Wist eerst de zoekterm; zonder zoekterm sluit het menu</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-sortlist">
        <div class="component-header">
            <h2>cma-sortlist</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">Versleepbare sorteerlijst component.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div style="display: flex; flex-wrap: wrap; gap: 20px;">
    <div style="flex: 1; min-width: 200px; max-width: 300px;">
        <div class="demo-row">
            <span class="demo-label">Standaard:</span>
        </div>
        <cma-sortlist>
            <option value="1">Koek</option>
            <option value="2">Taart</option>
            <option value="3">Cake</option>
        </cma-sortlist>
    </div>
    <div style="flex: 1; min-width: 200px; max-width: 300px;">
        <div class="demo-row">
            <span class="demo-label">Disabled:</span>
        </div>
        <cma-sortlist disabled>
            <option value="1">Koek</option>
            <option value="2">Taart</option>
            <option value="3">Cake</option>
        </cma-sortlist>
    </div>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>name</dt>
                    <dd>Veldnaam voor formulier</dd>
                    <dt>value</dt>
                    <dd>Komma-gescheiden waarden in sorteervolgorde</dd>
                    <dt>disabled</dt>
                    <dd>Component uitschakelen</dd>
                    <dt>max-height</dt>
                    <dd>Maximum hoogte in px (default: 400)</dd>
                </dl>
                <h4>Bediening</h4>
                <dl>
                    <dt>A&rarr;Z / Z&rarr;A</dt>
                    <dd>Knoppen in de kop sorteren alle items op label (Nederlandse sortering, hoofdletters tellen niet mee). Het <code>change</code>-event volgt.</dd>
                    <dt>Ctrl+pijl omhoog/omlaag</dt>
                    <dd>Verplaatst het item met focus een plek, als alternatief voor slepen. De focus blijft op het verplaatste item. Bij <code>disabled</code> doen knoppen en toetsen niets.</dd>
                </dl>
                <h4>Child elements</h4>
                <dl>
                    <dt>&lt;option value="x"&gt;</dt>
                    <dd>Items met waarde en label</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>change</dt>
                    <dd>Bij wijziging volgorde</dd>
                    <dt>sort</dt>
                    <dd>Tijdens sleep operatie</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-tabs">
        <div class="component-header">
            <h2>cma-tabs</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">Tabnavigatie met wizard modus</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><cma-tabs>
    <tab-item title="Overzicht"></tab-item>
    <tab-item title="Details" data-count="3"></tab-item>
    <tab-item title="Instellingen"></tab-item>
    <div slot="tab-0">
        <h3>Overzicht</h3>
        <p>Dit is de inhoud van het eerste tabblad.</p>
    </div>
    <div slot="tab-1">
        <h3>Details</h3>
        <p>Dit is de inhoud van het tweede tabblad.</p>
    </div>
    <div slot="tab-2">
        <h3>Instellingen</h3>
        <p>Dit is de inhoud van het derde tabblad.</p>
    </div>
</cma-tabs></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>selected</dt>
                    <dd>Index van geselecteerde tab (default: 0)</dd>
                    <dt>breakpoint</dt>
                    <dd>Breedte waarbij select verschijnt (default: 500)</dd>
                    <dt>tabs</dt>
                    <dd>JSON array met tab titels of objecten</dd>
                    <dt>mode</dt>
                    <dd>default | wizard (default: default)</dd>
                    <dt>remember</dt>
                    <dd>remember="hash" onthoudt het gekozen tabblad in de URL, op titel</dd>
                    <dt>light</dt>
                    <dd>Zet de strook in de gewone pagina in plaats van een shadow root, zodat de stylesheet van de site hem met gewone selectors opmaakt (<code>cma-tabs li.selected .tab-title</code>). Het component brengt dan geen eigen opmaak mee — de site levert alles, tot en met <code>cma-tabs{display:block}</code>. Alleen voor de standaardmodus.</dd>
                </dl>
                <h4>Slots</h4>
                <dl>
                    <dt>tab-0, tab-1, ...</dt>
                    <dd>Inhoud per tabblad. In licht-modus hoeven ze geen directe kinderen te zijn: een omhulsel om de panelen mag, zodat bestaande paneel-CSS van de site blijft werken.</dd>
                </dl>
                <h4>Methoden</h4>
                <dl>
                    <dt>setTabs(tabs)</dt>
                    <dd>Set tabs array programmatisch</dd>
                    <dt>selectTab(index)</dt>
                    <dd>Selecteer tab op index</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>tab-select</dt>
                    <dd>Bij selecteren tab (detail: index, id, title)</dd>
                    <dt>step-change</dt>
                    <dd>In wizard mode bij stap wijziging</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-tabs-light">
        <div class="component-header">
            <h2>cma-tabs <span class="tag">light</span></h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">Tabstrook in de gewone pagina, opgemaakt door de stylesheet van de site</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><cma-tabs light tabs='["Draaiboeken", "Betrokkenen", "Toetsen"]' class="storybook__lichte-tabs">
    <div slot="tab-0">Inhoud van het eerste tabblad.</div>
    <div slot="tab-1">Inhoud van het tweede tabblad.</div>
    <div slot="tab-2">Inhoud van het derde tabblad.</div>
</cma-tabs></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Waarvoor</h4>
                <p>Zonder shadow root staat de strook in de gewone pagina, dus gelden er weer gewone selectors — inclusief afdaling en toestand, wat met <code>::part()</code> niet kan:</p>
                <pre><code>cma-tabs[light] { display: block; }
cma-tabs[light] li.selected .tab-title { font-weight: 600; }</code></pre>
                <h4>De afspraak</h4>
                <p>Het component brengt dan <span class="cma-tool__strong">geen eigen opmaak</span> mee — de site levert alles, tot en met <code>display:block</code> op het element zelf. Wisselen gaat direct in plaats van met een fade, want de fade-klassen zitten in de gedeelde shadow-stijlen. Alleen voor de standaardmodus; de wizard heeft zijn eigen opmaak nodig.</p>
                <h4>Structuur</h4>
                <p>De strook komt in <code>&lt;div class="cma-tabs__ui"&gt;</code> vóór de panelen; de panelen blijven staan waar ze stonden en alleen hun <code>display</code> wordt geschakeld. Een omhulsel om de panelen mag.</p>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-toolbar">
        <div class="component-header">
            <h2>cma-toolbar</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">Werkbalk met left/center/right secties.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><cma-toolbar>
    <left>
        <span class="tb-btn">
            <a href="javascript:void(0)" title="Nieuw">
                <span class="lnr lnr-plus-circle"></span>
                <span class="tb-btn-text">Nieuw</span>
            </a>
        </span>
        <span class="tb-btn">
            <a href="javascript:void(0)" title="Bewerken">
                <span class="lnr lnr-pencil"></span>
                <span class="tb-btn-text">Bewerken</span>
            </a>
        </span>
        <span class="tb-sep"></span>
        <span class="tb-btn disabled">
            <a href="javascript:void(0)" title="Verwijderen">
                <span class="lnr lnr-trash"></span>
            </a>
        </span>
    </left>
    <center>
        <span style="color: var(--text-muted); font-size: var(--font-size-sm);">3 items geselecteerd</span>
    </center>
    <right>
        <span class="tb-btn">
            <a href="javascript:void(0)" title="Vernieuwen">
                <span class="lnr lnr-sync"></span>
            </a>
        </span>
    </right>
</cma-toolbar>

<div style="margin-top: 15px;">
    <span class="demo-label">Met titel:</span>
</div>
<cma-toolbar>
    <left><span class="toolbar-title">Details</span></left>
</cma-toolbar>

<div style="margin-top: 15px;">
    <span class="demo-label">Subformulier variant:</span>
</div>
<cma-toolbar variant="subform">
    <left>
        <span class="tb-btn"><a href="javascript:void(0)" data-tooltip="Voeg item toe"><span class="lnr lnr-plus-circle"></span></a></span>
    </left>
    <right>
        <span class="tb-btn"><a href="javascript:void(0)" data-tooltip="Verwijderen"><span class="lnr lnr-trash"></span></a></span>
    </right>
</cma-toolbar></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>variant</dt>
                    <dd><code>default</code> | <code>list</code> | <code>detail</code> | <code>subform</code> (default: <code>"default"</code>)</dd>
                    <dt>sticky</dt>
                    <dd>Toolbar blijft bovenaan bij scrollen (default: <code>false</code>)</dd>
                </dl>
                <h4>Slots (child elements)</h4>
                <dl>
                    <dt>&lt;left&gt;</dt>
                    <dd>Inhoud links uitgelijnd</dd>
                    <dt>&lt;center&gt;</dt>
                    <dd>Inhoud gecentreerd (optioneel)</dd>
                    <dt>&lt;right&gt;</dt>
                    <dd>Inhoud rechts uitgelijnd</dd>
                </dl>
                <h4>Knop classes</h4>
                <dl>
                    <dt>.tb-btn</dt>
                    <dd>Toolbar knop container</dd>
                    <dt>.tb-btn.disabled</dt>
                    <dd>Uitgeschakelde knop</dd>
                    <dt>.tb-sep</dt>
                    <dd>Verticale scheidingslijn</dd>
                    <dt>.tb-btn-text</dt>
                    <dd>Optionele tekst naast icoon</dd>
                    <dt>.toolbar-title</dt>
                    <dd>Titel styling</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-tree">
        <div class="component-header">
            <h2>cma-tree</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">Boomnavigatie voor hiërarchische data.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div style="height: 200px; border: 1px solid var(--border-color); overflow: auto;">
    <cma-tree id="demoTree"></cma-tree>
</div>
<script>
document.getElementById('demoTree').setData([
    {
        type: 'folder', id: 1, label: 'Documenten',
        children: [
            { type: 'item', id: 2, label: 'Jan Jansen', icon: 'user' },
            { type: 'item', id: 3, label: 'Piet de Vries', icon: 'user' },
            {
                type: 'folder', id: 4, label: 'Archief',
                children: [
                    { type: 'item', id: 5, label: 'Klaas Bakker', icon: 'user' }
                ]
            }
        ]
    },
    { type: 'item', id: 6, label: 'Instellingen', icon: 'cog' }
]);
</script>
<div class="demo-row" style="gap: 6px; flex-wrap: wrap; margin-top: 10px;">
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#demoTree').expandAll()">expandAll()</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#demoTree').collapseAll()">collapseAll()</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#demoTree').selectById(3)">selectById(3)</button>
    <button class="btn btn-secondary" onclick="this.closest('.playground-preview').querySelector('#demoTree').setData([{type:'folder',id:10,label:'Nieuw',children:[{type:'item',id:11,label:'Item A',icon:'file-empty'},{type:'item',id:12,label:'Item B',icon:'file-empty'}]},{type:'item',id:13,label:'Los item',icon:'cog'}])">setData(nieuw)</button>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>id</dt>
                    <dd>Element ID voor JavaScript referentie</dd>
                    <dt>data</dt>
                    <dd>De boom als JSON-string, hetzelfde formaat als <code>setData()</code>. Ongeldige JSON wordt gelogd en laat de boom ongewijzigd.</dd>
                    <dt>storage-key</dt>
                    <dd>Onthoudt welke mappen open staan in <code>localStorage</code> (sleutel <code>tree_&lt;waarde&gt;</code>). Mappen worden herkend aan hun labelpad ("Groep/Subgroep"), zodat een ingevoegd of verwijderd item niet de verkeerde mappen opent. Zonder attribuut wordt niets onthouden.</dd>
                    <dt>item-icon</dt>
                    <dd>Linearicons-klasse voor items zonder eigen <code>icon</code>, bijv. <code>lnr-file-empty</code></dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>setData(items)</dt>
                    <dd>Stel de boomdata in. Elk item heeft: <code>type</code> (folder/item), <code>id</code>, <code>label</code>, <code>icon</code>, <code>children</code></dd>
                    <dt>expandAll()</dt>
                    <dd>Klap alle mappen uit</dd>
                    <dt>collapseAll()</dt>
                    <dd>Klap alle mappen in</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>tree-select</dt>
                    <dd>Wordt getriggerd bij selectie van een item</dd>
                </dl>
            </div>
        </div>
    </section>

    <!-- ================================================================ -->
    <!-- RAPPORTGENERATOR -->
    <!-- ================================================================ -->

    <section class="component-section" id="cma-schema-canvas">
        <div class="component-header">
            <h2>cma-schema-canvas</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">Stap Tabellen van de rapportgenerator (<code>report-designer.php</code>): tabellen op een canvas zetten, verslepen en met relaties (joins) verbinden, en per tabel de velden aanvinken. Net als de andere rapportgenerator-componenten niet in de standaardbundel; <code>report-designer.php</code> laadt ze met <code>cma_script()</code>.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <pre class="storybook__code"><code>&lt;cma-schema-canvas id="schemaCanvas" show-columns="true" max-columns="8" selectable-fields="true"&gt;&lt;/cma-schema-canvas&gt;
&lt;script&gt;
const canvas = document.getElementById('schemaCanvas');
canvas.addEventListener('schema-loaded', () =&gt; canvas.addTable('tblDeelnemer'));
canvas.loadSchema(1);
&lt;/script&gt;</code></pre>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>database-id</dt>
                    <dd>Laadt het schema van die database via <code>api/report-schema.php?action=getTables</code>, bij plaatsen en bij elke wijziging</dd>
                    <dt>show-columns</dt>
                    <dd><code>"false"</code> toont alleen de tabelkoppen (default: kolommen zichtbaar)</dd>
                    <dt>max-columns</dt>
                    <dd>Kolommen per tabel voordat de lijst wordt afgekapt (default: 10)</dd>
                    <dt>show-relationships</dt>
                    <dd><code>"false"</code> verbergt de relatielijnen (default: zichtbaar)</dd>
                    <dt>selectable-fields</dt>
                    <dd><code>"true"</code>: een selectievakje per veld en per tabelkop</dd>
                    <dt>advanced-mode</dt>
                    <dd><code>"true"</code>: een potloodknop in de tabelkop om een alias te geven</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>loadSchema(databaseId)</dt>
                    <dd>Schema ophalen; daarna volgt <code>schema-loaded</code></dd>
                    <dt>addTable(name, schema) / removeTable(name)</dt>
                    <dd>Tabel op het canvas zetten of weghalen. Met <code>schema</code> (<code>{ columns, primaryKeys, relationships }</code>) is er geen geladen schema nodig.</dd>
                    <dt>getSelectedTables() / setSelectedTables(names)</dt>
                    <dd>Tabellen op het canvas lezen of in één keer zetten</dd>
                    <dt>getSelectedFields()</dt>
                    <dd>Aangevinkte velden van alle tabellen</dd>
                    <dt>getTablePositions() / setTablePositions(positions)</dt>
                    <dd>Posities op het canvas, om een opgeslagen rapport terug te zetten. <code>preloadPositions()</code> zet ze klaar voor tabellen die nog moeten komen.</dd>
                    <dt>setRelationshipsFromJoins(joins)</dt>
                    <dd>Relatielijnen tekenen vanuit de joins van een opgeslagen rapport</dd>
                    <dt>autoLayout()</dt>
                    <dd>Tabellen automatisch schikken</dd>
                    <dt>getTableSchema(name) / getAvailableTables()</dt>
                    <dd>Schema van één tabel, of alle tabellen in de database</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>schema-loaded</dt>
                    <dd><code>{ databaseId, tableCount }</code></dd>
                    <dt>table-add / table-remove / table-select</dt>
                    <dd><code>{ tableName }</code>, bij add en select ook <code>tableInfo</code></dd>
                    <dt>change</dt>
                    <dd>De set tabellen veranderde: <code>{ tables }</code></dd>
                    <dt>field-selection-change</dt>
                    <dd><code>{ tableName, selectedFields, allSelectedFields }</code></dd>
                    <dt>relationship-add / relationship-delete</dt>
                    <dd><code>{ from: { table, column }, to: { table, column } }</code>, bij add ook <code>innerJoin</code></dd>
                    <dt>alias-change</dt>
                    <dd><code>{ tableName, alias, allAliases }</code></dd>
                    <dt>positions-change / table-size-change / panel-position-change / table-schema-loaded</dt>
                    <dd>Opmaak van het canvas veranderde, of het schema van één tabel kwam binnen</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-param-config">
        <div class="component-header">
            <h2>cma-param-config</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">Parameters van een rapport: waarden die de gebruiker invult bij het draaien (rapportgenerator, stap Parameters).</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <pre class="storybook__code"><code>&lt;cma-param-config id="paramConfig"&gt;&lt;/cma-param-config&gt;
&lt;script&gt;
document.getElementById('paramConfig').setParameters([
    { name: '@vanaf', label: 'Vanaf', type: 'date', required: true }
]);
&lt;/script&gt;</code></pre>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>readonly</dt>
                    <dd>Alleen tonen, niet bewerken</dd>
                </dl>
                <h4>Parameter</h4>
                <dl>
                    <dt>{ name, label, type, default, required }</dt>
                    <dd><code>type</code> is <code>text</code>, <code>number</code>, <code>date</code> of <code>select</code> (default: <code>text</code>). Een nieuwe parameter heet <code>@param1</code>, <code>@param2</code>, …</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>setParameters(params) / getParameters()</dt>
                    <dd>Lijst zetten of lezen</dd>
                    <dt>addParameter() / removeParameter(index)</dt>
                    <dd>Parameter toevoegen of verwijderen</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>param-add / param-remove</dt>
                    <dd><code>{ parameter, index }</code></dd>
                    <dt>param-change</dt>
                    <dd><code>{ index, property, … }</code> bij het bewerken van één veld</dd>
                    <dt>change</dt>
                    <dd><code>{ parameters }</code> na elke wijziging</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-field-config">
        <div class="component-header">
            <h2>cma-field-config</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">Velden van de gekozen tabellen: tonen of verbergen, alias, totaal, en een knop die een filter toevoegt aan <a href="#cma-conditions-panel">cma-conditions-panel</a> (rapportgenerator, stap Velden).</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <pre class="storybook__code"><code>&lt;cma-field-config id="fieldConfig"&gt;&lt;/cma-field-config&gt;
&lt;script&gt;
document.getElementById('fieldConfig').setFields([
    { table: 'tblDeelnemer', field: 'Achternaam', typeCategory: 'text' },
    { table: 'tblDeelnemer', field: 'fkOpleiding', typeCategory: 'number' }
]);
&lt;/script&gt;</code></pre>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>readonly</dt>
                    <dd>Alleen tonen, niet bewerken</dd>
                </dl>
                <h4>Veld</h4>
                <dl>
                    <dt>{ table, field, alias, dataType, typeCategory, visible, showTotal }</dt>
                    <dd><code>typeCategory</code> is <code>text</code>, <code>number</code>, <code>date</code>, <code>boolean</code> of <code>binary</code>. Zonder alias krijgt een getalveld dat met <code>fk</code> begint de naam zonder <code>fk</code>. <code>visible</code> staat standaard aan.</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>setFields(fields) / getFields() / getVisibleFields()</dt>
                    <dd>Velden zetten of lezen, of alleen de zichtbare</dd>
                    <dt>setFieldProperty(index, prop, value)</dt>
                    <dd>Eén eigenschap van een veld wijzigen</dd>
                    <dt>selectAll() / deselectAll()</dt>
                    <dd>Alle velden tonen of verbergen</dd>
                    <dt>setSearchFilter(term) / setShowSelectedOnly(bool)</dt>
                    <dd>De lijst inperken tot een zoekterm of tot de zichtbare velden</dd>
                    <dt>setSorting(sorting) / setGrouping(grouping)</dt>
                    <dd>Toont bij elk veld of erop gesorteerd of gegroepeerd wordt</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>field-change</dt>
                    <dd><code>{ index, property, value, field }</code></dd>
                    <dt>change</dt>
                    <dd><code>{ fields }</code></dd>
                    <dt>add-condition</dt>
                    <dd>Filterknop bij een veld: <code>{ table, field, alias, dataType, typeCategory }</code></dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-conditions-panel">
        <div class="component-header">
            <h2>cma-conditions-panel</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">De WHERE-voorwaarden van een rapport: per veld een operator en waarde, EN/OF ertussen en haakjes ervoor en erachter (rapportgenerator, stap Velden).</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <pre class="storybook__code"><code>&lt;cma-conditions-panel id="conditionsPanel"&gt;&lt;/cma-conditions-panel&gt;
&lt;script&gt;
const panel = document.getElementById('conditionsPanel');
panel.setConditions([
    { table: 'tblDeelname', field: 'Startdatum', typeCategory: 'date', operator: 'after', value: '@vanaf' }
]);
panel.addEventListener('conditions-change', e =&gt; console.log(e.detail.conditions));
&lt;/script&gt;</code></pre>
            </div>
            <div class="component-options">
                <h4>Voorwaarde</h4>
                <dl>
                    <dt>{ field, table, alias, dataType, typeCategory, operator, value, value2, logic, prefix, suffix }</dt>
                    <dd><code>logic</code> is <code>AND</code> of <code>OR</code>; <code>prefix</code> en <code>suffix</code> bevatten de haakjes; <code>value2</code> is de tweede grens bij <code>between</code></dd>
                    <dt>Operatoren</dt>
                    <dd>Tekst: <code>=</code> <code>&lt;&gt;</code> <code>contains</code> <code>starts</code> <code>ends</code> <code>empty</code> <code>notempty</code>. Getal: <code>=</code> <code>&lt;&gt;</code> <code>&lt;</code> <code>&gt;</code> <code>&lt;=</code> <code>&gt;=</code> <code>between</code>. Datum: <code>=</code> <code>&lt;&gt;</code> <code>before</code> <code>after</code> <code>between</code> <code>today</code> <code>thisweek</code> <code>thismonth</code>. Ja/nee: <code>yes</code> <code>no</code>. Leeg, vandaag, deze week/maand en ja/nee hebben geen waarde nodig.</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>setConditions(conditions) / getConditions()</dt>
                    <dd>Voorwaarden zetten of lezen</dd>
                    <dt>setAvailableFields(fields)</dt>
                    <dd>Velden waarop een nieuwe voorwaarde kan: <code>{ table, field, alias, dataType, typeCategory }</code></dd>
                    <dt>setDefaultLogic(logic)</dt>
                    <dd><code>AND</code> of <code>OR</code> voor nieuwe voorwaarden (default: <code>AND</code>)</dd>
                    <dt>validate()</dt>
                    <dd>Controleert de haakjes: <code>{ valid, error }</code></dd>
                    <dt>autoFixBrackets()</dt>
                    <dd>Sluit openstaande haakjes achter de laatste voorwaarde</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>conditions-change</dt>
                    <dd><code>{ conditions, defaultLogic }</code></dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-sort-config">
        <div class="component-header">
            <h2>cma-sort-config</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">Sortering van een rapport: velden kiezen met een <a href="#lib-combo">lib-combo</a>, richting per veld, volgorde door slepen (rapportgenerator, stap Sortering).</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <pre class="storybook__code"><code>&lt;cma-sort-config id="sortConfig"&gt;&lt;/cma-sort-config&gt;
&lt;script&gt;
const sort = document.getElementById('sortConfig');
sort.setAvailableFields([{ table: 'tblDeelnemer', field: 'Achternaam' }]);
sort.setSorting([{ table: 'tblDeelnemer', field: 'Achternaam', direction: 'ASC' }]);
&lt;/script&gt;</code></pre>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>readonly</dt>
                    <dd>Alleen tonen, niet bewerken</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>setAvailableFields(fields)</dt>
                    <dd>Velden in de keuzelijst: <code>{ table, field, alias }</code></dd>
                    <dt>setSorting(sorting) / getSorting()</dt>
                    <dd><code>[{ table, field, alias, direction }]</code>, <code>direction</code> <code>ASC</code> of <code>DESC</code></dd>
                    <dt>addSort(field, direction) / removeSort(index)</dt>
                    <dd>Veld toevoegen (een veld dat er al staat wordt overgeslagen) of verwijderen</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>sort-add / sort-remove</dt>
                    <dd><code>{ sort, index }</code></dd>
                    <dt>change</dt>
                    <dd><code>{ sorting }</code></dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-group-config">
        <div class="component-header">
            <h2>cma-group-config</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">Groepering van een rapport: velden kiezen met een <a href="#lib-combo">lib-combo</a> (rapportgenerator, stap Sortering).</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <pre class="storybook__code"><code>&lt;cma-group-config id="groupConfig"&gt;&lt;/cma-group-config&gt;
&lt;script&gt;
const group = document.getElementById('groupConfig');
group.setAvailableFields([{ table: 'tblOpleiding', field: 'Naam' }]);
group.setGrouping([{ table: 'tblOpleiding', field: 'Naam' }]);
&lt;/script&gt;</code></pre>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>readonly</dt>
                    <dd>Alleen tonen, niet bewerken</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>setAvailableFields(fields)</dt>
                    <dd>Velden in de keuzelijst: <code>{ table, field, alias }</code></dd>
                    <dt>setGrouping(grouping) / getGrouping()</dt>
                    <dd><code>[{ table, field, alias }]</code></dd>
                    <dt>addGroup(field) / removeGroup(index)</dt>
                    <dd>Veld toevoegen (een veld dat er al staat wordt overgeslagen) of verwijderen</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>group-add / group-remove</dt>
                    <dd><code>{ group, index }</code></dd>
                    <dt>change</dt>
                    <dd><code>{ grouping }</code></dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-query-preview">
        <div class="component-header">
            <h2>cma-query-preview</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">Voorbeeld van een rapport met twee tabbladen: de SQL (met kleuring, bewerkbaar) en de opgehaalde rijen. De component haalt zelf niets op; de pagina luistert naar <code>refresh</code> en roept <code>setData()</code> aan (rapportgenerator, tabblad Resultaat). Bewerken gebeurt in een <a href="#cma-sql-editor">cma-sql-editor</a>, dus de pagina laadt ook <code>cma-sql-editor.js</code> (en <code>library/sql-utils.js</code>).</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <pre class="storybook__code"><code>&lt;cma-query-preview id="queryPreview" editable&gt;&lt;/cma-query-preview&gt;
&lt;script&gt;
const preview = document.getElementById('queryPreview');
preview.setSql('SELECT Achternaam FROM tblDeelnemer');
preview.addEventListener('refresh', async () =&gt; {
    preview.setLoading(true);
    const data = await haalRijenOp(preview.sql);   // eigen functie van de pagina
    preview.setData(data.columns, data.rows, data.totalCount);
});
&lt;/script&gt;</code></pre>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>editable</dt>
                    <dd>De SQL is te bewerken in een <code>cma-sql-editor</code>. Toepassen of Ctrl+Enter geeft <code>sql-change</code> (Ctrl+Enter daarna ook <code>refresh</code>); Annuleren laat de oude SQL staan. <code>sql</code> geeft tijdens het bewerken wat er nu in de editor staat.</dd>
                    <dt>active-tab</dt>
                    <dd><code>sql</code> of <code>data</code></dd>
                    <dt>collapsed</dt>
                    <dd>Paneel ingeklapt</dd>
                    <dt>sql-only</dt>
                    <dd>Toont dat de SQL niet meer terug te zetten is naar de visuele editor; zie <code>setSqlOnlyMode()</code></dd>
                    <dt>row-limit</dt>
                    <dd>Hoeveel rijen de pagina ophaalt, leesbaar als <code>rowLimit</code> (default: 100). De component haalt zelf niets op; <code>report-designer.php</code> stuurt de waarde als <code>limit</code> mee naar <code>api/report-query.php</code>, die maximaal 1000 rijen teruggeeft.</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>setSql(sql) / sql</dt>
                    <dd>SQL tonen of lezen</dd>
                    <dt>setData(columns, rows, totalCount)</dt>
                    <dd>Rijen tonen in het tabblad Data</dd>
                    <dt>setLoading(bool) / setError(message)</dt>
                    <dd>Laadtoestand of foutmelding</dd>
                    <dt>toggle() / refresh()</dt>
                    <dd>In- of uitklappen; <code>refresh</code> versturen</dd>
                    <dt>enterEditMode() / exitEditMode()</dt>
                    <dd>Bewerken van de SQL starten of stoppen</dd>
                    <dt>setSqlOnlyMode(enabled, message)</dt>
                    <dd>Melding dat het rapport alleen nog als SQL bestaat</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>refresh</dt>
                    <dd><code>{ tab }</code></dd>
                    <dt>sql-change</dt>
                    <dd><code>{ sql, requestSync }</code></dd>
                    <dt>sync-request</dt>
                    <dd>Gebruiker wil de SQL terugzetten naar de visuele editor: <code>{ sql }</code></dd>
                    <dt>tab-change / collapse-change</dt>
                    <dd><code>{ tab }</code>, <code>{ collapsed }</code></dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="cma-sql-editor">
        <div class="component-header">
            <h2>cma-sql-editor</h2>
            <span class="tag cma">CMA</span>
            <p class="component-description">SQL-invoerveld met regelnummers, kleuring, automatisch inspringen en een opmaakknop. <a href="#cma-query-preview">cma-query-preview</a> gebruikt hem als bewerkmodus: in de rapportgenerator is dit het veld achter Bewerken en de SQL-modus.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <pre class="storybook__code"><code>&lt;cma-sql-editor id="sqlEditor" placeholder="SELECT * FROM ..."&gt;&lt;/cma-sql-editor&gt;
&lt;script&gt;
const editor = document.getElementById('sqlEditor');
editor.sql = 'SELECT * FROM tblDeelnemer';
editor.addEventListener('execute', e =&gt; console.log(e.detail.sql));
&lt;/script&gt;</code></pre>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>placeholder</dt>
                    <dd>Default: <code>"SELECT * FROM ..."</code></dd>
                    <dt>readonly</dt>
                    <dd>Alleen tonen, niet bewerken</dd>
                </dl>
                <h4>Methodes</h4>
                <dl>
                    <dt>sql</dt>
                    <dd>Property: SQL lezen of zetten</dd>
                    <dt>setError(message) / clearError()</dt>
                    <dd>Foutmelding onder het veld tonen of weghalen</dd>
                    <dt>format()</dt>
                    <dd>SQL inspringen</dd>
                    <dt>focus()</dt>
                    <dd>Cursor in het veld</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>change</dt>
                    <dd><code>{ sql }</code>, 300 ms na de laatste toetsaanslag</dd>
                    <dt>execute</dt>
                    <dd>Ctrl+Enter: <code>{ sql }</code></dd>
                </dl>
            </div>
        </div>
    </section>

    <!-- ================================================================ -->
    <!-- ONTWERPSYSTEEM -->
    <!-- ================================================================ -->

    <section class="component-section" id="badges">
        <div class="component-header">
            <h2>Badges</h2>
            <span class="tag">Ontwerp</span>
            <p class="component-description">Status- en notificatiebadges voor labels, tellers en indicatoren.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <h4>Status badges</h4>
                <div class="sb-flex-gap8-wrap-mb16">
                    <span class="badge badge-success">Actief</span>
                    <span class="badge badge-error">Fout</span>
                    <span class="badge badge-warning">Waarschuwing</span>
                    <span class="badge badge-info">Informatie</span>
                    <span class="badge badge-muted">Inactief</span>
                </div>

                <h4>lib-label varianten</h4>
                <div class="sb-flex-gap8-wrap-ac-mb16">
                    <lib-label type="information">Informatie</lib-label>
                    <lib-label type="success">Succes</lib-label>
                    <lib-label type="warning">Waarschuwing</lib-label>
                    <lib-label type="error">Fout</lib-label>
                </div>

                <h4>lib-label formaten</h4>
                <div class="sb-flex-gap8-wrap-ac-mb16">
                    <lib-label type="information" size="small">Klein</lib-label>
                    <lib-label type="information" size="normal">Normaal</lib-label>
                    <lib-label type="information" size="large">Groot</lib-label>
                </div>

                <h4>lib-label met icoon</h4>
                <div class="sb-flex-gap8-wrap-ac-mb16">
                    <lib-label type="success"><span class="lnr lnr-checkmark-circle"></span> Goedgekeurd</lib-label>
                    <lib-label type="error"><span class="lnr lnr-cross-circle"></span> Afgekeurd</lib-label>
                    <lib-label type="warning"><span class="lnr lnr-warning"></span> Let op</lib-label>
                </div>

                <h4>Notificatie badge (.have_data)</h4>
                <div class="sb-flex-gap20-ac">
                    <span class="sb-rel">Menu-item <span class="have_data sb-positistatic-floatnone">3</span></span>
                    <span class="sb-rel">Taken <span class="have_data loading sb-positistatic-floatnone">...</span> (loading)</span>
                </div>
            </div>
            <div class="component-options">
                <h4>.badge classes</h4>
                <dl>
                    <dt>.badge</dt>
                    <dd>Basistijl: inline-block, uppercase, vet, afgeronde hoeken</dd>
                    <dt>.badge-success</dt>
                    <dd>Groen, witte tekst</dd>
                    <dt>.badge-error</dt>
                    <dd>Rood, witte tekst</dd>
                    <dt>.badge-warning</dt>
                    <dd>Geel, zwarte tekst</dd>
                    <dt>.badge-info</dt>
                    <dd>Blauw (primary), witte tekst</dd>
                    <dt>.badge-muted</dt>
                    <dd>Grijs met rand, gedempte tekst</dd>
                </dl>
                <h4>lib-label attributen</h4>
                <dl>
                    <dt>type</dt>
                    <dd><code>information</code>, <code>success</code>, <code>warning</code>, <code>error</code> (default: geen, neutrale stijl)</dd>
                    <dt>size</dt>
                    <dd><code>small</code>, <code>normal</code>, <code>large</code> (default: <code>"normal"</code>)</dd>
                </dl>
                <h4>.have_data</h4>
                <dl>
                    <dt>.have_data</dt>
                    <dd>Ronde notificatiebadge (accent kleur, wit getal)</dd>
                    <dt>.have_data.loading</dt>
                    <dd>Pulserende animatie voor laden</dd>
                </dl>
                <h4>Notities</h4>
                <dl>
                    <dt>lib-label</dt>
                    <dd>Pure CSS, geen JavaScript nodig. Verbergt zichzelf als leeg (<code>:empty</code>)</dd>
                    <dt>.badge</dt>
                    <dd>Gebruikt CSS variabelen (<code>--color-success</code>, etc.) voor thema-integratie</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="form-controls">
        <div class="component-header">
            <h2>Formuliervelden</h2>
            <span class="tag">Ontwerp</span>
            <p class="component-description">Standaard stijlen voor formulierinvoer. Een leeg verplicht veld toont links een rode streep van 3px; gevuld is het een gewoon veld. De streep verandert niets aan de maat of de plek van de tekst: bij een veld is het de rand van 1px in rood plus 2px schaduw erbinnen, bij groepen, lib-switch en de html-editor een streep ernaast (in de ruimte van de cel).</p>
        </div>
        <div class="component-body">
            <cma-tabs tabs='["Standaard elementen", "Webcomponenten"]'>
                <!-- Tab 0: Standaard HTML elementen -->
                <div slot="tab-0">
                    <table class="form-controls-table sb-w100pct-collapse-bgsurface">
                        <thead>
                            <tr class="sb-bgheader">
                                <th class="sb-p10-links-rand-w150">Veldtype</th>
                                <th class="sb-p10-links-rand">Verplicht (leeg)</th>
                                <th class="sb-p10-links-rand">Normaal</th>
                                <th class="sb-p10-links-rand">Readonly</th>
                                <th class="sb-p10-links-rand">Disabled</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td class="sb-p10-rand-fw500">Tekstveld</td>
                                <td class="sb-p10-rand"><input type="text" class="form-control sb-w150" data-required="true" required placeholder="Verplicht..."></td>
                                <td class="sb-p10-rand"><input type="text" class="form-control sb-w150" placeholder="Tekst invoeren..."></td>
                                <td class="sb-p10-rand"><input type="text" class="form-control sb-w150" value="Readonly waarde" readonly></td>
                                <td class="sb-p10-rand"><input type="text" class="form-control sb-w150" value="Disabled waarde" disabled></td>
                            </tr>
                            <tr>
                                <td class="sb-p10-rand-fw500">E-mail</td>
                                <td class="sb-p10-rand"><input type="email" class="form-control sb-w150" data-required="true" required placeholder="Verplicht..."></td>
                                <td class="sb-p10-rand"><input type="email" class="form-control sb-w150" placeholder="naam@domein.nl"></td>
                                <td class="sb-p10-rand"><input type="email" class="form-control sb-w150" value="jan@voorbeeld.nl" readonly></td>
                                <td class="sb-p10-rand"><input type="email" class="form-control sb-w150" value="jan@voorbeeld.nl" disabled></td>
                            </tr>
                            <tr>
                                <td class="sb-p10-rand-fw500">Keuzelijst</td>
                                <td class="sb-p10-rand">
                                    <select class="form-control sb-w150" data-required="true" required>
                                        <option value="">-- Kies --</option>
                                        <option value="1">Optie 1</option>
                                        <option value="2">Optie 2</option>
                                    </select>
                                </td>
                                <td class="sb-p10-rand">
                                    <select class="form-control sb-w150">
                                        <option>Optie 1</option>
                                        <option>Optie 2</option>
                                        <option>Optie 3</option>
                                    </select>
                                </td>
                                <td class="sb-p10-rand"><input type="text" class="form-control sb-w150" value="Optie 2" readonly></td>
                                <td class="sb-p10-rand">
                                    <select class="form-control sb-w150" disabled>
                                        <option>Optie 2</option>
                                    </select>
                                </td>
                            </tr>
                            <tr>
                                <td class="sb-p10-rand-fw500">Selectievakje</td>
                                <td class="sb-p10-rand">
                                    <div class="checkboxcontrolgroup" data-required="true">
                                        <label><input type="checkbox"> Niet aangevinkt</label>
                                        <label><input type="checkbox"> Aangevinkt</label>
                                    </div>
                                </td>
                                <td class="sb-p10-rand">
                                    <div class="checkboxcontrolgroup">
                                        <label><input type="checkbox"> Niet aangevinkt</label>
                                        <label><input type="checkbox" checked> Aangevinkt</label>
                                    </div>
                                </td>
                                <td class="sb-p10-rand">
                                    <div class="checkboxcontrolgroup">
                                        <label><input type="checkbox" onclick="return false;"> Niet aangevinkt</label>
                                        <label><input type="checkbox" checked onclick="return false;"> Aangevinkt</label>
                                    </div>
                                </td>
                                <td class="sb-p10-rand">
                                    <div class="checkboxcontrolgroup">
                                        <label><input type="checkbox" disabled> Niet aangevinkt</label>
                                        <label><input type="checkbox" checked disabled> Aangevinkt</label>
                                    </div>
                                </td>
                            </tr>
                            <tr>
                                <td class="sb-p10-rand-fw500">Keuzerondje</td>
                                <td class="sb-p10-rand">
                                    <div class="radiocontrolgroup sb-p8" data-required="true">
                                        <label><input type="radio" name="demo-radio-req"> Keuze 1</label>
                                        <label><input type="radio" name="demo-radio-req"> Keuze 2</label>
                                    </div>
                                </td>
                                <td class="sb-p10-rand">
                                    <label><input type="radio" name="demo-radio-normal"> Keuze 1</label><br>
                                    <label><input type="radio" name="demo-radio-normal" checked> Keuze 2</label>
                                </td>
                                <td class="sb-p10-rand">
                                    <label><input type="radio" name="demo-radio-readonly" onclick="return false;"> Keuze 1</label><br>
                                    <label><input type="radio" name="demo-radio-readonly" checked onclick="return false;"> Keuze 2</label>
                                </td>
                                <td class="sb-p10-rand">
                                    <label><input type="radio" name="demo-radio-disabled" disabled> Keuze 1</label><br>
                                    <label><input type="radio" name="demo-radio-disabled" checked disabled> Keuze 2</label>
                                </td>
                            </tr>
                            <tr>
                                <td class="sb-p10-rand-fw500">Tekstvak</td>
                                <td class="sb-p10-rand"><textarea class="form-control sb-w150" data-required="true" required rows="2" placeholder="Verplicht..."></textarea></td>
                                <td class="sb-p10-rand"><textarea class="form-control sb-w150" rows="2" placeholder="Meerdere regels..."></textarea></td>
                                <td class="sb-p10-rand"><textarea class="form-control sb-w150" rows="2" readonly>Readonly tekst over meerdere regels</textarea></td>
                                <td class="sb-p10-rand"><textarea class="form-control sb-w150" rows="2" disabled>Disabled tekst</textarea></td>
                            </tr>
                            <tr>
                                <td class="sb-p10-rand-fw500">Bestand</td>
                                <td class="sb-p10-rand"><input type="file" class="form-control sb-w150" data-required="true" required></td>
                                <td class="sb-p10-rand"><input type="file" class="form-control sb-w150"></td>
                                <td class="sb-p10-rand"><input type="text" class="form-control sb-w150" value="document.pdf" readonly></td>
                                <td class="sb-p10-rand"><input type="file" class="form-control sb-w150" disabled></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Tab 1: Webcomponenten -->
                <div slot="tab-1">
                    <table class="form-controls-table sb-w100pct-collapse-bgsurface">
                        <thead>
                            <tr class="sb-bgheader">
                                <th class="sb-p10-links-rand-w150">Veldtype</th>
                                <th class="sb-p10-links-rand">Verplicht (leeg)</th>
                                <th class="sb-p10-links-rand">Normaal</th>
                                <th class="sb-p10-links-rand">Readonly</th>
                                <th class="sb-p10-links-rand">Disabled</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td class="sb-p10-rand-fw500">lib-combo</td>
                                <td class="sb-p10-rand"><lib-combo class="sb-w150" name="combo-req" placeholder="Verplicht..." data-required="true" required></lib-combo></td>
                                <td class="sb-p10-rand"><lib-combo class="sb-w150" name="combo-normal" placeholder="Selecteer..." value="2"></lib-combo></td>
                                <td class="sb-p10-rand"><lib-combo class="sb-w150" name="combo-readonly" value="1" readonly></lib-combo></td>
                                <td class="sb-p10-rand"><lib-combo class="sb-w150" name="combo-disabled" placeholder="Niet beschikbaar" disabled></lib-combo></td>
                            </tr>
                            <tr>
                                <td class="sb-p10-rand-fw500">lib-switch</td>
                                <td class="sb-p10-rand"><lib-switch name="switch-req" data-required="true"></lib-switch></td>
                                <td class="sb-p10-rand"><lib-switch name="switch-normal" checked></lib-switch></td>
                                <td class="sb-p10-rand"><lib-switch name="switch-readonly" readonly checked></lib-switch></td>
                                <td class="sb-p10-rand"><lib-switch name="switch-disabled" disabled></lib-switch></td>
                            </tr>
                            <tr>
                                <td class="sb-p10-rand-fw500">lib-datepicker</td>
                                <td class="sb-p10-rand"><lib-datepicker data-required="true" required></lib-datepicker></td>
                                <td class="sb-p10-rand"><lib-datepicker value="2024-01-15"></lib-datepicker></td>
                                <td class="sb-p10-rand"><lib-datepicker value="2024-01-15" readonly></lib-datepicker></td>
                                <td class="sb-p10-rand"><lib-datepicker value="2024-01-15" disabled></lib-datepicker></td>
                            </tr>
                            <tr>
                                <td class="sb-p10-rand-fw500">lib-timepicker</td>
                                <td class="sb-p10-rand"><lib-timepicker data-required="true" required></lib-timepicker></td>
                                <td class="sb-p10-rand"><lib-timepicker value="14:30"></lib-timepicker></td>
                                <td class="sb-p10-rand"><lib-timepicker value="14:30" readonly></lib-timepicker></td>
                                <td class="sb-p10-rand"><lib-timepicker value="14:30" disabled></lib-timepicker></td>
                            </tr>
                            <tr>
                                <td class="sb-p10-rand-fw500">cma-htmledit</td>
                                <td class="sb-p10-rand">
                                    <textarea id="ckeditor-req-empty" data-required="true" required></textarea>
                                </td>
                                <td class="sb-p10-rand">
                                    <textarea id="ckeditor-normal">Dit is tekst in de editor.</textarea>
                                </td>
                                <td class="sb-p10-rand">
                                    <textarea id="ckeditor-readonly">Readonly tekst</textarea>
                                </td>
                                <td class="sb-p10-rand">
                                    <textarea id="ckeditor-disabled">Disabled tekst</textarea>
                                </td>
                            </tr>
                        </tbody>
                    </table>

                    <script>
                    (function() {
                        // CKEditor loaded in blockeditor section
                        if (typeof CKEDITOR === 'undefined' || typeof CMA === 'undefined' || !CMA.initCKEditor) return;

                        // Required empty
                        CMA.initCKEditor('ckeditor-req-empty', { height: 80 });

                        // Normal with content
                        CMA.initCKEditor('ckeditor-normal', { height: 80 });

                        // Readonly
                        CMA.initCKEditor('ckeditor-readonly', { height: 80, readOnly: true });

                        // Disabled (simulate with readonly + opacity)
                        var disabledEditor = CMA.initCKEditor('ckeditor-disabled', { height: 80, readOnly: true });
                        if (disabledEditor) {
                            disabledEditor.on('instanceReady', function() {
                                var container = document.getElementById('cke_ckeditor-disabled');
                                if (container) {
                                    container.classList.add('sb-uitgeschakeld');
                                }
                            });
                        }
                    })();
                    </script>
                    <script>
                    // Initialize lib-combo demo options in form-controls table
                    (function() {
                        var demoOptions = [
                            { value: '1', label: 'Optie 1' },
                            { value: '2', label: 'Optie 2' },
                            { value: '3', label: 'Optie 3' }
                        ];
                        customElements.whenDefined('lib-combo').then(function() {
                            document.querySelectorAll('#form-controls .form-controls-table lib-combo').forEach(function(combo) {
                                requestAnimationFrame(function() {
                                    if (typeof combo.setOptions === 'function') {
                                        combo.setOptions(demoOptions);
                                    }
                                });
                            });
                        });
                    })();
                    </script>
                </div>
            </cma-tabs>
        </div>
    </section>

    <section class="component-section" id="colors">
        <div class="component-header">
            <h2>Kleuren</h2>
            <span class="tag">Ontwerp</span>
            <p class="component-description">CSS variabelen voor licht/donker modus.</p>
        </div>
        <div class="component-body">
            <!-- Primaire kleuren -->
            <h3 class="sb-m20-0-10-0-kleurheading-color">Primaire kleuren</h3>
            <p class="color-description">Hoofdkleuren voor links, knoppen en interactieve elementen.</p>
            <div class="component-example">
                <div class="color-grid">
                    <div class="color-swatch sb-bgprimary">--color-primary</div>
                    <div class="color-swatch sb-bgprimary-hover">--color-primary-hover</div>
                    <div class="color-swatch sb-bgprimary-dark">--color-primary-dark</div>
                    <div class="color-swatch sb-bgprimary-light-kleurprimary">--color-primary-light</div>
                    <div class="color-swatch sb-bgaccent">--color-accent</div>
                    <div class="color-swatch sb-bgaccent-hover">--color-accent-hover</div>
                    <div class="color-swatch sb-bgdanger">--color-danger</div>
                    <div class="color-swatch sb-bgdanger-hover">--color-danger-hover</div>
                </div>
            </div>

            <!-- Statuskleuren -->
            <h3 class="sb-m20-0-10-0-kleurheading-color">Statuskleuren</h3>
            <p class="color-description">Semantische kleuren voor succes, fout, waarschuwing en info. Elk heeft bg, text en border varianten.</p>
            <div class="component-example">
                <div class="color-grid">
                    <div class="color-swatch sb-bgsuccess">--color-success</div>
                    <div class="color-swatch sb-bgsuccess-bg-kleursucces-bd39c">--color-success-bg</div>
                    <div class="color-swatch sb-bgerror">--color-error</div>
                    <div class="color-swatch sb-bgerror-bg-kleurerror-te-306f1">--color-error-bg</div>
                    <div class="color-swatch sb-bgwarning-kleur333">--color-warning</div>
                    <div class="color-swatch sb-bgwarning-bg-kleurwarnin-9e000">--color-warning-bg</div>
                    <div class="color-swatch sb-bginfo">--color-info</div>
                    <div class="color-swatch sb-bginfo-bg-kleurinfo-text-5ed5c">--color-info-bg</div>
                </div>
            </div>

            <!-- Label/badge kleuren -->
            <h3 class="sb-m20-0-10-0-kleurheading-color">Label/badge kleuren</h3>
            <p class="color-description">Verloopkleuren voor statuslabels in lib-components.</p>
            <div class="component-example">
                <div class="color-grid">
                    <div class="color-swatch sb-bglabel-info-bg-kleurlab-a212b">--label-info-bg</div>
                    <div class="color-swatch sb-bglabel-warning-bg-kleur-27a73">--label-warning-bg</div>
                    <div class="color-swatch sb-bglabel-error-bg-kleurla-8c1b5">--label-error-bg</div>
                    <div class="color-swatch sb-bglabel-success-bg-kleur-45543">--label-success-bg</div>
                </div>
            </div>

            <!-- Achtergrondkleuren -->
            <h3 class="sb-m20-0-10-0-kleurheading-color">Achtergrondkleuren</h3>
            <p class="color-description">Achtergrondkleuren voor verschillende UI-lagen: body, oppervlakken, kaarten, invoervelden.</p>
            <div class="component-example">
                <div class="color-grid">
                    <div class="color-swatch sb-bgbody-kleurprimary-rand">--bg-body</div>
                    <div class="color-swatch sb-bgcontent-kleurprimary-rand">--bg-content</div>
                    <div class="color-swatch sb-bgsurface-kleurprimary-rand">--bg-surface</div>
                    <div class="color-swatch sb-bgsurface-alt-kleurprimary-rand">--bg-surface-alt</div>
                    <div class="color-swatch sb-bgcard-kleurprimary-rand">--bg-card</div>
                    <div class="color-swatch sb-bghover-kleurprimary-rand">--bg-hover</div>
                    <div class="color-swatch sb-bginput-kleurprimary-rand">--bg-input</div>
                    <div class="color-swatch sb-bgdisabled-kleurdisabled-rand">--bg-disabled</div>
                    <div class="color-swatch sb-bgdropdown-kleurprimary-rand">--bg-dropdown</div>
                </div>
            </div>

            <!-- Knopachtergronden -->
            <h3 class="sb-m20-0-10-0-kleurheading-color">Knopachtergronden</h3>
            <p class="color-description">Achtergrondkleuren voor de vier knoptypes. Elke knop heeft 3 states: standaard, hover en active.</p>
            <div class="component-example">
                <div class="color-grid">
                    <div class="color-swatch sb-bgbutton-primary-kleurfff">--bg-button-primary</div>
                    <div class="color-swatch sb-bgbutton-primary-hover-kleurfff">--bg-button-primary-hover</div>
                    <div class="color-swatch sb-bgbutton-primary-active-kleurfff">--bg-button-primary-active</div>
                    <div class="color-swatch sb-bgbutton-secondary-kleurfff">--bg-button-secondary</div>
                    <div class="color-swatch sb-bgbutton-secondary-hover-kleurfff">--bg-button-secondary-hover</div>
                    <div class="color-swatch sb-bgbutton-secondary-activ-129f8">--bg-button-secondary-active</div>
                    <div class="color-swatch sb-bgbutton-cancel-kleurprimary">--bg-button-cancel</div>
                    <div class="color-swatch sb-bgbutton-cancel-hover-kl-e7e52">--bg-button-cancel-hover</div>
                    <div class="color-swatch sb-bgbutton-cancel-active-k-09ea1">--bg-button-cancel-active</div>
                    <div class="color-swatch sb-bgbutton-success-kleurfff">--bg-button-success</div>
                    <div class="color-swatch sb-bgbutton-success-hover-kleurfff">--bg-button-success-hover</div>
                    <div class="color-swatch sb-bgbutton-success-active-kleurfff">--bg-button-success-active</div>
                </div>
                <div class="sb-flex-gap15-mt15">
                    <button class="btn btn-primary">Primair</button>
                    <button class="btn btn-secondary">Secundair</button>
                    <button class="btn btn-cancel">Annuleren</button>
                    <button class="btn btn-success">Succes</button>
                </div>
            </div>

            <!-- Tekstkleuren -->
            <h3 class="sb-m20-0-10-0-kleurheading-color">Tekstkleuren</h3>
            <p class="color-description">Tekstkleuren voor primaire, secundaire en gedempte content. Inclusief linkkleuren.</p>
            <div class="component-example">
                <div class="color-grid color-grid-text">
                    <div class="color-swatch-text"><span class="sb-kleurprimary-5d65">--text-primary</span><span class="hex-val"><span class="hex-light">#333</span><span class="hex-dark">#dedede</span></span></div>
                    <div class="color-swatch-text"><span class="sb-kleursecondary">--text-secondary</span><span class="hex-val"><span class="hex-light">#666</span><span class="hex-dark">#aaa</span></span></div>
                    <div class="color-swatch-text"><span class="sb-kleurmuted">--text-muted</span><span class="hex-val"><span class="hex-light">#999</span><span class="hex-dark">#888</span></span></div>
                    <div class="color-swatch-text"><span class="sb-kleurdisabled">--text-disabled</span><span class="hex-val"><span class="hex-light">#ccc</span><span class="hex-dark">#555</span></span></div>
                    <div class="color-swatch-text"><span class="sb-bgprimary-p2-6-kleurinverse">--text-inverse</span><span class="hex-val"><span class="hex-light">#fff</span><span class="hex-dark">#1a1a1a</span></span></div>
                    <div class="color-swatch-text"><span class="sb-kleurlink">--text-link</span><span class="hex-val"><span class="hex-light">#204496</span><span class="hex-dark">#5a8dee</span></span></div>
                    <div class="color-swatch-text"><span class="sb-kleurlink-hover">--text-link-hover</span><span class="hex-val"><span class="hex-light">#077ab2</span><span class="hex-dark">#ff7a1a</span></span></div>
                    <div class="color-swatch-text"><span class="sb-kleurheading-color">--heading-color</span><span class="hex-val"><span class="hex-light">#669</span><span class="hex-dark">#88b</span></span></div>
                </div>
            </div>

            <!-- Tabelkleuren -->
            <h3 class="sb-m20-0-10-0-kleurheading-color">Tabelkleuren</h3>
            <p class="color-description">Kleuren voor tabelkoppen, afwisselende rijen, hover en actieve toestanden.</p>
            <div class="component-example">
                <div class="color-grid">
                    <div class="color-swatch sb-bgtable-header-bg-kleurp-2e0de">--table-header-bg</div>
                    <div class="color-swatch sb-bgtable-row-odd-kleurprimary-rand">--table-row-odd</div>
                    <div class="color-swatch sb-bgtable-row-even-kleurpr-34002">--table-row-even</div>
                    <div class="color-swatch sb-bgtable-row-hover-kleurp-13cfe">--table-row-hover</div>
                    <div class="color-swatch sb-bgtable-row-active-kleur-8e2fb">--table-row-active</div>
                    <div class="color-swatch sb-bgtable-border-h40">--table-border</div>
                </div>
            </div>

            <!-- Boom/menu kleuren -->
            <h3 class="sb-m20-0-10-0-kleurheading-color">Boom/menu kleuren</h3>
            <p class="color-description">Kleuren voor boomnavigatie items en menu's.</p>
            <div class="component-example">
                <div class="color-grid">
                    <div class="color-swatch sb-bgtree-hover-bg-kleurprimary-rand">--tree-hover-bg</div>
                    <div class="color-swatch sb-bgtree-active-bg-kleurtr-a14e2">--tree-active-bg</div>
                    <div class="color-swatch sb-bgtree-active-bg-kleurtr-6f5cf">--tree-active-bordercolor</div>
                    <div class="color-swatch sb-bgtab-bar-bg-kleurprimary-rand">--tab-bar-bg</div>
                </div>
            </div>

            <!-- Popup/dialoog kleuren -->
            <h3 class="sb-m20-0-10-0-kleurheading-color">Popup/dialoog kleuren</h3>
            <p class="color-description">Kleuren voor dialoogvensters, zijpanelen en overlays.</p>
            <div class="component-example">
                <div class="color-grid">
                    <div class="color-swatch sb-bgpopup-bg-kleurpopup-te-68502">--popup-bg</div>
                    <div class="color-swatch sb-bgpopup-caption-bg-kleur-42b6c">--popup-caption-bg</div>
                    <div class="color-swatch sb-bgpopup-close-hover">--popup-close-hover</div>
                </div>
            </div>

            <!-- Werkbalkkleuren -->
            <h3 class="sb-m20-0-10-0-kleurheading-color">Werkbalkkleuren</h3>
            <p class="color-description">Kleuren voor werkbalken en actiebalken.</p>
            <div class="component-example">
                <div class="color-grid">
                    <div class="color-swatch sb-bgtoolbar-bg-kleurprimar-4a646">--toolbar-bg</div>
                    <div class="color-swatch sb-bgtoolbar-border-kleurinverse">--toolbar-border</div>
                </div>
            </div>

            <!-- Groepskopkleuren -->
            <h3 class="sb-m20-0-10-0-kleurheading-color">Groepskopkleuren</h3>
            <p class="color-description">Verloopkleuren voor groepskoppen.</p>
            <div class="component-example">
                <div class="color-grid">
                    <div class="color-swatch sb-bgheader-kleurprimary-rand">--bg-header</div>
                    <div class="color-swatch sb-bgheader-end-kleurprimary-rand">--bg-header-end</div>
                    <div class="color-swatch sb-bgheader-hover-kleurprimary-rand">--bg-header-hover</div>
                </div>
            </div>

            <!-- Schaduwen -->
            <h3 class="sb-m20-0-10-0-kleurheading-color">Schaduwen</h3>
            <p class="color-description">Box shadow presets voor verschillende elevatieniveaus.</p>
            <div class="component-example">
                <div class="sb-flex-gap20-wrap">
                    <div class="sb-w100-h60-db2af">--shadow-md</div>
                    <div class="sb-w100-h60-64aaa">--shadow-lg</div>
                </div>
            </div>

            <div class="code-block">/* CSS variabelen gebruiken */
background-color: var(--bg-surface);
color: var(--text-primary);
border: 1px solid var(--border-color);
box-shadow: var(--shadow-md);</div>
        </div>
    </section>

    <section class="component-section" id="buttons">
        <div class="component-header">
            <h2>Knoppen</h2>
            <span class="tag">Ontwerp</span>
            <p class="component-description">Standaard knopstijlen voor consistente UI.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="playground">
                    <textarea><div class="demo-row">
    <span class="demo-label">Primair:</span>
    <button class="btn btn-primary">
        <span class="lnr lnr-checkmark-circle"></span> Opslaan
    </button>
    <button class="btn btn-primary" disabled>
        <span class="lnr lnr-checkmark-circle"></span> Disabled
    </button>
</div>
<div class="demo-row">
    <span class="demo-label">Secundair:</span>
    <button class="btn btn-secondary">
        <span class="lnr lnr-cog"></span> Instellingen
    </button>
    <button class="btn btn-secondary" disabled>
        <span class="lnr lnr-cog"></span> Disabled
    </button>
</div>
<div class="demo-row">
    <span class="demo-label">Annuleren:</span>
    <button class="btn btn-cancel">
        <span class="lnr lnr-cross"></span> Annuleren
    </button>
    <button class="btn btn-cancel" disabled>
        <span class="lnr lnr-cross"></span> Disabled
    </button>
</div>
<div class="demo-row">
    <span class="demo-label">Succes:</span>
    <button class="btn btn-success">
        <span class="lnr lnr-checkmark-circle"></span> Succes
    </button>
    <button class="btn btn-success" disabled>
        <span class="lnr lnr-checkmark-circle"></span> Disabled
    </button>
</div>
<div class="demo-row">
    <span class="demo-label">Standaard:</span>
    <button class="btn">Standaard knop</button>
    <button class="btn" disabled>
        <span class="lnr lnr-lock"></span> Disabled
    </button>
</div>
<div class="demo-row" style="margin-top: 12px; padding-top: 12px; border-top: 1px solid var(--border-light);">
    <span class="demo-label">Active state:</span>
    <span style="font-size: var(--font-size-sm); color: var(--text-muted);">Klik en houd ingedrukt om het :active effect te zien (inset schaduw + donkerder achtergrond)</span>
</div></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>CSS Classes</h4>
                <dl>
                    <dt>.btn</dt>
                    <dd>Basis knopstijl (verplicht)</dd>
                    <dt>.btn-primary</dt>
                    <dd>Primaire actie (--color-primary)</dd>
                    <dt>.btn-secondary</dt>
                    <dd>Secundaire actie (--color-primary)</dd>
                    <dt>.btn-cancel</dt>
                    <dd>Annuleer actie (grijs)</dd>
                    <dt>.btn-success</dt>
                    <dd>Succes actie (groen)</dd>
                    <dt>.btn-sm</dt>
                    <dd>Kleinere variant</dd>
                    <dt>In een tabel (<code>table</code>, <code>lib-table</code>)</dt>
                    <dd><code>.btn</code>: donkere letters zonder achtergrond, ook met alleen een icoon; <code>.btn-primary</code>: gevuld, voor een actie met tekst</dd>
                </dl>
                <h4>Attributen</h4>
                <dl>
                    <dt>disabled</dt>
                    <dd>Schakel knop uit</dd>
                    <dt>type</dt>
                    <dd>button | submit | reset</dd>
                </dl>
                <h4>States</h4>
                <dl>
                    <dt>:hover</dt>
                    <dd>Donkerder achtergrond</dd>
                    <dt>:active</dt>
                    <dd>Inset schaduw + donkerste achtergrond</dd>
                    <dt>:disabled</dt>
                    <dd>Verlaagde opacity, geen hover/active</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="toolpagina">
        <div class="component-header">
            <h2>Toolpagina</h2>
            <span class="tag">Ontwerp</span>
            <p class="component-description">De vaste opbouw van een pagina in <code>cma/tools/</code>: dezelfde toolbar, dezelfde marges en de standaardcontrols, zodat elke tool er hetzelfde uitziet en geen eigen opmaak nodig heeft. Uitleg: documentatie, <span class="storybook__em">Een CMA-tool toevoegen</span>.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <h4>Opbouw in PHP</h4>
                <pre class="storybook__code"><code>cma_html_header('Titel');
echo '&lt;body class="contentbody tools tool-&lt;naam&gt;"&gt;';
ob_start();                                   // acties van de hele pagina: achter de ondertitel
ToolbarHelper::button('javascript:doeIets()', 'lnr-play', true, 'Uitvoeren', 'Uitvoeren');
$acties = ob_get_clean();
ToolbarHelper::tool('Titel', 'Ondertitel: wat deze tool doet', $acties);   // geen Print en geen datum
echo '&lt;div id="c" class="tools"&gt;';
// eventueel &lt;cma-tabs tabs='["Eerste", "Tweede"]'&gt; als eerste element: sluit aan op de toolbar
// ... inhoud, zie hieronder ...
echo '&lt;/div&gt;&lt;/body&gt;&lt;/html&gt;';</code></pre>

                <h4>Inhoud</h4>
                <div>
                    <lib-message type="info" compact>Een melding of status bovenaan: <code>lib-message</code> (info, success, warning, error).</lib-message>

                    <h2><span class="lnr lnr-cog"></span> Instellingen <span class="cma-tool__teller">(3)</span></h2>
                    <div class="cma-tool__formulier">
                        <div class="cma-tool__velden">
                            <lib-field label="Database" class="cma-tool__veld--smal"><select id="sbToolDb"><option>data</option><option>users</option></select></lib-field>
                            <lib-field label="Tabel" class="cma-tool__veld--breed">
                                <lib-combo id="sbToolTabel" placeholder="Selecteer een tabel">
                                    <option value="tblOpleidingen">tblOpleidingen</option>
                                    <option value="tblDeelname">tblDeelname</option>
                                    <option value="tblLogins">tblLogins</option>
                                </lib-combo>
                            </lib-field>
                        </div>
                        <div class="cma-tool__velden">
                            <lib-field label="Naam" value="opleidingen" helper="Een hint onder het veld: het attribuut helper"></lib-field>
                            <lib-field label="Aantal" type="number" value="25" class="cma-tool__veld--smal"></lib-field>
                        </div>
                        <div class="cma-tool__opties">
                            <label class="lib-switch-label"><lib-switch checked></lib-switch> Toevoegen toegestaan</label>
                            <label class="lib-switch-label"><lib-switch></lib-switch> Kopiëren toegestaan</label>
                        </div>
                        <div class="cma-tool__acties">
                            <button type="button" class="btn btn-primary"><span class="lnr lnr-checkmark-circle"></span> Opslaan</button>
                            <button type="button" class="btn btn-cancel">Annuleren</button>
                        </div>
                    </div>

                    <h2><span class="lnr lnr-list"></span> Resultaat</h2>
                    <lib-table export="n"><table class="listtable">
                            <thead><tr><th>Naam</th><th>Status</th><th>Laatst gewijzigd</th></tr></thead>
                            <tbody>
                                <tr><td>tblOpleidingen</td><td><lib-label type="success" size="small">OK</lib-label></td><td>12 november 2026</td></tr>
                                <tr><td>tblDeelname</td><td><lib-label type="warning" size="small">Index ontbreekt</lib-label></td><td>1 december 2026</td></tr>
                                <tr><td>tblLogins</td><td><lib-label type="error" size="small">Fout</lib-label></td><td>3 december 2026</td></tr>
                            </tbody>
                        </table></lib-table>
                    <p class="cma-tool__hint">Een toelichting onder een lijst: <code>p.cma-tool__hint</code>.</p>
                </div>
            </div>

            <div class="component-options">
                <h4>Onderdelen</h4>
                <dl>
                    <dt>Toolbar</dt>
                    <dd><code>ToolbarHelper::tool()</code>: titel, ondertitel en de acties van de pagina; rechts eventueel een keuze (database) en de helpknop. Geen Print en geen datum: een tool is een werkscherm, geen rapport (dat gebruikt <code>report()</code>). Geen eigen toolbar en geen rij actieknoppen bovenaan de inhoud.</dd>
                    <dt>Marges</dt>
                    <dd>Komen uit <code>style.css</code>: de inhoud op 14px van de rand en 20px onder de toolbar. Een tabstrip (<code>cma-tabs</code>) of een tabel (<code>lib-table</code>) als eerste element loopt over de volle breedte en sluit aan op de toolbar.</dd>
                    <dt>Koppen</dt>
                    <dd><code>&lt;h2&gt;</code> per sectie, met een <code>lnr</code>-icoon ervoor en eventueel <code>span.cma-tool__teller</code> erachter; <code>&lt;h3&gt;</code> alleen binnen een sectie.</dd>
                    <dt>Formulier</dt>
                    <dd><code>.cma-tool__formulier</code> met <code>.cma-tool__velden</code> (een rij velden) en elk veld een <code>lib-field</code> (label op de rand, hint met <code>helper</code>; breedte <code>cma-tool__veld--smal</code>, <code>--breed</code>, <code>--vol</code>). Om een keuze zet je de lib-field om de control heen: <code>&lt;lib-field label="Tabel"&gt;&lt;lib-combo …&gt;&lt;/lib-combo&gt;&lt;/lib-field&gt;</code>, net zo om een <code>select</code> of een bestaand <code>input</code>/<code>textarea</code> dat zijn id moet houden. Een lange lijst is een <code>lib-combo</code> (een formulierveld: de waarde gaat mee met het formulier). Ja/nee is een <code>lib-switch</code> met de tekst ernaast in <code>.cma-tool__opties</code> (<code>&lt;label class="lib-switch-label"&gt;</code>; een klik op de tekst zet hem om). Knoppen in <code>.cma-tool__acties</code>. Compacte controls in een werkbalk (zoals in <span class="storybook__em">SQL uitvoeren</span>) blijven zonder lib-field.</dd>
                    <dt>Lijsten</dt>
                    <dd><code>&lt;lib-table&gt;</code> om <code>table.listtable</code>; status in een cel met <code>lib-label</code>. Hoort een rij bij de rij erboven (uitvoer, details), zet dan <code>data-no-sort data-no-filter</code> op de koppen.</dd>
                    <dt>Meldingen en vragen</dt>
                    <dd><code>lib-message</code> op de pagina, <code>libToast()</code> voor een korte bevestiging, <code>libConfirm()</code>/<code>libChoice()</code> voor een vraag (de knop zegt wat er gebeurt).</dd>
                    <dt>Laden</dt>
                    <dd><code>lib-loader</code> (<code>active</code>, <code>size="small"</code>, <code>delay="0"</code> in een tabelcel); geen eigen spinner.</dd>
                    <dt>Groepen</dt>
                    <dd><code>cma-groupbox</code> voor een inklapbare groep met een teller.</dd>
                    <dt>Opmaak per tool</dt>
                    <dd>Alleen wat de standaard niet heeft, in <code>cma/assets/css/tools.css</code> onder <code>body.tool-&lt;naam&gt;</code>.</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="linearicons">
        <div class="component-header">
            <h2>Linearicons</h2>
        </div>
        <div class="component-body">
            <div class="component-content">
                <!-- Description skipped for cleaner layout -->

                <div class="icon-search-container sb-mb20">
                    <lib-search-input id="iconSearch" placeholder="Zoek icoon..."></lib-search-input>
                    <div id="iconSearchResults" hidden>
                        <h3>Zoekresultaten (<span id="searchResultCount">0</span>)</h3>
                        <div class="icons-grid" id="iconsGridSearch"></div>
                    </div>
                </div>

                <div id="iconDefaultView">
                <div class="component-demo">
                    <h3>Iconen in gebruik (<span id="usedIconCount">0</span>)</h3>
                    <p class="sb-fsfssm-kleurmuted-mb10">Deze iconen zijn gedefinieerd in style.css en kunnen direct gebruikt worden.</p>
                    <div class="icons-grid" id="iconsGridUsed">
                        <!-- Gegenereerd door JavaScript -->
                    </div>
                </div>

                <details class="icons-collapsible sb-mt30">
                    <summary>Alle overige iconen (<span id="remainingIconCount">0</span>)</summary>
                    <p class="sb-fsfssm-kleurmuted-m10-0">Deze iconen zijn beschikbaar in het lettertype maar moeten eerst aan style.css worden toegevoegd voordat ze werken.</p>
                    <div class="icons-grid" id="iconsGridAll">
                        <!-- Gegenereerd door JavaScript -->
                    </div>
                </details>
                </div><!-- /iconDefaultView -->

            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>class="lnr lnr-{naam}"</dt>
                    <dd>CSS classes voor het icoon</dd>
                </dl>
                <h4>Notities</h4>
                <dl>
                    <dt>Font</dt>
                    <dd>Linearicons font (1002 iconen). Productie gebruikt een geoptimaliseerde subset (~138 iconen). Storybook laadt het volledige lettertype.</dd>
                    <dt>In gebruik</dt>
                    <dd>Iconen gedefinieerd in shared-icons.js en style.css</dd>
                    <dt>Toevoegen</dt>
                    <dd>Klik op de <span class="storybook__strong">+</span> knop bij een icoon, of handmatig toevoegen aan shared-icons.js en style.css. Daarna: <code>python3 tools/build-icon-font.py</code></dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="table-styling">
        <div class="component-header">
            <h2>Tabelstijlen</h2>
            <span class="tag">Ontwerp</span>
            <p class="component-description">CSS klassen en patronen voor <code>lib-table</code> en <code>.listtable</code>.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <h4>Voorbeeld</h4>
                <lib-table sum><table class="listtable sb-w100pct">
                    <thead>
                        <tr>
                            <th>Naam</th>
                            <th data-type="number">Aantal</th>
                            <th data-type="date">Datum</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="listrow odd"><td>Project Alpha</td><td data-type="number">42</td><td data-type="date">15-03-2026</td><td><span class="badge badge-success">Actief</span></td></tr>
                        <tr class="listrow even"><td>Project Beta</td><td data-type="number">128</td><td data-type="date">10-02-2026</td><td><span class="badge badge-warning">In afwachting</span></td></tr>
                        <tr class="listrow odd active"><td>Project Gamma (actief)</td><td data-type="number">7</td><td data-type="date">01-03-2026</td><td><span class="badge badge-info">Nieuw</span></td></tr>
                        <tr class="listrow even"><td>Project Delta</td><td data-type="number">0</td><td data-type="date">28-01-2026</td><td><span class="badge badge-error">Gestopt</span></td></tr>
                    </tbody>
                </table></lib-table>

                <h4 class="sb-mt20">Rij states</h4>
                <table class="sb-w100pct-collapse-fsfssm">
                    <tr><td class="sb-p4-8"><code>.listrow</code></td><td class="sb-p4">Klikbare rij (cursor: pointer)</td></tr>
                    <tr><td class="sb-p4-8"><code>.listrow:hover</code></td><td class="sb-p4">Blauwe outline, afgeronde hoeken</td></tr>
                    <tr><td class="sb-p4-8"><code>.listrow.active</code></td><td class="sb-p4">Geselecteerde rij (donker, inverse tekst)</td></tr>
                    <tr><td class="sb-p4-8"><code>.odd</code> / <code>.even</code></td><td class="sb-p4">Zebra-striping (#f6f6f6 / #fdfdfd)</td></tr>
                    <tr><td class="sb-p4-8"><code>.editing-row</code></td><td class="sb-p4">Gele achtergrond bij inline bewerken</td></tr>
                </table>
            </div>
            <div class="component-options">
                <h4>Tabel klassen</h4>
                <dl>
                    <dt>.listtable</dt>
                    <dd>Basistafel. Wordt automatisch toegevoegd door <code>lib-table</code></dd>
                    <dt>.listrow</dt>
                    <dd>Klikbare datarij met hover-effect</dd>
                    <dt>.filter-row</dt>
                    <dd>Rij met filterinvoer onder de header</dd>
                    <dt>.filter-input</dt>
                    <dd>Invoerveld in filterrij</dd>
                    <dt>tfoot tr.lt-sum-row</dt>
                    <dd>Totalenrij onderaan, met <code>sum</code> op <code>lib-table</code> (zie <a href="#lib-table-sum">lib-table: totalenrij</a>)</dd>
                </dl>
                <h4>Header klassen</h4>
                <dl>
                    <dt>.sortheader</dt>
                    <dd>Sorteerbare kolomheader (flex layout)</dd>
                    <dt>.sorttable_sorted</dt>
                    <dd>Oplopend gesorteerde kolom (&#x25BC; indicator)</dd>
                    <dt>.sorttable_sorted_reverse</dt>
                    <dd>Aflopend gesorteerde kolom (&#x25B2; indicator)</dd>
                    <dt>.th-header-wrapper</dt>
                    <dd>Flex container in header (label + filter + menu)</dd>
                </dl>
                <h4>Kolom data-types</h4>
                <dl>
                    <dt>data-type="number"</dt>
                    <dd>Rechts uitgelijnd, tabular-nums</dd>
                    <dt>data-type="date"</dt>
                    <dd>Geen woordafbreking (nowrap)</dd>
                    <dt>data-type="boolean"</dt>
                    <dd>Geen woordafbreking</dd>
                    <dt>data-type="currency"</dt>
                    <dd>Rechts uitgelijnd</dd>
                </dl>
                <h4>Interactieve features</h4>
                <dl>
                    <dt>.column-resize-handle</dt>
                    <dd>Sleep-handvat voor kolombreedte</dd>
                    <dt>th[draggable]</dt>
                    <dd>Kolommen herschikken via drag &amp; drop</dd>
                    <dt>.row-menu-trigger</dt>
                    <dd>Kebab-menu per rij (verschijnt bij hover)</dd>
                    <dt>.menutrigger</dt>
                    <dd>3-punts menu in header (radial-gradient dots)</dd>
                </dl>
                <h4>CSS variabelen</h4>
                <dl>
                    <dt>--lib-table-kebab-ruimte</dt>
                    <dd>Inspringing van de eerste kolom voor de drie puntjes (exportmenu in de kop, menu per rij); de puntjes staan in die ruimte, links van de tekst (default: <code>16px</code>)</dd>
                    <dt>--table-header-bg</dt>
                    <dd>Header achtergrond (default: <code>#e8ecf0</code>)</dd>
                    <dt>--table-row-hover</dt>
                    <dd>Rij hover achtergrond</dd>
                    <dt>--table-border</dt>
                    <dd>Tabelrand kleur</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="tooltips">
        <div class="component-header">
            <h2>Tooltips</h2>
            <span class="tag">Ontwerp</span>
            <p class="component-description">De tooltip van CMA en front-end: <code>libTooltip</code> (<code>library.js</code>), voor <code>data-tooltip</code> én een gewone <code>title</code>. Eén element met <code>position:fixed</code>, altijd bovenop, ook in een dialoog, een kolom met z-index of een container met <code>overflow:hidden</code>. Hij blijft in beeld (omslaan en langs de rand schuiven, het pijltje wijst naar het element) en tekent zich vanuit een popup in het hoofdvenster. Muis na een korte pauze, Tab en Esc, en op een telefoon een tik op een element dat zelf niets doet. Tekst met regels (<code>&amp;#10;</code>) of eenvoudige HTML. De CSS-regels in <code>library/css/lib-components.css</code> zijn de terugval zonder JavaScript.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="component-example">
                    <h3>Posities</h3>
                    <div class="sb-flex-gap30-wrap-p40-20">
                        <button class="btn" data-tooltip="Tooltip onderaan (standaard)">Bottom</button>
                        <button class="btn" data-tooltip="Tooltip bovenaan" data-tooltip-pos="top">Top</button>
                        <button class="btn" data-tooltip="Tooltip rechts" data-tooltip-pos="right">Right</button>
                        <button class="btn" data-tooltip="Tooltip links" data-tooltip-pos="left">Left</button>
                    </div>
                </div>

                <div class="component-example">
                    <h3>Onder een element met een hogere z-index</h3>
                    <p class="sb-fsfssm-kleurmuted-mb15">De knop staat in een blok met z-index 1; het gele blok eronder heeft z-index 5. Een CSS-tooltip zou erachter vallen.</p>
                    <div class="sb-rel-z1-p10-20">
                        <button class="btn" data-tooltip="Deze tooltip staat boven het blok eronder, ook al heeft dat een hogere z-index">Hover mij</button>
                    </div>
                    <div class="sb-rel-z5-bgwarning-bg-p12-20">Blok met z-index 5</div>
                    <div class="sb-p10-20"><span class="sb-border1-dotted-cursorhelp" data-tooltip="Eerste regel&#10;Tweede regel">Tooltip met twee regels</span></div>
                </div>

                <div class="component-example">
                    <h3>Een gewone title, langere uitleg, en aan de rand</h3>
                    <p class="sb-fsfssm-kleurmuted-mb15">Op een telefoon: tik op het vraagteken. De knop rechts staat tegen de rand: de tooltip schuift naar links en het pijltje blijft op de knop.</p>
                    <div class="sb-flex-gap20-wrap-ac-p30-20">
                        <a href="#" title="Een gewone title krijgt dezelfde tooltip" onclick="return false;">Link met een title</a>
                        <span class="lnr lnr-question-circle sb-fsfs2xl-cursorpointer" role="button" tabindex="0" aria-label="Uitleg" data-tooltip="Een langere uitleg loopt terug in regels van hoogstens 320px breed, met &lt;b&gt;vet&lt;/b&gt;, een lijst:&lt;ul&gt;&lt;li&gt;eerste punt&lt;/li&gt;&lt;li&gt;tweede punt&lt;/li&gt;&lt;/ul&gt;en een &lt;a href=&quot;https://www.example.org&quot;&gt;link&lt;/a&gt;, die aan te klikken is."></span>
                    </div>
                    <div class="sb-flex-gap20-wrap-ac-p30-20 sb-rechts">
                        <button class="btn" data-tooltip="Tegen de rechterrand: deze tooltip schuift naar links, het pijltje blijft op de knop">Rechts</button>
                    </div>
                </div>

                <div class="component-example">
                    <h3>Op verschillende elementen</h3>
                    <div class="sb-flex-gap20-wrap-ac-p30-20">
                        <span class="lnr lnr-cog sb-fsfs2xl-cursorpointer" data-tooltip="Instellingen"></span>
                        <a href="#" data-tooltip="Link met tooltip" onclick="return false;">Link</a>
                        <span class="sb-border1-dotted-cursorhelp" data-tooltip="Tekst met tooltip">Hover mij</span>
                    </div>
                </div>

                <div class="component-example">
                    <h3>Op invoervelden (JS-enhanced)</h3>
                    <p class="sb-fsfssm-kleurmuted-mb15">Input, select en textarea elementen krijgen automatisch een JavaScript tooltip (CSS pseudo-elementen werken niet op replaced elements).</p>
                    <div class="sb-flex-gap20-wrap-ac-p20">
                        <input type="text" data-tooltip="Dit is een tekstveld" placeholder="Tekstveld met tooltip" class="form-control sb-w200">
                        <select data-tooltip="Selecteer een optie" class="form-control sb-w150">
                            <option>Optie 1</option>
                            <option>Optie 2</option>
                        </select>
                        <input type="text" data-tooltip="Tooltip rechts" data-tooltip-pos="right" placeholder="Positie: right" class="form-control sb-w150">
                    </div>
                </div>

                <div class="component-example">
                    <h3>In container met overflow:hidden (JS-enhanced)</h3>
                    <p class="sb-fsfssm-kleurmuted-mb15">Tooltips in containers met overflow:hidden worden automatisch via JavaScript met position:fixed getoond, zodat ze niet worden afgeknipt.</p>
                    <div class="sb-overflowhidden-rand2-das-04fd1">
                        <span class="sb-fsfsxs-kleurmuted-blok-mb10">Container met overflow:hidden</span>
                        <button class="btn" data-tooltip="Deze tooltip wordt niet afgeknipt!">Hover mij</button>
                        <button class="btn sb-ml10" data-tooltip="Tooltip bovenaan" data-tooltip-pos="top">Top positie</button>
                    </div>
                </div>

                <div class="playground">
                    <textarea><button class="btn btn-primary" data-tooltip="Primaire actie tooltip">
    Hover voor tooltip
</button>

<!-- Op invoervelden -->
<input type="text" data-tooltip="Veld tooltip" placeholder="Input met tooltip" class="form-control" style="width: 200px; margin-top: 10px;"></textarea>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>data-tooltip</dt>
                    <dd>Tooltip tekst (verplicht)</dd>
                    <dt>data-tooltip-pos</dt>
                    <dd>Positie: <code>top</code>, <code>left</code>, <code>right</code>, <code>bottom</code> (default: <code>"bottom"</code>)</dd>
                </dl>
                <h4>Automatische JS-fallback</h4>
                <dl>
                    <dt>Input/select/textarea</dt>
                    <dd>Automatisch JS tooltip (CSS pseudo-elementen niet mogelijk)</dd>
                    <dt>overflow:hidden containers</dt>
                    <dd>Automatisch position:fixed tooltip om clipping te voorkomen</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="typography">
        <div class="component-header">
            <h2>Typografie</h2>
            <span class="tag">Ontwerp</span>
            <p class="component-description">Tekststijlen, lettertype schaal en design tokens.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <h4>Lettertype schaal</h4>
                <table class="sb-w100pct-collapse-fsfssm">
                    <thead>
                        <tr class="sb-border1-solid-border-color">
                            <th class="sb-links-p6">Variabele</th>
                            <th class="sb-links-p6">Waarde</th>
                            <th class="sb-links-p6">Voorbeeld</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr><td class="sb-p6"><code>--font-size-2xs</code></td><td class="sb-p6">10px</td><td class="sb-p6-fsfs2xs">De snelle bruine vos</td></tr>
                        <tr><td class="sb-p6"><code>--font-size-xs</code></td><td class="sb-p6">11px</td><td class="sb-p6-fsfsxs">De snelle bruine vos</td></tr>
                        <tr><td class="sb-p6"><code>--font-size-sm</code></td><td class="sb-p6">12px</td><td class="sb-p6-fsfssm">De snelle bruine vos</td></tr>
                        <tr class="sb-bgsurface-alt"><td class="sb-p6"><code>--font-size</code></td><td class="sb-p6">13px</td><td class="sb-p6-fsfont-size"><span class="storybook__strong">De snelle bruine vos</span> (basis)</td></tr>
                        <tr><td class="sb-p6"><code>--font-size-md</code></td><td class="sb-p6">14px</td><td class="sb-p6-fsfsmd">De snelle bruine vos</td></tr>
                        <tr><td class="sb-p6"><code>--font-size-lg</code></td><td class="sb-p6">16px</td><td class="sb-p6-fsfslg">De snelle bruine vos</td></tr>
                        <tr><td class="sb-p6"><code>--font-size-xl</code></td><td class="sb-p6">18px</td><td class="sb-p6-fsfsxl">De snelle bruine vos</td></tr>
                        <tr><td class="sb-p6"><code>--font-size-2xl</code></td><td class="sb-p6">20px</td><td class="sb-p6-fsfs2xl">De snelle bruine vos</td></tr>
                        <tr><td class="sb-p6"><code>--font-size-3xl</code></td><td class="sb-p6">24px</td><td class="sb-p6-fsfs3xl">De snelle bruine vos</td></tr>
                    </tbody>
                </table>

                <h4 class="sb-mt20">Koppen en tekst</h4>
                <div class="sb-mb16">
                    <h1 class="sb-m0-0-8-0">Kop 1</h1>
                    <h2 class="sb-m0-0-8-0">Kop 2</h2>
                    <h3 class="sb-m0-0-8-0">Kop 3</h3>
                    <p class="sb-m0-0-8-0">Bodytekst - Lorem ipsum dolor sit amet, consectetur adipiscing elit.</p>
                    <p class="text-muted sb-m0-0-8-0">Gedempte tekst voor secundaire informatie.</p>
                    <p class="sb-m0"><a href="#">Linktekst</a> &middot; <span class="storybook__strong">Vetgedrukt</span> &middot; <span class="storybook__em">Cursief</span> &middot; <code>code</code></p>
                </div>
            </div>
            <div class="component-options">
                <h4>Lettertype families</h4>
                <dl>
                    <dt>--font-family</dt>
                    <dd><code>"Trebuchet MS", Verdana</code> (standaard)</dd>
                    <dt>--font-family-sans</dt>
                    <dd><code>"Trebuchet MS", Verdana, sans-serif</code></dd>
                    <dt>--font-family-mono</dt>
                    <dd><code>"Consolas", "Monaco", monospace</code></dd>
                </dl>
                <h4>Kleuren</h4>
                <dl>
                    <dt>--heading-color</dt>
                    <dd><code>#666699</code> (H1, H2, toolbar titels)</dd>
                    <dt>--text-primary</dt>
                    <dd>Hoofdtekst</dd>
                    <dt>--text-secondary</dt>
                    <dd>Secundaire tekst</dd>
                    <dt>--text-muted</dt>
                    <dd>Gedempte tekst</dd>
                </dl>
                <h4>Gebruik</h4>
                <dl>
                    <dt>--font-size</dt>
                    <dd>Standaard body tekst (13px)</dd>
                    <dt>--font-size-sm</dt>
                    <dd>Labels, hulptekst, metadata</dd>
                    <dt>--font-size-xs / 2xs</dt>
                    <dd>Badges, tellers, filter hints</dd>
                    <dt>--font-size-lg+</dt>
                    <dd>Koppen, dialoogtitels</dd>
                </dl>
            </div>
        </div>
    </section>

    <!-- ═══════════════════════════════════════════════════════════════ -->
    <!-- RESPONSIVE IMAGE (PHP Helper)                                   -->
    <!-- ═══════════════════════════════════════════════════════════════ -->
    <section class="component-section" id="responsive-image">
        <div class="component-header">
            <h2>ResponsiveImage</h2>
            <span class="tag lib">PHP</span>
            <p class="component-description">Responsive &lt;img&gt; tags met WebP srcset generatie</p>
        </div>
        <div class="component-body">
            <div class="component-content">
<?php
use App\Library\ResponsiveImage;
use App\Library\Server;
use App\Library\Image;

$demoImage = '/cma/assets/images/placeholder-landscape.jpg';
$demoPath = Server::mapPath($demoImage);

// Generate variants if not yet present
if (!ResponsiveImage::hasVariants($demoPath)) {
    ResponsiveImage::generate($demoPath);
}

// Gather variant info for display
$responsiveDir = ResponsiveImage::getResponsiveDir($demoPath);
$baseName = pathinfo($demoImage, PATHINFO_FILENAME);
$variants = [];
foreach (ResponsiveImage::sizes() as $w) {
    $vPath = $responsiveDir . DIRECTORY_SEPARATOR . $baseName . '-' . $w . 'w.webp';
    if (file_exists($vPath)) {
        $variants[] = ['width' => $w, 'size' => filesize($vPath)];
    }
}
$fullWebP = $responsiveDir . DIRECTORY_SEPARATOR . $baseName . '.webp';
$origInfo = Image::getInfo($demoPath);
if (file_exists($fullWebP)) {
    $variants[] = ['width' => $origInfo ? $origInfo['width'] : 0, 'size' => filesize($fullWebP), 'full' => true];
}
$origSize = filesize($demoPath);
?>
                <h3 class="sb-m0-0-8-fsfsmd">1. Eenvoudig</h3>
                <p class="sb-fsfssm-kleurmuted-m0-0-8">Alleen pad en alt-tekst. Genereert automatisch srcset met alle beschikbare varianten.</p>
                <div class="component-example">
                    <?= ResponsiveImage::imgTag($demoImage, 'Demo afbeelding - eenvoudig', '100vw', '', ['style' => 'max-width:100%; height:auto;']) ?>
                </div>
                <div class="code-block" data-code-label="PHP">&lt;?php echo ResponsiveImage::imgTag('/images/photo.jpg', 'Beschrijving'); ?&gt;</div>
                <div class="code-block sb-prewrap-breek-mt4" data-code-label="HTML"><?= htmlspecialchars(ResponsiveImage::imgTag($demoImage, 'Demo afbeelding - eenvoudig', '100vw', '', ['style' => 'max-width:100%; height:auto;'])) ?></div>

                <h3 class="sb-m15-0-8-fsfsmd">2. Met sizes hint</h3>
                <p class="sb-fsfssm-kleurmuted-m0-0-8">Helpt de browser de juiste variant te kiezen op basis van viewport en layout.</p>
                <div class="component-example">
                    <?= ResponsiveImage::imgTag($demoImage, 'Demo afbeelding - met sizes', '(max-width: 600px) 100vw, 50vw', '', ['style' => 'max-width:50%; height:auto;']) ?>
                </div>
                <div class="code-block" data-code-label="PHP">&lt;?php echo ResponsiveImage::imgTag('/images/photo.jpg', 'Beschrijving', '(max-width: 600px) 100vw, 50vw'); ?&gt;</div>
                <div class="code-block sb-prewrap-breek-mt4" data-code-label="HTML"><?= htmlspecialchars(ResponsiveImage::imgTag($demoImage, 'Demo afbeelding - met sizes', '(max-width: 600px) 100vw, 50vw', '', ['style' => 'max-width:50%; height:auto;'])) ?></div>

                <h3 class="sb-m15-0-8-fsfsmd">3. Met CSS class en extra attributen</h3>
                <p class="sb-fsfssm-kleurmuted-m0-0-8">Voeg CSS class, width/height, fetchpriority en andere attributen toe.</p>
                <div class="component-example">
                    <?= ResponsiveImage::imgTag($demoImage, 'Demo afbeelding - hero', '100vw', 'hero-image', [
                        'width' => 400,
                        'height' => 562,
                        'fetchpriority' => 'high',
                        'loading' => 'eager',
                        'style' => 'max-width:400px; height:auto;',
                    ]) ?>
                </div>
                <div class="code-block" data-code-label="PHP">&lt;?php echo ResponsiveImage::imgTag('/images/photo.jpg', 'Beschrijving', '100vw', 'hero-image', [
    'width' =&gt; 1200,
    'height' =&gt; 800,
    'fetchpriority' =&gt; 'high',
    'loading' =&gt; 'eager',
]); ?&gt;</div>
                <div class="code-block sb-prewrap-breek-mt4" data-code-label="HTML"><?= htmlspecialchars(ResponsiveImage::imgTag($demoImage, 'Demo afbeelding - hero', '100vw', 'hero-image', ['width' => 400, 'height' => 562, 'fetchpriority' => 'high', 'loading' => 'eager', 'style' => 'max-width:400px; height:auto;'])) ?></div>

            </div>
            <div class="component-options">
                <h4>Parameters</h4>
                <dl>
                    <dt>$imageUrl</dt>
                    <dd>URL-pad naar het originele bestand, bijv. <code>/images/photo.jpg</code></dd>
                    <dt>$alt</dt>
                    <dd>Alt-tekst voor de afbeelding</dd>
                    <dt>$sizes</dt>
                    <dd>Sizes attribuut (standaard: <code>100vw</code>). Helpt de browser de juiste variant kiezen.</dd>
                    <dt>$class</dt>
                    <dd>CSS class(es) voor de <code>&lt;img&gt;</code> tag</dd>
                    <dt>$attrs</dt>
                    <dd>Array met extra HTML-attributen, bijv. <code>['width' => 1200, 'fetchpriority' => 'high']</code></dd>
                </dl>
                <h4>Constanten</h4>
                <dl>
                    <dt>SIZES</dt>
                    <dd><?= implode(', ', ResponsiveImage::sizes()) ?> px breedtes</dd>
                    <dt>IMAGE_WEBP_QUALITY</dt>
                    <dd><?= ResponsiveImage::defaultQuality() ?>%</dd>
                    <dt>RESPONSIVE_DIR</dt>
                    <dd><code><?= ResponsiveImage::RESPONSIVE_DIR ?></code></dd>
                </dl>
                <h4>Varianten demo-afbeelding</h4>
                <dl>
                    <dt>Origineel</dt>
                    <dd><?= $origInfo ? $origInfo['width'] . 'x' . $origInfo['height'] : '?' ?> &mdash; <?= round($origSize / 1024) ?> KB</dd>
<?php foreach ($variants as $v): ?>
                    <dt><?= !empty($v['full']) ? 'WebP (volledig)' : $v['width'] . 'w variant' ?></dt>
                    <dd><?= round($v['size'] / 1024) ?> KB<?= $origSize > 0 ? ' (' . round(100 - ($v['size'] / $origSize * 100)) . '% kleiner)' : '' ?></dd>
<?php endforeach; ?>
                </dl>
                <h4>Hulpmethoden</h4>
                <dl>
                    <dt>generate($path)</dt>
                    <dd>Maakt alle WebP-varianten aan</dd>
                    <dt>hasVariants($path)</dt>
                    <dd>Controleert of varianten bestaan</dd>
                    <dt>deleteVariants($path)</dt>
                    <dd>Verwijdert alle varianten</dd>
                    <dt>getWebPUrl($url)</dt>
                    <dd>Geeft URL van full-size WebP</dd>
                    <dt>getVariantUrl($url, $w)</dt>
                    <dd>Geeft URL van breedte-variant</dd>
                    <dt>batchGenerate($dir)</dt>
                    <dd>Batch-conversie van een hele map</dd>
                </dl>
                <h4>Notities</h4>
                <dl>
                    <dt>Lazy loading</dt>
                    <dd>Standaard <code>loading="lazy"</code>. Overschrijf met <code>['loading' => 'eager']</code> voor above-the-fold afbeeldingen.</dd>
                    <dt>Grootte-check</dt>
                    <dd>Varianten die groter zijn dan het origineel worden automatisch overgeslagen in de srcset.</dd>
                    <dt>Opslag</dt>
                    <dd>Varianten staan in <code>.responsive/</code> submap naast het origineel.</dd>
                </dl>
            </div>
        </div>
    </section>

    <!-- ═══════════════════════════════════════════════════════════════ -->
    <!-- FILE BROWSER (Wizard)                                          -->
    <!-- ═══════════════════════════════════════════════════════════════ -->
    <section class="component-section" id="file-browser">
        <div class="component-header">
            <h2>Bestandsbrowser</h2>
            <span class="tag cma">wizard</span>
            <p class="component-description">Bestandsbrowser met upload, mappen, preview en afbeelding bewerken</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="sb-mb12">
                    <label class="sb-fw600-fsfssm-mr10">Preset:</label>
                    <select id="fb-variation" onchange="window.fbApplyPreset(this.value)">
                        <option value="default">Standaard (alle bestanden)</option>
                        <option value="images">Alleen afbeeldingen</option>
                        <option value="images-layout">Afbeeldingen + layout opties</option>
                        <option value="images-resize-max">Afbeeldingen + max formaat (800x600)</option>
                        <option value="images-resize-fixed">Afbeeldingen + vast formaat (400x300)</option>
                        <option value="filter-pdf">Filter: alleen PDF</option>
                        <option value="no-layout">Afbeeldingen zonder layout opties</option>
                    </select>
                    <button class="btn btn-primary sb-ml10-fsfssm" onclick="window.fbOpenDialog()">
                        <span class="lnr lnr-folder"></span> Open bestandsbrowser
                    </button>
                </div>
                <div class="sb-mt8-grid-32a40">
                    <label class="sb-fw600">basepath</label>
                    <input type="text" id="fb-param-basepath" value="/uploads/storybook-demo/">

                    <label class="sb-fw600">fieldname</label>
                    <input type="text" id="fb-param-fieldname" value="demo">

                    <label class="sb-fw600">image</label>
                    <label><input type="checkbox" id="fb-param-image"> Alleen afbeeldingen</label>

                    <label class="sb-fw600">layout</label>
                    <label><input type="checkbox" id="fb-param-layout" checked> Weergave opties tonen</label>

                    <label class="sb-fw600">filespec</label>
                    <input type="text" id="fb-param-filespec" value="*.*">

                    <label class="sb-fw600">file</label>
                    <input type="text" id="fb-param-file" value="" placeholder="Voorgeselecteerd bestand">

                    <label class="sb-fw600">resizetype</label>
                    <select id="fb-param-resizetype">
                        <option value="0">0 - Geen beperking</option>
                        <option value="1">1 - Maximaal</option>
                        <option value="2">2 - Vast formaat</option>
                    </select>

                    <label class="sb-fw600">resizewidth</label>
                    <input type="number" id="fb-param-resizewidth" value="0" min="0">

                    <label class="sb-fw600">resizeheight</label>
                    <input type="number" id="fb-param-resizeheight" value="0" min="0">
                </div>
                <div id="fb-url-display"></div>

                <div id="fb-result" hidden>
                    <h4 class="sb-m0-0-8">Selectieresultaat</h4>
                    <dl id="fb-result-data"></dl>
                </div>

                <lib-dialog id="fbDialog" heading="Bestandsbrowser" size="fullscreen" modal maximizable>
                    <iframe id="fb-iframe"></iframe>
                </lib-dialog>
            </div>
            <div class="component-options">
                <h4>URL Parameters</h4>
                <dl>
                    <dt>basepath</dt>
                    <dd>Basispad voor bestanden (vereist). Wordt automatisch aangemaakt als het niet bestaat.</dd>

                    <dt>fieldname</dt>
                    <dd>Naam van het veld dat wordt bijgewerkt bij selectie.</dd>

                    <dt>image</dt>
                    <dd>Indien aanwezig: alleen afbeeldingen tonen.</dd>

                    <dt>file</dt>
                    <dd>Voorgeselecteerd bestand. Kan een pad bevatten relatief aan basepath.</dd>

                    <dt>filespec</dt>
                    <dd>Bestandsfilter patroon, bijv. <code>*.pdf</code>, <code>*.jpg</code>. Standaard: <code>*.*</code></dd>

                    <dt>layout</dt>
                    <dd>Toon uitlijning/rand/marge opties voor afbeeldingen. Standaard: <code>1</code>. Zet op <code>0</code> om te verbergen.</dd>

                    <dt>resizetype</dt>
                    <dd>Afmetingsbeperking. <code>0</code>=geen, <code>1</code>=maximaal, <code>2</code>=vast.</dd>

                    <dt>resizewidth</dt>
                    <dd>Maximale of vaste breedte in pixels.</dd>

                    <dt>resizeheight</dt>
                    <dd>Maximale of vaste hoogte in pixels.</dd>
                </dl>

                <h4>Functies</h4>
                <dl>
                    <dt>Bestandslijst</dt>
                    <dd>Navigatie door mappen, lijst- en miniatuurweergave.</dd>

                    <dt>Upload</dt>
                    <dd>Drag & drop of knop. Overschrijfbevestiging bij bestaand bestand.</dd>

                    <dt>Map aanmaken</dt>
                    <dd>Nieuwe submap aanmaken.</dd>

                    <dt>Verwijderen</dt>
                    <dd>Bestanden en lege mappen verwijderen.</dd>

                    <dt>Afbeelding bewerken</dt>
                    <dd>Bijsnijden (vrij/verhouding), draaien, helderheid, verscherpen. Alleen beschikbaar bij afbeeldingen met layout modus.</dd>

                    <dt>Afmetingsvalidatie</dt>
                    <dd>Bij <code>resizetype=1</code> of <code>2</code>: waarschuwing/fout als afbeelding niet voldoet.</dd>
                </dl>

                <h4>Weergavemodi</h4>
                <dl>
                    <dt>Lijst</dt>
                    <dd>Bestandsnaam + bestandsgrootte. Kleine icoonminiatuur voor afbeeldingen.</dd>

                    <dt>Miniaturen</dt>
                    <dd>Visuele preview met 50x50 thumbnails voor afbeeldingen onder 2 MB.</dd>
                </dl>
            </div>
        </div>
    </section>

    <section class="component-section" id="lib-arrowsteps">
        <div class="component-header">
            <h2>lib-arrowsteps</h2>
            <span class="tag lib">library</span>
            <p class="component-description">Horizontale pijl-/chevron stappenbalk voor meerstaps-flows (checkout, wizards). Stappen zijn done (klikbaar), current (gemarkeerd) of future (inactief). Self-contained via Shadow DOM.</p>
        </div>
        <div class="component-body">
            <div class="component-content">
                <div class="demo-row sb-kolom-alignistretch-gap16">
                    <div>
                        <span class="demo-label">Stap 1 actief (labels-only):</span>
                        <lib-arrowsteps current="1" labels="Winkelwagen|Verzendkosten|Afrekenen|Betaling"></lib-arrowsteps>
                    </div>
                    <div>
                        <span class="demo-label">Stap 2 actief (met links naar eerdere stappen):</span>
                        <lib-arrowsteps current="2" steps='[{"label":"Winkelwagen","url":"#"},{"label":"Verzendkosten","url":"#"},{"label":"Afrekenen","url":"#"},{"label":"Betaling","url":"#"}]'></lib-arrowsteps>
                    </div>
                    <div>
                        <span class="demo-label">Laatste stap actief:</span>
                        <lib-arrowsteps current="4" steps='[{"label":"Winkelwagen","url":"#"},{"label":"Verzendkosten","url":"#"},{"label":"Afrekenen","url":"#"},{"label":"Betaling","url":"#"}]'></lib-arrowsteps>
                    </div>
                </div>
            </div>
            <div class="component-options">
                <h4>Attributen</h4>
                <dl>
                    <dt>current</dt>
                    <dd>Actieve stap, vanaf 1 (default: <code>1</code>)</dd>
                    <dt>steps</dt>
                    <dd>JSON-array met <code>{label, url}</code>-objecten</dd>
                    <dt>labels</dt>
                    <dd>Alternatief voor <code>steps</code>: labels gescheiden door <code>|</code>, zonder links</dd>
                    <dt>linkable</dt>
                    <dd><code>future</code>: ook stappen na de huidige zijn klikbaar. Standaard linken alleen afgeronde stappen.</dd>
                </dl>
                <h4>Properties</h4>
                <dl>
                    <dt>current</dt>
                    <dd>Lezen en zetten; zetten tekent opnieuw</dd>
                    <dt>steps</dt>
                    <dd>Array met <code>{label, url}</code>; zetten tekent opnieuw</dd>
                </dl>
                <h4>Events</h4>
                <dl>
                    <dt>step-click</dt>
                    <dd>Bij het aanklikken van een stap. <code>detail: { step, label, url }</code>, step vanaf 1.</dd>
                </dl>
                <h4>CSS-variabelen</h4>
                <dl>
                    <dt>--as-done</dt>
                    <dd>Achtergrond afgeronde stap</dd>
                    <dt>--as-current</dt>
                    <dd>Achtergrond huidige stap</dd>
                    <dt>--as-future</dt>
                    <dd>Achtergrond volgende stappen</dd>
                    <dt>--as-future-text</dt>
                    <dd>Tekstkleur volgende stappen</dd>
                    <dt>--as-text</dt>
                    <dd>Tekstkleur afgeronde en huidige stap</dd>
                </dl>
            </div>
        </div>
    </section>


<?php
// Parse linearicons.css to extract all icons
$lineariconsPath = __DIR__ . '/../../library/css/linearicons.css';
$allIcons = [];
if (file_exists($lineariconsPath)) {
    $css = file_get_contents($lineariconsPath);
    // Match pattern: .lnr-iconname::before { content: "\e6XX"; }
    if (preg_match_all('/\.lnr-([a-z0-9-]+)::before\s*\{\s*content:\s*"\\\\([a-f0-9]+)"/', $css, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $match) {
            $allIcons[$match[1]] = $match[2];
        }
    }
}
?>
<script>
window.ALL_LINEARICONS = <?= json_encode($allIcons) ?>;
// Alle iconen van linearicons.css tonen (de bundel kent alleen de iconen die de CMA gebruikt): één regel per icoon,
// in een stylesheet uit JS omdat de lijst uit het lettertypebestand komt. Het volledige lettertype staat in tools.css.
(function () {
    var regels = Object.keys(window.ALL_LINEARICONS).map(function (naam) {
        return '.lnr-' + naam + '::before { content: "\\' + window.ALL_LINEARICONS[naam] + '"; }';
    }).join('\n');
    var blad = new CSSStyleSheet();
    blad.replaceSync(regels);
    document.adoptedStyleSheets = document.adoptedStyleSheets.concat([blad]);
})();
</script>


</div>
</div>


<script>
(function() {
    'use strict';

    // Render icons: first icons in use (CMA.ICON_CODES), then remaining from ALL_LINEARICONS
    function renderIcons() {
        // Wait for both CMA.ICON_CODES and ALL_LINEARICONS to be available
        if (!window.ALL_LINEARICONS) {
            setTimeout(renderIcons, 100);
            return;
        }
        if (!window.CMA || !window.CMA.ICON_CODES) {
            setTimeout(renderIcons, 100);
            return;
        }

        const gridUsed = document.getElementById('iconsGridUsed');
        const gridAll = document.getElementById('iconsGridAll');
        const usedCountDisplay = document.getElementById('usedIconCount');
        const remainingCountDisplay = document.getElementById('remainingIconCount');

        if (!gridUsed || !gridAll) return;

        // Icons in use (from CMA.ICON_CODES in style.css)
        const usedIcons = Object.entries(CMA.ICON_CODES);
        usedIcons.sort((a, b) => a[0].localeCompare(b[0]));

        // Build set of used icon names for exclusion
        const usedIconNames = new Set(usedIcons.map(([name]) => name));

        // All icons from linearicons.css, excluding ones already in use
        const allIcons = Object.entries(ALL_LINEARICONS);
        const remainingIcons = allIcons.filter(([name]) => !usedIconNames.has(name));
        remainingIcons.sort((a, b) => a[0].localeCompare(b[0]));

        // Render icons in use
        let usedHtml = '';
        for (const [name, code] of usedIcons) {
            const hexCode = code.codePointAt(0).toString(16);
            usedHtml += `
                <div class="icon-item" data-name="${name}" data-content="\\${hexCode}" title="Klik om CSS content te kopiëren">
                    <span class="lnr lnr-${name}"></span>
                    <span class="icon-name">lnr-${name}</span>
                    <span class="icon-code">\\${hexCode}</span>
                </div>
            `;
        }
        gridUsed.innerHTML = usedHtml || '<div class="sb-p20-kleurmuted">Geen iconen in gebruik</div>';
        if (usedCountDisplay) usedCountDisplay.textContent = usedIcons.length;

        // Render remaining icons (with add button)
        let remainingHtml = '';
        for (const [name, hexCode] of remainingIcons) {
            remainingHtml += `
                <div class="icon-item icon-item-unused" data-name="${name}" data-content="\\${hexCode}" title="Klik om CSS content te kopiëren (icoon moet nog aan style.css worden toegevoegd)">
                    <span class="lnr lnr-${name}"></span>
                    <span class="icon-name">lnr-${name}</span>
                    <span class="icon-code">\\${hexCode}</span>
                    <button class="btn-add-icon" data-icon-name="${name}" data-icon-code="${hexCode}" title="Toevoegen aan icoonset">+</button>
                </div>
            `;
        }
        gridAll.innerHTML = remainingHtml || '<div class="sb-p20-kleurmuted">Geen overige iconen</div>';
        if (remainingCountDisplay) remainingCountDisplay.textContent = remainingIcons.length;

        // Add click handlers for copy functionality
        function handleIconClick(e) {
            const item = e.target.closest('.icon-item');
            if (!item) return;

            // Copy the CSS content specification
            const contentCode = item.dataset.content;
            const cssSpec = `content: "${contentCode}";`;
            cmaCopyToClipboard(cssSpec).then(function() {
                item.classList.add('copied');
                const nameEl = item.querySelector('.icon-name');
                const originalText = nameEl.textContent;
                nameEl.textContent = 'Gekopieerd!';

                setTimeout(function() {
                    item.classList.remove('copied');
                    nameEl.textContent = originalText;
                }, 1500);
            });
        }

        gridUsed.addEventListener('click', handleIconClick);
        gridAll.addEventListener('click', function(e) {
            // Handle add-icon button click
            const addBtn = e.target.closest('.btn-add-icon');
            if (addBtn) {
                e.stopPropagation();
                const iconName = addBtn.dataset.iconName;
                const iconCode = addBtn.dataset.iconCode;
                addIconToSet(iconName, iconCode, addBtn);
                return;
            }
            handleIconClick(e);
        });

        // Search functionality
        const searchInput = document.getElementById('iconSearch');
        const searchResults = document.getElementById('iconSearchResults');
        const searchGrid = document.getElementById('iconsGridSearch');
        const searchCount = document.getElementById('searchResultCount');
        const defaultView = document.getElementById('iconDefaultView');

        if (searchInput && searchGrid) {
            searchGrid.addEventListener('click', function(e) {
                const addBtn = e.target.closest('.btn-add-icon');
                if (addBtn) {
                    e.stopPropagation();
                    addIconToSet(addBtn.dataset.iconName, addBtn.dataset.iconCode, addBtn);
                    return;
                }
                handleIconClick(e);
            });

            // Combine all icons for search
            const allSearchableIcons = [
                ...usedIcons.map(([name, code]) => ({
                    name,
                    code: code.codePointAt(0).toString(16),
                    inUse: true
                })),
                ...remainingIcons.map(([name, code]) => ({
                    name,
                    code: code,
                    inUse: false
                }))
            ];

            function performSearch(query) {
                query = query.toLowerCase().trim();

                if (!query) {
                    // Show default view, hide search results
                    searchResults.hidden = true;
                    defaultView.hidden = false;
                    return;
                }

                // Filter icons matching query
                const matches = allSearchableIcons.filter(icon =>
                    icon.name.toLowerCase().includes(query)
                );

                // Sort: exact start matches first, then alphabetically
                matches.sort((a, b) => {
                    const aStarts = a.name.toLowerCase().startsWith(query);
                    const bStarts = b.name.toLowerCase().startsWith(query);
                    if (aStarts && !bStarts) return -1;
                    if (!aStarts && bStarts) return 1;
                    return a.name.localeCompare(b.name);
                });

                // Render search results
                let html = '';
                for (const icon of matches) {
                    const unusedClass = icon.inUse ? '' : ' icon-item-unused';
                    const title = icon.inUse
                        ? 'Klik om CSS content te kopiëren'
                        : 'Klik om CSS content te kopiëren (icoon moet nog aan style.css worden toegevoegd)';
                    const addBtn = icon.inUse ? '' : `<button class="btn-add-icon" data-icon-name="${icon.name}" data-icon-code="${icon.code}" title="Toevoegen aan icoonset">+</button>`;
                    html += `
                        <div class="icon-item${unusedClass}" data-name="${icon.name}" data-content="\\${icon.code}" title="${title}">
                            <span class="lnr lnr-${icon.name}"></span>
                            <span class="icon-name">lnr-${icon.name}</span>
                            <span class="icon-code">\\${icon.code}</span>
                            ${icon.inUse ? '<span class="icon-badge">in gebruik</span>' : addBtn}
                        </div>
                    `;
                }

                searchGrid.innerHTML = html || '<div class="sb-p20-kleurmuted">Geen iconen gevonden</div>';
                searchCount.textContent = matches.length;

                // Show search results, hide default view
                searchResults.hidden = false;
                defaultView.hidden = true;
            }

            // Listen for input events on lib-search-input
            searchInput.addEventListener('input', function(e) {
                performSearch(e.target.value || searchInput.value || '');
            });

            // Also listen for the clear event
            searchInput.addEventListener('clear', function() {
                performSearch('');
            });
        }
    }

    function addIconToSet(name, code, btn) {
        btn.disabled = true;
        btn.textContent = '...';

        const formData = new FormData();
        formData.append('name', name);
        formData.append('code', code);

        fetch('../api/icon_add.php', {
            method: 'POST',
            body: formData
        })
        .then(function(res) { return res.json(); })
        .then(function(data) {
            if (data.success) {
                btn.textContent = '\u2713';
                btn.classList.add('btn-add-icon-done');
                const item = btn.closest('.icon-item');
                if (item) {
                    item.classList.remove('icon-item-unused');
                    item.classList.add('icon-item-toegevoegd');
                }
                if (window.libToaster) {
                    libToaster.toast('Icoon \'' + name + '\' toegevoegd. Voer python3 tools/build-icon-font.py uit om het lettertype bij te werken.', 'success');
                }
            } else {
                btn.textContent = '!';
                btn.title = data.error || 'Fout bij toevoegen';
                if (window.libToaster) {
                    libToaster.toast(data.error || 'Fout bij toevoegen', 'error');
                }
            }
        })
        .catch(function(err) {
            btn.textContent = '!';
            btn.title = err.message;
        });
    }

    renderIcons();
})();
</script>

<!-- Playground JavaScript -->
<script>
(function() {
    'use strict';

    /**
     * Playground - Live code editor with preview
     *
     * Usage:
     * <div class="playground" data-init="initFunction">
     *     <textarea>HTML code here</textarea>
     * </div>
     *
     * The data-init attribute specifies a function to call after rendering (optional)
     */

    class Playground {
        constructor(element) {
            this.element = element;
            this.initFn = element.dataset.init;
            this.originalCode = '';
            this.setup();
        }

        setup() {
            // Get the original code from textarea or pre-existing code
            const existingTextarea = this.element.querySelector('textarea');
            if (existingTextarea) {
                this.originalCode = existingTextarea.value;
            }

            // Create the playground structure
            this.element.innerHTML = `
                <div class="playground-header">
                    <span>Code</span>
                    <div class="playground-actions">
                        <button type="button" class="btn btn-secondary playground-reset" data-tooltip="Reset"><span class="lnr lnr-sync"></span></button>
                        <button type="button" class="btn btn-primary playground-run" data-tooltip="Toepassen"><span class="lnr lnr-play"></span></button>
                    </div>
                </div>
                <div class="playground-code">
                    <textarea spellcheck="false">${this.escapeHtml(this.originalCode)}</textarea>
                </div>
                <div class="playground-preview"></div>
            `;

            this.textarea = this.element.querySelector('textarea');
            this.preview = this.element.querySelector('.playground-preview');
            this.runBtn = this.element.querySelector('.playground-run');
            this.resetBtn = this.element.querySelector('.playground-reset');

            // Event listeners
            this.runBtn.addEventListener('click', () => this.run());
            this.resetBtn.addEventListener('click', () => this.reset());

            // Ctrl+Enter to run
            this.textarea.addEventListener('keydown', (e) => {
                if (e.ctrlKey && e.key === 'Enter') {
                    e.preventDefault();
                    this.run();
                }
            });

            // Initial render
            this.run();
        }

        escapeHtml(str) {
            return window.escapeHtml(str);
        }

        run() {
            const code = this.textarea.value;

            // Clear any previous errors
            const existingError = this.element.querySelector('.playground-error');
            if (existingError) existingError.remove();

            try {
                // Parse and render the HTML
                this.preview.innerHTML = code;

                // Execute any script tags in the code
                const scripts = this.preview.querySelectorAll('script');
                scripts.forEach(script => {
                    const newScript = document.createElement('script');
                    newScript.textContent = script.textContent;
                    script.parentNode.replaceChild(newScript, script);
                });

                // Call init function if specified
                if (this.initFn && typeof window[this.initFn] === 'function') {
                    window[this.initFn](this.preview);
                }

                // Re-initialize any web components that need it
                this.initializeComponents();

            } catch (error) {
                const errorDiv = document.createElement('div');
                errorDiv.className = 'playground-error';
                errorDiv.textContent = 'Fout: ' + error.message;
                this.element.appendChild(errorDiv);
            }
        }

        reset() {
            this.textarea.value = this.originalCode;
            this.run();
        }

        initializeComponents() {
            // Re-initialize lib-table filtering
            const tables = this.preview.querySelectorAll('lib-table');
            tables.forEach(table => {
                if (table._initialized) {
                    table._initialized = false;
                    table.connectedCallback && table.connectedCallback();
                }
            });

            // Re-initialize lib-combo with options (skip combos with id — those have their own init)
            const combos = this.preview.querySelectorAll('lib-combo:not([id])');
            combos.forEach(combo => {
                if (combo.dataset.initialized) return;
                combo.dataset.initialized = 'true';

                // Wait for custom element to be defined
                customElements.whenDefined('lib-combo').then(() => {
                    // Force upgrade if needed
                    customElements.upgrade(combo);

                    // Use double requestAnimationFrame to ensure element is fully rendered
                    requestAnimationFrame(() => {
                        requestAnimationFrame(() => {
                            if (!combo.hasAttribute('data-options-set') && typeof combo.setOptions === 'function') {
                                combo.setAttribute('data-options-set', 'true');
                                combo.setOptions([
                                    { value: '1', label: 'Optie 1' },
                                    { value: '2', label: 'Optie 2' },
                                    { value: '3', label: 'Optie 3' }
                                ]);
                            }
                        });
                    });
                });
            });

            // cma-sortlist reads from slotted <option> elements automatically

            // cma-tree data is set via script in the playground HTML

            // cma-tabs reads from <tab-item> children automatically
        }
    }

    // Initialize all playgrounds on page load
    document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('.playground').forEach(el => {
            new Playground(el);
        });
    });

    // Expose for manual initialization
    window.Playground = Playground;
})();

// lib-loader demo helper
function showLoader(id) {
    var loader = document.getElementById(id);
    if (loader) {
        loader.setAttribute('active', '');
        setTimeout(function() {
            loader.removeAttribute('active');
        }, 2000);
    }
}

// File browser demo
(function() {
    'use strict';

    var presets = {
        'default':              { basepath: '/uploads/storybook-demo/', fieldname: 'demo', image: false, layout: true, filespec: '*.*', file: '', resizetype: 0, resizewidth: 0, resizeheight: 0 },
        'images':               { basepath: '/uploads/storybook-demo/', fieldname: 'demo', image: true,  layout: true, filespec: '*.*', file: '', resizetype: 0, resizewidth: 0, resizeheight: 0 },
        'images-layout':        { basepath: '/uploads/storybook-demo/', fieldname: 'demo', image: true,  layout: true, filespec: '*.*', file: '', resizetype: 0, resizewidth: 0, resizeheight: 0 },
        'images-resize-max':    { basepath: '/uploads/storybook-demo/', fieldname: 'demo', image: true,  layout: true, filespec: '*.*', file: '', resizetype: 1, resizewidth: 800, resizeheight: 600 },
        'images-resize-fixed':  { basepath: '/uploads/storybook-demo/', fieldname: 'demo', image: true,  layout: true, filespec: '*.*', file: '', resizetype: 2, resizewidth: 400, resizeheight: 300 },
        'filter-pdf':           { basepath: '/uploads/storybook-demo/', fieldname: 'demo', image: false, layout: true, filespec: '*.pdf', file: '', resizetype: 0, resizewidth: 0, resizeheight: 0 },
        'no-layout':            { basepath: '/uploads/storybook-demo/', fieldname: 'demo', image: true,  layout: false, filespec: '*.*', file: '', resizetype: 0, resizewidth: 0, resizeheight: 0 }
    };

    // Apply preset values to the form fields
    window.fbApplyPreset = function(name) {
        var p = presets[name];
        if (!p) return;
        document.getElementById('fb-param-basepath').value = p.basepath;
        document.getElementById('fb-param-fieldname').value = p.fieldname;
        document.getElementById('fb-param-image').checked = p.image;
        document.getElementById('fb-param-layout').checked = p.layout;
        document.getElementById('fb-param-filespec').value = p.filespec;
        document.getElementById('fb-param-file').value = p.file;
        document.getElementById('fb-param-resizetype').value = p.resizetype;
        document.getElementById('fb-param-resizewidth').value = p.resizewidth;
        document.getElementById('fb-param-resizeheight').value = p.resizeheight;
    };

    // Build URL from form fields
    function fbBuildParams() {
        var params = 'basepath=' + encodeURIComponent(document.getElementById('fb-param-basepath').value);
        params += '&fieldname=' + encodeURIComponent(document.getElementById('fb-param-fieldname').value);
        if (document.getElementById('fb-param-image').checked) params += '&image=1';
        params += '&layout=' + (document.getElementById('fb-param-layout').checked ? '1' : '0');
        var filespec = document.getElementById('fb-param-filespec').value;
        if (filespec && filespec !== '*.*') params += '&filespec=' + encodeURIComponent(filespec);
        var file = document.getElementById('fb-param-file').value;
        if (file) params += '&file=' + encodeURIComponent(file);
        var resizetype = document.getElementById('fb-param-resizetype').value;
        if (resizetype !== '0') {
            params += '&resizetype=' + resizetype;
            params += '&resizewidth=' + document.getElementById('fb-param-resizewidth').value;
            params += '&resizeheight=' + document.getElementById('fb-param-resizeheight').value;
        }
        return params;
    }

    window.fbOpenDialog = function() {
        var iframe = document.getElementById('fb-iframe');
        var urlDisplay = document.getElementById('fb-url-display');
        var dialog = document.getElementById('fbDialog');
        if (!iframe || !dialog) return;

        var params = fbBuildParams();
        var url = '../wizards/file-browser.php?' + params;
        iframe.src = url;
        if (urlDisplay) {
            urlDisplay.textContent = 'URL: wizards/file-browser.php?' + params;
        }
        dialog.open();
    };

    // Listen for file-browser postMessage to receive selected file
    window.addEventListener('message', function(e) {
        if (e.origin !== window.location.origin) return;
        if (!e.data || e.data.type !== 'file-browser-select') return;

        var dialog = document.getElementById('fbDialog');
        var resultDiv = document.getElementById('fb-result');
        var resultData = document.getElementById('fb-result-data');
        if (!resultDiv || !resultData) return;

        var html = '<dt class="sb-fw600">Geselecteerd bestand</dt>' +
            '<dd class="sb-m0-0-4-0"><code>' + e.data.value + '</code></dd>';
        if (e.data.layout && Object.keys(e.data.layout).length > 0) {
            html += '<dt class="sb-fw600-mt8">Layout opties</dt>' +
                '<dd class="sb-m0-0-4-0"><pre class="sb-m0-fsfsxs-bgsurface-p6-rond4">' +
                JSON.stringify(e.data.layout, null, 2) + '</pre></dd>';
        }
        resultData.innerHTML = html;

        resultDiv.hidden = false;

        if (dialog && typeof dialog.close === 'function') {
            dialog.close();
        }
    });
})();

// lib-tip demo handlers
(function() {
    'use strict';

    document.addEventListener('DOMContentLoaded', function() {
        var btnShowTip = document.getElementById('btnShowTip');
        var btnShowTour = document.getElementById('btnShowTour');
        var btnCloseTip = document.getElementById('btnCloseTip');
        var btnResetTips = document.getElementById('btnResetTips');

        if (btnShowTip) {
            btnShowTip.addEventListener('click', function() {
                if (typeof LibTip === 'undefined') {
                    libToast.error('LibTip is niet geladen');
                    return;
                }
                LibTip.show({
                    id: 'storybook-demo-tip',
                    target: '.nav-sidebar',
                    title: 'Navigatie',
                    content: '<p>Dit is het navigatiemenu.</p><p>Klik op een item om naar het component te scrollen.</p>',
                    position: 'right'
                });
            });
        }

        if (btnShowTour) {
            btnShowTour.addEventListener('click', function() {
                if (typeof LibTip === 'undefined') {
                    libToast.error('LibTip is niet geladen');
                    return;
                }
                LibTip.tour('storybook-demo-tour', [
                    {
                        target: '.nav-sidebar',
                        title: 'Stap 1: Navigatie',
                        content: 'Het navigatiemenu links toont alle beschikbare componenten.',
                        position: 'right'
                    },
                    {
                        target: '#lib-tip .component-header',
                        title: 'Stap 2: Component header',
                        content: 'Elk component heeft een header met naam, tag en beschrijving.',
                        position: 'bottom'
                    },
                    {
                        target: '#lib-tip .component-demo',
                        title: 'Stap 3: Demo knoppen',
                        content: 'Gebruik deze knoppen om tips en tours te testen.',
                        position: 'top'
                    }
                ]);
            });
        }

        if (btnCloseTip) {
            btnCloseTip.addEventListener('click', function() {
                if (typeof LibTip !== 'undefined') {
                    LibTip.close();
                }
            });
        }

        if (btnResetTips) {
            btnResetTips.addEventListener('click', function() {
                if (typeof LibTip !== 'undefined') {
                    LibTip.reset().then(function() {
                        libToast.success('Skip list gereset');
                    });
                }
            });
        }
    });
})();
</script>

<script>
/* Wrap elke .code-block in een <details>-paneel zodat het resultaat
   het oog vangt en de code een opt-in is. Loopt op DOMContentLoaded
   één keer; latere mutaties (dialogs, async injects) raken hooguit
   geen toggle — niet kritiek. */
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.code-block').forEach(function (block) {
        if (block.closest('.code-toggle')) return; // al gewrapped
        var details = document.createElement('details');
        details.className = 'code-toggle';
        var summary = document.createElement('summary');
        // A block can declare its own label (e.g. data-code-label="PHP" / "HTML")
        // so paired PHP-usage + rendered-HTML examples don't both read "Toon code".
        summary.textContent = 'Toon ' + (block.dataset.codeLabel || 'code');
        details.appendChild(summary);
        block.parentNode.insertBefore(details, block);
        details.appendChild(block);
    });
});
</script>

</BODY>
</HTML>
