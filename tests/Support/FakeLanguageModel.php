<?php

namespace Tests\Support;

use App\Services\Ai\AiException;
use App\Services\Ai\AiResult;
use App\Services\Ai\LanguageModel;
use Closure;
use PHPUnit\Framework\Assert;

/**
 * Stands in for Claude in tests. Without queued answers every call fails the
 * test, like Http::preventStrayRequests() does for HTTP.
 */
final class FakeLanguageModel implements LanguageModel
{
    /** @var list<array<string, mixed>|AiException|Closure(string): array<string, mixed>> */
    private array $answers = [];

    /** @var list<array{model: string, system: string, prompt: string, schema: array<string, mixed>, effort: string, maxTokens: int}> */
    public array $calls = [];

    public function __construct(public bool $available = true) {}

    /**
     * @param  array<string, mixed>|AiException|Closure(string): array<string, mixed>  $answer  a closure gets the prompt
     */
    public function answer(array|AiException|Closure $answer): self
    {
        $this->answers[] = $answer;

        return $this;
    }

    public function available(): bool
    {
        return $this->available;
    }

    public function structured(string $model, string $system, string $prompt, array $schema, string $effort, int $maxTokens): AiResult
    {
        $this->calls[] = compact('model', 'system', 'prompt', 'schema', 'effort', 'maxTokens');

        if ($this->answers === []) {
            Assert::fail('Unexpected call to the language model.');
        }

        $answer = array_shift($this->answers);

        if ($answer instanceof AiException) {
            throw $answer;
        }

        $data = $answer instanceof Closure ? $answer($prompt) : $answer;

        return new AiResult($data, $model, inputTokens: 1000, outputTokens: 200);
    }
}
