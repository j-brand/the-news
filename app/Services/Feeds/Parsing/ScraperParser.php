<?php

namespace App\Services\Feeds\Parsing;

use App\Support\Url;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Throwable;

/**
 * Builds a feed from a web page without one, using selectors from the feed's
 * `source_config`:
 *
 * - `selector_type`: `css` (default) or `xpath`
 * - `item`: the repeating element (required)
 * - `title`, `link`, `content`, `date`, `image`: relative to an item, optional
 *
 * Without a `link` selector the first link of the item (or the title's link)
 * is used. XPath runs on the classic DOMDocument (Dom\XPath does not match
 * unprefixed names in HTML5 documents), CSS on Dom\HTMLDocument.
 */
class ScraperParser
{
    private const int MAX_ITEMS = 100;

    private const array GERMAN_MONTHS = [
        'januar' => 'January', 'februar' => 'February', 'märz' => 'March', 'april' => 'April',
        'mai' => 'May', 'juni' => 'June', 'juli' => 'July', 'august' => 'August',
        'september' => 'September', 'oktober' => 'October', 'november' => 'November', 'dezember' => 'December',
    ];

    /**
     * @param  array<string, mixed>  $config
     *
     * @throws FeedParseException
     */
    public function parse(string $html, string $url, array $config): ParsedFeed
    {
        $selectors = array_map(
            fn (mixed $value) => is_string($value) && trim($value) !== '' ? trim($value) : null,
            array_intersect_key($config, array_flip(['item', 'title', 'link', 'content', 'date', 'image'])),
        );

        if (($selectors['item'] ?? null) === null) {
            throw new FeedParseException('No item selector configured');
        }

        try {
            [$pageTitle, $rows] = ($config['selector_type'] ?? 'css') === 'xpath'
                ? $this->withXPath($html, $selectors)
                : $this->withCss($html, $selectors);
        } catch (FeedParseException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new FeedParseException('Invalid selector: '.$e->getMessage(), previous: $e);
        }

        $items = [];

        foreach (array_slice($rows, 0, self::MAX_ITEMS) as $row) {
            $link = $row['link'] !== null ? Url::resolve($row['link'], $url) : null;
            $title = $row['title'] !== null ? trim((string) preg_replace('/\s+/u', ' ', $row['title'])) : null;

            if (($title === null || $title === '') && $link === null) {
                continue;
            }

            $items[] = new ParsedItem(
                guid: $link ?? 'scraper:'.hash('sha256', (string) $title),
                url: $link !== null && Url::isHttp($link) ? $link : null,
                title: $title ?: null,
                contentHtml: $row['content'],
                publishedAt: $this->date($row['date']),
                thumbnailUrl: $row['image'] !== null ? Url::resolve($row['image'], $url) : null,
            );
        }

        return new ParsedFeed(title: $pageTitle, siteUrl: $url, items: $items);
    }

    /**
     * @param  array<string, string|null>  $selectors
     * @return array{0: string|null, 1: list<array{title: string|null, link: string|null, content: string|null, date: string|null, image: string|null}>}
     */
    private function withCss(string $html, array $selectors): array
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $find = fn (Element $item, ?string $selector): ?Element => $selector === null ? null : $item->querySelector($selector);
        $rows = [];

        foreach ($document->querySelectorAll((string) $selectors['item']) as $item) {
            $title = $find($item, $selectors['title'] ?? null) ?? $item->querySelector('h1, h2, h3, h4, a[href]');
            $link = $find($item, $selectors['link'] ?? null) ?? $title ?? $item;
            $anchor = $link->matches('a[href]') ? $link : ($link->querySelector('a[href]') ?? $link->closest('a[href]') ?? $item->querySelector('a[href]'));
            $date = $find($item, $selectors['date'] ?? null) ?? $item->querySelector('time[datetime]');
            $image = $find($item, $selectors['image'] ?? null) ?? $item->querySelector('img');
            $content = $find($item, $selectors['content'] ?? null);

            $rows[] = [
                'title' => $title?->textContent,
                'link' => $anchor?->getAttribute('href'),
                'content' => $content?->innerHTML,
                'date' => $date?->getAttribute('datetime') ?? $date?->textContent,
                'image' => $image !== null ? self::imageSource(fn (string $a) => $image->getAttribute($a)) : null,
            ];
        }

