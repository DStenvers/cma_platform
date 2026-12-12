<?php
/**
 * LLM management — detects local LLM engines reachable from the server,
 * lists installed models, and shows install hints when nothing is found.
 *
 * Engines probed (default ports):
 *   - Ollama                       http://localhost:11434
 *   - LM Studio                    http://localhost:1234
 *   - llama.cpp server             http://localhost:8080
 *   - text-generation-webui (ooba) http://localhost:5000
 *
 * Access: admins + developers.
 */

use App\Library\Response;
use App\Library\Server;
use Cma\SecurityHelper;
use Cma\ToolbarHelper;

require_once __DIR__ . '/../bootstrap.inc';

if (!SecurityHelper::isAdmin()) {
    if (defined('CMA_NOMENU_MODE') && CMA_NOMENU_MODE) {
        echo '<lib-message type="error">Geen toegang</lib-message>';
        exit;
    }
    header('Location: ../login.php');
    exit;
}

// =========================================================================
// Recommended model — index 0 from the shared curated list. The install
// steps below interpolate these values into their `code` blocks so when
// llm_suggested_models.php changes (new SOTA release), this page follows
// without touching strings everywhere.
//   - $recGGUF       e.g. "$recGGUF"
//   - $recLlmModel   strip the quant suffix + .gguf → bare model id used
//                    in the .env LLM_MODEL value
//   - $recOllamaTag  the curated entry's ollama_tag override, or a sane
//                    fallback when the row predates that field
//   - $recLabel      human-readable label for hints in the body text
// =========================================================================
$llmSuggested = require __DIR__ . '/../data/llm_suggested_models.php';
$recPick      = is_array($llmSuggested) && isset($llmSuggested[0]) ? $llmSuggested[0] : [];
$recGGUF      = (string)($recPick['name']  ?? 'model.gguf');
$recLabel     = (string)($recPick['label'] ?? 'het aanbevolen model');
$recOllamaTag = (string)($recPick['ollama_tag'] ?? 'gemma3:4b');
// Strip ".Q4_K_M" / similar quant suffix + ".gguf" to derive the bare
// model id used as the .env LLM_MODEL value. Matches the way llama.cpp
// + text-generation-webui report the loaded model over the OpenAI-compat
// /v1/models endpoint.
$recLlmModel  = (string)preg_replace('/\.[A-Z][A-Z0-9_]*\.gguf$|\.gguf$/i', '', $recGGUF) ?: 'model';
// LM Studio CLI: bartowski packages GGUF quant collections at
// <namespace>/<bare>-GGUF — derive that pattern so the `lms get …`
// command works for whichever model is at index 0.
$recLmsRepo = 'bartowski/' . $recLlmModel . '-GGUF';

// =========================================================================
// Engine registry
// =========================================================================

/**
 * Each engine: where to probe, how to extract model info, how to install.
 * `extract` receives the parsed JSON body and returns a normalised model list:
 *   [['id' => string, 'size' => ?int, 'detail' => ?string], ...]
 * or null if the response was not understood.
 */
