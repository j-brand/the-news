<?php

use App\Enums\FeedType;
use App\Services\Feeds\Discovery\DiscoveredFeed;
use App\Services\Feeds\Discovery\FeedSearch;
use App\Services\Feeds\Discovery\FeedSearchException;
use App\Services\Feeds\Resolvers\SourceResolverChain;
use Illuminate\Support\Facades\Http;

/**
 * @return list<DiscoveredFeed>
 */
function resolveSource(string $input): array
{
    return app(SourceResolverChain::class)->resolve($input);
}

test('a youtube handle becomes the channel feed plus one without shorts', function () {
    Http::fake([
        'https://www.youtube.com/@einkanal' => Http::response(fixtureBody('html/youtube/channel-page.html')),
        'https://www.youtube.com/feeds/videos.xml?playlist_id=UULFabcdefghijklmnopqrstuv' => Http::response('', 200),
    ]);

    [$all, $withoutShorts] = resolveSource('youtube.com/@einkanal');

    expect($all->url)->toBe('https://www.youtube.com/feeds/videos.xml?channel_id=UCabcdefghijklmnopqrstuv')
        ->and($all->type)->toBe(FeedType::YouTube)
        ->and($all->title)->toBe('Ein Kanal & Freunde')
        ->and($withoutShorts->url)->toBe('https://www.youtube.com/feeds/videos.xml?playlist_id=UULFabcdefghijklmnopqrstuv')
        ->and($withoutShorts->sourceConfig)->toBe([]);
    Http::assertSent(fn ($request) => str_contains($request->header('Cookie')[0] ?? '', 'SOCS='));
});

test('without an uploads playlist the shorts filter is applied on fetch instead', function () {
    Http::fake([
        'https://www.youtube.com/feeds/videos.xml?playlist_id=*' => Http::response('', 404),
    ]);

    [, $withoutShorts] = resolveSource('https://www.youtube.com/channel/UCabcdefghijklmnopqrstuv');

    expect($withoutShorts->url)->toBe('https://www.youtube.com/feeds/videos.xml?channel_id=UCabcdefghijklmnopqrstuv')
        ->and($withoutShorts->sourceConfig)->toBe(['exclude_shorts' => true]);
});

test('a youtube playlist becomes its playlist feed', function () {
    $found = resolveSource('https://www.youtube.com/playlist?list=PLabc123_-x');

    expect($found)->toHaveCount(1)
        ->and($found[0]->url)->toBe('https://www.youtube.com/feeds/videos.xml?playlist_id=PLabc123_-x');
});

test('the data api resolves a handle when the page reveals no channel', function () {
    config(['services.youtube.key' => 'KEY']);
    Http::fake([
        'https://www.youtube.com/@stumm' => Http::response('<html>consent</html>'),
        'https://www.googleapis.com/youtube/v3/channels*' => Http::response(['items' => [['id' => 'UCzyxwvutsrqponmlkjihgfe', 'snippet' => ['title' => 'Stummer Kanal']]]]),
        'https://www.youtube.com/feeds/*' => Http::response('', 200),
    ]);

    expect(resolveSource('https://www.youtube.com/@stumm')[0]->url)
        ->toBe('https://www.youtube.com/feeds/videos.xml?channel_id=UCzyxwvutsrqponmlkjihgfe');
});

test('a mastodon handle on any instance is found via webfinger', function () {
    Http::fake([
        'https://social.example/.well-known/webfinger*' => Http::response(['links' => [
            ['rel' => 'http://webfinger.net/rel/profile-page', 'href' => 'https://social.example/@anna'],
        ]]),
        'https://social.example/@anna.rss' => Http::response(fixtureBody('feeds/rss2.xml')),
    ]);

    $found = resolveSource('@anna@social.example');

    expect($found[0]->url)->toBe('https://social.example/@anna.rss')
        ->and($found[0]->type)->toBe(FeedType::Mastodon);
});

test('mastodon profile, remote profile and hashtag urls map to their rss feeds', function (string $input, string $feed) {
    Http::fake([
        'https://other.example/.well-known/webfinger*' => Http::response([], 404),
        $feed => Http::response(fixtureBody('feeds/rss2.xml')),
    ]);

    expect(resolveSource($input)[0]->url)->toBe($feed);
})->with([
    'profile' => ['https://mastodon.example/@bob', 'https://mastodon.example/@bob.rss'],
    'remote profile' => ['https://mastodon.example/@bob@other.example', 'https://other.example/@bob.rss'],
    'hashtag' => ['https://mastodon.example/tags/Fediverse', 'https://mastodon.example/tags/Fediverse.rss'],
]);

