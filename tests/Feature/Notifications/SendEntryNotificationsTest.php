<?php

use App\Jobs\SendEntryNotifications;
use App\Models\Entry;
use App\Models\User;
use App\Notifications\EntriesMatched;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    config(['services.telegram-bot-api.token' => 'test-token']);
});

test('matched entries are sent once per channel, also when the job runs again', function () {
    $user = User::factory()->create(['telegram_chat_id' => '12345']);
    $entries = Entry::factory()->count(2)->create();
    $job = new SendEntryNotifications($user->id, 'telegram', $entries->pluck('id')->all());

    $job->handle();
    $job->handle();

    Notification::assertSentToTimes($user, EntriesMatched::class, 1);
    Notification::assertSentTo($user, EntriesMatched::class, fn (EntriesMatched $n) => $n->entries->count() === 2);
});

test('nothing is sent when the channel is not set up', function () {
    $user = User::factory()->create(['telegram_chat_id' => null]);

    (new SendEntryNotifications($user->id, 'telegram', [Entry::factory()->create()->id]))->handle();

    Notification::assertNothingSent();
    $this->assertDatabaseCount('entry_notifications', 0);
});

test('telegram messages escape titles from feeds', function () {
    $entry = Entry::factory()->create(['title' => 'Tom & Jerry <script>alert(1)</script>', 'url' => 'https://example.org/?a=1&b=2']);
    $user = User::factory()->create(['telegram_chat_id' => '12345']);

    $text = (new EntriesMatched(collect([$entry->load('feed')]), 'telegram'))->toTelegram($user)->getPayloadValue('text');

    expect($text)
        ->toContain('Tom &amp; Jerry &lt;script&gt;')
        ->toContain('href="https://example.org/?a=1&amp;b=2"')
        ->not->toContain('<script>');
});
