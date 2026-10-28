<?php

use App\Models\Subscription;
use App\Models\User;
use App\Services\Images\ImageProxy;

test('content is returned with images routed through the proxy', function () {
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed, [
        'content_html' => '<p>Text <img src="https://cdn.example.com/a.jpg"></p>',
    ]);

    $html = $this->actingAs($user)
        ->getJson(route('api.v1.entries.show', $userEntry->entry_id))
        ->assertOk()
        ->assertJsonPath('data.id', $userEntry->entry_id)
        ->json('data.content_html');

    expect($html)->toContain('src="'.app(ImageProxy::class)->url('https://cdn.example.com/a.jpg').'"')
        ->not->toContain('src="https://cdn.example.com');
});

test('an entry delivered only to another user returns 404', function () {
    $owner = User::factory()->create();
    $userEntry = deliver($owner, Subscription::factory()->for($owner)->create()->feed);

    $this->actingAs(User::factory()->create())
        ->getJson(route('api.v1.entries.show', $userEntry->entry_id))
        ->assertNotFound();
});

test('the batch endpoint returns content only for entries delivered to the user', function () {
    $user = User::factory()->create();
    $mine = deliver($user, Subscription::factory()->for($user)->create()->feed, ['content_html' => '<p>Mein Text</p>']);
    $owner = User::factory()->create();
    $foreign = deliver($owner, Subscription::factory()->for($owner)->create()->feed);

    $response = $this->actingAs($user)
        ->postJson(route('api.v1.entries.batch'), ['ids' => [$mine->entry_id, $foreign->entry_id]])
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $mine->entry_id);

    expect($response->json('data.0.content_html'))->toBe('<p>Mein Text</p>');
});

test('the batch endpoint rejects more ids than one batch allows', function () {
    config(['thenews.offline.content_batch_size' => 2]);

    $this->actingAs(User::factory()->create())
        ->postJson(route('api.v1.entries.batch'), ['ids' => [1, 2, 3]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('ids');
});