test('a bluesky profile is resolved to its did', function (string $input) {
    Http::fake([
        'https://public.api.bsky.app/xrpc/com.atproto.identity.resolveHandle*' => Http::response(['did' => 'did:plc:abc123']),
        'https://bsky.app/profile/did:plc:abc123/rss' => Http::response(fixtureBody('feeds/rss2.xml')),
    ]);

    $found = resolveSource($input);

    expect($found[0]->url)->toBe('https://bsky.app/profile/did:plc:abc123/rss')
        ->and($found[0]->type)->toBe(FeedType::Bluesky);
})->with(['profile url' => 'https://bsky.app/profile/anna.bsky.social', 'handle' => '@anna.bsky.social', 'did' => 'did:plc:abc123']);

test('an @-path that is no mastodon feed falls back to generic discovery', function () {
    Http::fake([
        'https://blog.example.com/@autor.rss' => Http::response('nope', 404),
        'https://blog.example.com/@autor' => Http::response(fixtureBody('html/blog.html')),
    ]);

    expect(resolveSource('https://blog.example.com/@autor')[0]->type)->toBe(FeedType::Rss);
});

test('a search term is looked up in the feed search', function () {
    Http::fake(['https://cloud.feedly.com/v3/search/feeds*' => Http::response(fixtureBody('feedly/search-heise.json'))]);

    $found = resolveSource('  heise  ');

    expect($found)->toHaveCount(2)
        ->and($found[0]->url)->toBe('https://www.heise.de/rss/heise.rdf')
        ->and($found[0]->title)->toBe('heise online News')
        ->and($found[0]->type)->toBe(FeedType::Rss)
        ->and($found[0]->description)->toBe('Nachrichten nicht nur aus der Welt der Computer & mehr')
        ->and($found[0]->website)->toBe('https://www.heise.de/')
        ->and($found[0]->subscribers)->toBe(150789)
        ->and($found[0]->iconUrl)->toBe('https://storage.googleapis.com/site-assets/heise_icon')
        ->and($found[1]->url)->toBe('http://www.heise.de/security/news/news-atom.xml')
        ->and($found[1]->website)->toBeNull();
    Http::assertSent(fn ($request) => $request['query'] === 'heise' && $request['count'] === '20' && $request['locale'] === 'de');
});

test('addresses and handles are resolved, everything else is searched', function (string $input, bool $isSearchTerm) {
    expect(FeedSearch::isSearchTerm($input))->toBe($isSearchTerm);
})->with([
    'single word' => ['heise', true],
    'several words' => ['linux news', true],
    'words with a dot later on' => ['heise c.t', true],
    'words with a dot first' => ['node.js blog', false],
    'address followed by words' => ['intern.example/feed?token=geheim notiz', false],
    'words followed by an address' => ['notiz intern/feed', false],
    'domain' => ['heise.de', false],
    'url' => ['https://heise.de', false],
    'url with path' => ['example.com/feed', false],
    'host with port' => ['localhost:8080', false],
    'mastodon handle' => ['@anna@social.example', false],
    'bluesky handle' => ['@anna.bsky.social', false],
    'bluesky did' => ['did:plc:abc123', false],
    'empty' => ['  ', false],
]);

test('with the search turned off nothing is sent', function () {
    Http::fake();

    expect(fn () => app(SourceResolverChain::class)->resolve('heise', allowSearch: false))
        ->toThrow(fn (FeedSearchException $e) => expect($e->disabled)->toBeTrue());
    Http::assertNothingSent();
});

test('an unusable answer of the feed search is an error, not an empty result', function (int $status, string $body) {
    Http::fake(['https://cloud.feedly.com/v3/search/feeds*' => Http::response($body, $status)]);

    expect(fn () => resolveSource('heise'))
        ->toThrow(fn (FeedSearchException $e) => expect($e->disabled)->toBeFalse());
})->with([
    'server error' => [503, '{"results":[]}'],
    'no json' => [200, '<html>Wartung</html>'],
    'without results' => [200, '{"errorCode":429}'],
]);
