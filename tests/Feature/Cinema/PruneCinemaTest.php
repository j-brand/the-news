<?php

use App\Models\CinemaFilm;
use App\Models\Movie;
use App\Models\MovieWatch;
use App\Models\Screening;

test('films that are over go, unless they are on a list or still running', function () {
    $this->travel(-10)->weeks();
    $past = ['release_date' => now()->toDateString()];
    $over = Movie::factory()->create($past);
    Screening::factory()->for(CinemaFilm::factory()->for($over))->create();
    $watched = MovieWatch::factory()->for(Movie::factory()->state($past))->create()->movie;
    $running = Movie::factory()->create($past);
    $film = CinemaFilm::factory()->for($running)->create();
    Screening::factory()->for($film)->create();
    $this->travelBack();
    Screening::factory()->for($film)->create();
    $upcoming = Movie::factory()->create();

    $this->artisan('maintenance:prune')->assertSuccessful();

    expect(Movie::query()->pluck('id')->sort()->values()->all())->toBe([$watched->id, $running->id, $upcoming->id])
        ->and(Screening::query()->count())->toBe(1);
});
