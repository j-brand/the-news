<?php

namespace App\Services\Http;

final readonly class HttpResult
{
    /**
     * @param  array<string, string>  $headers  lower-cased names, first value only
     * @param  string|null  $permanentUrl  set when every redirect hop was permanent (301/308)
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
        public string $url,
        public ?string $permanentUrl = null,
    ) {}

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function contentType(): string
    {
        return strtolower(trim(explode(';', $this->header('content-type') ?? '')[0]));
    }
}
