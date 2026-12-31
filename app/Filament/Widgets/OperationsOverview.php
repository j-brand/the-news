<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\AdminOnly;
use App\Support\OperationsStatus;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;

/**
 * State of the installation for admins: failed jobs, queue, overdue feeds,
 * scheduler and database size.
 */
class OperationsOverview extends StatsOverviewWidget
{
    use AdminOnly;

    protected static ?int $sort = 2;

    public static function canView(): bool
    {
        return self::isAdmin();
    }

    /**
     * Side by side on phones as well.
     *
     * @var int|array<string, int>|null
     */
    protected int|array|null $columns = ['default' => 2, 'lg' => 5];

    /**
     * @return list<Stat>
     */
    protected function getStats(): array
    {
        $status = app(OperationsStatus::class);
        $failed = $status->failedJobs();
        $oldest = $status->oldestJobAt();
        $overdue = $status->overdueFeeds();
        /** @var object{size: string} $size */
        $size = DB::selectOne('SELECT pg_size_pretty(pg_database_size(current_database())) AS size');

        return [
            Stat::make(__('Failed jobs (24 h)'), (string) $failed)
                ->color($failed > 0 ? 'danger' : 'success'),
            Stat::make(__('Queued jobs'), (string) $status->queuedJobs())
                ->description($oldest !== null ? (string) __('oldest waiting since :time', ['time' => $oldest->diffForHumans()]) : null)
                ->color($status->queueIsStuck() ? 'warning' : 'gray'),
            Stat::make(__('Overdue feeds'), (string) $overdue)
                ->color($overdue > 0 ? 'warning' : 'success'),
            Stat::make(__('Scheduler'), $status->schedulerLastRun()?->diffForHumans() ?? __('never'))
                ->color($status->schedulerIsStale() ? 'danger' : 'success'),
            Stat::make(__('Database size'), $size->size),
        ];
    }
}
