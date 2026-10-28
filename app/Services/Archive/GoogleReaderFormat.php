<?php

namespace App\Services\Archive;

/**
 * Category names of the Google Reader JSON format, which Inoreader (and
 * most readers) use for exports. "read later" has no Google Reader state;
 * our own namespace keeps it across an export/import round trip.
 */
final class GoogleReaderFormat
{
    public const string STARRED = 'user/-/state/com.google/starred';

    public const string READ = 'user/-/state/com.google/read';

    public const string READ_LATER = 'user/-/state/the-news/read-later';

    public const string LABEL_PREFIX = 'user/-/label/';

    /**
     * Matches category names with any user id ("user/1005432/label/Tech").
     */
    public static function is(string $category, string $state): bool
    {
        return preg_replace('#^user/[^/]+/#', 'user/-/', $category) === $state;
    }

    public static function label(string $category): ?string
    {
        return preg_match('#^user/[^/]+/label/(.+)$#', $category, $m) === 1 ? $m[1] : null;
    }
}
