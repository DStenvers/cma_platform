<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.inc';

use App\Library\Request;

// Tabel invoegen (mode=insert) and Tabeleigenschappen (mode=edit) of the text editor. CMA.editor sets window.top.activeEditor
// and, for edit, window.top.selectedTable/selectedRow/selectedCell before this dialog opens; the result goes back through
// CMA.editor.applyTable, which makes every change to the editor's content.
$mode = (Request::query('mode', 'insert') === 'edit') ? 'edit' : 'insert';
$tab = min(2, max(0, (int) Request::query('tab', '0')));   // edit: the tab to open on (0 Tabel, 1 Rij, 2 Cel)
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $mode === 'edit' ? 'Tabeleigenschappen' : 'Tabel invoegen'; ?></title>
    <?php cma_error_handler(); ?>
    <?php cma_css('assets/css/editor-dialog.css'); ?>
    <?php cma_script('assets/js/editor-dialog.js'); ?>
    <?php cma_script('webcomponents/cma-tabs.js'); ?>
    <style>
        .ed-form { --ed-label: 150px; }
        .ed-form cma-tabs { display: block; margin-bottom: 4px; }
        .ed-form .ed-paneel { padding-top: 16px; }
    </style>
    <script>
    var MODE = <?php echo json_encode($mode); ?>;
    var EDITWIN = window.top;
    var MAAT_RE = /^\d+(\.\d+)?(px|%)?$/i;

    function node(x) { return x ? (x.$ || x) : null; }
    function waarde(id) { return document.getElementById(id).value.trim(); }

    function init() {
        var editor = EDITWIN.activeEditor;
        var table = node(EDITWIN.selectedTable);
        if (!editor || (MODE === 'edit' && !table)) {
            document.getElementById('tableForm').hidden = true;
            EdDialog.fout(MODE === 'edit'
                ? 'Er is geen tabel geselecteerd. Klik in de tekst eerst in een cel van de tabel.'
                : 'Het tekstvak is niet meer beschikbaar. Sluit dit venster en klik opnieuw in de tekst.');
            return;
        }
        if (MODE === 'insert') {
            // The same defaults as the quick table under the table button (editor config qt*)
            var c = editor.config;
            document.getElementById('table_rows').value = 3;
            document.getElementById('table_cols').value = 3;
            document.getElementById('table_border').value = c.qtBorder || '1';
            document.getElementById('table_padding').value = c.qtCellPadding || '1';
            document.getElementById('table_width').value = c.qtWidth || '500px';
            EdDialog.zetKleur('table_bgColor', '');
            EdDialog.zetKleur('table_borderColor', '');
            document.getElementById('table_rows').focus();
            return;
        }
        var row = node(EDITWIN.selectedRow), cell = node(EDITWIN.selectedCell);
        EdDialog.zetKleur('table_bgColor', table.style.backgroundColor);
        document.getElementById('table_padding').value = table.getAttribute('cellpadding') || '';
        document.getElementById('table_border').value = EdDialog.px(table.style.borderWidth) || table.getAttribute('border') || '0';
        EdDialog.zetKleur('table_borderColor', table.style.borderColor);
        document.getElementById('table_align').value = (table.getAttribute('align') || '').toLowerCase();
        EdDialog.zetMarges('table_margin', table.style, 'margin');
        document.getElementById('table_width').value = table.style.width || table.getAttribute('width') || '';
        document.getElementById('table_height').value = table.style.height || '';
        if (row) {
            EdDialog.zetKleur('row_bgColor', row.style.backgroundColor);
            document.getElementById('row_height').value = row.style.height || '';
            document.getElementById('row_valign').value = (row.getAttribute('valign') || '').toLowerCase();
        }
        if (cell) {
            EdDialog.zetKleur('cell_bgColor', cell.style.backgroundColor);
            document.getElementById('cell_width').value = cell.style.width || '';
            document.getElementById('cell_align').value = (cell.getAttribute('align') || '').toLowerCase();
            document.getElementById('cell_valign').value = (cell.getAttribute('valign') || '').toLowerCase();
            EdDialog.zetMarges('cell_padding', cell.style, 'padding');
            document.getElementById('cell_nowrap').checked = cell.hasAttribute('nowrap') || cell.style.whiteSpace === 'nowrap';
        }
        document.getElementById('table_border').focus();
    }

    // A width or height: a number (px) or a percentage; empty is allowed, 0 is not
    function maat(id, naam, tab) {
        var v = waarde(id);
        if (v === '') return '';
        if (!MAAT_RE.test(v) || parseFloat(v) === 0) {
            if (tab != null) document.querySelector('cma-tabs').selectTab(tab);
            throw { veld: document.getElementById(id), tekst: naam + ': vul een getal in, in px of %, bijvoorbeeld 100% of 500px. Leeg is ook goed.' };
        }
        return /^\d+(\.\d+)?$/.test(v) ? v + 'px' : v.toLowerCase();
    }

    function save() {
        var data;
        try {
            data = {
                mode: MODE,
                table: {
                    backgroundColor: EdDialog.kleur('table_bgColor'),
                    cellPadding: waarde('table_padding'),
                    border: waarde('table_border'),
                    borderColor: EdDialog.kleur('table_borderColor'),
                    align: document.getElementById('table_align').value,
                    margin: EdDialog.marges('table_margin'),
                    width: maat('table_width', 'Breedte', MODE === 'edit' ? 0 : null),
                    height: maat('table_height', 'Hoogte', MODE === 'edit' ? 0 : null)
                }
            };
            if (MODE === 'insert') {
                var rijen = parseInt(waarde('table_rows'), 10), kolommen = parseInt(waarde('table_cols'), 10);
                if (!(rijen >= 1 && rijen <= 100)) throw { veld: document.getElementById('table_rows'), tekst: 'Rijen: vul een aantal in van 1 tot en met 100.' };
                if (!(kolommen >= 1 && kolommen <= 30)) throw { veld: document.getElementById('table_cols'), tekst: 'Kolommen: vul een aantal in van 1 tot en met 30.' };
                data.rows = rijen;
                data.cols = kolommen;
            } else {
                data.row = {
                    backgroundColor: EdDialog.kleur('row_bgColor'),
                    height: maat('row_height', 'Minimale hoogte', 1),
                    valign: document.getElementById('row_valign').value
                };
                data.cell = {
                    backgroundColor: EdDialog.kleur('cell_bgColor'),
                    width: maat('cell_width', 'Minimale breedte', 2),
                    align: document.getElementById('cell_align').value,
                    valign: document.getElementById('cell_valign').value,
                    padding: EdDialog.marges('cell_padding'),
                    nowrap: document.getElementById('cell_nowrap').checked
                };
            }
        } catch (e) {
            if (!e || !e.tekst) throw e;
            EdDialog.fout(e.tekst, e.veld);
            return;
        }
        EDITWIN.CMA.editor.applyTable(data);
        EdDialog.sluit();
    }
    </script>
