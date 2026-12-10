<?php

namespace App\Services\FullText;

use App\Services\Content\ContentSanitizer;
use App\Services\Http\HttpFetchException;
use App\Services\Http\SafeHttpClient;
use App\Support\Url;
use Dom\HTMLDocument;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use fivefilters\Readability\ParseException;
use fivefilters\Readability\Readability;

/**
 * Loads the full article behind an entry URL.
 *
 * A site config (if one exists for the host) picks the body via XPath and
 * strips clutter; otherwise, or when its body rules find nothing,
 * Readability detects the main content. The result is sanitized like feed
 * content. Site config XPath runs on the classic DOMDocument: the configs are
 * written for libxml's HTML parser, and Dom\XPath does not match unprefixed
 * names in HTML5 documents.
 */
class FullTextExtractor
{
    /** Pages followed via next_page_link at most. */
    private const int MAX_PAGES = 5;

    /**
     * On demand (a web request waits): shorter timeouts, fewer pages, overall budget.
     */
    private const int INTERACTIVE_TIMEOUT = 6;

    private const int INTERACTIVE_MAX_PAGES = 3;

    private const int INTERACTIVE_BUDGET_SECONDS = 20;

    private ?int $timeout = null;

    private ?float $deadline = null;

    /** Shorter results are treated as a failed extraction (teaser, paywall, cookie wall). */
    private const int MIN_TEXT_LENGTH = 200;

    public function __construct(
        private readonly SafeHttpClient $client,
        private readonly SiteConfigRepository $configs,
        private readonly ContentSanitizer $sanitizer,
    ) {}

    /**
     * The sanitized article (and the page title), or null when nothing usable was found.
     *
     * @param  bool  $interactive  a web request is waiting: keep it short (one PHP worker is blocked)
     *
     * @throws HttpFetchException
     */
    public function extract(string $url, bool $interactive = false): ?ExtractedArticle
    {
        $this->timeout = $interactive ? self::INTERACTIVE_TIMEOUT : null;
        $this->deadline = $interactive ? microtime(true) + self::INTERACTIVE_BUDGET_SECONDS : null;
        $maxPages = $interactive ? self::INTERACTIVE_MAX_PAGES : self::MAX_PAGES;

        $config = $this->configs->forUrl($url);
        [$document, $url] = $this->load($url, $config);

        if (($singlePage = $this->link($document, $config->singlePageLink, $url)) !== null && $this->hasTime()) {
            try {
                [$document, $url] = $this->load($singlePage, $config);
            } catch (HttpFetchException) {
                // Keep the regular page.
            }
        }

        $html = $this->bodyFromConfig($document, $config);
        $visited = [$url];

        // Multi-page articles: append the following pages' bodies.
        while ($html !== null && count($visited) < $maxPages && $this->hasTime()) {
            $next = $this->link($document, $config->nextPageLink, $url);

            if ($next === null || in_array($next, $visited, true)) {
                break;
            }

            try {
                [$document, $url] = $this->load($next, $config);
            } catch (HttpFetchException) {
                break;
            }

            $visited[] = $url;
            $html .= $this->bodyFromConfig($document, $config) ?? '';
        }

        if ($html === null && $config->autodetectOnFailure) {
            $html = $this->readability($document, $url);
        }

        $sanitized = $this->sanitizer->sanitize($html, $url);

        return $sanitized !== null && mb_strlen($this->sanitizer->toPlainText($sanitized)) >= self::MIN_TEXT_LENGTH
            ? new ExtractedArticle($sanitized, $this->pageTitle($document))
            : null;
    }

    private function pageTitle(DOMDocument $document): ?string
    {
        $xpath = new DOMXPath($document);
        $title = $this->query($xpath, '//meta[@property="og:title"]/@content')[0]->nodeValue
            ?? $this->query($xpath, '//title')[0]->textContent
            ?? null;
        $title = trim((string) preg_replace('/\s+/u', ' ', (string) $title));

        return $title !== '' ? mb_substr($title, 0, 300) : null;
    }

    private function hasTime(): bool
    {
        return $this->deadline === null || microtime(true) < $this->deadline;
    }

    /**
     * @return array{0: DOMDocument, 1: string} document with strip rules applied, final URL
     *
     * @throws HttpFetchException
     */
    private function load(string $url, SiteConfig $config): array
    {
        $result = $this->client->get($url, [
            'Accept' => 'text/html,application/xhtml+xml',
            ...$config->httpHeaders,
        ], timeout: $this->timeout);

        if (! $result->successful()) {
            throw new HttpFetchException("HTTP {$result->status} for {$url}");
        }

        // Converted to UTF-8; libxml would otherwise follow a <meta charset> and decode it again.
        $html = (string) preg_replace(
            '/<meta\b[^>]*charset[^>]*>/i',
            '',
            $this->toUtf8($result->body, $result->header('content-type')),
        );

        foreach ($config->replacements as [$find, $replace]) {
            $html = str_replace($find, $replace, $html);
        }

        // Before parsing: libxml < 2.14 ends a script at the first "</" plus a letter (e.g. "</div>"
        // in a JS string), and the rest of the code would end up as article text.
        $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $html) ?? $html;

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $this->applyStripRules($document, $config);

