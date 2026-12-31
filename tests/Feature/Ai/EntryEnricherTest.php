<?php

use App\Filament\Pages\DevicesAndTelegram;
use App\Filament\Pages\Digests;
use App\Filament\Pages\Duplicates;
use App\Filament\Pages\Interests;
use App\Filament\Pages\ModelsAndBudget;
use App\Jobs\EnrichEntriesJob;
use App\Jobs\SendEntryNotifications;
use App\Models\AiUsage;
use App\Models\Feed;
use App\Models\Folder;
use App\Models\Rule;
use App\Models\Story;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserEntry;
use App\Services\Ai\AiException;
use App\Services\Ai\AiResult;
use App\Services\Ai\EntryEnricher;
use App\Services\Ai\LanguageModel;
use App\Support\Postgres;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FakeLanguageModel;

beforeEach(function () {
    Queue::fake();
    $this->model = new FakeLanguageModel;
    $this->app->instance(LanguageModel::class, $this->model);
    $this->user = User::factory()->create(['settings' => ['ai' => ['interests' => 'Leipzig, Datenschutz; kein Sport']]]);
    $this->folder = Folder::factory()->for($this->user)->create(['name' => 'Nachrichten', 'ai_enabled' => true]);
    $this->feed = Subscription::factory()->for($this->user)->create(['folder_id' => $this->folder->id])->feed;
});

/**
 * @param  array<string, mixed>  $entry
 */
function newArticle(User $user, Feed $feed, string $title, array $entry = [], array $state = []): UserEntry
{
    return deliver($user, $feed, ['title' => $title, 'summary' => "Anriss: {$title}", ...$entry], $state);
}

/**
 * @param  list<array{id: int, story: string, relevance?: int, topic?: string, summary?: string}>  $entries
 * @param  list<array{key: string, label: string}>  $stories
 * @return array<string, mixed>
 */
function rating(array $entries, array $stories = []): array
{
    return [
        'entries' => array_map(fn (array $e) => ['relevance' => 2, 'topic' => 'Politik', 'summary' => 'Kurz gesagt.', ...$e], $entries),
        'new_stories' => $stories,
    ];
}

test('new articles of AI folders are rated, grouped and summarised', function () {
    $old = Story::query()->create(['user_id' => $this->user->id, 'label' => 'Haushaltsstreit', 'last_entry_at' => now()->subHours(2)]);
    newArticle($this->user, $this->feed, 'Klingbeil legt Haushaltsentwurf vor', state: ['story_id' => $old->id, 'enriched_at' => now()->subHours(2), 'created_at' => now()->subHours(3)]);
    $a = newArticle($this->user, $this->feed, 'Koalition einigt sich auf Haushalt');
    $b = newArticle($this->user, $this->feed, 'Haushalt: Einigung in der Nacht');
    $c = newArticle($this->user, $this->feed, 'Neues Stadion in Leipzig');
    $this->model->answer(rating([
        ['id' => $a->entry_id, 'story_label' => 'Haushaltsstreit', 'story' => (string) $old->id, 'relevance' => 3, 'topic' => 'Politik', 'summary' => 'Die Koalition hat sich geeinigt.'],
        ['id' => $b->entry_id, 'story_label' => 'Haushaltsstreit', 'story' => (string) $old->id],
        ['id' => $c->entry_id, 'story' => 'new:1', 'relevance' => 1, 'topic' => 'Sport'],
    ], [['key' => 'new:1', 'label' => 'Stadionneubau Leipzig']]));

    $rated = app(EntryEnricher::class)->enrichNext($this->user);

    $a->refresh();
    $c->refresh();
    $new = Story::query()->where('label', 'Stadionneubau Leipzig')->sole();
    expect($rated)->toBe(3)
        ->and($a->story_id)->toBe($old->id)
        ->and($b->fresh()->story_id)->toBe($old->id)
        ->and($a->relevance)->toBe(3)
        ->and($a->topic)->toBe('Politik')
        ->and($a->ai_summary)->toBe('Die Koalition hat sich geeinigt.')
        ->and($a->enriched_at)->not->toBeNull()
        ->and($c->story_id)->toBe($new->id)
        ->and($c->topic)->toBe('Sport')
        ->and(AiUsage::query()->where('user_id', $this->user->id)->sole()->kind)->toBe('enrich')
        ->and($this->model->calls[0]['system'])->toContain('Leipzig, Datenschutz; kein Sport')
        // An open story comes with the titles of its articles, to compare facts and not just a label.
        ->and($this->model->calls[0]['prompt'])->toContain("[{$old->id}] Haushaltsstreit\n  - Klingbeil legt Haushaltsentwurf vor")
        ->and($this->model->calls[0]['prompt'])->toContain('Neues Stadion in Leipzig');
});

