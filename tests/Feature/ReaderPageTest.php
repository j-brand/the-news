<?php

use App\Models\User;

test('guests are sent to the login page', function (string $path) {
    $this->get($path)->assertRedirect(route('login'));
})->with(['home' => '/', 'deep link' => '/r/feed/1/e/2']);

test('the reader shell is served for every client-side route', function (string $path) {
    $this->withoutVite()
        ->actingAs(User::factory()->create())
        ->get($path)
        ->assertOk()
        ->assertSee('<div id="reader"></div>', escape: false);
})->with(['home' => '/', 'deep link' => '/r/feed/1/e/2']);

test('inertia visits to the reader become a full page load', function () {
    $this->actingAs(User::factory()->create())
        ->get('/r/unread', ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', url('/r/unread'));
});
