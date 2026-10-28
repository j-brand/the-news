<?php

namespace App\Services\Archive;

use App\Models\Entry;
use App\Models\Feed;
use App\Models\Tag;
use App\Models\User;
use App\Models\UserEntry;
use App\Services\Content\ContentSanitizer;
use App\Services\Ingest\EntryIngestor;
use App\Services\Search\SavedSearchMatcher;
use App\Support\Postgres;
use App\Support\Url;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Imports a Google Reader JSON export (Inoreader's "starred"/"tag" exports,
 * or our own archive export): entries with their starred/read/read-later
 * state and labels as tags. Feeds are created when unknown but not
 * subscribed (subscriptions come from OPML). Importing twice changes nothing.
 */
class ArchiveImporter
{
    public const int MAX_ITEMS = 10_000;

    public function __construct(
        private readonly ContentSanitizer $sanitizer,
        private readonly SavedSearchMatcher $savedSearches,
    ) {}

    /**
     * @return array{imported: int, updated: int, skipped: int}
     *
     * @throws InvalidArgumentException when the file is no Google Reader export
     */
    public function import(User $user, string $json): array
    {
        $document = json_decode($json, true);

        if (! is_array($document) || ! is_array($document['items'] ?? null)) {
            throw new InvalidArgumentException(__('This is not a Google Reader / Inoreader JSON export.'));
        }

        $stats = ['imported' => 0, 'updated' => 0, 'skipped' => 0];
        $newEntryIds = [];

        foreach (array_slice($document['items'], 0, self::MAX_ITEMS) as $item) {
            if (! is_array($item)) {
                $stats['skipped']++;

                continue;
            }

            DB::transaction(function () use ($user, $item, &$stats, &$newEntryIds): void {
                $result = $this->importItem($user, $item);

                if ($result === null) {
                    $stats['skipped']++;
                } else {
                    $stats[$result['created'] ? 'imported' : 'updated']++;
                    $newEntryIds[] = $result['entry_id'];
                }
            });
        }

        $this->savedSearches->matchEntries($newEntryIds);

        return $stats;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{entry_id: int, created: bool}|null
     */
    private function importItem(User $user, array $item): ?array
    {
        $url = $this->firstHref($item['canonical'] ?? null) ?? $this->firstHref($item['alternate'] ?? null);
        $guid = is_string($item['id'] ?? null) && $item['id'] !== '' ? $item['id'] : $url;

        if ($guid === null) {
            return null;
        }

        $feed = $this->feed($user, is_array($item['origin'] ?? null) ? $item['origin'] : []);
        $title = is_string($item['title'] ?? null) ? Str::limit(trim(html_entity_decode($item['title'])), 1000, '') : null;
        $content = $item['content']['content'] ?? $item['summary']['content'] ?? null;
        $html = $this->sanitizer->sanitize(is_string($content) ? $content : null, $url ?? $feed->site_url ?? 'https://localhost/');
        $plain = $this->sanitizer->toPlainText($html, (int) config('thenews.entries.max_plain_length'));
        $published = is_numeric($item['published'] ?? null)
            ? CarbonImmutable::createFromTimestamp((int) $item['published'])
            : CarbonImmutable::now();

        $entry = Entry::query()->firstOrCreate(
            ['feed_id' => $feed->id, 'guid_hash' => hash('sha256', $guid)],
            [
                'guid' => $guid,
                'url' => $url,
                'url_hash' => $url !== null ? hash('sha256', Url::normalize($url)) : null,
                'title' => $title ?: ($url ?? Str::limit($plain, 80)),
                'title_norm_hash' => $title ? EntryIngestor::titleHash($title) : null,
                'author' => is_string($item['author'] ?? null) ? Str::limit($item['author'], 250, '') : null,
                'content_html' => $html,
                'content_plain' => $plain !== '' ? $plain : null,
                'summary' => Str::limit($plain, (int) config('thenews.entries.summary_length')) ?: null,
                'published_at' => $published,
                'content_hash' => hash('sha256', ($title ?? '')."\0".($html ?? '')),
            ],
        );

        $categories = array_values(array_filter((array) ($item['categories'] ?? []), 'is_string'));
        $has = fn (string $state) => array_filter($categories, fn (string $c) => GoogleReaderFormat::is($c, $state)) !== [];
        $now = Postgres::timestamp(CarbonImmutable::now());

        $row = UserEntry::query()->firstOrNew(['user_id' => $user->id, 'entry_id' => $entry->id]);
        $created = ! $row->exists;
        $row->fill(['feed_id' => $feed->id, 'published_at' => $row->published_at ?? $entry->published_at]);

        // Only adds states; an import never un-stars or marks unread.
        foreach (['is_starred' => GoogleReaderFormat::STARRED, 'is_read' => GoogleReaderFormat::READ, 'is_read_later' => GoogleReaderFormat::READ_LATER] as $column => $state) {
            if ($has($state) && ! $row->{$column}) {
                $row->{$column} = true;
                $row->{str_replace('is_', '', $column).'_changed_at'} = $now;
            }
        }

        $row->save();

        foreach (array_filter(array_map(GoogleReaderFormat::label(...), $categories)) as $label) {
            $tag = Tag::query()->firstOrCreate(['user_id' => $user->id, 'name' => Str::limit(trim($label), 50, '')]);
            DB::table('entry_tag')->insertOrIgnore([
                'tag_id' => $tag->id, 'entry_id' => $entry->id, 'user_id' => $user->id, 'source' => 'import',
            ]);
        }

        return ['entry_id' => $entry->id, 'created' => $created];
    }

    /**
     * The entry's feed from `origin.streamId` ("feed/<url>"); without one,
     * the user's "saved links" collection.
     *
     * @param  array<string, mixed>  $origin
     */
    private function feed(User $user, array $origin): Feed
    {
        $stream = is_string($origin['streamId'] ?? null) ? $origin['streamId'] : '';
        $url = str_starts_with($stream, 'feed/') ? substr($stream, 5) : null;

        if ($url !== null && Url::isHttp($url)) {
            $siteUrl = is_string($origin['htmlUrl'] ?? null) && Url::isHttp($origin['htmlUrl']) ? $origin['htmlUrl'] : null;

            return Feed::query()->firstOrCreate(
                ['url_hash' => Feed::hashFor($url)],
                [
                    'url' => $url,
                    'title' => is_string($origin['title'] ?? null) ? Str::limit($origin['title'], 250, '') : null,
                    'site_url' => $siteUrl,
                ],
            );
        }

        return Feed::savedLinksOf($user);
    }

    private function firstHref(mixed $links): ?string
    {
        foreach (is_array($links) ? $links : [] as $link) {
            $href = is_array($link) ? ($link['href'] ?? null) : null;

            if (is_string($href) && Url::isHttp($href)) {
                return $href;
            }
        }

        return null;
    }
}
