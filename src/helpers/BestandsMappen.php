<?php

declare(strict_types=1);

namespace App\Library;

/**
 * De map van elk bestandsveld (bestand, afbeelding, miniatuur), per tabel en veldnaam: data/bestandsmappen.xml van de site.
 *
 * Een bestandsveld bewaart alleen de bestandsnaam; de map waar het bestand staat hoort bij het veld. In de ASP stond die in de oude
 * repository (tblControls.ImgPath via tblForms en tblSqlStatements), en de XML-snippets zochten hem daar bij elke store op. Die
 * repository wordt niet meer gebruikt: de mappen staan in dit bestand, één keer uit de oude repository gehaald met uitRepository().
 *
 *   <bestandsmappen>
 *     <tabel naam="tblOpleidingen">
 *       <veld naam="Studiegids" map="downloads/studiegids/"/>
 *     </tabel>
 *   </bestandsmappen>
 *
 * Inlezen gebeurt één keer: per request in het geheugen en daarnaast in APCu, met de wijzigingstijd en grootte van het bestand in de
 * sleutel. Een nieuw bestand (een release) geeft dus een nieuwe sleutel, en de recycle aan het eind van een deploy leegt APCu.
 * Zonder bestand zijn er geen mappen; een bestand dat niet te lezen is, geeft een fout.
 */
final class BestandsMappen
{
    public const BESTAND = 'data/bestandsmappen.xml';

    /** @var array<string, array<string, string>>|null [tabel][veld] => map, in kleine letters; null = nog niet ingelezen */
    private static ?array $mappen = null;

    /** Voor tests: een ander bestand dan dat van de site. */
    private static ?string $pad = null;

    /** De map van dit veld (met slash aan het eind), of null als het veld geen bestandsveld met een map is. */
    public static function map(string $tabel, string $veld): ?string
    {
        $alle = self::alle();
        return $alle[strtolower(trim($tabel, " []"))][strtolower(trim($veld, " []"))] ?? null;
    }

    /** @return array<string, array<string, string>> [tabel][veld] => map, tabel- en veldnamen in kleine letters */
    public static function alle(): array
    {
        if (self::$mappen !== null) {
            return self::$mappen;
        }
        $pad = self::pad();
        if (!is_file($pad)) {
            return self::$mappen = [];
        }
        clearstatcache(true, $pad);
        $sleutel = 'bestandsmappen_' . md5($pad . '|' . (int) filemtime($pad) . '|' . (int) filesize($pad));
        if (function_exists('apcu_fetch')) {
            $uitCache = apcu_fetch($sleutel, $gevonden);
            if ($gevonden && is_array($uitCache)) {
                return self::$mappen = $uitCache;
            }
        }
        $mappen = self::lees((string) file_get_contents($pad), $pad);
        if (function_exists('apcu_store')) {
            apcu_store($sleutel, $mappen);
        }
        return self::$mappen = $mappen;
    }

