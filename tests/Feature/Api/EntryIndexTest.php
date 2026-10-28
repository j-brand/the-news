<?php

use App\Models\Folder;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Testing\TestResponse;

function entryIds(TestResponse $response): array
{
    return collect($response->json('data'))->pluck('id')->all();
}

test('guests get 401', function () {
    $this->getJson(route('api.v1.entries.index', ['view' => 'all']))->assertUnauthorized();
});

test('the unread list shows only visible unread entries of subscribed feeds', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $unsubscribed = Subscription::factory()->create()->feed;

    $unread = deliver($user, $feed);
    deliver($user, $feed, state: ['is_read' => true]);
    deliver($user, $feed, state: ['is_hidden' => true]);
    deliver($user, $unsubscribed);
    deliver(User::factory()->create(), $feed);

    $response = $this->actingAs($user)->getJson(route('api.v1.entries.index', ['view' => 'unread']));

    $response->assertOk()->assertJsonMissingPath('data.0.content_html');
    expect(entryIds($response))->toBe([$unread->entry_id]);
});

test('starred and read later lists keep entries of unsubscribed feeds', function (string $view, string $flag) {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $unsubscribed = Subscription::factory()->create()->feed;

    $kept = deliver($user, $unsubscribed, state: [$flag => true, 'is_read' => true]);
    deliver($user, $feed);

    $response = $this->actingAs($user)->getJson(route('api.v1.entries.index', ['view' => $view]));

    expect(entryIds($response))->toBe([$kept->entry_id]);
})->with([
    'starred' => ['starred', 'is_starred'],
    'read later' => ['later', 'is_read_later'],
]);

test('lists can be narrowed to a feed or a folder', function () {
    $user = User::factory()->create();
    $folder = Folder::factory()->for($user)->create();
    $inFolder = Subscription::factory()->for($user)->create(['folder_id' => $folder->id])->feed;
    $outside = Subscription::factory()->for($user)->create()->feed;

    $folderEntry = deliver($user, $inFolder);
    $outsideEntry = deliver($user, $outside);

    $this->actingAs($user);

    expect(entryIds($this->getJson(route('api.v1.entries.index', ['view' => 'all', 'folder_id' => $folder->id]))))
        ->toBe([$folderEntry->entry_id])
        ->and(entryIds($this->getJson(route('api.v1.entries.index', ['view' => 'all', 'feed_id' => $outside->id]))))
        ->toBe([$outsideEntry->entry_id]);
});

test('a folder of another user returns 404', function () {
    $this->actingAs(User::factory()->create())
        ->getJson(route('api.v1.entries.index', ['view' => 'all', 'folder_id' => Folder::factory()->create()->id]))
        ->assertNotFound();
});

test('keyset pages have no gaps or duplicates when publish times are equal', function (string $order) {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $sameTime = now()->subHour()->startOfSecond();
    foreach (range(1, 5) as $i) {
        deliver($user, $feed, ['published_at' => $sameTime]);
    }
    deliver($user, $feed, ['published_at' => $sameTime->copy()->subMinute()]);

    $this->actingAs($user);
    $seen = [];
    $cursor = null;

    do {
        $page = $this->getJson(route('api.v1.entries.index', array_filter([
            'view' => 'all', 'order' => $order, 'limit' => 2, 'cursor' => $cursor,
        ])))->assertOk();
        $seen = [...$seen, ...entryIds($page)];
        $cursor = $page->json('next_cursor');
    } while ($cursor !== null);

    $expected = $user->userEntries()
        ->orderBy('published_at', $order === 'oldest' ? 'asc' : 'desc')
        ->orderBy('entry_id', $order === 'oldest' ? 'asc' : 'desc')
        ->pluck('entry_id')
        ->all();

    expect($seen)->toBe($expected);
})->with(['newest', 'oldest']);

test('an invalid cursor returns 422', function () {
    $this->actingAs(User::factory()->create())
        ->getJson(route('api.v1.entries.index', ['view' => 'all', 'cursor' => 'nonsense']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cursor' => 'Der Cursor ist ungültig.']);
});

test('the response carries the high-water mark for mark all as read', function () {
    $user = User::factory()->create();
    $latest = deliver($user, Subscription::factory()->for($user)->create()->feed);

    $this->actingAs($user)
        ->getJson(route('api.v1.entries.index', ['view' => 'all']))
        ->assertJsonPath('high_water_mark', $latest->id);
});
