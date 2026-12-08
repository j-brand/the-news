<?php

namespace Database\Seeders;

use App\Enums\FeedHealth;
use App\Models\Entry;
use App\Models\Feed;
use App\Models\Folder;
use App\Models\SavedSearch;
use App\Models\Subscription;
use App\Models\Tag;
use App\Models\User;
use App\Services\Ingest\EntryIngestor;
use App\Support\Postgres;
use App\Support\Url;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Demo data for local development: a user with folders, subscriptions and a
 * week of entries in mixed states (read, starred, read later, tagged), plus
 * saved searches. The feeds live on `.example` domains and are scheduled far
 * in the future, so the scheduler never fetches them. Skips a user who already
 * has subscriptions.
 */
class DemoSeeder extends Seeder
{
    public const string EMAIL = 'test@example.com';

    /**
     * Folder name ('': no folder) => feeds.
     *
     * @var array<string, list<array{title: string, site: string, feed: string, topic: string, authors: list<string>, articles: list<string>, broken?: bool}>>
     */
    private const array FEEDS = [
        'Nachrichten' => [
            [
                'title' => 'Tagesblick',
                'site' => 'https://tagesblick.example/',
                'feed' => 'https://tagesblick.example/rss.xml',
                'topic' => 'news',
                'authors' => ['Miriam Albers', 'Jonas Kreutzer', 'Redaktion'],
                'articles' => [
                    'Bundestag berät über neues Mietrecht',
                    'Bahn kündigt dichteren Takt im Fernverkehr an',
                    'Inflation sinkt im November leicht',
                    'Hitzeschutzpläne: Städte ziehen Bilanz nach dem Sommer',
                    'Wahlbeteiligung bei Kommunalwahlen auf Rekordniveau',
                    'Neue Regeln für E-Scooter in Innenstädten',
                    'Ehrenamt: Vereine suchen Nachwuchs',
                    'Streit um Ladenöffnungszeiten an Sonntagen',
                ],
            ],
            [
                'title' => 'Stadtnotizen',
                'site' => 'https://stadtnotizen.example/',
                'feed' => 'https://stadtnotizen.example/feed/',
                'topic' => 'news',
                'authors' => ['Katrin Oswald', 'Deniz Yilmaz'],
                'articles' => [
                    'Weihnachtsmarkt öffnet mit längeren Öffnungszeiten',
                    'Neue Radwege entlang des Kanals freigegeben',
                    'Stadtbibliothek verlängert Öffnungszeiten am Wochenende',
                    'Baustelle am Hauptbahnhof dauert bis März',
                    'Freibad-Sanierung: Stadtrat gibt Mittel frei',
                    'Wochenmarkt zieht vorübergehend auf den Rathausplatz',
                ],
            ],
        ],
        'Technik' => [
            [
                'title' => 'Codezeile',
                'site' => 'https://codezeile.example/',
                'feed' => 'https://codezeile.example/atom.xml',
                'topic' => 'tech',
                'authors' => ['Lena Hartmann', 'Tobias Brandt'],
                'articles' => [
                    'PostgreSQL 18: Was die asynchrone I/O wirklich bringt',
                    'Offline-first mit IndexedDB: Lehren aus einem Jahr Praxis',
                    'Warum wir Redis aus unserem Stack entfernt haben',
                    'Service Worker richtig aktualisieren',
                    'Volltextsuche ohne Elasticsearch',
                    'TypeScript: Strengere Typen für Event-Handler',
                    'Kleine Server, große Wirkung: Laravel auf 2 GB RAM',
                    'Code-Reviews, die wirklich helfen',
                ],
            ],
            [
                'title' => 'Linux im Alltag',
                'site' => 'https://linux-alltag.example/',
                'feed' => 'https://linux-alltag.example/index.xml',
                'topic' => 'tech',
                'authors' => ['Sven Petersen'],
                'articles' => [
                    'Linux auf dem alten Laptop: Fünf Distributionen im Vergleich',
                    'Backups unter Linux mit restic einrichten',
                    'Systemd-Timer statt Cron',
                    'Nix und devenv: Reproduzierbare Entwicklungsumgebungen',
                    'Linux-Kernel 6.18: Die wichtigsten Neuerungen',
                    'WireGuard in zehn Minuten',
                ],
            ],
            [
                'title' => 'Webentwicklung heute',
                'site' => 'https://webentwicklung.example/',
                'feed' => 'https://webentwicklung.example/feed.xml',
                'topic' => 'tech',
                'authors' => ['Aylin Demir', 'Felix Wagner'],
                'articles' => [
                    'CSS-Container-Queries in der Praxis',
                    'Barrierefreie Formulare ohne Framework',
                    'Bilder im Web: AVIF, WebP oder doch JPEG?',
                    'Web Push ohne Drittanbieter',
                    'Dunkelmodus richtig umsetzen',
                    'Ladezeiten messen: Core Web Vitals erklärt',
                ],
            ],
            [
                'title' => 'Altes Projektblog',
                'site' => 'https://altes-projektblog.example/',
                'feed' => 'https://altes-projektblog.example/feed',
                'topic' => 'tech',
                'authors' => ['Max Becker'],
                'articles' => [
                    'Projektupdate: Version 2.0 ist fertig',
                    'Wir suchen Mitstreiter für die Dokumentation',
                ],
                'broken' => true,
            ],
        ],
        'Wissenschaft' => [
            [
                'title' => 'Sternwarte am Abend',
                'site' => 'https://sternwarte.example/',
                'feed' => 'https://sternwarte.example/rss',
                'topic' => 'science',
                'authors' => ['Dr. Ines Vogt'],
                'articles' => [
                    'Geminiden: Wann sich die Sternschnuppen am besten beobachten lassen',
                    'Jupiter steht im Dezember besonders hell',
                    'Wie Astronomen Exoplaneten wiegen',
                    'Die Wintermilchstraße fotografieren',
                    'Neuer Komet im Fernglas sichtbar',
                ],
            ],
            [
                'title' => 'Klimabrief',
                'site' => 'https://klimabrief.example/',
                'feed' => 'https://klimabrief.example/feed.xml',
                'topic' => 'science',
                'authors' => ['Paula Schneider', 'Henrik Lund'],
                'articles' => [
                    'Das Klima der Alpen: Gletscher schrumpfen weiter',
                    'Wärmepumpen im Altbau: Was Messdaten zeigen',
                    'Klima und Landwirtschaft: Neue Sorten gegen Trockenheit',
                    'Meeresspiegel: Neue Satellitendaten',
                    'Stadtbäume kühlen mehr als gedacht',
                    'Moore als Kohlenstoffspeicher',
                ],
            ],
        ],
        '' => [
            [
                'title' => 'Küchenzettel',
                'site' => 'https://kuechenzettel.example/',
                'feed' => 'https://kuechenzettel.example/rezepte.xml',
                'topic' => 'food',
                'authors' => ['Clara Fuchs'],
                'articles' => [
                    'Linsensuppe mit geröstetem Brot',
                    'Ofengemüse für die ganze Woche',
                    'Sauerteig für Einsteiger',
                    'Plätzchen ohne Zucker? Ein Versuch',
                    'Kürbisrisotto mit Salbei',
                ],
            ],
        ],
    ];

