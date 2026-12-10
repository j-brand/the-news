<?php

use App\Models\Folder;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->user = User::factory()->create();
    $rated = Folder::factory()->for($this->user)->create(['ai_enabled' => true]);
    $left = Folder::factory()->for($this->user)->create(['ai_enabled' => true, 'in_my_feed' => false]);
    $unrated = Folder::factory()->for($this->user)->create(['ai_enabled' => false]);
    $feed = Subscription::factory()->for($this->user)->create(['folder_id' => $rated->id])->feed;

    $this->important = deliver($this->user, $feed, state: ['relevance' => 2]);
    $this->others = [
        deliver($this->user, $feed, state: ['relevance' => 1]),
        // Not rated yet.
        deliver($this->user, $feed),
        deliver($this->user, Subscription::factory()->for($this->user)->create(['folder_id' => $left->id])->feed, state: ['relevance' => 3]),
        deliver($this->user, Subscription::factory()->for($this->user)->create(['folder_id' => $unrated->id])->feed, state: ['relevance' => 3]),
        deliver($this->user, Subscription::factory()->for($this->user)->create()->feed, state: ['relevance' => 3]),
    ];
    deliver($this->user, $feed, state: ['relevance' => 3, 'is_read' => true]);
});

test('my feed lists the important articles of rated folders that are in it', function () {
    $this->actingAs($this->user)
        ->getJson(route('api.v1.entries.index', ['view' => 'unread', 'my_feed' => 1]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->important->entry_id);
});

test('the bootstrap counts my feed and marks the folders in it', function () {
    $response = $this->actingAs($this->user)->getJson(route('api.v1.bootstrap'))->assertOk();

    expect($response->json('counts.my_feed'))->toBe(1)
        ->and(collect($response->json('folders'))->pluck('in_my_feed')->all())->toEqualCanonicalizing([true, false, false]);
});

test('mark all as read in my feed leaves the other articles unread', function () {
    $this->actingAs($this->user)->postJson(route('api.v1.mutations'), [
        'client_now' => now()->toIso8601ZuluString('millisecond'),
        'mutations' => [[
            'id' => (string) Str::uuid(),
            'client_ts' => now()->toIso8601ZuluString('millisecond'),
            'type' => 'entries.mark_read',
            'scope' => ['view' => 'unread', 'my_feed' => true],
            'max_id' => $this->user->userEntries()->max('id'),
        ]],
    ])->assertOk()->assertJsonPath('counts.my_feed', 0);

    expect($this->important->fresh()->is_read)->toBeTrue()
        ->and(collect($this->others)->map(fn ($row) => $row->fresh()->is_read)->unique()->all())->toBe([false]);
});
