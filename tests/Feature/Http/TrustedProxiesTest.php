<?php

use App\Providers\AppServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Applies app.trusted_proxies (from TRUSTED_PROXIES) as the app does at boot and adds a route that
 * reports what the request looks like behind the proxy. The config is set directly: reloading the
 * environment in a test would read the developer's own .env.
 *
 * @param  list<string>  $proxies
 */
function bootWithTrustedProxies(array $proxies): void
{
    config(['app.trusted_proxies' => $proxies]);
    (new AppServiceProvider(app()))->boot();

    Route::get('proxy-probe', fn (Request $request) => [
        'ip' => $request->ip(),
        'secure' => $request->isSecure(),
        'host' => $request->getHost(),
    ]);
}

$forwarded = [
    'X-Forwarded-For' => '203.0.113.7',
    'X-Forwarded-Proto' => 'https',
    'X-Forwarded-Host' => 'news.example.org',
    'X-Forwarded-Port' => '443',
];

it('believes the forwarded headers of a configured proxy', function () use ($forwarded) {
    bootWithTrustedProxies(['10.0.0.0/8', '192.168.40.2']);

    $this->withServerVariables(['REMOTE_ADDR' => '192.168.40.2'])
        ->withHeaders($forwarded)
        ->get('/proxy-probe')
        ->assertExactJson(['ip' => '203.0.113.7', 'secure' => true, 'host' => 'news.example.org']);
});

it('ignores forwarded headers from any other address', function () use ($forwarded) {
    bootWithTrustedProxies(['192.168.40.2']);

    $this->withServerVariables(['REMOTE_ADDR' => '192.168.40.99'])
        ->withHeaders($forwarded)
        ->get('/proxy-probe')
        ->assertExactJson(['ip' => '192.168.40.99', 'secure' => false, 'host' => 'localhost']);
});

it('trusts no proxy without TRUSTED_PROXIES, as in production', function () use ($forwarded) {
    bootWithTrustedProxies([]);

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders($forwarded)
        ->get('/proxy-probe')
        ->assertExactJson(['ip' => '127.0.0.1', 'secure' => false, 'host' => 'localhost']);
});
