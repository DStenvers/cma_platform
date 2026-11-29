<?php

declare(strict_types=1);

/**
 * LlmTest — App\Library\Llm: de keuze van provider/model/sleutel (zuivere logica) en de aanroepen naar Ollama, OpenAI-compatibele servers en
 * Anthropic, getest tegen een echte lokale server (LocalHttpServer). Dekt succes, 4xx/5xx, ongeldige JSON, afgekapte uitvoer (length /
 * max_tokens), de Anthropic-terugval als de lokale server niet antwoordt, het label voor de gebruikerstekst, de visie-aanroep, en dat de
 * API-sleutel nooit in een foutmelding of een logregel terechtkomt.
 *
 * Run with: php cma/tests/TestRunner.php LlmTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/LocalHttpServer.php';

use App\Library\Llm;
use App\Library\Settings;

class LlmTest extends TestCase
{
    private const ENV = ['LLM_URL', 'LLM_PROVIDER', 'LLM_KEY', 'LLM_MODEL', 'LLM_FALLBACK_MODEL', 'LLM_VISION_MODEL', 'LLM_TIMEOUT', 'OCR_VISION_KEY', 'OCR_VISION_PROVIDER'];
    /** @var array<string,mixed> */
    private array $bewaard = [];
    private ?LocalHttpServer $srv = null;
    private string $errorLog = '';
    private string $oudeErrorLog = '';
    /** @var string[] */
    private array $tmp = [];

    public function setUp(): void
    {
        foreach (self::ENV as $k) {
            $this->bewaard[$k] = [$_ENV[$k] ?? null, getenv($k)];
            unset($_ENV[$k]);
            putenv($k);
        }
        Settings::reset();
        $this->cacheLeeg();
        Llm::useAnthropicUrl(null);
        $this->errorLog = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_llm_err_' . bin2hex(random_bytes(3)) . '.log';
        $this->oudeErrorLog = (string) ini_get('error_log');
        ini_set('error_log', $this->errorLog);
    }

    public function tearDown(): void
    {
        foreach ($this->bewaard as $k => [$env, $proc]) {
            if ($env === null) {
                unset($_ENV[$k]);
            } else {
                $_ENV[$k] = $env;
            }
            $proc === false ? putenv($k) : putenv($k . '=' . $proc);
        }
        Settings::reset();
        $this->cacheLeeg();
        Llm::useAnthropicUrl(null);
        ini_set('error_log', $this->oudeErrorLog);
        if ($this->srv !== null) {
            $this->srv->stop();
        }
        foreach (array_merge($this->tmp, [$this->errorLog]) as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
    }

    private function cacheLeeg(): void
    {
        foreach (['modelsCache' => null, 'modelsCacheSet' => false] as $veld => $waarde) {
            $p = new \ReflectionProperty(Llm::class, $veld);
            $p->setAccessible(true);
            $p->setValue(null, $waarde);
        }
    }

    /** @param array<string,string> $w */
    private function env(array $w): void
    {
        foreach ($w as $k => $v) {
            $_ENV[$k] = $v;
        }
        Settings::reset();
        $this->cacheLeeg();
    }

    private function server(): LocalHttpServer
    {
        $this->requireExtensions('curl');
        return $this->srv ??= LocalHttpServer::start();
    }

    private function log(): string
    {
        return is_file($this->errorLog) ? (string) file_get_contents($this->errorLog) : '';
    }

    // ---------------------------------------------------------------- zuivere logica (geen netwerk)

    public function testBaseUrlStriptApiSuffixEnSlash(): void
    {
        $this->assertSame(null, Llm::baseUrl());
        $this->assertSame(null, Llm::generateUrl());
        $this->env(['LLM_URL' => 'http://localhost:11434/api/generate']);
        $this->assertSame('http://localhost:11434', Llm::baseUrl());
        $this->assertSame('http://localhost:11434/api/generate', Llm::generateUrl());
        $this->assertSame('http://localhost:11434/api/tags', Llm::tagsUrl());
        $this->env(['LLM_URL' => 'http://host:1/']);
        $this->assertSame('http://host:1', Llm::baseUrl());
    }

    public function testOpenAiUrlVarianten(): void
    {
        $this->assertSame('https://api.openai.com/v1/chat/completions', Llm::openAiUrl(), 'zonder LLM_URL de echte OpenAI');
        foreach (['http://h:1234', 'http://h:1234/', 'http://h:1234/v1', 'http://h:1234/v1/', 'http://h:1234/v1/chat/completions'] as $raw) {
            $this->env(['LLM_URL' => $raw]);
            $this->assertSame('http://h:1234/v1/chat/completions', Llm::openAiUrl(), $raw);
        }
    }

    public function testProviderKeuze(): void
    {
        $this->assertSame('ollama', Llm::provider(), 'niets ingesteld: Ollama');
        $this->env(['LLM_KEY' => 'sleutel']);
        $this->assertSame('anthropic', Llm::provider(), 'alleen een sleutel: gehost, standaard Anthropic');
        $this->env(['OCR_VISION_PROVIDER' => 'openai']);
        $this->assertSame('openai', Llm::provider(), 'een sleutel zonder URL: OCR_VISION_PROVIDER bepaalt de leverancier, ook zonder OCR-sleutel');
        unset($_ENV['LLM_KEY']);
        $this->env(['OCR_VISION_KEY' => 'k', 'OCR_VISION_PROVIDER' => 'openai']);
        $this->assertSame('openai', Llm::provider(), 'alleen de OCR-sleutel met provider openai');
        $this->env(['LLM_URL' => 'https://api.anthropic.com/v1/messages']);
        $this->assertSame('anthropic', Llm::provider(), 'de host bepaalt');
        $this->env(['LLM_URL' => 'https://api.openai.com/v1']);
        $this->assertSame('openai', Llm::provider());
        $this->env(['LLM_URL' => 'http://localhost:1234']);
        $this->assertSame('ollama', Llm::provider(), 'een onbekende host is Ollama');
        $this->env(['LLM_PROVIDER' => 'openai']);
        $this->assertSame('openai', Llm::provider(), 'een expliciete keuze wint');
        $this->env(['LLM_PROVIDER' => 'onzin']);
        $this->assertSame('ollama', Llm::provider(), 'een ongeldige keuze wordt genegeerd');
    }

    public function testEenAlleenStaandeOcrSleutelGeeftGeenOneindigeRecursie(): void
    {
        // provider() vroeg apiKey() om te kijken of er een sleutel is, en apiKey() vroeg provider() welke sleutel bij de provider hoort
        $this->env(['OCR_VISION_KEY' => 'alleen-ocr']);
        $this->assertSame('anthropic', Llm::provider(), 'standaard OCR_VISION_PROVIDER is anthropic');
        $this->assertSame('alleen-ocr', Llm::apiKey());
        $this->env(['OCR_VISION_PROVIDER' => 'openai']);
        $this->assertSame('openai', Llm::provider());
        $this->assertSame('alleen-ocr', Llm::apiKey());
        $this->assertTrue(Llm::isConfigured());
    }

    public function testApiKeyEnDefaultModel(): void
    {
        $this->assertSame('', Llm::apiKey());
        $this->env(['OCR_VISION_KEY' => 'ocr', 'OCR_VISION_PROVIDER' => 'anthropic', 'LLM_PROVIDER' => 'anthropic']);
        $this->assertSame('ocr', Llm::apiKey(), 'dezelfde leverancier: de OCR-sleutel telt mee');
        $this->env(['LLM_KEY' => 'eigen']);
        $this->assertSame('eigen', Llm::apiKey(), 'LLM_KEY wint');
        $this->env(['LLM_PROVIDER' => 'openai', 'LLM_KEY' => '']);
        $this->assertSame('', Llm::apiKey(), 'andere leverancier dan de OCR-sleutel: geen sleutel');
        $this->assertSame('gpt-4o-mini', Llm::defaultModel());
        $this->env(['LLM_PROVIDER' => 'anthropic']);
        $this->assertSame('claude-haiku-4-5', Llm::defaultModel());
        $this->env(['LLM_PROVIDER' => 'ollama']);
        $this->assertSame('', Llm::defaultModel());
    }

    public function testIsConfigured(): void
    {
        $this->assertFalse(Llm::isConfigured());
        $this->env(['LLM_URL' => 'http://localhost:11434']);
        $this->assertTrue(Llm::isConfigured(), 'Ollama: een URL volstaat');
        $this->env(['LLM_PROVIDER' => 'openai', 'LLM_URL' => 'http://192.168.1.5:1234']);
        $this->assertTrue(Llm::isConfigured(), 'OpenAI-compat op een lokaal netwerk: geen sleutel nodig');
        $this->env(['LLM_URL' => 'http://172.20.0.1:1234']);
        $this->assertTrue(Llm::isConfigured(), '172.16/12 is privé');
        $this->env(['LLM_URL' => 'http://172.32.0.1:1234']);
        $this->assertFalse(Llm::isConfigured(), '172.32 is publiek: een sleutel is nodig');
        $this->env(['LLM_PROVIDER' => 'anthropic', 'LLM_URL' => '']);
        $this->assertFalse(Llm::isConfigured(), 'gehost zonder sleutel');
        $this->env(['LLM_KEY' => 'x']);
        $this->assertTrue(Llm::isConfigured());
    }

    public function testParamSizeToBillions(): void
    {
        foreach (['8B' => 8.0, '70b' => 70.0, '1.5B' => 1.5, '0.5B' => 0.5, '405B' => 405.0, '500M' => 0.5, '2000K' => 0.002, ' 7 B ' => 7.0, '' => 0.0, 'groot' => 0.0, '8' => 8.0] as $in => $uit) {
            $this->assertSame($uit, Llm::paramSizeToBillions((string) $in), "'" . $in . "'");
        }
    }

    public function testPickBestModelKiestDeGrootsteEnBijGelijkeGrootteDeZwaarste(): void
    {
        $this->assertNull(Llm::pickBestModel([]));
        $this->assertSame('groot', Llm::pickBestModel([
            ['name' => 'klein', 'parameter_billions' => 1.0, 'size' => 9],
            ['name' => 'groot', 'parameter_billions' => 70.0, 'size' => 1],
        ]));
        $this->assertSame('zwaar', Llm::pickBestModel([
            ['name' => 'licht', 'parameter_billions' => 8.0, 'size' => 100],
            ['name' => 'zwaar', 'parameter_billions' => 8.0, 'size' => 900],
        ]));
    }

    public function testStripWrapping(): void
    {
        $gevallen = [
            "```json\n{\"a\":1,\"b\":2}\n```" => '{"a":1,"b":2}',
            "```\ntekst\n```" => 'tekst',
            '{"antwoord":"hallo"}' => 'hallo',
            '{"answer":"hi"}' => 'hi',
            '{"text":" spaties "}' => 'spaties',
            '{"antwoord":"x","extra":1}' => '{"antwoord":"x","extra":1}',
            '{"onbekend":"x"}' => '{"onbekend":"x"}',
            '{"antwoord":5}' => '{"antwoord":5}',
            '  gewone tekst  ' => 'gewone tekst',
            '' => '',
            '{kapot' => '{kapot',
        ];
        foreach ($gevallen as $in => $uit) {
            $this->assertSame($uit, Llm::stripWrapping((string) $in), (string) $in);
            $this->assertSame($uit, Llm::stripWrapping(Llm::stripWrapping((string) $in)), 'idempotent: ' . $in);
        }
    }

    public function testIsConnectionFailure(): void
    {
        $this->assertFalse(Llm::isConnectionFailure(''));
        foreach (['curl error: Failed to connect to localhost port 11434', 'Connection refused', 'Operation timed out after 90001 ms', "Couldn't resolve host: x", 'Could not resolve host: x', 'HTTP 0 curl error: iets', 'No route to host', 'Connection reset by peer'] as $m) {
            $this->assertTrue(Llm::isConnectionFailure($m), $m);
        }
        foreach (['HTTP 500 serverfout', 'HTTP 404 model not found', 'anthropic: overloaded'] as $m) {
            $this->assertFalse(Llm::isConnectionFailure($m), $m);
        }
    }

    public function testAnthropicFallbackKeyNegeertDeActieveProvider(): void
    {
        $this->assertSame('', Llm::anthropicFallbackKey());
        $this->env(['OCR_VISION_KEY' => 'ocr', 'OCR_VISION_PROVIDER' => 'anthropic']);
        $this->assertSame('ocr', Llm::anthropicFallbackKey());
        $this->env(['OCR_VISION_PROVIDER' => 'openai']);
        $this->assertSame('', Llm::anthropicFallbackKey(), 'een OpenAI-sleutel is geen Anthropic-sleutel');
        $this->env(['LLM_KEY' => 'eigen']);
        $this->assertSame('eigen', Llm::anthropicFallbackKey());
    }

    public function testResolveModelVoorGehosteProviders(): void
    {
        $this->env(['LLM_PROVIDER' => 'anthropic']);
        $this->assertSame('claude-haiku-4-5', Llm::resolveModel($reden));
        $this->assertStringContainsString('provider default', (string) $reden);
        $this->env(['LLM_MODEL' => 'eigen-model']);
        $this->assertSame('eigen-model', Llm::resolveModel($reden));
        $this->assertSame('env LLM_MODEL', $reden);
    }

    public function testGenerateZonderModelEnZonderSleutelMeldtDatNetjes(): void
    {
        $r = Llm::generate('sys', 'tekst');
        $this->assertFalse($r['ok']);
        $this->assertSame('no model configured', $r['error']);
        $this->assertSame('ollama', $r['diag']['provider']);
    }

    public function testVisionZonderConfiguratieOfAfbeeldingenIsNull(): void
    {
        $this->assertNull(Llm::vision('s', 'u', ['/bestaat/niet.jpg']), 'niet geconfigureerd');
        $this->env(['LLM_URL' => 'http://127.0.0.1:1']);
        $this->assertNull(Llm::vision('s', 'u', []), 'geen afbeeldingen');
        $this->assertNull(Llm::vision('s', 'u', ['/bestaat/niet.jpg']), 'een onleesbaar bestand telt niet mee');
    }

    public function testVisionModelValtTerugOpHetGewoneModel(): void
    {
        $this->env(['LLM_PROVIDER' => 'openai']);
        $this->assertSame('gpt-4o-mini', Llm::visionModel());
        $this->env(['LLM_VISION_MODEL' => 'zicht']);
        $this->assertSame('zicht', Llm::visionModel());
    }

    // ---------------------------------------------------------------- Ollama tegen een echte server

    private function ollama(string $prefix = '/ollama'): void
    {
        $this->env(['LLM_URL' => $this->server()->url($prefix)]);
    }

    public function testInstalledModelsLeestEnRangschikt(): void
    {
        $this->ollama();
        $m = Llm::installedModels();
        $this->assertSame(3, count($m), 'de losse tekst "rommel" in de lijst valt weg');
        $this->assertSame('klein:1b', $m[0]['name']);
        $this->assertSame(1.0, $m[0]['parameter_billions']);
        $this->assertSame('Q4_K_M', $m[1]['quantization']);
        $this->assertSame(0.0, $m[2]['parameter_billions'], 'zonder details: onbekend, laatst');
        $this->assertSame('groot:70b', Llm::pickBestModel($m));
    }

    public function testInstalledModelsIsGecachetEnFoutenGevenNull(): void
    {
        $this->ollama();
        Llm::installedModels();
        Llm::installedModels();
        $this->assertSame(1, count($this->server()->requests()), 'de tweede aanroep komt uit de cache');
        foreach (['/ollama-stuk', '/ollama-kapot'] as $prefix) {
            $this->ollama($prefix);
            $this->assertNull(Llm::installedModels(), $prefix);
        }
        $this->env(['LLM_URL' => 'http://127.0.0.1:' . LocalHttpServer::freePort()]);
        $this->assertNull(Llm::installedModels(), 'niet bereikbaar');
    }

    public function testResolveModelKiestVoorOllamaDeGrootsteOfHetGevraagdeModel(): void
    {
        $this->ollama();
        $this->assertSame('groot:70b', Llm::resolveModel($reden));
        $this->assertSame('auto-picked largest installed model', $reden);
        $this->env(['LLM_URL' => $this->server()->url('/ollama'), 'LLM_MODEL' => 'klein:1b']);
        $this->assertSame('klein:1b', Llm::resolveModel($reden));
        $this->assertSame('env LLM_MODEL is installed', $reden);
        $this->env(['LLM_URL' => $this->server()->url('/ollama'), 'LLM_MODEL' => 'bestaat-niet']);
        $this->assertSame('groot:70b', Llm::resolveModel($reden));
        $this->assertStringContainsString('not installed', (string) $reden);
        $this->env(['LLM_URL' => $this->server()->url('/ollama-leeg'), 'LLM_MODEL' => '']);
        $this->assertNull(Llm::resolveModel($reden));
        $this->assertStringContainsString('no models installed', (string) $reden);
        $this->env(['LLM_URL' => $this->server()->url('/ollama-leeg'), 'LLM_MODEL' => 'x:1b']);
        $this->assertSame('x:1b', Llm::resolveModel($reden));
        $this->env(['LLM_URL' => $this->server()->url('/ollama-stuk'), 'LLM_MODEL' => 'y:1b']);
        $this->assertSame('y:1b', Llm::resolveModel($reden));
        $this->assertStringContainsString('unreachable', (string) $reden);
        $this->env(['LLM_URL' => $this->server()->url('/ollama-stuk'), 'LLM_MODEL' => '']);
        $this->assertNull(Llm::resolveModel($reden));
    }

    public function testGenerateOllamaSuccesEnDiagnostiek(): void
    {
        $this->ollama();
        $r = Llm::generate('SYSTEEM', 'vraag-tekst', null, 256);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame('groot:70b', $r['model']);
        $this->assertSame(12, $r['diag']['eval_count']);
        $this->assertSame(3, $r['diag']['eval_duration_ms']);
        $this->assertSame('stop', $r['diag']['done_reason']);
        $sent = json_decode($this->server()->lastRequest()['body'], true);
        $this->assertSame(256, $sent['options']['num_predict']);
        $this->assertSame(false, $sent['stream']);
        $this->assertStringContainsString("SYSTEEM\n\nvraag-tekst", $sent['prompt']);
        $this->assertTrue(!isset($sent['format']), 'zonder schema geen format');
    }

    public function testGenerateOllamaStuurHetJsonSchemaMee(): void
    {
        $this->ollama();
        $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]];
        Llm::generate('s', 'u', $schema, 64, 'eigen:1b');
        $sent = json_decode($this->server()->lastRequest()['body'], true);
        $this->assertSame($schema, $sent['format']);
        $this->assertSame('eigen:1b', $sent['model'], 'modelOverride wint van de keuze');
    }

    public function testGenerateOllamaFoutenEnAfkapping(): void
    {
        $this->ollama();
        $r = Llm::generate('s', 'SCENARIO-500', null, 64, 'm');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('HTTP 500', $r['error']);
        $this->assertStringContainsString('serverfout met details', $r['error']);

        $r = Llm::generate('s', 'SCENARIO-KAPOT', null, 64, 'm');
        $this->assertFalse($r['ok'], 'geen JSON: geen tekst');
        $this->assertSame('', $r['text']);

        $r = Llm::generate('s', 'SCENARIO-LANG', null, 64, 'm');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('truncated: hit num_predict=64', $r['error']);
        $this->assertSame('{"half":', $r['text'], 'de afgekapte tekst blijft beschikbaar');

        $r = Llm::generate('s', 'SCENARIO-LEEG', null, 64, 'm');
        $this->assertFalse($r['ok'], 'een leeg antwoord is geen succes');
    }

    public function testHetLabelVoorDeGebruikerstekstKomtBijOllamaAan(): void
    {
        // generate() kreeg altijd een $userLabel, maar de provider-functies gebruikten een niet-bestaande variabele: het label ging verloren
        $this->ollama();
        Llm::generate('s', 'de tekst', null, 64, 'm', '--- RECEPT ---');
        $sent = json_decode($this->server()->lastRequest()['body'], true);
        $this->assertStringContainsString("--- RECEPT ---\nde tekst", $sent['prompt']);
        Llm::generate('s', 'zonder label', null, 64, 'm', '   ');
        $sent = json_decode($this->server()->lastRequest()['body'], true);
        $this->assertStringContainsString("\n\nzonder label", $sent['prompt']);
        $this->assertStringNotContainsString('---', $sent['prompt'], 'een leeg label doet niets');
    }

    // ---------------------------------------------------------------- OpenAI-compatibel

    private function openai(string $sleutel = ''): void
    {
        $this->env(['LLM_PROVIDER' => 'openai', 'LLM_URL' => $this->server()->url(), 'LLM_MODEL' => 'lokaal-model'] + ($sleutel !== '' ? ['LLM_KEY' => $sleutel] : []));
    }

    public function testGenerateOpenAiSuccesEnLokaalZonderSleutel(): void
    {
        $this->openai();
        $r = Llm::generate('SYS', 'gebruiker', null, 200, null, 'LABEL');
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame("openai: LABEL\ngebruiker", $r['text'], 'het label staat voor de tekst');
        $this->assertSame(3, $r['diag']['prompt_tokens']);
        $last = $this->server()->lastRequest();
        $this->assertSame('/v1/chat/completions', $last['uri']);
        $this->assertSame('Bearer lm-studio', $last['headers']['authorization'], 'lokaal zonder sleutel: een plaatsvervanger');
        $sent = json_decode($last['body'], true);
        $this->assertSame('lokaal-model', $sent['model']);
        $this->assertSame(200, $sent['max_tokens']);
        $this->assertSame(['type' => 'json_object'], $sent['response_format']);
    }

    public function testGenerateOpenAiMetSleutelStuurtDieMeeEnLektHemNiet(): void
    {
        $this->openai('sk-GEHEIM-12345');
        $r = Llm::generate('s', 'SCENARIO-401', null, 64);
        $this->assertSame('Bearer sk-GEHEIM-12345', $this->server()->lastRequest()['headers']['authorization']);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('HTTP 401', $r['error']);
        $this->assertStringNotContainsString('GEHEIM', json_encode($r), 'de sleutel zit niet in het resultaat');
        $this->assertStringNotContainsString('GEHEIM', $this->log(), 'en niet in een logregel');
    }

    public function testGenerateOpenAiFoutEnAfkapping(): void
    {
        $this->openai();
        $r = Llm::generate('s', 'SCENARIO-FOUTTEKST', null, 64);
        $this->assertFalse($r['ok']);
        $this->assertSame('openai: model not found', $r['error']);
        $r = Llm::generate('s', 'SCENARIO-LANG', null, 77);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('truncated: hit max_tokens=77', $r['error']);
        $this->assertStringContainsString('output 9 tok', $r['error']);
    }

    public function testGenerateOpenAiVoorEenPubliekeHostVraagtOmEenSleutel(): void
    {
        $this->env(['LLM_PROVIDER' => 'openai', 'LLM_MODEL' => 'm']);   // api.openai.com, geen sleutel
        $r = Llm::generate('s', 'u');
        $this->assertFalse($r['ok']);
        $this->assertSame('LLM_KEY not set', $r['error']);
    }

    // ---------------------------------------------------------------- Anthropic en de terugval

    private function anthropic(string $sleutel = 'ant-GEHEIM-999'): void
    {
        Llm::useAnthropicUrl($this->server()->url('/anthropic/v1/messages'));
        $this->env(['LLM_PROVIDER' => 'anthropic', 'LLM_KEY' => $sleutel]);
    }

    public function testGenerateAnthropicSuccesKoppenEnPayload(): void
    {
        $this->anthropic();
        $r = Llm::generate('SYS', 'vraag', null, 321, null, 'LBL');
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame("claude: LBL\nvraag", $r['text']);
        $this->assertSame('claude-haiku-4-5', $r['model']);
        $this->assertSame(6, $r['diag']['output_tokens']);
        $last = $this->server()->lastRequest();
        $this->assertSame('ant-GEHEIM-999', $last['headers']['x-api-key']);
        $this->assertSame('2023-06-01', $last['headers']['anthropic-version']);
        $sent = json_decode($last['body'], true);
        $this->assertSame(321, $sent['max_tokens']);
        $this->assertStringContainsString('ALLEEN als geldige JSON', $sent['system']);
        $this->assertStringContainsString('SYS', $sent['system']);
    }

    public function testGenerateAnthropicFoutAfkappingEnGeenSleutel(): void
    {
        $this->anthropic();
        $r = Llm::generate('s', 'SCENARIO-FOUT');
        $this->assertSame('anthropic: overloaded', $r['error']);
        $r = Llm::generate('s', 'SCENARIO-LANG', null, 55);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('truncated: hit max_tokens=55 ceiling (output 11 tok)', $r['error']);
        $this->assertStringNotContainsString('GEHEIM', $this->log());

        $this->env(['LLM_PROVIDER' => 'anthropic', 'LLM_KEY' => '']);
        $r = Llm::generate('s', 'u');
        $this->assertSame('LLM_KEY (or OCR_VISION_KEY) not set', $r['error']);
    }

    public function testDeLokaleServerFaaltEnDeAnthropicTerugvalSpringtIn(): void
    {
        Llm::useAnthropicUrl($this->server()->url('/anthropic/v1/messages'));
        $dood = 'http://127.0.0.1:' . LocalHttpServer::freePort();
        $this->env(['LLM_URL' => $dood, 'LLM_MODEL' => 'lokaal:8b', 'LLM_KEY' => 'ant-GEHEIM-999', 'LLM_FALLBACK_MODEL' => 'claude-test']);
        $r = Llm::generate('s', 'hulp', null, 64, null, 'LBL');
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame("claude: LBL\nhulp", $r['text'], 'Claude beantwoordt, met het label');
        $this->assertSame('ollama', $r['diag']['fallback_from']);
        $this->assertStringContainsString('HTTP 0', $r['diag']['fallback_reason']);
        $this->assertSame('claude-test', json_decode($this->server()->lastRequest()['body'], true)['model']);
        $this->assertStringContainsString('falling back to Anthropic', $this->log());
        $this->assertStringNotContainsString('GEHEIM', $this->log(), 'de terugval logt de reden, nooit de sleutel');
    }

    public function testEenLogischeFoutVanOllamaTriggertOokDeTerugval(): void
    {
        $this->server();
        Llm::useAnthropicUrl($this->srv->url('/anthropic/v1/messages'));
        $this->env(['LLM_URL' => $this->srv->url('/ollama'), 'LLM_KEY' => 'k', 'LLM_FALLBACK_MODEL' => 'cl']);
        $r = Llm::generate('s', 'SCENARIO-500', null, 64, 'm');
        $this->assertTrue($r['ok'], 'ook een 500 van de lokale server: Claude neemt het over');
        $this->assertSame('ollama', $r['diag']['fallback_from']);
    }

    public function testZonderTerugvalSleutelBlijftDeFoutStaan(): void
    {
        $this->requireExtensions('curl');
        $this->env(['LLM_URL' => 'http://127.0.0.1:' . LocalHttpServer::freePort(), 'LLM_MODEL' => 'm']);
        $r = Llm::generate('s', 'u');
        $this->assertFalse($r['ok']);
        $this->assertTrue(Llm::isConnectionFailure($r['error']), $r['error']);
        $this->assertTrue(!isset($r['diag']['fallback_from']));
    }

    // ---------------------------------------------------------------- visie

    private function afbeelding(): string
    {
        $pad = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_llm_' . bin2hex(random_bytes(3)) . '.jpg';
        file_put_contents($pad, "\xFF\xD8\xFF\xE0test");
        $this->tmp[] = $pad;
        return $pad;
    }

    public function testVisionOllama(): void
    {
        $this->ollama();
        $a = $this->afbeelding();
        $this->assertSame('zie een kat (2 afbeelding)', Llm::vision('s', 'wat zie je', [$a, $a, '/bestaat/niet.jpg']), 'het ontbrekende bestand telt niet mee');
        $sent = json_decode($this->server()->lastRequest()['body'], true);
        $this->assertSame('/ollama/api/chat', $this->server()->lastRequest()['uri']);
        $this->assertSame('llava', $sent['model'], 'zonder visiemodel: llava');
        $this->assertSame(base64_encode("\xFF\xD8\xFF\xE0test"), $sent['messages'][1]['images'][0]);
    }

    public function testVisionOpenAiEnAnthropic(): void
    {
        $this->openai('sleutel');
        $a = $this->afbeelding();
        $this->assertNotNull(Llm::vision('s', 'u', [$a]), 'OpenAI-formaat: een antwoord');
        $sent = json_decode($this->server()->lastRequest()['body'], true);
        $this->assertSame('image_url', $sent['messages'][1]['content'][1]['type']);
        $this->assertStringContainsString('data:image/jpeg;base64,', $sent['messages'][1]['content'][1]['image_url']['url']);

        $this->anthropic('ant-sleutel');
        $r = Llm::vision('s', 'u', [$a]);
        $this->assertNotNull($r, 'Anthropic geeft content[0].text terug');
        $this->assertStringContainsString('"type":"image"', (string) $r, 'de afbeelding gaat als base64-blok mee');
        $last = $this->server()->lastRequest();
        $this->assertSame('ant-sleutel', $last['headers']['x-api-key']);
    }

    public function testVisionZonderSleutelBijGehosteProviderIsNull(): void
    {
        $this->env(['LLM_PROVIDER' => 'openai', 'LLM_URL' => 'http://127.0.0.1:1']);
        $this->assertNull(Llm::vision('s', 'u', [$this->afbeelding()]), 'LLM_KEY ontbreekt');
    }

    public function testVisionMetEenFoutAntwoordIsNull(): void
    {
        $this->env(['LLM_URL' => $this->server()->url('/ollama-stuk')]);   // /ollama-stuk/api/chat bestaat niet: 404
        $this->assertNull(Llm::vision('s', 'u', [$this->afbeelding()]));
    }
}
