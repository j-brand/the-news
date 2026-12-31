<?php

use App\Models\CinemaFilm;
use App\Models\Movie;
use App\Models\User;
use App\Services\Cinema\CinemaException;
use App\Services\Cinema\MoviePosters;
use App\Services\Images\ImageProxy;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['thenews.cinema.url' => 'https://kino.example', 'thenews.cinema.tmdb_key' => 'secret-key']);
});

function release(string $wikidataId, array $attributes = []): Movie
{
    return Movie::factory()->create(['wikidata_id' => $wikidataId, 'summary' => 'Film von 2026', ...$attributes]);
}

test('films get poster and description, by number or by Wikidata id', function () {
    $byNumber = release('Q1', ['tmdb_id' => '11']);
    $byWikidata = release('Q2');
    $unknown = release('Q3', ['tmdb_id' => '13']);
    // The cinema has a poster of its own.
    CinemaFilm::factory()->for(release('Q4', ['tmdb_id' => '14']))->create(['poster_url' => 'https://kino.example/p.jpg']);
    Http::fake([
        'api.themoviedb.org/3/movie/11?*' => Http::response(['poster_path' => '/abc.jpg', 'overview' => 'Ein Sturm.']),
        'api.themoviedb.org/3/find/Q2?*' => Http::response(['movie_results' => [['poster_path' => '/../evil', 'overview' => '']]]),
        'api.themoviedb.org/3/movie/13?*' => Http::response(['status_code' => 34], 404),
    ]);

    expect(app(MoviePosters::class)->refresh())->toBeFalse();
    app(MoviePosters::class)->refresh();

    Http::assertSentCount(3);
    expect($byNumber->refresh())->tmdb_poster->toBe('/abc.jpg')->tmdb_overview->toBe('Ein Sturm.')
        ->and($byWikidata->refresh())->tmdb_poster->toBeNull()->tmdb_overview->toBeNull()
        ->and($unknown->refresh()->tmdb_checked_at)->not->toBeNull();

    $movies = collect($this->actingAs(User::factory()->create())->getJson(route('api.v1.cinema'))->json('movies'))->keyBy('id');
    expect($movies[$byNumber->id]['summary'])->toBe('Ein Sturm.')
        ->and($movies[$byNumber->id]['poster_url'])->toBe(app(ImageProxy::class)->url('https://image.tmdb.org/t/p/w500/abc.jpg'))
        ->and($movies[$byWikidata->id]['summary'])->toBe('Film von 2026');
});

test('a refused key leaves everything as it is and stays out of the message', function () {
    $movie = release('Q1', ['tmdb_id' => '11']);
    Http::fake(['api.themoviedb.org/*' => Http::response(['status_code' => 7], 401)]);

    expect(fn () => app(MoviePosters::class)->refresh())
        ->toThrow(fn (CinemaException $e) => expect($e->getMessage())->toContain('401')->not->toContain('secret-key'));
    expect($movie->refresh()->tmdb_checked_at)->toBeNull();
});

test('nothing is fetched or shown without a key, and what is there is deleted', function () {
    $movie = release('Q1', ['tmdb_id' => '11', 'tmdb_poster' => '/abc.jpg', 'tmdb_overview' => 'Ein Sturm.', 'tmdb_checked_at' => now()->subMonths(2)]);
    config(['thenews.cinema.tmdb_key' => '']);
    Http::fake();

    app(MoviePosters::class)->refresh();

    Http::assertNothingSent();
    expect($this->actingAs(User::factory()->create())->getJson(route('api.v1.cinema'))->json('movies.0.poster_url'))->toBeNull();
    $this->artisan('maintenance:prune')->assertSuccessful();
    expect($movie->refresh())->tmdb_poster->toBeNull()->tmdb_overview->toBeNull();
});

test('data of TMDB is not kept for longer than allowed', function () {
    $state = ['tmdb_poster' => '/abc.jpg'];
    $old = release('Q1', [...$state, 'tmdb_checked_at' => now()->subDays(151)]);
    $recent = release('Q2', [...$state, 'tmdb_checked_at' => now()->subDays(100)]);

    $this->artisan('maintenance:prune')->assertSuccessful();

    expect($old->refresh()->tmdb_poster)->toBeNull()
        ->and($recent->refresh()->tmdb_poster)->toBe('/abc.jpg');

    Http::fake(['image.tmdb.org/*' => Http::response('jpg', 200, ['Content-Type' => 'image/jpeg'])]);
    expect($this->get(app(ImageProxy::class)->url('https://image.tmdb.org/t/p/w500/abc.jpg'))->headers->get('Cache-Control'))->toContain('max-age=12960000');
});