// Per-engine setup: probe info + a numbered list of steps for each
// supported OS. The steps are ordered to reflect what an operator
// actually needs to do FIRST — Ollama installs the engine before
// pulling a model, llama.cpp / text-generation-webui need the GGUF
// model on disk BEFORE the binary can serve anything. Every engine's
// step list ends with an "auto-start" step + a ".env" step, so a
// server reboot doesn't leave the site without a working LLM.
//
// Step shape:
//   ['title' => 'Korte stap-naam', 'body' => 'Uitleg', 'code' => 'optionele command'].
// Steps without `code` render as plain paragraphs.
$engines = [
    'ollama' => [
        'name'         => 'Ollama',
        'default_url'  => 'http://localhost:11434',
        'env_var'      => 'LLM_URL', // project may already point here
        'probe_path'   => '/api/tags',
        'extract'      => function (array $j): ?array {
            if (!isset($j['models']) || !is_array($j['models'])) return null;
            $out = [];
            foreach ($j['models'] as $m) {
                $detail = [];
                if (!empty($m['details']['parameter_size'])) $detail[] = $m['details']['parameter_size'];
                if (!empty($m['details']['quantization_level'])) $detail[] = $m['details']['quantization_level'];
                if (!empty($m['details']['family'])) $detail[] = $m['details']['family'];
                $out[] = [
                    'id'     => (string)($m['name'] ?? ''),
                    'size'   => isset($m['size']) ? (int)$m['size'] : null,
                    'detail' => $detail ? implode(' · ', $detail) : null,
                ];
            }
            return $out;
        },
        'setup' => [
            'windows' => [
                ['title' => 'Installeer Ollama', 'body' => 'De installer maakt een Windows-service ("Ollama") die bij elke reboot automatisch start — geen handwerk om het draaiend te houden.', 'code' => 'winget install Ollama.Ollama'],
                ['title' => 'Haal een model op',  'body' => 'Eenmalig — Ollama beheert zijn eigen modelopslag. Daarna start het direct.', 'code' => "ollama pull $recOllamaTag"],
                ['title' => 'Controleer het automatisch starten', 'body' => 'services.msc → Ollama → Opstarttype moet "Automatisch" zijn. Standaard zo door het installatieprogramma ingesteld; controleer na een Windows-update.'],
                ['title' => 'Configureer .env',  'body' => 'Voeg toe aan .env.production op de site:', 'code' => "LLM_URL=http://localhost:11434/api/generate\nLLM_MODEL=$recOllamaTag"],
            ],
            'linux' => [
                ['title' => 'Installeer Ollama', 'body' => 'Het installatieprogramma maakt een systemd-unit aan en zet hem direct aan — automatisch starten na een herstart is dus al geregeld.', 'code' => 'curl -fsSL https://ollama.com/install.sh | sh'],
                ['title' => 'Haal een model op',  'body' => 'Eenmalig.', 'code' => "ollama pull $recOllamaTag"],
                ['title' => 'Controleer het automatisch starten', 'body' => 'systemctl status ollama moet "enabled" tonen.', 'code' => 'systemctl status ollama'],
                ['title' => 'Configureer .env',  'body' => 'Voeg toe aan .env.production:', 'code' => "LLM_URL=http://localhost:11434/api/generate\nLLM_MODEL=$recOllamaTag"],
            ],
            'darwin' => [
                ['title' => 'Installeer Ollama', 'body' => 'Via brew of het installatieprogramma van de site.', 'code' => 'brew install ollama'],
                ['title' => 'Automatisch starten aanzetten', 'body' => 'Zonder dit moet je Ollama na elke aanmelding zelf opstarten.', 'code' => 'brew services start ollama'],
                ['title' => 'Haal een model op',  'body' => '', 'code' => "ollama pull $recOllamaTag"],
                ['title' => 'Configureer .env',  'body' => 'Voeg toe aan .env.production:', 'code' => "LLM_URL=http://localhost:11434/api/generate\nLLM_MODEL=$recOllamaTag"],
            ],
        ],
        'docs'        => 'https://ollama.com',
    ],
    'lmstudio' => [
        'name'         => 'LM Studio',
        'default_url'  => 'http://localhost:1234',
        'env_var'      => null,
        'probe_path'   => '/v1/models',
        'extract'      => function (array $j): ?array {
            if (!isset($j['data']) || !is_array($j['data'])) return null;
            $out = [];
            foreach ($j['data'] as $m) {
                $out[] = ['id' => (string)($m['id'] ?? ''), 'size' => null, 'detail' => $m['owned_by'] ?? null];
            }
            return $out;
        },
        'setup' => [
            'windows' => [
                ['title' => 'Installeer LM Studio', 'body' => 'Download het Windows-installatieprogramma van https://lmstudio.ai/. Een programma met een venster — geen aparte opdrachtregel nodig.'],
                ['title' => 'Download een model',   'body' => 'In de app: tabblad "Discover" → zoek bijvoorbeeld "gemma 4 E4B-it gguf" → klik op Download. De modellen komen in %USERPROFILE%\\.lmstudio\\models.'],
                ['title' => 'Start de lokale server', 'body' => 'Tabblad "Local Server" → kies het gedownloade model → "Start Server" (poort 1234). Vink "Start server when LM Studio starts" aan, zodat hij na een herstart van de app meteen draait.'],
                ['title' => 'Automatisch starten na een Windows-herstart', 'body' => 'Settings → "Run LM Studio at Windows login" aanvinken. Zonder dit start LM Studio niet na een herstart van de server en is de LLM-koppeling offline.'],
                ['title' => 'Configureer .env', 'body' => 'LLM_MODEL is de id zoals die in LM Studio staat. Voorbeeld:', 'code' => "LLM_URL=http://localhost:1234/v1\nLLM_MODEL=$recLlmModel"],
            ],
            'linux' => [
                ['title' => 'Installeer LM Studio', 'body' => 'Download het AppImage-bestand van https://lmstudio.ai/ en maak het uitvoerbaar.'],
                ['title' => 'Download een model',   'body' => 'In de app via Discover, of met de opdrachtregel:', 'code' => "lms get $recLmsRepo"],
                ['title' => 'Start de server',      'body' => 'Eenmalig handmatig, om te testen:', 'code' => 'lms server start --port 1234'],
                ['title' => 'Automatisch starten als gebruikersservice', 'body' => 'Maak ~/.config/systemd/user/lmstudio.service aan met:', 'code' => "[Unit]\nDescription=LM Studio API\n[Service]\nExecStart=/pad/naar/lms server start --port 1234\nRestart=always\n[Install]\nWantedBy=default.target"],
                ['title' => 'Zet aan en start', 'body' => '', 'code' => "systemctl --user enable --now lmstudio\nloginctl enable-linger \$USER  # ook draaien zonder ingelogde sessie"],
                ['title' => 'Configureer .env', 'body' => '', 'code' => "LLM_URL=http://localhost:1234/v1\nLLM_MODEL=$recLlmModel"],
            ],
            'darwin' => [
                ['title' => 'Installeer LM Studio', 'body' => '', 'code' => 'brew install --cask lm-studio'],
                ['title' => 'Download een model en start de server', 'body' => 'In de app: Discover → Download → Local Server → Start.'],
                ['title' => 'Automatisch starten na aanmelden', 'body' => 'Systeeminstellingen → Algemeen → Inloggen → LM Studio toevoegen. (En in LM Studio: "Start server when LM Studio starts".)'],
                ['title' => 'Configureer .env', 'body' => '', 'code' => "LLM_URL=http://localhost:1234/v1\nLLM_MODEL=$recLlmModel"],
            ],
        ],
        'docs'        => 'https://lmstudio.ai/',
    ],
    'llamacpp' => [
        'name'         => 'llama.cpp server',
        'default_url'  => 'http://localhost:8080',
        'env_var'      => null,
        'probe_path'   => '/v1/models',
        'extract'      => function (array $j): ?array {
            if (!isset($j['data']) || !is_array($j['data'])) return null;
            $out = [];
            foreach ($j['data'] as $m) $out[] = ['id' => (string)($m['id'] ?? ''), 'size' => null, 'detail' => null];
            return $out;
        },
        'setup' => [
            'windows' => [
                ['title' => 'Download eerst een GGUF-model', 'body' => 'llama.cpp draait niet zonder model. Kies een geselecteerd GGUF-model van bartowski op Hugging Face (zie de lijst met aanbevolen modellen in de Ollama-kaart hierboven voor de actuele keuzes), of gebruik een eigen Hugging Face-adres. Standaard opslag: C:\\llama\\models.'],
                ['title' => 'Download llama-server', 'body' => 'Download een release van https://github.com/ggerganov/llama.cpp/releases (bijvoorbeeld llama-bXXXX-bin-win-cpu-x64.zip voor alleen de processor, of -cuda-… bij een NVIDIA-videokaart) en pak het zipbestand uit naar C:\\llama\\. llama-server.exe en de DLL\'s komen direct in die map, niet in een bin/-submap.'],
                ['title' => 'Test handmatig', 'body' => 'Controleer eerst of het werkt:', 'code' => "C:\\llama\\llama-server.exe -m C:\\llama\\models\\$recGGUF --port 8080"],
                ['title' => 'Automatisch starten via de Taakplanner', 'body' => 'Geen extra installatie nodig, en <code>schtasks</code> zit in elke Windows-versie — anders dan de PowerShell-cmdlets <code>New-ScheduledTask*</code>, die pas vanaf Server 2012 bestaan en op oudere servers afketsen op <code>Register-ScheduledTask : The parameter is incorrect</code>. Draai het als SYSTEM, zodat het ook werkt zonder ingelogde gebruiker. Opdrachtprompt of PowerShell als beheerder:', 'code' => "schtasks /Create /TN \"LlamaServer\" /SC ONSTART /RU \"SYSTEM\" /RL HIGHEST /F /TR \"C:\\llama\\llama-server.exe -m C:\\llama\\models\\$recGGUF --port 8080 --host 0.0.0.0\"\nschtasks /Run /TN \"LlamaServer\""],
                ['title' => 'Herstarten na een storing (optioneel)', 'body' => 'Dit is het enige dat <code>schtasks /Create</code> niet met een vlag kan. Zet het er handmatig bij: <span class="cma-tool__strong">Taakplanner → LlamaServer → Eigenschappen → tabblad Instellingen → "Taak opnieuw starten elke: 1 minuut, tot 5 keer"</span>. Wie het scriptbaar wil: exporteer de taak naar XML, zet <code>&lt;RestartOnFailure&gt;</code> erin en importeer terug — dat werkt ook op oudere servers.', 'code' => "schtasks /Query  /TN \"LlamaServer\" /XML > llamaserver.xml\nschtasks /Create /TN \"LlamaServer\" /XML llamaserver.xml /RU \"SYSTEM\" /F"],
                ['title' => 'Status / stoppen / verwijderen', 'body' => 'Het verschijnt niet in services.msc — gebruik de Taakplanner (Task Scheduler) of:', 'code' => "schtasks /Query  /TN \"LlamaServer\" /V /FO LIST\nschtasks /End    /TN \"LlamaServer\"\nschtasks /Delete /TN \"LlamaServer\" /F"],
                ['title' => 'Configureer .env', 'body' => '', 'code' => "LLM_URL=http://localhost:8080/v1\nLLM_MODEL=$recLlmModel"],
            ],
            'linux' => [
                ['title' => 'Download een GGUF-model', 'body' => 'Haal het met curl rechtstreeks van Hugging Face (zie de Ollama-kaart hierboven voor aanbevolen modellen). Standaard opslag: ~/llama-models.'],
                ['title' => 'Bouw llama.cpp of download het', 'body' => '', 'code' => "git clone https://github.com/ggerganov/llama.cpp\ncd llama.cpp && make -j"],
                ['title' => 'Test handmatig', 'body' => '', 'code' => "./llama-server -m ~/llama-models/$recGGUF --port 8080"],
                ['title' => 'Systemd-unit voor automatisch starten', 'body' => 'Maak /etc/systemd/system/llama-server.service aan:', 'code' => "[Unit]\nDescription=llama.cpp OpenAI-compat server\nAfter=network.target\n[Service]\nExecStart=/opt/llama.cpp/llama-server -m /opt/models/$recGGUF --port 8080\nRestart=always\nUser=llama\n[Install]\nWantedBy=multi-user.target"],
                ['title' => 'Zet aan en start', 'body' => '', 'code' => 'sudo systemctl enable --now llama-server'],
                ['title' => 'Configureer .env', 'body' => '', 'code' => "LLM_URL=http://localhost:8080/v1\nLLM_MODEL=$recLlmModel"],
            ],
            'darwin' => [
                ['title' => 'Download een GGUF-model', 'body' => 'Kies een geselecteerd GGUF-model van Hugging Face (zie de Ollama-kaart hierboven), of haal het met brew of curl.'],
                ['title' => 'Installeer llama.cpp', 'body' => '', 'code' => 'brew install llama.cpp'],
                ['title' => 'Test handmatig', 'body' => '', 'code' => "llama-server -m ~/llama-models/$recGGUF --port 8080"],
                ['title' => 'Automatisch starten', 'body' => 'llama.cpp heeft geen eigen servicebeschrijving voor brew; start het via een launchd-plist.'],
                ['title' => 'Configureer .env', 'body' => '', 'code' => "LLM_URL=http://localhost:8080/v1\nLLM_MODEL=$recLlmModel"],
            ],
        ],
        'docs'        => 'https://github.com/ggerganov/llama.cpp',
    ],
    // text-generation-webui (oobabooga) is parked in source so the
    // 4-card grid (Ollama, LM Studio, llama.cpp, Anthropic-fallback)
    // renders evenly. Uncomment to reinstate; setup steps + probe path
    // are kept verbatim. Embedded "$recLmsRepo / $recLlmModel" tokens
    // resolve correctly when the entry is re-enabled — block comments
    // don't process content, so the strings just sit dormant.
    /*
    'textgen' => [
        'name'         => 'text-generation-webui (oobabooga)',
        'default_url'  => 'http://localhost:5000',
        'env_var'      => null,
        'probe_path'   => '/v1/models',
        'extract'      => function (array $j): ?array {
            if (!isset($j['data']) || !is_array($j['data'])) return null;
            $out = [];
            foreach ($j['data'] as $m) $out[] = ['id' => (string)($m['id'] ?? ''), 'size' => null, 'detail' => null];
            return $out;
        },
        'setup' => [
            'windows' => [
                ['title' => 'Download een GGUF-model (optioneel — kan ook in de webinterface)', 'body' => 'Rechtstreeks via Hugging Face, of later in de webinterface via het tabblad Model.'],
                ['title' => 'Kopieer de code en voer de eerste installatie uit', 'body' => 'start_windows.bat voert eenmalig de installatie uit (Python-omgeving en afhankelijkheden).', 'code' => "git clone https://github.com/oobabooga/text-generation-webui\ncd text-generation-webui\nstart_windows.bat"],
                ['title' => 'Zet de API aan', 'body' => 'Bewerk CMD_FLAGS.txt en voeg toe:', 'code' => '--api --api-port 5000 --listen'],
                ['title' => 'Automatisch starten via de Taakplanner', 'body' => 'Zit in Windows, geen extra installatie nodig. <code>schtasks</code> werkt op elke versie; de <code>New-ScheduledTask*</code>-cmdlets bestaan pas vanaf Server 2012. Opdrachtprompt of PowerShell als beheerder:', 'code' => "schtasks /Create /TN \"TextGenWebui\" /SC ONSTART /RU \"SYSTEM\" /RL HIGHEST /F /TR \"C:\\pad\\text-generation-webui\\start_windows.bat\"\nschtasks /Run /TN \"TextGenWebui\""],
                ['title' => 'Status / verwijderen', 'body' => '', 'code' => "schtasks /Query  /TN \"TextGenWebui\" /V /FO LIST\nschtasks /Delete /TN \"TextGenWebui\" /F"],
                ['title' => 'Configureer .env', 'body' => '', 'code' => "LLM_URL=http://localhost:5000/v1\nLLM_MODEL=$recLlmModel"],
            ],
            'linux' => [
                ['title' => 'Download een GGUF-model', 'body' => 'Rechtstreeks via Hugging Face, of in de webinterface.'],
                ['title' => 'Kopieer de code en voer de eerste installatie uit', 'body' => '', 'code' => "git clone https://github.com/oobabooga/text-generation-webui\ncd text-generation-webui\n./start_linux.sh"],
                ['title' => 'Zet de API aan', 'body' => 'Bewerk CMD_FLAGS.txt:', 'code' => '--api --api-port 5000 --listen'],
                ['title' => 'Systemd-unit', 'body' => 'Maak /etc/systemd/system/textgen-webui.service aan:', 'code' => "[Unit]\nDescription=text-generation-webui API\nAfter=network.target\n[Service]\nWorkingDirectory=/opt/text-generation-webui\nExecStart=/opt/text-generation-webui/start_linux.sh\nRestart=always\nUser=textgen\n[Install]\nWantedBy=multi-user.target"],
                ['title' => 'Zet aan en start', 'body' => '', 'code' => 'sudo systemctl enable --now textgen-webui'],
                ['title' => 'Configureer .env', 'body' => '', 'code' => "LLM_URL=http://localhost:5000/v1\nLLM_MODEL=$recLlmModel"],
            ],
            'darwin' => [
                ['title' => 'Download een GGUF-model', 'body' => 'Rechtstreeks via Hugging Face, of in de webinterface.'],
                ['title' => 'Kopieer de code en voer de eerste installatie uit', 'body' => '', 'code' => "git clone https://github.com/oobabooga/text-generation-webui\ncd text-generation-webui\n./start_macos.sh"],
                ['title' => 'Zet de API aan', 'body' => 'Bewerk CMD_FLAGS.txt:', 'code' => '--api --api-port 5000 --listen'],
                ['title' => 'Automatisch starten na aanmelden via launchd', 'body' => 'Maak ~/Library/LaunchAgents/com.oobabooga.textgen.plist aan met ProgramArguments die naar start_macos.sh wijst en RunAtLoad=true.'],
                ['title' => 'Configureer .env', 'body' => '', 'code' => "LLM_URL=http://localhost:5000/v1\nLLM_MODEL=$recLlmModel"],
            ],
        ],
        'docs'        => 'https://github.com/oobabooga/text-generation-webui',
    ],
    */
    // Backup route — used by App\Llm::generate() when the configured
    // local Ollama can't be reached. Probed against api.anthropic.com
    // with the resolved key (LLM_KEY > OCR_VISION_KEY) so the operator
    // sees whether the fallback would actually work, side by side with
    // the local engines.
    'anthropic_fallback' => [
        'name'         => 'Anthropic Claude (fallback)',
        'default_url'  => 'https://api.anthropic.com',
        'env_var'      => null,
        'probe_path'   => '/v1/models',
        'probe_kind'   => 'anthropic',
        'extract'      => function (array $j): ?array {
            if (!isset($j['data']) || !is_array($j['data'])) return null;
            $out = [];
            foreach ($j['data'] as $m) {
                $name = (string)($m['display_name'] ?? $m['id'] ?? '');
                if ($name === '') continue;
                $out[] = [
                    'id'     => $name,
                    'size'   => null,
                    'detail' => isset($m['created_at']) ? substr((string)$m['created_at'], 0, 10) : null,
                ];
            }
            // Anthropic returns a long list; show the 6 newest to keep
            // the card compact. Caller's "show all" is a click-through
            // to docs.
            return array_slice($out, 0, 6);
        },
        'setup' => [
            'windows' => [
                ['title' => 'Maak een Anthropic-account + API-key', 'body' => 'https://console.anthropic.com → Account → API Keys → Create Key. Kopieer de sleutel direct: Anthropic toont hem daarna niet meer.'],
                ['title' => 'Tegoed opwaarderen', 'body' => 'Anthropic Console → Plans &amp; Billing → kies "Build" (betalen per gebruik) en zet €5-10 op. Een aanroep kost ongeveer €0,001-0,005.'],
                ['title' => 'Configureer .env', 'body' => 'Zet in .env.production. LLM_KEY wordt automatisch ook als sleutel voor het herkennen van afbeeldingen (OCR) gebruikt, mits OCR_VISION_PROVIDER leeg of "anthropic" is.', 'code' => "LLM_KEY=sk-ant-api03-XXXXXXXXXXXX\nLLM_FALLBACK_MODEL=claude-haiku-4-5"],
                ['title' => 'Geen Ollama? Gebruik Anthropic als eerste keuze', 'body' => 'Standaard is Ollama de eerste keuze en Anthropic de terugval. Wil je alleen Anthropic gebruiken, zet dan:', 'code' => "LLM_PROVIDER=anthropic"],
            ],
            'linux' => [
                ['title' => 'Maak een Anthropic-account + API-key', 'body' => 'https://console.anthropic.com → API Keys → Create Key.'],
                ['title' => 'Tegoed opwaarderen', 'body' => 'Console → Plans &amp; Billing → abonnement "Build", ongeveer €5-10 startbudget.'],
                ['title' => 'Configureer .env', 'body' => '', 'code' => "LLM_KEY=sk-ant-api03-XXXXXXXXXXXX\nLLM_FALLBACK_MODEL=claude-haiku-4-5"],
                ['title' => 'Als eerste keuze instellen (optioneel)', 'body' => '', 'code' => "LLM_PROVIDER=anthropic"],
            ],
            'darwin' => [
                ['title' => 'Maak een Anthropic-account + API-key', 'body' => 'https://console.anthropic.com → API Keys → Create Key.'],
                ['title' => 'Tegoed opwaarderen', 'body' => 'Console → Plans &amp; Billing.'],
                ['title' => 'Configureer .env', 'body' => '', 'code' => "LLM_KEY=sk-ant-api03-XXXXXXXXXXXX\nLLM_FALLBACK_MODEL=claude-haiku-4-5"],
            ],
        ],
        'docs' => 'https://docs.anthropic.com/en/api/getting-started',
    ],
];

