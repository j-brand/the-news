<?php

namespace App\Services\Cinema;

use Illuminate\Support\Str;

/**
 * German cinema releases from Wikidata (CC0, no key): statements "publication
 * date" with the place Germany, exact to the day, of films. Dates marked as
 * streaming, disc or television are left out, and so are television films.
 *
 * @phpstan-type Release array{wikidata_id: string, release_date: string, tmdb_id: string|null, title: string, original_title: string|null, summary: string|null, runtime_min: int|null, fsk: int|null, directors: list<string>, cast: list<string>}
 */
class WikidataReleases
{
    private const int TIMEOUT = 45;

    private const int MAX_CAST = 10;

    /** Q183 Germany, Q11424 film, Q506240 television film, Q41253 cinema, Q47544021 theatrical release. */
    private const string QUERY = <<<'SPARQL'
        SELECT ?film ?date
          (SAMPLE(?de) AS ?titleDe) (SAMPLE(?mul) AS ?titleMul) (SAMPLE(?en) AS ?titleEn) (SAMPLE(?original) AS ?titleOriginal)
          (SAMPLE(?about) AS ?summary) (SAMPLE(?tmdbId) AS ?tmdb) (MAX(?minutes) AS ?runtime)
          (GROUP_CONCAT(DISTINCT ?rating; separator="|") AS ?ratings)
          (GROUP_CONCAT(DISTINCT ?director; separator="|") AS ?directors)
          (GROUP_CONCAT(DISTINCT ?actor; separator="|") AS ?actors)
        WHERE {
          ?value wikibase:timeValue ?date. hint:Prior hint:rangeSafe true.
          FILTER(?date >= "{from}T00:00:00Z"^^xsd:dateTime && ?date <= "{to}T00:00:00Z"^^xsd:dateTime)
          ?value wikibase:timePrecision "11"^^xsd:integer.
          ?statement psv:P577 ?value; pq:P291 wd:Q183; wikibase:rank ?rank.
          FILTER(?rank != wikibase:DeprecatedRank)
          FILTER NOT EXISTS { ?statement pq:P437 ?format. FILTER(?format NOT IN (wd:Q41253, wd:Q47544021)) }
          ?film p:P577 ?statement.
          FILTER EXISTS { ?film wdt:P31/wdt:P279* wd:Q11424 }
          FILTER NOT EXISTS { ?film wdt:P31 wd:Q506240 }
          OPTIONAL { ?film rdfs:label ?de. FILTER(LANG(?de) = "de") }
          OPTIONAL { ?film rdfs:label ?mul. FILTER(LANG(?mul) = "mul") }
          OPTIONAL { ?film rdfs:label ?en. FILTER(LANG(?en) = "en") }
          OPTIONAL { ?film wdt:P1476 ?original }
          OPTIONAL { ?film schema:description ?about. FILTER(LANG(?about) = "de") }
          OPTIONAL { ?film wdt:P4947 ?tmdbId }
          OPTIONAL { ?film wdt:P2047 ?minutes }
          OPTIONAL { ?film wdt:P1981/rdfs:label ?rating. FILTER(LANG(?rating) = "de") }
          OPTIONAL {
            ?film wdt:P57 ?d. ?d rdfs:label ?dName. FILTER(LANG(?dName) IN ("de", "mul", "en"))
            BIND(CONCAT(STRAFTER(STR(?d), "/entity/"), "=", LANG(?dName), "=", STR(?dName)) AS ?director)
          }
          OPTIONAL {
            ?film wdt:P161 ?a. ?a rdfs:label ?aName. FILTER(LANG(?aName) IN ("de", "mul", "en"))
            BIND(CONCAT(STRAFTER(STR(?a), "/entity/"), "=", LANG(?aName), "=", STR(?aName)) AS ?actor)
          }
        } GROUP BY ?film ?date
        SPARQL;

    public function __construct(private readonly SourceClient $client) {}

    /**
     * @param  string  $from  first day (Y-m-d)
     * @param  string  $to  last day (Y-m-d)
     * @return list<Release> one per film
     *
     * @throws CinemaException
     */
    public function between(string $from, string $to): array
    {
        $query = strtr(self::QUERY, ['{from}' => $from, '{to}' => $to]);
        $data = $this->client->json(
            config('thenews.cinema.wikidata_url').'?'.http_build_query(['query' => $query]),
            'application/sparql-results+json',
            self::TIMEOUT,
        );
        $rows = $data['results']['bindings'] ?? null;

        if (! is_array($rows) || $rows === []) {
            throw new CinemaException('Wikidata returned no releases');
        }

        $releases = [];

        foreach ($rows as $row) {
            $release = is_array($row) ? $this->release($row) : null;

            // Several dates: the later one, the first is mostly a festival.
            if ($release !== null && $release['release_date'] > ($releases[$release['wikidata_id']]['release_date'] ?? '')) {
                $releases[$release['wikidata_id']] = $release;
            }
        }

        return array_values($releases);
    }

    /**
     * @param  array<mixed>  $row
     * @return Release|null
     */
    private function release(array $row): ?array
    {
        $value = fn (string $name, int $limit = 300): ?string => CinemaPageParser::text(
            is_array($row[$name] ?? null) ? ($row[$name]['value'] ?? null) : null,
            $limit,
        );
        $title = $value('titleDe') ?? $value('titleMul') ?? $value('titleEn') ?? $value('titleOriginal');

        if ($title === null
            || preg_match('#/entity/(Q\d{1,15})$#', (string) $value('film'), $id) !== 1
            || preg_match('/^(\d{4}-\d{2}-\d{2})T/', (string) $value('date'), $date) !== 1) {
            return null;
        }

        $tmdb = $value('tmdb', 20);
        $minutes = (int) round((float) $value('runtime'));
        // Several ratings (cut and uncut): the stricter one.
        preg_match_all('/FSK (\d{1,2})\b/', (string) $value('ratings', 1000), $ratings);

        return [
            'wikidata_id' => $id[1],
            'release_date' => $date[1],
            'tmdb_id' => $tmdb !== null && ctype_digit($tmdb) ? $tmdb : null,
            'title' => $title,
            'original_title' => $value('titleOriginal'),
            'summary' => $value('summary', 500),
            'runtime_min' => $minutes > 0 && $minutes < 1000 ? $minutes : null,
            'fsk' => $ratings[1] !== [] ? max(array_map(intval(...), $ratings[1])) : null,
            'directors' => $this->people($value('directors', 100_000)),
            'cast' => array_slice($this->people($value('actors', 100_000)), 0, self::MAX_CAST),
        ];
    }

    /**
     * One name per person ("Q123=de=Name"), German before language-neutral
     * before English. Wikidata has no billing order: by age of the item, well
     * known people tend to have the older ones.
     *
     * @return list<string>
     */
    private function people(?string $list): array
    {
        $names = [];

        foreach (explode('|', (string) $list) as $entry) {
            if (preg_match('/^Q(\d{1,15})=(de|mul|en)=(.+)$/u', $entry, $match) === 1) {
                $names[(int) $match[1]][$match[2]] = Str::limit($match[3], 100, '');
            }
        }

        ksort($names);

        return array_values(array_map(fn (array $labels): string => (string) ($labels['de'] ?? $labels['mul'] ?? $labels['en']), $names));
    }
}
