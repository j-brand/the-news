<?php

return [

    'http' => [
        'user_agent' => env('THENEWS_USER_AGENT', 'the-news/1.0 (+'.env('APP_URL', 'http://localhost').')'),
        'connect_timeout' => 5,
        'timeout' => 15,
        'max_bytes' => 10 * 1024 * 1024,
        'max_redirects' => 5,
        // Allow fetching from private/loopback addresses (e.g. a feed on your LAN).
        // Keep disabled on a public server: every URL comes from user input.
        'allow_private_hosts' => (bool) env('THENEWS_ALLOW_PRIVATE_HOSTS', false),
    ],

    'fetch' => [
        'default_interval_min' => 60,
        'min_interval_min' => 15,
        'max_interval_min' => 24 * 60,
        // After this many consecutive failures spanning `dead_after_days`, a feed is disabled.
        'dead_after_failures' => 10,
        'dead_after_days' => 7,
        // How many existing entries a new subscriber receives from an already known feed.
        'backfill_entries' => 50,
    ],

    'entries' => [
        'retention_days' => 90,
        'max_plain_length' => 200_000,
        'summary_length' => 300,
    ],

    'reader' => [
        'page_size' => 50,
        'max_page_size' => 100,
    ],

    // Housekeeping (maintenance:prune). Clients offline for longer than
    // `sync_days` miss tombstones and do a full sync instead.
    'maintenance' => [
        'fetch_logs_days' => 30,
        'sync_days' => 30,
        'notifications_days' => 90,
    ],

    // WebSub: hubs push updates to /websub/…, so such feeds are polled rarely.
    // Needs a public HTTPS address (hubs call back), so it is off without one.
    'websub' => [
        'enabled' => (bool) env('THENEWS_WEBSUB', str_starts_with((string) env('APP_URL', ''), 'https://')),
        'lease_seconds' => 10 * 24 * 60 * 60,
        // Poll as a fallback while subscribed.
        'fallback_interval_min' => 6 * 60,
    ],

    // What the PWA keeps for offline reading (see App\Services\Sync\PullService).
    'offline' => [
        'unread_limit' => 2000,
        'saved_limit' => 1000,
        'read_days' => 7,
        'sync_page_size' => 1000,
        'content_batch_size' => 100,
    ],

    // Web Push sends to endpoint URLs supplied by browsers (not through
    // SafeHttpClient), so only the known push services are accepted.
    'push' => [
        'allowed_hosts' => [
            'fcm.googleapis.com',
            'updates.push.services.mozilla.com',
            'web.push.apple.com',
            '*.push.apple.com',
            '*.notify.windows.com',
        ],
    ],

    // Keyword search when adding a feed (input that is not an address).
    // Feedly's public search endpoint, undocumented and without a key: search
    // terms leave the server, so users can turn it off in the settings.
    'feed_search' => [
        'url' => 'https://cloud.feedly.com/v3/search/feeds',
        'limit' => 20,
        'locale' => 'de',
    ],

    'images' => [
        // Upper bound for a single image fetched through the image proxy.
        'max_bytes' => 5 * 1024 * 1024,
    ],

];
