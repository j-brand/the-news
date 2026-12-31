<?php

use App\Models\CinemaFilm;
use App\Models\Movie;
use App\Models\MovieWatch;
use App\Models\Screening;
use App\Models\User;
use App\Notifications\CinemaWeekly;
use App\Notifications\MovieShowtimesAvailable;
use App\Notifications\MoviesReleased;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    config(['thenews.cinema.url' => 'https://kino.example', 'thenews.cinema.name' => 'Lichtspiele']);
    Notification::fake();
    $this->user = User::factory()->create(['timezone' => 'Europe/Berlin']);
    $this->user->updatePushSubscription('https://fcm.googleapis.com/fcm/send/abc', 'key', 'token');
    // Monday, 13:00 in Berlin.
    $this->travelTo(Carbon::parse('2027-01-04 12:00:00'));
});

function watchedMovie(User $user, array $movie = []): Movie
{
    return MovieWatch::factory()->for($user)->for(Movie::factory()->state(['release_date' => null, ...$movie]))->create()->movie;
}

test('first showtimes of films on the list are announced once', function () {
    $fjord = watchedMovie($this->user, ['title' => 'Fjord']);
    Screening::factory()->for(CinemaFilm::factory()->for($fjord))->create();
    watchedMovie($this->user);
    Screening::factory()->create();

    $this->artisan('cinema:notify')->assertSuccessful();
    $this->artisan('cinema:notify')->assertSuccessful();

    Notification::assertSentToTimes($this->user, MovieShowtimesAvailable::class, 1);
    Notification::assertSentTo($this->user, MovieShowtimesAvailable::class, function (MovieShowtimesAvailable $notification) use ($fjord): bool {
        $message = $notification->toWebPush($this->user, $notification)->toArray();

        return $message['title'] === 'Spielzeiten: Lichtspiele'
            && $message['body'] === 'Fjord'
            && $message['data']['url'] === "/r/cinema/program/m/{$fjord->id}";
    });
});

test('a release is announced from nine o’clock on in the users time zone', function () {
    watchedMovie($this->user, ['title' => 'Fjord', 'release_date' => '2027-01-07']);
    // Only the cinema knows this one.
    CinemaFilm::factory()->for(watchedMovie($this->user, ['title' => 'Nordlicht']))->create(['starts_on' => '2027-01-07']);

    $this->travelTo(Carbon::parse('2027-01-07 07:45:00'));
    $this->artisan('cinema:notify');
    Notification::assertNothingSent();

    $this->travelTo(Carbon::parse('2027-01-07 08:00:00'));
    $this->artisan('cinema:notify');
    $this->artisan('cinema:notify');
    Notification::assertSentToTimes($this->user, MoviesReleased::class, 1);
    Notification::assertSentTo($this->user, MoviesReleased::class, fn (MoviesReleased $notification): bool => $notification->movies->pluck('title')->sort()->values()->all() === ['Fjord', 'Nordlicht']);
});

test('the weekly overview comes on wednesday evening, new films at the cinema first', function () {
    $running = CinemaFilm::factory()->for(Movie::factory()->state(['title' => 'Läuft schon', 'release_date' => null]))->create();
    Screening::factory()->for($running)->create(['starts_at' => '2027-01-03 19:00:00']);
    Screening::factory()->for($running)->create(['starts_at' => '2027-01-08 19:00:00']);
    Screening::factory()->for(CinemaFilm::factory()->for(Movie::factory()->state(['title' => 'Fjord', 'release_date' => '2027-01-07'])))->create(['starts_at' => '2027-01-07 19:00:00']);
    Movie::factory()->create(['title' => 'Werwulf', 'release_date' => '2027-01-07']);
    Movie::factory()->create(['title' => 'Übernächste Woche', 'release_date' => '2027-01-14']);

    $this->travelTo(Carbon::parse('2027-01-06 16:45:00'));
    $this->artisan('cinema:notify');
    Notification::assertNothingSent();

    $this->travelTo(Carbon::parse('2027-01-06 17:00:00'));
    $this->artisan('cinema:notify');
    $this->artisan('cinema:notify');
    Notification::assertSentToTimes($this->user, CinemaWeekly::class, 1);
    Notification::assertSentTo($this->user, CinemaWeekly::class, fn (CinemaWeekly $notification): bool => $notification->toWebPush($this->user, $notification)->toArray()['body'] === "Lichtspiele: Fjord\nAußerdem starten: Werwulf");
});

test('nothing is sent when turned off or without a cinema', function (array $settings, string $url) {
    config(['thenews.cinema.url' => $url]);
    $this->user->forceFill(['settings' => ['cinema' => $settings]])->save();
    $movie = watchedMovie($this->user, ['release_date' => '2027-01-06']);
    Screening::factory()->for(CinemaFilm::factory()->for($movie))->create(['starts_at' => '2027-01-07 19:00:00']);

    $this->travelTo(Carbon::parse('2027-01-06 17:00:00'));
    $this->artisan('cinema:notify')->assertSuccessful();

    Notification::assertNothingSent();
})->with([
    'turned off' => [['watched_push' => false, 'weekly_push' => false], 'https://kino.example'],
    'no cinema' => [[], ''],
]);