// =========================================================================
// Probing
// =========================================================================

/**
 * Returns ['ok' => bool, 'status' => int|null, 'body' => string|null, 'error' => string|null, 'ms' => float]
 *
 * Optional $headers lets the caller add request headers (Anthropic
 * fallback uses this for x-api-key + anthropic-version). HTTPS callers
 * get the same two-tier TLS retry as RecipeFetcher / recipe_ocr —
 * fall back to peer-verify=off on dev/test if curl.cainfo is missing.
 */
function llm_probe(string $url, float $timeout = 0.8, array $headers = []): array
{
    $started = microtime(true);
    $result = ['ok' => false, 'status' => null, 'body' => null, 'error' => null, 'ms' => 0];

    if (!function_exists('curl_init')) {
        $result['error'] = 'PHP cURL-extensie ontbreekt';
        return $result;
    }

    $r = llm_probe_once($url, $timeout, $headers, true);

    $isCaError = $r['body'] === null && (
        stripos((string)($r['curl_ruw'] ?? $r['error']), 'unable to get local issuer certificate') !== false
        || stripos((string)($r['curl_ruw'] ?? $r['error']), 'CAfile') !== false
        || stripos((string)($r['curl_ruw'] ?? $r['error']), 'self-signed') !== false
    );
    if ($isCaError) {
        error_log('[tools_llm] TLS CA store missing — retrying without peer verification. '
                . 'Configure curl.cainfo in php.ini before deploying.');
        $r = llm_probe_once($url, $timeout, $headers, false);
    }

    $result['ms']     = round((microtime(true) - $started) * 1000, 1);
    $result['status'] = $r['status'] ?: null;
    if ($r['body'] === null) {
        $result['error'] = $r['error'] !== '' ? $r['error'] : 'onbekende fout';
        return $result;
    }
    $code = (int)$r['status'];
    if ($code >= 200 && $code < 300) {
        $result['ok']   = true;
        $result['body'] = $r['body'];
    } else {
        // 4xx with a JSON error body — surface the message so e.g. an
        // Anthropic 401 reads "invalid x-api-key" instead of just "HTTP 401".
        $msg = "HTTP $code";
        $j   = json_decode((string)$r['body'], true);
        if (is_array($j) && isset($j['error']['message'])) {
            $msg .= ' — ' . (string)$j['error']['message'];
        }
        $result['error'] = $msg;
    }
    return $result;
}

/**
 * De melding van cURL in het Nederlands (cURL geeft Engelse tekst). Onbekende meldingen blijven zoals ze zijn.
 */
function llm_curl_melding(string $sMelding, int $nCode = 0): string
{
    $kaart = [
        7  => 'Geen verbinding mogelijk (de server luistert niet op dit adres of de verbinding is geweigerd)',
        6  => 'De hostnaam is niet te vinden',
        28 => 'De server antwoordde niet binnen de tijdslimiet',
        35 => 'De beveiligde verbinding (SSL) kon niet worden opgebouwd',
        52 => 'De server gaf een leeg antwoord',
        56 => 'De verbinding is onderbroken tijdens het ontvangen',
        60 => 'Het beveiligingscertificaat van de server is niet te controleren',
        77 => 'Het bestand met vertrouwde certificaten is niet te lezen',
    ];
    if ($nCode > 0 && isset($kaart[$nCode])) {
        return $kaart[$nCode] . ($sMelding !== '' ? ' (' . $sMelding . ')' : '');
    }
    $delen = [
        '/Connection refused/i' => 'Verbinding geweigerd',
        '/Could not resolve host/i' => 'De hostnaam is niet te vinden',
        '/timed out|Operation timeout/i' => 'De server antwoordde niet binnen de tijdslimiet',
        '/Failed to connect/i' => 'Geen verbinding mogelijk',
        '/SSL certificate/i' => 'Probleem met het beveiligingscertificaat',
        '/Empty reply from server/i' => 'De server gaf een leeg antwoord',
    ];
    foreach ($delen as $patroon => $nl) {
        if (preg_match($patroon, $sMelding)) {
            return $nl . ' (' . $sMelding . ')';
        }
    }
    return $sMelding;
}

