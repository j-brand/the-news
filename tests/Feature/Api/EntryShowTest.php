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
