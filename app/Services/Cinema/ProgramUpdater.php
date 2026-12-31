<?php

namespace App\Services\Cinema;

use App\Models\CinemaFilm;
use App\Models\Screening;
use Illuminate\Support\Facades\DB;

/**
 * Brings films and screenings in line with the cinema's website.
 *
 * @phpstan-import-type FilmData from CinemaPageParser
 * @phpstan-import-type ScreeningData from CinemaPageParser
 */
class ProgramUpdater
{
    /** Trailers and texts of a film appear bit by bit. */
    private const int DETAILS_MAX_AGE_DAYS = 7;

    public function __construct(
        private readonly SourceClient $client,
        private readonly CinemaPageParser $parser,
        private readonly MovieMatcher $matcher,
        private readonly CinemaSettings $cinema,
    ) {}

    /**
     * Programme and preview. A page without any entries was rebuilt or is
     * broken: what is stored stays then, or all screenings would look
     * cancelled. The programme is stored even if the preview fails.
     *
     * @throws CinemaException
     */
    public function refresh(): void
    {
        $url = $this->cinema->url().'/programm?filter=all';
        $program = $this->parser->program($this->client->body($url), $url);

        if ($program['screenings'] === []) {
            throw new CinemaException('No screenings found in the programme');
        }

        DB::transaction(function () use ($program): void {
            array_map($this->storeFilm(...), $program['films']);
            $this->storeScreenings($program['screenings']);
        });

        $this->refreshPreview();
        $this->cinema->markUpdated(CinemaSettings::PROGRAM);
    }

    private function refreshPreview(): void
    {
        $url = $this->cinema->url().'/vorschau';
        $films = $this->parser->preview($this->client->body($url), $url);

        if ($films === []) {
            throw new CinemaException('No films found in the preview');
        }

        DB::transaction(function () use ($films): void {
            array_map($this->storeFilm(...), $films);

            // Announced once, but neither in the preview nor in the programme any more.
            CinemaFilm::query()
                ->where('starts_on', '>', $this->cinema->now()->toDateString())
                ->whereNotIn('external_id', array_column($films, 'external_id'))
                ->whereDoesntHave('screenings', fn ($screenings) => $screenings->where('starts_at', '>', now()))
                ->update(['starts_on' => null, 'updated_at' => now()]);
        });
    }

    /**
     * Films on show or announced whose page has not been read (lately).
     *
     * @return list<int>
     */
    public function filmsWithoutDetails(): array
    {
        return array_values(CinemaFilm::query()
            ->where(fn ($query) => $query
                ->whereNull('details_fetched_at')
                ->orWhere('details_fetched_at', '<', now()->subDays(self::DETAILS_MAX_AGE_DAYS)))
            ->where(fn ($query) => $query
                ->where('starts_on', '>=', $this->cinema->now()->toDateString())
                ->orWhereHas('screenings', fn ($screenings) => $screenings->where('starts_at', '>', now())))
            ->orderBy('id')
            ->pluck('id')
            ->all());
    }

    /**
     * @throws CinemaException
     */
    public function refreshDetails(CinemaFilm $film): void
    {
        $details = $this->parser->details($this->client->body($film->url), $film->url);

        if ($details === null) {
            // A sneak preview has no facts: not again with every run.
            $film->update(['details_fetched_at' => now()]);

            throw new CinemaException("No film found on {$film->url}");
        }

        // Missing on the page: keep what programme and preview said.
        $film->fill([...array_filter($details, fn (mixed $value): bool => $value !== null && $value !== []), 'details_fetched_at' => now()]);
        $this->matcher->assign($film);
    }

    /**
     * @param  FilmData  $data
     */
    private function storeFilm(array $data): void
    {
        $film = CinemaFilm::query()->firstOrNew(['external_id' => $data['external_id']]);
        $known = array_filter($data, fn (mixed $value): bool => $value !== null && $value !== []);

        // The page of the film has the full text, the programme only its beginning.
        if ($film->details_fetched_at !== null) {
            unset($known['description'], $known['directors']);
        }

        $film->fill($known);

        // Only a new film: comparing all of them again takes place once their pages are read.
        $film->exists ? $film->save() : $this->matcher->assign($film);
    }

    /**
     * @param  list<ScreeningData>  $screenings
     */
    private function storeScreenings(array $screenings): void
    {
        $films = CinemaFilm::query()->pluck('id', 'external_id');
        $seen = [];

        foreach ($screenings as $data) {
            $screening = Screening::query()->firstOrNew([
                'cinema_film_id' => $films[$data['external_id']],
                'starts_at' => $data['starts_at'],
            ]);
            $screening->fill([
                'ends_at' => $data['ends_at'],
                'format' => $data['format'],
                'version' => $data['version'],
                'ticket_url' => $data['ticket_url'],
            ])->save();
            $seen[] = $screening->id;
        }

        // Started ones disappear from the website, the others were cancelled.
        Screening::query()->where('starts_at', '>', now())->whereNotIn('id', $seen)->delete();
    }
}
