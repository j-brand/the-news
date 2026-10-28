<?php

use App\Services\Http\HostResolver;
use App\Services\Images\ImageProxy;
use Illuminate\Support\Facades\Http;
use Tests\Support\StaticHostResolver;

function imageProxy(): ImageProxy
{
    return app(ImageProxy::class);
}

test('proxied urls round-trip through the signature check', function () {
    $url = imageProxy()->url('https://cdn.example.com/a b.jpg?w=1');

    expect($url)->toStartWith('/img/');

    [, , $signature, $encoded] = explode('/', $url);

    expect(imageProxy()->verify($signature, $encoded))->toBe('https://cdn.example.com/a b.jpg?w=1');
});

test('non-http sources are left alone', function (string $src) {
    expect(imageProxy()->url($src))->toBe($src);
})->with([
    'data uri' => 'data:image/png;base64,iVBORw0KGgo=',
    'relative path' => '/favicon.ico',
]);

test('content html gets proxied image sources, srcsets and posters', function () {
    $html = '<p><img src="https://a.example/1.jpg" srcset="https://a.example/c_fill,w_100/1.jpg 100w,https://a.example/2.jpg 2x">'
        .'<img src="data:image/gif;base64,R0lGOD=">'
        .'<video poster="https://a.example/p.jpg"></video><a href="https://a.example/">Link</a></p>';

    $rewritten = imageProxy()->rewriteHtml($html);

    preg_match('/srcset="([^"]+)"/', (string) $rewritten, $srcset);

    expect($rewritten)
        ->toContain('src="'.imageProxy()->url('https://a.example/1.jpg').'"')
        ->toContain('poster="'.imageProxy()->url('https://a.example/p.jpg').'"')
        ->toContain('src="data:image/gif;base64,R0lGOD="')
        ->toContain('href="https://a.example/"')
        ->and($srcset[1])->toBe(
            imageProxy()->url('https://a.example/c_fill,w_100/1.jpg').' 100w, '.imageProxy()->url('https://a.example/2.jpg').' 2x'
        );
});

test('the proxy serves remote images with long-lived cache and a restrictive csp', function () {
    Http::fake(['https://cdn.example.com/pic.png' => Http::response('PNGDATA', 200, ['Content-Type' => 'image/png'])]);

    $response = $this->get(imageProxy()->url('https://cdn.example.com/pic.png'));

    $response->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox")
        ->assertHeaderMissing('Set-Cookie');
    expect($response->getContent())->toBe('PNGDATA')
        ->and($response->headers->get('Cache-Control'))->toContain('max-age=31536000');
});

test('the proxy returns 403 for a forged signature', function () {
    $encoded = explode('/', imageProxy()->url('https://cdn.example.com/pic.png'))[3];

    $this->get('/img/'.str_repeat('0', 32).'/'.$encoded)->assertForbidden();
});

test('the proxy returns 502 for hosts resolving to private addresses', function () {
    $this->app->instance(HostResolver::class, new StaticHostResolver(['intranet.example' => ['10.0.0.5']]));

    $this->get(imageProxy()->url('http://intranet.example/secret.png'))->assertStatus(502);
});

test('the proxy returns 415 for responses that are not images', function () {
    Http::fake(['https://cdn.example.com/page' => Http::response('<html>', 200, ['Content-Type' => 'text/html'])]);

    $this->get(imageProxy()->url('https://cdn.example.com/page'))->assertStatus(415);
});

test('the proxy returns 404 when the origin has no such image', function () {
    Http::fake(['https://cdn.example.com/gone.png' => Http::response('', 404)]);

    $this->get(imageProxy()->url('https://cdn.example.com/gone.png'))->assertNotFound();
});
