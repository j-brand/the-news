<?php

use App\Models\User;
use Illuminate\Support\Facades\Vite;

test('the reader gets a content security policy whose nonce is on the inline script', function () {
    $response = $this->withoutVite()
        ->actingAs(User::factory()->create())
        ->get('/');

    $response->assertOk();
    preg_match('/<script nonce="([^"]+)">/', $response->getContent(), $match);
    expect($match)->toHaveCount(2);
    $response->assertHeader('Content-Security-Policy', implode('; ', [
        "default-src 'self'",
        "script-src 'self' 'nonce-{$match[1]}'",
        "style-src 'self' 'unsafe-inline'",
        "img-src 'self' data: blob:",
        "media-src 'self' https:",
        'frame-src https://www.youtube-nocookie.com https://player.vimeo.com',
        "worker-src 'self'",
        "object-src 'none'",
        "frame-ancestors 'none'",
        "base-uri 'self'",
        "form-action 'self'",
    ]));
    $response->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
});

test('the admin panel gets the security headers but no content security policy', function () {
    $response = $this->actingAs(User::factory()->create())->get('/admin');

    $response->assertOk()
        ->assertHeaderMissing('Content-Security-Policy')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
});

test('the policy allows the local vite dev server and its websocket', function () {
    app()->detectEnvironment(fn (): string => 'local');
    $hotFile = tempnam(sys_get_temp_dir(), 'hot');
    file_put_contents($hotFile, 'https://vite.example.org');
    Vite::useHotFile($hotFile);

    $response = $this->actingAs(User::factory()->create())->get('/');

    unlink($hotFile);
    $response->assertOk();
    expect($response->headers->get('Content-Security-Policy'))
        ->toContain("default-src 'self' https://vite.example.org;")
        ->toContain("connect-src 'self' https://vite.example.org ws: wss:");
});
