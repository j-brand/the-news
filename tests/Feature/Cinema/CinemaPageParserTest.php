<?php

use App\Services\Cinema\CinemaPageParser;

beforeEach(function () {
    $this->parser = new CinemaPageParser;
});

test('the programme lists films once and every screening with version and ticket link', function () {
    $program = $this->parser->program(fixtureBody('cinema/program.html'), 'https://kino.example/programm');

    expect(array_column($program['films'], 'title', 'external_id'))->toBe([
        100 => 'Der Leuchtturm', 101 => 'Der Leuchtturm', 102 => 'O’Neills <b>Reise</b>',
    ])
        ->and($program['films'][0]['directors'])->toBe(['Anna Beispiel', 'Bernd Muster'])
        ->and($program['films'][0]['poster_url'])->toBe('https://kino.example/images/p_100.jpg?v=1')
        ->and(array_map(fn (array $screening): array => [
            $screening['external_id'], $screening['starts_at']->toIso8601ZuluString(), $screening['format'], $screening['version'], $screening['ticket_url'],
        ], $program['screenings']))->toBe([
            [100, '2027-01-04T19:00:00Z', '2D', null, 'https://kino.example/ticket?show=1'],
            // Its ticket link leads to another host.
            [100, '2027-01-05T16:30:00Z', '2D', null, null],
            [101, '2027-01-05T19:15:00Z', '2D', 'OV', 'https://kino.example/ticket?show=3'],
            // Summer time, and no ticket link on the page.
            [102, '2027-07-01T18:00:00Z', '2D', 'OmU', null],
        ]);
});

test('the preview needs a valid first day', function () {
    $films = $this->parser->preview(fixtureBody('cinema/preview.html'), 'https://kino.example/vorschau');

    expect(array_map(fn (array $film): array => [$film['title'], $film['starts_on'], $film['runtime_min'], $film['fsk']], $films))->toBe([
        ['Nordlicht', '2027-01-14', 95, 12],
        ['Ohne Angaben', '2027-01-21', null, null],
    ]);
});

test('the page of a film gives text, people and valid trailers', function () {
    $details = $this->parser->details(fixtureBody('cinema/film.html'), 'https://kino.example/detail/100/Der_Leuchtturm');

    expect($details)->toMatchArray([
        'original_title' => 'The Beacon',
        'description' => "Ein Sturm zieht auf.\n\nZwei Wärter bleiben allein zurück.",
        'runtime_min' => 121,
        'fsk' => 16,
        'directors' => ['Anna Beispiel', 'Bernd Muster'],
        'trailers' => ['abcdefghij1', 'abcdefghij2'],
        'poster_url' => 'https://kino.example/images/p_100.jpg?v=2',
    ])->and($details['cast'])->toHaveCount(10);
});

test('a page without the expected markup yields nothing', function () {
    $html = '<!DOCTYPE html><html><body><main><h1>Wartung</h1></main></body></html>';

    expect($this->parser->program($html, 'https://kino.example/programm'))->toBe(['films' => [], 'screenings' => []])
        ->and($this->parser->preview($html, 'https://kino.example/vorschau'))->toBe([])
        ->and($this->parser->details($html, 'https://kino.example/detail/1/X'))->toBeNull();
});

test('an address that browsers could read as another host is dropped', function (string $address) {
    $html = str_replace('/ticket?show=1', $address, fixtureBody('cinema/program.html'));

    expect($this->parser->program($html, 'https://kino.example/programm')['screenings'][0]['ticket_url'])->toBeNull();
})->with([
    'backslash' => 'https://evil.example\@kino.example/ticket',
    'user part' => 'https://evil.example@kino.example/ticket',
    'line break' => "https://kino.example/ticket\r\nEND:VEVENT",
]);