    /**
     * Het XML-bestand ontleden. Een veld dat in het bestand twee keer staat met een andere map is een fout: welke map geldt, valt dan
     * niet te zeggen.
     *
     * @return array<string, array<string, string>>
     */
    public static function lees(string $xml, string $bron = 'bestandsmappen.xml'): array
    {
        $vorige = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml);
        libxml_use_internal_errors($vorige);
        if ($doc === false || $doc->getName() !== 'bestandsmappen') {
            throw new \RuntimeException($bron . ' is geen geldig bestand met bestandsmappen (verwacht: <bestandsmappen> met <tabel> en <veld>)');
        }
        $mappen = [];
        foreach ($doc->tabel as $tabel) {
            $t = strtolower(trim((string) $tabel['naam']));
            foreach ($tabel->veld as $veld) {
                $v = strtolower(trim((string) $veld['naam']));
                $m = (string) $veld['map'];
                if ($t === '' || $v === '' || $m === '') {
                    continue;
                }
                if (isset($mappen[$t][$v]) && $mappen[$t][$v] !== $m) {
                    throw new \RuntimeException($bron . ': ' . $t . '.' . $v . ' staat er twee keer, met ' . $mappen[$t][$v] . ' en ' . $m);
                }
                $mappen[$t][$v] = $m;
            }
        }
        return $mappen;
    }

    /**
     * Het bestand opbouwen uit de oude repository (tblControls.ImgPath bij de tabel van het formulier). Alleen bedoeld om het bestand
     * één keer te maken; de site gebruikt daarna het bestand. Een veld dat in twee formulieren een andere map heeft, komt er niet in
     * (zoals de opzoeking in de XML-snippets ook geen map gaf als hij niet eenduidig was); die staan in $dubbel.
     *
     * @param \PDO $repository verbinding met repository.mdb
     * @param array<int, string> $dubbel uit: de velden die zijn weggelaten, als "tabel.veld: map1, map2"
     */
    public static function uitRepository(\PDO $repository, ?array &$dubbel = null): string
    {
        $sql = 'SELECT tblSqlStatements.[Table] AS Tabel, tblControls.FieldName AS Veld, tblControls.ImgPath AS Map'
            . ' FROM tblSqlStatements INNER JOIN (tblForms INNER JOIN tblControls ON tblForms.ID = tblControls.FormID) ON tblSqlStatements.ID = tblForms.SqlID'
            . ' WHERE tblControls.ControlTypeID IN (9, 11, 20)';   // CONSTFLDTYPE_IMAGE, CONSTFLDTYPE_FILE, CONSTFLDTYPE_THUMBNAIL
        $perVeld = [];
        $naam = [];
        foreach ($repository->query($sql, \PDO::FETCH_ASSOC) as $rij) {
            $tabel = trim((string) ($rij['Tabel'] ?? ''), " []");
            $veld = trim((string) ($rij['Veld'] ?? ''));
            $map = trim((string) ($rij['Map'] ?? ''));
            if ($tabel === '' || $veld === '' || $map === '') {
                continue;
            }
            $sleutel = strtolower($tabel) . '.' . strtolower($veld);
            $perVeld[$sleutel][$map] = true;
            $naam[$sleutel] = [$tabel, $veld];
        }
        ksort($perVeld);
        $dubbel = [];
        $perTabel = [];
        foreach ($perVeld as $sleutel => $mappen) {
            if (count($mappen) > 1) {
                $dubbel[] = $sleutel . ': ' . implode(', ', array_keys($mappen));
                continue;
            }
            [$tabel, $veld] = $naam[$sleutel];
            $perTabel[strtolower($tabel)]['naam'] ??= $tabel;
            $perTabel[strtolower($tabel)]['velden'][$veld] = (string) array_key_first($mappen);
        }
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $wortel = $doc->createElement('bestandsmappen');
        $doc->appendChild($wortel);
        foreach ($perTabel as $t) {
            // createElement() geeft een DOMElement; appendChild() alleen een DOMNode (zonder setAttribute()).
            $tabelEl = $doc->createElement('tabel');
            $wortel->appendChild($tabelEl);
            $tabelEl->setAttribute('naam', $t['naam']);
            foreach ($t['velden'] as $veld => $map) {
                $veldEl = $doc->createElement('veld');
                $tabelEl->appendChild($veldEl);
                $veldEl->setAttribute('naam', $veld);
                $veldEl->setAttribute('map', $map);
            }
        }
        return (string) $doc->saveXML();
    }

    /** Leeg het geheugen (APCu volgt het bestand vanzelf). Voor tests en na het schrijven van het bestand. */
    public static function clearCache(): void
    {
        self::$mappen = null;
    }

    /** Voor tests: lees dit bestand in plaats van dat van de site (null = weer dat van de site). */
    public static function gebruikBestand(?string $pad): void
    {
        self::$pad = $pad;
        self::$mappen = null;
    }

    private static function pad(): string
    {
        if (self::$pad !== null) {
            return self::$pad;
        }
        $root = class_exists(Bootstrap::class) && Bootstrap::getRootDir() !== ''
            ? Bootstrap::getRootDir()
            : dirname(__DIR__, 4);   // vendor/stenversonline/platform/src/helpers
        return rtrim($root, '/\\') . '/' . self::BESTAND;
    }
}
