<?php

use App\Models\Subscription;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function tagMutation(array $mutation): array
{
    return [
        'client_now' => now()->toIso8601ZuluString('millisecond'),
        'mutations' => [['id' => (string) Str::uuid(), 'client_ts' => now()->toIso8601ZuluString('millisecond'), ...$mutation]],
    ];
}

test('tagging an entry creates the tag and shows it everywhere', function () {
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed);

    $this->actingAs($user)
        ->postJson(route('api.v1.mutations'), tagMutation(['type' => 'entry.tag', 'entry_id' => $userEntry->entry_id, 'tag' => 'Wichtig']))
        ->assertOk();

    $tag = $user->tags()->sole();
    expect($tag->name)->toBe('Wichtig');

    $this->getJson(route('api.v1.entries.index', ['view' => 'all', 'tag_id' => $tag->id]))
        ->assertJsonPath('data.0.id', $userEntry->entry_id)
        ->assertJsonPath('data.0.tag_ids', [$tag->id]);
    $this->getJson(route('api.v1.bootstrap'))
        ->assertJsonPath('tags.0.name', 'Wichtig')
        ->assertJsonPath("counts.tags.{$tag->id}", 1);
    $this->getJson(route('api.v1.sync'))
        ->assertJsonPath('states.0.tag_ids', [$tag->id]);
});

test('removing a tag takes it off the entry', function () {
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed);
    $tag = Tag::query()->create(['user_id' => $user->id, 'name' => 'Später']);
    DB::table('entry_tag')->insert(['tag_id' => $tag->id, 'entry_id' => $userEntry->entry_id, 'user_id' => $user->id]);

    $this->actingAs($user)
        ->postJson(route('api.v1.mutations'), tagMutation(['type' => 'entry.untag', 'entry_id' => $userEntry->entry_id, 'tag_id' => $tag->id]))
        ->assertOk();

    $this->assertDatabaseMissing('entry_tag', ['tag_id' => $tag->id, 'entry_id' => $userEntry->entry_id]);
});

test('entries of other users cannot be tagged', function () {
    $owner = User::factory()->create();
    $userEntry = deliver($owner, Subscription::factory()->for($owner)->create()->feed);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('api.v1.mutations'), tagMutation(['type' => 'entry.tag', 'entry_id' => $userEntry->entry_id, 'tag' => 'Fremd']))
        ->assertOk();

    expect(Tag::query()->count())->toBe(0);
});

test('a tag of another user returns 404 as list', function () {
    $foreign = Tag::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Fremd']);

    $this->actingAs(User::factory()->create())
        ->getJson(route('api.v1.entries.index', ['view' => 'all', 'tag_id' => $foreign->id]))
        ->assertNotFound();
});

test('tagged entries stay in the offline set however long ago they were read', function () {
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed, state: [
        'is_read' => true,
        'read_changed_at' => now()->subDays(60),
    ]);
    $tag = Tag::query()->create(['user_id' => $user->id, 'name' => 'Archiv']);
    DB::table('entry_tag')->insert(['tag_id' => $tag->id, 'entry_id' => $userEntry->entry_id, 'user_id' => $user->id]);

    $this->actingAs($user)
        ->getJson(route('api.v1.sync'))
        ->assertJsonPath('states.0.id', $userEntry->entry_id)
        ->assertJsonPath('states.0.offline', true);
});

test('a tag can be removed by name when the client never learned its id', function () {
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed);
    $tag = Tag::query()->create(['user_id' => $user->id, 'name' => 'Offline']);
    DB::table('entry_tag')->insert(['tag_id' => $tag->id, 'entry_id' => $userEntry->entry_id, 'user_id' => $user->id]);

    $this->actingAs($user)
        ->postJson(route('api.v1.mutations'), tagMutation(['type' => 'entry.untag', 'entry_id' => $userEntry->entry_id, 'tag' => 'Offline']))
        ->assertOk();

    $this->assertDatabaseMissing('entry_tag', ['tag_id' => $tag->id, 'entry_id' => $userEntry->entry_id]);
});
