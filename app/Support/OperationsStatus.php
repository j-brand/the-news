<?php

namespace App\Support;

use App\Enums\FeedType;
use App\Models\Feed;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Whether the background work of the installation keeps up: failed jobs,
 * queue, scheduler and overdue feeds.
 */
class OperationsStatus
{
    /** Written by the scheduler every minute. */
    public const string HEARTBEAT_KEY = 'scheduler:heartbeat';

    public function failedJobs(): int
    {
        return DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count();
    }

    public function queuedJobs(): int
    {
        return DB::table('jobs')->count();
    }

    public function oldestJobAt(): ?CarbonImmutable
    {
        $oldest = DB::table('jobs')->min('available_at');

        return $oldest !== null ? CarbonImmutable::createFromTimestamp((int) $oldest) : null;
    }

    public function queueIsStuck(): bool
    {
        return $this->oldestJobAt()?->lessThan(now()->subMinutes(10)) ?? false;
    }

    public function schedulerLastRun(): ?CarbonImmutable
    {
        $heartbeat = Cache::get(self::HEARTBEAT_KEY);

        return is_string($heartbeat) ? CarbonImmutable::parse($heartbeat) : null;
    }

    public function schedulerIsStale(): bool
    {
        return $this->schedulerLastRun()?->lessThan(now()->subMinutes(5)) ?? true;
    }

    public function overdueFeeds(): int
    {
        return Feed::query()->due()
            ->where('type', '!=', FeedType::Saved)
            ->where('next_check_at', '<', now()->subMinutes(15))
            ->count();
    }
}
