<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SavedSearchStoreRequest;
use App\Http\Resources\SavedSearchResource;
use App\Models\User;

/**
 * Saves a search from the reader as a virtual feed (editing happens in the admin).
 */
class SavedSearchController extends Controller
{
    public function store(SavedSearchStoreRequest $request): SavedSearchResource
    {
        /** @var User $user */
        $user = $request->user();

        $search = $user->savedSearches()->create([
            ...$request->validated(),
            'position' => (int) $user->savedSearches()->max('position') + 1,
        ]);

        return new SavedSearchResource($search);
    }
}
