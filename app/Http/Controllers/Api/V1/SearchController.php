<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SearchRequest;
use App\Http\Resources\EntryResource;
use App\Models\User;
use App\Services\Search\EntrySearch;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Full-text search (online only), ranked by relevance.
 */
class SearchController extends Controller
{
    private const int PER_PAGE = 50;

    public function __invoke(SearchRequest $request, EntrySearch $search): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();

        $result = $search->search(
            $user,
            $request->string('q')->toString(),
            $request->integer('page', 1),
            self::PER_PAGE,
            $request->filters(),
        );

        return EntryResource::collection($result['entries'])->additional(['next_page' => $result['next_page']]);
    }
}
