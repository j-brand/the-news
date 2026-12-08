<?php

namespace App\Services\Content;

use App\Support\Url;
use Dom\Element;
use Dom\HTMLDocument;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Turns untrusted feed/page HTML into markup that is safe to render in the reader.
 *
 * Image URLs stay pointing at their origin; the image proxy rewrites them on output
 * so that changing the proxy key never invalidates stored content.
 */
class ContentSanitizer
{
    /** Hosts whose iframes (video embeds) are kept; the reader's CSP allows them as frame sources. */
    public const array IFRAME_HOSTS = [
        'www.youtube-nocookie.com',
        'player.vimeo.com',
    ];

    private const array URL_ATTRIBUTES = ['href', 'src', 'poster', 'cite'];

    private HtmlSanitizer $sanitizer;

    public function __construct()
    {
        $this->sanitizer = new HtmlSanitizer(
            (new HtmlSanitizerConfig)
                ->allowSafeElements()
                ->allowElement('iframe', ['src', 'title', 'width', 'height', 'allowfullscreen'])
                ->allowElement('video', ['src', 'poster', 'controls', 'width', 'height'])
                ->allowElement('audio', ['src', 'controls'])
                ->allowElement('source', ['src', 'type'])
                ->allowAttribute('loading', ['img', 'iframe'])
                ->allowLinkSchemes(['http', 'https', 'mailto'])
                ->allowMediaSchemes(['http', 'https'])
                ->forceAttribute('a', 'target', '_blank')
                ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow')
                ->forceAttribute('img', 'loading', 'lazy')
                ->forceAttribute('iframe', 'loading', 'lazy')
                ->withMaxInputLength(2_000_000),
        );
    }

    public function sanitize(?string $html, string $baseUrl): ?string
    {
        if ($html === null || trim($html) === '') {
            return null;
        }

        $sanitized = trim($this->sanitizer->sanitize($this->prepare($html, $baseUrl)));

        return $sanitized === '' ? null : $sanitized;
    }

    public function toPlainText(?string $html, ?int $limit = null): string
    {
        if ($html === null) {
            return '';
        }

        // Keep word boundaries between block elements.
        $html = (string) preg_replace('/<(br|\/p|\/div|\/li|\/h[1-6]|\/blockquote|\/tr)\b[^>]*>/i', '$0 ', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return $limit !== null ? mb_substr($text, 0, $limit) : $text;
    }

    /**
     * First image of sanitized content, used as thumbnail when the feed has none.
     */
    public function firstImage(?string $html): ?string
    {
        if ($html === null || ! str_contains($html, '<img')) {
            return null;
        }

        foreach ($this->load($html)->querySelectorAll('img[src]') as $img) {
            $src = $img->getAttribute('src');
            if ($src !== null && Url::isHttp($src)) {
                return $src;
            }
        }

        return null;
    }

    /**
     * DOM pass before sanitizing: absolute URLs, lazy-load sources, drop trackers and foreign iframes.
     */
    private function prepare(string $html, string $baseUrl): string
    {
        $document = $this->load($html);
        $body = $document->body;

        if ($body === null) {
            return $html;
        }

        foreach ($body->querySelectorAll('img') as $img) {
            $lazy = $img->getAttribute('data-src') ?? $img->getAttribute('data-lazy-src');
            if ($lazy !== null && $lazy !== '') {
                $img->setAttribute('src', $lazy);
            }

            if ($this->isTrackingPixel($img)) {
                $img->remove();
            }
        }

        foreach ($body->querySelectorAll('[href], [src], [poster], [cite]') as $element) {
            foreach (self::URL_ATTRIBUTES as $attribute) {
                $value = $element->getAttribute($attribute);
                if ($value !== null && $value !== '' && ! str_starts_with($value, 'data:')) {
                    $element->setAttribute($attribute, Url::resolve($value, $baseUrl));
                }
            }
        }

        foreach ($body->querySelectorAll('iframe') as $iframe) {
            $src = $this->embedUrl((string) $iframe->getAttribute('src'));

            if ($src === null) {
                $iframe->remove();
            } else {
                $iframe->setAttribute('src', $src);
            }
        }

        return $body->innerHTML;
    }

    /**
     * Allow-listed embed URL, or null. YouTube embeds are rewritten to the no-cookie domain.
     */
    private function embedUrl(string $src): ?string
    {
        $host = strtolower((string) parse_url($src, PHP_URL_HOST));

        if (in_array($host, ['www.youtube.com', 'youtube.com'], true)
            && preg_match('#/embed/([\w-]{6,})#', $src, $m) === 1) {
            return 'https://www.youtube-nocookie.com/embed/'.$m[1];
        }

        return in_array($host, self::IFRAME_HOSTS, true) && str_starts_with($src, 'https://') ? $src : null;
    }

    private function isTrackingPixel(Element $img): bool
    {
        $width = $img->getAttribute('width');
        $height = $img->getAttribute('height');

        return ($width !== null && (int) $width <= 1 && $width !== '')
            || ($height !== null && (int) $height <= 1 && $height !== '');
    }

    private function load(string $html): HTMLDocument
    {
        return HTMLDocument::createFromString(
            '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>'.$html.'</body></html>',
            LIBXML_NOERROR,
        );
    }
}