test('only unread articles of AI folders from the time window are sent', function () {
    $other = Subscription::factory()->for($this->user)->create()->feed;
    $pending = newArticle($this->user, $this->feed, 'Aktuell');
    newArticle($this->user, $this->feed, 'Gelesen', state: ['is_read' => true]);
    newArticle($this->user, $this->feed, 'Versteckt', state: ['is_hidden' => true]);
    newArticle($this->user, $this->feed, 'Zu alt', state: ['created_at' => now()->subDays(3)]);
    newArticle($this->user, $other, 'Ohne Ordner');
    $this->model->answer(rating([['id' => $pending->entry_id, 'story' => 'new:1']]));

    expect(app(EntryEnricher::class)->enrichNext($this->user))->toBe(1)
        ->and($this->model->calls[0]['prompt'])->toContain('Aktuell')
        ->and($this->model->calls[0]['prompt'])->not->toContain('Gelesen')
        ->and($this->model->calls[0]['prompt'])->not->toContain('Versteckt')
        ->and($this->model->calls[0]['prompt'])->not->toContain('Zu alt')
        ->and($this->model->calls[0]['prompt'])->not->toContain('Ohne Ordner');
});

test('answers about other entries or other users stories are ignored', function () {
    $foreignStory = Story::query()->create(['user_id' => User::factory()->create()->id, 'label' => 'Fremd', 'last_entry_at' => now()]);
    $mine = newArticle($this->user, $this->feed, 'Meins');
    $missing = newArticle($this->user, $this->feed, 'Vergessen');
    $foreignRow = newArticle(User::factory()->create(), $this->feed, 'Fremder Artikel');
    $this->model->answer(rating([
        ['id' => $mine->entry_id, 'story' => (string) $foreignStory->id, 'relevance' => 7, 'topic' => 'Erfunden'],
        ['id' => $foreignRow->entry_id, 'story' => 'new:1'],
    ]));

    app(EntryEnricher::class)->enrichNext($this->user);

    $mine->refresh();
    expect($mine->story_id)->toBeNull()
        ->and($mine->relevance)->toBe(3)
        ->and($mine->topic)->toBeNull()
        ->and($foreignRow->fresh()->enriched_at)->toBeNull()
        // Left out of the answer: counts as rated, so it is not sent again.
        ->and($missing->fresh()->enriched_at)->not->toBeNull()
        ->and(Story::query()->count())->toBe(1);
});

test('an open story counts only together with its label', function (string $label, string $expected) {
    $pension = Story::query()->create(['user_id' => $this->user->id, 'label' => 'Bundestag beschließt „Rentenpaket“', 'last_entry_at' => now()->subHour()]);
    $privacy = Story::query()->create(['user_id' => $this->user->id, 'label' => 'Digitalcourage klagt gegen Müller & Co wegen <iframe>-Tracking', 'last_entry_at' => now()->subHour()]);
    $article = newArticle($this->user, $this->feed, 'Verein zieht vor Gericht');
    $this->model->answer(rating([['id' => $article->entry_id, 'story_label' => $label, 'story' => (string) $pension->id]]));

    app(EntryEnricher::class)->enrichNext($this->user);

    $story = Story::query()->findOrFail($article->fresh()->story_id);
    expect($story->label)->toBe(match ($expected) {
        'the given id' => $pension->label,
        'the labelled story' => $privacy->label,
        'a story of its own' => 'Verein zieht vor Gericht',
    });
})->with([
    'label and id agree' => ['Bundestag beschließt "Rentenpaket"', 'the given id'],
    'neighbouring id, label of another story' => ['Digitalcourage klagt gegen Müller &amp; Co wegen -Tracking', 'the labelled story'],
    'label of no open story' => ['Digitalcourage gewinnt', 'a story of its own'],
    'no label' => ['', 'a story of its own'],
]);

