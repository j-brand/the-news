<?php

use App\Models\Folder;
use App\Models\Subscription;
use App\Models\User;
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
