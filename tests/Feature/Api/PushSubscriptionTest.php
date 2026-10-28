<?php

use App\Models\User;

function pushPayload(string $endpoint): array
{
    return [
        'endpoint' => $endpoint,
        'keys' => ['p256dh' => 'BPublicKey', 'auth' => 'AuthSecret'],
        'content_encoding' => 'aes128gcm',
        'device_label' => 'Pixel',
    ];
}

test('a device of a known push service is registered and can be removed', function () {
    $user = User::factory()->create();
    $endpoint = 'https://fcm.googleapis.com/fcm/send/abc123';

    $this->actingAs($user)
        ->postJson(route('api.v1.push-subscriptions.store'), pushPayload($endpoint))
        ->assertCreated();

    expect($user->pushSubscriptions()->sole())
        ->endpoint->toBe($endpoint)
        ->device_label->toBe('Pixel');

    $this->deleteJson(route('api.v1.push-subscriptions.destroy'), ['endpoint' => $endpoint])->assertNoContent();
    expect($user->pushSubscriptions()->count())->toBe(0);
});

test('endpoints outside the known push services return 422', function (string $endpoint) {
    $this->actingAs(User::factory()->create())
        ->postJson(route('api.v1.push-subscriptions.store'), pushPayload($endpoint))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('endpoint');
})->with([
    'internal host' => 'https://10.0.0.5/push',
    'look-alike domain' => 'https://fcm.googleapis.com.evil.example/push',
    'plain http' => 'http://fcm.googleapis.com/fcm/send/abc',
]);

test('guests get 401', function () {
    $this->postJson(route('api.v1.push-subscriptions.store'), pushPayload('https://fcm.googleapis.com/x'))->assertUnauthorized();
});
