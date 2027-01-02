<?php

use App\Filament\Pages\Digests;
use App\Filament\Resources\Folders\Pages\ListFolders;
use App\Jobs\GenerateDigestJob;
use App\Jobs\GenerateMyFeedDigestJob;
use App\Models\AiUsage;
use App\Models\Digest;
use App\Models\Folder;
use App\Models\Story;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\MyFeedDigestReady;
use App\Services\Ai\AiException;
use App\Services\Ai\AiResult;
use App\Services\Ai\DigestGenerator;
use App\Services\Ai\LanguageModel;
use App\Services\Images\ImageProxy;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FakeLanguageModel;

beforeEach(function () {
    Queue::fake();
    $this->model = new FakeLanguageModel;
    $this->app->instance(LanguageModel::class, $this->model);
    $this->user = User::factory()->create([
        'timezone' => 'Europe/Berlin',
        'settings' => ['ai' => ['interests' => 'Leipzig', 'digest_times' => ['07:00', '18:00']]],
    ]);
    $this->folder = Folder::factory()->for($this->user)->create(['name' => 'Nachrichten', 'digest_enabled' => true]);
    $this->feed = Subscription::factory()->for($this->user)->create(['folder_id' => $this->folder->id, 'title_override' => 'Tagesblatt'])->feed;
});

function folderSavedAt(Folder $folder, string $time): Folder
{
    DB::table('folders')->where('id', $folder->id)->update(['updated_at' => Carbon::parse($time)]);

    return $folder->refresh();
}

test('a briefing is due once one of the times has passed in the users time zone', function () {
    $folder = folderSavedAt($this->folder, '2026-12-09 05:00:00');
    $generator = app(DigestGenerator::class);

    // 06:30 in Berlin: the last time (18:00 yesterday) was before turning it on.
    $this->travelTo(Carbon::parse('2026-12-09 05:30:00'));
    expect($generator->isDue($folder, $this->user))->toBeFalse();

    // 07:05 in Berlin.
    $this->travelTo(Carbon::parse('2026-12-09 06:05:00'));
    expect($generator->isDue($folder, $this->user))->toBeTrue();

    Digest::query()->create(['user_id' => $this->user->id, 'folder_id' => $folder->id, 'period_start' => now()->subDay(), 'period_end' => now(), 'items' => []]);
    expect($generator->isDue($folder, $this->user))->toBeFalse();

    $this->travelTo(Carbon::parse('2026-12-09 17:05:00'));
    expect($generator->isDue($folder, $this->user))->toBeTrue();
});

test('a briefing covers the folders articles and keeps only ids that were sent', function () {
    $story = Story::query()->create(['user_id' => $this->user->id, 'label' => 'Haushaltsstreit', 'last_entry_at' => now()]);
    $a = deliver($this->user, $this->feed, ['title' => 'Koalition einigt sich'], ['story_id' => $story->id, 'relevance' => 3, 'ai_summary' => 'Einigung in der Nacht.']);
    $b = deliver($this->user, $this->feed, ['title' => 'Haushalt steht'], ['story_id' => $story->id, 'relevance' => 2]);
    deliver($this->user, $this->feed, ['title' => 'Versteckt'], ['is_hidden' => true]);
    deliver($this->user, $this->feed, ['title' => 'Von vorgestern'], ['created_at' => now()->subDays(3)]);
    deliver($this->user, Subscription::factory()->for($this->user)->create()->feed, ['title' => 'Anderer Ordner']);
    $foreign = deliver(User::factory()->create(), $this->feed, ['title' => 'Fremd']);
    $this->model->answer(['items' => [
        ['headline' => 'Haushalt geeinigt', 'text' => 'Die Koalition hat sich geeinigt.', 'entry_ids' => [$a->entry_id, $b->entry_id, $foreign->entry_id, 999999]],
        ['headline' => '  ', 'text' => 'Ohne Überschrift', 'entry_ids' => []],
    ]]);

    $digest = app(DigestGenerator::class)->generate($this->folder, $this->user);

    $prompt = $this->model->calls[0]['prompt'];
    expect($digest->items)->toBe([
        ['headline' => 'Haushalt geeinigt', 'text' => 'Die Koalition hat sich geeinigt.', 'entry_ids' => [$a->entry_id, $b->entry_id]],
    ])
        ->and($digest->model)->toBe('claude-opus-5-5')
        ->and($this->model->calls[0]['effort'])->toBe('medium')
        ->and($prompt)->toContain('<story label="Haushaltsstreit">')
        ->and($prompt)->toContain('Einigung in der Nacht.')
        ->and($prompt)->toContain('feed="Tagesblatt"')
        ->and($prompt)->not->toContain('Versteckt')
        ->and($prompt)->not->toContain('Von vorgestern')
        ->and($prompt)->not->toContain('Anderer Ordner')
        ->and($prompt)->not->toContain('Fremd')
        ->and(AiUsage::query()->sole()->kind)->toBe('digest');
});

