<?php

use App\Services\Http\HostResolver;
use App\Services\Http\HttpFetchException;
use App\Services\Http\SafeHttpClient;
use Illuminate\Support\Facades\Http;
use Tests\Support\StaticHostResolver;

function client(): SafeHttpClient
{
    return app(SafeHttpClient::class);
}

test('it fetches public urls', function () {
    Http::fake(['https://example.com/feed' => Http::response('hello', 200, ['ETag' => '"abc"'])]);

    $result = client()->get('https://example.com/feed');

    expect($result->status)->toBe(200)
        ->and($result->body)->toBe('hello')
        ->and($result->header('etag'))->toBe('"abc"');
});

test('it blocks hosts resolving to private addresses', function (string $ip) {
    $this->app->instance(HostResolver::class, new StaticHostResolver(['intranet.example' => [$ip]]));

    client()->get('http://intranet.example/');
})->with(['127.0.0.1', '10.0.0.5', '192.168.1.10', '169.254.169.254', '100.64.0.1', '::1', 'fd00::1', '::ffff:127.0.0.1'])
    ->throws(HttpFetchException::class);

test('it allows private hosts when configured', function () {
    config(['thenews.http.allow_private_hosts' => true]);
    $this->app->instance(HostResolver::class, new StaticHostResolver(['nas.local' => ['192.168.1.10']]));
    Http::fake(['http://nas.local/*' => Http::response('ok')]);

    expect(client()->get('http://nas.local/feed')->body)->toBe('ok');
});

test('it rejects non-http schemes', function () {
    client()->get('file:///etc/passwd');
})->throws(HttpFetchException::class);

test('it re-checks every redirect hop', function () {
    $this->app->instance(HostResolver::class, new StaticHostResolver(['internal.example' => ['10.1.2.3']]));
    Http::fake(['https://example.com/r' => Http::response('', 302, ['Location' => 'http://internal.example/secret'])]);

    client()->get('https://example.com/r');
})->throws(HttpFetchException::class, 'non-public');

test('it reports the final url of permanent redirects', function () {
    Http::fake([
        'https://old.example.com/feed' => Http::response('', 301, ['Location' => 'https://new.example.com/feed']),
        'https://new.example.com/feed' => Http::response('moved'),
    ]);

    $result = client()->get('https://old.example.com/feed');

    expect($result->url)->toBe('https://new.example.com/feed')
        ->and($result->permanentUrl)->toBe('https://new.example.com/feed');
});

test('temporary redirects do not set a permanent url', function () {
    Http::fake([
        'https://a.example.com/feed' => Http::response('', 302, ['Location' => '/other']),
        'https://a.example.com/other' => Http::response('x'),
    ]);

    expect(client()->get('https://a.example.com/feed')->permanentUrl)->toBeNull();
});

test('it enforces the size limit', function () {
    Http::fake(['https://big.example.com/*' => Http::response(str_repeat('a', 2048))]);

    client()->get('https://big.example.com/feed', maxBytes: 1024);
})->throws(HttpFetchException::class, 'exceeds');

test('it never streams so ip pinning via curl stays effective', function () {
    // Regression: Guzzle's stream handler rejects the CURLOPT_RESOLVE pin.
    expect(file_get_contents(app_path('Services/Http/SafeHttpClient.php')))->not->toContain("'stream' => true");
});

test('percent-encoded host names are rejected before they reach curl', function () {
    client()->get('http://exa%6dple.com/feed');
})->throws(HttpFetchException::class, 'invalid host name');
