<?php

namespace App\Http\Controllers;

use App\Services\Cinema\MoviePosters;
use App\Services\Http\HttpFetchException;
use App\Services\Http\SafeHttpClient;
use App\Services\Images\ImageProxy;
use Illuminate\Http\Response;

/**
 * Serves remote images for the reader. Registered outside the `web` group
 * (no session, no cookies) so responses are cacheable; the HMAC signature is
 * the only authorization, and SafeHttpClient guards against SSRF.
 */
class ImageProxyController extends Controller
{
    private const string CONTENT_SECURITY_POLICY = "default-src 'none'; style-src 'unsafe-inline'; sandbox";

    public function __construct(
        private readonly ImageProxy $proxy,
        private readonly SafeHttpClient $client,
    ) {}

    public function __invoke(string $signature, string $encodedUrl): Response
    {
        $url = $this->proxy->verify($signature, $encodedUrl);

        abort_if($url === null, 403);

        try {
            $result = $this->client->get(
                $url,
                ['Accept' => 'image/avif,image/webp,image/*;q=0.8'],
                (int) config('thenews.images.max_bytes'),
            );
        } catch (HttpFetchException) {
            return $this->failure(502);
        }

        if (! $result->successful()) {
            return $this->failure($result->status >= 400 && $result->status < 500 ? 404 : 502);
        }

        $contentType = $result->contentType();

        if (! str_starts_with($contentType, 'image/')) {
            return $this->failure(415);
        }

        return response($result->body, 200, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'public, max-age='.(MoviePosters::isImageUrl($url) ? MoviePosters::KEEP_DAYS * 86400 : 31536000).', immutable',
            'X-Content-Type-Options' => 'nosniff',
            // An SVG opened directly must not run scripts on our origin.
            'Content-Security-Policy' => self::CONTENT_SECURITY_POLICY,
        ]);
    }

    /**
     * Short-lived negative caching, so a broken image is retried later.
     */
    private function failure(int $status): Response
    {
        return response('', $status, [
            'Cache-Control' => 'public, max-age=300',
            'Content-Security-Policy' => self::CONTENT_SECURITY_POLICY,
        ]);
    }
}
