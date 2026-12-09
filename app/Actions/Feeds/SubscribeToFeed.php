<?php

namespace App\Actions\Feeds;

use App\Enums\FeedType;
use App\Jobs\FetchFeedJob;
use App\Models\Feed;
use App\Models\Folder;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Ingest\EntryIngestor;
use App\Support\Url;
use InvalidArgumentException;

class SubscribeToFeed
{
    public function __construct(private readonly EntryIngestor $ingestor) {}

    /**
     * Subscribe the user to a feed URL (already discovered/resolved). Reuses the
     * global feed if someone else follows it already.
     *
     * Only fetchable http(s) feeds: internal ones such as a user's saved links
     * (`the-news:saved:<id>`) are never reachable from here.
     *
     * @param  array<string, mixed>  $sourceConfig
     *
     * @throws InvalidArgumentException
     */
    public function handle(
        User $user,
        string $url,
        ?Folder $folder = null,
        ?string $title = null,
        FeedType $type = FeedType::Rss,
        array $sourceConfig = [],
    ): Subscription {
        if (! Url::isHttp($url) || $type === FeedType::Saved) {
            throw new InvalidArgumentException("Not a subscribable feed: {$url}");
        }

        $feed = Feed::query()->firstOrCreate(
            ['url_hash' => Feed::hashFor($url, $sourceConfig)],
            ['url' => $url, 'type' => $type, 'source_config' => $sourceConfig, 'title' => $title],
        );

        if ($feed->disabled_at !== null) {
            // A new subscriber gives a dead feed another chance.
            $feed->forceFill(['disabled_at' => null, 'consecutive_failures' => 0, 'next_check_at' => null])->save();
        }

        $subscription = Subscription::query()->firstOrCreate(
            ['user_id' => $user->id, 'feed_id' => $feed->id],
            ['folder_id' => $folder?->id, 'title_override' => null],
        );

        if ($subscription->wasRecentlyCreated) {
            $this->ingestor->backfill($subscription, (int) config('thenews.fetch.backfill_entries'));
        }

        if ($feed->wasRecentlyCreated || $feed->last_fetched_at === null) {
            FetchFeedJob::dispatch($feed->id);
        }

        return $subscription;
    }
}
