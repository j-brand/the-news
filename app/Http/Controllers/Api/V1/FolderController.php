<?php

namespace App\Http\Controllers\Api\V1;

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
}