        return [$document->title !== '' ? trim($document->title) : null, $rows];
    }

    /**
     * @param  array<string, string|null>  $selectors
     * @return array{0: string|null, 1: list<array{title: string|null, link: string|null, content: string|null, date: string|null, image: string|null}>}
     */
    private function withXPath(string $html, array $selectors): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.preg_replace('/<meta\b[^>]*charset[^>]*>/i', '', $html), LIBXML_NONET | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($document);

        $first = function (string $query, ?DOMNode $context = null) use ($xpath): ?DOMNode {
            $result = $xpath->query($query, $context);

            if ($result === false) {
                throw new FeedParseException("Invalid XPath: {$query}");
            }

            $node = $result->item(0);

            // Namespace nodes (from namespace::*) are no DOMNode.
            return $node instanceof DOMNode ? $node : null;
        };
        $find = fn (DOMNode $item, ?string $selector): ?DOMNode => $selector === null ? null : $first($selector, $item);
        $text = fn (?DOMNode $node): ?string => $node?->textContent;
        $attribute = fn (?DOMNode $node, string $name): ?string => $node instanceof DOMElement && $node->hasAttribute($name) ? $node->getAttribute($name) : null;
        $rows = [];

        $items = $xpath->query((string) $selectors['item']);
        if ($items === false) {
            throw new FeedParseException("Invalid XPath: {$selectors['item']}");
        }

        foreach ($items as $item) {
            if (! $item instanceof DOMNode) {
                continue;
            }

            $title = $find($item, $selectors['title'] ?? null) ?? $first('.//h1|.//h2|.//h3|.//h4|.//a[@href]', $item);
            $link = $find($item, $selectors['link'] ?? null);
            $href = $link instanceof DOMElement
                ? ($attribute($link, 'href') ?? $attribute($first('.//a[@href]', $link), 'href'))
                : ($link !== null ? trim((string) $link->nodeValue) : null);
            $href ??= $attribute($title, 'href')
                ?? $attribute($title !== null ? $first('ancestor-or-self::a[@href]', $title) : null, 'href')
                ?? $attribute($first('.//a[@href]', $item), 'href');
            $date = $find($item, $selectors['date'] ?? null) ?? $first('.//time[@datetime]', $item);
            $image = $find($item, $selectors['image'] ?? null) ?? $first('.//img', $item);
            $content = $find($item, $selectors['content'] ?? null);

            $rows[] = [
                'title' => $text($title),
                'link' => $href,
                'content' => $content !== null ? implode('', array_map(
                    fn (DOMNode $child) => (string) $document->saveHTML($child),
                    iterator_to_array($content->childNodes),
                )) : null,
                'date' => $attribute($date, 'datetime') ?? $text($date),
                'image' => $image !== null ? self::imageSource(fn (string $a) => $attribute($image, $a)) : null,
            ];
        }

        $pageTitle = $text($first('//title'));

        return [$pageTitle !== null && trim($pageTitle) !== '' ? trim($pageTitle) : null, $rows];
    }

    /**
     * @param  callable(string): ?string  $attribute
     */
    private static function imageSource(callable $attribute): ?string
    {
        foreach (['data-src', 'data-lazy-src', 'src', 'content'] as $name) {
            $value = $attribute($name);

            if ($value !== null && $value !== '' && ! str_starts_with($value, 'data:')) {
                return $value;
            }
        }

        $srcset = $attribute('srcset');

        return $srcset !== null && $srcset !== '' ? strtok($srcset, ' ') ?: null : null;
    }

    private function date(?string $value): ?CarbonImmutable
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        // "28. Oktober 2026" → "28 October 2026"
        $value = str_ireplace(array_keys(self::GERMAN_MONTHS), array_values(self::GERMAN_MONTHS), $value);
        $value = (string) preg_replace('/(\d{1,2})\.\s+(?=[A-Za-z])/', '$1 ', $value);

        try {
            return CarbonImmutable::parse($value, config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }
}