    /**
     * Sentences the article bodies are put together from, by topic.
     *
     * @var array<string, list<string>>
     */
    private const array SENTENCES = [
        'news' => [
            'Die Entscheidung soll noch vor dem Jahreswechsel fallen.',
            'Kritiker bemängeln, dass wichtige Fragen offen bleiben.',
            'Mehrere Verbände haben bereits Stellungnahmen angekündigt.',
            'Die Verwaltung rechnet mit ersten Ergebnissen im Frühjahr.',
            'Vor Ort zeigten sich viele Anwohnerinnen und Anwohner zufrieden.',
            'Die Kosten werden auf einen mittleren Millionenbetrag geschätzt.',
            'Eine Umfrage zeigt ein gemischtes Meinungsbild.',
            'Details sollen in den kommenden Wochen vorgestellt werden.',
        ],
        'tech' => [
            'Wir haben die Änderung zunächst in einer Testumgebung ausprobiert.',
            'Die Messwerte überraschten selbst das Team.',
            'Der Umstieg war einfacher als erwartet, hatte aber Tücken im Detail.',
            'Wichtig ist, die Konfiguration versioniert abzulegen.',
            'Am Ende zählt, dass das System auch unter Last stabil bleibt.',
            'Die Dokumentation beschreibt die Optionen ausführlich.',
            'Ein kleines Skript erledigt den Rest automatisch.',
            'Wer neu einsteigt, sollte mit den Standardeinstellungen beginnen.',
        ],
        'science' => [
            'Die Daten stammen aus einer mehrjährigen Messreihe.',
            'Das Forschungsteam veröffentlichte die Ergebnisse in einer Fachzeitschrift.',
            'Noch sind nicht alle Zusammenhänge verstanden.',
            'Mit einfachen Mitteln lässt sich das Phänomen selbst beobachten.',
            'Die Unsicherheiten der Messung sind inzwischen deutlich kleiner.',
            'Weitere Beobachtungen sollen die Ergebnisse bestätigen.',
            'Fachleute sprechen von einem wichtigen Schritt.',
            'Ein Blick auf die Grafik zeigt den Trend deutlich.',
        ],
        'food' => [
            'Die Zutaten bekommt man in jedem Supermarkt.',
            'Am besten schmeckt es mit frischen Kräutern.',
            'Reste lassen sich gut einfrieren.',
            'Die Vorbereitung dauert etwa zwanzig Minuten.',
            'Wer es schärfer mag, gibt etwas Chili dazu.',
            'Dazu passt ein einfacher grüner Salat.',
            'Im Ofen gelingt es fast von selbst.',
            'Für die vegane Variante einfach die Butter ersetzen.',
        ],
    ];