/**
 * Single curl attempt for llm_probe.
 *
 * @return array{body:?string, status:int, error:string, errno?:int, curl_ruw?:string}
 */
function llm_probe_once(string $url, float $timeout, array $headers, bool $verifyPeer): array
{
    $ch = curl_init($url);
    if ($ch === false) {
        return ['body' => null, 'status' => 0, 'error' => 'cURL kon niet worden gestart'];
    }
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT_MS     => (int)($timeout * 1000),
        CURLOPT_CONNECTTIMEOUT_MS => (int)(min($timeout, 2.0) * 1000),
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT      => 'cma-llm-management/1.0',
        CURLOPT_SSL_VERIFYPEER => $verifyPeer,
        CURLOPT_SSL_VERIFYHOST => $verifyPeer ? 2 : 0,
    ];
    if ($headers !== []) {
        $opts[CURLOPT_HTTPHEADER] = $headers;
    }
    curl_setopt_array($ch, $opts);
    $body   = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err    = (string)curl_error($ch);
    $errno  = curl_errno($ch);
    // PHP 8.0+ auto-closes; curl_close deprecated in 8.5.
    if ($body === false) {
        return ['body' => null, 'status' => $status, 'error' => llm_curl_melding($err, $errno), 'errno' => $errno, 'curl_ruw' => $err];
    }
    return ['body' => (string)$body, 'status' => $status, 'error' => ''];
}

/**
 * Resolve a usable Anthropic API key. The logic lives in the platform helper
 * (App\Library\Llm) so the tool and the LLM client can never disagree about
 * which key is in play; this wrapper keeps the local call sites unchanged.
 */
function llm_anthropic_key(): string
{
    return \App\Library\Llm::anthropicFallbackKey();
}

/**
 * Mask the visible part of an API key so the operator can confirm
 * "the right key is configured" without exposing the whole secret on
 * a page that survives in browser-history caches. sk-ant-api03-AbC…XyZ.
 */
function llm_mask_key(string $k): string
{
    $n = strlen($k);
    if ($n <= 12) return $k === '' ? '(geen)' : str_repeat('*', $n);
    return substr($k, 0, 8) . '…' . substr($k, -4);
}

function llm_detect_os(): string
{
    if (PHP_OS_FAMILY === 'Windows') return 'windows';
    if (PHP_OS_FAMILY === 'Darwin')  return 'darwin';
    return 'linux';
}

function llm_detect_server(): array
{
    $sw = $_SERVER['SERVER_SOFTWARE'] ?? '';
    $isIIS = stripos($sw, 'iis') !== false || stripos($sw, 'microsoft') !== false;
    $isApache = stripos($sw, 'apache') !== false;
    $isNginx = stripos($sw, 'nginx') !== false;
    return [
        'software' => $sw ?: '(onbekend)',
        'iis'      => $isIIS,
        'apache'   => $isApache,
        'nginx'    => $isNginx,
    ];
}

function llm_format_bytes(?int $bytes): string
{
    if ($bytes === null || $bytes <= 0) return '—';
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    $b = (float)$bytes;
    while ($b >= 1024 && $i < count($units) - 1) { $b /= 1024; $i++; }
    return sprintf('%.1f %s', $b, $units[$i]);
}

function llm_env(string $key, string $default = ''): string
{
    $v = getenv($key);
    if ($v !== false && $v !== '') return $v;
    if (!empty($_ENV[$key])) return (string)$_ENV[$key];
    return $default;
}

/**
 * Het basis-adres van een lokale engine: het standaardadres, of het adres uit LLM_URL als dat dezelfde poort heeft (zelfde regel als bij het scannen).
 */
function llm_engine_base(array $eng, string $configuredUrl): string
{
    $base = (string) $eng['default_url'];
    if (!empty($eng['env_var']) && $configuredUrl !== '') {
        $defParts = parse_url($eng['default_url']);
        $cfgParts = parse_url($configuredUrl);
        if (($cfgParts['port'] ?? null) === ($defParts['port'] ?? null)) {
            $base = ($cfgParts['scheme'] ?? 'http') . '://' . ($cfgParts['host'] ?? 'localhost') . (isset($cfgParts['port']) ? ':' . $cfgParts['port'] : '');
        }
    }
    return $base;
}

/**
 * Eén POST met JSON naar een engine. Bij een certificaatfout (Windows zonder CA-bundel) één keer opnieuw zonder peer-controle, zoals de probes.
 *
 * @return array{ok:bool, status:int, body:string, error:string}
 */
function llm_chat_post(string $url, array $payload, array $headers, int $timeout = 120): array
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    foreach ([true, false] as $verify) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        ]);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($errno === 60 || $errno === 77) {
            continue;
        }
        return ['ok' => $body !== false && $errno === 0, 'status' => $status, 'body' => (string) $body, 'error' => llm_curl_melding((string) $error, (int) $errno)];
    }
    return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Certificaatfout'];
}

/**
 * Eén beurt in de testchat: stuurt het gesprek naar de gekozen engine en geeft het antwoord terug.
 * De engine komt uit het register hierboven (nooit een adres van de browser); Ollama praat via /api/chat, LM Studio en llama.cpp via /v1/chat/completions,
 * de Anthropic-fallback via /v1/messages met het fallback-model uit de instellingen.
 *
 * @param array $in {engine:string, model:string, system:string, messages:list<array{role:string, content:string}>}
 * @return array{ok:bool, reply:string, error:string, ms:int, tokens:?int, model:string}
 */
function llm_chat_handle(array $in, array $engines, string $configuredUrl): array
{
    $fout = static fn(string $m): array => ['ok' => false, 'reply' => '', 'error' => $m, 'ms' => 0, 'tokens' => null, 'model' => ''];
    $key = (string) ($in['engine'] ?? '');
    if (!isset($engines[$key])) {
        return $fout('Onbekende LLM-server.');
    }
    $eng = $engines[$key];
    $messages = [];
    foreach (array_slice((array) ($in['messages'] ?? []), -40) as $m) {
        $role = (string) ($m['role'] ?? '');
        $content = trim((string) ($m['content'] ?? ''));
        if (($role === 'user' || $role === 'assistant') && $content !== '') {
            $messages[] = ['role' => $role, 'content' => mb_substr($content, 0, 8000)];
        }
    }
    if ($messages === [] || $messages[count($messages) - 1]['role'] !== 'user') {
        return $fout('Typ eerst een bericht.');
    }
    $system = mb_substr(trim((string) ($in['system'] ?? '')), 0, 4000);
    $model = mb_substr(trim((string) ($in['model'] ?? '')), 0, 200);
    $start = hrtime(true);

    if (($eng['probe_kind'] ?? 'local') === 'anthropic') {
        $apiKey = llm_anthropic_key();
        if ($apiKey === '') {
            return $fout('Geen API-key in .env (zet LLM_KEY of OCR_VISION_KEY).');
        }
        $model = (string) \App\Library\Settings::get('llm_fallback_model');
        $payload = ['model' => $model, 'max_tokens' => 1024, 'messages' => $messages];
        if ($system !== '') {
            $payload['system'] = $system;
        }
        $r = llm_chat_post($eng['default_url'] . '/v1/messages', $payload, ['x-api-key: ' . $apiKey, 'anthropic-version: 2023-06-01']);
        $j = json_decode($r['body'], true);
        if (!$r['ok'] || !is_array($j) || isset($j['error'])) {
            return $fout('Anthropic: ' . (is_array($j) && isset($j['error']['message']) ? (string) $j['error']['message'] : ($r['error'] ?: 'HTTP ' . $r['status'])));
        }
        $tekst = '';
        foreach ((array) ($j['content'] ?? []) as $blok) {
            $tekst .= (string) ($blok['text'] ?? '');
        }
        $tokens = isset($j['usage']['output_tokens']) ? (int) $j['usage']['output_tokens'] : null;
    } else {
        if ($model === '') {
            return $fout('Kies eerst een model.');
        }
        $base = llm_engine_base($eng, $configuredUrl);
        if ($key === 'ollama') {
            $payload = ['model' => $model, 'stream' => false, 'messages' => array_merge($system !== '' ? [['role' => 'system', 'content' => $system]] : [], $messages)];
            $r = llm_chat_post($base . '/api/chat', $payload, []);
        } else {
            $payload = ['model' => $model, 'stream' => false, 'max_tokens' => 1024, 'messages' => array_merge($system !== '' ? [['role' => 'system', 'content' => $system]] : [], $messages)];
            $r = llm_chat_post($base . '/v1/chat/completions', $payload, []);
        }
        $j = json_decode($r['body'], true);
        if (!$r['ok'] || !is_array($j) || isset($j['error'])) {
            $melding = is_array($j) && isset($j['error']) ? (is_array($j['error']) ? (string) ($j['error']['message'] ?? json_encode($j['error'])) : (string) $j['error']) : ($r['error'] ?: 'HTTP ' . $r['status']);
            return $fout($eng['name'] . ': ' . $melding);
        }
        if ($key === 'ollama') {
            $tekst = (string) ($j['message']['content'] ?? '');
            $tokens = isset($j['eval_count']) ? (int) $j['eval_count'] : null;
        } else {
            $tekst = (string) ($j['choices'][0]['message']['content'] ?? '');
            $tokens = isset($j['usage']['completion_tokens']) ? (int) $j['usage']['completion_tokens'] : null;
        }
    }
    return ['ok' => true, 'reply' => $tekst, 'error' => '', 'ms' => (int) round((hrtime(true) - $start) / 1e6), 'tokens' => $tokens, 'model' => $model];
}

