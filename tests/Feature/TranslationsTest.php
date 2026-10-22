<?php

use Symfony\Component\Finder\Finder;

test('every literal translation key has a German translation', function () {
    $german = json_decode((string) file_get_contents(lang_path('de.json')), true);
    $phpKeys = require lang_path('de/validation.php');

    $finder = Finder::create()
        ->files()
        ->in([app_path(), resource_path('views'), resource_path('js')])
        ->name(['*.php', '*.vue', '*.ts'])
        ->notPath(['actions', 'routes', 'wayfinder']);

    $missing = [];

    foreach ($finder as $file) {
        preg_match_all("/(?:__|\\\$t|trans|wTrans)\\('((?:[^'\\\\]|\\\\.)+)'/", $file->getContents(), $matches);

        foreach ($matches[1] as $key) {
            $key = stripslashes($key);

            // Namespaced/group keys (e.g. 'validation.required') live in PHP files.
            if (preg_match('/^[a-z_-]+\.[a-z_.-]+$/', $key) === 1) {
                continue;
            }

            if (! array_key_exists($key, $german)) {
                $missing[] = $file->getRelativePathname().': '.$key;
            }
        }
    }

    expect($phpKeys)->toBeArray()
        ->and($missing)->toBe([]);
});