</head>
<body class="ed-venster" data-venster="passend" onload="init()">
    <form id="tableForm" class="ed-form" novalidate onsubmit="save(); return false;">
<?php
// The fields of the table itself: in insert mode the whole form, in edit mode the first tab
$tabelVelden = <<<'HTML'
        <div class="form-row">
            <label for="table_width">Breedte:</label>
            <div class="input-group"><input type="text" class="ed-maat" id="table_width" maxlength="8"><div class="help-text">In px of %, bijvoorbeeld 100% of 500px. Leeg: zo breed als de inhoud.</div></div>
        </div>
        <div class="form-row">
            <label for="table_height">Hoogte:</label>
            <div class="input-group"><input type="text" class="ed-maat" id="table_height" maxlength="8"><div class="help-text">Leeg: zo hoog als de inhoud.</div></div>
        </div>
        <div class="form-row">
            <label for="table_border">Rand:</label>
            <div class="input-group"><input type="number" id="table_border" min="0" max="99"><span class="ed-eenheid">px dik</span></div>
        </div>
        <div class="form-row">
            <span class="ed-label">Randkleur:</span>
            <div class="input-group"><span data-ed-kleur="table_borderColor"></span></div>
        </div>
        <div class="form-row">
            <label for="table_padding">Ruimte in de cellen:</label>
            <div class="input-group"><input type="number" id="table_padding" min="0" max="99"><span class="ed-eenheid">px</span></div>
        </div>
        <div class="form-row">
            <span class="ed-label">Achtergrondkleur:</span>
            <div class="input-group"><span data-ed-kleur="table_bgColor"></span></div>
        </div>
        <div class="form-row">
            <label for="table_align">Plaats:</label>
            <div class="input-group">
                <select id="table_align">
                    <option value="">Standaard</option>
                    <option value="left">Links, tekst eromheen</option>
                    <option value="center">Midden</option>
                    <option value="right">Rechts, tekst eromheen</option>
                </select>
            </div>
        </div>
        <div class="form-row">
            <span class="ed-label">Marges (px):</span>
            <div class="input-group"><span data-ed-marges="table_margin"></span></div>
        </div>
