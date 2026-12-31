<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Cinema\CinemaData;
use App\Services\Cinema\CinemaSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Releases, programme and the user's list, complete for offline use.
 */
class CinemaController extends Controller
{
    public function __invoke(Request $request, CinemaSettings $cinema, CinemaData $data): JsonResponse
    {
        abort_unless($cinema->enabled(), 404);

        /** @var User $user */
        $user = $request->user();

        return response()->json($data->for($user));
    }
}
