<?php

use App\Models\Entry;
use App\Models\Feed;
use App\Models\User;
use App\Models\UserEntry;
use App\Services\Ai\LanguageModel;
use App\Services\Http\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeLanguageModel;
use Tests\Support\StaticHostResolver;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function () {
        // Never hit the network; pretend every host resolves to a public address.
        Http::preventStrayRequests();
        $this->app->instance(HostResolver::class, new StaticHostResolver);
        // The SDK's own HTTP client bypasses preventStrayRequests; the fake fails on unexpected calls.
        $this->app->instance(LanguageModel::class, new FakeLanguageModel);
    })
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function fixtureBody(string $path): string
{
    return (string) file_get_contents(fixture($path));
}

/**
 * An entry of the feed delivered to the user, as EntryIngestor would do it.
 *
 * @param  array<string, mixed>  $entry  attributes of the global entry
 * @param  array<string, mixed>  $state  attributes of the user's row (is_read, …)
 */
function deliver(User $user, Feed $feed, array $entry = [], array $state = []): UserEntry
{
    return UserEntry::factory()
        ->for($user)
        ->for(Entry::factory()->for($feed)->state($entry))
        ->create($state);
}
