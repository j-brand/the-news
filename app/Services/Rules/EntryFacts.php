<?php

namespace App\Services\Rules;

use App\Models\Entry;
use App\Models\UserEntry;

/**
 * What conditions can look at, for one entry as seen by one subscriber.
 */
final readonly class EntryFacts
{
    public function __construct(
        public string $title,
        public string $content,
        public string $author,
        public string $url,
        public int $feedId,
        public ?int $folderId,
        public ?int $relevance = null,
        public ?string $topic = null,
    ) {}

    /**
     * @param  UserEntry|null  $row  the subscriber's row, for what Claude rated (null at delivery)
     */
    public static function of(Entry $entry, ?int $folderId, ?UserEntry $row = null): self
    {
        return new self(
            title: $entry->title ?? '',
            content: $entry->full_plain ?? $entry->content_plain ?? '',
            author: $entry->author ?? '',
            url: $entry->url ?? '',
            feedId: $entry->feed_id,
            folderId: $folderId,
            relevance: $row?->relevance,
            topic: $row?->topic,
        );
    }
}
