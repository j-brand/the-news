<?php

use App\Jobs\FetchCinemaFilmJob;
use App\Jobs\RefreshCinemaProgramJob;
use App\Models\CinemaFilm;
use App\Models\Movie;
use App\Models\Screening;
use App\Services\Cinema\CinemaSettings;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['thenews.cinema.url' => 'https://kino.example', 'thenews.cinema.name' => 'Lichtspiele']);
    $this->travelTo(Carbon::parse('2027-01-01 12:00:00'));
    Queue::fake();
});

function fakeCinema(?string $program = null, ?string $preview = null): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake([
        'kino.example/programm*' => Http::response($program ?? fixtureBody('cinema/program.html')),
        'kino.example/vorschau' => Http::response($preview ?? fixtureBody('cinema/preview.html')),
        'kino.example/detail/*' => Http::response(fixtureBody('cinema/film.html')),
    ]);
}

function refreshProgram(): void
{
    app()->call([new RefreshCinemaProgramJob, 'handle']);
}

test('programme and preview are stored, versions of a film share a movie', function () {
    fakeCinema();
    refreshProgram();

    $films = CinemaFilm::query()->get()->keyBy('external_id');
    expect($films->keys()->sort()->values()->all())->toBe([100, 101, 102, 200, 201])
        ->and($films[100]->movie_id)->toBe($films[101]->movie_id)
        ->and($films[200]->starts_on)->toBe('2027-01-14')
        ->and(Screening::query()->count())->toBe(4)
        ->and(app(CinemaSettings::class)->staleSources())->toBe([CinemaSettings::RELEASES]);

    // The page of every film is read on its own, one after another.
    Queue::assertPushed(FetchCinemaFilmJob::class, 5);
});

test('another run changes nothing, a cancelled screening disappears', function () {
    fakeCinema();
    refreshProgram();
    $ids = Screening::query()->orderBy('starts_at')->pluck('id');
    refreshProgram();
    expect(Screening::query()->orderBy('starts_at')->pluck('id')->all())->toBe($ids->all());

    fakeCinema(program: str_replace('2027-01-05T20:15:00', '2027-01-05T21:15:00', fixtureBody('cinema/program.html')));
    refreshProgram();

    expect(Screening::query()->whereKey($ids[2])->exists())->toBeFalse()
        ->and(Screening::query()->count())->toBe(4);
});

test('a page without screenings keeps the programme and counts as an outage', function () {
    fakeCinema();
    refreshProgram();
    $this->travel(3)->days();
    fakeCinema(program: '<html><body><h1>Wartung</h1></body></html>');
    refreshProgram();

    expect(Screening::query()->count())->toBe(4)
        ->and(app(CinemaSettings::class)->staleSources())->toContain(CinemaSettings::PROGRAM);
});

test('a film taken off the preview loses its first day', function () {
    fakeCinema();
    refreshProgram();
    fakeCinema(preview: str_replace('/detail/201/', '/detail/299/', fixtureBody('cinema/preview.html')));
    refreshProgram();

    expect(CinemaFilm::query()->where('external_id', 201)->sole()->starts_on)->toBeNull();
});

test('the page of a film completes it and leads to its release', function () {
    $release = Movie::factory()->create(['wikidata_id' => 'Q1', 'title' => 'Der Leuchtturm', 'directors' => ['Anna Beispiel']]);
    $film = CinemaFilm::factory()->create(['external_id' => 100, 'title' => 'Der Leuchtturm']);
    fakeCinema();

    app()->call([new FetchCinemaFilmJob($film->id), 'handle']);

    expect($film->refresh())
        ->movie_id->toBe($release->id)
        ->runtime_min->toBe(121)
        ->details_fetched_at->not->toBeNull()
        ->and(Movie::query()->count())->toBe(1);
});
