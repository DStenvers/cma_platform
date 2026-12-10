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
 * De indexen onder de kolomlijst van een tabel, als ingesprongen tabel: naam, kolommen in indexvolgorde (eerste veld = het veld met een * in de kolomlijst) en
 * de soort. Gesorteerd op veldnaam, zodat indexen op dezelfde velden onder elkaar staan. Een dubbele index (zelfde velden, zie
 * IndexAdvisor::dubbeleIndexen(); $dubbel = [naam => naam van de index die blijft]) staat in rood, met welke index hem al dekt.
 * Null (indexen niet te lezen) geeft een korte uitleg, een tabel zonder indexen "Geen indexen".
 *
 * @param list<array{name:string, columns:list<string>, primary:bool, unique?:bool}>|null $indexen
 * @param array<string, string> $dubbel
 */
function dbsummary_indexlijst(?array $indexen, array $dubbel = []): string
{
    if ($indexen === null) {
        return '<div class="db-indexen db-indexen-leeg">Indexen zijn niet te lezen op deze server (ADOX via PowerShell ontbreekt).</div>';
    }
    if ($indexen === []) {
        return '<div class="db-indexen db-indexen-leeg">Geen indexen</div>';
    }
    usort($indexen, static fn(array $a, array $b): int => [strtolower(implode(',', $a['columns'])), strtolower($a['name'])]
        <=> [strtolower(implode(',', $b['columns'])), strtolower($b['name'])]);
    $uit = '<table class="db-indexen"><thead><tr><th>Index</th><th>Velden</th><th>Soort</th></tr></thead><tbody>';
    foreach ($indexen as $index) {
        $kolommen = [];
        foreach ($index['columns'] as $kolom) {
            $kolommen[] = htmlspecialchars($kolom);
        }
        $soort = !empty($index['primary']) ? 'primaire sleutel' : (!empty($index['unique']) ? 'uniek' : '');
        $isDubbel = isset($dubbel[$index['name']]);
        if ($isDubbel) {
            $soort = trim($soort . ' dubbel: zelfde velden als ' . htmlspecialchars($dubbel[$index['name']]));
        }
        $uit .= '<tr' . ($isDubbel ? ' class="db-index-dubbel"' : '') . '><td>' . htmlspecialchars($index['name']) . '</td><td>' . implode(', ', $kolommen)
            . '</td><td>' . $soort . '</td></tr>';
    }
    return $uit . '</tbody></table>';
}

/** Het id van het blok van een tabel, voor de links bij de relaties. */
function dbsummary_tabel_anker(string $tabel): string
{
    return 'db-tabel-' . strtolower((string) preg_replace('/[^A-Za-z0-9_-]/', '_', $tabel));
}

/**
 * De relaties van een tabel, onder de indexen: naar welke tabel een veld verwijst en welke tabellen naar deze tabel verwijzen, gesorteerd
 * op veldnaam. De andere tabel is een link naar zijn eigen blok. $relaties komt uit Cma\Services\RelatieLezer::relaties(); null =
 * dit databasetype kent geen uitleesbare relaties: dan niets (de tool meldt dat één keer bovenaan).
 *
 * @param list<array<string, mixed>>|null $relaties
 */
function dbsummary_relatielijst(?array $relaties, string $tabel): string
{
    if ($relaties === null) {
        return '';
    }
    $rijen = [];
    foreach ($relaties as $r) {
        $regels = !$r['afgedwongen'] ? 'niet afgedwongen' : implode(', ', array_filter(['referentiële integriteit',
            $r['cascadeBijwerken'] ? 'trapsgewijs bijwerken' : '', $r['cascadeVerwijderen'] ? 'trapsgewijs verwijderen' : '']));
        if (strcasecmp((string) $r['vreemdeTabel'], $tabel) === 0) {
            $rijen[] = [implode(', ', array_column($r['velden'], 1)), 'verwijst naar', (string) $r['tabel'], implode(', ', array_column($r['velden'], 0)), $regels];
        }
        if (strcasecmp((string) $r['tabel'], $tabel) === 0) {
            $rijen[] = [implode(', ', array_column($r['velden'], 0)), 'gebruikt door', (string) $r['vreemdeTabel'], implode(', ', array_column($r['velden'], 1)), $regels];
        }
    }
    if ($rijen === []) {
        return '<div class="db-indexen db-indexen-leeg">Geen relaties</div>';
    }
    usort($rijen, static fn(array $a, array $b): int => [strtolower($a[0]), $a[1], strtolower($a[2])] <=> [strtolower($b[0]), $b[1], strtolower($b[2])]);
    $uit = '<table class="db-indexen db-relaties"><thead><tr><th>Veld</th><th>Relatie</th><th>Tabel</th><th>Regels</th></tr></thead><tbody>';
    foreach ($rijen as [$veld, $soort, $andere, $andereVelden, $regels]) {
        $uit .= '<tr><td>' . htmlspecialchars($veld) . '</td><td>' . $soort . '</td><td><a href="#' . dbsummary_tabel_anker($andere) . '">'
            . htmlspecialchars($andere) . '</a>.' . htmlspecialchars($andereVelden) . '</td><td>' . htmlspecialchars($regels) . '</td></tr>';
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
