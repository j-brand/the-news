<?php

namespace App\Console\Commands;

use App\Models\Feed;
use App\Services\Feeds\FeedRefresher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('feeds:refresh {feed : Feed id}')]
#[Description('Fetch one feed synchronously and print the outcome (debugging aid)')]
class RefreshFeed extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(FeedRefresher $refresher): int
    {
        $id = $this->argument('feed');

        if (! is_numeric($id)) {
            $this->components->error('Feed id must be numeric.');

            return self::FAILURE;
        }

        $feed = Feed::query()->whereKey((int) $id)->firstOrFail();
        $outcome = $refresher->refresh($feed);
        $feed->refresh();

        $this->components->twoColumnDetail('Outcome', $outcome->value);
        $this->components->twoColumnDetail('HTTP', (string) $feed->last_http_status);
        $this->components->twoColumnDetail('Health', $feed->health->value);
        $this->components->twoColumnDetail('Next check', (string) $feed->next_check_at);
        $this->components->twoColumnDetail('Error', $feed->last_error ?? '-');

        return self::SUCCESS;
    }
}