/**
 * De testchat in een engine-kaart: een keuzelijst met modellen (of het vaste fallback-model), de gespreksbalonnen en het invoerveld.
 * Het gedrag staat in het script onderaan de pagina (gebonden aan #llm-scan-target, omdat de kaarten er met innerHTML in komen).
 *
 * @param string[] $modelIds
 */
function llm_render_chat(string $key, array $modelIds, string $selected, bool $vastModel, string $vastModelNaam): void
{
    echo '<div class="llm-chat" data-engine="' . htmlspecialchars($key) . '">';
    echo '<div class="llm-chat__head"><span class="llm-chat__title"><span class="lnr lnr-bubble"></span> Testchat</span>';
    if ($vastModel) {
        echo '<span class="llm-chat__model-fixed" title="Het fallback-model uit de instellingen">' . htmlspecialchars($vastModelNaam !== '' ? $vastModelNaam : '(geen model ingesteld)') . '</span>';
    } else {
        echo '<select class="llm-chat__model" aria-label="Model">';
        foreach ($modelIds as $id) {
            echo '<option value="' . htmlspecialchars($id) . '"' . ($id === $selected ? ' selected' : '') . '>' . htmlspecialchars($id) . '</option>';
        }
        echo '</select>';
    }
    echo '<button type="button" class="llm-chat__clear" title="Gesprek wissen"><span class="lnr lnr-trash"></span></button></div>';
    echo '<div class="llm-chat__log" role="log" aria-live="polite"><div class="llm-chat__empty">Stel een vraag om dit model te testen.</div></div>';
    echo '<details class="llm-chat__system"><summary>Systeemprompt</summary><textarea rows="3" placeholder="Optioneel: hoe het model zich moet gedragen, bijvoorbeeld \'Antwoord kort en in het Nederlands.\'"></textarea></details>';
    echo '<form class="llm-chat__form"><textarea rows="1" class="llm-chat__input" placeholder="Typ een bericht… (Enter verstuurt, Shift+Enter geeft een nieuwe regel)"></textarea>';
    echo '<button type="submit" class="llm-chat__send" title="Versturen"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="M12 19V5M5 12l7-7 7 7" fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg></button></form>';
    echo '</div>';
}

/**
 * Render the ordered setup-steps + docs link for one engine on one OS.
 * Used in the install-tip block (probe-failure) and inside the
 * "Toon installatie-stappen" details on probe-success.
 *
 * Steps are written with HTML allowed in `body` so we deliberately do NOT
 * escape body. The title and code blocks ARE escaped. Trust boundary: the
 * registry is server-controlled.
 */
/**
 * Render the "Aanbevolen modellen" block for the Ollama card. Lists the
 * curated GGUF picks from data/llm_suggested_models.php as ready-to-paste
 * `ollama pull <tag>` commands. Index 0 is flagged as the current pick.
 *
 * Lives inline on the Ollama card (not hidden behind the install-steps
 * collapsible) so the cook can pick a model without expanding anything.
 */
function llm_render_ollama_recommendations(array $suggestions): void
{
    if ($suggestions === []) {
        return;
    }
    echo '<div class="ollama-recommends">';
    echo '<span class="cma-tool__strong">Aanbevolen modellen:</span>';
    echo '<ul class="ollama-recommends__list">';
    foreach ($suggestions as $i => $s) {
        $tag = (string)($s['ollama_tag'] ?? '');
        if ($tag === '') { continue; }
        echo '<li class="ollama-recommends__item">';
        echo '<div class="ollama-recommends__title">';
        echo '<span class="cma-tool__strong">' . htmlspecialchars((string)($s['label'] ?? $tag)) . '</span>';
        if ($i === 0) {
            echo ' <span class="badge-in-use">aanbevolen</span>';
        }
        echo '</div>';
        if (!empty($s['note'])) {
            echo '<div class="ollama-recommends__note">' . htmlspecialchars((string)$s['note']) . '</div>';
        }
        echo '<code>ollama pull ' . htmlspecialchars($tag) . '</code>';
        echo '</li>';
    }
    echo '</ul></div>';
}

function llm_render_setup(array $engine, string $os, bool $iis): void
{
    $steps = $engine['setup'][$os] ?? $engine['setup']['linux'] ?? [];
    if ($steps === []) {
        return;
    }
    echo '<div class="install-tip">';
    echo '<span class="cma-tool__strong">Stap-voor-stap op ' . htmlspecialchars($os) . ':</span>';
    echo '<ol class="setup-steps">';
    foreach ($steps as $i => $step) {
        echo '<li>';
        if (!empty($step['title'])) {
            echo '<div class="setup-step__title">' . htmlspecialchars((string)$step['title']) . '</div>';
        }
        if (!empty($step['body'])) {
            // Body is a server-controlled string from the engine registry
            // and may contain inline HTML (anchors, <code>) — not escaped.
            echo '<div class="setup-step__body">' . (string)$step['body'] . '</div>';
        }
        if (!empty($step['code'])) {
            echo '<code>' . htmlspecialchars((string)$step['code']) . '</code>';
        }
        echo '</li>';
    }
    echo '</ol>';
    if ($iis) {
        echo '<lib-message type="info" compact style="margin-top:10px">';
        echo '<span class="cma-tool__strong">IIS-context:</span> de LLM-engine draait náást IIS als losse service op een lokale poort. ';
        echo 'Sta uitgaand HTTP-verkeer richting 127.0.0.1 toe (Windows Firewall blokkeert localhost normaliter niet). ';
        echo 'Open géén externe poort — de PHP-proxy in de app praat met de engine op localhost.';
        echo '</lib-message>';
    }
    echo '<div class="setup-docs"><a class="btn btn-secondary btn-sm" href="' . htmlspecialchars((string)$engine['docs']) . '" target="_blank" rel="noopener"><span class="lnr lnr-book"></span> Documentatie</a></div>';
    echo '</div>';
}

// =========================================================================
// Run probes (only when invoked as ?action=scan — see Render below for
// the page-load shell that fetches this endpoint after the spinner shows)
// =========================================================================

$configuredUrl   = llm_env('LLM_URL');
$configuredModel = llm_env('LLM_MODEL');
$os              = llm_detect_os();
$server          = llm_detect_server();

$action = strtolower(trim((string)($_GET['action'] ?? '')));

