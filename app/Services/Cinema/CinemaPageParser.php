<?php

namespace App\Services\Cinema;

use App\Support\Url;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads the cinema's website: the programme (schema.org ScreeningEvents plus
 * the ticket links next to them), the preview and the page of a film.
 *
 * The content is foreign: everything is stored as plain text, links to other
 * hosts than the cinema's are dropped.
 *
 * @phpstan-type FilmData array{external_id: int, title: string, url: string, description?: string|null, runtime_min?: int|null, fsk?: int|null, starts_on?: string, directors?: list<string>, poster_url?: string|null}
 * @phpstan-type ScreeningData array{external_id: int, starts_at: CarbonImmutable, ends_at: CarbonImmutable|null, format: string|null, version: string|null, ticket_url: string|null}
 * @phpstan-type FilmDetails array{original_title: string|null, description: string|null, runtime_min: int|null, fsk: int|null, directors: list<string>, cast: list<string>, trailers: list<string>, poster_url: string|null}
 */
class CinemaPageParser
{
    private const int MAX_CAST = 10;

    private const int MAX_TRAILERS = 3;

    /**
     * All announced screenings and their films.
     *
     * @return array{films: list<FilmData>, screenings: list<ScreeningData>}
     */
    public function program(string $html, string $pageUrl): array
    {
        $document = $this->document($html);
        $events = $this->screeningEvents($document);
        $tickets = $this->ticketLinks($document, $pageUrl);
        $works = [];

        // Only the first screening of a film describes it, the others refer to it by @id.
        foreach ($events as $event) {
            $work = $event['workPresented'] ?? null;

            if (is_array($work) && isset($work['name'], $work['@id']) && is_string($work['@id'])) {
                $works[$work['@id']] ??= $work;
            }
        }

        $films = [];
        $screenings = [];

        foreach ($events as $event) {
            $url = $this->ownUrl($event['url'] ?? null, $pageUrl);
            $id = $url !== null ? $this->filmId($url) : null;
            $start = is_string($event['startDate'] ?? null) ? $event['startDate'] : '';
            $startsAt = $this->time($start);

            if ($url === null || $id === null || $startsAt === null) {
                continue;
            }

            $formats = array_map(trim(...), explode('|', is_string($event['videoFormat'] ?? null) ? $event['videoFormat'] : ''));
            $workId = is_array($event['workPresented'] ?? null) ? ($event['workPresented']['@id'] ?? null) : null;
            $work = is_string($workId) ? ($works[$workId] ?? []) : [];

            $films[$id] ??= [
                'external_id' => $id,
                'title' => self::text($work['name'] ?? $event['name'] ?? null, 300) ?? "#{$id}",
                'url' => $url,
                'description' => self::text($work['description'] ?? null, 5000),
                'directors' => $this->names(is_array($work['director'] ?? null) ? implode(', ', array_filter(array_column($work['director'], 'name'), is_string(...))) : ''),
                'poster_url' => $this->ownUrl($work['image'] ?? $event['image'] ?? null, $pageUrl),
            ];

            // "2027-01-04T20:00:00+01:00": date and time as the cinema shows them.
            $key = $id.'|'.substr($start, 0, 10).'|'.substr($start, 11, 5);
            $screenings["{$id}|{$startsAt->getTimestamp()}"] = [
                'external_id' => $id,
                'starts_at' => $startsAt,
                'ends_at' => $this->time(is_string($event['endDate'] ?? null) ? $event['endDate'] : ''),
                'format' => self::text($formats[0], 20),
                'version' => self::text($formats[1] ?? null, 20),
                'ticket_url' => $tickets[$key] ?? null,
            ];
        }

        return ['films' => array_values($films), 'screenings' => array_values($screenings)];
    }

    /**
     * Announced films with their first day at the cinema.
     *
     * @return list<FilmData>
     */
    public function preview(string $html, string $pageUrl): array
    {
        $films = [];

        foreach ($this->document($html)->querySelectorAll('article') as $article) {
            $url = $this->ownUrl($article->querySelector('a[href*="/detail/"]')?->getAttribute('href'), $pageUrl);
            $id = $url !== null ? $this->filmId($url) : null;
            $title = self::text($article->querySelector('h3')?->textContent, 300);
            $badge = $article->querySelector('.premium-preview-badge')->textContent ?? '';

            if ($url === null || $id === null || $title === null || preg_match('/(\d{2})\.(\d{2})\.(\d{4})/', $badge, $date) !== 1
                || ! checkdate((int) $date[2], (int) $date[1], (int) $date[3])) {
                continue;
            }

            $films[$id] = [
                'external_id' => $id,
                'title' => $title,
                'url' => $url,
                'starts_on' => "{$date[3]}-{$date[2]}-{$date[1]}",
                'poster_url' => $this->ownUrl($article->querySelector('img')?->getAttribute('src'), $pageUrl),
                ...$this->pills($article),
            ];
        }

        return array_values($films);
    }