test('the next briefing starts where the last one ended', function () {
    Digest::query()->create(['user_id' => $this->user->id, 'folder_id' => $this->folder->id, 'period_start' => now()->subDay(), 'period_end' => now()->subHours(2), 'items' => []]);
    deliver($this->user, $this->feed, ['title' => 'Schon berichtet'], ['created_at' => now()->subHours(3)]);
    deliver($this->user, $this->feed, ['title' => 'Neu seitdem'], ['created_at' => now()->subHour()]);
    $this->model->answer(['items' => []]);

    app(DigestGenerator::class)->generate($this->folder, $this->user);

    expect($this->model->calls[0]['prompt'])->toContain('Neu seitdem')
        ->and($this->model->calls[0]['prompt'])->not->toContain('Schon berichtet');
});

test('a slot without new articles is recorded without asking Claude', function () {
    $digest = app(DigestGenerator::class)->generate($this->folder, $this->user);

    expect($digest->items)->toBe([])
        ->and($this->model->calls)->toBe([])
        ->and(AiUsage::query()->count())->toBe(0);
});

test('nothing is written when the budget is used up or the call fails', function () {
    deliver($this->user, $this->feed, ['title' => 'Etwas']);
    $generator = app(DigestGenerator::class);

    $usage = AiUsage::query()->create(['user_id' => $this->user->id, 'kind' => 'enrich', 'model' => 'claude-opus-5-5', 'input_tokens' => 1, 'output_tokens' => 1, 'cost_usd' => '25']);
    expect($generator->generate($this->folder, $this->user))->toBeNull()
        ->and($this->model->calls)->toBe([]);

    $usage->delete();
    $this->model->answer(new AiException('overloaded'));
    expect($generator->generate($this->folder, $this->user))->toBeNull()
        ->and(Digest::query()->count())->toBe(0);
});

test('an unusable answer is paid for and closes the slot', function () {
    $this->travelTo(Carbon::parse('2026-12-09 06:05:00'));
    $folder = folderSavedAt($this->folder, '2026-12-08 12:00:00');
    deliver($this->user, $this->feed, ['title' => 'Etwas']);
    $this->model->answer(new AiException('Claude stopped with refusal.', spent: new AiResult([], 'claude-opus-5-5', inputTokens: 1000, outputTokens: 10)));
    $generator = app(DigestGenerator::class);

    expect($generator->generate($folder, $this->user))->toBeNull()
        ->and(AiUsage::query()->sole()->kind)->toBe('digest')
        ->and(Digest::query()->sole()->items)->toBe([])
        ->and($generator->isDue($folder, $this->user))->toBeFalse();
});

test('the scheduler queues due folders only', function () {
    $this->travelTo(Carbon::parse('2026-12-09 06:05:00'));
    folderSavedAt($this->folder, '2026-12-08 12:00:00');
    // Turned on after 07:00 Berlin time, and turned off.
    folderSavedAt(Folder::factory()->for($this->user)->create(['digest_enabled' => true]), '2026-12-09 06:01:00');
    folderSavedAt(Folder::factory()->for($this->user)->create(['digest_enabled' => false]), '2026-12-08 12:00:00');

    $this->artisan('ai:digest')->assertSuccessful();

    Queue::assertPushed(GenerateDigestJob::class, 1);
    Queue::assertPushed(GenerateDigestJob::class, fn (GenerateDigestJob $job) => $job->folderId === $this->folder->id);
});

