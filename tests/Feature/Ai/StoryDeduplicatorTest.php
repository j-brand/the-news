<?php

use App\Models\Feed;
use App\Models\Folder;
use App\Models\Rule;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserEntry;
use App\Services\Ai\EntryEnricher;
use App\Services\Ai\LanguageModel;
use App\Support\Postgres;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeLanguageModel;

beforeEach(function () {
    Queue::fake();
    $this->model = new FakeLanguageModel;
    $this->app->instance(LanguageModel::class, $this->model);
    $this->user = User::factory()->create();
    $folder = Folder::factory()->for($this->user)->create(['ai_enabled' => true]);
    $this->tagesschau = Subscription::factory()->for($this->user)->create(['folder_id' => $folder->id])->feed;
    $this->spiegel = Subscription::factory()->for($this->user)->create(['folder_id' => $folder->id])->feed;
});

/**
 * Lets the fake put every pending article into the same new story.
 */
function rateAsOneStory(FakeLanguageModel $model): void
{
    $model->answer(function (string $prompt): array {
        preg_match_all('/<article id="(\d+)"/', $prompt, $ids);

        return [
            'entries' => array_map(fn (string $id) => [
                'id' => (int) $id, 'story' => 'new:1', 'relevance' => 2, 'topic' => 'Politik', 'summary' => 'Kurz.',
            ], $ids[1]),
            'new_stories' => [['key' => 'new:1', 'label' => 'Haushalt beschlossen']],
        ];
    });
}

/**
 * Second batch: the article joins the story the first batch created.
 */
function rateIntoStory(FakeLanguageModel $model, UserEntry $member): void
{
    $model->answer(function (string $prompt) use ($member): array {
        preg_match_all('/<article id="(\d+)"/', $prompt, $ids);

        return [
            'entries' => array_map(fn (string $id) => [
                'id' => (int) $id, 'story_label' => 'Haushalt beschlossen', 'story' => (string) $member->fresh()->story_id, 'relevance' => 2, 'topic' => 'Politik', 'summary' => 'Kurz.',
            ], $ids[1]),
            'new_stories' => [],
        ];
    });
}

function article(User $user, Feed $feed, string $title, array $state = []): UserEntry
{
    return deliver($user, $feed, ['title' => $title, 'summary' => $title], $state);
}

test('further articles with the same news are set aside like duplicates', function () {
    $first = article($this->user, $this->tagesschau, 'Haushalt beschlossen', ['created_at' => now()->subMinutes(10)]);
    $second = article($this->user, $this->spiegel, 'Bundestag beschließt Haushalt');
    rateAsOneStory($this->model);

    app(EntryEnricher::class)->enrichNext($this->user);

    expect($first->fresh())->is_hidden->toBeFalse()->duplicate_of_entry_id->toBeNull()
        ->and($second->fresh())->is_hidden->toBeTrue()
        ->hidden_reason->toBe('duplicate')
        ->duplicate_of_entry_id->toBe($first->entry_id);
});

test('the duplicate setting "mark as read" applies to them too', function () {
    $this->user->forceFill(['settings' => ['duplicates' => ['action' => 'mark_read']]])->save();
    $first = article($this->user, $this->tagesschau, 'Eins', ['created_at' => now()->subMinutes(10)]);
    $second = article($this->user, $this->spiegel, 'Zwei');
    rateAsOneStory($this->model);

    app(EntryEnricher::class)->enrichNext($this->user->fresh());

    expect($second->fresh())->is_hidden->toBeFalse()
        ->is_read->toBeTrue()
        ->duplicate_of_entry_id->toBe($first->entry_id);
});

test('a later article from a preferred source takes the place of an untouched one', function () {
    $this->user->forceFill(['settings' => ['ai' => ['preferred_feeds' => [$this->tagesschau->id]]]])->save();
    $spiegel = article($this->user, $this->spiegel, 'Zuerst da', ['created_at' => now()->subMinutes(10)]);
    $tagesschau = article($this->user, $this->tagesschau, 'Bevorzugt');
    rateAsOneStory($this->model);

    app(EntryEnricher::class)->enrichNext($this->user->fresh());

    expect($tagesschau->fresh()->duplicate_of_entry_id)->toBeNull()
        ->and($spiegel->fresh()->duplicate_of_entry_id)->toBe($tagesschau->entry_id);
});

