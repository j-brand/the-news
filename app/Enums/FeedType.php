<?php

namespace App\Enums;

enum FeedType: string
{
    case Rss = 'rss';
    case YouTube = 'youtube';
    case Mastodon = 'mastodon';
    case Bluesky = 'bluesky';
    case Scraper = 'scraper';

    public function label(): string
    {
        return match ($this) {
            self::Rss => 'RSS/Atom',
            self::YouTube => 'YouTube',
            self::Mastodon => 'Mastodon',
            self::Bluesky => 'Bluesky',
            self::Scraper => __('Web page'),
        };
    }
}
