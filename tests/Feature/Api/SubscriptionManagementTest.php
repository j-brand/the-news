<?php

use App\Enums\UnreadIndicator;
use App\Models\Folder;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Feeds\Discovery\FeedSearchException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

beforeEach(fn () => Queue::fake());

function discoverToken(TestCase $test): string
{
    Http::fake(['https://blog.example.com/' => Http::response(fixtureBody('html/blog.html'))]);

    return $test->postJson(route('api.v1.discover'), ['input' => 'https://blog.example.com/'])
        ->assertOk()
        ->assertJsonPath('data.0.url', 'https://blog.example.com/feed.xml')
        ->json('data.0.token');
}

test('guests get 401', function () {
    $this->postJson(route('api.v1.discover'), ['input' => 'https://blog.example.com/'])->assertUnauthorized();
});

test('a discovered feed can be subscribed into a folder', function () {
    $user = User::factory()->create();
    $folder = Folder::factory()->for($user)->create();
    $this->actingAs($user);

    $this->postJson(route('api.v1.subscriptions.store'), [
        'candidate' => discoverToken($this),
        'folder_id' => $folder->id,
        'title' => 'Mein Blog',
    ])->assertCreated()->assertJsonPath('data.title', 'Mein Blog');

    $subscription = $user->subscriptions()->with('feed')->sole();
    expect($subscription->feed->url)->toBe('https://blog.example.com/feed.xml')
        ->and($subscription->folder_id)->toBe($folder->id);
});

test('only candidates found by the server can be subscribed', function (callable $tamper) {
    $user = User::factory()->create();
    $this->actingAs($user);
    $token = $tamper(discoverToken($this));

    $this->postJson(route('api.v1.subscriptions.store'), ['candidate' => $token])->assertUnprocessable();

    expect($user->subscriptions()->count())->toBe(0);
})->with([
    'edited payload' => [fn (string $token) => rtrim(strtr(base64_encode(json_encode(['url' => 'https://evil.example/feed', 'type' => 'scraper', 'source_config' => ['item' => 'a']])), '+/', '-_'), '=').'.'.explode('.', $token)[1]],
    'token of another user' => [function (string $token) {
        test()->actingAs(User::factory()->create());

        return $token;
    }],
]);

test('a search term returns feed search results that can be subscribed', function () {
    Http::fake(['https://cloud.feedly.com/v3/search/feeds*' => Http::response(fixtureBody('feedly/search-heise.json'))]);
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->postJson(route('api.v1.discover'), ['input' => 'heise'])
        ->assertOk()
        ->assertJsonPath('meta.search', true)
        ->assertJsonPath('data.0.url', 'https://www.heise.de/rss/heise.rdf')
        ->assertJsonPath('data.0.subscribers', 150789)
        ->assertJsonPath('data.0.description', 'Nachrichten nicht nur aus der Welt der Computer & mehr');
    expect($response->json('data.0.icon'))->toStartWith('/img/');

    $this->postJson(route('api.v1.subscriptions.store'), ['candidate' => $response->json('data.0.token')])->assertCreated();

    expect($user->subscriptions()->with('feed')->sole()->feed->url)->toBe('https://www.heise.de/rss/heise.rdf');
});

test('a turned off feed search sends nothing and says so', function () {
    Http::fake();
    $this->actingAs(User::factory()->create(['settings' => ['feed_search' => false]]));

    $this->postJson(route('api.v1.discover'), ['input' => 'heise'])
        ->assertUnprocessable()
        ->assertJsonPath('message', __('Feed search is turned off (administration → General). Enter a website or feed address.'));
    Http::assertNothingSent();
});

test('a failing feed search is reported with its own message', function () {
    Exceptions::fake();
    Http::fake(['https://cloud.feedly.com/v3/search/feeds*' => Http::response('', 503)]);
    $this->actingAs(User::factory()->create());

    $this->postJson(route('api.v1.discover'), ['input' => 'heise'])
        ->assertUnprocessable()
        ->assertJsonPath('message', __('The feed search is not available right now. Try again later or enter an address.'));
    Exceptions::assertReported(FeedSearchException::class);
});

