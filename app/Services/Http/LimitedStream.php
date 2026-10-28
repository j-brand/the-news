<?php

namespace App\Services\Http;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * Response body sink that stops writing past a byte limit. cURL writes the
 * *decoded* body here, so a small gzip bomb cannot inflate into gigabytes in
 * memory (the progress callback only sees compressed bytes). Spills to a
 * temp file beyond 2 MB.
 */
final class LimitedStream implements StreamInterface
{
    use StreamDecoratorTrait;

    private int $written = 0;

    public function __construct(
        private StreamInterface $stream,
        private readonly int $maxBytes,
        private readonly string $url,
    ) {}

    public static function temp(int $maxBytes, string $url): self
    {
        return new self(Utils::streamFor(Utils::tryFopen('php://temp', 'r+')), $maxBytes, $url);
    }

    public function write(string $string): int
    {
        $this->written += strlen($string);

        if ($this->written > $this->maxBytes) {
            throw new HttpFetchException("Response from {$this->url} exceeds {$this->maxBytes} bytes");
        }

        return $this->stream->write($string);
    }
}
