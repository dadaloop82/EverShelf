<?php
/**
 * AI provider abstraction — exclusive providers:
 *   gemini | openai (cloud) | llama (local/remote) | opencode (Go subscription / Console)
 * Master switch: AI_ENABLED (false → all AI features off).
 *
 * Callers keep building Gemini-shaped payloads; callGeminiWithFallback() routes
 * openai/llama/opencode through /v1/chat/completions and normalizes to Gemini shape.
 *
 * OpenCode (https://opencode.ai) speaks the OpenAI protocol on its inference gateway:
 * the default base URL is the Go subscription pool (`/inference/go/openai/v1`), and
 * `OPENCODE_BASE_URL` can point at the pay-as-you-go Console (`/inference/openai/v1`).
 * Go requires a client User-Agent and a stable `x-opencode-session` per conversation;
 * both are sent on every OpenCode request (issue #373).
 */

function aiIsEnabled(): bool {
    $v = strtolower(trim((string)env('AI_ENABLED', 'true')));
    return !in_array($v, ['0', 'false', 'off', 'no'], true);
}

/** @return 'gemini'|'openai'|'llama'|'opencode' */
function aiProvider(): string {
    $p = strtolower(trim((string)env('AI_PROVIDER', 'gemini')));
    // Legacy aliases → openai / llama / opencode
    if (in_array($p, ['openai_compatible'], true)) {
        return 'openai';
    }
    if (in_array($p, ['ollama', 'vllm', 'local', 'llama.cpp', 'llamacpp'], true)) {
        return 'llama';
    }
    if (in_array($p, ['opencode-go', 'opencode_go', 'opencode_console', 'opencode-zen', 'opencode_zen'], true)) {
        return 'opencode';
    }
    if (in_array($p, ['openai', 'llama', 'gemini', 'opencode'], true)) {
        return $p;
    }
    return 'gemini';
}

/** True when the active provider speaks OpenAI chat-completions protocol. */
function aiUsesOpenAiProtocol(): bool {
    return in_array(aiProvider(), ['openai', 'llama', 'opencode'], true);
}

/**
 * True when the model runs ON THIS DEVICE: an OpenAI-compatible endpoint on loopback
 * (`LLAMA_BASE_URL=http://127.0.0.1:8081/v1` — the MediaPipe Gemma 3 1B that the Android app
 * serves to the PHP runtime, see evershelf-standalone/…/LocalAi.kt).
 *
 * It is a provider property, not a setting: the phone's model is a 1B in int4 with a prompt cut
 * to ~2300 characters, so every feature that would print a long context (the pantry list in
 * SHELFY) has to read it in pieces instead of assuming a bigger window.
 */
function aiIsOnDevice(): bool {
    if (!aiUsesOpenAiProtocol()) {
        return false;
    }
    $base = aiOpenAiBaseUrl();
    if ($base === '') {
        return false;
    }
    $host = strtolower((string)(parse_url($base, PHP_URL_HOST) ?? ''));
    return in_array($host, ['127.0.0.1', 'localhost', '::1', '[::1]'], true);
}

function aiNormalizeBaseUrl(string $base): string {
    $base = rtrim(trim($base), '/');
    if ($base === '') {
        return '';
    }
    if (!preg_match('#/v1$#', $base)) {
        $base .= '/v1';
    }
    return $base;
}

function aiOpenAiBaseUrl(): string {
    if (aiProvider() === 'llama') {
        return aiNormalizeBaseUrl((string)env('LLAMA_BASE_URL', env('OPENAI_BASE_URL', '')));
    }
    if (aiProvider() === 'openai') {
        $base = trim((string)env('OPENAI_BASE_URL', ''));
        if ($base === '') {
            $base = 'https://api.openai.com/v1';
        }
        return aiNormalizeBaseUrl($base);
    }
    if (aiProvider() === 'opencode') {
        $base = trim((string)env('OPENCODE_BASE_URL', ''));
        if ($base === '') {
            // OpenCode Go subscription (the pool shared with the OpenCode client).
            $base = 'https://opencode.ai/inference/go/openai/v1';
        }
        return aiNormalizeBaseUrl($base);
    }
    return '';
}

