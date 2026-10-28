<?php

namespace App\Services\Reader;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Keyset position in an entry list: the last row's (published_at, entry_id).
 */
final readonly class EntryCursor
{
    public function __construct(
        public CarbonImmutable $publishedAt,
        public int $entryId,
    ) {}

    public function encode(): string
    {
        return rtrim(strtr(base64_encode($this->publishedAt->format('Y-m-d\TH:i:s.uP').'|'.$this->entryId), '+/', '-_'), '=');
    }

    public static function decode(string $cursor): ?self
    {
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);

        if ($decoded === false || preg_match('/^([^|]+)\|(\d+)$/', $decoded, $parts) !== 1) {
            return null;
        }

        try {
            return new self(CarbonImmutable::parse($parts[1]), (int) $parts[2]);
        } catch (Throwable) {
            return null;
        }
    }
}
