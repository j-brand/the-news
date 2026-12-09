<?php

use App\Models\Subscription;
use App\Models\User;

test('entries with enclosures get a new content revision so offline clients fetch the audio', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $episode = deliver($user, $feed, [
        'media' => [['url' => 'https://cdn.example.com/a.mp3', 'type' => 'audio/mpeg', 'length' => null, 'title' => null]],
    ]);
    $article = deliver($user, $feed);
    $before = [$episode->fresh()->content_rev, $article->fresh()->content_rev];

    $migration = require database_path('migrations/2026_12_09_200440_resync_entries_with_audio.php');
    $migration->up();

    expect($episode->fresh()->content_rev)->toBe($before[0] + 1)
        ->and($article->fresh()->content_rev)->toBe($before[1]);
});