function aiOpenAiModel(): string {
    if (aiProvider() === 'llama') {
        $m = trim((string)env('LLAMA_MODEL', env('OPENAI_MODEL', '')));
        return $m !== '' ? $m : 'llama3.2';
    }
    if (aiProvider() === 'openai') {
        $m = trim((string)env('OPENAI_MODEL', ''));
        return $m !== '' ? $m : 'gpt-4o-mini';
    }
    if (aiProvider() === 'opencode') {
        $m = trim((string)env('OPENCODE_MODEL', ''));
        return $m !== '' ? $m : 'kimi-k3';
    }
    return '';
}

function aiOpenAiApiKey(): string {
    $p = aiProvider();
    if ($p === 'llama') {
        return trim((string)env('LLAMA_API_KEY', env('OPENAI_API_KEY', '')));
    }
    if ($p === 'opencode') {
        return trim((string)env('OPENCODE_API_KEY', ''));
    }
    return trim((string)env('OPENAI_API_KEY', ''));
}

/**
 * Stable session id for OpenCode Go routing and prompt caching.
 * The gateway wants one id per conversation; every EverShelf install is its own
 * household, so a hash of the install identity is stable across requests/devices.
 */
function aiOpenCodeSessionId(): string {
    static $sid = null;
    if ($sid !== null) {
        return $sid;
    }
    $seed = trim((string)env('API_TOKEN', '')) . '|' . trim((string)env('INSTANCE_NAME', ''));
    if (trim($seed, '|') === '') {
        $seed = (string)gethostname() . '|evershelf';
    }
    $sid = substr(hash('sha256', 'evershelf-opencode|' . $seed), 0, 32);
    return $sid;
}

/**
 * Provider credentials are present (ignores AI_ENABLED).
 */
function aiProviderConfigured(): bool {
    $p = aiProvider();
    if ($p === 'openai') {
        // Cloud OpenAI needs an API key; base URL has a default
        return aiOpenAiApiKey() !== '';
    }
    if ($p === 'llama') {
        return aiOpenAiBaseUrl() !== '';
    }
    if ($p === 'opencode') {
        // The Go/Console base URL has a default; the personal API key is the credential.
        return aiOpenAiApiKey() !== '';
    }
    return trim((string)env('GEMINI_API_KEY', '')) !== '';
}

/** Enabled + credentials OK → AI features may run. */
function aiIsConfigured(): bool {
    return aiIsEnabled() && aiProviderConfigured();
}

/**
 * Credential for legacy gates that still read “API key”.
 * Llama local servers often need no key — return a placeholder when URL is set.
 */
function aiCredential(): string {
    if (!aiIsEnabled()) {
        return '';
    }
    if (aiUsesOpenAiProtocol()) {
        if (!aiProviderConfigured()) {
            return '';
        }
        $k = aiOpenAiApiKey();
        return $k !== '' ? $k : 'no-key';
    }
    return trim((string)env('GEMINI_API_KEY', ''));
}

/** Convert Gemini generateContent payload → OpenAI chat messages. */
function aiGeminiPayloadToOpenAiMessages(array $payload): array {
    $messages = [];
    $sys = $payload['systemInstruction']['parts'][0]['text']
        ?? $payload['system_instruction']['parts'][0]['text']
        ?? null;
    if (is_string($sys) && $sys !== '') {
        $messages[] = ['role' => 'system', 'content' => $sys];
    }
    $wantJson = (($payload['generationConfig']['responseMimeType'] ?? '') === 'application/json');
    if ($wantJson) {
        $messages[] = [
            'role' => 'system',
            'content' => 'Respond with valid JSON only. No markdown fences, no commentary.',
        ];
    }

    foreach ($payload['contents'] ?? [] as $content) {
        if (!is_array($content)) {
            continue;
        }
        $role = (($content['role'] ?? 'user') === 'model') ? 'assistant' : 'user';
        $partsOut = [];
        foreach ($content['parts'] ?? [] as $part) {
            if (!is_array($part)) {
                continue;
            }
            if (isset($part['text']) && is_string($part['text'])) {
                $partsOut[] = ['type' => 'text', 'text' => $part['text']];
            } elseif (!empty($part['inline_data']['data'])) {
                $mime = $part['inline_data']['mime_type'] ?? 'image/jpeg';
                $data = $part['inline_data']['data'];
                $partsOut[] = [
                    'type' => 'image_url',
                    'image_url' => ['url' => 'data:' . $mime . ';base64,' . $data],
                ];
            }
        }
        if (!$partsOut) {
            continue;
        }
        if (count($partsOut) === 1 && ($partsOut[0]['type'] ?? '') === 'text') {
            $messages[] = ['role' => $role, 'content' => $partsOut[0]['text']];
        } else {
            $messages[] = ['role' => $role, 'content' => $partsOut];
        }
    }
    return $messages;
}

