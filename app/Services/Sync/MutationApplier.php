<?php

namespace App\Services\Sync;

use App\Enums\EntryView;
use App\Jobs\FetchFullTextJob;
use App\Models\Entry;
use App\Models\Feed;
use App\Models\Movie;
use App\Models\Screening;
use App\Models\Tag;
use App\Models\User;
use App\Models\UserEntry;
use App\Services\Reader\EntryQuery;
use App\Support\Postgres;
use App\Support\Url;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Applies state changes sent by the reader. The format is the one the offline
 * outbox (phase 3) replays, so every mutation is:
 *
 * - idempotent: its UUID is recorded in `sync_mutations`, a replay is skipped;
 * - last-write-wins per field: it only applies when its (skew-corrected)
 *   client timestamp is newer than the field's `*_changed_at`.
 */
class MutationApplier
{
    /**
     * Client field name => [state column, last-write timestamp column].
     */
    public const array FIELDS = [
        'read' => ['is_read', 'read_changed_at'],
        'starred' => ['is_starred', 'starred_changed_at'],
        'read_later' => ['is_read_later', 'read_later_changed_at'],
    ];

    public function __construct(private readonly EntryQuery $entries) {}

    /**
     * @param  list<array{id: string, type: 'entry.set'|'entries.mark_read'|'entry.tag'|'entry.untag'|'entry.feedback'|'link.save'|'movie.watch', client_ts: string, entry_id?: int, movie_id?: int, field?: string, value?: bool, feedback?: int|null, tag?: string, tag_id?: int, url?: string, title?: string|null, scope?: array{view: string, feed_id?: int|null, folder_id?: int|null, saved_search_id?: int|null, tag_id?: int|null}, max_id?: int, older_than_days?: int|null}>  $mutations
     * @return array{applied: list<string>, skipped: list<string>}
     */
    public function apply(User $user, CarbonImmutable $clientNow, array $mutations): array
    {
        $serverNow = CarbonImmutable::now();
        // Offset of the client's clock; client timestamps are shifted onto server time.
        $skewMs = $clientNow->diffInMilliseconds($serverNow, false);

        return DB::transaction(function () use ($user, $mutations, $serverNow, $skewMs) {
            $applied = [];
            $skipped = [];

            foreach ($mutations as $mutation) {
                $isNew = DB::table('sync_mutations')->insertOrIgnore([
                    'id' => $mutation['id'],
                    'user_id' => $user->id,
                ]) > 0;

                if (! $isNew) {
                    $skipped[] = $mutation['id'];

                    continue;
                }

                $at = CarbonImmutable::parse($mutation['client_ts'])->addMilliseconds((int) $skewMs);
                $at = $at->greaterThan($serverNow) ? $serverNow : $at;

                match ($mutation['type']) {
                    'entry.set' => $this->setField($user, $mutation, $at),
                    'entries.mark_read' => $this->markRead($user, $mutation, $at),
                    'entry.tag' => $this->tag($user, $mutation),
                    'entry.untag' => $this->untag($user, $mutation),
                    'entry.feedback' => $this->setFeedback($user, $mutation, $at),
                    'link.save' => $this->saveLink($user, $mutation, $at),
                    'movie.watch' => $this->watchMovie($user, $mutation, $at),
                };

                $applied[] = $mutation['id'];
            }

            return ['applied' => $applied, 'skipped' => $skipped];
        });
    }

    /**
     * @param  array{entry_id?: int, field?: string, value?: bool}  $mutation
     */
    private function setField(User $user, array $mutation, CarbonImmutable $at): void
    {
        [$column, $changedAt] = self::FIELDS[$mutation['field'] ?? ''];

        $query = UserEntry::query()
            ->where('user_id', $user->id)
            ->where('entry_id', $mutation['entry_id'] ?? 0);

        $value = (bool) ($mutation['value'] ?? false);
        $changed = $this->newerThan($query, $changedAt, $at)
            ->update([$column => $value, $changedAt => Postgres::timestamp($at)]);

        // Read later means readable offline: fetch the full article.
        if ($changed > 0 && $value && $column === 'is_read_later') {
            FetchFullTextJob::queueMissing([(int) ($mutation['entry_id'] ?? 0)]);
        }
    }

    /**
     * "More / less like this" for Claude's rating of new articles (EntryEnricher);
     * null takes it back. Last write wins, like the flags.
     *
     * @param  array{entry_id?: int, feedback?: int|null}  $mutation
     */
    private function setFeedback(User $user, array $mutation, CarbonImmutable $at): void
    {
        $query = UserEntry::query()
            ->where('user_id', $user->id)
            ->where('entry_id', $mutation['entry_id'] ?? 0);

        $this->newerThan($query, 'feedback_changed_at', $at)
            ->update(['feedback' => $mutation['feedback'] ?? null, 'feedback_changed_at' => Postgres::timestamp($at)]);
    }

    /**
     * Marks a list as read, limited to rows delivered up to the client's
     * high-water mark. A folder or saved search that no longer exists makes it a no-op.
     *
     * @param  array{scope?: array{view: string, feed_id?: int|null, folder_id?: int|null, saved_search_id?: int|null, tag_id?: int|null, my_feed?: bool|null}, max_id?: int, older_than_days?: int|null}  $mutation
     */
    private function markRead(User $user, array $mutation, CarbonImmutable $at): void
    {
        $scope = $mutation['scope'] ?? ['view' => EntryView::All->value];

        try {
            $query = $this->entries->scope(
                $user,
                EntryView::from($scope['view']),
                $scope['feed_id'] ?? null,
                $scope['folder_id'] ?? null,
                $scope['saved_search_id'] ?? null,
                $scope['tag_id'] ?? null,
                (bool) ($scope['my_feed'] ?? false),
            );
        } catch (ModelNotFoundException) {
            return;
        }

        $query->where('is_read', false)->where('user_entries.id', '<=', $mutation['max_id'] ?? 0);

        if (($days = $mutation['older_than_days'] ?? null) !== null) {
            $query->where('user_entries.published_at', '<', $at->subDays($days));
        }

        $this->newerThan($query, 'read_changed_at', $at)
            ->update(['is_read' => true, 'read_changed_at' => Postgres::timestamp($at)]);
    }

