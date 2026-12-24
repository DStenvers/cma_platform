/**
 * De instellingen van elke editor (CKEditor): de opmaak van de tekst (CMA.editorOpmaak) en de werkbalk (CMA.editorWerkbalk). Eén bestand
 * voor de editor van het formulier (cma.js), CMA.initCKEditor (cma-utils.js) en cma-htmledit; het staat in de bundel van de CMA. Een
 * pagina buiten de CMA die cma-htmledit gebruikt, laadt het zelf, net als ckeditor.js, vóór cma-htmledit.js.
 */
window.CMA = window.CMA || {};

/**
 * De opmaak van de tekst in elke editor (CKEditor), één plek voor cma.js, cma-htmledit en CMA.initCKEditor: eerst de stylesheet(s) van
 * de site uit de instelling Stylesheet in de editor (editor_css, meer gescheiden door een komma), dan /assets/css/cma.css; en de klasse
 * die de tekst op de site heeft (editor_body_class) op de body van de editor. Zo ziet de tekst er in de CMA uit als op de site.
 */
window.CMA.editorOpmaak = function(config) {
    'use strict';
    var s = (window.CMA && window.CMA.settings) || {};
    var site = String(s.editorCss || '').split(',').map(function(x) { return x.trim(); }).filter(Boolean);
    config.contentsCss = site.concat('/assets/css/cma.css');
    if (s.editorBodyClass) config.bodyClass = String(s.editorBodyClass);
    return config;
};

/**
 * De werkbalk van elke editor (CKEditor), één plek voor cma.js (CMA.editor.create) en CMA.initCKEditor. soort: 'leeg' (geen knoppen),
 * 'eenvoudig' (de beperkte werkbalk van een veld met limitedHtml) of 'volledig'. extraPlugins: plugins die de site erbij zet (met een
 * komma vooraan). De volledige werkbalk heeft altijd Tabel (quicktable, met Meer… voor het venster) en Tabel bewerken (tabelbeheer:
 * rijen, kolommen en cellen); de eenvoudige alleen als de instelling Tabellen in de eenvoudige werkbalk (editor_tables) aan staat.
 */
window.CMA.editorWerkbalk = function(config, soort, extraPlugins) {
    'use strict';
    var s = (window.CMA && window.CMA.settings) || {};
    var extra = extraPlugins || '';
    var tabellen = soort === 'volledig' || (soort === 'eenvoudig' && s.editorTables === true);
    if (soort === 'leeg') {
        config.toolbar_Full = [{ name: 'basic', items: [] }];
    } else if (soort === 'eenvoudig') {
        config.toolbar_Full = [
            { name: 'basic', items: ['Cut', 'Copy', 'Paste', 'PasteText', '-', 'Find', 'Replace', '-', 'Undo', 'Redo', '-', 'Bold', 'Italic', '-', 'Styles', '-', 'BulletedList', 'NumberedList', '-', 'myRemoveFormat', '-', 'Image']
                .concat(tabellen ? ['Table', 'TabelBeheer'] : [])
                .concat(['-', 'Link', 'Unlink', 'Source', 'myMaximize']) }
        ];
        config.extraPlugins = 'myMaximize,myRemoveFormat,stylescombo' + (tabellen ? ',quicktable,tabelbeheer' : '') + extra;
    } else {
        config.extraAllowedContent = 'script; area(*){*}[*]; table(*){*}[*]; h1; h2; h3; i; td(*){*}[*]; form(*){*}[*]; iframe(*){*}[*]; input(*){*}[*]; map(*){*}[*]; button(*){*}[*]; textarea(*){*}[*]; hr(*){*}[*]; tr(*){*}[*]; div(*){*}[*]; span(*){*}[*]; a(*){*}[*]; style(*){*}[*]; img(*){*}[*]; select(*){*}[*]; option(*){*}[*]; object(*){*}[*]; embed(*){*}[*]';
        config.extraPlugins = 'myMaximize,stylescombo,quicktable,tabelbeheer,imgtitle,videodetector,myRemoveFormat' + extra;
        config.startupOutlineShy = true;
        config.startupShowBorders = true;
        config.toolbarCanCollapse = false;
        config.toolbar_Full = [
            { name: 'basic', items: ['Cut', 'Copy', 'Paste', 'PasteText', '-', 'Find', 'Replace', '-', 'Undo', 'Redo', '-', 'Scayt', '-', 'Bold', 'Italic', 'Underline', '-', 'Styles'] },
            { name: 'paragraph', items: ['BulletedList', 'NumberedList', '-', 'myRemoveFormat', '-', 'Outdent', 'Indent', '-', 'JustifyLeft', 'JustifyCenter', 'JustifyRight', 'JustifyBlock', '-'] },
            { name: 'links', items: ['Link', 'Unlink'] },
            { name: 'insert', items: ['-', 'VideoDetector', 'Image', 'imgtitle', 'Table', 'TabelBeheer', 'SpecialChar', 'HorizontalRule'] },
            { name: 'tools', items: ['Source', 'myMaximize'] }
        ];
        config.toolbar_Basic = [
            { name: 'basic', items: ['Cut', 'Copy', 'PasteText', '-', 'Bold', 'Italic', 'Underline', '-', 'Styles', '-'] },
            { name: 'paragraph', items: ['-', 'NumberedList', 'BulletedList', '-', 'myRemoveFormat', '-', 'JustifyLeft', 'JustifyCenter', 'JustifyRight', 'JustifyBlock', '-'] },
            { name: 'links', items: ['Link', 'Unlink'] },
            { name: 'insert', items: ['-', 'Image', 'Table', 'TabelBeheer', 'SpecialChar'] },
            { name: 'tools', items: ['-', 'SwitchBar', 'myMaximize'] }
        ];
        config.switchBarSimple = 'Basic';
        config.switchBarReach = 'Full';
        config.switchBarDefault = 'Full';
    }
    if (tabellen) {
        // A new table (quick table and the dialog, html_edit_table.php): its look
        config.qtBorder = '1';
        config.qtCellPadding = '4';
        config.qtCellSpacing = '0';
        config.qtStyle = { 'border-collapse': 'collapse', 'border': '1px solid #cccccc' };
        config.qtClass = 'cke_show_border';
        config.qtWidth = '100%';
    }
    return config;
};
