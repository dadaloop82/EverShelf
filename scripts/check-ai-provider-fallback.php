<?php
/**
 * check-ai-provider-fallback.php — OpenAI-compatible provider compatibility helpers.
 *
 *  php scripts/check-ai-provider-fallback.php
 */

require_once __DIR__ . '/../api/lib/ai_provider.php';

$fail = 0;
$check = static function (bool $cond, string $label) use (&$fail): void {
    if (!$cond) {
        $fail++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
};

$check(
    aiOpenAiTokenLimitFallback('max_tokens', "Unsupported parameter: 'max_tokens' is not supported with this model. Use 'max_completion_tokens' instead.") === 'max_completion_tokens',
    'max_tokens falls back to max_completion_tokens'
);
$check(
    aiOpenAiTokenLimitFallback('max_completion_tokens', "Unsupported parameter: 'max_completion_tokens' is not supported with this model. Use 'max_tokens' instead.") === 'max_tokens',
    'max_completion_tokens falls back to max_tokens'
);
$check(
    aiOpenAiTokenLimitFallback('max_tokens', "Unsupported parameter: 'temperature' is not supported.") === null,
    'an unrelated unsupported parameter is not a token-limit fallback'
);
$check(
    aiOpenAiTokenLimitFallback('max_tokens', 'Invalid request') === null,
    'a generic error is not a token-limit fallback'
);
$check(
    aiOpenAiRequiresDefaultTemperature("Unsupported value: 'temperature' does not support 0 with this model. Only the default (1) value is supported."),
    'detects models that only accept the default temperature'
);
$check(
    !aiOpenAiRequiresDefaultTemperature("Unsupported parameter: 'temperature' is not supported."),
    'unsupported temperature parameter is handled separately'
);
$check(!aiOpenAiRequiresDefaultTemperature('Invalid request'), 'generic error is not a temperature fallback');

if ($fail > 0) {
    fwrite(STDERR, "FAILED {$fail} AI provider fallback check(s).\n");
    exit(1);
}
echo "PASS: OpenAI-compatible fallback checks passed.\n";
