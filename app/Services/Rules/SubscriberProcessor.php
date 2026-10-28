<?php

namespace App\Services\Rules;

use App\Jobs\SendEntryNotifications;
use App\Models\Entry;
use App\Models\Rule;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Per-subscriber processing of newly delivered entries: duplicate
 * detection, then filters, then rules. Runs inside the ingest transaction;
 * notifications are queued to run after the commit.
 */
class SubscriberProcessor
{
    public function __construct(
        private readonly DuplicateDetector $duplicates,
        private readonly RuleEngine $engine,
        private readonly OutcomePersister $persister,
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
                    $this->engine->run($userRules, EntryFacts::of($entry, $folderId), $outcome);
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
