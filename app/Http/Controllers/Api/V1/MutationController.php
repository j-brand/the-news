<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\MutationRequest;
use App\Models\User;
use App\Services\Reader\UnreadCounter;
use App\Services\Sync\MutationApplier;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

/**
 * Applies a batch of reader mutations and returns fresh counters.
 */
class MutationController extends Controller
{
    public function __invoke(MutationRequest $request, MutationApplier $applier, UnreadCounter $counter): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        // Queued on a shared device by someone else: refuse instead of applying it to this account.
        if ($request->filled('user_id') && $request->integer('user_id') !== $user->id) {
            return response()->json(['error' => 'user_mismatch'], 409);
        }

        /** @var list<array{id: string, type: 'entry.set'|'entries.mark_read'|'entry.tag'|'entry.untag'|'link.save', client_ts: string, entry_id?: int, field?: string, value?: bool, tag?: string, tag_id?: int, url?: string, title?: string|null, scope?: array{view: string, feed_id?: int|null, folder_id?: int|null, saved_search_id?: int|null, tag_id?: int|null}, max_id?: int, older_than_days?: int|null}> $mutations */
        $mutations = $request->validated('mutations');

        $result = $applier->apply($user, CarbonImmutable::parse($request->string('client_now')->toString()), $mutations);

        return response()->json([
            ...$result,
            'counts' => $counter->counts($user),
        ]);
    }
}
