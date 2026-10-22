<?php

use App\Services\Feeds\Scheduling\IntervalCalculator;
use Carbon\CarbonImmutable;

beforeEach(fn () => $this->calc = new IntervalCalculator);

test('quiet feeds slow down and busy feeds speed up', function () {
    expect($this->calc->afterSuccess(60, 0, []))->toBe(75)
        ->and($this->calc->afterSuccess(60, 3, []))->toBe(48);
});

test('the typical posting gap pulls the interval', function () {
    $now = CarbonImmutable::now();
    $hourly = [$now, $now->subHour(), $now->subHours(2), $now->subHours(3)];

    // (60 * 0.8 + 60 / 2) / 2 = 39
    expect($this->calc->afterSuccess(60, 1, $hourly))->toBe(39);
});

test('intervals are clamped and respect server minimums', function () {
    expect($this->calc->afterSuccess(10, 5, []))->toBe(15)
        ->and($this->calc->afterSuccess(1400, 0, []))->toBe(1440)
        ->and($this->calc->afterSuccess(30, 5, [], serverMinimum: 120))->toBe(120);
});

test('failures back off exponentially', function () {
    expect($this->calc->afterFailure(60, 1, jitter: 0.0))->toBe(120)
        ->and($this->calc->afterFailure(60, 3, jitter: 0.0))->toBe(480)
        ->and($this->calc->afterFailure(60, 9, jitter: 0.0))->toBe(1440);
});