        return [$document, $result->url];
    }

    private function applyStripRules(DOMDocument $document, SiteConfig $config): void
    {
        $xpath = new DOMXPath($document);
        $queries = [
            '//script', '//style', '//noscript',
            ...$config->strip,
            ...array_map(
                fn (string $needle) => "//*[contains(@class, '{$needle}') or contains(@id, '{$needle}')]",
                array_filter($config->stripIdOrClass, fn (string $n) => $n !== '' && ! str_contains($n, "'")),
            ),
            ...array_map(
                fn (string $needle) => "//img[contains(@src, '{$needle}')]",
                array_filter($config->stripImageSrc, fn (string $n) => $n !== '' && ! str_contains($n, "'")),
            ),
        ];

        foreach ($queries as $query) {
            foreach ($this->query($xpath, $query) as $node) {
                if ($node instanceof \DOMAttr) {
                    $node->ownerElement?->removeAttributeNode($node);
                } else {
                    $node->parentNode?->removeChild($node);
                }
            }
        }
    }

    /**
     * HTML of the first body rule that matches (all of its nodes), or null.
     */
    private function bodyFromConfig(DOMDocument $document, SiteConfig $config): ?string
    {
        $xpath = new DOMXPath($document);

        foreach ($config->body as $query) {
            $nodes = array_filter($this->query($xpath, $query), fn (DOMNode $n) => $n instanceof DOMElement);

            if ($nodes !== []) {
                return implode('', array_map(fn (DOMNode $n) => (string) $document->saveHTML($n), $nodes));
            }
        }

        return null;
    }

    private function readability(DOMDocument $document, string $url): ?string
    {
        try {
            $html5 = HTMLDocument::createFromString((string) $document->saveHTML(), LIBXML_NOERROR, 'UTF-8');
            $article = (new Readability(fixRelativeURLs: true, originalURL: $url))->parse($html5);
        } catch (ParseException) {
            return null;
        }

        return $article->hasContent() ? $article->content : null;
    }

    /**
     * Absolute URL of the first matching link (element with href, or an @href attribute).
     *
     * @param  list<string>  $queries
     */
    private function link(DOMDocument $document, array $queries, string $baseUrl): ?string
    {
        $xpath = new DOMXPath($document);

        foreach ($queries as $query) {
            foreach ($this->query($xpath, $query) as $node) {
                $href = $node instanceof DOMElement ? $node->getAttribute('href') : trim((string) $node->nodeValue);

                if ($href !== '' && ! str_starts_with($href, '#')) {
                    $absolute = Url::resolve($href, $baseUrl);

                    return Url::isHttp($absolute) ? $absolute : null;
                }
            }
        }

        return null;
    }

    /**
     * Site configs are third-party input: an invalid expression must not break extraction.
     *
     * @return list<DOMNode>
     */
    private function query(DOMXPath $xpath, string $query): array
    {
        $result = @$xpath->query($query);

        if ($result === false) {
            return [];
        }

        // Namespace nodes (e.g. from //namespace::*) are no DOMNode.
        return array_values(array_filter(iterator_to_array($result, false), fn (object $node) => $node instanceof DOMNode));
    }

    private function toUtf8(string $html, ?string $contentType): string
    {
        $charset = null;

        if ($contentType !== null && preg_match('/charset=["\']?([\w-]+)/i', $contentType, $m) === 1) {
            $charset = $m[1];
        } elseif (preg_match('/<meta[^>]+charset=["\']?([\w-]+)/i', substr($html, 0, 4096), $m) === 1) {
            $charset = $m[1];
        }

        $known = $charset !== null && in_array(strtoupper($charset), array_map('strtoupper', mb_list_encodings()), true);

        if (! $known || strcasecmp((string) $charset, 'utf-8') === 0) {
            // Undeclared or unknown: keep valid UTF-8, otherwise assume the usual Western legacy charset.
            $charset = mb_check_encoding($html, 'UTF-8') ? null : 'Windows-1252';
        }

        if ($charset === null) {
            return $html;
        }

        $converted = mb_convert_encoding($html, 'UTF-8', $charset);

        return $converted === false ? $html : $converted;
    }
}
