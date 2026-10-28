<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\FolderResource;
use App\Http\Resources\SubscriptionResource;
use App\Models\User;
use App\Services\Reader\UnreadCounter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Everything the reader needs on start: user settings, folders, subscriptions and counters.
 */
class BootstrapController extends Controller
{
    public function __invoke(Request $request, UnreadCounter $counter): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'user' => [
                'name' => $user->name,
                'timezone' => $user->timezone,
                'settings' => (object) $user->settings,
            ],
            'folders' => FolderResource::collection($user->folders()->orderBy('position')->orderBy('name')->get()),
            'subscriptions' => SubscriptionResource::collection(
                $user->subscriptions()->with('feed:id,title,url,site_url,icon_url,health')->get(),
            ),
            'counts' => $counter->counts($user),
            'server_time' => now()->toIso8601ZuluString('millisecond'),
        ]);
    }
}
