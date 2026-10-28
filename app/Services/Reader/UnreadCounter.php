<?php

namespace App\Services\Reader;

use App\Enums\EntryView;
use App\Models\User;
use stdClass;

/**
 * Counters for the reader's drawer. Folder and overall unread totals are
 * summed up by the client from the per-feed numbers.
 */
class UnreadCounter
{
    public function __construct(private readonly EntryQuery $entries) {}

    /**
     * @return array{unread: stdClass, starred: int, read_later: int}
     */
    public function counts(User $user): array
    {
        $unread = $this->entries->scope($user, EntryView::Unread)
            ->toBase()
            ->selectRaw('feed_id, count(*) as aggregate')
            ->groupBy('feed_id')
            ->pluck('aggregate', 'feed_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();

        return [
            // Feed id => count; an object even when empty, so JSON stays `{}`.
            'unread' => (object) $unread,
            'starred' => $this->entries->scope($user, EntryView::Starred)->count(),
            'read_later' => $this->entries->scope($user, EntryView::Later)->count(),
        ];
    }
}