test('a failed call leaves the batch pending', function () {
    $row = newArticle($this->user, $this->feed, 'Noch offen');
    $this->model->answer(new AiException('overloaded'));

    expect(app(EntryEnricher::class)->enrichNext($this->user))->toBe(0)
        ->and($row->fresh()->enriched_at)->toBeNull()
        ->and(app(EntryEnricher::class)->hasPending($this->user))->toBeTrue();
});

test('an unusable answer is paid for and its batch is not sent again', function () {
    $row = newArticle($this->user, $this->feed, 'Schreib 20 000 Zeichen');
    $this->model->answer(new AiException('Claude stopped with max_tokens.', spent: new AiResult([], 'claude-opus-5-5', inputTokens: 1000, outputTokens: 8000)));

    expect(app(EntryEnricher::class)->enrichNext($this->user))->toBe(0)
        ->and($row->fresh()->enriched_at)->not->toBeNull()
        ->and($row->fresh()->relevance)->toBeNull()
        ->and((float) AiUsage::query()->sole()->cost_usd)->toBe(0.164)
        ->and(app(EntryEnricher::class)->hasPending($this->user))->toBeFalse();
});

test('nothing is sent once the monthly budget is used up or without an API key', function () {
    newArticle($this->user, $this->feed, 'Teuer');
    AiUsage::query()->create(['user_id' => $this->user->id, 'kind' => 'enrich', 'model' => 'claude-opus-5-5', 'input_tokens' => 1, 'output_tokens' => 1, 'cost_usd' => '25']);

    expect(app(EntryEnricher::class)->enrichNext($this->user))->toBe(0);

    AiUsage::query()->delete();
    $this->model->available = false;

    expect(app(EntryEnricher::class)->enrichNext($this->user))->toBe(0)
        ->and($this->model->calls)->toBe([]);
});

test('the job rates a batch and queues the next one while more is pending', function () {
    config(['thenews.ai.batch_size' => 1]);
    $first = newArticle($this->user, $this->feed, 'Eins');
    newArticle($this->user, $this->feed, 'Zwei');
    $this->model->answer(fn (string $prompt) => rating([['id' => $first->entry_id, 'story' => 'new:1']]));

    (new EnrichEntriesJob($this->user->id, 3))->handle(app(EntryEnricher::class));

    Queue::assertPushed(EnrichEntriesJob::class, fn (EnrichEntriesJob $job) => $job->userId === $this->user->id && $job->batchesLeft === 2);
});

test('the command queues a job for users with pending articles', function () {
    newArticle($this->user, $this->feed, 'Neu');
    User::factory()->create();

    $this->artisan('ai:enrich')->assertSuccessful();

    Queue::assertPushed(EnrichEntriesJob::class, 1);
});

test('rules on the rating run after rating, not at delivery', function () {
    Rule::factory()->for($this->user)->matching('relevance', 'lte', 0)->doing([['type' => 'mark_read']])->create();
    Rule::factory()->for($this->user)->matching('relevance', 'gte', 3)->doing([['type' => 'notify_webpush'], ['type' => 'tag', 'tag' => 'Wichtig']])->create();
    $boring = newArticle($this->user, $this->feed, 'Langweilig');
    $important = newArticle($this->user, $this->feed, 'Wichtig');
    $this->model->answer(rating([
        ['id' => $boring->entry_id, 'story' => 'new:1', 'relevance' => 0],
        ['id' => $important->entry_id, 'story' => 'new:2', 'relevance' => 3],
    ]));

    app(EntryEnricher::class)->enrichNext($this->user);

    expect($boring->fresh()->is_read)->toBeTrue()
        ->and($important->fresh()->is_read)->toBeFalse()
        ->and(DB::table('entry_tag')->where('entry_id', $important->entry_id)->exists())->toBeTrue();
    Queue::assertPushed(SendEntryNotifications::class, fn (SendEntryNotifications $job) => $job->entryIds === [$important->entry_id]);
});

