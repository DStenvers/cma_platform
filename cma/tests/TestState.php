<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/autoload.php';

/**
 * TestState — alle globale toestand van het platform in één regel opslaan en terugzetten, voor tests.
 *
 *     $state = TestState::snapshot();
 *     ... de test verandert Database, Settings, putenv, $_ENV, ...
 *     TestState::restore($state);          // of in tearDown()
 *
 * Vervangt de ReflectionProperty-blokken in setUp/tearDown en de losse putenv()/Settings::reset()-oproepen. Wat erin zit staat in CLASSES
 * (alle statische eigenschappen van die klassen) en in de omgeving ($_ENV, $_GET, $_POST, $_COOKIE, $_SERVER en getenv()). Een nieuwe klasse met
 * statische toestand moet in CLASSES of in NIET_GERESET (met reden): TestStateDekkingTest laat een klasse die in geen van beide staat falen.
 *
 * Alleen voor tests: het gebruikt reflectie om privé-eigenschappen te lezen.
 */
final class TestState
{
    /** @var string[] klassen waarvan alle statische eigenschappen worden bewaard */
    public const CLASSES = [
        \App\Library\Application::class, \App\Library\AssetVersie::class, \App\Library\Bootstrap::class, \App\Library\Cache::class, \App\Library\Database::class, \App\Library\AccessPdo::class,
        \App\Library\DatabaseRelease::class, \App\Library\Debug::class, \App\Library\Email::class, \App\Library\Error::class,
        \App\Library\ErrorHandler::class, \App\Library\GoogleOAuth::class, \App\Library\Image::class, \App\Library\ImageProfiles::class, \App\Library\BestandsMappen::class, \App\Library\Llm::class,
        \App\Library\Log::class, \App\Library\Profiler::class, \App\Library\Server::class, \App\Library\Session::class,
        \App\Library\Settings::class,
        \Cma\AssetVersion::class, \Cma\CmaRepository::class, \Cma\ConfigLoader::class, \Cma\Context::class, \Cma\JsonFormLoader::class,
        \Cma\SchemaHelper::class, \Cma\SecurityHelper::class,
        \Cma\Services\BaseFormService::class, \Cma\Services\DatabasesService::class, \Cma\Services\EmailLogService::class,
        \Cma\Services\FormMetadataService::class, \Cma\Services\IndexAdvisor::class, \Cma\Services\Logger::class, \Cma\Services\MenuService::class,
        \Cma\Services\MigrationService::class, \Cma\Services\ModuleParameters::class, \Cma\Services\OptionsService::class,
        \Cma\Services\PerformanceLogger::class, \Cma\Services\RecordService::class, \Cma\Services\RelatieLezer::class, \Cma\Services\ReportsService::class,
        \Cma\Services\SystemSettings::class,
    ];

    /** @var array<string,string> klasse => reden dat de statische toestand niet wordt bewaard (constante data of een bewust vaste waarde) */
    public const NIET_GERESET = [
        \App\Library\Date::class => 'vaste lijsten met maand- en dagnamen',
        \App\Library\Hilight::class => 'een standaardklasse (tekst), wordt nergens gewijzigd',
    ];

    /** @var string[] superglobals die worden bewaard */
    private const SUPERGLOBALS = ['_ENV', '_GET', '_POST', '_COOKIE', '_SERVER'];

    /**
     * @return array{statics:array<string,array<string,mixed>>,globals:array<string,mixed>,env:array<string,string>}
     */
    public static function snapshot(): array
    {
        $statics = [];
        foreach (self::CLASSES as $class) {
            foreach (self::staticProperties($class) as $p) {
                // een getypeerde eigenschap zonder beginwaarde kan niet worden gelezen (en na een test ook niet meer worden "ongeïnitialiseerd")
                if ($p->isInitialized()) {
                    $statics[$class][$p->getName()] = $p->getValue();
                }
            }
        }
        $globals = [];
        foreach (self::SUPERGLOBALS as $naam) {
            $globals[$naam] = $GLOBALS[$naam] ?? [];
        }
        return ['statics' => $statics, 'globals' => $globals, 'env' => getenv() ?: []];
    }

    /** @param array{statics:array<string,array<string,mixed>>,globals:array<string,mixed>,env:array<string,string>} $state */
    public static function restore(array $state): void
    {
        foreach ($state['statics'] as $class => $props) {
            foreach (self::staticProperties($class) as $p) {
                if (array_key_exists($p->getName(), $props)) {
                    $p->setValue(null, $props[$p->getName()]);
                }
            }
        }
        foreach ($state['globals'] as $naam => $waarde) {
            $GLOBALS[$naam] = $waarde;
        }
        // getenv(): wat erbij kwam weg, wat veranderde terug
        foreach (array_diff_key(getenv() ?: [], $state['env']) as $k => $_) {
            putenv((string) $k);
        }
        foreach ($state['env'] as $k => $v) {
            if (getenv((string) $k) !== (string) $v) {
                putenv($k . '=' . $v);
            }
        }
    }

    /** Alle statische eigenschappen die de klasse zelf declareert (geen geërfde). @return \ReflectionProperty[] */
    public static function staticProperties(string $class): array
    {
        $rc = new \ReflectionClass($class);
        $uit = [];
        foreach ($rc->getProperties(\ReflectionProperty::IS_STATIC) as $p) {
            if ($p->getDeclaringClass()->getName() === $class) {
                $p->setAccessible(true);
                $uit[] = $p;
            }
        }
        return $uit;
    }
}
