<?php

namespace App\Services\Feeds\Parsing;

use App\Support\Url;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DOMDocument;
use DOMElement;
use DOMXPath;
use FeedIo\Feed;
use FeedIo\Feed\Item\MediaInterface;
use FeedIo\Feed\ItemInterface;
use FeedIo\FeedIo;
use FeedIo\Reader\Document;
use Throwable;

final class FeedIoParser implements FeedParser
{
    private FeedIo $feedIo;

    public function __construct()
    {
        $this->feedIo = new FeedIo;
    }

    public function parse(string $body, string $url): ParsedFeed
    {
        $body = self::clean($body);

        try {
            $feed = $this->feedIo->getReader()->parseDocument(new Document($body), new Feed);
        } catch (Throwable $e) {
            throw new FeedParseException('Not a readable feed: '.$e->getMessage(), previous: $e);
        }

        $supplements = $this->supplements($body);

        $items = [];
        $index = 0;
        foreach ($feed as $item) {
            /** @var ItemInterface $item */
            $items[] = $this->mapItem($item, $url, $supplements[$index++] ?? []);
        }

        $siteUrl = $feed->getLink() ?: $feed->getHomePageUrl();
        [$hub, $self] = $this->websubLinks($body);

        return new ParsedFeed(
            title: self::text($feed->getTitle()),
            siteUrl: self::httpUrl($siteUrl, $url),
            description: self::text($feed->getDescription()),
            iconUrl: self::httpUrl($feed->getLogo(), $url),
            items: $items,
            hubUrl: self::httpUrl($hub, $url),
            selfUrl: self::httpUrl($self, $url),
        );
    }

