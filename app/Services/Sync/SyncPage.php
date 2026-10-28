<?php

namespace App\Services\Sync;

/**
 * Position inside a multi-page sync: the cursor and high-water mark taken at
 * its start, and the last `user_entries.id` already sent.
 */
final readonly class SyncPage
{
    public function __construct(
        public string $cursor,
        public int $highWaterMark,
        public int $afterId,
    ) {}

    public function encode(): string
    {
        return "{$this->cursor}:{$this->highWaterMark}:{$this->afterId}";
    }

    public static function decode(string $token): ?self
    {
        if (preg_match('/^(\d+):(\d+):(\d+)$/', $token, $parts) !== 1) {
            return null;
        }

        return new self($parts[1], (int) $parts[2], (int) $parts[3]);
    }
}
