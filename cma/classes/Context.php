<?php

declare(strict_types=1);

namespace Cma;

use App\Library\Database;
use App\Library\Settings;
use PDO;

/**
 * Context — wat een CMA-klasse van buiten nodig heeft: een databaseverbinding, instellingen, de ingelogde gebruiker en de tijd.
 *
 * In plaats van dat elke service zelf `Database::getConnection()`, `Settings::get()`, `SecurityHelper::` en `time()` aanroept (globale toestand,
 * niet te vervangen in een test), krijgt hij een Context in de constructor: `new EmailLogService($context)`. Productie bouwt hem één keer per
 * request met Context::current() (die de bestaande statische facade van App\Library gebruikt, dus geen gedragsverandering); een test geeft zijn
 * eigen onderdelen mee met Context::forTest([...]) en raakt geen globale toestand.
 *
 * Bewust klein: vier onderdelen als closures, geen container, geen reflectie. Zie plans/statische-klassen.md.
 */
final class Context
{
    private static ?self $current = null;

    /** @var array<class-string,object> the services of this request, one instance per class (see service()) */
    private array $services = [];

    /** @var array<string,\ArrayObject> request-scoped memory shared by the services that use this context (see memo()) */
    private array $memo = [];

    /**
     * @param \Closure(string):PDO   $connection     een databaseverbinding op naam ('data', 'users', ...)
     * @param \Closure(int):PDO      $formConnection  de verbinding van een formulierdefinitie (databaseId, zoals in de formulier-JSON)
     * @param \Closure(string,mixed):mixed $setting   een instelling (sleutel, standaard)
     * @param \Closure():string      $userId          id van de ingelogde gebruiker ('' = niemand)
     * @param \Closure():bool        $isAdmin         is de ingelogde gebruiker beheerder
     * @param \Closure():int         $now             unix-tijd
     * @param \Closure():?array     $userData        de gegevens van de ingelogde gebruiker (null = niemand of niet te lezen)
     * @param \Closure(string,mixed):mixed $application een Application-waarde (bv. 'omgeving')
     */
    private function __construct(
        private \Closure $connection,
        private \Closure $formConnection,
        private \Closure $setting,
        private \Closure $userId,
        private \Closure $isAdmin,
        private \Closure $now,
        private \Closure $userData,
        private \Closure $application,
    ) {
    }

    /** De productiebedrading: de statische facade van App\Library en SecurityHelper. */
    public static function fromGlobals(): self
    {
        return new self(
            static fn(string $naam): PDO => Database::getConnection($naam),
            static fn(int $databaseId): PDO => Database::getConnection(CmaRepository::getResolvedConnectionString($databaseId)),
            static fn(string $sleutel, mixed $standaard = null): mixed => Settings::get($sleutel) ?? $standaard,
            static fn(): string => (string) SecurityHelper::getCurrentUserId(),
            static fn(): bool => SecurityHelper::isAdmin(),
            static fn(): int => time(),
            static fn(): ?array => SecurityHelper::getCurrentUserData(),
            static fn(string $sleutel, mixed $standaard = null): mixed => \App\Library\Application::get($sleutel, $standaard),
        );
    }

    /** De context van dit request: één keer gebouwd. Alleen voor de plekken waar een request begint (cma/api/*.php, cma/tools/*.php). */
    public static function current(): self
    {
        return self::$current ??= self::fromGlobals();
    }

    /** Alleen voor tests: een andere context als "huidige" (null = terug naar de productiebedrading). */
    public static function useCurrent(?self $context): void
    {
        self::$current = $context;
    }

    /**
     * Een testcontext. Wat niet wordt meegegeven is veilig leeg: geen verbinding (een LogicException), geen instellingen (de standaard),
     * niemand ingelogd, een vaste klok.
     *
     * @param array{connection?:\Closure,formConnection?:\Closure,setting?:\Closure,userId?:\Closure,isAdmin?:\Closure,now?:\Closure,userData?:\Closure,application?:\Closure} $delen
     */
    public static function forTest(array $delen = []): self
    {
        return new self(
            $delen['connection'] ?? static function (string $naam): PDO {
                throw new \LogicException("De testcontext heeft geen verbinding '$naam' gekregen (Context::forTest(['connection' => ...])).");
            },
            $delen['formConnection'] ?? static function (int $id): PDO {
                throw new \LogicException("De testcontext heeft geen formulierverbinding $id gekregen (Context::forTest(['formConnection' => ...])).");
            },
            $delen['setting'] ?? static fn(string $sleutel, mixed $standaard = null): mixed => $standaard,
            $delen['userId'] ?? static fn(): string => '',
            $delen['isAdmin'] ?? static fn(): bool => false,
            $delen['now'] ?? static fn(): int => 1_700_000_000,
            $delen['userData'] ?? static fn(): ?array => null,
            $delen['application'] ?? static fn(string $sleutel, mixed $standaard = null): mixed => $standaard,
        );
    }

    /** Een kopie met één of meer onderdelen vervangen (dezelfde sleutels als forTest()). */
    public function with(array $delen): self
    {
        return new self(
            $delen['connection'] ?? $this->connection,
            $delen['formConnection'] ?? $this->formConnection,
            $delen['setting'] ?? $this->setting,
            $delen['userId'] ?? $this->userId,
            $delen['isAdmin'] ?? $this->isAdmin,
            $delen['now'] ?? $this->now,
            $delen['userData'] ?? $this->userData,
            $delen['application'] ?? $this->application,
        );
    }

    public function connection(string $naam): PDO
    {
        return ($this->connection)($naam);
    }

    public function formConnection(int $databaseId): PDO
    {
        return ($this->formConnection)($databaseId);
    }

    public function setting(string $sleutel, mixed $standaard = null): mixed
    {
        return ($this->setting)($sleutel, $standaard);
    }

    /**
     * The one instance of a service class for this context: `new $class($this)`, created on first use. Services share the state of one request
     * through it (a service gets the same object every time, so what it caches in its own properties lives as long as the context).
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    public function service(string $class): object
    {
        return $this->services[$class] ??= new $class($this);
    }

    /** Only for tests: use this instance for the service class (instead of `new $class($this)`), e.g. a FormIdResolver with its own lookup. */
    public function useService(string $class, object $instance): void
    {
        $this->services[$class] = $instance;
    }

    /** A named, request-scoped array shared by every service of this context (for state that more than one service reads, like the form definitions). */
    public function memo(string $naam): \ArrayObject
    {
        return $this->memo[$naam] ??= new \ArrayObject();
    }

    public function userId(): string
    {
        return ($this->userId)();
    }

    public function isAdmin(): bool
    {
        return ($this->isAdmin)();
    }

    public function now(): int
    {
        return ($this->now)();
    }

    /** @return array<string,mixed>|null */
    public function userData(): ?array
    {
        return ($this->userData)();
    }

    public function application(string $sleutel, mixed $standaard = null): mixed
    {
        return ($this->application)($sleutel, $standaard);
    }
}
