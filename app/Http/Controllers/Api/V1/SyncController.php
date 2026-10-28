<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SyncRequest;
use App\Models\User;
use App\Services\Reader\BootstrapData;
use App\Services\Sync\PullService;
use Illuminate\Http\JsonResponse;

/**
 * Entry states changed since the client's cursor, page by page. The last page
 * also carries the navigation data (folders, subscriptions, counters).
 */
class SyncController extends Controller
{
    public function __invoke(SyncRequest $request, PullService $pull, BootstrapData $bootstrap): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $result = $pull->page($user, $request->since(), $request->syncPage());

        if ($result['next_page'] === null) {
            $result['bootstrap'] = $bootstrap->for($user);

            if ($request->since() !== null) {
                $result['deleted'] = $pull->deletedSince($user, $request->since());
            }
        }

        return response()->json($result);
    }
}
