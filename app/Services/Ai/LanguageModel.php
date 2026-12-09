<?php

namespace App\Services\Ai;

/**
 * A language model that answers with JSON matching a schema. Bound to
 * AnthropicLanguageModel; tests bind a fake (the SDK's HTTP client is not
 * covered by Http::preventStrayRequests).
 */
interface LanguageModel
{
    public function available(): bool;

    /**
     * @param  array<string, mixed>  $schema  JSON schema of the answer (objects with additionalProperties false)
     * @param  'low'|'medium'|'high'  $effort
     *
     * @throws AiException when the call fails, is declined or the answer is cut off or invalid
     */
    public function structured(string $model, string $system, string $prompt, array $schema, string $effort, int $maxTokens): AiResult;
}
