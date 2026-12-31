# the-news – Projektnotizen

Privater, selbst gehosteter RSS-Reader nach dem Vorbild von Inoreader. Ein Nutzer, aber alle Daten hängen an `user_id`.

## Architektur

- `/` und `/r/*`: Reader-SPA (Vue 3, vue-router, Pinia, Dexie/IndexedDB) in `resources/js/reader/`, eigener Vite-Entry `reader/main.ts`, Shell `reader.blade.php`. Offline-first: Listen lesen aus Dexie, Änderungen gehen in die Outbox (`reader/sync/outbox.ts`), `stores/sync.ts` synchronisiert (`/api/v1/sync`, xid8-Cursor, siehe `PullService`). Bewusst **kein** Inertia; Inertia-Visits auf den Reader werden per `Inertia::location()` zu vollen Seitenaufrufen.
- Login, 2FA, Passkeys, Profil: Inertia-Seiten aus dem Vue Starter Kit (Fortify).
- `/admin`: Filament 5 für die Verwaltung. Gleicher `web`-Guard; der Filament-Login leitet auf `/login` um. Menügruppen in `App\Enums\NavigationGroup`. Feeds sowie Filter und Regeln sind je eine Liste mit Tabs (`getTabs()`); „Probleme“ zeigt dieselben Feeds wie der Hinweis im Reader (`User::feedsWithProblems()`, `Feed::delivery()`), die Übersicht nennt nur, was Aufmerksamkeit braucht (`AttentionOverview`, `OperationsStatus`). Einstellungen sind eine Seite je Thema (`app/Filament/Pages`, Basis `SettingsPage`); alle teilen sich `users.settings`, deshalb schreibt jede Seite nur ihre eigenen Schlüssel (`putSettings`, `putAiSettings`). Profil, Passwort und Darstellung („Konto“) liegen nicht hier, sondern unter `/settings/*`.
- JSON-API für den Reader unter `/api/v1`, Session-Auth mit `X-XSRF-TOKEN`, ohne Sanctum.
- PostgreSQL (FTS über tsvector + `unaccent`). Queue und Cache liegen ebenfalls in Postgres, Sessions als Dateien. Bewusst **kein Redis, kein Horizon**: Ziel ist ein kleiner VPS (2 GB RAM), auf dem schon eine andere App läuft.
- Ein einzelner `queue:work`-Prozess für die Queues `fetch,notifications,fulltext,default`; der Scheduler stößt die Feed-Abrufe an. Neue Abhängigkeiten oder Dauerprozesse nur nach Rücksprache, Speicherbedarf zählt.

## Konventionen

