<?php

namespace App\Services\Feeds;

use App\Models\Entry;
use App\Models\Feed;
use App\Services\Feeds\Parsing\ParsedItem;
use App\Services\Http\HttpFetchException;
use App\Services\Http\SafeHttpClient;

/**
 * Drops YouTube Shorts from a channel feed, for channels whose "UULF"
 * playlist (uploads without Shorts) does not exist. `/shorts/{id}` answers
 * 200 for a Short and redirects for a regular video. Only new videos are
 * checked, so this costs one HEAD request per new upload.
 */
class ShortsFilter
{
    private const array HEADERS = ['Cookie' => 'SOCS=CAI; CONSENT=YES+1'];

    public function __construct(private readonly SafeHttpClient $http) {}

    /**
     * @param  list<ParsedItem>  $items
     * @return list<ParsedItem>
     */
    public function withoutShorts(Feed $feed, array $items): array
    {
        $known = Entry::query()
            ->where('feed_id', $feed->id)
            ->whereIn('guid_hash', array_map(fn (ParsedItem $i) => hash('sha256', (string) $i->guid), $items))
            ->pluck('guid_hash')
            ->flip();

        return array_values(array_filter($items, function (ParsedItem $item) use ($known): bool {
            $videoId = $item->media[0]['video_id'] ?? null;

            return $known->has(hash('sha256', (string) $item->guid))
                || ! is_string($videoId)
                || ! $this->isShort($videoId);
        }));
    }

    private function isShort(string $videoId): bool
    {
        try {
            return $this->http->status('https://www.youtube.com/shorts/'.rawurlencode($videoId), self::HEADERS) === 200;
        } catch (HttpFetchException) {
            // When in doubt, keep the video.
            return false;
        }
    }
}