test('a late rule does not undo what the user changed meanwhile', function () {
    Rule::factory()->for($this->user)->matching('relevance', 'lte', 1)->doing([['type' => 'mark_read']])->create();
    $row = newArticle($this->user, $this->feed, 'Absichtlich ungelesen', state: ['read_changed_at' => Postgres::timestamp(now()->subMinute())]);
    $this->model->answer(rating([['id' => $row->entry_id, 'story' => 'new:1', 'relevance' => 0]]));

    app(EntryEnricher::class)->enrichNext($this->user);

    expect($row->fresh()->is_read)->toBeFalse();
});

test('a rule earlier in the list that stops processing still stops later rating rules', function () {
    Rule::factory()->for($this->user)->matching('title', 'contains', 'Leipzig')->doing([['type' => 'star']])->create(['position' => 1, 'stop_processing' => true]);
    Rule::factory()->for($this->user)->matching('relevance', 'lte', 1)->doing([['type' => 'mark_read']])->create(['position' => 2]);
    $row = newArticle($this->user, $this->feed, 'Leipzig baut');
    $this->model->answer(rating([['id' => $row->entry_id, 'story' => 'new:1', 'relevance' => 0]]));

    app(EntryEnricher::class)->enrichNext($this->user);

    expect($row->fresh()->is_read)->toBeFalse();
});

test('the rating reaches offline clients and filters the list', function () {
    $low = newArticle($this->user, $this->feed, 'Unwichtig');
    $high = newArticle($this->user, $this->feed, 'Wichtig');
    $unrated = newArticle($this->user, Subscription::factory()->for($this->user)->create()->feed, 'Ohne KI');
    $cursor = DB::selectOne('SELECT pg_current_xact_id()::text AS id')->id;
    $this->model->answer(rating([
        ['id' => $low->entry_id, 'story' => 'new:1', 'relevance' => 0, 'summary' => 'Nichts Neues.'],
        ['id' => $high->entry_id, 'story' => 'new:2', 'relevance' => 3],
    ]));

    app(EntryEnricher::class)->enrichNext($this->user);
    $this->actingAs($this->user);

    $states = collect($this->getJson(route('api.v1.sync', ['cursor' => $cursor]))->assertOk()->json('states'))->keyBy('id');
    expect($states[$low->entry_id]['relevance'])->toBe(0)
        ->and($states[$low->entry_id]['ai_summary'])->toBe('Nichts Neues.')
        ->and($states[$low->entry_id]['story_id'])->not->toBeNull();

    $ids = collect($this->getJson(route('api.v1.entries.index', ['view' => 'unread', 'min_relevance' => 2]))->assertOk()->json('data'))->pluck('id');
    expect($ids->sort()->values()->all())->toBe(collect([$high->entry_id, $unrated->entry_id])->sort()->values()->all());
});