    /**
     * What the page of a film adds.
     *
     * @return FilmDetails|null null: not the page of a film
     */
    public function details(string $html, string $pageUrl): ?array
    {
        $document = $this->document($html);
        $heading = $document->querySelector('main h1');
        $facts = [];

        foreach ($document->querySelectorAll('main dl dt') as $term) {
            $facts[trim((string) $term->textContent)] ??= $term->nextElementSibling->textContent ?? '';
        }

        if ($heading === null || $facts === []) {
            return null;
        }

        $description = null;
        foreach ($document->querySelectorAll('main h2') as $title) {
            if (trim((string) $title->textContent) === 'Handlung') {
                $description = $this->paragraphs($title->nextElementSibling);
                break;
            }
        }

        $trailers = [];
        foreach ($document->querySelectorAll('[data-youtube-id]') as $video) {
            // "Trailer 2 abspielen: …"; the first ones are the current ones, teasers follow.
            $trailers[] = (string) $video->getAttribute('data-youtube-id');
        }

        $id = $this->filmId($pageUrl);
        $poster = $id !== null ? $document->querySelector("main img[src*=\"/p_{$id}.\"]")?->getAttribute('src') : null;

        return [
            'original_title' => self::text($facts['Originaltitel'] ?? null, 300),
            'description' => $description,
            ...($heading->parentElement !== null ? $this->pills($heading->parentElement) : ['runtime_min' => null, 'fsk' => null]),
            'directors' => $this->names($facts['Regie'] ?? ''),
            'cast' => array_slice($this->names($facts['Darsteller'] ?? ''), 0, self::MAX_CAST),
            'trailers' => array_slice(array_values(array_unique(array_filter($trailers, self::isYouTubeId(...)))), 0, self::MAX_TRAILERS),
            'poster_url' => $this->ownUrl($poster, $pageUrl),
        ];
    }

    public static function isYouTubeId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[\w-]{11}$/D', $id) === 1;
    }

    /**
     * Foreign text on one line, without markup; null when nothing is left.
     */
    public static function text(mixed $value, int $limit): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        // The website writes apostrophes as acute accents ("O´Grady").
        return $text === '' ? null : Str::limit(str_replace('´', '’', $text), $limit - 1, '…');
    }

    private function document(string $html): HTMLDocument
    {
        return HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }

    /**
     * @return list<array<mixed>>
     */
    private function screeningEvents(HTMLDocument $document): array
    {
        $events = [];

        foreach ($document->querySelectorAll('script[type="application/ld+json"]') as $script) {
            $data = json_decode((string) $script->textContent, true);

            if (! is_array($data)) {
                continue;
            }

            foreach (array_is_list($data) ? $data : ($data['@graph'] ?? [$data]) as $item) {
                if (is_array($item) && ($item['@type'] ?? null) === 'ScreeningEvent') {
                    $events[] = $item;
                }
            }
        }

        return $events;
    }

    /**
     * @return array<string, string> "film|Y-m-d|H:i" => address
     */
    private function ticketLinks(HTMLDocument $document, string $pageUrl): array
    {
        $links = [];

        foreach ($document->querySelectorAll('a[data-premium-showtime-link]') as $link) {
            $url = $this->ownUrl($link->getAttribute('href'), $pageUrl);

            if ($url !== null) {
                $links[$link->getAttribute('data-idf').'|'.$link->getAttribute('data-date').'|'.$link->getAttribute('data-time')] = $url;
            }
        }

        return $links;
    }

    /**
     * Running time and age rating, shown as "121 Min." and "FSK 12".
     *
     * @return array{runtime_min: int|null, fsk: int|null}
     */
    private function pills(Element $element): array
    {
        $values = ['runtime_min' => null, 'fsk' => null];

        foreach ($element->querySelectorAll('.pill') as $pill) {
            $text = trim((string) $pill->textContent);

            if (preg_match('/^(\d{1,3}) Min/', $text, $match) === 1) {
                $values['runtime_min'] = (int) $match[1];
            } elseif (preg_match('/^FSK (\d{1,2})\b/', $text, $match) === 1) {
                $values['fsk'] = (int) $match[1];
            }
        }

        return $values;
    }

    private function paragraphs(?Element $element): ?string
    {
        if ($element === null) {
            return null;
        }

        $paragraphs = [];
        foreach ($element->querySelectorAll('p') as $paragraph) {
            $paragraphs[] = self::text($paragraph->textContent, 5000);
        }

        $text = implode("\n\n", array_filter($paragraphs) ?: array_filter([self::text($element->textContent, 5000)]));

        return $text === '' ? null : Str::limit($text, 5000, '…');
    }

    /**
     * @return list<string>
     */
    private function names(string $list): array
    {
        $names = array_map(fn (string $name): ?string => self::text($name, 100), explode(',', $list));

        return array_values(array_unique(array_filter($names, is_string(...))));
    }

    private function filmId(string $url): ?int
    {
        return preg_match('#/detail/(\d{1,12})(?:/|$)#', (string) parse_url($url, PHP_URL_PATH), $match) === 1 ? (int) $match[1] : null;
    }

    /**
     * Absolute https address on the cinema's own host, otherwise null.
     */
    private function ownUrl(mixed $url, string $pageUrl): ?string
    {
        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        $url = Url::resolve($url, $pageUrl);
        $host = parse_url($url, PHP_URL_HOST);

        // Browsers read "https://evil.example\@kino.example" differently than parse_url().
        if (preg_match('/[\\\\\s[:cntrl:]]/', $url) === 1 || parse_url($url, PHP_URL_USER) !== null) {
            return null;
        }

        return strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
            && is_string($host)
            && strcasecmp($host, (string) parse_url($pageUrl, PHP_URL_HOST)) === 0
            && strlen($url) <= 2000
                ? $url
                : null;
    }

    private function time(string $value): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $value) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, (string) config('thenews.cinema.timezone'))->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
