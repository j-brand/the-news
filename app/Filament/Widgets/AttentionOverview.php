<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\AdminOnly;
use App\Filament\Pages\DevicesAndTelegram;
use App\Filament\Pages\Interests;
use App\Filament\Pages\ModelsAndBudget;
use App\Filament\Resources\FailedJobs\FailedJobResource;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Models\Feed;
use App\Models\User;
use App\Services\Ai\AiBudget;
use App\Services\Ai\LanguageModel;
use App\Services\Cinema\CinemaSettings;
use App\Support\OperationsStatus;
use Filament\Widgets\Widget;

/**
 * What needs a look, each with the page that helps. Without any, it says so.
 */
class AttentionOverview extends Widget
{
    use AdminOnly;

    /** Share of the monthly budget from which on it is mentioned. */
    private const float BUDGET_WARNING = 0.8;

    protected static ?int $sort = 0;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.attention-overview';

    /**
     * @return array{notices: list<array{color: string, heading: string, description: string|null, url: string|null}>}
     */
    protected function getViewData(): array
    {
        /** @var User $user */
        $user = auth()->user();

        return ['notices' => [
            ...(self::isAdmin() ? $this->operations() : []),
            ...$this->feeds($user),
            ...(app(LanguageModel::class)->available() ? $this->claude($user) : []),
        ]];
    }

    /**
     * @return list<array{color: string, heading: string, description: string|null, url: string|null}>
     */
    private function operations(): array
    {
        $status = app(OperationsStatus::class);
        $failed = $status->failedJobs();
        $notices = [];

        if ($status->schedulerIsStale()) {
            $notices[] = self::notice('danger', __('The scheduler is not running'), __('No feeds are fetched and no digests written until it runs again.'));
        } elseif (($overdue = $status->overdueFeeds()) > 0) {
            // Without the scheduler every feed is overdue: only the cause counts then.
            $notices[] = self::notice('warning', trans_choice(':count feed is overdue|:count feeds are overdue', $overdue), __('The queue does not keep up with fetching.'));
        }

        if ($status->queueIsStuck()) {
            $notices[] = self::notice('warning', __('Jobs have been waiting for more than ten minutes'), __('Check whether the queue worker is running.'));
        }

        if ($failed > 0) {
            $notices[] = self::notice('danger', trans_choice(':count job failed in the last 24 hours|:count jobs failed in the last 24 hours', $failed), null, FailedJobResource::getUrl());
        }

        foreach (app(CinemaSettings::class)->staleSources() as $source) {
            $notices[] = $source === CinemaSettings::PROGRAM
                ? self::notice('warning', __('The cinema programme is out of date'), __('The cinema website has not been readable for two days. It may have been rebuilt.'))
                : self::notice('warning', __('The film releases are out of date'), __('Wikidata has not answered for two days.'));
        }

        return $notices;
    }

    /**
     * @return list<array{color: string, heading: string, description: string|null, url: string|null}>
     */
    private function feeds(User $user): array
    {
        $feeds = $user->feedsWithProblems();

        if ($feeds->isEmpty()) {
            return [];
        }

        $names = $feeds->take(3)->map(fn (Feed $feed): string => $feed->displayTitle())->implode(', ');

        return [self::notice(
            'warning',
            trans_choice(':count feed brings nothing any more|:count feeds bring nothing any more', $feeds->count()),
            $feeds->count() > 3 ? $names.' …' : $names,
            SubscriptionResource::getUrl('index', ['tab' => ListSubscriptions::PROBLEMS_TAB]),
        )];
    }

    /**
     * @return list<array{color: string, heading: string, description: string|null, url: string|null}>
     */
    private function claude(User $user): array
    {
        $settings = $user->aiSettings();
        $rates = $user->folders()->where('ai_enabled', true)->exists();
        $writes = $settings['my_feed_digest'] || $user->folders()->where('digest_enabled', true)->exists();
        $notices = [];

        if ($rates || $writes) {
            $budget = app(AiBudget::class);

            if (! $budget->allows($user)) {
                $notices[] = self::notice('danger', __('The monthly budget for Claude is used up'), __('No ratings and digests until the next month or a higher budget.'), ModelsAndBudget::getUrl());
            } elseif ($budget->spentThisMonth($user) >= $settings['budget_usd'] * self::BUDGET_WARNING) {
                $notices[] = self::notice('warning', __('The monthly budget for Claude is almost used up'), null, ModelsAndBudget::getUrl());
            }
        }

        if ($rates && $settings['interests'] === '') {
            $notices[] = self::notice('info', __('Claude does not know your interests yet'), __('It rates new articles, but has nothing to rate them against.'), Interests::getUrl());
        }

        if ($settings['my_feed_digest'] && $settings['my_feed_digest_push'] && ! $user->canReceive('webpush')) {
            $notices[] = self::notice('info', __('No device for the digest push'), __('The push notification for the My feed digest is on, but no device is registered.'), DevicesAndTelegram::getUrl());
        }

        return $notices;
    }

    /**
     * @return array{color: string, heading: string, description: string|null, url: string|null}
     */
    private static function notice(string $color, string $heading, ?string $description = null, ?string $url = null): array
    {
        return ['color' => $color, 'heading' => $heading, 'description' => $description, 'url' => $url];
    }
}