test('the reader gets the newest briefing with content per folder', function () {
    $off = Folder::factory()->for($this->user)->create(['digest_enabled' => false]);
    $source = deliver($this->user, $this->feed, ['title' => 'Quelle']);
    $foreign = deliver(User::factory()->create(), $this->feed, ['title' => 'Fremd']);
    $item = ['headline' => 'Lage', 'text' => 'Text.', 'entry_ids' => [$source->entry_id, $foreign->entry_id]];
    $make = fn (Folder $folder, array $items, string $ago) => Digest::query()->forceCreate([
        'user_id' => $this->user->id, 'folder_id' => $folder->id, 'period_start' => now()->subDay(),
        'period_end' => now(), 'items' => $items, 'created_at' => now()->sub($ago),
    ]);
    $make($this->folder, [$item], '30 hours');
    $older = $make($this->folder, [$item], '10 hours');
    $make($this->folder, [], '1 hour');
    $make($off, [$item], '1 hour');
    Digest::query()->forceCreate([
        'user_id' => User::factory()->create()->id, 'folder_id' => Folder::factory()->create()->id,
        'period_start' => now(), 'period_end' => now(), 'items' => [$item],
    ]);

    $this->actingAs($this->user)
        ->getJson(route('api.v1.bootstrap'))
        ->assertOk()
        ->assertJsonCount(1, 'digests')
        ->assertJsonPath('digests.0.id', $older->id)
        ->assertJsonPath('digests.0.folder_id', $this->folder->id)
        ->assertJsonPath('digests.0.items.0.headline', 'Lage')
        // Sources with feed and title, only the user's own.
        ->assertJsonPath('digests.0.items.0.sources', [
            ['entry_id' => $source->entry_id, 'feed_id' => $this->feed->id, 'title' => 'Quelle'],
        ]);
});

test('a point of a briefing has the pictures of its articles, none shown twice', function () {
    $entryWith = fn (?string $image): int => deliver($this->user, $this->feed, ['thumbnail_url' => $image])->entry_id;
    $shared = $entryWith('https://img.example.com/shared.jpg');
    $withoutPicture = $entryWith(null);
    $unusable = $entryWith('data:image/png;base64,AAAA');
    $others = array_map(fn (int $n): int => $entryWith("https://img.example.com/{$n}.jpg"), [1, 2, 3, 4]);
    $item = fn (array $entryIds): array => ['headline' => 'Lage', 'text' => 'Text.', 'entry_ids' => $entryIds];
    Digest::query()->create([
        'user_id' => $this->user->id, 'folder_id' => $this->folder->id, 'period_start' => now()->subDay(), 'period_end' => now(),
        'items' => [$item([$withoutPicture, $shared, $others[0]]), $item([$shared, ...$others]), $item([$shared]), $item([$withoutPicture, $unusable])],
    ]);
    $proxied = fn (string $name): string => app(ImageProxy::class)->url("https://img.example.com/{$name}.jpg");

    $this->actingAs($this->user)
        ->getJson(route('api.v1.bootstrap'))
        ->assertOk()
        ->assertJsonPath('digests.0.items.0.images', [$proxied('shared'), $proxied('1')])
        ->assertJsonPath('digests.0.items.1.images', [$proxied('1'), $proxied('2'), $proxied('3')])
        ->assertJsonPath('digests.0.items.2.images', [])
        ->assertJsonPath('digests.0.items.3.images', []);
});

test('the briefing of my feed covers rated articles of all folders in it', function () {
    $this->folder->update(['ai_enabled' => true]);
    $other = Folder::factory()->for($this->user)->create(['ai_enabled' => true, 'digest_enabled' => false]);
    $left = Folder::factory()->for($this->user)->create(['ai_enabled' => true, 'in_my_feed' => false]);
    $otherFeed = Subscription::factory()->for($this->user)->create(['folder_id' => $other->id])->feed;
    $a = deliver($this->user, $this->feed, ['title' => 'Stadtrat beschließt'], ['relevance' => 3]);
    $b = deliver($this->user, $otherFeed, ['title' => 'Neues Modell'], ['relevance' => 1]);
    deliver($this->user, $otherFeed, ['title' => 'Sportergebnis'], ['relevance' => 0]);
    deliver($this->user, $otherFeed, ['title' => 'Noch nicht eingeordnet']);
    deliver($this->user, Subscription::factory()->for($this->user)->create(['folder_id' => $left->id])->feed, ['title' => 'Ausgelassen'], ['relevance' => 3]);
    $this->model->answer(['items' => [
        ['headline' => 'Stadtrat', 'text' => 'Beschluss.', 'entry_ids' => [$a->entry_id, $b->entry_id]],
    ]]);
    $generator = app(DigestGenerator::class);

    expect($generator->isDue(null, $this->user))->toBeTrue();

    $digest = $generator->generate(null, $this->user);

    $prompt = $this->model->calls[0]['prompt'];
    expect($digest->folder_id)->toBeNull()
        ->and($digest->items[0]['entry_ids'])->toBe([$a->entry_id, $b->entry_id])
        ->and($prompt)->toContain('Stadtrat beschließt')
        ->and($prompt)->toContain('Neues Modell')
        ->and($prompt)->not->toContain('Sportergebnis')
        ->and($prompt)->not->toContain('Noch nicht eingeordnet')
        ->and($prompt)->not->toContain('Ausgelassen')
        ->and($generator->isDue(null, $this->user))->toBeFalse()
        // Separate from the folder's own briefings.
        ->and($generator->isDue(folderSavedAt($this->folder, '2026-01-01'), $this->user))->toBeTrue();
});