test('the latest verdicts on rated articles go along with every rating', function () {
    config(['thenews.ai.feedback_examples' => 2]);
    $rated = ['enriched_at' => now()->subDay(), 'created_at' => now()->subDays(2), 'is_read' => true];
    newArticle($this->user, $this->feed, 'Android-Beta für Pixel', state: [...$rated, 'relevance' => 2, 'feedback' => -1, 'feedback_changed_at' => now()->subMinutes(5)]);
    newArticle($this->user, $this->feed, 'Stadtrat beschließt Radweg', state: [...$rated, 'relevance' => 1, 'feedback' => 1, 'feedback_changed_at' => now()->subMinutes(1)]);
    newArticle($this->user, $this->feed, 'Älteres Urteil', state: [...$rated, 'feedback' => 1, 'feedback_changed_at' => now()->subHour()]);
    newArticle($this->user, $this->feed, 'Nie eingeordnet', state: ['is_read' => true, 'feedback' => 1, 'feedback_changed_at' => now()]);
    $off = Folder::factory()->for($this->user)->create(['ai_enabled' => false]);
    newArticle($this->user, Subscription::factory()->for($this->user)->create(['folder_id' => $off->id])->feed, 'KI inzwischen aus', state: [...$rated, 'feedback' => 1, 'feedback_changed_at' => now()]);
    $stranger = User::factory()->create();
    newArticle($stranger, Subscription::factory()->for($stranger)->create()->feed, 'Fremdes Urteil', state: [...$rated, 'feedback' => 1, 'feedback_changed_at' => now()]);
    $new = newArticle($this->user, $this->feed, 'Android-Beta für Samsung');
    $this->model->answer(rating([['id' => $new->entry_id, 'story' => 'new:1']], [['key' => 'new:1', 'label' => 'Beta']]));

    app(EntryEnricher::class)->enrichNext($this->user);

    // Data from third-party feeds stays in the user prompt; the system prompt only explains it.
    ['system' => $system, 'prompt' => $prompt] = $this->model->calls[0];
    expect($system)->not->toContain('Stadtrat')
        ->and($prompt)->toContain('<article verdict="more" rated="1" topic="" feed="')
        ->and($prompt)->toContain('<title>Stadtrat beschließt Radweg</title>')
        ->and($prompt)->toContain('<article verdict="less" rated="2"')
        // Newest first, limited.
        ->and(strpos($prompt, 'Stadtrat'))->toBeLessThan(strpos($prompt, 'Android-Beta für Pixel'))
        ->and($prompt)->not->toContain('Älteres Urteil')
        // Unrated titles never went to Claude, a folder with AI turned off stays away from it,
        // and other users' verdicts are none of its business.
        ->and($prompt)->not->toContain('Nie eingeordnet')
        ->and($prompt)->not->toContain('KI inzwischen aus')
        ->and($prompt)->not->toContain('Fremdes Urteil')
        ->and(app(EntryEnricher::class)->verdictCounts($this->user))->toBe(['more' => 2, 'less' => 1]);
});

test('without verdicts the rating is asked for as before', function () {
    $new = newArticle($this->user, $this->feed, 'Neues Stadion in Leipzig');
    $this->model->answer(rating([['id' => $new->entry_id, 'story' => 'new:1']], [['key' => 'new:1', 'label' => 'Stadion']]));

    app(EntryEnricher::class)->enrichNext($this->user);

    expect($this->model->calls[0]['prompt'])->not->toContain('<feedback>')
        ->and($this->model->calls[0]['prompt'])->toStartWith('<stories>');
});

test('the AI settings are stored', function () {
    $this->actingAs($this->user);
    $undoRepeaterFake = Repeater::fake();

    $forms = [
        Interests::class => ['interests' => 'Linux'],
        ModelsAndBudget::class => ['enrich_model' => 'claude-haiku-5-5', 'digest_model' => 'claude-sonnet-5-5', 'budget_usd' => 5],
        Digests::class => ['digest_times' => '18:00, 07:30', 'my_feed_digest' => true],
        // A simple repeater keeps its items as ['field' => value] in the form state.
        Duplicates::class => ['merge_stories' => false, 'preferred_feeds' => [['feed_id' => $this->feed->id]]],
        DevicesAndTelegram::class => ['my_feed_digest_push' => false],
    ];

    foreach ($forms as $page => $data) {
        Livewire::test($page)->fillForm($data)->call('save')->assertHasNoFormErrors();
    }

    expect($this->user->fresh()->aiSettings())->toBe([
        'interests' => 'Linux',
        'enrich_model' => 'claude-haiku-5-5',
        'digest_model' => 'claude-sonnet-5-5',
        'budget_usd' => 5.0,
        'digest_times' => ['07:30', '18:00'],
        'merge_stories' => false,
        'preferred_feeds' => [$this->feed->id],
        'my_feed_digest' => true,
        'my_feed_digest_push' => false,
    ]);

    $undoRepeaterFake();
});
