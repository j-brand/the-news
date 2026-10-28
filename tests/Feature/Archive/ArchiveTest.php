<?php

use App\Filament\Pages\ImportExport;
use App\Jobs\ImportArchiveJob;
use App\Models\Feed;
use App\Models\Subscription;
use App\Models\Tag;
use App\Models\User;
use App\Models\UserEntry;
use App\Services\Archive\ArchiveExporter;
use App\Services\Archive\ArchiveImporter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

function importArchive(User $user, string $json): array
{
    return app(ArchiveImporter::class)->import($user, $json);
}

function exportJson(User $user): string
{
    ob_start();
    app(ArchiveExporter::class)->writeJson($user);

    return (string) ob_get_clean();
}

/**
 * @return list<string>
 */
function tagsOf(UserEntry $row): array
{
    return DB::table('entry_tag')->join('tags', 'tags.id', '=', 'entry_tag.tag_id')
        ->where('entry_tag.user_id', $row->user_id)->where('entry_tag.entry_id', $row->entry_id)
        ->orderBy('tags.name')->pluck('tags.name')->all();
}

test('an inoreader export becomes starred, read and tagged entries', function () {
    $user = User::factory()->create();

    $stats = importArchive($user, fixtureBody('archive/inoreader-starred.json'));

    expect($stats)->toBe(['imported' => 2, 'updated' => 0, 'skipped' => 1]);

    $rows = UserEntry::query()->where('user_id', $user->id)->with('entry.feed')->get()->keyBy(fn ($r) => $r->entry->title);
    $klima = $rows['Neue Klimadaten & was sie bedeuten'];
    expect($klima->is_starred)->toBeTrue()
        ->and($klima->is_read)->toBeTrue()
        ->and(tagsOf($klima))->toBe(['Klima'])
        ->and($klima->entry->content_html)->toContain('<b>klaren</b>')->not->toContain('script')
        ->and($klima->entry->feed->url)->toBe('https://zeitung.example.org/feed.xml')
        ->and($rows['Linsensuppe']->is_starred)->toBeFalse()
        ->and(tagsOf($rows['Linsensuppe']))->toBe(['Klima', 'Rezepte'])
        ->and($rows['Linsensuppe']->entry->feed->site_url)->toBeNull()
        ->and($user->subscriptions()->count())->toBe(0);
});

test('importing again changes nothing and other users stay apart', function () {
    $user = User::factory()->create();
    importArchive($user, fixtureBody('archive/inoreader-starred.json'));
    $other = User::factory()->create();

    expect(importArchive($user, fixtureBody('archive/inoreader-starred.json')))->toBe(['imported' => 0, 'updated' => 2, 'skipped' => 1]);
    importArchive($other, fixtureBody('archive/inoreader-starred.json'));

    expect(UserEntry::query()->where('user_id', $user->id)->count())->toBe(2)
        ->and(Tag::query()->where('user_id', $user->id)->count())->toBe(2)
        ->and(UserEntry::query()->where('user_id', $other->id)->count())->toBe(2)
        ->and(Feed::query()->where('url', 'https://zeitung.example.org/feed.xml')->count())->toBe(1);
});

test('files that are no google reader export are refused', function () {
    importArchive(User::factory()->create(), '{"foo": 1}');
})->throws(InvalidArgumentException::class);

test('an own export can be imported by another user (round trip)', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $starred = deliver($user, $feed, ['title' => 'Merken'], ['is_starred' => true]);
    $later = deliver($user, $feed, ['title' => 'Später'], ['is_read_later' => true]);
    deliver($user, $feed, ['title' => 'Unwichtig']);
    DB::table('entry_tag')->insert(['tag_id' => Tag::query()->create(['user_id' => $user->id, 'name' => 'Archiv'])->id, 'entry_id' => $starred->entry_id, 'user_id' => $user->id]);
    $other = User::factory()->create();

    importArchive($other, exportJson($user));

    $rows = UserEntry::query()->where('user_id', $other->id)->get()->keyBy('entry_id');
    expect($rows->keys()->sort()->values()->all())->toBe(collect([$starred->entry_id, $later->entry_id])->sort()->values()->all())
        ->and($rows[$starred->entry_id]->is_starred)->toBeTrue()
        ->and(tagsOf($rows[$starred->entry_id]))->toBe(['Archiv'])
        ->and($rows[$later->entry_id]->is_read_later)->toBeTrue();
});

test('the html export lists saved articles with escaped titles', function () {
    $user = User::factory()->create();
    deliver($user, Subscription::factory()->for($user)->create()->feed, ['title' => 'Tom & <Jerry>'], ['is_starred' => true]);

    ob_start();
    app(ArchiveExporter::class)->writeHtml($user);
    $html = (string) ob_get_clean();

    expect($html)->toContain('Tom &amp; &lt;Jerry&gt;')->not->toContain('<Jerry>');
});

test('the import page queues the uploaded file and shows the last result', function () {
    Queue::fake();
    Storage::fake();
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test(ImportExport::class)
        ->callAction('import', data: ['file' => UploadedFile::fake()->createWithContent('starred.json', fixtureBody('archive/inoreader-starred.json'))])
        ->assertHasNoFormErrors();

    Queue::assertPushed(ImportArchiveJob::class, function (ImportArchiveJob $job) use ($user) {
        $job->handle(app(ArchiveImporter::class));

        return $job->userId === $user->id && ! Storage::exists($job->path);
    });
    expect(ImportArchiveJob::lastResultFor($user->id))->toMatchArray(['imported' => 2, 'skipped' => 1]);
});