test('once the user has read an article of the story, it stays the one shown', function () {
    $this->user->forceFill(['settings' => ['ai' => ['preferred_feeds' => [$this->tagesschau->id]]]])->save();
    $read = article($this->user, $this->spiegel, 'Gelesen', ['created_at' => now()->subMinutes(10)]);
    rateAsOneStory($this->model);
    app(EntryEnricher::class)->enrichNext($this->user->fresh());
    $read->forceFill(['is_read' => true, 'read_changed_at' => Postgres::timestamp(now())])->save();

    $later = article($this->user, $this->tagesschau, 'Bevorzugt, aber später');
    rateIntoStory($this->model, $read);
    app(EntryEnricher::class)->enrichNext($this->user->fresh());

    expect($later->fresh()->duplicate_of_entry_id)->toBe($read->entry_id)
        ->and($read->fresh()->duplicate_of_entry_id)->toBeNull();
});

test('the article that stays takes over the highest rating of those set aside', function () {
    $this->model->answer(function (string $prompt): array {
        preg_match_all('/<article id="(\d+)"/', $prompt, $ids);

        return [
            'entries' => array_map(fn (string $id, int $i) => [
                'id' => (int) $id, 'story' => 'new:1', 'relevance' => [1, 3][$i], 'topic' => 'Politik', 'summary' => 'Kurz.',
            ], $ids[1], array_keys($ids[1])),
            'new_stories' => [['key' => 'new:1', 'label' => 'Haushalt beschlossen']],
        ];
    });
    Rule::factory()->for($this->user)->matching('relevance', 'gte', 3)->doing([['type' => 'star']])->create();
    $first = article($this->user, $this->tagesschau, 'Knapp gemeldet', ['created_at' => now()->subMinutes(10)]);
    $second = article($this->user, $this->spiegel, 'Ausführlich berichtet');

    app(EntryEnricher::class)->enrichNext($this->user);

    expect($first->fresh())->relevance->toBe(3)->is_hidden->toBeFalse()->is_starred->toBeTrue()
        ->and($second->fresh()->duplicate_of_entry_id)->toBe($first->entry_id);
});

test('rules on the rating also run on an earlier article whose rating is raised', function () {
    Rule::factory()->for($this->user)->matching('relevance', 'gte', 2)->doing([['type' => 'star']])->create();
    $first = article($this->user, $this->tagesschau, 'Haushalt', ['created_at' => now()->subMinutes(10)]);
    $this->model->answer([
        'entries' => [['id' => $first->entry_id, 'story' => 'new:1', 'relevance' => 1, 'topic' => 'Politik', 'summary' => 'Kurz.']],
        'new_stories' => [['key' => 'new:1', 'label' => 'Haushalt beschlossen']],
    ]);
    app(EntryEnricher::class)->enrichNext($this->user);
    expect($first->fresh()->is_starred)->toBeFalse();

    article($this->user, $this->spiegel, 'Haushalt im Detail');
    rateIntoStory($this->model, $first);
    app(EntryEnricher::class)->enrichNext($this->user);

    expect($first->fresh())->relevance->toBe(2)->is_starred->toBeTrue();
});

test('articles the user starred are never set aside', function () {
    $first = article($this->user, $this->tagesschau, 'Eins', ['created_at' => now()->subMinutes(10)]);
    rateAsOneStory($this->model);
    app(EntryEnricher::class)->enrichNext($this->user);
    $starred = article($this->user, $this->spiegel, 'Zwei', ['is_starred' => true, 'starred_changed_at' => Postgres::timestamp(now())]);
    rateIntoStory($this->model, $first);

    app(EntryEnricher::class)->enrichNext($this->user);

    expect($starred->fresh())->duplicate_of_entry_id->toBeNull()->is_hidden->toBeFalse();
});

test('nothing is set aside when the user turned it off', function () {
    $this->user->forceFill(['settings' => ['ai' => ['merge_stories' => false]]])->save();
    article($this->user, $this->tagesschau, 'Eins', ['created_at' => now()->subMinutes(10)]);
    $second = article($this->user, $this->spiegel, 'Zwei');
    rateAsOneStory($this->model);

    app(EntryEnricher::class)->enrichNext($this->user->fresh());

    expect($second->fresh())->duplicate_of_entry_id->toBeNull()->is_hidden->toBeFalse();
});

test('the article lists where else the news appeared, for its owner only', function () {
    $first = article($this->user, $this->tagesschau, 'Eins', ['created_at' => now()->subMinutes(10)]);
    $second = article($this->user, $this->spiegel, 'Zwei');
    rateAsOneStory($this->model);
    app(EntryEnricher::class)->enrichNext($this->user);

    $this->actingAs($this->user)
        ->getJson(route('api.v1.entries.duplicates', $first->entry_id))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.entry_id', $second->entry_id)
        ->assertJsonPath('data.0.feed_id', $this->spiegel->id);

    $this->actingAs(User::factory()->create())
        ->getJson(route('api.v1.entries.duplicates', $first->entry_id))
        ->assertOk()
        ->assertJsonCount(0, 'data');
});