if ($action === 'scan') {
    Response::noCache();
    header('Content-Type: text/html; charset=utf-8');

    $results = [];
    foreach ($engines as $key => $eng) {
        $kind = (string)($eng['probe_kind'] ?? 'local');

        // ---- Anthropic-fallback path -----------------------------------
        // No port; auth via x-api-key header from .env. If no key is
        // resolvable we surface a clear "geen API-key" state instead of
        // making a doomed 401 round-trip.
        if ($kind === 'anthropic') {
            $apiKey = llm_anthropic_key();
            $url    = $eng['default_url'] . $eng['probe_path'];
            if ($apiKey === '') {
                $probe = [
                    'ok' => false, 'status' => null, 'body' => null,
                    'error' => 'Geen API-key in .env (zet LLM_KEY of OCR_VISION_KEY)',
                    'ms' => 0.0,
                ];
                $models = null;
                $extras = ['key_masked' => '(geen)'];
            } else {
                $probe = llm_probe($url, 5.0, [
                    'x-api-key: ' . $apiKey,
                    'anthropic-version: 2023-06-01',
                    'accept: application/json',
                ]);
                $models = null;
                if ($probe['ok']) {
                    $j = json_decode((string)$probe['body'], true);
                    if (is_array($j)) {
                        $models = $eng['extract']($j);
                    }
                }
                $fbModel = (string) \App\Library\Settings::get('llm_fallback_model');
                $extras = ['key_masked' => llm_mask_key($apiKey), 'fallback_model' => $fbModel];
            }
            $results[$key] = [
                'engine' => $eng,
                'url'    => $url,
                'base'   => $eng['default_url'],
                'probe'  => $probe,
                'models' => $models,
                'extras' => $extras,
            ];
            continue;
        }

        // ---- Local-engine path (Ollama / LM Studio / llama.cpp / textgen)
        // Allow env var (e.g. Ollama via LLM_URL) to override the default URL
        $base = $eng['default_url'];
        if (!empty($eng['env_var']) && $configuredUrl !== '') {
            // Use configured URL as base if it matches the engine's expected host pattern;
            // otherwise stick with default. Crude heuristic: same port = same engine.
            $defParts = parse_url($eng['default_url']);
            $cfgParts = parse_url($configuredUrl);
            if (($cfgParts['port'] ?? null) === ($defParts['port'] ?? null)) {
                $base = (($cfgParts['scheme'] ?? 'http') . '://' . ($cfgParts['host'] ?? 'localhost') . (isset($cfgParts['port']) ? ':' . $cfgParts['port'] : ''));
            }
        }
        $url    = $base . $eng['probe_path'];
        $probe  = llm_probe($url);
        $models = null;
        if ($probe['ok']) {
            $json = json_decode((string)$probe['body'], true);
            if (is_array($json)) {
                $models = $eng['extract']($json);
            }
        }
        $results[$key] = [
            'engine' => $eng,
            'url'    => $url,
            'base'   => $base,
            'probe'  => $probe,
            'models' => $models,
            'extras' => null,
        ];
    }

    $anyOk = false;
    foreach ($results as $r) { if ($r['probe']['ok']) { $anyOk = true; break; } }

    // Decide which card matches the configured LLM_URL — that's the
    // engine the app is actually pointing at. Local engines: match by
    // port (LLM_URL port == base URL port). Anthropic-fallback: match
    // when LLM_PROVIDER=anthropic OR LLM_URL host is api.anthropic.com.
    $configuredPort = $configuredUrl !== '' ? (parse_url($configuredUrl, PHP_URL_PORT) ?: null) : null;
    $configuredHost = $configuredUrl !== '' ? strtolower((string)parse_url($configuredUrl, PHP_URL_HOST)) : '';
    $providerEnv    = (string) \App\Library\Settings::get('llm_provider');
    $inUseKey = null;
    foreach ($results as $key => $r) {
        $kind = (string)($r['engine']['probe_kind'] ?? 'local');
        if ($kind === 'anthropic') {
            if ($providerEnv === 'anthropic' || str_contains($configuredHost, 'anthropic.com')) {
                $inUseKey = $key; break;
            }
        } else {
            $resPort = parse_url($r['url'], PHP_URL_PORT) ?: null;
            if ($configuredPort !== null && (int)$resPort === (int)$configuredPort) {
                $inUseKey = $key; break;
            }
        }
    }
    foreach ($results as $key => &$r) { $r['in_use'] = ($key === $inUseKey); }
    unset($r);

    // Reorder cards: in-use first (whichever engine is actually active),
    // then other working engines, then working fallback (Anthropic),
    // then anything not reachable. Within each group the original
    // registry order is preserved.
    $inUse           = [];
    $workingLocal    = [];
    $workingFallback = [];
    $notWorking      = [];
    foreach ($results as $key => $r) {
        $kind = (string)($r['engine']['probe_kind'] ?? 'local');
        if (!empty($r['in_use'])) {
            $inUse[$key] = $r;
        } elseif (!$r['probe']['ok']) {
            $notWorking[$key] = $r;
        } elseif ($kind === 'anthropic') {
            $workingFallback[$key] = $r;
        } else {
            $workingLocal[$key] = $r;
        }
    }
    $results = $inUse + $workingLocal + $workingFallback + $notWorking;

    if (!$anyOk) {
        echo '<div class="summary"><lib-message type="warning">Geen lokale LLM-server bereikbaar op de standaard poorten. Zie de installatiesuggesties hieronder.</lib-message></div>';
    }

    // --- Cards ---
    // When llama.cpp's server is reachable the operator already has a
    // working local engine — the Ollama card with its 4-step install
    // recipe is just noise in that case. Drop it from the render set.
    $llamaCppOk = isset($results['llamacpp']) && !empty($results['llamacpp']['probe']['ok']);
    if ($llamaCppOk) {
        unset($results['ollama']);
    }

    echo '<div class="llm-grid">';
    foreach ($results as $key => $r) {
        $eng = $r['engine'];
        $ok  = $r['probe']['ok'];
        $isInUse = !empty($r['in_use']);
        echo '<div class="llm-card' . ($isInUse ? ' llm-card--in-use' : '') . '">';
        echo '<h3>' . htmlspecialchars($eng['name']);
        // Status label: an unreachable engine that isn't the configured
        // one is simply "not installed" — connection-refused / timeout
        // are not errors in that context, just facts. Reserve a red-ish
        // treatment for the engine the app is actually configured to use.
        if ($ok) {
            echo ' <span class="badge-ok">actief</span>';
        } elseif ($isInUse) {
            echo ' <span class="badge-down">niet bereikbaar</span>';
        } else {
            echo ' <span class="badge-absent">niet geïnstalleerd</span>';
        }
        if ($isInUse) {
            echo ' <span class="badge-in-use">In gebruik</span>';
        }
        echo '</h3>';
        // Timing only on the engines we actually reached — for a not-installed
        // engine the milliseconds are just "how long we waited before timing
        // out", which sounds like an error report and isn't useful.
        echo '<div class="url">' . htmlspecialchars($r['url'])
           . ($ok ? '   (' . number_format($r['probe']['ms'], 1) . ' ms)' : '')
           . '</div>';

        // Anthropic-fallback card surfaces the configured key (masked) +
        // which model the fallback would route to — same info the cook
        // gets at runtime if Ollama drops off.
        if (!empty($r['extras']['key_masked'])) {
            echo '<div class="url" style="margin-top:2px">API-key: ' . htmlspecialchars((string)$r['extras']['key_masked']) . '</div>';
        }
        if (!empty($r['extras']['fallback_model'])) {
            echo '<div class="url" style="margin-top:2px">Terugvalmodel: <span class="cma-tool__strong">' . htmlspecialchars((string)$r['extras']['fallback_model']) . '</span></div>';
        }

        // Ollama card: surface the curated model list inline so the cook
        // has a copy-paste `ollama pull <tag>` for each curated pick
        // without having to expand the install steps.
        if ($key === 'ollama') {
            llm_render_ollama_recommendations($llmSuggested);
        }

        if ($ok) {
            $models = $r['models'];
            if ($models === null) {
                echo '<lib-message type="warning" compact style="margin-top:8px">Antwoord ontvangen, maar geen modellen-lijst herkend.</lib-message>';
            } else {
                if (count($models) === 0) {
                    echo '<lib-message type="info" compact style="margin-top:8px">De server draait, maar er zijn nog geen modellen geladen.</lib-message>';
                } else {
                    // Hide Detail / Schijf columns when no row carries
                    // either value. llama.cpp's /v1/models endpoint
                    // only returns ids — the previous table rendered
                    // two columns full of "—" for it. Only show a
                    // column when at least one row has data for it.
                    $hasDetail = false;
                    $hasSize   = false;
                    foreach ($models as $m) {
                        if (!empty($m['detail'])) { $hasDetail = true; }
                        if (!empty($m['size']))   { $hasSize   = true; }
                        if ($hasDetail && $hasSize) { break; }
                    }
                    echo '<div class="models"><table>';
                    echo '<thead><tr><th>Model</th>';
                    if ($hasDetail) { echo '<th>Detail</th>'; }
                    if ($hasSize)   { echo '<th class="size">Schijf</th>'; }
                    echo '</tr></thead><tbody>';
                    foreach ($models as $m) {
                        $isActiveModel = $isInUse && $configuredModel !== '' && (string)$m['id'] === $configuredModel;
                        echo '<tr' . ($isActiveModel ? ' class="model-row--in-use"' : '') . '>';
                        echo '<td>' . htmlspecialchars((string)$m['id']);
                        if ($isActiveModel) {
                            echo ' <span class="badge-in-use">In gebruik</span>';
                        }
                        echo '</td>';
                        if ($hasDetail) {
                            echo '<td>' . htmlspecialchars((string)($m['detail'] ?? '')) . '</td>';
                        }
                        if ($hasSize) {
                            echo '<td class="size">' . htmlspecialchars(llm_format_bytes($m['size'] ?? null)) . '</td>';
                        }
                        echo '</tr>';
                    }
                    echo '</tbody></table></div>';
                    echo '<div style="margin-top:8px;font-size:12px;color:var(--text-muted,#6c757d)">' . count($models) . ' model' . (count($models) === 1 ? '' : 'len') . ' geladen</div>';
                }
                // De testchat: praat met precies deze engine (en het gekozen model), niet met de engine uit .env.
                $modelIds = array_values(array_filter(array_map(static fn($m) => (string) $m['id'], $models), static fn($id) => $id !== ''));
                if ($modelIds !== [] || $key === 'anthropic_fallback') {
                    $gekozen = ($isInUse && in_array($configuredModel, $modelIds, true)) ? $configuredModel : ($modelIds[0] ?? '');
                    llm_render_chat($key, $modelIds, $gekozen, $key === 'anthropic_fallback', (string) ($r['extras']['fallback_model'] ?? ''));
                }
                // Even on success, keep install steps available — useful when
                // operator wants to add a second model or rewrap as a service.
                echo '<details class="setup-toggle" style="margin-top:10px">';
                echo '<summary style="cursor:pointer;color:var(--text-muted,#6c757d);font-size:13px;">Toon installatie-stappen</summary>';
                llm_render_setup($eng, $os, $server['iis']);
                echo '</details>';
            }
        } else {
            // Only surface the raw probe error for the engine the app is
            // actually configured to use — for the other cards the
            // "niet bereikbaar" badge already conveys everything the
            // operator needs, and a timeout on an unused engine is just
            // noise.
            if ($isInUse) {
                $err = $r['probe']['error'] ?: 'geen verbinding';
                echo '<div class="err" style="margin-top:8px">Controlefout: ' . htmlspecialchars($err) . '</div>';
            }
            // Installatie-tips altijd in een collapsible. Default
            // ingeklapt zodat de probe-status van de engine voorop
            // staat; de cook klapt 'm open wanneer hij echt aan de
            // installatie gaat. Zelfde patroon als de succes-tak een
            // paar regels hierboven.
            echo '<details class="setup-toggle" style="margin-top:10px">';
            echo '<summary style="cursor:pointer;color:var(--text-muted,#6c757d);font-size:13px;">Toon installatie-stappen</summary>';
            llm_render_setup($eng, $os, $server['iis']);
            echo '</details>';
        }
        echo '</div>';
    }
    echo '</div>';
    exit;
}

