<?php

use App\Services\Http\HttpFetchException;
use App\Services\Http\LimitedStream;

test('writes up to the limit are kept', function () {
    $stream = LimitedStream::temp(10, 'https://example.org');

    $stream->write('12345');
    $stream->write('67890');
    $stream->rewind();

    expect($stream->getContents())->toBe('1234567890');
});

test('writing past the limit throws, however the data arrives', function () {
    $stream = LimitedStream::temp(10, 'https://example.org');
    $stream->write('123456');

    $stream->write('78901');
})->throws(HttpFetchException::class, 'exceeds 10 bytes');
