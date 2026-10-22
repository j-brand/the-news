<?php

namespace App\Services\Feeds\Scheduling;

use Carbon\CarbonImmutable;

/**
 * Adaptive polling: busy feeds are checked more often, quiet ones less, and
 * failing ones back off exponentially. All values are minutes.
 */
class IntervalCalculator
{
    /**
     * @param  list<CarbonImmutable>  $recentPublished  publish dates of the latest entries (any order)
     */
    public function afterSuccess(int $current, int $newEntries, array $recentPublished, ?int $serverMinimum = null): int
    {
        $adapted = $newEntries > 0 ? $current * 0.8 : $current * 1.25;

        $typicalGap = $this->medianGapMinutes($recentPublished);
        if ($typicalGap !== null) {
            // Aim for roughly two checks per typical gap between posts.
            $adapted = ($adapted + $typicalGap / 2) / 2;
        }

        return $this->clamp((int) round($adapted), $serverMinimum);
    }

    public function afterFailure(int $current, int $consecutiveFailures, ?float $jitter = null): int
    {
        $backoff = $current * (2 ** min($consecutiveFailures, 10));
        $jitter ??= mt_rand(-100, 100) / 1000;

        return $this->clamp((int) round($backoff * (1 + $jitter)));
    }

    public function clamp(int $minutes, ?int $serverMinimum = null): int
    {
        $min = max((int) config('thenews.fetch.min_interval_min'), $serverMinimum ?? 0);
        $max = (int) config('thenews.fetch.max_interval_min');

        return max($min, min($max, $minutes));
    }

    /**
     * @param  list<CarbonImmutable>  $dates
     */
    private function medianGapMinutes(array $dates): ?float
    {
        if (count($dates) < 3) {
            return null;
        }

        usort($dates, fn (CarbonImmutable $a, CarbonImmutable $b) => $b <=> $a);

        $gaps = [];
        for ($i = 1, $n = count($dates); $i < $n; $i++) {
            $gaps[] = $dates[$i - 1]->diffInMinutes($dates[$i], absolute: true);
        }

        sort($gaps);
        $middle = intdiv(count($gaps), 2);

        return count($gaps) % 2 === 1 ? $gaps[$middle] : ($gaps[$middle - 1] + $gaps[$middle]) / 2;
    }
}
