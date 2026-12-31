<?php

use App\Models\CinemaFilm;
use App\Models\Movie;
use App\Models\MovieWatch;
use App\Models\Screening;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['thenews.cinema.url' => 'https://kino.example', 'thenews.cinema.name' => 'Lichtspiele']);
    $this->travelTo(Carbon::parse('2027-01-01 12:00:00'));
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

function watchMovie(int $movieId, bool $value, ?CarbonInterface $at = null): void
{
    test()->postJson(route('api.v1.mutations'), [
        'client_now' => now()->toIso8601ZuluString('millisecond'),
        'mutations' => [[
            'id' => (string) Str::uuid(),
            'type' => 'movie.watch',
            'client_ts' => ($at ?? now())->toIso8601ZuluString('millisecond'),
            'movie_id' => $movieId,
            'value' => $value,
        ]],
    ])->assertOk();
}

test('guests get 401', function () {
    auth()->logout();
    $this->getJson(route('api.v1.cinema'))->assertUnauthorized();
});

test('a film combines release, cinema and screenings that are left today', function () {
    $movie = Movie::factory()->create(['wikidata_id' => 'Q1', 'title' => 'Fjord', 'release_date' => '2027-01-07', 'summary' => 'Film von 2026', 'cast' => ['Renate Reinsve']]);
    $original = CinemaFilm::factory()->for($movie)->create(['description' => 'English text', 'poster_url' => 'https://kino.example/p_1.jpg']);
    $german = CinemaFilm::factory()->for($movie)->create(['description' => 'Deutscher Text', 'starts_on' => '2027-01-05']);
    Screening::factory()->for($original)->create(['starts_at' => '2027-01-05 19:00:00', 'version' => 'OV']);
    Screening::factory()->for($german)->create(['starts_at' => '2027-01-05 16:00:00']);
    Screening::factory()->for($german)->create(['starts_at' => '2026-12-31 16:00:00']);
    Movie::factory()->create(['wikidata_id' => 'Q2', 'release_date' => '2026-11-01']);

    $movies = $this->getJson(route('api.v1.cinema'))->assertOk()->json('movies');

    expect($movies)->toHaveCount(1)
        ->and($movies[0])->toMatchArray([
            'title' => 'Fjord', 'starts_on' => '2027-01-05', 'release_date' => '2027-01-07', 'cinema_from' => '2027-01-05',
            'summary' => 'Deutscher Text', 'cast' => ['Renate Reinsve'], 'is_watched' => false,
        ])
        // Through the image proxy, not from the cinema's server.
        ->and($movies[0]['poster_url'])->toContain('/img/')
        ->and(array_column($movies[0]['screenings'], 'version'))->toBe([null, 'OV']);
});

test('the title of the cinema stands in for a missing German one', function (string $wikidata, string $cinema, string $shown) {
    CinemaFilm::factory()->for(Movie::factory()->state(['title' => $wikidata]))->create(['title' => $cinema]);

    expect($this->getJson(route('api.v1.cinema'))->json('movies.0.title'))->toBe($shown);
})->with([
    'no German title' => ['The Debut', 'Das Debüt', 'Das Debüt'],
    'other spelling' => ['Comédie Française', 'Comedie Francaise', 'Comédie Française'],
    'additions' => ['Carrie', 'Carrie - Best of Cinema', 'Carrie'],
]);

test('the bootstrap tells when the films changed', function () {
    $revision = fn (): ?string => $this->getJson(route('api.v1.bootstrap'))->assertOk()->json('cinema.rev');
    $movie = Movie::factory()->create();
    $before = $revision();
    expect($revision())->toBe($before)
        ->and($this->getJson(route('api.v1.cinema'))->json('rev'))->toBe($before);

    watchMovie($movie->id, true);
    $watched = $revision();
    expect($watched)->not->toBe($before);

    Screening::factory()->for(CinemaFilm::factory()->for($movie))->create();
    expect($revision())->not->toBe($watched);
});

test('without a cinema the section does not exist', function () {
    config(['thenews.cinema.url' => '']);

    $this->getJson(route('api.v1.cinema'))->assertNotFound();
    expect($this->getJson(route('api.v1.bootstrap'))->json('cinema'))->toBeNull();
});

test('the list is private, and the last change wins', function () {
    $movie = Movie::factory()->create();
    MovieWatch::factory()->for($movie)->create();
    $isWatched = fn (): bool => $this->getJson(route('api.v1.cinema'))->json('movies.0.is_watched');
    expect($isWatched())->toBeFalse();

    watchMovie($movie->id, true, now()->subMinutes(10));
    expect($isWatched())->toBeTrue();

    watchMovie($movie->id, false, now()->subMinutes(5));
    // Arrives late from a device that was offline.
    watchMovie($movie->id, true, now()->subMinutes(7));
    expect($isWatched())->toBeFalse();
});

test('a film that is gone does not block the other changes', function () {
    watchMovie(999999, true);

    expect(MovieWatch::query()->count())->toBe(0);
});

test('showtimes known when the film is put on the list are no news', function () {
    $known = Screening::factory()->create()->cinemaFilm->movie_id;
    $open = Movie::factory()->create()->id;

    watchMovie($known, true);
    watchMovie($open, true);

    expect(MovieWatch::query()->where('movie_id', $known)->sole()->showtimes_notified_at)->not->toBeNull()
        ->and(MovieWatch::query()->where('movie_id', $open)->sole()->showtimes_notified_at)->toBeNull();
});
