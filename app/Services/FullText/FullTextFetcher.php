<?php

namespace App\Services\FullText;

use App\Models\Entry;
use App\Services\Content\ContentSanitizer;
use App\Services\Http\HttpFetchException;
use App\Services\Search\SavedSearchMatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Loads and stores the full text of an entry (queue job and on-demand API).
 */
class FullTextFetcher
{
    public function __construct(
        private readonly FullTextExtractor $extractor,
        private readonly ContentSanitizer $sanitizer,
        private readonly SavedSearchMatcher $savedSearches,
    ) {}

    /**
     * True when the entry has a full text afterwards.
     */
    public function fetch(Entry $entry, bool $interactive = false): bool
    {
        if ($entry->full_status === 'ok') {
            return true;
        }

        if ($entry->url === null) {
            return false;
        }

        try {
            $article = $this->extractor->extract($entry->url, $interactive);
        } catch (HttpFetchException) {
            $article = null;
        }

        $html = $article?->html;

        DB::transaction(function () use ($entry, $article, $html): void {
            $plain = $html !== null
                ? $this->sanitizer->toPlainText($html, (int) config('thenews.entries.max_plain_length'))
                : null;

            $entry->forceFill([
                'full_html' => $html,
                'full_plain' => $plain,
                'full_status' => $html !== null ? 'ok' : 'failed',
                'full_fetched_at' => now(),
            ]);

            // Saved links start with the URL as title and no summary.
            if ($article !== null && $entry->content_html === null) {
                $entry->forceFill([
                    'title' => $entry->title === $entry->url && $article->title !== null ? $article->title : $entry->title,
                    'summary' => Str::limit((string) $plain, (int) config('thenews.entries.summary_length')),
                ]);
            }

            $entry->save();

            if ($html !== null) {
                // Offline clients re-pull the content on their next sync.
                DB::table('user_entries')->where('entry_id', $entry->id)->increment('content_rev');
                $this->savedSearches->rematchEntries([$entry->id]);
            }
        });

        return $html !== null;
    }
}
