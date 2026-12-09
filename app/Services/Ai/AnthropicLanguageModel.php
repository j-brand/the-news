<?php

namespace App\Services\Ai;

use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use GuzzleHttp\Client as GuzzleClient;
use JsonException;

/**
 * Claude through the official SDK, with structured output and the server-side
 * refusal fallback ("default": the API picks a substitute model when the
 * requested one declines; models without fallbacks just answer alone).
 */
class AnthropicLanguageModel implements LanguageModel
{
    private ?Client $client = null;

    public function available(): bool
    {
        return $this->apiKey() !== null;
    }

    public function structured(string $model, string $system, string $prompt, array $schema, string $effort, int $maxTokens): AiResult
    {
        try {
            $message = $this->client()->beta->messages->create(
                maxTokens: $maxTokens,
                messages: [['role' => 'user', 'content' => $prompt]],
                model: $model,
                // The system prompt (task and the user's interests) is the stable prefix.
                system: [['type' => 'text', 'text' => $system, 'cacheControl' => ['type' => 'ephemeral']]],
                outputConfig: [
                    'effort' => $effort,
                    'format' => ['type' => 'json_schema', 'schema' => $schema],
                ],
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (AnthropicException $e) {
            throw new AiException('Claude request failed: '.$e->getMessage(), previous: $e);
        }

        return $this->result($message);
    }

    private function result(BetaMessage $message): AiResult
    {
        $usage = fn (array $data = []): AiResult => new AiResult(
            data: $data,
            model: $message->model,
            inputTokens: $message->usage->inputTokens,
            outputTokens: $message->usage->outputTokens,
            cacheReadTokens: $message->usage->cacheReadInputTokens ?? 0,
            cacheWriteTokens: $message->usage->cacheCreationInputTokens ?? 0,
        );

        if ($message->stopReason !== 'end_turn') {
            throw new AiException("Claude stopped with {$message->stopReason}.", spent: $usage());
        }

        $text = '';

        foreach ($message->content as $block) {
            if ($block instanceof BetaTextBlock) {
                $text .= $block->text;
            }
        }

        try {
            $data = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new AiException('Claude answered with invalid JSON.', $e, $usage());
        }

        if (! is_array($data)) {
            throw new AiException('Claude answered with something other than an object.', spent: $usage());
        }

        return $usage($data);
    }

    private function client(): Client
    {
        $key = $this->apiKey() ?? throw new AiException('No Anthropic API key configured.');

        return $this->client ??= new Client(
            // Passed explicitly: with a cached config, .env is not in the environment.
            apiKey: $key,
            requestOptions: [
                'transporter' => new GuzzleClient(['timeout' => (float) config('thenews.ai.timeout')]),
                'maxRetries' => (int) config('thenews.ai.max_retries'),
            ],
        );
    }

    private function apiKey(): ?string
    {
        $key = config('services.anthropic.key');

        return is_string($key) && $key !== '' ? $key : null;
    }
}
