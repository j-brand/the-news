<?php

namespace App\Services\Reader;

use App\Http\Resources\FolderResource;
use App\Http\Resources\SavedSearchResource;
use App\Http\Resources\SubscriptionResource;
use App\Http\Resources\TagResource;
use App\Models\User;

/**
 * Navigation data of the reader: user settings, folders, subscriptions, counters.
 * Sent on start (`bootstrap`) and with the last page of every sync.
 */
class BootstrapData
{
    public function __construct(private readonly UnreadCounter $counter) {}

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
                $user->subscriptions()->with('feed:id,title,url,site_url,icon_url,health')->get(),
            ),
            'counts' => $this->counter->counts($user),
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
            'server_time' => now()->toIso8601ZuluString('millisecond'),
        ];
    }
}