if ($action === 'chat') {
    Response::noCache();
    header('Content-Type: application/json; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Alleen POST.']);
        exit;
    }
    @set_time_limit(150);
    $invoer = json_decode((string) file_get_contents('php://input'), true);
    echo json_encode(llm_chat_handle(is_array($invoer) ? $invoer : [], $engines, $configuredUrl), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// =========================================================================
// Render — page shell with spinner; JS calls ?action=scan after load
// =========================================================================

Response::noCache();
cma_html_header('CMA - LLM management');
echo '<body class="contentbody tools tool-llm" style="margin:0;">';
$rescanBtn  = '<span class="tb-btn"><a href="javascript:void(0)" id="llm-rescan-btn" title="Opnieuw scannen"><span class="lnr lnr-sync"></span><span class="tb-btn-text">Opnieuw scannen</span></a></span>';
ToolbarHelper::report('LLM management', false, false, false, false, 'Detecteer lokale LLM-engines en geïnstalleerde modellen', $rescanBtn);

echo '<style>
.tool-llm .llm-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(420px,1fr)); gap:16px; }
.tool-llm .llm-card { border:1px solid var(--border-color,#dee2e6); border-radius:8px; padding:16px; background:var(--surface,#fff); }
.tool-llm .llm-card h3 { margin:0 0 8px 0; display:flex; align-items:center; gap:8px; }
.tool-llm .llm-card .url { font-family:Menlo,Consolas,monospace; font-size:12px; color:var(--text-muted,#6c757d); word-break:break-all; }
.tool-llm .badge-ok { background:#1b8a3a; color:#fff; padding:2px 8px; border-radius:10px; font-size:11px; font-weight:600; }
.tool-llm .badge-down { background:#888; color:#fff; padding:2px 8px; border-radius:10px; font-size:11px; font-weight:600; }
.tool-llm .badge-absent { background:transparent; color:var(--text-muted,#6c757d); border:1px solid var(--border-color,#dee2e6); padding:2px 8px; border-radius:10px; font-size:11px; font-weight:500; }
.tool-llm .badge-in-use { background:#1a5dbf; color:#fff; padding:2px 8px; border-radius:10px; font-size:11px; font-weight:600; }
.tool-llm .llm-card--in-use { box-shadow: 0 0 0 2px #1a5dbf; }
.tool-llm .model-row--in-use td { background:rgba(26,93,191,0.08); font-weight:600; }
.tool-llm .models { margin-top:10px; }
.tool-llm .models table { width:100%; border-collapse:collapse; font-size:13px; }
.tool-llm .models th, .tool-llm .models td { text-align:left; padding:4px 8px; border-bottom:1px solid var(--border-color,#eee); }
.tool-llm .models th { font-weight:600; color:var(--text-muted,#6c757d); }
.tool-llm .models .size { white-space:nowrap; text-align:right; font-variant-numeric:tabular-nums; }
.tool-llm .install-tip { margin-top:10px; padding:12px 14px; background:var(--bg-surface-alt,#f6f8fa); border:1px solid var(--border-color,#dee2e6); border-radius:6px; font-size:13px; }
.tool-llm .install-tip > strong:first-child { display:block; font-size:13px; text-transform:uppercase; letter-spacing:0.04em; color:var(--text-muted,#6c757d); margin-bottom:8px; }
.tool-llm .install-tip code { display:block; padding:6px 10px; background:#1e1e1e; color:#d4d4d4; border-radius:4px; margin-top:6px; word-break:break-all; white-space:pre-wrap; font-family:Menlo,Consolas,monospace; font-size:12px; }
.tool-llm .install-tip a { color:var(--color-info,#077ab2); }
.tool-llm .setup-steps { margin:0; padding-left:1.4rem; counter-reset:setup-step; }
.tool-llm .setup-steps > li { margin:0 0 12px; padding-left:4px; }
.tool-llm .setup-steps > li:last-child { margin-bottom:0; }
.tool-llm .setup-step__title { font-weight:600; margin-bottom:2px; color:var(--text-primary,#1a1a1a); }
.tool-llm .setup-step__body { color:var(--text-muted,#5a5042); }
.tool-llm .setup-step__body a { color:var(--color-info,#077ab2); }
.tool-llm .setup-docs { margin-top:10px; }
.tool-llm .setup-toggle > summary { padding:4px 0; color:var(--text-muted,#6c757d); font-size:13px; }
.tool-llm .setup-toggle > summary:hover { color:var(--text-strong,#1a1a1a); }
.tool-llm .summary .pill { display:inline-block; padding:3px 10px; border-radius:12px; background:var(--surface-alt,#f6f8fa); font-size:12px; margin-right:8px; }
.tool-llm .summary .pill strong { font-weight:600; }
.tool-llm .err { color:#c0392b; font-size:13px; }
.tool-llm .scan-state { display:flex; flex-direction:column; align-items:center; justify-content:center; gap:14px; padding:48px 16px; color:var(--text-muted,#6c757d); }
.tool-llm .ollama-recommends { margin-top:10px; padding:12px 14px; background:var(--bg-surface-alt,#f6f8fa); border:1px solid var(--border-color,#dee2e6); border-radius:6px; font-size:13px; }
.tool-llm .ollama-recommends > strong:first-child { display:block; font-size:13px; text-transform:uppercase; letter-spacing:0.04em; color:var(--text-muted,#6c757d); margin-bottom:8px; }
.tool-llm .ollama-recommends__list { list-style:none; margin:0; padding:0; }
.tool-llm .ollama-recommends__item { margin:0 0 8px; padding:8px 10px; background:var(--bg-surface,#fff); border:1px solid var(--border-color,#dee2e6); border-radius:4px; }
.tool-llm .ollama-recommends__item:last-child { margin-bottom:0; }
.tool-llm .ollama-recommends__title { display:flex; align-items:center; gap:6px; color:var(--text-primary,#1a1a1a); }
.tool-llm .ollama-recommends__note { color:var(--text-muted,#6c757d); font-size:12px; margin:2px 0 6px; }
.tool-llm .ollama-recommends code { display:block; padding:6px 10px; background:#1e1e1e; color:#d4d4d4; border-radius:4px; word-break:break-all; font-family:Menlo,Consolas,monospace; font-size:12px; }
</style>';

echo <<<'CSS'
<style>
/* Testchat per engine: gespreksballonnen met een staartje, een tikindicator en een ronde verstuurknop. */
.tool-llm .llm-chat { margin-top:14px; border:1px solid var(--border-color,#dee2e6); border-radius:12px; background:var(--bg-surface-alt,#f6f8fa); overflow:hidden; }
.tool-llm .llm-chat__head { display:flex; align-items:center; gap:10px; padding:8px 12px; background:var(--bg-surface,#fff); border-bottom:1px solid var(--border-color,#dee2e6); }
.tool-llm .llm-chat__title { font-weight:600; display:flex; align-items:center; gap:6px; margin-right:auto; }
.tool-llm .llm-chat__model { max-width:60%; height:28px; border:1px solid var(--border-color,#dee2e6); border-radius:14px; padding:0 10px; background:var(--bg-surface,#fff); color:inherit; font-size:12px; }
.tool-llm .llm-chat__model-fixed { font-size:12px; color:var(--text-muted,#6c757d); background:var(--bg-surface-alt,#f6f8fa); border:1px solid var(--border-color,#dee2e6); border-radius:14px; padding:3px 10px; }
.tool-llm .llm-chat__clear { border:0; background:transparent; color:var(--text-muted,#6c757d); cursor:pointer; padding:4px 6px; border-radius:6px; }
.tool-llm .llm-chat__clear:hover { color:#c0392b; background:rgba(192,57,43,.08); }
.tool-llm .llm-chat__log { display:flex; flex-direction:column; gap:10px; padding:14px 12px; min-height:140px; max-height:380px; overflow-y:auto; scroll-behavior:smooth; }
.tool-llm .llm-chat__empty { margin:auto; color:var(--text-muted,#6c757d); font-size:13px; text-align:center; }
.tool-llm .llm-msg { display:flex; flex-direction:column; max-width:84%; }
.tool-llm .llm-msg--user { align-self:flex-end; align-items:flex-end; }
.tool-llm .llm-msg--bot { align-self:flex-start; align-items:flex-start; }
.tool-llm .llm-bubble { position:relative; padding:9px 13px; border-radius:16px; line-height:1.45; font-size:13px; white-space:pre-wrap; overflow-wrap:anywhere; box-shadow:0 1px 2px rgba(0,0,0,.08); }
.tool-llm .llm-msg--user .llm-bubble { background:#1a5dbf; color:#fff; border-bottom-right-radius:4px; }
.tool-llm .llm-msg--user .llm-bubble::after { content:""; position:absolute; right:-6px; bottom:0; border-left:8px solid #1a5dbf; border-top:8px solid transparent; }
.tool-llm .llm-msg--bot .llm-bubble { background:var(--bg-surface,#fff); color:var(--text-primary,#1a1a1a); border:1px solid var(--border-color,#dee2e6); border-bottom-left-radius:4px; }
.tool-llm .llm-msg--bot .llm-bubble::after { content:""; position:absolute; left:-6px; bottom:0; border-right:8px solid var(--bg-surface,#fff); border-top:8px solid transparent; }
.tool-llm .llm-msg--err .llm-bubble { background:#fdecea; color:#a32a1f; border-color:#f3b9b2; }
.tool-llm .llm-msg--err .llm-bubble::after { border-right-color:#fdecea; }
.tool-llm .llm-bubble pre { margin:6px 0 0; padding:8px 10px; background:#1e1e1e; color:#d4d4d4; border-radius:8px; overflow-x:auto; white-space:pre; font-family:Menlo,Consolas,monospace; font-size:12px; }
.tool-llm .llm-meta { margin:3px 6px 0; font-size:11px; color:var(--text-muted,#6c757d); }
.tool-llm .llm-typing { display:inline-flex; gap:4px; align-items:center; height:14px; }
.tool-llm .llm-typing span { width:7px; height:7px; border-radius:50%; background:var(--text-muted,#9aa3ad); animation:llm-dot 1.2s infinite ease-in-out; }
.tool-llm .llm-typing span:nth-child(2) { animation-delay:.15s; }
.tool-llm .llm-typing span:nth-child(3) { animation-delay:.3s; }
@keyframes llm-dot { 0%,60%,100% { transform:translateY(0); opacity:.4; } 30% { transform:translateY(-4px); opacity:1; } }
.tool-llm .llm-chat__system { padding:0 12px 8px; font-size:12px; color:var(--text-muted,#6c757d); }
.tool-llm .llm-chat__system summary { cursor:pointer; padding:4px 0; }
.tool-llm .llm-chat__system textarea { width:100%; box-sizing:border-box; border:1px solid var(--border-color,#dee2e6); border-radius:8px; padding:6px 8px; font:inherit; font-size:12px; resize:vertical; background:var(--bg-surface,#fff); color:inherit; }
.tool-llm .llm-chat__form { display:flex; align-items:flex-end; gap:8px; padding:10px 12px; background:var(--bg-surface,#fff); border-top:1px solid var(--border-color,#dee2e6); }
.tool-llm .llm-chat__input { flex:1; resize:none; max-height:140px; border:1px solid var(--border-color,#dee2e6); border-radius:18px; padding:8px 14px; font:inherit; font-size:13px; line-height:1.4; background:var(--bg-surface-alt,#f6f8fa); color:inherit; outline:none; }
.tool-llm .llm-chat__input:focus { border-color:#1a5dbf; box-shadow:0 0 0 2px rgba(26,93,191,.15); }
.tool-llm .llm-chat__send { flex:0 0 36px; height:36px; border:0; border-radius:50%; background:#1a5dbf; color:#fff; cursor:pointer; display:flex; align-items:center; justify-content:center; }
.tool-llm .llm-chat__send:disabled { background:#9aa3ad; cursor:wait; }
</style>
CSS;

echo '<div id="c" class="tools">';

// Spinner shown immediately while the JS below fetches the scan endpoint.
// Server-side probes take ~5-8s total (1.5s timeout × 4 engines + parsing);
// without this the page would sit blank for that whole window.
echo '<div id="llm-scan-target">';
echo   '<div class="scan-state" id="llm-scan-state">';
echo     '<lib-loader size="medium" active delay="0" text="Bezig met scannen van LLM-engines…"></lib-loader>';
echo   '</div>';
echo '</div>';

echo '<script>
(function () {
    var target = document.getElementById("llm-scan-target");
    if (!target) return;
    function runScan() {
        // Reset to spinner state — used both on first load and when
        // the toolbar "Opnieuw scannen" button is clicked. `active
        // delay="0"` makes the spinner appear immediately rather than
        // waiting for the lib-loader 500 ms grace period.
        target.innerHTML = \'<div class="scan-state" id="llm-scan-state">\'
            + \'<lib-loader size="medium" active delay="0" text="Bezig met scannen van LLM-engines…"></lib-loader>\'
            + \'</div>\';
        fetch("tools_llm.php?action=scan", { credentials: "same-origin", cache: "no-store" })
            .then(function (r) {
                if (!r.ok) { throw new Error("HTTP " + r.status); }
                return r.text();
            })
            .then(function (html) {
                target.innerHTML = html;
            })
            .catch(function (err) {
                target.innerHTML = \'<div class="scan-state"><lib-message type="error">Scan mislukt: \'
                    + (err && err.message ? err.message : "onbekende fout")
                    + \' — probeer opnieuw.</lib-message></div>\';
            });
    }
    runScan();
    var rescan = document.getElementById("llm-rescan-btn");
    if (rescan) { rescan.addEventListener("click", function (e) { e.preventDefault(); runScan(); }); }
})();
</script>';

echo <<<'JS'
<script>
(function () {
    var target = document.getElementById("llm-scan-target");
    if (!target) return;
    var histories = {};   // per engine: het gesprek tot nu toe (blijft staan tot "wissen" of opnieuw scannen)

    function esc(s) { return String(s).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;"); }
    // Tekst naar HTML: alles ge-escaped, alleen ```codeblokken``` worden <pre>.
    function format(text) {
        var delen = String(text).split("```");
        return delen.map(function (d, i) {
            if (i % 2 === 1) { return "<pre>" + esc(d.replace(/^[a-z0-9_+-]*\n/i, "").replace(/\n$/, "")) + "</pre>"; }
            return esc(d);
        }).join("");
    }
    function tijd() { var n = new Date(); return ("0" + n.getHours()).slice(-2) + ":" + ("0" + n.getMinutes()).slice(-2); }
    function addMsg(log, rol, html, meta, extraClass) {
        var leeg = log.querySelector(".llm-chat__empty");
        if (leeg) leeg.remove();
        var w = document.createElement("div");
        w.className = "llm-msg llm-msg--" + rol + (extraClass ? " " + extraClass : "");
        w.innerHTML = '<div class="llm-bubble">' + html + "</div>" + (meta ? '<div class="llm-meta">' + meta + "</div>" : "");
        log.appendChild(w);
        log.scrollTop = log.scrollHeight;
        return w;
    }
    function grow(ta) { ta.style.height = "auto"; ta.style.height = Math.min(ta.scrollHeight, 140) + "px"; }

    function verstuur(chat) {
        var key = chat.getAttribute("data-engine");
        var input = chat.querySelector(".llm-chat__input");
        var send = chat.querySelector(".llm-chat__send");
        var log = chat.querySelector(".llm-chat__log");
        var tekst = input.value.trim();
        if (!tekst || send.disabled) return;
        var hist = histories[key] = histories[key] || [];
        hist.push({ role: "user", content: tekst });
        addMsg(log, "user", format(tekst), tijd());
        input.value = ""; grow(input);
        send.disabled = true;
        var typing = addMsg(log, "bot", '<span class="llm-typing"><span></span><span></span><span></span></span>', "");
        var modelEl = chat.querySelector(".llm-chat__model");
        fetch("tools_llm.php?action=chat", {
            method: "POST", credentials: "same-origin", cache: "no-store",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({
                engine: key,
                model: modelEl ? modelEl.value : "",
                system: (chat.querySelector(".llm-chat__system textarea") || {}).value || "",
                messages: hist
            })
        }).then(function (r) { return r.json(); }).then(function (d) {
            typing.remove();
            if (!d.ok) {
                hist.pop();
                addMsg(log, "bot", esc(d.error || "Onbekende fout"), "", "llm-msg--err");
                return;
            }
            hist.push({ role: "assistant", content: d.reply });
            var meta = tijd() + " · " + esc(d.model || "") + " · " + (d.ms / 1000).toFixed(1).replace(".", ",") + " s" + (d.tokens ? " · " + d.tokens + " tokens" : "");
            addMsg(log, "bot", d.reply ? format(d.reply) : '<span class="cma-tool__em">(leeg antwoord)</span>', meta);
        }).catch(function (e) {
            typing.remove(); hist.pop();
            addMsg(log, "bot", esc("Geen antwoord: " + (e && e.message ? e.message : "onbekende fout")), "", "llm-msg--err");
        }).then(function () { send.disabled = false; input.focus(); });
    }

    target.addEventListener("submit", function (e) {
        var chat = e.target.closest && e.target.closest(".llm-chat");
        if (!chat) return;
        e.preventDefault();
        verstuur(chat);
    });
    target.addEventListener("keydown", function (e) {
        if (e.key === "Enter" && !e.shiftKey && e.target.classList && e.target.classList.contains("llm-chat__input")) {
            e.preventDefault();
            verstuur(e.target.closest(".llm-chat"));
        }
    });
    target.addEventListener("input", function (e) {
        if (e.target.classList && e.target.classList.contains("llm-chat__input")) grow(e.target);
    });
    target.addEventListener("click", function (e) {
        var knop = e.target.closest && e.target.closest(".llm-chat__clear");
        if (!knop) return;
        var chat = knop.closest(".llm-chat");
        histories[chat.getAttribute("data-engine")] = [];
        chat.querySelector(".llm-chat__log").innerHTML = '<div class="llm-chat__empty">Stel een vraag om dit model te testen.</div>';
    });
    // Een ander model kiezen begint een nieuw gesprek: antwoorden van het vorige model passen daar niet bij.
    target.addEventListener("change", function (e) {
        if (!e.target.classList || !e.target.classList.contains("llm-chat__model")) return;
        var chat = e.target.closest(".llm-chat");
        histories[chat.getAttribute("data-engine")] = [];
        chat.querySelector(".llm-chat__log").innerHTML = '<div class="llm-chat__empty">Nieuw gesprek met ' + esc(e.target.value) + ".</div>";
    });
})();
</script>
JS;

echo '</div>';
echo '</body>';
