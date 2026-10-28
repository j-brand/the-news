<?php

namespace App\Services\Images;

use App\Support\Url;
use Dom\HTMLDocument;

/**
 * Routes remote images through `/img/{signature}/{url}` so the reader never
 * contacts third-party hosts directly (privacy) and every image is same-origin
 * (the PWA can cache it without opaque-response quota penalties).
 *
 * Content is stored with original URLs; rewriting happens on output, so a new
 * APP_KEY only changes the signatures, not the stored HTML.
 */
class ImageProxy
{
    /**
     * Proxy URL for an image, or the input unchanged when it is not http(s).
     */
    public function url(string $src): string
    {
        if (! Url::isHttp($src)) {
            return $src;
        }

        return route('image-proxy', [
            'signature' => $this->sign($src),
            'encodedUrl' => rtrim(strtr(base64_encode($src), '+/', '-_'), '='),
        ], absolute: false);
    }

    public function urlOrNull(?string $src): ?string
    {
        return $src === null || $src === '' ? null : $this->url($src);
    }

    /**
     * Rewrite image sources in sanitized content to proxy URLs.
     */
    public function rewriteHtml(?string $html): ?string
    {
        if ($html === null || (! str_contains($html, '<img') && ! str_contains($html, 'poster'))) {
            return $html;
        }

        $document = HTMLDocument::createFromString(
            '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>'.$html.'</body></html>',
            LIBXML_NOERROR,
        );
        $body = $document->body;

        if ($body === null) {
            return $html;
        }

        foreach ($body->querySelectorAll('img[src]') as $img) {
            $img->setAttribute('src', $this->url((string) $img->getAttribute('src')));
        }

        foreach ($body->querySelectorAll('img[srcset]') as $img) {
            $img->setAttribute('srcset', $this->rewriteSrcset((string) $img->getAttribute('srcset')));
        }

        foreach ($body->querySelectorAll('video[poster]') as $video) {
            $video->setAttribute('poster', $this->url((string) $video->getAttribute('poster')));
        }

        return $body->innerHTML;
    }

    /**
     * The original URL when the signature matches, otherwise null.
     */
    public function verify(string $signature, string $encodedUrl): ?string
    {
        $url = base64_decode(strtr($encodedUrl, '-_', '+/'), true);

        if ($url === false || ! hash_equals($this->sign($url), $signature)) {
            return null;
        }

        return $url;
    }

    private function sign(string $url): string
    {
        return substr(hash_hmac('sha256', 'image-proxy|'.$url, (string) config('app.key')), 0, 32);
    }

    /**
     * `a.jpg 1x, b.jpg 2x` → each candidate URL proxied, descriptors kept.
     *
     * Follows the HTML srcset parsing rules: a URL is a run of non-whitespace
     * (commas inside it are allowed), trailing commas end the candidate.
     */
    private function rewriteSrcset(string $srcset): string
    {
        $candidates = [];
        $position = 0;
        $length = strlen($srcset);

        while ($position < $length) {
            $position += strspn($srcset, " \t\n\r\f,", $position);
            $url = substr($srcset, $position, strcspn($srcset, " \t\n\r\f", $position));
            $position += strlen($url);

            if ($url === '') {
                break;
            }

            $descriptor = '';
            if (str_ends_with($url, ',')) {
                $url = rtrim($url, ',');
            } else {
                $descriptor = substr($srcset, $position, strcspn($srcset, ',', $position));
                $position += strlen($descriptor);
            }

            $candidates[] = trim($this->url($url).' '.trim($descriptor));
        }

        return implode(', ', $candidates);
    }
}
