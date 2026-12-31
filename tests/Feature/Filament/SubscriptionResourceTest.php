<?php

use App\Enums\FeedType;
use App\Filament\Resources\Folders\Pages\ListFolders;
use App\Filament\Resources\SavedSearches\Pages\ListSavedSearches;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\Tags\Pages\ListTags;
use App\Jobs\FetchFeedJob;
use App\Models\Feed;
use App\Models\Folder;
use App\Models\SavedSearch;
use App\Models\Subscription;
use App\Models\Tag;
use App\Models\User;
use App\Services\Feeds\CandidateToken;
use App\Services\Feeds\Discovery\DiscoveredFeed;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

test('users only see their own subscriptions', function () {
    $mine = Subscription::factory()->create(['user_id' => $this->user->id]);
    $foreign = Subscription::factory()->create();

    Livewire::test(ListSubscriptions::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$foreign]);
});

test('users only see their own folders and new folders belong to them', function () {
    $foreign = Folder::factory()->create();

    Livewire::test(ListFolders::class)
        ->assertCanNotSeeTableRecords([$foreign])
        ->callAction('create', data: ['name' => 'Technik'])
        ->assertHasNoFormErrors();

    expect(Folder::where('name', 'Technik')->first()?->user_id)->toBe($this->user->id);
});

