<?php

use App\Support\Url;

test('normalize lowercases scheme and host and drops default port and fragment', function () {
    expect(Url::normalize('HTTPS://Example.COM:443/Feed?x=1#top'))->toBe('https://example.com/Feed?x=1')
        ->and(Url::normalize('http://example.com'))->toBe('http://example.com/')
        ->and(Url::normalize('http://example.com:8080/a'))->toBe('http://example.com:8080/a');
});

test('resolve handles relative references', function (string $ref, string $expected) {
    expect(Url::resolve($ref, 'https://blog.example.com/2026/10/post?x=1'))->toBe($expected);
})->with([
    ['/img/a.jpg', 'https://blog.example.com/img/a.jpg'],
    ['b.jpg', 'https://blog.example.com/2026/10/b.jpg'],
    ['../c.jpg', 'https://blog.example.com/2026/c.jpg'],
    ['//cdn.example.com/d.jpg', 'https://cdn.example.com/d.jpg'],
    ['https://other.example.org/e', 'https://other.example.org/e'],
    ['?page=2', 'https://blog.example.com/2026/10/post?page=2'],
    ['#anchor', 'https://blog.example.com/2026/10/post?x=1#anchor'],
    ['mailto:a@b.c', 'mailto:a@b.c'],
]);

test('isHttp only accepts http and https with a host', function () {
    expect(Url::isHttp('https://example.com'))->toBeTrue()
        ->and(Url::isHttp('ftp://example.com'))->toBeFalse()
        ->and(Url::isHttp('javascript:alert(1)'))->toBeFalse()
        ->and(Url::isHttp('/relative'))->toBeFalse();
});
