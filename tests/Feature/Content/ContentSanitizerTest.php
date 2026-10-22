<?php

use App\Services\Content\ContentSanitizer;

beforeEach(fn () => $this->sanitizer = new ContentSanitizer);

test('it removes scripts and event handlers', function () {
    $html = $this->sanitizer->sanitize('<p onclick="x()">Hi</p><script>alert(1)</script>', 'https://e.com/');

    expect($html)->toBe('<p>Hi</p>');
});

test('it resolves relative urls and hardens links', function () {
    $html = $this->sanitizer->sanitize('<a href="/a">a</a><img src="img/b.png">', 'https://e.com/posts/1');

    expect($html)->toContain('href="https://e.com/a"')
        ->and($html)->toContain('rel="noopener noreferrer nofollow"')
        ->and($html)->toContain('target="_blank"')
        ->and($html)->toContain('src="https://e.com/posts/img/b.png"');
});

test('it drops tracking pixels and uses lazy-load sources', function () {
    $html = $this->sanitizer->sanitize('<img src="https://t.example/p.gif" width="1" height="1"><img src="data:," data-src="/real.jpg">', 'https://e.com/');

    expect($html)->not->toContain('p.gif')
        ->and($html)->toContain('https://e.com/real.jpg');
});

test('it only keeps allow-listed iframes and rewrites youtube to no-cookie', function () {
    $html = $this->sanitizer->sanitize(
        '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe><iframe src="https://evil.example/x"></iframe>',
        'https://e.com/',
    );

    expect($html)->toContain('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ')
        ->and($html)->not->toContain('evil.example');
});

test('it keeps long content', function () {
    $long = '<p>'.str_repeat('Wort ', 10000).'</p>';

    expect(strlen((string) $this->sanitizer->sanitize($long, 'https://e.com/')))->toBeGreaterThan(40000);
});

test('it converts html to plain text with word boundaries', function () {
    expect($this->sanitizer->toPlainText('<p>Erster</p><p>Zweiter&nbsp;&amp; Dritter</p>'))->toBe('Erster Zweiter & Dritter');
});
