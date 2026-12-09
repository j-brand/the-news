<?php

use Illuminate\Contracts\Queue\ShouldQueue;
use Symfony\Component\Finder\Finder;

test('every job times out well before the database queue hands it out again', function () {
    $retryAfter = (int) config('queue.connections.database.retry_after');
    $tooLong = [];

    foreach (Finder::create()->files()->in(app_path('Jobs'))->name('*.php') as $file) {
        $class = 'App\\Jobs\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());

        if (! class_exists($class)) {
            continue;
        }

        $reflection = new ReflectionClass($class);
        $timeout = $reflection->getDefaultProperties()['timeout'] ?? null;

        if ($reflection->implementsInterface(ShouldQueue::class) && is_int($timeout) && $timeout + 30 > $retryAfter) {
            $tooLong[] = "{$class}: {$timeout} s";
        }
    }

    expect($tooLong)->toBe([]);
});