test('the briefing of my feed keeps a share for every folder when there are too many articles', function () {
    config(['thenews.ai.digest_max_entries' => 3]);
    $this->folder->update(['ai_enabled' => true]);
    $technik = Folder::factory()->for($this->user)->create(['name' => 'Technik', 'ai_enabled' => true]);
    $techFeed = Subscription::factory()->for($this->user)->create(['folder_id' => $technik->id])->feed;
    foreach (['Wahl', 'Koalition', 'Haushalt'] as $title) {
        deliver($this->user, $this->feed, ['title' => $title], ['relevance' => 3]);
    }
    deliver($this->user, $techFeed, ['title' => 'Neuer Chip'], ['relevance' => 2]);
    $this->model->answer(['items' => []]);

    app(DigestGenerator::class)->generate(null, $this->user);

    $call = $this->model->calls[0];
    expect($call['prompt'])->toContain('folder="Technik"')
        ->and($call['prompt'])->toContain('Neuer Chip')
        ->and(substr_count($call['prompt'], 'folder="Nachrichten"'))->toBe(2)
        ->and($call['system'])->toContain('Give every folder');
});

test('the briefing of my feed has up to twenty points, that of a folder up to ten', function () {
    $this->folder->update(['ai_enabled' => true]);
    $entry = deliver($this->user, $this->feed, ['title' => 'Stadtrat beschließt'], ['relevance' => 3]);
    $answer = ['items' => array_map(
        fn (int $i): array => ['headline' => "Punkt {$i}", 'text' => 'Text.', 'entry_ids' => [$entry->entry_id]],
        range(1, 25),
    )];
    $this->model->answer($answer)->answer($answer);
    $generator = app(DigestGenerator::class);

    $myFeed = $generator->generate(null, $this->user);
    $folder = $generator->generate($this->folder, $this->user);

    [$myFeedCall, $folderCall] = $this->model->calls;
    expect($myFeed->items)->toHaveCount(20)
        ->and($myFeedCall['system'])->toContain('between 3 and 20 points')
        ->and($folder->items)->toHaveCount(10)
        ->and($folderCall['system'])->toContain('between 3 and 10 points')
        // Twice the points need twice the room, or the answer is cut off (billed, but stored empty).
        ->and($myFeedCall['maxTokens'])->toBe(2 * $folderCall['maxTokens']);
});

test('the scheduler queues the briefing of my feed only when it is turned on', function () {
    $this->travelTo(Carbon::parse('2026-12-09 06:05:00'));
    $this->folder->update(['digest_enabled' => false]);
    $off = User::factory()->create();

    $this->artisan('ai:digest')->assertSuccessful();
    Queue::assertNotPushed(GenerateMyFeedDigestJob::class);

    $this->user->forceFill(['settings' => ['ai' => [...$this->user->settings['ai'], 'my_feed_digest' => true]]])->save();
    $this->artisan('ai:digest')->assertSuccessful();

    Queue::assertPushed(GenerateMyFeedDigestJob::class, 1);
    Queue::assertPushed(GenerateMyFeedDigestJob::class, fn (GenerateMyFeedDigestJob $job) => $job->userId === $this->user->id);
    Queue::assertNotPushed(GenerateMyFeedDigestJob::class, fn (GenerateMyFeedDigestJob $job) => $job->userId === $off->id);
});

test('the reader gets the briefing of my feed while it is turned on', function () {
    $digest = Digest::query()->create([
        'user_id' => $this->user->id, 'folder_id' => null, 'period_start' => now()->subDay(), 'period_end' => now(),
        'items' => [['headline' => 'Lage', 'text' => 'Text.', 'entry_ids' => []]],
    ]);

    $this->actingAs($this->user)->getJson(route('api.v1.bootstrap'))->assertJsonCount(0, 'digests');

    $this->user->forceFill(['settings' => ['ai' => ['my_feed_digest' => true]]])->save();
    $this->actingAs($this->user)->getJson(route('api.v1.bootstrap'))
        ->assertJsonCount(1, 'digests')
        ->assertJsonPath('digests.0.id', $digest->id)
        ->assertJsonPath('digests.0.folder_id', null);
});