- UI-Texte nur auf Deutsch, immer über `__()` bzw. `lang/de.json`.
- Entwicklung mit devenv (`devenv.nix`, `devenv.yaml`, `.envrc`; devenv ≥ 2.3, direnv + nix-direnv, einmal `direnv allow`), kein Sail/Docker. PHP 8.5 und Node 24 (wie Produktion, CI und the-tutor auf demselben VPS), pnpm, Composer, PostgreSQL 18 kommen aus devenv. Befehle in der direnv-Shell direkt: `php artisan …`, `composer …`, `pnpm …`; anderswo `direnv exec . <befehl>`. Claude Code bekommt die Umgebung über einen SessionStart-Hook (`.claude/settings.json`, gitignored).
- `.env` liest nur Laravel: devenv exportiert keine `DB_*`, `APP_*`, `MAIL_*` (sonst schlüge eine echte Umgebungsvariable das `DB_DATABASE=testing` aus `phpunit.xml`, und `RefreshDatabase` leerte `the_news`).
- Paketmanager fürs Frontend ist pnpm.
- Vor dem Commit: `composer test` (Pint, PHPStan, Pest, Vitest).
- Ausgehende HTTP-Requests auf benutzergesteuerte URLs immer über den zentralen `SafeHttpClient` (SSRF-Schutz). Dort nie die Guzzle-Option `stream` setzen: Der Stream-Handler verwirft das IP-Pinning per `CURLOPT_RESOLVE`, und `Http::fake()` verdeckt das in Tests.
- Service Worker: `resources/js/sw.ts` (Workbox, `vite-plugin-pwa` mit `injectManifest`), eigene `tsconfig.sw.json` mit WebWorker-Lib, darf nichts DOM-Abhängiges importieren (auch keine Wayfinder-Helfer). Registriert wird er nur im Production-Build; PWA und Offline daher immer mit `pnpm run build` testen, nicht mit dem Dev-Server. Schemaänderungen am Dexie-Store brauchen eine neue `version()` in `reader/db/schema.ts`. Manifest und Icons liefert der Worker cache-first: Bei Änderungen `STATIC_CACHE` hochzählen. `public/manifest.webmanifest` startet auf `/` (die Startseite legt der Router fest); `id` bleibt `/r/unread`, die frühere `start_url`, sonst gelten installierte Apps als andere App.
- Volltext (`app/Services/FullText`): Site-Configs aus `j0k3r/graby-site-config` (eigener Interpreter), sonst Readability. XPath der Site-Configs läuft auf dem klassischen `DOMDocument`: `Dom\XPath` findet in HTML5-Dokumenten keine Elemente ohne Namespace-Präfix. Nach der Umwandlung nach UTF-8 `<meta charset>` entfernen, sonst dekodiert libxml erneut.
- Suche: `websearch_to_tsquery('de_unaccent', …)` auf `entries.search_vector`; der deutsche Stemmer bildet „Muenchen“ und „München“ gleich ab. Gespeicherte Suchen sind vorberechnet (`saved_search_entries`, `SavedSearchMatcher`): bei neuen Einträgen, nach Volltext und bei geänderter Query. Wer Treffer ändert, muss die betroffenen `user_entries` anfassen (txid), damit der Offline-Sync es mitbekommt.
- Filter und Regeln (`app/Services/Rules`): `SubscriberProcessor` läuft beim Einspielen pro Abonnent (Duplikate → Filter → Regeln). Aktionen sind Klassen in `config/rules.php`; Filter dürfen nur Aktionen mit `allowedInFilters()`. Benachrichtigungen gehen gebündelt als `SendEntryNotifications` (Queue `notifications`, `afterCommit`), `entry_notifications` verhindert Doppelsendungen.
- Web Push sendet an Endpoint-URLs aus dem Browser, nicht über `SafeHttpClient`; deshalb nimmt `PushSubscriptionRequest` nur Hosts aus `thenews.push.allowed_hosts` an.
- Quellen (`app/Services/Feeds/Resolvers`): `SourceResolverChain` fragt YouTube, Mastodon und Bluesky (Reihenfolge wichtig, YouTube nutzt auch `/@handle`), sonst `FeedDiscoverer`. Davor gehen Suchbegriffe (`FeedSearch::isSearchTerm`: kein Wort mit `/?:@`, erstes Wort ohne `.`; was eine Adresse sein könnte, bleibt auf dem Server) an die öffentliche, undokumentierte Feedly-Suche (`FeedSearch`), abschaltbar pro Nutzer (`settings.feed_search`, dann `FeedSearchException::disabled()` ohne Request). Scraper-Feeds (`FeedType::Scraper`) speichern ihre Selektoren in `feeds.source_config`; die Konfiguration gehört zur Identität des Feeds (`Feed::hashFor`).
- Ablaufzeit (`EntryExpirer`, `entries:expire` alle 15 min): Ungelesenes wird nach Abo → Ordner → Nutzer (`settings.expire_hours`) gelesen; `0` heißt nie. Bezug ist die Ankunft beim Nutzer bzw. das letzte „ungelesen“; Favoriten, Später-lesen und Versteckte bleiben. Ordner mit `unread_indicator = dot` zählen im Reader nicht zum Gesamtzähler.
- KI (`app/Services/Ai`, Claude über `anthropic-ai/sdk`, nur mit `ANTHROPIC_API_KEY`): `EntryEnricher` ordnet Einträge aus Ordnern mit `ai_enabled` ein (`story_id`, `relevance` 0–3, `topic`, `ai_summary` an `user_entries`), `DigestGenerator` schreibt Lagebilder (`digests`, im Bootstrap). Genau **ein API-Aufruf pro Job**, damit der einzige Worker frei bleibt; Kosten in `ai_usages`, Monatsbudget pro Nutzer. Modellausgaben gelten als unzuverlässig: IDs gegen den gesendeten Batch prüfen, eine offene Story nur zusammen mit ihrem Label übernehmen (`EntryEnricher::confirmedStory`, Claude greift sonst gelegentlich zur Nachbar-ID), im Reader nur als Text ausgeben. In Tests bindet `tests/Pest.php` den `FakeLanguageModel`, der bei unerwartetem Aufruf scheitert (`Http::fake()` greift beim SDK nicht). Regeln mit KI-Feldern laufen für eingeordnete Ordner erst nach der Einordnung (`SubscriberProcessor::processRated`), „guarded“: Flags nur, wo der Nutzer sie noch nicht selbst geändert hat. „Mehr/Weniger davon“ im Reader (`user_entries.feedback` 1/−1, Mutation `entry.feedback`, nur bei eingeordneten Einträgen) geht als Beispiel in den User-Prompt der Einordnung (die letzten `thenews.ai.feedback_examples`, nur eingeordnete Einträge aus Ordnern, die noch `ai_enabled` haben); der System-Prompt erklärt sie nur, damit fremde Titel nicht in die System-Rolle geraten.
- „Mein Feed“ (`/r/mine`, Startseite; Scope `my_feed` in `EntryQuery::scope()`, Zähler `counts.my_feed`): ungelesene Einträge mit `relevance ≥ 2` aus Ordnern mit `ai_enabled` und `in_my_feed`; Unbewertete gehören nicht dazu. Die Schwelle steht doppelt (`EntryQuery::MY_FEED_MIN_RELEVANCE`, `reader/db/entries.ts`). Sein Lagebild ist ein Digest mit `folder_id = null` (`settings.ai.my_feed_digest`, `GenerateMyFeedDigestJob`), unabhängig von den Lagebildern der Ordner; bis zu 20 Punkte statt 10 (`DigestGenerator::MAX_ITEMS_MY_FEED`). Ist es fertig, meldet es `MyFeedDigestReady` per Web Push (`settings.ai.my_feed_digest_push`, an, sofern nicht abgeschaltet; nur aus dem Job, nicht bei `ai:digest --now`).
- Kino (`app/Services/Cinema`, `/r/cinema`, nur mit `THENEWS_CINEMA_URL`; das Kino steht nur in der `.env`, das Repo ist öffentlich, Fixtures anonymisiert): `movies` hält die Starts aus Wikidata, `cinema_films` und `screenings` das, was die Kino-Website sagt; zusammengeführt wird erst in `CinemaData`, damit keine Quelle die andere überschreibt. Als Start zählt der frühere Termin (`Movie::startsOn()`). `MovieMatcher` verbindet beide nur bei gleichem Titel **und** passender Regie, Startwoche oder Laufzeit; im Zweifel bleibt der Film allein stehen. Eine Seite ohne Vorstellungen gilt als Ausfall, der alte Stand bleibt. `/ticket` sperrt die robots.txt des Kinos: nur verlinken, nie abrufen. Plakate und Beschreibungen, die das Kino nicht hat, kommen von TMDB (`MoviePosters`, nur mit `TMDB_API_KEY`). Dessen Bedingungen: höchstens 6 Monate aufbewahren (`maintenance:prune`), Logo und Hinweis zeigen und die Daten **nie an Claude geben**. Der Reader hat den Bereich als einen Datenstand (Meta `cinema`), den er neu lädt, wenn sich `cinema.rev` im Bootstrap ändert; Merken ist die Mutation `movie.watch`. Pushes verschickt `CinemaNotifier` (`cinema:notify`), jeden genau einmal.
- Aufbewahrung: `entries:purge` (täglich) löscht `user_entries` nach Abo-, Nutzer- oder App-Aufbewahrung; Favoriten, Später-lesen und getaggte bleiben. Ein Delete-Trigger schreibt Tombstones, die der Sync als `deleted` liefert. `maintenance:prune` räumt Logs und Sync-Daten nach 30 Tagen auf; ältere Client-Cursor führen deshalb zu einem vollen Sync.
- Dexie-Schema: neue Felder an `StoredEntry` brauchen eine `version()`-Migration mit Defaults für alte Zeilen.
- Nie reaktive Vue-Objekte (Proxys) in Dexie schreiben: IndexedDB kann sie nicht klonen. Die Outbox und `navigation.persist()` speichern JSON-Kopien; Store-Änderungen laufen über `commit()` (lokale Änderung und Outbox in einer Transaktion).
- „Alle gelesen“ ohne Rückfrage, dafür rücknehmbar: Die Mutation liegt mit `notBefore` (`UNDO_MS`) in der Outbox, `flushOutbox` hält davor an, `withdraw()` nimmt sie zurück. Solange sie nicht gesendet ist, sind die Zähler des Servers zu hoch und werden nicht übernommen (`hasUnsentMarkRead`). Ein 422 kostet nur die ungültige Mutation, nicht den Stapel.
- Inhalte lädt der Sync in Reihenfolge der Wichtigkeit (`idsWithoutContent`: „Mein Feed“, Gemerktes, Rest, je neueste zuerst) und zeigt die Liste nach dem ersten Stapel. Bis dahin hat der lokale Bestand Lücken (`has_content = false`): `listLocal` hält mit `onMissing` davor an, die Liste geht am Server weiter. Antwortet er nicht (offline, Fehler, 5 s), folgt der lokale Rest mit Lücken; „Alle gelesen“ reicht dann nur bis zur Marke vor den unvollständigen Pulls (Meta `incomplete`). Auf dem Server geänderter Inhalt macht keine Lücke: Die alte Fassung bleibt lesbar (`stale`), bis die neue da ist.
- `Feed::delivery()` (`ok|failing|silent`, Schwellen in `thenews.fetch`) steuert den Hinweis im Reader auf Feeds, die nichts mehr liefern. `last_error` bleibt der Verwaltung vorbehalten.
- Zeitstempel für Last-Write-Wins nie als Carbon binden (Laravel schneidet auf `Y-m-d H:i:s` ohne Zeitzone), sondern über `App\Support\Postgres::timestamp()`.
- Frontend-Tests: Vitest über `pnpm run test` (`vp test`, Dateien `resources/js/**/*.test.ts`, IndexedDB per `fake-indexeddb`); läuft auch in `composer test`.
- Bild-URLs werden mit der Original-URL gespeichert und erst bei der Ausgabe (API-Resources) über `ImageProxy` auf `/img/{sig}/{url}` umgeschrieben. Die Proxy-Route liegt bewusst außerhalb der `web`-Gruppe (keine Session/Cookies, cachebar).
- Neue Übersetzungs-Keys (englisch) in `lang/de.json` eintragen; `tests/Feature/TranslationsTest.php` schlägt sonst fehl.
- Tests: Feature-Tests blockieren echte HTTP-Requests (`Http::preventStrayRequests`) und lösen jeden Host auf eine öffentliche IP auf (`Tests\Support\StaticHostResolver`). Fixtures liegen in `tests/Fixtures`; Inhalt per `fixtureBody('feeds/rss2.xml')` (Pests `fixture()` liefert nur den Pfad).