test('a folder of another user cannot be used', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->postJson(route('api.v1.subscriptions.store'), [
        'candidate' => discoverToken($this),
        'folder_id' => Folder::factory()->create()->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('folder_id');
});

test('subscriptions can be renamed, moved and removed, but only ones own', function () {
    $user = User::factory()->create();
    $mine = Subscription::factory()->for($user)->create();
    $folder = Folder::factory()->for($user)->create();
    $foreign = Subscription::factory()->create();
    $this->actingAs($user);

    $this->patchJson(route('api.v1.subscriptions.update', $mine->id), ['title_override' => 'Neu', 'folder_id' => $folder->id])
        ->assertOk()
        ->assertJsonPath('data.folder_id', $folder->id);
    $this->patchJson(route('api.v1.subscriptions.update', $foreign->id), ['title_override' => 'Fremd'])->assertNotFound();
    $this->deleteJson(route('api.v1.subscriptions.destroy', $foreign->id))->assertNotFound();
    $this->deleteJson(route('api.v1.subscriptions.destroy', $mine->id))->assertNoContent();

    expect($mine->fresh())->toBeNull()
        ->and($foreign->fresh()->title_override)->toBeNull();
});

test('folders are created per user with unique names', function () {
    $user = User::factory()->create();
    Folder::factory()->for($user)->create(['name' => 'Technik']);
    $this->actingAs($user);

    $this->postJson(route('api.v1.folders.store'), ['name' => 'Technik'])->assertUnprocessable();
    $this->postJson(route('api.v1.folders.store'), ['name' => 'Kultur'])->assertCreated()->assertJsonPath('data.name', 'Kultur');
});

test('a folder can show a dot instead of its unread count', function () {
    $user = User::factory()->create();
    $mine = Folder::factory()->for($user)->create();
    $foreign = Folder::factory()->create();
    $this->actingAs($user);

    $this->patchJson(route('api.v1.folders.update', $mine->id), ['unread_indicator' => 'dot'])
        ->assertOk()
        ->assertJsonPath('data.unread_indicator', 'dot');
    $this->patchJson(route('api.v1.folders.update', $mine->id), ['unread_indicator' => 'bubble'])->assertUnprocessable();
    $this->patchJson(route('api.v1.folders.update', $foreign->id), ['unread_indicator' => 'dot'])->assertNotFound();

    $this->getJson(route('api.v1.bootstrap'))
        ->assertJsonPath('folders.0.unread_indicator', 'dot');
    expect($foreign->fresh()->unread_indicator)->toBe(UnreadIndicator::Count);
});

test('the expiry of unread articles can be set per feed and folder', function (?int $hours) {
    $user = User::factory()->create();
    $folder = Folder::factory()->for($user)->create(['expire_hours' => 24, 'unread_indicator' => UnreadIndicator::Dot]);
    $subscription = Subscription::factory()->for($user)->create(['folder_id' => $folder->id, 'title_override' => 'Mein Blog', 'expire_hours' => 24]);
    $this->actingAs($user);

    $this->patchJson(route('api.v1.subscriptions.update', $subscription->id), ['expire_hours' => $hours])
        ->assertOk()
        ->assertJsonPath('data.expire_hours', $hours);
    $this->patchJson(route('api.v1.folders.update', $folder->id), ['expire_hours' => $hours])
        ->assertOk()
        ->assertJsonPath('data.expire_hours', $hours);

    $this->getJson(route('api.v1.bootstrap'))
        ->assertJsonPath('subscriptions.0.expire_hours', $hours)
        ->assertJsonPath('subscriptions.0.title', 'Mein Blog')
        ->assertJsonPath('subscriptions.0.folder_id', $folder->id)
        ->assertJsonPath('folders.0.expire_hours', $hours)
        ->assertJsonPath('folders.0.unread_indicator', 'dot');
})->with(['three days' => 72, 'never' => 0, 'inherited' => null]);

test('only the offered expiry times are accepted', function () {
    $user = User::factory()->create();
    $folder = Folder::factory()->for($user)->create();
    $subscription = Subscription::factory()->for($user)->create();
    $this->actingAs($user);

    $this->patchJson(route('api.v1.subscriptions.update', $subscription->id), ['expire_hours' => 1])->assertJsonValidationErrors('expire_hours');
    $this->patchJson(route('api.v1.folders.update', $folder->id), ['expire_hours' => -6])->assertJsonValidationErrors('expire_hours');
});
