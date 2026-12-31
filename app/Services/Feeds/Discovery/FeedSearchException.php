<?php

namespace App\Services\Feeds\Discovery;

use RuntimeException;
use Throwable;

/**
 * A keyword search for feeds could not run: turned off by the user, or the
 * directory did not answer usably.
 */
final class FeedSearchException extends RuntimeException
{
    private function __construct(string $message, public readonly bool $disabled, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }

    public static function disabled(): self
    {
        return new self('Feed search is turned off.', true);
    }

    public static function unavailable(string $reason, ?Throwable $previous = null): self
    {
        return new self("Feed search failed: {$reason}", false, $previous);
    }

    public function userMessage(): string
    {
        return $this->disabled
            ? __('Feed search is turned off (administration → General). Enter a website or feed address.')
            : __('The feed search is not available right now. Try again later or enter an address.');
    }
}
