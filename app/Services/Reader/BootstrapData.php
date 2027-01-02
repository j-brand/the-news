<?php

namespace App\Services\Reader;

use App\Http\Resources\DigestResource;
use App\Http\Resources\FolderResource;
use App\Http\Resources\SavedSearchResource;
use App\Http\Resources\SubscriptionResource;
use App\Http\Resources\TagResource;
use App\Models\Digest;
use App\Models\User;
use App\Services\Cinema\CinemaData;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Navigation data of the reader: user settings, folders, subscriptions, counters.
 * Sent on start (`bootstrap`) and with the last page of every sync.
 */
class BootstrapData
{
    public function __construct(
        private readonly UnreadCounter $counter,
        private readonly CinemaData $cinema,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'timezone' => $user->timezone,
                'settings' => (object) $user->settings,
            ],
            'folders' => FolderResource::collection($user->folders()->orderBy('position')->orderBy('name')->get()),
            'saved_searches' => SavedSearchResource::collection(
                $user->savedSearches()->orderBy('position')->orderBy('name')->get(),
            ),
            'tags' => TagResource::collection($user->tags()->orderBy('name')->get()),
            'subscriptions' => SubscriptionResource::collection(
                $user->subscriptions()->with(['feed' => fn ($feeds) => $feeds
                    ->select(['id', 'type', 'title', 'url', 'site_url', 'icon_url', 'health', 'consecutive_failures', 'disabled_at', 'last_success_at', 'created_at'])
                    ->withMax('entries', 'published_at')])->get(),
            ),
            'counts' => $this->counter->counts($user),
            'digests' => DigestResource::collection($this->digests($user)),
            // Limits of the offline store, applied by the client when pruning.
            'offline' => [
                'unread_limit' => (int) config('thenews.offline.unread_limit'),
                'saved_limit' => (int) config('thenews.offline.saved_limit'),
                'read_days' => (int) config('thenews.offline.read_days'),
                // Older cursors miss deletions; the client then syncs from scratch.
                'tombstone_days' => (int) config('thenews.maintenance.sync_days'),
            ],
            // Web Push: key for PushManager.subscribe(); null when not configured.
            'push' => [
                'public_key' => config('webpush.vapid.public_key') ?: null,
            ],
            // Null: turned off. The films are fetched on their own when `rev` changes.
            'cinema' => $this->cinema->summary($user),
            'server_time' => now()->toIso8601ZuluString('millisecond'),
        ];
    }

    /**
     * The newest briefing with content per folder that still has them turned
     * on, and of "my feed" (folder_id null) while that is on, from the last
     * day. Part of the bootstrap, so it is there offline.
     *
     * @return Collection<int, Digest>
     */
    private function digests(User $user): Collection
    {
        $myFeed = $user->aiSettings()['my_feed_digest'];
        $digests = Digest::query()
            ->where('digests.user_id', $user->id)
            ->where('digests.created_at', '>', now()->subDay())
            ->whereRaw('jsonb_array_length(digests.items) > 0')
            ->where(fn ($query) => $query
                ->whereHas('folder', fn ($folder) => $folder->where('digest_enabled', true))
                ->when($myFeed, fn ($either) => $either->orWhereNull('digests.folder_id')))
            ->latest()
            ->latest('id')
            ->get()
            ->unique('folder_id')
            ->values();

        if ($digests->isEmpty()) {
            return $digests;
        }

        // Feed, title and picture of each source, for links by feed name; purged articles drop out.
        $sources = DB::table('user_entries')
            ->join('entries', 'entries.id', '=', 'user_entries.entry_id')
            ->where('user_entries.user_id', $user->id)
            ->whereIn('user_entries.entry_id', $digests->flatMap(fn (Digest $digest): array => array_merge(...array_column($digest->items, 'entry_ids') ?: [[]]))->unique()->values())
            ->get(['user_entries.entry_id', 'user_entries.feed_id', 'entries.title', 'entries.thumbnail_url'])
            ->keyBy('entry_id');

        return $digests->each(fn (Digest $digest) => $digest->setRelation('sources', $sources));
    }
}
