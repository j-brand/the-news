<?php

namespace App\Services\Ai;

final readonly class AiResult
{
    /**
     * @param  array<string, mixed>  $data  the parsed answer
     * @param  string  $model  the model that answered (a fallback model after a refusal)
     */
    public function __construct(
        public array $data,
        public string $model,
        public int $inputTokens,
        public int $outputTokens,
        public int $cacheReadTokens = 0,
        public int $cacheWriteTokens = 0,
    ) {}
}
