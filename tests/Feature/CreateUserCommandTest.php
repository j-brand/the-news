<?php

use App\Models\User;

test('it creates a verified user', function () {
    $this->artisan('app:create-user', ['--name' => 'Johannes', '--email' => 'johannes@example.com', '--admin' => true])
        ->expectsQuestion('Passwort', 'a-long-secret-password')
        ->assertSuccessful();

    $user = User::where('email', 'johannes@example.com')->firstOrFail();

    expect($user->hasVerifiedEmail())->toBeTrue()
        ->and($user->is_admin)->toBeTrue();
});

test('it rejects a duplicate email', function () {
    User::factory()->create(['email' => 'taken@example.com']);

    $this->artisan('app:create-user', ['--name' => 'X', '--email' => 'taken@example.com'])
        ->expectsQuestion('Passwort', 'a-long-secret-password')
        ->assertFailed();

    expect(User::where('email', 'taken@example.com')->count())->toBe(1);
});
