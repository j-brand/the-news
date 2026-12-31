<?php

namespace App\Services\Cinema;

use App\Models\Movie;
use App\Models\MovieWatch;
use App\Models\User;
use App\Notifications\CinemaWeekly;
use App\Notifications\MovieShowtimesAvailable;
use App\Notifications\MoviesReleased;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Decides which push messages of the cinema section a user gets now. Called
 * every few minutes; what was sent is recorded, so nothing comes twice.
 */
class CinemaNotifier
{
    /** Nothing arrives at night (user's time zone). */
    private const int FROM_HOUR = 9;

    private const int TO_HOUR = 21;

    private const int WEEKLY_HOUR = 18;

    public function __construct(private readonly CinemaSettings $cinema) {}

    public function notify(User $user): void
    {
        $now = CarbonImmutable::now($user->timezone);

        if ($now->hour < self::FROM_HOUR || $now->hour >= self::TO_HOUR || ! $user->canReceive('webpush')) {
            return;
        }

        $settings = $user->cinemaSettings();

        if ($settings['watched_push']) {
            $this->showtimes($user);
            $this->releases($user, $now);
        }

        if ($settings['weekly_push'] && $now->isWednesday() && $now->hour >= self::WEEKLY_HOUR) {
            $this->weekly($user, $now);
        }
    }

    /**
     * The first showtimes of films on the user's list.
     */
    private function showtimes(User $user): void
    {
        $watches = $this->watches($user)
            ->whereNull('showtimes_notified_at')
            ->whereHas('movie.cinemaFilms.screenings', fn (Builder $screenings) => $screenings->where('starts_at', '>', now()))
            ->get();

        $this->send($user, $watches, 'showtimes_notified_at', fn (Collection $movies) => new MovieShowtimesAvailable($movies, $this->cinema->name()));
    }

    /**
     * Films on the user's list that start today.
     */
    private function releases(User $user, CarbonImmutable $now): void
    {
        $watches = $this->watches($user)
            ->with('movie.cinemaFilms')
            ->whereNull('release_notified_at')
            // Put on the list today: the user has just seen the date.
            ->where('changed_at', '<', $now->startOfDay()->utc())
            ->get()
            ->filter(fn (MovieWatch $watch): bool => $watch->movie->startsOn() === $now->toDateString());

        $this->send($user, $watches, 'release_notified_at', fn (Collection $movies) => new MoviesReleased($movies));
    }

    /**
     * What starts from Thursday on: first at the cinema, then elsewhere.
     */
    private function weekly(User $user, CarbonImmutable $now): void
    {
        $from = $now->addDay()->startOfDay();
        $to = $from->addWeek();

        $atCinema = Movie::query()
            ->with('cinemaFilms')
            ->whereHas('cinemaFilms.screenings', fn (Builder $screenings) => $screenings->where('starts_at', '>=', $from->utc())->where('starts_at', '<', $to->utc()))
            ->whereDoesntHave('cinemaFilms.screenings', fn (Builder $screenings) => $screenings->where('starts_at', '<', $from->utc()))
            ->orderBy('title')
            ->get();
        $elsewhere = Movie::query()
            ->with('cinemaFilms')
            ->where('release_date', '>=', $from->toDateString())
            ->where('release_date', '<', $to->toDateString())
            ->whereKeyNot($atCinema->modelKeys())
            ->orderBy('release_date')
            ->orderBy('title')
            ->get();

        if (($atCinema->isEmpty() && $elsewhere->isEmpty())
            || ! Cache::add("cinema:weekly:{$user->id}:{$now->format('o-W')}", true, now()->addDays(8))) {
            return;
        }

        $user->notify(new CinemaWeekly($this->cinema->name(), self::titles($atCinema), self::titles($elsewhere)));
    }

    /**
     * @param  Collection<int, Movie>  $movies
     * @return list<string>
     */
    private static function titles(Collection $movies): array
    {
        return array_values($movies->map(fn (Movie $movie): string => $movie->displayTitle())->all());
    }

    /**
     * @return Builder<MovieWatch>
     */
    private function watches(User $user): Builder
    {
        return MovieWatch::query()->with('movie')->where('user_id', $user->id)->where('is_watched', true);
    }

    /**
     * One message for all films. Queued in the transaction that records it: either both or neither.
     *
     * @param  Collection<int, MovieWatch>  $watches
     * @param  callable(Collection<int, Movie>): (MovieShowtimesAvailable|MoviesReleased)  $message
     */
    private function send(User $user, Collection $watches, string $column, callable $message): void
    {
        if ($watches->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($user, $watches, $column, $message): void {
            MovieWatch::query()->whereKey($watches->modelKeys())->update([$column => now()]);
            $user->notify($message(new Collection($watches->map(fn (MovieWatch $watch): Movie => $watch->movie)->all())));
        });
    }
}
