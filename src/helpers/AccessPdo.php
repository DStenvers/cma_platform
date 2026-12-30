<?php
declare(strict_types=1);

namespace App\Library;

use PDO;

/**
 * PDO voor een MS Access-bestand (Jet/ACE via ODBC) dat schrijfacties bijhoudt, zodat een blijvende verbinding geen oude waarden leest.
 *
 * De Access-engine houdt per verbinding een leescache vast en ververst die pas na ~5 seconden (gemeten 4,5 tot 7,7 s). Een blijvende
 * verbinding (PDO::ATTR_PERSISTENT) in een ander php-cgi-proces zag een schrijfactie daardoor seconden lang niet; PageTimeout,
 * ImplicitCommitSync en UserCommitSync in de connection string veranderen daar niets aan. Daarom:
 *  - een request dat iets veranderd heeft (INSERT, UPDATE, DELETE met minstens één rij; CREATE, ALTER, DROP, SELECT … INTO altijd) legt
 *    dat aan het eind vast met een lege transactie (een commit is synchroon; een blijvende verbinding schrijft een losse statement anders
 *    pas veel later weg) en zet dan de schrijfstempel van het bestand (Database::noteWrite()). Zolang die jonger is dan
 *    db_persistent_write_pause opent Database een verse verbinding in plaats van de blijvende (Database::usePersistentConnection()).
 *  - het aantal rijen: exec() en query() weten het meteen; bij prepare() meldt de databaselaag het na execute() (uitgevoerd()). Een
 *    schrijfactie die nooit gemeld is (code die zelf prepare() aanroept), telt als veranderd.
 *  - een UPDATE die niets verandert (de "rij verandert"-voorwaarde van processSQL, bijvoorbeeld bij elk paginabezoek) zet dus geen stempel:
 *    anders ging bij elk bezoek de pauze voor iedereen weer in.
 *  - vastleggen aan het eind en niet direct na de statement: dan blijft SELECT @@IDENTITY na een INSERT ongemoeid, en een verse verbinding
 *    schrijft ook pas weg als hij aan het eind van het request sluit.
 *  - de lege transactie zet de autocommit uit, en dat weigert de ODBC-driver zolang er op de verbinding een resultaat openstaat (HY011,
 *    "Attribute cannot be set now"). Bij de Access-driver staat elk uitgevoerd SELECT-resultaat open tot closeCursor(), ook als het
 *    helemaal gelezen is (fetch() tot false, fetchAll()). En de verbinding is gedeeld: een tweede AccessPdo op dezelfde DSN (na
 *    Database::closeAll() midden in het request vraagt de volgende query een nieuwe) krijgt dezelfde blijvende handle, dus een resultaat
 *    van het eerste object blokkeert ook het tweede. Aan het eind van het request leest niemand meer, dus dan gaan de resultaten van
 *    elk object op deze DSN eerst dicht (sluitResultaten()). Midden in een request (closeAll(), nativeOdbc()) niet: daar kan code een
 *    resultaat nog doorlopen. Lukt het vastleggen daar niet, dan is er niets mis: de schrijfactie blijft staan en het wordt aan het eind
 *    van het request nog eens gedaan, en daarna een laatste keer als het object verdwijnt (dan houden zijn eigen resultaten de verbinding
 *    niet meer bezet). Alleen als ook dat niet lukt, komt er een regel in het log.
 */
class AccessPdo extends PDO
{
    private string $stempelDsn = '';
    private bool $veranderd = false;
    /** Staat deze verbinding in $open (vastleggen aan het eind van het request)? */
    private bool $ingeschreven = false;
    /** @var array<int,\WeakReference> verbindingen met schrijfacties die nog vastgelegd moeten worden; zwak, zodat closeAll() ze echt loslaat */
    private static array $open = [];
    private static bool $afsluiterGezet = false;
    /** Loopt het einde van het request? Dan leest niemand meer en mogen open resultaten dicht. */
    private static bool $einde = false;
    /** @var \WeakMap<AccessPdo,string>|null de verbindingen die nog bestaan, met hun DSN: een ervan neemt het vastleggen over als een andere verdwijnt */
    private static ?\WeakMap $verbindingen = null;
    /** De laatste fout bij het vastleggen of sluiten, voor de regel in het log. */
    private string $fout = '';
    /** @var \WeakMap<\PDOStatement,string>|null de statements die nog bestaan, met de DSN van hun verbinding (om hun resultaat aan het eind te sluiten) */
    private static ?\WeakMap $resultaten = null;
    /** @var \WeakMap<\PDOStatement,bool> voorbereide schrijfacties => al gemeld */
    private \WeakMap $voorbereid;
    private int $aantalVoorbereid = 0;
    private int $aantalGemeld = 0;

