<?php

use App\Models\Movie;
use App\Services\Cinema\CinemaException;
use App\Services\Cinema\ReleaseUpdater;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['thenews.cinema.url' => 'https://kino.example']);
    $this->travelTo(Carbon::parse('2027-01-01 12:00:00'));
});

function fakeWikidata(mixed $body = null, int $status = 200): void
{
    Http::fake(['query.wikidata.org/*' => Http::response($body ?? fixtureBody('cinema/wikidata.json'), $status)]);
}

test('releases are stored with the latest date and one name per person', function () {
    fakeWikidata();

    app(ReleaseUpdater::class)->refresh();

    expect(Movie::query()->orderBy('wikidata_id')->pluck('release_date', 'title')->all())->toBe([
        'Der Leuchtturm' => '2027-01-07', 'Postponed' => '2027-02-11',
    ]);
    expect(Movie::query()->where('wikidata_id', 'Q1')->sole())
        ->directors->toBe(['Bernd Muster', 'Anna Beispiel'])
        ->cast->toBe(['Only English'])
        ->fsk->toBe(16)
        ->tmdb_id->toBe('1001');
    expect(Movie::query()->where('wikidata_id', 'Q2')->sole())
        ->runtime_min->toBeNull()
        ->tmdb_id->toBeNull();
});

test('the query asks for exact days, films and cinema releases in Germany', function () {
    fakeWikidata();

    app(ReleaseUpdater::class)->refresh();

    Http::assertSent(function (Request $request): bool {
        $query = $request->data()['query'] ?? urldecode((string) parse_url($request->url(), PHP_URL_QUERY));

        return str_contains($query, '2026-12-04T00:00:00Z')
            && str_contains($query, 'wikibase:timePrecision "11"')
            && str_contains($query, 'pq:P291 wd:Q183')
            && str_contains($query, 'FILTER NOT EXISTS { ?film wdt:P31 wd:Q506240 }')
            && str_contains($query, 'pq:P437');
    });
});

test('a release that is gone loses its date, a failure keeps everything', function () {
    $gone = Movie::factory()->create(['wikidata_id' => 'Q9', 'release_date' => '2027-01-28']);
    $past = Movie::factory()->create(['wikidata_id' => 'Q8', 'release_date' => '2026-10-01']);
    Http::fakeSequence('query.wikidata.org/*')
        ->push('{"results":{"bindings":[]}}')
        ->push('Too many requests', 429)
        ->push(fixtureBody('cinema/wikidata.json'));

    expect(fn () => app(ReleaseUpdater::class)->refresh())->toThrow(CinemaException::class);
    expect(fn () => app(ReleaseUpdater::class)->refresh())->toThrow(CinemaException::class);
    expect($gone->refresh()->release_date)->toBe('2027-01-28');

    app(ReleaseUpdater::class)->refresh();
    expect($gone->refresh()->release_date)->toBeNull()
        ->and($past->refresh()->release_date)->toBe('2026-10-01');
});

test('trailers are looked up once and again after a week without a result', function () {
    $found = Movie::factory()->create(['tmdb_id' => '1', 'release_date' => '2027-01-07']);
    $unknown = Movie::factory()->create(['tmdb_id' => '2', 'release_date' => '2027-01-14']);
    Movie::factory()->create(['tmdb_id' => null, 'release_date' => '2027-01-14']);
    Http::fake([
        'api.kinocheck.com/*tmdb_id=1&*' => Http::response(['trailer' => ['youtube_video_id' => 'abcdefghij1']]),
        'api.kinocheck.com/*tmdb_id=2&*' => Http::response(['error' => 'not found']),
    ]);

    expect(app(ReleaseUpdater::class)->refreshTrailers())->toBeFalse();
    app(ReleaseUpdater::class)->refreshTrailers();
    Http::assertSentCount(2);

    $this->travel(8)->days();
    app(ReleaseUpdater::class)->refreshTrailers();
    Http::assertSentCount(3);
    expect($found->refresh()->trailer)->toBe('abcdefghij1')
        ->and($unknown->refresh()->trailer)->toBeNull();
});

test('a film KinoCheck fails on does not hold up the others', function () {
    Movie::factory()->create(['tmdb_id' => '1', 'release_date' => '2027-01-07']);
    $next = Movie::factory()->create(['tmdb_id' => '2', 'release_date' => '2027-01-14']);
    Http::fake([
        'api.kinocheck.com/*tmdb_id=1&*' => Http::response('broken', 500),
        'api.kinocheck.com/*tmdb_id=2&*' => Http::response(['trailer' => ['youtube_video_id' => 'abcdefghij2']]),
    ]);

    expect(fn () => app(ReleaseUpdater::class)->refreshTrailers())->toThrow(CinemaException::class);
    app(ReleaseUpdater::class)->refreshTrailers();

    expect($next->refresh()->trailer)->toBe('abcdefghij2');
});
