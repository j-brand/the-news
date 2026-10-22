<?php

use App\Jobs\FetchFeedJob;
use App\Models\Feed;
use App\Models\Subscription;
use Illuminate\Support\Facades\Queue;

test('only due, enabled, subscribed feeds are queued', function () {
    Queue::fake();

    $due = Subscription::factory()->create()->feed;
    $never = Subscription::factory()->create()->feed;
    $never->forceFill(['next_check_at' => null])->save();
    $later = Subscription::factory()->create()->feed;
    $later->forceFill(['next_check_at' => now()->addHour()])->save();
    $disabled = Subscription::factory()->create()->feed;
    $disabled->forceFill(['disabled_at' => now()])->save();
    Feed::factory()->create(); // no subscribers

    $due->forceFill(['next_check_at' => now()->subMinute()])->save();

    $this->artisan('feeds:dispatch-due')->assertSuccessful();

    Queue::assertPushed(FetchFeedJob::class, 2);
    Queue::assertPushed(FetchFeedJob::class, fn ($job) => in_array($job->feedId, [$due->id, $never->id], true));
});
