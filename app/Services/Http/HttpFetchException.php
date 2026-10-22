<?php

namespace App\Services\Http;

use RuntimeException;

class HttpFetchException extends RuntimeException
{
    public static function blocked(string $url, string $reason): self
    {
        return new self("Blocked request to {$url}: {$reason}");
    }
}
