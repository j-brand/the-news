<?php

use App\Models\Subscription;
use App\Models\User;

test('guests get 401', function () {
    $this->getJson(route('api.v1.search', ['q' => 'München']))->assertUnauthorized();
});

test('search is accent and spelling tolerant and ranks title matches first', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $inBody = deliver($user, $feed, ['title' => 'Wetterbericht', 'content_plain' => 'Sonnig in München und Umgebung.']);
    $inTitle = deliver($user, $feed, ['title' => 'Neue Brücke in München eröffnet', 'content_plain' => 'Die Stadt feiert.']);
    deliver($user, $feed, ['title' => 'Hamburg', 'content_plain' => 'Nichts zu sehen.']);
    deliver($user, $feed, ['title' => 'München versteckt', 'content_plain' => 'x'], ['is_hidden' => true]);
    deliver(User::factory()->create(), $feed, ['title' => 'München bei anderen', 'content_plain' => 'x']);

    $response = $this->actingAs($user)
        ->getJson(route('api.v1.search', ['q' => 'Muenchen']))
        ->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$inTitle->entry_id, $inBody->entry_id])
        ->and($response->json('next_page'))->toBeNull();
});

test('a query that is too short returns 422', function () {
    $this->actingAs(User::factory()->create())
        ->getJson(route('api.v1.search', ['q' => 'a']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('q');
});
