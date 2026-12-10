<?php
/**
 * dbsummary_helpers.php — de recordweergave van de database-structuurtool.
 *
 * Apart bestand zodat het zonder de tool (en dus zonder bootstrap, sessie of database)
 * te laden en te testen is: cma/tests/DbSummarySampleTest.php doet dat.
 */

// Hoeveel records de uitklapper toont. Tien is genoeg om te zien hoe de gegevens eruitzien
// en klein genoeg om een tabel met veel kolommen leesbaar te houden.
const DBSUMMARY_SAMPLE_ROWS = 10;

/**
 * Eén cel van de recordweergave.
 *
 * NULL en een lege tekst zien er in HTML allebei uit als niets, terwijl juist dat verschil
 * is waar je naar kijkt - vandaar dat NULL als zodanig wordt benoemd. Lange waarden worden
 * afgekapt: een memo- of blobkolom maakt de tabel anders onleesbaar. De volledige waarde
 * staat in de tooltip, ook afgekapt, want een blob van megabytes hoort niet in de HTML.
 */
function dbsummary_sample_cell($waarde): string
{
    if ($waarde === null) {
        return '<span class="db-sample-null">NULL</span>';
    }
    $tekst = (string)$waarde;
    if ($tekst === '') {
        return '';
    }
    if (!mb_check_encoding($tekst, 'UTF-8')) {
        $tekst = mb_convert_encoding($tekst, 'UTF-8', 'Windows-1252');
    }
    $tekst = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $tekst) ?? $tekst;

    $kort = mb_substr($tekst, 0, 80);
    if (mb_strlen($tekst) > 80) {
        return '<span title="' . htmlspecialchars(mb_substr($tekst, 0, 500)) . '">'
            . htmlspecialchars($kort) . '&hellip;</span>';
    }
    return htmlspecialchars($kort);
}

/**
 * De kolommen die vooraan in minstens één index staan (kleine letters). Alleen het eerste veld van een index bepaalt of de index
 * bruikbaar is voor een zoekopdracht op dat veld; die velden worden in de kolomlijst vet getoond.
 *
 * @param list<array{name:string, columns:list<string>, primary:bool}> $indexen
 * @return array<string, true>
 */
function dbsummary_index_kopkolommen(array $indexen): array
{
    $uit = [];
    foreach ($indexen as $index) {
        $eerste = $index['columns'][0] ?? '';
        if ($eerste !== '') {
            $uit[strtolower($eerste)] = true;
        }
    }
    return $uit;
}

/** De naam van een kolom in de kolomlijst: met een * ervoor als hij vooraan in een index staat (vet viel te weinig op). */
function dbsummary_kolomnaam(string $naam, array $kopkolommen): string
{
    $veilig = htmlspecialchars($naam);
    return isset($kopkolommen[strtolower($naam)]) ? '<span class="db-kop-ster" title="Staat vooraan in een index">*</span> ' . $veilig : $veilig;
}

/**
 * De indexen onder de kolomlijst van een tabel, als ingesprongen tabel: naam, kolommen in indexvolgorde (het eerste veld met een *) en
 * of het de primaire sleutel is. Null (indexen niet te lezen) geeft een korte uitleg, een tabel zonder indexen "Geen indexen".
 *
 * @param list<array{name:string, columns:list<string>, primary:bool}>|null $indexen
 */
function dbsummary_indexlijst(?array $indexen): string
{
    if ($indexen === null) {
        return '<div class="db-indexen db-indexen-leeg">Indexen zijn niet te lezen op deze server (ADOX via PowerShell ontbreekt).</div>';
    }
    if ($indexen === []) {
        return '<div class="db-indexen db-indexen-leeg">Geen indexen</div>';
    }
    $uit = '<table class="db-indexen"><thead><tr><th>Index</th><th>Velden</th><th>Soort</th></tr></thead><tbody>';
    foreach ($indexen as $index) {
        $kolommen = [];
        foreach ($index['columns'] as $i => $kolom) {
            $kolommen[] = ($i === 0 ? '<span class="db-kop-ster">*</span> ' : '') . htmlspecialchars($kolom);
        }
        $uit .= '<tr><td>' . htmlspecialchars($index['name']) . '</td><td>' . implode(', ', $kolommen) . '</td><td>'
            . (!empty($index['primary']) ? 'primaire sleutel' : '') . '</td></tr>';
    }
    return $uit . '</tbody></table>';
}

/**
 * De beschrijving van een kolom uit odbc_columns (REMARKS) leesbaar maken. Access geeft er een vaste buffer terug: na de tekst staat een
 * NUL-teken en daarachter rommel (gezien als "????¬?" achter de beschrijving). Alles vanaf het eerste NUL-teken gaat weg.
 */
function dbsummary_remarks(string $remarks): string
{
    $nul = strpos($remarks, "\0");
    if ($nul !== false) {
        $remarks = substr($remarks, 0, $nul);
    }
    if ($remarks === '') {
        return '';
    }
    if (!mb_check_encoding($remarks, 'UTF-8')) {
        $remarks = mb_convert_encoding($remarks, 'UTF-8', 'Windows-1252');
    }
    $remarks = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $remarks);
    // Zonder NUL-teken: een reeks van drie of meer vraagtekens/rommeltekens achteraan is de rest van de buffer
    $remarks = (string) preg_replace('/[?¬\x{FFFD}]{3,}.*$/us', '', $remarks);
    return trim($remarks);
}
