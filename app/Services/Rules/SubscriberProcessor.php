<?php

namespace App\Services\Rules;

use App\Jobs\SendEntryNotifications;
use App\Models\Entry;
use App\Models\Folder;
use App\Models\Rule;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserEntry;
use App\Services\Ai\LanguageModel;
use Illuminate\Support\Collection;

/**
 * Per-subscriber processing of newly delivered entries: duplicate
 * detection, then filters, then rules. Runs inside the ingest transaction;
 * notifications are queued to run after the commit.
 *
 * Rules on Claude's rating (relevance, topic) are skipped at delivery for
 * entries Claude will rate (folder with AI on) and run in processRated()
 * afterwards. For all other entries they run at delivery, where the AI
 * conditions simply do not match.
 */
class SubscriberProcessor
{
    public function __construct(
        private readonly DuplicateDetector $duplicates,
        private readonly RuleEngine $engine,
        private readonly OutcomePersister $persister,
        private readonly LanguageModel $model,
    ) {}

    /**
     * @param  list<Entry>  $entries  new entries, oldest first
     * @param  Collection<int, int>  $userIds
     * @param  bool  $notify  false for backfilled (old) entries
     */
    public function process(array $entries, Collection $userIds, bool $notify = true): void
    {
        if ($entries === [] || $userIds->isEmpty()) {
            return;
        }

        $users = User::query()->whereIn('id', $userIds)->get(['id', 'settings']);
        $rules = Rule::query()
            ->whereIn('user_id', $userIds)
            ->where('enabled', true)
            ->orderByRaw("kind = 'filter' DESC")
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->groupBy('user_id');
        $folders = Subscription::query()
            ->whereIn('user_id', $userIds)
            ->whereIn('feed_id', array_unique(array_map(fn (Entry $e) => $e->feed_id, $entries)))
            ->get(['user_id', 'feed_id', 'folder_id'])
            ->mapWithKeys(fn (Subscription $s) => ["{$s->user_id}:{$s->feed_id}" => $s->folder_id]);
        $ratedFolders = $this->model->available()
            ? Folder::query()->whereIn('user_id', $userIds)->where('ai_enabled', true)->pluck('id')->flip()
            : collect();

        foreach ($users as $user) {
            $settings = $user->duplicateSettings();
            $duplicates = $this->duplicates->find($user->id, $entries, $settings);
            /** @var Collection<int, Rule> $userRules */
            $userRules = $rules->get($user->id, collect());
            $outcomes = [];

            foreach ($entries as $entry) {
                $outcome = new RuleOutcome;

                if (isset($duplicates[$entry->id])) {
                    $outcome->markDuplicateOf($duplicates[$entry->id], $settings['action']);
                }

                if ($userRules->isNotEmpty()) {
                    $folderId = $folders->get("{$user->id}:{$entry->feed_id}");
                    $willBeRated = $folderId !== null && $ratedFolders->has($folderId);
                    $this->engine->run(
                        $willBeRated ? $userRules->reject(fn (Rule $rule) => $rule->usesAiFields())->values() : $userRules,
                        EntryFacts::of($entry, $folderId),
                        $outcome,
                    );
                }

                if (! $outcome->isEmpty()) {
                    $outcomes[$entry->id] = $outcome;
                }
            }

            $this->persister->persist($user->id, $outcomes);

            if ($notify) {
                $this->queueNotifications($user->id, $outcomes);
            }
        }
    }

    /**
     * Runs the rules on Claude's rating for freshly rated rows of one user.
     * The whole ordered list is evaluated so "stop processing" of an earlier
     * rule still holds, but only rules using AI fields take effect (the
     * others already did at delivery). Flags are written guarded; call it in
     * the transaction that stored the rating, so tag changes ride on its txid.
     *
     * @param  Collection<int, UserEntry>  $rows  rated rows (with relevance and topic set)
     */
    public function processRated(int $userId, Collection $rows): void
    {
        $rules = Rule::query()
            ->where('user_id', $userId)
            ->where('enabled', true)
            ->orderByRaw("kind = 'filter' DESC")
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty() || ! $rules->contains(fn (Rule $rule) => $rule->usesAiFields())) {
            return;
        }

        $folders = Subscription::query()->where('user_id', $userId)->pluck('folder_id', 'feed_id');
        // Only what the conditions read, in one query (the rows may come without content).
        $entries = Entry::query()
            ->whereKey($rows->pluck('entry_id'))
            ->get(['id', 'feed_id', 'title', 'author', 'url', 'content_plain', 'full_plain'])
            ->keyBy('id');
        $outcomes = [];

        foreach ($rows as $row) {
            $entry = $entries->get($row->entry_id);

            if ($entry === null) {
                continue;
            }

            $outcome = new RuleOutcome;
            $this->engine->run(
                $rules,
                EntryFacts::of($entry, $folders->get($row->feed_id), $row),
                $outcome,
                fn (Rule $rule) => $rule->usesAiFields(),
            );

            if (! $outcome->isEmpty()) {
                $outcomes[$row->entry_id] = $outcome;
            }
        }

        $this->persister->persist($userId, $outcomes, guarded: true);

        // Read in the meantime, hidden or a duplicate: no message any more.
        $current = UserEntry::query()
            ->where('user_id', $userId)
            ->whereIn('entry_id', array_keys($outcomes))
            ->where('is_read', false)
            ->where('is_hidden', false)
            ->whereNull('duplicate_of_entry_id')
            ->pluck('entry_id')
            ->flip();

        $this->queueNotifications($userId, array_filter(
            $outcomes,
            fn (int $entryId) => $current->has($entryId),
            ARRAY_FILTER_USE_KEY,
        ));
    }

    /**
     * One job per channel, so several matches of one fetch become one message.
     *
     * @param  array<int, RuleOutcome>  $outcomes
     */
    private function queueNotifications(int $userId, array $outcomes): void
    {
        $byChannel = [];

        foreach ($outcomes as $entryId => $outcome) {
            if ($outcome->hidden || $outcome->duplicateOf !== null) {
                continue;
            }

            foreach (array_unique($outcome->notify) as $channel) {
                $byChannel[$channel][] = $entryId;
            }
        }

        foreach ($byChannel as $channel => $entryIds) {
            SendEntryNotifications::dispatch($userId, $channel, $entryIds)->afterCommit();
        }
    }
}