## Lokale Umgebung (devenv)

- `devenv up -d` startet `postgres`, `mailpit`, `app` (`artisan serve --no-reload`, 4 Worker), `queue` und `scheduler`; `vite` nur per `devenv processes start vite`. `devenv processes list|logs|restart|stop <name>`, `devenv down`.
- Nach Änderungen an der `.env`: `devenv processes restart app`; nach Code-Änderungen: `php artisan queue:restart` (der Worker beendet seinen Job und startet neu; `schedule:work` lädt den Code jede Minute frisch).
- Ports: App `3010` (alle Schnittstellen, für den Reverse Proxy), Vite `3011` (alle Schnittstellen), Postgres `54330`, Mailpit SMTP `1027` / UI `8027` (nur 127.0.0.1). `strict_ports`: Belegte Ports führen zum Fehler statt zum Ausweichen. 3000–3006, 5173, 8000, 8010, 8026, 54329 gehören anderen Projekten auf der VM.
- Datenbank: devenv-Task `news:db-roles` legt bei jedem `devenv up` die App-Rolle (`DB_USERNAME`, kein Superuser) und die Datenbanken `the_news` und `testing` an (idempotent, einzeln: `devenv tasks run news:db-roles`). `psql` in der Shell ist der Superuser (eigener OS-Nutzer) über den Socket.
- PHP-Prozesse laufen über das devenv-Skript `capped <MemoryMax> <CPUQuota> <befehl…>` in eigenen systemd-Scopes (VM ohne Swap, mit anderen Projekten geteilt).
- Hinter dem Reverse Proxy: `APP_URL` auf die https-Adresse, `TRUSTED_PROXIES` auf die Adresse des Proxys; Vite mit HMR über einen eigenen Proxy-Host in `THENEWS_VITE_URL`. In Produktion bleiben beide leer.

