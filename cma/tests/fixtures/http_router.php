<?php

declare(strict_types=1);

/**
 * Router van LocalHttpServer (php -S): een kleine HTTP-server met scenario's voor de tests van HttpClient, GoogleOAuth en Llm.
 * Elk verzoek gaat als één JSON-regel in het bestand uit CMA_TEST_REQUEST_LOG.
 */

$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path = (string) parse_url($uri, PHP_URL_PATH);
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$body = (string) file_get_contents('php://input');
$headers = [];
foreach ($_SERVER as $k => $v) {
    if (strpos($k, 'HTTP_') === 0) {
        $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string) $v;
    }
}
if (isset($_SERVER['CONTENT_TYPE'])) {
    $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
}
$logFile = (string) getenv('CMA_TEST_REQUEST_LOG');
if ($logFile !== '') {
    file_put_contents($logFile, json_encode(['method' => $method, 'uri' => $uri, 'headers' => $headers, 'body' => $body], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

$json = static function ($data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
};

if ($path === '/echo') {
    $json(['method' => $method, 'uri' => $uri, 'query' => $_GET, 'headers' => $headers, 'body' => $body]);
} elseif (preg_match('#^/status/(\d{3})$#', $path, $m)) {
    http_response_code((int) $m[1]);
    header('Content-Type: text/plain');
    echo 'status ' . $m[1];
} elseif ($path === '/json') {
    $json(['ok' => true, 'naam' => 'Éé ü ñ €']);
} elseif ($path === '/badjson') {
    header('Content-Type: application/json');
    echo '{"a":';
} elseif ($path === '/empty') {
    http_response_code(204);
} elseif ($path === '/redirect') {
    $to = (string) ($_GET['to'] ?? '/echo');
    http_response_code((int) ($_GET['code'] ?? 302));
    header('Location: ' . $to);
} elseif ($path === '/loop') {
    http_response_code(302);
    header('Location: /loop');
} elseif ($path === '/slow') {
    usleep(((int) ($_GET['ms'] ?? 1000)) * 1000);
    echo 'laat';
} elseif ($path === '/big') {
    header('Content-Type: application/octet-stream');
    $kb = (int) ($_GET['kb'] ?? 1024);
    $blok = str_repeat('0123456789abcdef', 64);   // 1 KB
    for ($i = 0; $i < $kb; $i++) {
        echo $blok;
    }
} elseif ($path === '/headers') {
    header('X-Test: Waarde met spaties');
    header('Content-Type: text/plain; charset=utf-8');
    header('Set-Cookie: a=1');
    echo 'koppen';
} elseif ($path === '/bin') {
    header('Content-Type: application/octet-stream');
    echo implode('', array_map('chr', range(0, 255)));
} elseif ($path === '/ollama/api/tags') {
    if (($_GET['scenario'] ?? '') === 'stuk') {
        http_response_code(500);
        echo 'boem';
    } else {
        $json(['models' => [
            ['name' => 'klein:1b', 'size' => 1000, 'details' => ['parameter_size' => '1B', 'quantization_level' => 'Q4', 'family' => 'k']],
            ['name' => 'groot:70b', 'size' => 9000, 'details' => ['parameter_size' => '70B', 'quantization_level' => 'Q4_K_M', 'family' => 'g']],
            ['name' => 'zonder-details:8b', 'size' => 5000],
            'rommel',
        ]]);
    }
} elseif ($path === '/ollama-stuk/api/tags') {
    http_response_code(500);
    echo 'boem';
} elseif ($path === '/ollama-leeg/api/tags') {
    $json(['models' => []]);
} elseif ($path === '/ollama-kapot/api/tags') {
    echo 'geen json';
} elseif ($path === '/ollama/api/chat') {
    $json(['message' => ['content' => 'zie een kat (' . count((json_decode($body, true)['messages'][1]['images'] ?? [])) . ' afbeelding)']]);
} elseif ($path === '/ollama/api/generate' || $path === '/ollama-stuk/api/generate' || $path === '/ollama-leeg/api/generate') {
    $req = json_decode($body, true) ?: [];
    $prompt = (string) ($req['prompt'] ?? '');
    if (strpos($prompt, 'SCENARIO-500') !== false) {
        http_response_code(500);
        echo 'serverfout met details';
    } elseif (strpos($prompt, 'SCENARIO-KAPOT') !== false) {
        echo 'geen json';
    } elseif (strpos($prompt, 'SCENARIO-LANG') !== false) {
        $json(['response' => '{"half":', 'done_reason' => 'length', 'eval_count' => 7]);
    } elseif (strpos($prompt, 'SCENARIO-LEEG') !== false) {
        $json(['response' => '', 'done_reason' => 'stop']);
    } else {
        $json(['response' => 'antwoord op: ' . substr($prompt, -20), 'done_reason' => 'stop', 'eval_count' => 12, 'eval_duration' => 3000000]);
    }
} elseif ($path === '/v1/chat/completions') {
    $req = json_decode($body, true) ?: [];
    $c = $req['messages'][1]['content'] ?? '';
    $user = is_array($c) ? json_encode($c) : (string) $c;
    if (strpos($user, 'SCENARIO-401') !== false) {
        $json(['error' => ['message' => 'Incorrect API key provided']], 401);
    } elseif (strpos($user, 'SCENARIO-FOUTTEKST') !== false) {
        $json(['error' => ['message' => 'model not found']]);
    } elseif (strpos($user, 'SCENARIO-LANG') !== false) {
        $json(['choices' => [['message' => ['content' => '{"half":'], 'finish_reason' => 'length']], 'usage' => ['completion_tokens' => 9]]);
    } else {
        $json(['choices' => [['message' => ['content' => 'openai: ' . $user], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 4]]);
    }
} elseif ($path === '/anthropic/v1/messages') {
    $req = json_decode($body, true) ?: [];
    $c = $req['messages'][0]['content'] ?? '';
    $user = is_array($c) ? json_encode($c) : (string) $c;
    if (strpos($user, 'SCENARIO-FOUT') !== false) {
        $json(['error' => ['message' => 'overloaded']]);
    } elseif (strpos($user, 'SCENARIO-LANG') !== false) {
        $json(['content' => [['text' => '{"half":']], 'stop_reason' => 'max_tokens', 'usage' => ['output_tokens' => 11]]);
    } else {
        $json(['content' => [['text' => 'claude: ' . $user]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 5, 'output_tokens' => 6]]);
    }
} elseif ($path === '/oauth/token') {
    parse_str($body, $form);
    $code = (string) ($form['code'] ?? '');
    if ($code === 'goed') {
        $json(['access_token' => 'at-123', 'id_token' => 'x.y.z', 'expires_in' => 3600, 'token_type' => 'Bearer']);
    } elseif ($code === 'kapot') {
        header('Content-Type: application/json');
        echo 'dit is geen json';
    } else {
        $json(['error' => 'invalid_grant', 'error_description' => 'Bad code'], 400);
    }
} else {
    http_response_code(404);
    echo 'niet gevonden: ' . $path;
}
