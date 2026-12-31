<?php

use App\Models\CinemaFilm;
use App\Models\Movie;
use App\Models\MovieWatch;
use App\Services\Cinema\MovieMatcher;

/**
 * @param  array<string, mixed>  $release
 * @param  array<string, mixed>  $film
 */
function isMatched(array $release, array $film): bool
{
    $movie = Movie::factory()->create(['wikidata_id' => 'Q1', 'release_date' => null, ...$release]);
    $film = CinemaFilm::factory()->make(['movie_id' => null, ...$film]);
    app(MovieMatcher::class)->assign($film);

    return $film->movie_id === $movie->id;
}

test('a film is matched by title and one more fact', function (array $release, array $film, bool $expected) {
    expect(isMatched($release, $film))->toBe($expected);
})->with([
    'addition in the title, same director' => [
        ['title' => 'Carrie', 'directors' => ['Brian De Palma']],
        ['title' => 'Carrie - Best of Cinema', 'directors' => ['Brian de Palma']],
        true,
    ],
    'original title without accents' => [
        ['title' => 'Die Komödie', 'original_title' => 'Comédie Française', 'directors' => ['Bertrand Usclat']],
        ['title' => 'Comedie Francaise', 'directors' => ['Martin Darondeau', 'Bertrand Usclat']],
        true,
    ],
    'same title, other director' => [
        ['title' => 'Legend', 'directors' => ['Ridley Scott'], 'runtime_min' => 131],
        ['title' => 'Legend', 'directors' => ['Brian Helgeland'], 'runtime_min' => 131],
        false,
    ],
    'no director, starts in the same week' => [
        ['title' => 'Fjord', 'release_date' => '2027-01-07', 'directors' => ['Cristian Mungiu']],
        ['title' => 'Fjord', 'starts_on' => '2027-01-10'],
        true,
    ],
    'no director, same running time' => [
        ['title' => 'Ink', 'release_date' => '2027-02-25', 'runtime_min' => 117],
        ['title' => 'Ink', 'starts_on' => '2027-01-14', 'runtime_min' => 116],
        true,
    ],
    'nothing but the title' => [
        ['title' => 'Drive', 'release_date' => '2027-02-25'],
        ['title' => 'Drive'],
        false,
    ],
    'similar title' => [
        ['title' => 'Angry Birds 2', 'directors' => ['John Rice']],
        ['title' => 'Angry Birds 3 - Der Film', 'directors' => ['John Rice']],
        false,
    ],
]);

test('a later match takes the users lists along', function () {
    $film = CinemaFilm::factory()->create(['title' => 'Fjord', 'directors' => ['Cristian Mungiu']]);
    $own = $film->movie;
    $release = Movie::factory()->create(['wikidata_id' => 'Q1', 'title' => 'Fjord', 'directors' => ['Cristian Mungiu']]);
    $moved = MovieWatch::factory()->for($own)->create();
    // Taken off the list of the release later than put on the one of the other: stays off.
    $newer = MovieWatch::factory()->for($release)->create(['is_watched' => false, 'changed_at' => now()]);
    MovieWatch::factory()->for($own)->create(['user_id' => $newer->user_id, 'changed_at' => now()->subHour()]);

    app(MovieMatcher::class)->assignOpen();

    expect($film->refresh()->movie_id)->toBe($release->id)
        ->and(Movie::query()->whereKey($own->id)->exists())->toBeFalse()
        ->and($moved->refresh()->movie_id)->toBe($release->id)
        ->and(MovieWatch::query()->where('user_id', $newer->user_id)->sole()->is_watched)->toBeFalse();
});