===

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.5. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `pnpm run build` or ask the user to run `pnpm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== inertia-laravel/core rules ===

# Inertia

- Inertia creates fully client-side rendered SPAs without modern SPA complexity, leveraging existing server-side patterns.
- Components live in `resources/js/pages` (unless specified in `vite.config.js`). Use `Inertia::render()` for server-side routing instead of Blade views.
- ALWAYS use `search-docs` tool for version-specific Inertia documentation and updated code examples.
- IMPORTANT: Activate `inertia-vue-development` when working with Inertia Vue client-side patterns.

# Inertia v3

- Use all Inertia features from v1, v2, and v3. Check the documentation before making changes to ensure the correct approach.
- New v3 features: standalone HTTP requests (`useHttp` hook), optimistic updates with automatic rollback, layout props (`useLayoutProps` hook), instant visits, simplified SSR via `@inertiajs/vite` plugin, custom exception handling for error pages.
- Carried over from v2: deferred props, infinite scroll, merging props, polling, prefetching, once props, flash data.
- When using deferred props, add an empty state with a pulsing or animated skeleton.
- Axios has been removed. Use the built-in XHR client with interceptors, or install Axios separately if needed.
- `Inertia::lazy()` / `LazyProp` has been removed. Use `Inertia::optional()` instead.
- Prop types (`Inertia::optional()`, `Inertia::defer()`, `Inertia::merge()`) work inside nested arrays with dot-notation paths.
- SSR works automatically in Vite dev mode with `@inertiajs/vite` - no separate Node.js server needed during development.
- Event renames: `invalid` is now `httpException`, `exception` is now `networkError`.
- `router.cancel()` replaced by `router.cancelAll()`.
- The `future` configuration namespace has been removed - all v2 future options are now always enabled.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== wayfinder/core rules ===

# Laravel Wayfinder

Use Wayfinder to generate TypeScript functions for Laravel routes. Import from `@/actions/` (controllers) or `@/routes/` (named routes).

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php artisan make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

=== inertia-vue/core rules ===

# Inertia + Vue

Vue components must have a single root element.
- IMPORTANT: Activate `inertia-vue-development` when working with Inertia Vue client-side patterns.

</laravel-boost-guidelines>