/** OpenAI-compatible gateways disagree on the token-limit field name. */
function aiOpenAiTokenLimitFallback(string $param, string $message): ?string {
    if (stripos($message, 'unsupported parameter') === false || stripos($message, $param) === false) {
        return null;
    }
    return match ($param) {
        'max_tokens' => 'max_completion_tokens',
        'max_completion_tokens' => 'max_tokens',
        default => null,
    };
}

function aiOpenAiRequiresDefaultTemperature(string $message): bool {
    return stripos($message, 'temperature') !== false
        && (stripos($message, 'only the default (1) value is supported') !== false
            || (stripos($message, 'unsupported value') !== false && stripos($message, 'does not support') !== false));
}

function aiOpenAiChatCompletions(array $geminiPayload, int $timeout = 60): array {
    $base = aiOpenAiBaseUrl();
    if ($base === '') {
        return [
            'http_code' => 400,
            'body' => '{"error":{"message":"Base URL not configured"}}',
            'data' => ['error' => ['message' => 'Base URL not configured']],
            'tokens_in' => 0,
            'tokens_out' => 0,
        ];
    }
    $messages = aiGeminiPayloadToOpenAiMessages($geminiPayload);
    $gen = $geminiPayload['generationConfig'] ?? [];
    $body = [
        'model' => aiOpenAiModel(),
        'messages' => $messages,
        'temperature' => isset($gen['temperature']) ? (float)$gen['temperature'] : 0.7,
    ];
    $tokenLimitParam = null;
    if (!empty($gen['maxOutputTokens'])) {
        $tokenLimitParam = aiProvider() === 'openai' ? 'max_completion_tokens' : 'max_tokens';
        $body[$tokenLimitParam] = (int)$gen['maxOutputTokens'];
    }
    // A caller that asked for "no thinking" (Gemini's thinkingBudget 0) must get the same
    // answer from an OpenAI-compatible endpoint. Without it a reasoning model spends the
    // whole max_tokens on reasoning_content and returns an empty answer: measured on
    // DeepSeek V4.1 Flash, finish_reason "length", content "" and 15 of 16 tokens of
    // thinking — the connection test then reported a working gateway as "failed".
    // OPENAI_REASONING_EFFORT (none/low/medium/high) overrides the per-call default.
    $effort = trim((string)env('OPENAI_REASONING_EFFORT', ''));
    if ($effort === '' && (int)($gen['thinkingConfig']['thinkingBudget'] ?? -1) === 0) {
        $effort = 'none';
    }
    if ($effort !== '') {
        $body['reasoning_effort'] = $effort;
    }

    $url = $base . '/chat/completions';
    $headers = ['Content-Type: application/json'];
    $key = aiOpenAiApiKey();
    if ($key !== '') {
        $headers[] = 'Authorization: Bearer ' . $key;
    }
    if (aiProvider() === 'opencode') {
        // OpenCode Go asks clients to identify themselves and to send a stable
        // session id per conversation (routing + prompt cache); Console ignores both.
        $headers[] = 'User-Agent: EverShelf/1.0';
        $headers[] = 'x-opencode-session: ' . aiOpenCodeSessionId();
    }

    $t0 = microtime(true);
    $tokenFallbackUsed = false;
    $temperatureFallbackUsed = false;
    $reasoningFallbackUsed = false;
    do {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);

        if ($raw === false) {
            $raw = json_encode(['error' => ['message' => $err ?: 'curl_failed']]);
            $code = $code ?: 500;
        }
        $data = json_decode($raw, true);
        $errorMessage = is_array($data) ? (string)($data['error']['message'] ?? '') : '';
        $fallbackParam = !$tokenFallbackUsed && $tokenLimitParam !== null && $code !== 200 && is_array($data)
            ? aiOpenAiTokenLimitFallback($tokenLimitParam, $errorMessage)
            : null;
        $retry = false;
        if ($fallbackParam !== null) {
            unset($body[$tokenLimitParam]);
            $body[$fallbackParam] = (int)$gen['maxOutputTokens'];
            $tokenLimitParam = $fallbackParam;
            $tokenFallbackUsed = true;
            $retry = true;
        } elseif (!$temperatureFallbackUsed && $code !== 200 && (float)$body['temperature'] !== 1.0
            && aiOpenAiRequiresDefaultTemperature($errorMessage)) {
            $body['temperature'] = 1;
            $temperatureFallbackUsed = true;
            $retry = true;
        } elseif (!$temperatureFallbackUsed && $code !== 200 && isset($body['temperature'])
            && stripos($errorMessage, 'unsupported parameter') !== false
            && stripos($errorMessage, 'temperature') !== false) {
            unset($body['temperature']);
            $temperatureFallbackUsed = true;
            $retry = true;
        } elseif (!$reasoningFallbackUsed && $code !== 200 && isset($body['reasoning_effort'])
            && stripos($errorMessage, 'reasoning_effort') !== false) {
            // A gateway/model that does not know the parameter must still answer:
            // the default effort is a hint, not a requirement.
            unset($body['reasoning_effort']);
            $reasoningFallbackUsed = true;
            $retry = true;
        }
    } while ($retry);

    $elapsed = microtime(true) - $t0;
    // Label the log line with the model actually called, not just the provider:
    // "openai" alone cannot tell two models apart when one of them is misconfigured.
    $label = aiOpenAiModel() !== '' ? aiOpenAiModel() : aiProvider();
    if ($code === 200) {
        EverLog::aiResponse($label, strlen($raw), $elapsed, true);
    } else {
        EverLog::aiResponse($label, strlen($raw), $elapsed, false, "HTTP {$code}: " . substr((string)$raw, 0, 300));
    }

    $text = '';
    if (is_array($data)) {
        $content = $data['choices'][0]['message']['content'] ?? '';
        if (is_string($content)) {
            $text = $content;
        } elseif (is_array($content)) {
            foreach ($content as $p) {
                if (is_string($p)) {
                    $text .= $p;
                } elseif (is_array($p) && isset($p['text'])) {
                    $text .= (string)$p['text'];
                }
            }
        }
        // Safety net for a reasoning model that put everything in reasoning_content and
        // left content empty (a truncated or mis-tuned thinking budget). Better a usable
        // sentence than an empty answer the caller reads as "the AI said nothing".
        if (trim($text) === '') {
            $reasoning = $data['choices'][0]['message']['reasoning_content'] ?? '';
            if (is_string($reasoning) && trim($reasoning) !== '') {
                $text = $reasoning;
            }
        }
    }
    $tokIn = (int)($data['usage']['prompt_tokens'] ?? 0);
    $tokOut = (int)($data['usage']['completion_tokens'] ?? 0);

    $normalized = [
        'candidates' => [
            [
                'content' => [
                    'parts' => [['text' => $text]],
                    'role' => 'model',
                ],
                'finishReason' => 'STOP',
            ],
        ],
        'usageMetadata' => [
            'promptTokenCount' => $tokIn,
            'candidatesTokenCount' => $tokOut,
            'totalTokenCount' => $tokIn + $tokOut,
        ],
    ];
    if ($code !== 200 && is_array($data)) {
        $normalized['error'] = $data['error'] ?? ['message' => substr((string)$raw, 0, 300)];
    }

    return [
        'http_code' => $code,
        'body' => $raw ?: '',
        'data' => $normalized,
        'tokens_in' => $tokIn,
        'tokens_out' => $tokOut,
        'latency_ms' => (int)round($elapsed * 1000),
    ];
}

