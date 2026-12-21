<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.inc';

// Afbeeldingseigenschappen: the image selected in the text editor (window.top.selectedImage, set by CMA.editor before this
// dialog opened). The result goes back through CMA.editor.applyImageProps.
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Afbeeldingseigenschappen</title>
    <?php cma_error_handler(); ?>
    <?php cma_css('assets/css/editor-dialog.css'); ?>
    <?php cma_script('assets/js/editor-dialog.js'); ?>
    <style>
        .ed-form { --ed-label: 130px; }
    </style>
    <script>
    var EDITWIN = window.top;

    function init() {
        var img = EDITWIN.selectedImage ? (EDITWIN.selectedImage.$ || EDITWIN.selectedImage) : null;
        if (!img) {
            // Nothing to change: say so instead of an empty form
            document.getElementById('imageForm').hidden = true;
            EdDialog.fout('Er is geen afbeelding geselecteerd. Klik in de tekst eerst op de afbeelding.');
            return;
        }
        document.getElementById('title_id').value = img.getAttribute('title') || '';
        document.getElementById('border_id').value = EdDialog.px(img.style.borderWidth) || '0';
        EdDialog.zetKleur('borderColor', img.style.borderColor);
        document.getElementById('image_align').value = (img.getAttribute('align') || '').toLowerCase();
        EdDialog.zetMarges('image_margin', img.style, 'margin');
        document.getElementById('title_id').focus();
    }

    function save() {
        var m = EdDialog.marges('image_margin');
        EDITWIN.CMA.editor.applyImageProps({
            title:        document.getElementById('title_id').value.trim(),
            border:       document.getElementById('border_id').value,
            borderColor:  EdDialog.kleur('borderColor'),
            align:        document.getElementById('image_align').value,
            marginTop:    m.top,
            marginRight:  m.right,
            marginBottom: m.bottom,
            marginLeft:   m.left
        });
        EdDialog.sluit();
    }
    </script>
</head>
<body class="ed-venster" data-venster="passend" onload="init()">
    <form id="imageForm" class="ed-form" novalidate onsubmit="save(); return false;">
        <div class="form-row">
            <label for="title_id">Omschrijving:</label>
            <div class="input-group">
                <input type="text" id="title_id" maxlength="128">
                <div class="help-text">Verschijnt als je met de muis over de afbeelding gaat.</div>
            </div>
        </div>
        <div class="form-row">
            <label for="border_id">Rand:</label>
            <div class="input-group">
                <input type="number" id="border_id" min="0" max="99"><span class="ed-eenheid">px dik</span>
            </div>
        </div>
        <div class="form-row">
            <span class="ed-label">Randkleur:</span>
            <div class="input-group"><span data-ed-kleur="borderColor"></span></div>
        </div>
        <div class="form-row">
            <label for="image_align">Plaats:</label>
            <div class="input-group">
                <select id="image_align">
                    <option value="">In de tekst</option>
                    <option value="left">Links, tekst eromheen</option>
                    <option value="center">Midden</option>
                    <option value="right">Rechts, tekst eromheen</option>
                </select>
            </div>
        </div>
        <div class="form-row">
            <span class="ed-label">Marges (px):</span>
            <div class="input-group"><span data-ed-marges="image_margin"></span></div>
        </div>
        <div class="form-actions">
            <button type="button" class="btn-cancel" onclick="EdDialog.sluit()">Annuleren</button>
            <button type="submit" class="btn-primary">Opslaan</button>
        </div>
    </form>
    <div class="ed-fout" id="edFout" role="alert" hidden></div>
</body>
</html>
