<?php

namespace App\Services\Cinema;

/**
 * German trailers from KinoCheck (public API without a key, 1000 requests a day).
 */
class KinoCheckTrailers
{
    private const int TIMEOUT = 8;

    public function __construct(private readonly SourceClient $client) {}

    /**
     * @return string|null YouTube id
     *
     * @throws CinemaException
     */
    public function find(string $tmdbId): ?string
    {
        $data = $this->client->json(
            config('thenews.cinema.kinocheck_url').'?'.http_build_query(['tmdb_id' => $tmdbId, 'language' => 'de']),
            timeout: self::TIMEOUT,
        );
        $id = is_array($data['trailer'] ?? null) ? ($data['trailer']['youtube_video_id'] ?? null) : null;

        return CinemaPageParser::isYouTubeId($id) ? $id : null;
    }
}
