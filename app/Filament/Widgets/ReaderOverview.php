<?php

namespace App\Filament\Widgets;

use App\Models\User;
use App\Models\UserEntry;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Dashboard numbers of the signed-in user: unread and new today.
 */
class ReaderOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    /**
     * Side by side on phones as well.
     *
     * @var int|array<string, int>|null
     */
    protected int|array|null $columns = ['default' => 2, 'lg' => 2];

    /**
     * @return list<Stat>
     */
    protected function getStats(): array
    {
        /** @var User $user */
        $user = auth()->user();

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
        ];
    }
}
