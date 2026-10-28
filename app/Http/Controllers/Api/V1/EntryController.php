<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\EntryBatchRequest;
use App\Http\Requests\Api\EntryIndexRequest;
use App\Http\Resources\EntryDetailResource;
use App\Http\Resources\EntryResource;
use App\Models\User;
use App\Models\UserEntry;
use App\Services\FullText\FullTextFetcher;
use App\Services\Reader\EntryQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class EntryController extends Controller
{
    public function __construct(private readonly EntryQuery $entries) {}

    /**
     * A page of a list (without content), plus the cursor of the next page and
     * the high-water mark for "mark all as read".
     */
    public function index(EntryIndexRequest $request): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();

        $highWaterMark = $this->entries->highWaterMark();
        $page = $this->entries->page(
            $this->entries->scope(
                $user,
                $request->view(),
                $request->integer('feed_id') ?: null,
                $request->integer('folder_id') ?: null,
                $request->integer('saved_search_id') ?: null,
                $request->integer('tag_id') ?: null,
            ),
            $request->oldestFirst(),
            $request->cursor(),
            $request->limit(),
        );

        return EntryResource::collection($page['entries'])->additional([
            'next_cursor' => $page['next_cursor'],
            'high_water_mark' => $highWaterMark,
        ]);
    }

    /**
     * A single entry with content. Entries never delivered to the user are a 404.
     */
    public function show(Request $request, int $entryId): EntryDetailResource
    {
        $userEntry = UserEntry::query()
            ->where('user_id', $request->user()?->id)
            ->where('entry_id', $entryId)
            ->withTagIds()
            ->with('entry.feed:id,title,url')
            ->firstOrFail();

        return new EntryDetailResource($userEntry);
    }

    /**
     * Content of several entries at once, for the offline store. Ids that were
     * never delivered to the user are left out.
     */
    public function batch(EntryBatchRequest $request): AnonymousResourceCollection
    {
        $userEntries = UserEntry::query()
            ->where('user_id', $request->user()?->id)
            ->whereIn('entry_id', $request->ids())
            ->withTagIds()
            ->with('entry.feed:id,title,url')
            ->get();

        return EntryDetailResource::collection($userEntries);
    }

    /**
     * Loads the full article on demand (synchronously; the reader shows a spinner).
     */
    public function fullText(Request $request, int $entryId, FullTextFetcher $fetcher): EntryDetailResource|JsonResponse
    {
        $userEntry = UserEntry::query()
            ->where('user_id', $request->user()?->id)
            ->where('entry_id', $entryId)
            ->withTagIds()
            ->with('entry.feed:id,title,url')
            ->firstOrFail();

        if (! $fetcher->fetch($userEntry->entry, interactive: true)) {
            return response()->json(['message' => __('The full text could not be loaded.')], 422);
        }

        return new EntryDetailResource($userEntry->refresh());
    }
}