HTML;
$verticaal = '<option value="">Standaard</option><option value="top">Boven</option><option value="middle">Midden</option><option value="bottom">Onder</option>';
if ($mode === 'insert') {
    ?>
        <div class="form-row">
            <label for="table_rows">Rijen:</label>
            <div class="input-group"><input type="number" id="table_rows" min="1" max="100"></div>
        </div>
        <div class="form-row">
            <label for="table_cols">Kolommen:</label>
            <div class="input-group"><input type="number" id="table_cols" min="1" max="30"></div>
        </div>
<?php
    echo $tabelVelden;
} else {
    ?>
        <cma-tabs tabs='["Tabel", "Rij", "Cel"]' selected="<?php echo $tab; ?>">
            <div slot="tab-0" class="ed-paneel">
<?php echo $tabelVelden; ?>
            </div>
            <div slot="tab-1" class="ed-paneel">
                <div class="form-row">
                    <span class="ed-label">Achtergrondkleur:</span>
                    <div class="input-group"><span data-ed-kleur="row_bgColor"></span></div>
                </div>
                <div class="form-row">
                    <label for="row_height">Minimale hoogte:</label>
                    <div class="input-group"><input type="text" class="ed-maat" id="row_height" maxlength="8"><div class="help-text">In px of %.</div></div>
                </div>
                <div class="form-row">
                    <label for="row_valign">Inhoud verticaal:</label>
                    <div class="input-group"><select id="row_valign"><?php echo $verticaal; ?></select></div>
                </div>
            </div>
            <div slot="tab-2" class="ed-paneel">
                <div class="form-row">
                    <span class="ed-label">Achtergrondkleur:</span>
                    <div class="input-group"><span data-ed-kleur="cell_bgColor"></span></div>
                </div>
                <div class="form-row">
                    <label for="cell_width">Minimale breedte:</label>
                    <div class="input-group"><input type="text" class="ed-maat" id="cell_width" maxlength="8"><div class="help-text">In px of %.</div></div>
                </div>
                <div class="form-row">
                    <label for="cell_align">Inhoud horizontaal:</label>
                    <div class="input-group">
                        <select id="cell_align"><option value="">Standaard</option><option value="left">Links</option><option value="center">Midden</option><option value="right">Rechts</option></select>
                    </div>
                </div>
                <div class="form-row">
                    <label for="cell_valign">Inhoud verticaal:</label>
                    <div class="input-group"><select id="cell_valign"><?php echo $verticaal; ?></select></div>
                </div>
                <div class="form-row">
                    <span class="ed-label">Ruimte in de cel (px):</span>
                    <div class="input-group"><span data-ed-marges="cell_padding"></span></div>
                </div>
                <div class="form-row">
                    <span class="ed-label"></span>
                    <div class="input-group"><label class="ed-vink"><input type="checkbox" id="cell_nowrap"> Tekst altijd op één regel</label></div>
                </div>
            </div>
        </cma-tabs>
<?php
}
?>
        <div class="form-actions">
            <button type="button" class="btn-cancel" onclick="EdDialog.sluit()">Annuleren</button>
            <button type="submit" class="btn-primary"><?php echo $mode === 'edit' ? 'Opslaan' : 'Invoegen'; ?></button>
        </div>
    </form>
    <div class="ed-fout" id="edFout" role="alert" hidden></div>
</body>
</html>
