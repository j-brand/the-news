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
        // The reader points out feeds that could not be fetched for this long …
        'failing_after_days' => 3,
        // … or brought nothing new for this long.
        'silent_after_days' => 60,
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

    // Cinema: German releases (Wikidata) and the programme of one cinema, read
    // from its website. Off without a URL. The parser (CinemaPageParser) knows
    // one website system; another cinema works if its site uses the same.
    'cinema' => [
        'name' => env('THENEWS_CINEMA_NAME'),
        'url' => env('THENEWS_CINEMA_URL'),
        'timezone' => 'Europe/Berlin',
        'wikidata_url' => 'https://query.wikidata.org/sparql',
        'kinocheck_url' => 'https://api.kinocheck.com/movies',
        // Posters and descriptions of films the cinema does not show; off without a key.
        // TMDB's terms forbid using its data together with AI: never send it to Claude.
        'tmdb_key' => env('TMDB_API_KEY'),
        'tmdb_url' => 'https://api.themoviedb.org/3',
        // Releases shown: from … days ago to … days ahead.
        'past_days' => 28,
        'future_days' => 180,
        // The administration warns when a source has not answered for this long.
        'stale_after_hours' => 48,
    ],

    // Claude: groups articles about the same event, rates them against the
    // user's interests and writes digests. Only titles and teasers of folders
    // with AI turned on (plus the interests) are sent to Anthropic. Needs
    // services.anthropic.key; users pick the models and a monthly budget.
    'ai' => [
        // Selectable models with USD per million tokens (input, output,
        // cache read, cache write); used for the budget.
        'models' => [
            'claude-opus-5-5' => ['label' => 'Claude Opus 5.5', 'input' => 4.00, 'output' => 20.00, 'cache_read' => 0.20, 'cache_write' => 5.00],
            'claude-sonnet-5-5' => ['label' => 'Claude Sonnet 5.5', 'input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10, 'cache_write' => 2.50],
            'claude-haiku-5-5' => ['label' => 'Claude Haiku 5.5', 'input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01, 'cache_write' => 0.125],
        ],
        'default_model' => 'claude-opus-5-5',
        'default_budget_usd' => 20,
        'default_digest_times' => ['07:00', '18:00'],
        // One API call per job, so the single queue worker is never blocked
        // for long; the timeout times (retries + 1) stays below the job timeout.
        'timeout' => 90,
        'max_retries' => 1,
        'batch_size' => 30,
        // Follow-up jobs per scheduled run while entries are still pending.
        'max_batches_per_run' => 3,
        // Entries younger than this are rated; stories this recent are offered for grouping.
        'window_hours' => 36,
        'max_open_stories' => 150,
        'summary_chars' => 300,
        // The reader's latest verdicts ("more / less like this") sent along with every rating.
        'feedback_examples' => 30,
        // Keeps a briefing call well below the timeout, also with Opus.
        'digest_max_entries' => 150,
        // Fixed, so rules can filter on them.
        'topics' => [
            'Politik', 'Wirtschaft', 'Lokales', 'Technik', 'Wissenschaft', 'Gesundheit',
            'Kultur', 'Sport', 'Panorama', 'Meinung', 'Sonstiges',
        ],
    ],

];
