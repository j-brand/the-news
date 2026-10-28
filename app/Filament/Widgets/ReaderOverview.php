<?php

namespace App\Filament\Widgets;

use App\Enums\FeedHealth;
use App\Models\Feed;
use App\Models\User;
use App\Models\UserEntry;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Dashboard numbers of the signed-in user: unread, new today, feeds with problems.
 */
class ReaderOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 0;

    /**
     * @return list<Stat>
     */
    protected function getStats(): array
    {
        /** @var User $user */
        $user = auth()->user();
        $feeds = Feed::query()->whereIn('id', $user->subscriptions()->select('feed_id'));
        $problems = (clone $feeds)->whereIn('health', [FeedHealth::Error, FeedHealth::Dead])->count();
        $warnings = (clone $feeds)->where('health', FeedHealth::Warning)->count();

        return [
            Stat::make(__('Unread articles'), (string) UserEntry::query()
                ->where('user_id', $user->id)
                ->where('is_read', false)
                ->where('is_hidden', false)
                ->whereIn('feed_id', $user->subscriptions()->select('feed_id'))
                ->count()),
            Stat::make(__('New in the last 24 hours'), (string) UserEntry::query()
                ->where('user_id', $user->id)
                ->where('created_at', '>=', now()->subDay())
                ->count()),
            Stat::make(__('Feeds with problems'), (string) $problems)
                ->description(trans_choice(':count more with warnings|:count more with warnings', $warnings, ['count' => $warnings]))
                ->color($problems > 0 ? 'danger' : ($warnings > 0 ? 'warning' : 'success')),
        ];
    }
}
