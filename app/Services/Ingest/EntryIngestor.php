<?php

namespace App\Services\Ingest;

use App\Jobs\FetchFullTextJob;
use App\Models\Entry;
use App\Models\Feed;
use App\Models\Subscription;
use App\Services\Content\ContentSanitizer;
use App\Services\Feeds\Parsing\ParsedFeed;
use App\Services\Feeds\Parsing\ParsedItem;
use App\Services\Rules\SubscriberProcessor;
use App\Services\Search\SavedSearchMatcher;
use App\Support\Url;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stores parsed items as global entries and delivers new ones to every subscriber.
 *
 * Existing entries whose content changed are updated in place without touching
 * read state; subscribers' rows get a new content revision so offline clients re-pull.
 */
class EntryIngestor
{
    public function __construct(
        private readonly ContentSanitizer $sanitizer,
        private readonly SavedSearchMatcher $savedSearches,
        private readonly SubscriberProcessor $subscribers,
    ) {}

    public function ingest(Feed $feed, ParsedFeed $parsed): IngestResult
    {
        $rows = $this->normalize($feed, $parsed->items);

        if ($rows->isEmpty()) {
            return new IngestResult;
        }

        $result = DB::transaction(function () use ($feed, $rows) {
            /** @var Collection<string, Entry> $existing */
            $existing = Entry::query()
                ->where('feed_id', $feed->id)
                ->whereIn('guid_hash', $rows->keys())
                ->get(['id', 'guid_hash', 'content_hash'])
                ->keyBy('guid_hash');

            $updated = 0;
            $created = [];

            // Oldest first, so ids grow with publish time.
            foreach ($rows->sortBy('published_at') as $guidHash => $row) {
                $entry = $existing->get($guidHash);

                if ($entry === null) {
                    $created[] = Entry::create($row);
                } elseif ($entry->content_hash !== $row['content_hash']) {
                    $this->updateContent($entry, $row);
                    $updated++;
                }
            }

            $this->markSeen($existing);
            $this->deliver($feed, $created);

            return new IngestResult(array_map(fn (Entry $e) => $e->id, $created), $updated);
        });

        $this->queueFullText($feed, $result->newEntryIds);

        return $result;
    }

    /**
     * After the commit: full text for new entries when a subscriber wants it.
     *
     * @param  list<int>  $entryIds
     */
    private function queueFullText(Feed $feed, array $entryIds): void
    {
        if ($entryIds === [] || ! $feed->subscriptions()->where('fetch_full_text', true)->exists()) {
            return;
        }

        foreach ($entryIds as $entryId) {
            FetchFullTextJob::dispatch($entryId);
        }
    }

    /**
     * Give a (new) subscriber the most recent entries of an already known feed.
     */
    public function backfill(Subscription $subscription, int $limit): int
    {
        $entries = Entry::query()
            ->where('feed_id', $subscription->feed_id)
            ->latest('published_at')
            ->limit($limit)
            ->get();

        $userIds = collect([$subscription->user_id]);
        $this->insertUserEntries($entries, $userIds);

        // Re-subscribed: rows kept from before get a new txid, so offline clients
        // (which pruned them when the feed was gone) pull them again.
        DB::table('user_entries')
            ->where('user_id', $subscription->user_id)
            ->where('feed_id', $subscription->feed_id)
            ->update(['content_rev' => DB::raw('content_rev')]);
        // Old entries: filters and rules apply, but nobody needs a notification.
        $this->subscribers->process(array_values($entries->sortBy('id')->all()), $userIds, notify: false);
        $this->savedSearches->matchEntries(array_values(array_map(fn (Entry $e) => $e->id, $entries->all())));

        return $entries->count();
    }

