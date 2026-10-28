<?php

use Illuminate\Support\Facades\File;

test('the service worker is served from the root with scope and revalidation headers', function () {
    $built = public_path('build/sw.js');
    $existed = File::exists($built);
    if (! $existed) {
        File::ensureDirectoryExists(dirname($built));
        File::put($built, '// test');
    }

    try {
        $response = $this->get('/sw.js');

        $response->assertOk()
            ->assertHeader('Service-Worker-Allowed', '/')
            ->assertHeaderMissing('Set-Cookie');
        expect($response->headers->get('Content-Type'))->toStartWith('application/javascript')
            ->and($response->headers->get('Cache-Control'))->toContain('no-cache');
    } finally {
        if (! $existed) {
            File::delete($built);
        }
    }
});
