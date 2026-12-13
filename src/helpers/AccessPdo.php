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
    /** @var \WeakMap<\PDOStatement,bool> voorbereide schrijfacties => al gemeld */
    private \WeakMap $voorbereid;
    private int $aantalVoorbereid = 0;
    private int $aantalGemeld = 0;

    /** Volg de schrijfacties op deze verbinding voor de stempel van dit bestand (createPDOConnection, per request). */
    public function volgSchrijfacties(string $dsn): void
    {
        $this->stempelDsn = $dsn;
        $this->voorbereid = new \WeakMap();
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
        if ($resultaat !== false && $this->volgt() && self::isSchrijfactie($query)) {
            $this->naRijen($query, $resultaat->rowCount());
        }
        return $resultaat;
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $stmt = parent::prepare($query, $options);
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
            register_shutdown_function([self::class, 'legAllesVast']);
        }
    }

    /** Heeft dit request schrijfacties die nog niet vastgelegd zijn? */
    public static function heeftOpenSchrijfacties(): bool
    {
        return self::$open !== [];
    }

    /** Aan het eind van het request (en bij Database::closeAll()): de schrijfacties van elke open verbinding vastleggen. */
    public static function legAllesVast(): void
    {
        foreach (self::$open as $id => $ref) {
            unset(self::$open[$id]);
            $conn = $ref->get();
            if ($conn instanceof self) {
                $conn->legVast();
            }
        }
    }

    /** Losgelaten (Database::closeAll(), einde van een niet-persistente verbinding): eerst vastleggen. */
    public function __destruct()
    {
        if ($this->ingeschreven) {
            unset(self::$open[spl_object_id($this)]);
            $this->legVast();
        }
    }

    /** Aan het eind van het request: als er iets veranderd is, de schrijfacties naar het bestand en de stempel zetten. */
    public function legVast(): void
    {
        $this->ingeschreven = false;
        if (!$this->volgt() || !$this->isVeranderd()) {
            return;
        }
        try {
            if (!$this->inTransaction()) {
                parent::beginTransaction();
                parent::commit();
            }
        } catch (\Throwable $e) {
            error_log('[AccessPdo] vastleggen aan het eind van het request: ' . $e->getMessage());
        }
        Database::noteWrite($this->stempelDsn);
        $this->veranderd = false;
        $this->aantalGemeld = $this->aantalVoorbereid;
    }
}
