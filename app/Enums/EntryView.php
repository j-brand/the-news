<?php

namespace App\Enums;

/**
 * The built-in lists of the reader.
 */
enum EntryView: string
{
    case All = 'all';
    case Unread = 'unread';
    case Starred = 'starred';
    case Later = 'later';

    /**
     * Starred and read-later items stay visible after unsubscribing from their feed.
     */
    public function limitedToSubscriptions(): bool
    {
        return $this === self::All || $this === self::Unread;
    }
}
