<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum FeedType: string implements HasLabel
{
    case Rss = 'rss';
    case YouTube = 'youtube';
    case Mastodon = 'mastodon';
    case Bluesky = 'bluesky';
    case Scraper = 'scraper';
    /** Per-user collection of links saved for later; never fetched. */
    case Saved = 'saved';

    public function getLabel(): string
    {
        return match ($this) {
            self::Rss => 'RSS/Atom',
            self::YouTube => 'YouTube',
            self::Mastodon => 'Mastodon',
            self::Bluesky => 'Bluesky',
            self::Scraper => __('Web page'),
            self::Saved => __('Saved links'),
        };
    }
}
