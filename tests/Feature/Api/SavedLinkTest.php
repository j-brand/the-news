<?php

use App\Actions\Feeds\ExportOpml;
use App\Enums\FeedType;
use App\Jobs\FetchFullTextJob;
use App\Models\Feed;
use App\Models\User;
use App\Models\UserEntry;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

beforeEach(fn () => Queue::fake());

function saveLink(TestCase $test, string $url, ?string $title = null): TestResponse
{
    return $test->postJson(route('api.v1.mutations'), [
        'client_now' => now()->toIso8601ZuluString('millisecond'),
        'mutations' => [[
            'id' => (string) Str::uuid(),
            'client_ts' => now()->toIso8601ZuluString('millisecond'),
            'type' => 'link.save',
            'url' => $url,
            'title' => $title,
        ]],
    ]);
}

test('a shared link becomes a read-later entry in the users saved links', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    saveLink($this, 'https://example.org/langer-artikel', 'Ein langer Artikel')->assertOk();
    saveLink($this, 'https://example.org/langer-artikel')->assertOk();

    $row = UserEntry::query()->where('user_id', $user->id)->with('entry.feed')->sole();
    expect($row->is_read_later)->toBeTrue()
        ->and($row->entry->title)->toBe('Ein langer Artikel')
        ->and($row->entry->feed->type)->toBe(FeedType::Saved)
        ->and($user->subscriptions()->sole()->feed_id)->toBe($row->feed_id);
    Queue::assertPushedOn('fulltext', FetchFullTextJob::class);
});

test('saved links of different users stay apart', function () {
    $this->actingAs(User::factory()->create());
    saveLink($this, 'https://example.org/a')->assertOk();
    $other = User::factory()->create();
    $this->actingAs($other);
    saveLink($this, 'https://example.org/a')->assertOk();

    expect(Feed::query()->where('type', FeedType::Saved)->count())->toBe(2)
        ->and(UserEntry::query()->where('user_id', $other->id)->count())->toBe(1);
});

test('only http links can be saved', function (string $url) {
    $this->actingAs(User::factory()->create());

    saveLink($this, $url)->assertUnprocessable();
})->with(['javascript' => 'javascript:alert(1)', 'file' => 'file:///etc/passwd']);

test('the saved links feed is never fetched or exported', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    saveLink($this, 'https://example.org/a')->assertOk();

    expect(Feed::query()->due()->where('type', FeedType::Saved)->exists())->toBeFalse()
        ->and(app(ExportOpml::class)->handle($user))->not->toContain('the-news:saved');
});

test('a long shared text as title is shortened instead of losing the link', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    saveLink($this, 'https://example.org/zitat', str_repeat('ä', 1200))->assertOk();

    $row = UserEntry::query()->where('user_id', $user->id)->with('entry')->sole();
    expect($row->entry->title)->toBe(str_repeat('ä', 300));
});