    /** Volg de schrijfacties op deze verbinding voor de stempel van dit bestand (createPDOConnection, per request). */
    public function volgSchrijfacties(string $dsn): void
    {
        $this->stempelDsn = $dsn;
        $this->voorbereid = new \WeakMap();
        self::$resultaten ??= new \WeakMap();
        self::$verbindingen ??= new \WeakMap();
        self::$verbindingen[$this] = $dsn;
    }

    /** Is dit een statement die de database wijzigt? Een vals positief kost alleen een paar seconden zonder blijvende verbinding. */
    public static function isSchrijfactie(string $sql): bool
    {
        return self::isDdl($sql)
            || (bool) preg_match('/^[\s(]*(?:INSERT|UPDATE|DELETE)\b/i', $sql);
    }

    /** Verandert de structuur (of maakt een tabel): telt altijd, ook met 0 rijen. */
    private static function isDdl(string $sql): bool
    {
        return (bool) preg_match('/^[\s(]*(?:CREATE|ALTER|DROP|TRUNCATE)\b/i', $sql)
            || (bool) preg_match('/^[\s(]*SELECT\b.*\bINTO\s+[\[\w]/is', $sql);
    }

    public function exec(string $statement): int|false
    {
        $resultaat = parent::exec($statement);
        if ($resultaat !== false && $this->volgt() && self::isSchrijfactie($statement)) {
            $this->naRijen($statement, $resultaat);
        }
        return $resultaat;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        $resultaat = $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
        if ($resultaat !== false && $this->volgt()) {
            self::$resultaten[$resultaat] = $this->stempelDsn;
        }
        if ($resultaat !== false && $this->volgt() && self::isSchrijfactie($query)) {
            $this->naRijen($query, $resultaat->rowCount());
        }
        return $resultaat;
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $stmt = parent::prepare($query, $options);
        if ($stmt !== false && $this->volgt()) {
            self::$resultaten[$stmt] = $this->stempelDsn;
        }
        if ($stmt !== false && $this->volgt() && self::isSchrijfactie($query)) {
            if (self::isDdl($query)) {
                $this->naRijen($query, -1);
            } else {
                $this->voorbereid[$stmt] = false;
                $this->aantalVoorbereid++;
                $this->zetAfsluiter();
            }
        }
        return $stmt;
    }

    /** Door de databaselaag na execute(): verandert deze statement iets? (Een statement die vaker loopt, meldt het elke keer.) */
    public function uitgevoerd(\PDOStatement $stmt): void
    {
        if (!$this->volgt() || !isset($this->voorbereid[$stmt])) {
            return;
        }
        if ($this->voorbereid[$stmt] === false) {
            $this->voorbereid[$stmt] = true;
            $this->aantalGemeld++;
        }
        if ($stmt->rowCount() !== 0) {
            $this->veranderd = true;
        }
    }

    public function commit(): bool
    {
        $ok = parent::commit();
        if ($ok && $this->volgt() && $this->isVeranderd()) {
            Database::noteWrite($this->stempelDsn);   // een commit is synchroon: nu staat het in het bestand
        }
        return $ok;
    }

    private function volgt(): bool
    {
        return $this->stempelDsn !== '';
    }

    private function naRijen(string $sql, int $rijen): void
    {
        if ($rijen !== 0 || self::isDdl($sql)) {
            $this->veranderd = true;
        }
        $this->zetAfsluiter();
    }

    private function isVeranderd(): bool
    {
        return $this->veranderd || $this->aantalVoorbereid > $this->aantalGemeld;
    }

    private function zetAfsluiter(): void
    {
        if (!$this->ingeschreven) {
            $this->ingeschreven = true;
            self::$open[spl_object_id($this)] = \WeakReference::create($this);
        }
        if (!self::$afsluiterGezet) {
            self::$afsluiterGezet = true;
            register_shutdown_function([self::class, 'legAllesVastAanHetEind']);
        }
    }

    /** Heeft dit request schrijfacties die nog niet vastgelegd zijn? */
    public static function heeftOpenSchrijfacties(): bool
    {
        return self::$open !== [];
    }

    /**
     * Bij Database::closeAll() en nativeOdbc(), midden in het request: de schrijfacties van elke open verbinding vastleggen. Wat niet
     * lukt, blijft open voor een volgende poging. True als er minstens één is vastgelegd.
     */
    public static function legAllesVast(bool $sluitResultaten = false): bool
    {
        $vastgelegd = false;
        foreach (self::$open as $id => $ref) {
            unset(self::$open[$id]);
            $conn = $ref->get();
            if ($conn instanceof self) {
                $vastgelegd = $conn->legVast($sluitResultaten) || $vastgelegd;
            }
        }
        return $vastgelegd;
    }

