<?php

use App\Models\Feed;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;

test('it seeds a user with folders, feeds and entries in mixed states', function () {
    $this->seed(DemoSeeder::class);

    $user = User::where('email', DemoSeeder::EMAIL)->firstOrFail();
    $states = DB::table('user_entries')->where('user_id', $user->id);

    expect($user->is_admin)->toBeTrue()
        ->and($user->folders()->orderBy('position')->pluck('name')->all())->toBe(['Nachrichten', 'Technik', 'Wissenschaft'])
        ->and($user->subscriptions()->count())->toBe(9)
        ->and($user->subscriptions()->whereNull('folder_id')->count())->toBe(1)
        ->and($states->clone()->count())->toBe(52)
        ->and($states->clone()->where('is_read', false)->exists())->toBeTrue()
        ->and($states->clone()->where('is_read', true)->exists())->toBeTrue()
        ->and($states->clone()->where('is_starred', true)->exists())->toBeTrue()
        ->and($states->clone()->where('is_read_later', true)->exists())->toBeTrue()
        ->and(DB::table('entry_tag')->where('user_id', $user->id)->exists())->toBeTrue();
});

test('its saved searches find the matching entries', function () {
    $this->seed(DemoSeeder::class);

    $matches = DB::table('saved_search_entries')
        ->join('saved_searches', 'saved_searches.id', '=', 'saved_search_entries.saved_search_id')
        ->join('entries', 'entries.id', '=', 'saved_search_entries.entry_id')
        ->where('saved_searches.name', 'Linux')
        ->pluck('entries.title');

    expect($matches)->toHaveCount(3)
        ->each->toContain('Linux');
});

test('its feeds are never due for fetching', function () {
    $this->seed(DemoSeeder::class);

    expect(Feed::query()->count())->toBe(9)
        ->and(Feed::query()->due()->exists())->toBeFalse();
});

test('it leaves a user with subscriptions alone', function () {
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);

    expect(DB::table('subscriptions')->count())->toBe(9)
        ->and(DB::table('entries')->count())->toBe(52);
});

test('it seeds nothing in production', function () {
    app()->detectEnvironment(fn (): string => 'production');

    $this->seed(DemoSeeder::class);

    $this->assertDatabaseMissing('users', ['email' => DemoSeeder::EMAIL]);
    $this->assertDatabaseCount('feeds', 0);
});