    /**
     * Seed the demo data.
     */
    public function run(): void
    {
        // The demo user has a known password: never on a public server.
        if (app()->isProduction()) {
            $this->command?->warn('No demo data in production. Create the user with app:create-user.');

            return;
        }

        // Same data on every run.
        fake()->seed(20261207);

        $user = User::query()->where('email', self::EMAIL)->first()
            ?? User::factory()->admin()->create(['name' => 'Test User', 'email' => self::EMAIL]);

        if ($user->subscriptions()->exists()) {
            $this->command?->warn("{$user->email} already has subscriptions, no demo data seeded.");

            return;
        }

        DB::transaction(function () use ($user): void {
            $entries = $this->seedFeeds($user);
            $this->seedUserEntries($user, $entries);
            $this->seedTags($user, $entries);

            SavedSearch::create(['user_id' => $user->id, 'name' => 'Linux', 'query' => 'linux', 'position' => 0]);
            SavedSearch::create(['user_id' => $user->id, 'name' => 'Klima', 'query' => 'klima', 'position' => 1]);
        });

        $this->command?->info("Demo data seeded for {$user->email} (password: password).");
    }

    /**
     * Folders, feeds, subscriptions and entries.
     *
     * @return Collection<int, array{entry: Entry, folder: string}>
     */
    private function seedFeeds(User $user): Collection
    {
        $entries = collect();
        $folderPosition = 0;

        foreach (self::FEEDS as $folderName => $feeds) {
            $folder = $folderName === ''
                ? null
                : Folder::create(['user_id' => $user->id, 'name' => $folderName, 'position' => $folderPosition++]);

            foreach ($feeds as $position => $definition) {
                $feed = $this->feed($definition);

                Subscription::create([
                    'user_id' => $user->id,
                    'feed_id' => $feed->id,
                    'folder_id' => $folder?->id,
                    'position' => $position,
                ]);

                $feedEntries = $feed->wasRecentlyCreated ? $this->createEntries($feed, $definition) : $feed->entries()->get();

                foreach ($feedEntries as $entry) {
                    $entries->push(['entry' => $entry, 'folder' => $folderName]);
                }
            }
        }

        return $entries;
    }

    /**
     * A feed that counts as fetched and is not due again for years.
     *
     * @param  array{title: string, site: string, feed: string, articles: list<string>, broken?: bool}  $definition
     */
    private function feed(array $definition): Feed
    {
        $feed = Feed::query()->firstOrNew(['url_hash' => Feed::hashFor($definition['feed'])]);

        if ($feed->exists) {
            return $feed;
        }

        $broken = $definition['broken'] ?? false;

        $feed->fill([
            'type' => 'rss',
            'url' => $definition['feed'],
            'site_url' => $definition['site'],
            'title' => $definition['title'],
        ])->forceFill([
            'last_fetched_at' => now()->subMinutes(20),
            'last_success_at' => $broken ? now()->subDays(12) : now()->subMinutes(20),
            'next_check_at' => now()->addYears(10),
            'icon_checked_at' => now(),
            'health' => $broken ? FeedHealth::Error : FeedHealth::Ok,
            'consecutive_failures' => $broken ? 6 : 0,
            'last_http_status' => $broken ? 404 : 200,
            'last_error' => $broken ? 'HTTP 404 Not Found' : null,
            'entries_per_day' => $broken ? 0 : round(count($definition['articles']) / 7, 2),
        ])->save();

        return $feed;
    }

