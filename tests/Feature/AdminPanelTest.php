<?php

use App\Models\User;

test('guests are redirected to the fortify login', function () {
    $this->get('/admin')->assertRedirect(route('login'));
});

test('verified users can open the admin panel', function () {
    $this->actingAs(User::factory()->create())
        ->get('/admin')
        ->assertOk();
});

test('unverified users cannot open the admin panel', function () {
    $this->actingAs(User::factory()->unverified()->create())
        ->get('/admin')
        ->assertForbidden();
});