    public function looksLikeFeed(string $body): bool
    {
        $body = self::clean($body);

        try {
            $this->feedIo->getReader()->getAccurateParser(new Document($body));

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array{published?: string, image?: string, summary?: string}  $supplement
     */
    private function mapItem(ItemInterface $item, string $feedUrl, array $supplement): ParsedItem
    {
        $link = $item->getLink();
        $link = $link ? Url::resolve($link, $feedUrl) : null;
        $base = $link ?? $feedUrl;

        $media = [];
        $thumbnail = null;
        $mediaDescription = null;

        foreach ($item->getMedias() as $medium) {
            /** @var MediaInterface $medium */
            if ($medium->getThumbnail()) {
                $thumbnail ??= Url::resolve($medium->getThumbnail(), $base);
            }
            $mediaDescription ??= $medium->getDescription() ?: null;

            if (! $medium->getUrl()) {
                continue;
            }

            $mediaUrl = Url::resolve($medium->getUrl(), $base);
            $type = $medium->getType() ?: null;

            if ($medium->getNodeName() === 'media:thumbnail' || ($type !== null && str_starts_with($type, 'image/'))) {
                $thumbnail ??= $mediaUrl;

                continue;
            }

            $media[] = [
                'url' => $mediaUrl,
                'type' => $type,
                'length' => is_numeric($medium->getLength()) && (int) $medium->getLength() > 0 ? (int) $medium->getLength() : null,
                'title' => self::text($medium->getTitle()),
            ];
        }

        $videoId = $item->getValue('yt:videoId');
        if ($videoId !== null && $videoId !== '') {
            // The flash URL in media:group is useless; keep a typed marker for the embed.
            $media = [[
                'url' => 'https://www.youtube.com/watch?v='.$videoId,
                'type' => 'video/youtube',
                'length' => null,
                'title' => null,
                'video_id' => $videoId,
            ]];
        }

        $categories = [];
        foreach ($item->getCategories() as $category) {
            $label = self::text($category->getLabel() ?: $category->getTerm());
            if ($label !== null) {
                $categories[] = $label;
            }
        }

        // RSS: feed-io maps <description> to content; the full text is in content:encoded.
        $encoded = $item->getValue('content:encoded');
        $content = $item->getContent() ?: null;
        $summary = $item->getSummary() ?: ($supplement['summary'] ?? null);

        if ($encoded !== null && trim($encoded) !== '') {
            $summary ??= $content;
            $content = $encoded;
        }

        if ($content === null && $mediaDescription !== null) {
            $content = nl2br(e($mediaDescription));
        }

        $updated = self::date($item->getLastModified());
        $published = isset($supplement['published'])
            ? self::date(self::parseDate($supplement['published']))
            : null;

        if ($thumbnail === null && isset($supplement['image'])) {
            $thumbnail = Url::resolve($supplement['image'], $base);
        }

        return new ParsedItem(
            guid: self::text($item->getPublicId()),
            url: $link,
            title: self::text($item->getTitle()),
            author: self::text($item->getAuthor()?->getName()),
            contentHtml: $content,
            summaryHtml: $summary,
            publishedAt: $published ?? $updated,
            updatedAt: $updated,
            thumbnailUrl: $thumbnail,
            media: $media,
            categories: array_values(array_unique($categories)),
        );
    }

    /**
     * WebSub discovery: `<link rel="hub">` and `rel="self"` of an Atom feed or
     * as atom:link in an RSS channel; `hubs` and `feed_url` in a JSON feed.
     *
     * @return array{0: string|null, 1: string|null} hub, self
     */
    private function websubLinks(string $body): array
    {
        $document = new Document($body);

        if ($document->isJson()) {
            $json = $document->getJsonAsArray();
            $hub = $json['hubs'][0]['url'] ?? null;
            $self = $json['feed_url'] ?? null;

            return [is_string($hub) ? $hub : null, is_string($self) ? $self : null];
        }

        $dom = new DOMDocument;
        if (! @$dom->loadXML($body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [null, null];
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('atom', 'http://www.w3.org/2005/Atom');
        $link = function (string $rel) use ($xpath): ?string {
            $nodes = $xpath->query("/atom:feed/atom:link[@rel='{$rel}']/@href | /rss/channel/atom:link[@rel='{$rel}']/@href");
            $node = $nodes !== false ? $nodes->item(0) : null;

            return $node !== null ? trim((string) $node->nodeValue) : null;
        };

        return [$link('hub'), $link('self')];
    }

    /**
     * Values feed-io drops, read straight from the document and matched by item position:
     * Atom <published> (feed-io only keeps <updated>), JSON Feed image and summary.
     *
     * @return list<array{published?: string, image?: string, summary?: string}>
     */
    private function supplements(string $body): array
    {
        $document = new Document($body);

        if ($document->isJson()) {
            $items = $document->getJsonAsArray()['items'] ?? [];

            return array_values(array_map(fn ($item): array => array_filter([
                'published' => is_array($item) && is_string($item['date_published'] ?? null) ? $item['date_published'] : null,
                'image' => is_array($item) && is_string($item['image'] ?? null) ? $item['image'] : null,
                'summary' => is_array($item) && is_string($item['summary'] ?? null) ? $item['summary'] : null,
            ]), is_array($items) ? $items : []));
        }

        $dom = new DOMDocument;
        if (! @$dom->loadXML($body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }

        if ($dom->documentElement?->localName !== 'feed') {
            return [];
        }

        $supplements = [];
        foreach ($dom->documentElement->childNodes as $node) {
            if (! $node instanceof DOMElement || $node->localName !== 'entry') {
                continue;
            }

            $published = null;
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === 'published') {
                    $published = trim($child->textContent);
                }
            }

            $supplements[] = $published ? ['published' => $published] : [];
        }

        return $supplements;
    }

    private static function parseDate(string $value): ?DateTimeInterface
    {
        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Strip a UTF-8 BOM and leading whitespace, both of which break XML parsing.
     */
    private static function clean(string $body): string
    {
        return ltrim(str_starts_with($body, "\xEF\xBB\xBF") ? substr($body, 3) : $body);
    }

    /**
     * Absolute http(s) URL or null: feeds may carry `javascript:` links, which
     * end up as clickable links in the admin.
     */
    private static function httpUrl(?string $value, string $base): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $resolved = Url::resolve($value, $base);

        return Url::isHttp($resolved) ? $resolved : null;
    }

    private static function text(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return $value === '' ? null : $value;
    }

    private static function date(?DateTimeInterface $date): ?CarbonImmutable
    {
        if ($date === null || (int) $date->format('Y') < 1990) {
            return null;
        }

        return CarbonImmutable::instance($date)->utc();
    }
}