    /**
     * Entries spread over the last week (the broken feed's are older), newest first.
     *
     * @param  array{site: string, topic: string, authors: list<string>, articles: list<string>, broken?: bool}  $definition
     * @return list<Entry>
     */
    private function createEntries(Feed $feed, array $definition): array
    {
        $now = CarbonImmutable::now();
        $offsetHours = ($definition['broken'] ?? false) ? 24 * 14 : 0;
        $spacingHours = intdiv(24 * 7, count($definition['articles']));
        $entries = [];

        foreach ($definition['articles'] as $index => $title) {
            $published = $now->subHours($offsetHours + $index * $spacingHours)
                ->subMinutes(fake()->numberBetween(5, 60 * $spacingHours - 5));
            $url = $definition['site'].$published->format('Y/m/').Str::slug($title);
            $html = $this->body($definition['topic']);
            $plain = trim(preg_replace('/\s+/', ' ', strip_tags(str_replace('</p>', '</p> ', $html))) ?? '');

            $entries[] = Entry::create([
                'feed_id' => $feed->id,
                'guid' => $url,
                'guid_hash' => hash('sha256', $url),
                'url' => $url,
                'url_hash' => hash('sha256', Url::normalize($url)),
                'title' => $title,
                'title_norm_hash' => EntryIngestor::titleHash($title),
                'author' => fake()->randomElement($definition['authors']),
                'content_html' => $html,
                'content_plain' => $plain,
                'summary' => Str::limit($plain, (int) config('thenews.entries.summary_length')),
                'published_at' => $published,
                'last_seen_at' => $now,
                'content_hash' => hash('sha256', $title."\0".$html),
            ]);
        }

        return $entries;
    }

    private function body(string $topic): string
    {
        $sentences = fake()->randomElements(self::SENTENCES[$topic], 5);

        return '<p>'.implode(' ', array_slice($sentences, 0, 2)).'</p>'
            .'<p>'.implode(' ', array_slice($sentences, 2, 2)).'</p>'
            .'<p>'.$sentences[4].'</p>';
    }

    /**
     * The user's rows: older entries mostly read, some starred or saved for later.
     *
     * @param  Collection<int, array{entry: Entry, folder: string}>  $entries
     */
    private function seedUserEntries(User $user, Collection $entries): void
    {
        $now = Postgres::timestamp(now());
        $readBefore = now()->subHours(36);

        $rows = $entries->map(function (array $item) use ($user, $now, $readBefore): array {
            $entry = $item['entry'];
            $isRead = $entry->published_at->lessThan($readBefore) && fake()->boolean(75);
            $isStarred = fake()->boolean(10);
            $isReadLater = ! $isRead && fake()->boolean(15);

            return [
                'user_id' => $user->id,
                'entry_id' => $entry->id,
                'feed_id' => $entry->feed_id,
                'published_at' => $entry->published_at,
                'is_read' => $isRead,
                'is_starred' => $isStarred,
                'is_read_later' => $isReadLater,
                'read_changed_at' => $isRead ? $now : null,
                'starred_changed_at' => $isStarred ? $now : null,
                'read_later_changed_at' => $isReadLater ? $now : null,
            ];
        });

        DB::table('user_entries')->insert($rows->all());
    }

    /**
     * Two tags: "Wichtig" on some starred entries, "Projektideen" on some tech articles.
     *
     * @param  Collection<int, array{entry: Entry, folder: string}>  $entries
     */
    private function seedTags(User $user, Collection $entries): void
    {
        $important = Tag::create(['user_id' => $user->id, 'name' => 'Wichtig', 'color' => '#dc2626']);
        $ideas = Tag::create(['user_id' => $user->id, 'name' => 'Projektideen', 'color' => '#0f766e']);

        $starredIds = DB::table('user_entries')
            ->where('user_id', $user->id)
            ->where('is_starred', true)
            ->orderByDesc('published_at')
            ->limit(2)
            ->pluck('entry_id');

        $techIds = collect(fake()->randomElements(
            $entries->where('folder', 'Technik')->map(fn (array $item): int => $item['entry']->id)->all(),
            3,
        ));

        $rows = [
            ...$starredIds->map(fn (int $id): array => ['tag_id' => $important->id, 'entry_id' => $id, 'user_id' => $user->id]),
            ...$techIds->map(fn (int $id): array => ['tag_id' => $ideas->id, 'entry_id' => $id, 'user_id' => $user->id]),
        ];

        DB::table('entry_tag')->insert($rows);
    }
}
