<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UnreadIndicator;
use App\Http\Controllers\Controller;
use App\Http\Resources\FolderResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FolderController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('folders')->where('user_id', $user->id)],
        ]);

        $folder = $user->folders()->create([
            'name' => $data['name'],
            'position' => (int) $user->folders()->max('position') + 1,
        ]);

        return (new FolderResource($folder))->response()->setStatusCode(201);
    }

    /**
     * Reader-side folder options; renaming stays in the admin panel.
     */
    public function update(Request $request, int $folderId): FolderResource
    {
        /** @var User $user */
        $user = $request->user();
        $folder = $user->folders()->findOrFail($folderId);
        $data = $request->validate([
            'unread_indicator' => ['required', Rule::enum(UnreadIndicator::class)],
        ]);

        $folder->update($data);

        return new FolderResource($folder);
    }
}