/**
 * Lightweight connectivity test for the active provider.
 * @return array{success:bool,provider:string,latency_ms:int,reply?:string,error?:string}
 */
function aiRunConnectionTest(int $timeout = 25): array {
    $provider = aiProvider();
    // Even a test that never leaves the server says which model it would call:
    // "not configured" alone hides a wrong OPENAI_MODEL behind a missing key.
    $configuredModel = aiUsesOpenAiProtocol() ? aiOpenAiModel() : 'gemini';
    if (!aiIsEnabled()) {
        return ['success' => false, 'provider' => $provider, 'latency_ms' => 0, 'model' => $configuredModel, 'error' => 'ai_disabled'];
    }
    if (!aiProviderConfigured()) {
        return ['success' => false, 'provider' => $provider, 'latency_ms' => 0, 'model' => $configuredModel, 'error' => 'not_configured'];
    }

    $payload = [
        'contents' => [[
            'role' => 'user',
            'parts' => [['text' => 'Reply with exactly this single word and nothing else: PONG']],
        ]],
        'generationConfig' => [
            'temperature' => 0,
            // Room for a reasoning model: with 16 tokens a thinking model spends them all
            // on reasoning_content and answers with an empty content, which the panel
            // showed as a failed connection on a gateway that was working.
            'maxOutputTokens' => 256,
            'thinkingConfig' => ['thinkingBudget' => 0],
        ],
    ];

    $t0 = microtime(true);
    // The model actually called: returned to the client and logged, so a
    // "test failed" message always says which model was tested (issue #298 —
    // a stale OPENAI_MODEL made the test look like the model had not changed).
    $usedModel = $configuredModel;
    if (aiUsesOpenAiProtocol()) {
        $result = aiOpenAiChatCompletions($payload, $timeout);
        $latency = (int)($result['latency_ms'] ?? round((microtime(true) - $t0) * 1000));
    } else {
        $key = trim((string)env('GEMINI_API_KEY', ''));
        $models = function_exists('geminiModelChain') ? geminiModelChain('lite') : ['gemini-2.5-flash-lite'];
        $result = ['http_code' => 0, 'data' => null, 'body' => ''];
        foreach ($models as $model) {
            $usedModel = (string)$model;
            $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$key}";
            if (function_exists('callGemini')) {
                $result = callGemini($url, function_exists('geminiEnsureNoThinking') ? geminiEnsureNoThinking($payload) : $payload, $timeout);
            } else {
                break;
            }
            if (($result['http_code'] ?? 0) === 200) {
                break;
            }
            if (function_exists('geminiModelUnavailable') && geminiModelUnavailable((int)$result['http_code'], $result['data'] ?? null)) {
                continue;
            }
            break;
        }
        $latency = (int)round((microtime(true) - $t0) * 1000);
    }

    $text = trim((string)($result['data']['candidates'][0]['content']['parts'][0]['text'] ?? ''));
    if (($result['http_code'] ?? 0) === 200 && $text !== '') {
        return [
            'success' => true,
            'provider' => $provider,
            'latency_ms' => $latency,
            'reply' => mb_substr($text, 0, 120),
            'model' => $usedModel,
        ];
    }

    // OpenRouter and friends put the useful sentence in error.message, but a
    // non-JSON answer (HTML proxy page, gateway timeout) has no such field: keep
    // enough of the raw body for the panel to be actionable instead of "HTTP 500".
    $err = $result['data']['error']['message'] ?? substr((string)($result['body'] ?? ''), 0, 500);
    return [
        'success' => false,
        'provider' => $provider,
        'latency_ms' => $latency,
        'model' => $usedModel,
        'error' => $err !== '' ? $err : ('HTTP ' . ($result['http_code'] ?? 0)),
    ];
}