    /**
     * Entries still in the feed are not purged (see EntryPurger); refreshed at most daily.
     *
     * @param  Collection<string, Entry>  $existing
     */
    private function markSeen(Collection $existing): void
    {
        if ($existing->isEmpty()) {
            return;
        }

        Entry::query()
            ->whereKey($existing->pluck('id'))
            ->where(fn ($q) => $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<', now()->subDay()))
            ->update(['last_seen_at' => now()]);
    }

    /**
     * @param  list<Entry>  $entries
     */
    private function deliver(Feed $feed, array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $userIds = Subscription::query()->where('feed_id', $feed->id)->pluck('user_id');

        $this->insertUserEntries(collect($entries), $userIds);
        // Filters first: hidden entries do not count as saved-search matches.
        $this->subscribers->process($entries, $userIds);
        $this->savedSearches->matchEntries(array_map(fn (Entry $e) => $e->id, $entries));
    }

    /**
     * @param  Collection<int, Entry>  $entries
     * @param  Collection<int, int>  $userIds
     */
    private function insertUserEntries(Collection $entries, Collection $userIds): void
    {
        $rows = [];

        foreach ($userIds as $userId) {
            foreach ($entries as $entry) {
                $rows[] = [
                    'user_id' => $userId,
                    'entry_id' => $entry->id,
                    'feed_id' => $entry->feed_id,
                    'published_at' => $entry->published_at,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('user_entries')->insertOrIgnore($chunk);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function updateContent(Entry $entry, array $row): void
    {
        $entry->fill([
            'title' => $row['title'],
            'title_norm_hash' => $row['title_norm_hash'],
            'author' => $row['author'],
            'content_html' => $row['content_html'],
            'content_plain' => $row['content_plain'],
            'summary' => $row['summary'],
            'thumbnail_url' => $row['thumbnail_url'],
            'media' => $row['media'],
            'source_updated_at' => $row['source_updated_at'],
            'content_hash' => $row['content_hash'],
        ])->save();

        DB::table('user_entries')->where('entry_id', $entry->id)->increment('content_rev');
        $this->savedSearches->rematchEntries([$entry->id]);
    }

    /**
     * @param  list<ParsedItem>  $items
     * @return Collection<string, array<string, mixed>> keyed by guid hash
     */
    private function normalize(Feed $feed, array $items): Collection
    {
        $now = CarbonImmutable::now();
        $maxPlain = (int) config('thenews.entries.max_plain_length');
        $summaryLength = (int) config('thenews.entries.summary_length');

        // Items older than the retention window would be purged right away anyway;
        // this keeps a first fetch of a full-archive feed small.
        $oldest = $now->subDays($this->retentionDays($feed));

        $rows = collect();

        foreach ($items as $item) {
            // Date first: a full-archive feed should not be sanitized item by item for nothing.
            $published = $item->publishedAt;
            if ($published === null || $published->greaterThan($now->addHour())) {
                $published = $now;
            }

            if ($published->lessThan($oldest)) {
                continue;
            }

            $url = $item->url !== null && Url::isHttp($item->url) ? $item->url : null;
            $base = $url ?? $feed->site_url ?? $feed->url;

            $contentHtml = $this->sanitizer->sanitize($this->withVideoEmbed($item), $base);
            $plain = $this->sanitizer->toPlainText($contentHtml, $maxPlain);
            $summarySource = $item->summaryHtml !== null && $item->contentHtml !== null
                ? $this->sanitizer->toPlainText($item->summaryHtml)
                : $plain;

            $title = $item->title ?? Str::limit($plain, 80) ?: null;
            $guid = $item->guid ?? $url ?? hash('sha256', ($title ?? '').$plain);
            $guidHash = hash('sha256', $guid);

            if ($rows->has($guidHash) || ($title === null && $plain === '' && $url === null)) {
                continue;
            }

            $rows->put($guidHash, [
                'feed_id' => $feed->id,
                'guid' => $guid,
                'guid_hash' => $guidHash,
                'url' => $url,
                'url_hash' => $url !== null ? hash('sha256', Url::normalize($url)) : null,
                'title' => $title,
                'title_norm_hash' => $title !== null ? self::titleHash($title) : null,
                'author' => $item->author !== null ? Str::limit($item->author, 250, '') : null,
                'content_html' => $contentHtml,
                'content_plain' => $plain === '' ? null : $plain,
                'summary' => Str::limit($summarySource, $summaryLength) ?: null,
                'thumbnail_url' => $item->thumbnailUrl ?? $this->sanitizer->firstImage($contentHtml),
                'media' => $item->media,
                'published_at' => $published,
                'source_updated_at' => $item->updatedAt,
                'content_hash' => hash('sha256', ($title ?? '')."\0".($contentHtml ?? '')),
            ]);
        }

        return $rows;
    }

    /**
     * The longest retention among the feed's subscribers (subscription, else the user's
     * default, as in EntryPurger), at least the app default so new subscribers can be backfilled.
     */
    private function retentionDays(Feed $feed): int
    {
        $default = (int) config('thenews.entries.retention_days');

        $longest = DB::scalar(<<<'SQL'
            SELECT max(COALESCE(
                subscriptions.retention_days,
                CASE WHEN users.settings->>'retention_days' ~ '^[0-9]+$' THEN (users.settings->>'retention_days')::int END,
                ?
            ))
            FROM subscriptions
            JOIN users ON users.id = subscriptions.user_id
            WHERE subscriptions.feed_id = ?
        SQL, [$default, $feed->id]);

        return max($default, (int) $longest);
    }

    /**
     * YouTube videos get a player (no-cookie domain, allow-listed by the sanitizer) above the description.
     */
    private function withVideoEmbed(ParsedItem $item): ?string
    {
        $html = $item->contentHtml ?? $item->summaryHtml;
        $videoId = $item->media[0]['video_id'] ?? null;

        if (! is_string($videoId) || preg_match('/^[\w-]{6,}$/', $videoId) !== 1) {
            return $html;
        }

        return '<iframe src="https://www.youtube-nocookie.com/embed/'.$videoId.'" title="YouTube"'
            .' width="560" height="315" allowfullscreen></iframe>'.($html ?? '');
    }

    /**
     * Case/punctuation-insensitive hash for "same headline" duplicate detection.
     */
    public static function titleHash(string $title): string
    {
        $normalized = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(Str::ascii($title)));

        return hash('sha256', $normalized);
    }
}
