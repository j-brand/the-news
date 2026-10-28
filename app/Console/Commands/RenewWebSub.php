<?php

namespace App\Console\Commands;

use App\Jobs\WebSubSubscribeJob;
use App\Models\Feed;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('websub:renew')]
#[Description('Renew expiring WebSub subscriptions and end those of feeds nobody follows')]
class RenewWebSub extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $renew = Feed::query()
            ->where('websub_state', 'active')
            ->where('websub_expires_at', '<', now()->addDays(2))
            ->whereHas('subscriptions')
            ->pluck('id');
        $end = Feed::query()
            ->whereIn('websub_state', ['active', 'pending'])
            ->whereDoesntHave('subscriptions')
            ->pluck('id');

        $renew->each(fn (int $id) => WebSubSubscribeJob::dispatch($id));
        $end->each(fn (int $id) => WebSubSubscribeJob::dispatch($id, 'unsubscribe'));

        $this->components->info("Renewing {$renew->count()}, ending {$end->count()} subscription(s).");

        return self::SUCCESS;
    }
}
