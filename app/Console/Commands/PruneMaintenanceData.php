<?php

namespace App\Console\Commands;

use App\Services\Cinema\MoviePosters;
use Closure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('maintenance:prune')]
#[Description('Delete old fetch logs, sync bookkeeping, the notification log, AI usage, unused stories, old briefings and past films')]
class PruneMaintenanceData extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $days = (array) config('thenews.maintenance');

        $deleted = [
            'feed_fetch_logs' => DB::table('feed_fetch_logs')->where('started_at', '<', now()->subDays((int) $days['fetch_logs_days']))->delete(),
            'sync_mutations' => DB::table('sync_mutations')->where('applied_at', '<', now()->subDays((int) $days['sync_days']))->delete(),
            'sync_tombstones' => DB::table('sync_tombstones')->where('created_at', '<', now()->subDays((int) $days['sync_days']))->delete(),
            'entry_notifications' => DB::table('entry_notifications')->where('sent_at', '<', now()->subDays((int) $days['notifications_days']))->delete(),
            'ai_usages' => DB::table('ai_usages')->where('created_at', '<', now()->subMonths(13))->delete(),
            'digests' => DB::table('digests')->where('created_at', '<', now()->subDays(30))->delete(),
            // Stories nothing points to any more (their articles were purged).
            'stories' => DB::table('stories')
                ->where('last_entry_at', '<', now()->subDays(30))
                ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('user_entries')->whereColumn('user_entries.story_id', 'stories.id'))
                ->delete(),
            ...$this->pruneCinema(),
            'movies (TMDB)' => app(MoviePosters::class)->forgetOutdated(),
        ];

        foreach ($deleted as $table => $count) {
            $this->components->twoColumnDetail($table, (string) $count);
        }

        return self::SUCCESS;
    }

    /**
     * Past screenings (kept a little, they tell what is new at the cinema) and
     * films that are over and on nobody's list.
     *
     * @return array<string, int>
     */
    private function pruneCinema(): array
    {
        $over = now()->subWeeks(8)->toDateString();

        return [
            'screenings' => DB::table('screenings')->where('starts_at', '<', now()->subWeeks(8))->delete(),
            'cinema_films' => DB::table('cinema_films')
                ->where('created_at', '<', $over)
                ->where(fn ($query) => $query->whereNull('starts_on')->orWhere('starts_on', '<', $over))
                ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('screenings')->whereColumn('screenings.cinema_film_id', 'cinema_films.id'))
                ->whereNotExists(self::watched('cinema_films.movie_id'))
                ->delete(),
            'movies' => DB::table('movies')
                ->where('created_at', '<', $over)
                ->where(fn ($query) => $query->whereNull('release_date')->orWhere('release_date', '<', $over))
                ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('cinema_films')->whereColumn('cinema_films.movie_id', 'movies.id'))
                ->whereNotExists(self::watched('movies.id'))
                ->delete(),
        ];
    }

    private static function watched(string $column): Closure
    {
        return fn ($query) => $query->select(DB::raw(1))->from('movie_watches')->where('is_watched', true)->whereColumn('movie_watches.movie_id', $column);
    }
}