    /** Aan het eind van het request (shutdown): niemand leest nog, dus eerst de open resultaten dicht en dan vastleggen. */
    public static function legAllesVastAanHetEind(): void
    {
        self::$einde = true;
        self::legAllesVast(true);
        // Na een fatale fout ruimt PHP de objecten niet meer op: dan is dit de laatste kans om het te melden.
        if (self::$open !== [] && in_array(error_get_last()['type'] ?? 0, [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            foreach (self::$open as $ref) {
                $ref->get()?->meldMislukt();
            }
            self::$open = [];
        }
    }

    /**
     * Losgelaten (Database::closeAll(), einde van een niet-persistente verbinding, einde van het request): eerst vastleggen. Lukt dat niet
     * en is er nog een verbinding op dezelfde DSN (dezelfde blijvende handle), dan neemt die het over; anders in het log.
     */
    public function __destruct()
    {
        if (self::$verbindingen !== null) {
            unset(self::$verbindingen[$this]);
        }
        if (!$this->ingeschreven) {
            return;
        }
        $this->legVast(self::$einde);
        unset(self::$open[spl_object_id($this)]);   // het id wordt hergebruikt
        if (!$this->ingeschreven) {
            return;
        }
        foreach (self::$verbindingen ?? [] as $conn => $dsn) {
            if ($dsn === $this->stempelDsn) {
                $conn->veranderd = true;
                $conn->zetAfsluiter();
                return;
            }
        }
        $this->meldMislukt();
    }

    /**
     * Als er iets veranderd is: de schrijfacties naar het bestand en de stempel zetten. Met $sluitResultaten (aan het eind van het
     * request) eerst de resultaten die nog openstaan sluiten; anders weigert de driver de lege transactie (HY011). False als er niets
     * vast te leggen was of als het niet lukte; in dat laatste geval blijft de verbinding ingeschreven voor een volgende poging.
     */
    public function legVast(bool $sluitResultaten = false): bool
    {
        $this->ingeschreven = false;
        if (!$this->volgt() || !$this->isVeranderd()) {
            return false;
        }
        $this->fout = '';
        if ($sluitResultaten) {
            $this->sluitResultaten();
        }
        try {
            if (!$this->inTransaction()) {
                $this->legeTransactie();
            }
        } catch (\Throwable $e) {
            $this->fout = $e->getMessage() . $this->fout;
            Database::noteWrite($this->stempelDsn);   // de andere processen nemen intussen een verse verbinding
            $this->zetAfsluiter();
            return false;
        }
        Database::noteWrite($this->stempelDsn);
        $this->veranderd = false;
        $this->aantalGemeld = $this->aantalVoorbereid;
        return true;
    }

    /** Een commit is synchroon: wat er op deze verbinding geschreven is, staat daarna in het bestand. */
    protected function legeTransactie(): void
    {
        parent::beginTransaction();
        parent::commit();
    }

    /** Ook de laatste poging mislukte. */
    private function meldMislukt(): void
    {
        error_log('[AccessPdo] vastleggen mislukt, ook aan het eind van het request: ' . $this->fout . $this->herkomst());
    }

    /** Waar het vastleggen misging: de pagina en de query's op deze DSN die nog bestaan (zonder de waarden), want een daarvan houdt de verbinding bezet. */
    private function herkomst(): string
    {
        $querys = [];
        foreach (self::$resultaten ?? [] as $stmt => $dsn) {
            if ($dsn === $this->stempelDsn) {
                $querys[] = mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) $stmt->queryString)), 0, 120);
            }
        }
        $url = (string) strtok((string) ($_SERVER['REQUEST_URI'] ?? $_SERVER['SCRIPT_NAME'] ?? ''), '?');
        return ' (pagina: ' . ($url !== '' ? $url : 'onbekend') . '; ' . count($querys) . ' query\'s nog in gebruik'
            . ($querys !== [] ? ': ' . implode(' | ', array_slice($querys, -5)) : '') . ')';
    }

    /**
     * Het resultaat van elke statement op deze DSN die nog bestaat sluiten (alleen aan het eind van het request): ook die van een ander
     * AccessPdo-object op dezelfde DSN, want dat deelt de blijvende handle.
     */
    private function sluitResultaten(): void
    {
        foreach (self::$resultaten ?? [] as $stmt => $dsn) {
            if ($dsn !== $this->stempelDsn) {
                continue;
            }
            try {
                $stmt->closeCursor();
            } catch (\Throwable $e) {
                // een statement die nooit is uitgevoerd heeft geen resultaat: niets te sluiten. Alleen van belang als het vastleggen
                // daarna mislukt; dan staat het in die regel.
                $this->fout .= ' | resultaat niet te sluiten: ' . $e->getMessage();
            }
        }
    }
}
