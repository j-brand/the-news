<?php

namespace App\Services\Rules;

use App\Models\Entry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Finds new entries a user already has from another feed: same URL, same
 * permalink-style GUID, or (optionally) the same normalized title within a
 * time window. Earlier entries of the same batch count as well.
 */
class DuplicateDetector
{
    /**
     * @param  list<Entry>  $entries  new entries, oldest first
     * @param  array{enabled: bool, by_title: bool, window_hours: int, action: string}  $settings
     * @return array<int, int> new entry id => id of the entry it duplicates
     */
    public function find(int $userId, array $entries, array $settings): array
    {
        if (! $settings['enabled'] || $entries === []) {
            return [];
        }

        $byTitle = $settings['by_title'];
        $since = now()->subHours($settings['window_hours']);
        $known = ['url' => [], 'guid' => [], 'title' => []];

        $existing = DB::table('user_entries')
            ->join('entries', 'entries.id', '=', 'user_entries.entry_id')
            ->where('user_entries.user_id', $userId)
            ->whereNotIn('user_entries.entry_id', array_map(fn (Entry $e) => $e->id, $entries))
            ->where(function (Builder $q) use ($entries, $byTitle, $since): void {
                // The guid condition repeats the partial index predicate so the planner can use it.
                $q->whereIn('entries.url_hash', $this->hashes($entries, 'url'))
                    ->orWhere(fn (Builder $g) => $g
                        ->whereIn('entries.guid_hash', $this->hashes($entries, 'guid'))
                        ->whereRaw("entries.guid ~* '^https?://'"));

                if ($byTitle) {
                    $q->orWhere(fn (Builder $t) => $t
                        ->whereIn('entries.title_norm_hash', $this->hashes($entries, 'title'))
                        ->where('user_entries.published_at', '>', $since));
                }
            })
            ->orderBy('user_entries.entry_id')
            ->get(['user_entries.entry_id', 'entries.url_hash', 'entries.guid', 'entries.guid_hash', 'entries.title_norm_hash', 'user_entries.published_at']);

        foreach ($existing as $row) {
            $this->remember($known, (int) $row->entry_id, $row->url_hash, self::isPermalink($row->guid) ? $row->guid_hash : null, $row->title_norm_hash);
        }

        $duplicates = [];

        foreach ($entries as $entry) {
            $original = ($entry->url_hash !== null ? $known['url'][$entry->url_hash] ?? null : null)
                ?? (self::isPermalink($entry->guid) ? $known['guid'][$entry->guid_hash] ?? null : null)
                ?? ($byTitle && $entry->title_norm_hash !== null ? $known['title'][$entry->title_norm_hash] ?? null : null);

            if ($original !== null) {
                $duplicates[$entry->id] = $original;

                continue;
            }

            $this->remember($known, $entry->id, $entry->url_hash, self::isPermalink($entry->guid) ? $entry->guid_hash : null, $entry->title_norm_hash);
        }

        return $duplicates;
    }

    /**
     * Only GUIDs that are URLs identify an article across feeds; plain ids
     * like "1234" collide between unrelated feeds.
     */
    private static function isPermalink(?string $guid): bool
    {
        return $guid !== null && preg_match('#^https?://#i', $guid) === 1;
    }

    /**
     * @param  array{url: array<string, int>, guid: array<string, int>, title: array<string, int>}  $known
     */
    private function remember(array &$known, int $entryId, ?string $url, ?string $guid, ?string $title): void
    {
        foreach (['url' => $url, 'guid' => $guid, 'title' => $title] as $kind => $hash) {
            if ($hash !== null) {
                $known[$kind][$hash] ??= $entryId;
            }
        }
    }

    /**
     * @param  list<Entry>  $entries
     * @return list<string>
     */
    private function hashes(array $entries, string $kind): array
    {
        $hashes = array_map(fn (Entry $e) => match ($kind) {
            'url' => $e->url_hash,
            'guid' => self::isPermalink($e->guid) ? $e->guid_hash : null,
            default => $e->title_norm_hash,
        }, $entries);

        return array_values(array_filter($hashes, fn (?string $h) => $h !== null));
    }
}