test('a briefing asked for by hand is written although no time is due', function () {
    $this->travelTo(Carbon::parse('2026-12-09 06:05:00'));
    // Saved after the last time (07:00 Berlin): the scheduler would wait for 18:00.
    folderSavedAt($this->folder, '2026-12-09 06:01:00');
    $generator = app(DigestGenerator::class);

    (new GenerateDigestJob($this->folder->id))->handle($generator);
    expect(Digest::query()->count())->toBe(0);

    (new GenerateDigestJob($this->folder->id, now: true))->handle($generator);
    expect(Digest::query()->where('folder_id', $this->folder->id)->count())->toBe(1);
});

test('the administration queues a briefing of a folder or of my feed by hand', function () {
    $this->actingAs($this->user);
    $withoutDigest = Folder::factory()->for($this->user)->create(['digest_enabled' => false]);

    Livewire::test(ListFolders::class)
        ->assertActionHidden(TestAction::make('writeDigestNow')->table($withoutDigest))
        ->callAction(TestAction::make('writeDigestNow')->table($this->folder))
        ->assertNotified(__('The digest is being written.'));

    Queue::assertPushed(GenerateDigestJob::class, fn (GenerateDigestJob $job) => $job->folderId === $this->folder->id && $job->now);

    Livewire::test(Digests::class)->assertActionHidden('writeDigestNow');

    $this->user->forceFill(['settings' => ['ai' => [...$this->user->settings['ai'], 'my_feed_digest' => true]]])->save();
    Livewire::test(Digests::class)->callAction('writeDigestNow')->assertNotified(__('The digest is being written.'));

    Queue::assertPushed(GenerateMyFeedDigestJob::class, fn (GenerateMyFeedDigestJob $job) => $job->userId === $this->user->id && $job->now);
});

test('no briefing is queued by hand once the budget is used up', function () {
    $this->actingAs($this->user);
    $this->user->forceFill(['settings' => ['ai' => [...$this->user->settings['ai'], 'budget_usd' => 0]]])->save();

    Livewire::test(ListFolders::class)
        ->callAction(TestAction::make('writeDigestNow')->table($this->folder))
        ->assertNotified(__('No digest possible: the API key is missing or the monthly budget is used up.'));

    Queue::assertNotPushed(GenerateDigestJob::class);
});

function myFeedDigestSettings(User $user, array $settings = []): void
{
    $user->forceFill(['settings' => ['ai' => [...$user->settings['ai'], 'my_feed_digest' => true, ...$settings]]])->save();
}

test('a new briefing of my feed is announced on the devices', function () {
    Notification::fake();
    myFeedDigestSettings($this->user);
    $this->user->updatePushSubscription('https://fcm.googleapis.com/fcm/send/abc', 'key', 'token');
    $this->folder->update(['ai_enabled' => true]);
    deliver($this->user, $this->feed, ['title' => 'Stadtrat beschließt'], ['relevance' => 3]);
    $this->model->answer(['items' => array_map(
        fn (int $i): array => ['headline' => "Punkt {$i}", 'text' => 'Text.', 'entry_ids' => []],
        range(1, 5),
    )]);

    (new GenerateMyFeedDigestJob($this->user->id, now: true))->handle(app(DigestGenerator::class));

    $digest = Digest::query()->sole();
    Notification::assertSentToTimes($this->user, MyFeedDigestReady::class, 1);
    Notification::assertSentTo($this->user, MyFeedDigestReady::class, function (MyFeedDigestReady $notification) use ($digest) {
        $message = $notification->toWebPush($this->user, $notification)->toArray();

        return $notification->queue === 'notifications'
            && $message['body'] === "Punkt 1\nPunkt 2\nPunkt 3\n".__('… and :count more', ['count' => 2])
            && $message['data'] === ['url' => "/r/mine/digest/{$digest->id}"];
    });
});

test('a briefing of my feed is not announced', function (array $settings, bool $hasDevice, bool $hasNews) {
    Notification::fake();
    myFeedDigestSettings($this->user, $settings);
    $this->folder->update(['ai_enabled' => true]);
    if ($hasDevice) {
        $this->user->updatePushSubscription('https://fcm.googleapis.com/fcm/send/abc', 'key', 'token');
    }
    if ($hasNews) {
        deliver($this->user, $this->feed, state: ['relevance' => 3]);
        $this->model->answer(['items' => [['headline' => 'Lage', 'text' => 'Text.', 'entry_ids' => []]]]);
    }

    (new GenerateMyFeedDigestJob($this->user->id, now: true))->handle(app(DigestGenerator::class));

    expect(Digest::query()->count())->toBe(1);
    Notification::assertNothingSent();
})->with([
    'when it is turned off' => [['my_feed_digest_push' => false], true, true],
    'without a device' => [[], false, true],
    'when nothing new arrived' => [[], true, false],
]);
