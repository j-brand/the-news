<?php

namespace App\Http\Middleware;

use App\Services\Content\ContentSanitizer;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers for web responses: a Content Security Policy with a per-request nonce (Vite adds
 * it to its tags, the root views to their inline script), no framing, no MIME sniffing, no indexing.
 * HSTS is set by nginx.
 *
 * Feed content is the reason for the policy: it is sanitized, the CSP is the second line. Its images
 * go through the image proxy ('self'), audio and video load from their hosts, iframes only from the
 * embed hosts the sanitizer keeps. The referrer policy stays the browser default because YouTube
 * embeds refuse to play without the origin as referrer.
 *
 * The admin panel (Filament) passes `without-csp`: Livewire and Alpine evaluate inline expressions,
 * which a strict policy would block. While the Vite dev server runs locally, its origin and
 * WebSocket (HMR) are allowed as well.
 */
class SecurityHeaders
{
    public const string WITHOUT_CSP = self::class.':without-csp';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $withCsp = $mode !== 'without-csp';
        $nonce = $withCsp ? Vite::useCspNonce() : null;

        $response = $next($request);

        if ($nonce !== null && ! $response->headers->has('Content-Security-Policy')) {
            $response->headers->set('Content-Security-Policy', $this->contentSecurityPolicy($nonce));
        }

        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    protected function contentSecurityPolicy(string $nonce): string
    {
        $devServer = $this->devServerOrigin();
        $dev = $devServer === null ? '' : " {$devServer}";

        $directives = [
            'default-src' => "'self'{$dev}",
            'script-src' => "'self' 'nonce-{$nonce}'{$dev}",
            'style-src' => "'self' 'unsafe-inline'{$dev}",
            'img-src' => "'self' data: blob:{$dev}",
            'media-src' => "'self' https:",
            'frame-src' => implode(' ', array_map(fn (string $host): string => "https://{$host}", ContentSanitizer::IFRAME_HOSTS)),
            'connect-src' => $devServer === null ? null : "'self'{$dev} ws: wss:",
            'worker-src' => "'self'",
            'object-src' => "'none'",
            'frame-ancestors' => "'none'",
            'base-uri' => "'self'",
            'form-action' => "'self'",
        ];

        return collect($directives)
            ->filter()
            ->map(fn (string $sources, string $directive): string => "{$directive} {$sources}")
            ->implode('; ');
    }

    /**
     * Origin of the Vite dev server (e.g. "https://vite.example.org"), only in the local environment
     * while the hot file exists; null otherwise.
     */
    protected function devServerOrigin(): ?string
    {
        if (! app()->isLocal() || ! Vite::isRunningHot()) {
            return null;
        }

        $url = parse_url((string) Vite::devServerUrl());

        if (! isset($url['scheme'], $url['host'])) {
            return null;
        }

        return $url['scheme'].'://'.$url['host'].(isset($url['port']) ? ':'.$url['port'] : '');
    }
}
