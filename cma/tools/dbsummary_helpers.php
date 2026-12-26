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

/**
 * Het aantal records van een tabel of opgeslagen query, of de reden dat het niet te tellen is. Een opgeslagen query in Access kan
 * kapot zijn (een tabel of veld dat er niet meer is); dat is een eigenschap van de database die dit overzicht laat zien, geen fout
 * van de pagina.
 *
 * @return array{aantal:?int,reden:string}
 */
function dbsummary_aantal($conn, string $tabel): array
{
    try {
        return ['aantal' => (int) (\App\Library\Database::getFieldValue($conn, 'SELECT COUNT(*) AS cnt FROM [' . $tabel . ']', 'cnt') ?? 0), 'reden' => ''];
    } catch (\App\Library\DatabaseException $e) {
        return ['aantal' => null, 'reden' => $e->getMessage()];
    }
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
 * Relatiediagram van een tabel als inline SVG: de tabel in het midden, links de tabellen waarnaar hij verwijst (kant "een", met 1),
 * rechts de tabellen die hem gebruiken (kant "veel", met n). Boven elke lijn staan de velden; een niet-afgedwongen relatie is gestippeld.
 * Elke andere tabel is een link naar zijn eigen blok. Een relatie naar de tabel zelf staat als tekst onder het diagram.
 *
 * @param list<array<string, mixed>>|null $relaties
 */
function dbsummary_relatiediagram(?array $relaties, string $tabel): string
{
    if ($relaties === null) {
        return '';
    }
    $links = [];
    $rechts = [];
    $zelf = [];
    foreach ($relaties as $r) {
        $eenKant = strcasecmp((string) $r['tabel'], $tabel) === 0;
        $veelKant = strcasecmp((string) $r['vreemdeTabel'], $tabel) === 0;
        if ($eenKant && $veelKant) {
            $zelf[] = implode(', ', array_column($r['velden'], 1)) . ' → ' . implode(', ', array_column($r['velden'], 0));
            continue;
        }
        if ($veelKant) {
            $sleutel = strtolower((string) $r['tabel']);
            $links[$sleutel]['tabel'] = (string) $r['tabel'];
            $links[$sleutel]['velden'][] = implode(', ', array_column($r['velden'], 1)) . ' → ' . implode(', ', array_column($r['velden'], 0));
            $links[$sleutel]['afgedwongen'] = ($links[$sleutel]['afgedwongen'] ?? false) || $r['afgedwongen'];
        } elseif ($eenKant) {
            $sleutel = strtolower((string) $r['vreemdeTabel']);
            $rechts[$sleutel]['tabel'] = (string) $r['vreemdeTabel'];
            $rechts[$sleutel]['velden'][] = implode(', ', array_column($r['velden'], 0)) . ' ← ' . implode(', ', array_column($r['velden'], 1));
            $rechts[$sleutel]['afgedwongen'] = ($rechts[$sleutel]['afgedwongen'] ?? false) || $r['afgedwongen'];
        }
    }
    if ($links === [] && $rechts === []) {
        return '';
    }
    ksort($links);
    ksort($rechts);
    $links = array_values($links);
    $rechts = array_values($rechts);

    $doosB = 190;
    $doosH = 28;
    $stap = 46;
    $gat = 170;
    $breedte = 3 * $doosB + 2 * $gat;
    $rijen = max(count($links), count($rechts), 1);
    $hoogte = $rijen * $stap + 8;
    $midX = $doosB + $gat;
    $midH = max($doosH, $hoogte - 16);
    $midY = ($hoogte - $midH) / 2;
    $kort = static fn(string $t, int $max): string => mb_strlen($t) > $max ? mb_substr($t, 0, $max - 1) . '…' : $t;
    $esc = static fn(string $t): string => htmlspecialchars($t, ENT_QUOTES);

    $svg = '<svg class="db-diagram" viewBox="0 0 ' . $breedte . ' ' . $hoogte . '" width="' . $breedte . '" role="img" aria-label="Relaties van '
        . $esc($tabel) . '" xmlns="http://www.w3.org/2000/svg">';
    $lijnen = '';
    $dozen = '<g><rect x="' . $midX . '" y="' . $midY . '" width="' . $doosB . '" height="' . $midH . '" rx="3" class="db-dg-midden"/>'
        . '<text x="' . ($midX + $doosB / 2) . '" y="' . ($hoogte / 2 + 4) . '" text-anchor="middle" class="db-dg-naam db-dg-naam-midden">' . $esc($kort($tabel, 26)) . '</text></g>';

    $zijde = static function (array $lijst, bool $linkerkant) use (&$lijnen, &$dozen, $doosB, $doosH, $stap, $gat, $hoogte, $midX, $midY, $midH, $kort, $esc): void {
        $n = count($lijst);
        $begin = ($hoogte - $n * $stap) / 2;
        foreach ($lijst as $i => $d) {
            $y = $begin + $i * $stap + ($stap - $doosH) / 2;
            $yMid = $y + $doosH / 2;
            $x = $linkerkant ? 0 : $midX + $doosB + $gat;
            $xBuiten = $linkerkant ? $x + $doosB : $x;                 // rand van de andere tabel naar het midden toe
            $xMidden = $linkerkant ? $midX : $midX + $doosB;           // rand van de middentabel
            $yAanMidden = min(max($yMid, $midY + 10), $midY + $midH - 10);
            $halve = ($xBuiten + $xMidden) / 2;
            $stijl = $d['afgedwongen'] ? '' : ' db-dg-los';
            $lijnen .= '<path class="db-dg-lijn' . $stijl . '" d="M' . $xBuiten . ',' . $yMid . ' C' . $halve . ',' . $yMid . ' ' . $halve . ',' . $yAanMidden . ' ' . $xMidden . ',' . $yAanMidden . '"/>';
            // 1 aan de kant van "een", n aan de kant van "veel"
            $lijnen .= '<text class="db-dg-kard" x="' . ($linkerkant ? $xBuiten + 8 : $xBuiten - 8) . '" y="' . ($yMid - 5) . '" text-anchor="middle">' . ($linkerkant ? '1' : 'n') . '</text>';
            $lijnen .= '<text class="db-dg-kard" x="' . ($linkerkant ? $xMidden - 8 : $xMidden + 8) . '" y="' . ($yAanMidden - 5) . '" text-anchor="middle">' . ($linkerkant ? 'n' : '1') . '</text>';
            $label = implode('; ', $d['velden']);
            $lijnen .= '<text class="db-dg-veld" x="' . $halve . '" y="' . ($yMid - 6) . '" text-anchor="middle"><title>' . $esc($label) . '</title>' . $esc($kort($label, 30)) . '</text>';
            $dozen .= '<a href="#' . dbsummary_tabel_anker($d['tabel']) . '"><g><title>' . $esc($d['tabel']) . '</title><rect x="' . $x . '" y="' . $y
                . '" width="' . $doosB . '" height="' . $doosH . '" rx="3" class="db-dg-doos"/><text x="' . ($x + $doosB / 2) . '" y="' . ($yMid + 4)
                . '" text-anchor="middle" class="db-dg-naam">' . $esc($kort($d['tabel'], 26)) . '</text></g></a>';
        }
    };
    $zijde($links, true);
    $zijde($rechts, false);

    $uit = '<div class="db-diagram-wrap">' . $svg . $lijnen . $dozen . '</svg>';
    if ($zelf !== []) {
        $uit .= '<div class="db-diagram-zelf">Verwijst ook naar zichzelf: ' . $esc(implode('; ', $zelf)) . '</div>';
    }
    return $uit . '</div>';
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
