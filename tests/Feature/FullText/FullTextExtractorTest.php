<?php

use App\Services\FullText\FullTextExtractor;
use Illuminate\Support\Facades\Http;

function extractFullText(string $url): ?string
{
    return app(FullTextExtractor::class)->extract($url)?->html;
}

test('a site config picks the body, strips clutter and follows next pages', function () {
    Http::fake([
        'https://www.heise.de/news/prozessoren.html?seite=2' => Http::response(fixtureBody('html/fulltext/heise-page2.html')),
        'https://www.heise.de/news/prozessoren.html' => Http::response(fixtureBody('html/fulltext/heise-page1.html')),
    ]);

    $html = extractFullText('https://www.heise.de/news/prozessoren.html');

    expect($html)
        ->toContain('neue Generation von Prozessoren')
        ->toContain('noch vor Weihnachten')
        ->not->toContain('Werbung')
        ->not->toContain('Lesen Sie auch')
        ->not->toContain('Startseite')
        ->not->toContain('Impressum')
        ->not->toContain('<h1');
});

test('our own site config rules are added to the upstream ones', function () {
    Http::fake(['https://www.spiegel.de/politik/testartikel-a-123' => Http::response(fixtureBody('html/fulltext/spiegel-article.html'))]);

    $html = extractFullText('https://www.spiegel.de/politik/testartikel-a-123');

    expect($html)
        ->toContain('Der erste Absatz des Testartikels')
        ->toContain('titelbild_w960_r1.5.jpg')
        ->not->toContain('titelbild_w520')
        ->not->toContain('bei Google bevorzugen')
        ->not->toContain('Automatisch erstellt mit KI')
        ->not->toContain('Mehr Videos zum Thema');
});

test('a spiegel plus page without the article yields no full text', function () {
    Http::fake(['https://www.spiegel.de/politik/plusartikel-a-456' => Http::response(fixtureBody('html/fulltext/spiegel-plus-article.html'))]);

    expect(extractFullText('https://www.spiegel.de/politik/plusartikel-a-456'))->toBeNull();
});

test('without a site config the main content is detected', function () {
    Http::fake(['https://blog.example.org/rss-lesen' => Http::response(fixtureBody('html/fulltext/blog-article.html'))]);

    $html = extractFullText('https://blog.example.org/rss-lesen');

    expect($html)
        ->toContain('Mit RSS bestimme ich wieder selbst')
        ->toContain('src="https://blog.example.org/bilder/reader.png"')
        ->not->toContain('Kategorien')
        ->not->toContain('Impressum');
});

test('pages in a legacy charset are converted to utf-8', function () {
    Http::fake(['https://zeitung.example.org/gruesse' => Http::response(
        fixtureBody('html/fulltext/latin1-article.html'),
        200,
        ['Content-Type' => 'text/html; charset=ISO-8859-1'],
    )]);

    expect(extractFullText('https://zeitung.example.org/gruesse'))->toContain('Schöne Grüße aus München');
});

test('inline scripts with closing tags in strings do not leak into the text', function () {
    $paragraph = '<p>'.str_repeat('Ein ganz normaler Absatz des Artikels. ', 8).'</p>';
    Http::fake(['https://www.sueddeutsche.de/politik/artikel-li.123' => Http::response(
        '<html><body><div class="sz-article__body">'.$paragraph
        .'<script>window.addEventListener("ready", (e) => { const adManager = createAdManager([{ render: () => { return `<div class="ad"></div>`; }, every: 5, first: 4, maxMatches: 11 }]); e.target?.setAdManager(adManager); })</script>'
        .$paragraph.'</div></body></html>',
    )]);

    expect(extractFullText('https://www.sueddeutsche.de/politik/artikel-li.123'))
        ->toContain('Ein ganz normaler Absatz')
        ->not->toContain('maxMatches')
        ->not->toContain('setAdManager');
});

test('a page without enough text yields no full text', function () {
    Http::fake(['https://example.org/teaser' => Http::response('<html><body><p>Nur für Abonnenten.</p></body></html>')]);

    expect(extractFullText('https://example.org/teaser'))->toBeNull();
});
