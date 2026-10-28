<?php

namespace App\Filament\Widgets;

use App\Enums\FeedType;
use App\Filament\Concerns\AdminOnly;
use App\Models\Feed;
use Carbon\CarbonImmutable;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * State of the installation for admins: failed jobs, queue, overdue feeds,
 * scheduler and database size.
 */
class OperationsOverview extends StatsOverviewWidget
{
    use AdminOnly;

    public const string HEARTBEAT_KEY = 'scheduler:heartbeat';

    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        return self::isAdmin();
    }

    /**
     * @return list<Stat>
     */
    protected function getStats(): array
    {
        $failed = DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count();
        $queued = DB::table('jobs')->count();
        $oldest = DB::table('jobs')->min('available_at');
        $overdue = Feed::query()->due()->where('type', '!=', FeedType::Saved)
            ->where('next_check_at', '<', now()->subMinutes(15))->count();
        $waiting = $oldest !== null
            ? __('oldest waiting since :time', ['time' => CarbonImmutable::createFromTimestamp((int) $oldest)->diffForHumans()])
            : null;
        $heartbeat = Cache::get(self::HEARTBEAT_KEY);
        $lastRun = is_string($heartbeat) ? CarbonImmutable::parse($heartbeat) : null;
        /** @var object{size: string} $size */
        $size = DB::selectOne('SELECT pg_size_pretty(pg_database_size(current_database())) AS size');

        return [
            Stat::make(__('Failed jobs (24 h)'), (string) $failed)
                ->color($failed > 0 ? 'danger' : 'success'),
            Stat::make(__('Queued jobs'), (string) $queued)
                ->description(is_string($waiting) ? $waiting : null)
                ->color($oldest !== null && (int) $oldest < now()->subMinutes(10)->getTimestamp() ? 'warning' : 'gray'),
            Stat::make(__('Overdue feeds'), (string) $overdue)
                ->color($overdue > 0 ? 'warning' : 'success'),
            Stat::make(__('Scheduler'), $lastRun?->diffForHumans() ?? __('never'))
                ->color($lastRun === null || $lastRun->lessThan(now()->subMinutes(5)) ? 'danger' : 'success'),
            Stat::make(__('Database size'), $size->size),
        ];
    }
}