    /**
     * Adds a tag by name (created when new). Only for entries the user has.
     *
     * @param  array{entry_id?: int, tag?: string}  $mutation
     */
    private function tag(User $user, array $mutation): void
    {
        $entryId = $mutation['entry_id'] ?? 0;
        $name = Str::limit(trim($mutation['tag'] ?? ''), 50, '');

        if ($name === '' || ! UserEntry::query()->where('user_id', $user->id)->where('entry_id', $entryId)->exists()) {
            return;
        }

        $tag = Tag::query()->firstOrCreate(['user_id' => $user->id, 'name' => $name]);
        DB::table('entry_tag')->insertOrIgnore([
            'tag_id' => $tag->id,
            'entry_id' => $entryId,
            'user_id' => $user->id,
            'source' => 'manual',
        ]);
        $this->touch($user, $entryId);
    }

    /**
     * By id, or by name for a tag the client created offline (it never learned the id).
     *
     * @param  array{entry_id?: int, tag_id?: int, tag?: string}  $mutation
     */
    private function untag(User $user, array $mutation): void
    {
        $entryId = $mutation['entry_id'] ?? 0;
        $tagId = $mutation['tag_id'] ?? Tag::query()
            ->where('user_id', $user->id)
            ->where('name', trim($mutation['tag'] ?? ''))
            ->value('id');

        if ($tagId === null) {
            return;
        }

        DB::table('entry_tag')
            ->where('user_id', $user->id)
            ->where('entry_id', $entryId)
            ->where('tag_id', $tagId)
            ->delete();
        $this->touch($user, $entryId);
    }

    /**
     * "Read later" for any link (e.g. shared from another app): an entry in
     * the user's "saved links" feed, completed by the full-text job.
     *
     * @param  array{url?: string, title?: string|null}  $mutation
     */
    private function saveLink(User $user, array $mutation, CarbonImmutable $at): void
    {
        $url = trim($mutation['url'] ?? '');

        if (! Url::isHttp($url)) {
            return;
        }

        $feed = Feed::savedLinksOf($user);

        $title = trim((string) ($mutation['title'] ?? ''));
        $entry = Entry::query()->firstOrCreate(
            ['feed_id' => $feed->id, 'guid_hash' => hash('sha256', $url)],
            [
                'guid' => $url,
                'url' => $url,
                'url_hash' => hash('sha256', Url::normalize($url)),
                // Replaced by the page title once the full text is in.
                'title' => $title !== '' ? Str::limit($title, 300, '') : $url,
                'published_at' => $at,
                'content_hash' => hash('sha256', $url),
            ],
        );

        $userEntry = UserEntry::query()->firstOrNew(['user_id' => $user->id, 'entry_id' => $entry->id]);
        $userEntry->fill([
            'feed_id' => $feed->id,
            'published_at' => $userEntry->published_at ?? $entry->published_at,
            'is_read_later' => true,
            'read_later_changed_at' => Postgres::timestamp($at),
        ])->save();

        FetchFullTextJob::queueMissing([$entry->id]);
    }

    /**
     * Puts a film on the user's list or takes it off. Last write wins; a film
     * that no longer exists makes it a no-op.
     *
     * @param  array{movie_id?: int, value?: bool}  $mutation
     */
    private function watchMovie(User $user, array $mutation, CarbonImmutable $at): void
    {
        $movieId = $mutation['movie_id'] ?? 0;

        if (! Movie::query()->whereKey($movieId)->exists()) {
            return;
        }

        // Times that are already known are no news.
        $hasShowtimes = Screening::query()
            ->where('starts_at', '>', now())
            ->whereHas('cinemaFilm', fn (Builder $film) => $film->where('movie_id', $movieId))
            ->exists();
        $state = [
            'is_watched' => (bool) ($mutation['value'] ?? false),
            'changed_at' => Postgres::timestamp($at),
            'showtimes_notified_at' => $hasShowtimes ? Postgres::timestamp($at) : null,
            'release_notified_at' => null,
        ];

        $isNew = DB::table('movie_watches')->insertOrIgnore(['user_id' => $user->id, 'movie_id' => $movieId, ...$state]) > 0;

        if (! $isNew) {
            DB::table('movie_watches')
                ->where('user_id', $user->id)
                ->where('movie_id', $movieId)
                ->where('changed_at', '<', Postgres::timestamp($at))
                ->update($state);
        }
    }

    /**
     * A no-op update moves the row's txid, so other devices sync the new tags.
     */
    private function touch(User $user, int $entryId): void
    {
        UserEntry::query()
            ->where('user_id', $user->id)
            ->where('entry_id', $entryId)
            ->update(['content_rev' => DB::raw('content_rev')]);
    }

    /**
     * @param  Builder<UserEntry>  $query
     * @return Builder<UserEntry>
     */
    private function newerThan(Builder $query, string $changedAt, CarbonImmutable $at): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull($changedAt)->orWhere($changedAt, '<', Postgres::timestamp($at)));
    }
}