test('the add feed wizard discovers and subscribes', function () {
    Http::fake([
        'https://blog.example.com/' => Http::response(fixtureBody('html/blog.html')),
    ]);
    $folder = Folder::factory()->create(['user_id' => $this->user->id]);

    Livewire::test(ListSubscriptions::class)
        ->mountAction('addFeed')
        ->fillForm(['input' => 'https://blog.example.com/'])
        ->goToNextWizardStep()
        ->assertHasNoFormErrors()
        ->assertSchemaStateSet(fn (array $state) => expect($state['candidates'][$state['feed_key']]['hint'])->toBe('https://blog.example.com/feed.xml'))
        ->fillForm(['folder_id' => $folder->id, 'title_override' => 'Mein Blog'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $subscription = $this->user->subscriptions()->with('feed')->sole();
    expect($subscription->feed->url)->toBe('https://blog.example.com/feed.xml')
        ->and($subscription->folder_id)->toBe($folder->id)
        ->and($subscription->title_override)->toBe('Mein Blog');
    Queue::assertPushed(FetchFeedJob::class);
});

test('the wizard stays on the first step when nothing is found', function () {
    Http::fake(['*' => Http::response('<html><body>nichts</body></html>')]);

    Livewire::test(ListSubscriptions::class)
        ->mountAction('addFeed')
        ->fillForm(['input' => 'https://empty.example.com/'])
        ->goToNextWizardStep()
        ->assertNotified(__('No feed found.'));

    expect($this->user->subscriptions()->count())->toBe(0);
});

test('the wizard only subscribes candidates the server found for this user', function (Closure $forge) {
    $savedLinks = Feed::savedLinksOf(User::factory()->create());
    Http::fake(['https://blog.example.com/' => Http::response(fixtureBody('html/blog.html'))]);

    Livewire::test(ListSubscriptions::class)
        ->mountAction('addFeed')
        ->fillForm(['input' => 'https://blog.example.com/'])
        ->goToNextWizardStep()
        ->fillForm(['candidates' => ['forged' => $forge($savedLinks)], 'feed_key' => 'forged'])
        ->callMountedAction()
        ->assertNotified(__('Please search for the feed again.'));

    expect($this->user->subscriptions()->count())->toBe(0);
})->with([
    'candidate without token' => [fn (Feed $savedLinks) => ['url' => $savedLinks->url, 'type' => 'rss']],
    'token of another user' => [fn (Feed $savedLinks) => [
        'token' => app(CandidateToken::class)->issue(new DiscoveredFeed($savedLinks->url), User::findOrFail($savedLinks->subscriptions()->value('user_id'))),
    ]],
]);

test('a search term in the wizard offers feed search results', function () {
    Http::fake(['https://cloud.feedly.com/v3/search/feeds*' => Http::response(fixtureBody('feedly/search-heise.json'))]);

    Livewire::test(ListSubscriptions::class)
        ->mountAction('addFeed')
        ->fillForm(['input' => 'heise'])
        ->goToNextWizardStep()
        ->assertHasNoFormErrors()
        ->assertMountedActionModalSee('150.789 Feedly-Abonnenten')
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($this->user->subscriptions()->with('feed')->sole()->feed->url)->toBe('https://www.heise.de/rss/heise.rdf');
});

test('the wizard explains that the feed search is turned off', function () {
    Http::fake();
    $this->user->forceFill(['settings' => ['feed_search' => false]])->save();

    Livewire::test(ListSubscriptions::class)
        ->mountAction('addFeed')
        ->fillForm(['input' => 'heise'])
        ->goToNextWizardStep()
        ->assertNotified(__('Feed search is turned off (administration → General). Enter a website or feed address.'));

    Http::assertNothingSent();
});

test('a folder of another user cannot be assigned', function () {
    $foreign = Folder::factory()->create();
    $subscription = Subscription::factory()->create(['user_id' => $this->user->id]);

    Livewire::test(ListSubscriptions::class)
        ->callAction(TestAction::make('edit')->table($subscription), data: ['folder_id' => $foreign->id])
        ->assertHasFormErrors(['folder_id']);
});

test('opml can be imported from an upload', function () {
    $file = UploadedFile::fake()->createWithContent('feeds.opml', fixtureBody('opml/subscriptions.opml'));

    Livewire::test(ListSubscriptions::class)
        ->callAction('importOpml', data: ['file' => $file])
        ->assertNotified(__('Import finished.'));

    expect($this->user->subscriptions()->count())->toBe(3);
});

test('fetch now queues a job', function () {
    $subscription = Subscription::factory()->create(['user_id' => $this->user->id]);

    Livewire::test(ListSubscriptions::class)
        ->callAction(TestAction::make('fetchNow')->table($subscription));

    Queue::assertPushed(FetchFeedJob::class, fn ($job) => $job->feedId === $subscription->feed_id);
});

test('users only see their own saved searches and new ones belong to them', function () {
    $foreign = SavedSearch::factory()->create();

    Livewire::test(ListSavedSearches::class)
        ->assertCanNotSeeTableRecords([$foreign])
        ->callAction('create', data: ['name' => 'Energie', 'query' => 'energiewende'])
        ->assertHasNoFormErrors();

    expect(SavedSearch::where('name', 'Energie')->first()?->user_id)->toBe($this->user->id);
});

test('a web page is added as scraper feed with its selectors', function () {
    Http::fake(['https://stadtwerke.example.org/aktuelles' => Http::response(fixtureBody('html/scraper/news.html'))]);

    Livewire::test(ListSubscriptions::class)
        ->callAction('addScraperFeed', data: [
            'url' => 'https://stadtwerke.example.org/aktuelles',
            'selector_type' => 'css',
            'item' => 'article.teaser',
            'title' => 'h2',
        ])
        ->assertHasNoFormErrors();

    $feed = $this->user->subscriptions()->with('feed')->sole()->feed;
    expect($feed->type)->toBe(FeedType::Scraper)
        ->and($feed->title)->toBe('Stadtwerke – Aktuelles')
        ->and($feed->source_config)->toEqual(['selector_type' => 'css', 'item' => 'article.teaser', 'title' => 'h2']);
});

test('selectors that find nothing do not create a feed', function () {
    Http::fake(['https://stadtwerke.example.org/aktuelles' => Http::response(fixtureBody('html/scraper/news.html'))]);

    Livewire::test(ListSubscriptions::class)
        ->callAction('addScraperFeed', data: [
            'url' => 'https://stadtwerke.example.org/aktuelles',
            'selector_type' => 'css',
            'item' => '.gibt-es-nicht',
        ])
        ->assertNotified(__('The selectors find no articles.'));

    expect($this->user->subscriptions()->count())->toBe(0);
});

test('users only see their own tags', function () {
    $mine = Tag::query()->create(['user_id' => $this->user->id, 'name' => 'Meins']);
    $foreign = Tag::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Fremd']);

    Livewire::test(ListTags::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$foreign]);
});
