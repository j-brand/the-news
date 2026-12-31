<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Feeds\SubscribeToFeed;
use App\Http\Controllers\Controller;
use App\Http\Resources\SubscriptionResource;
use App\Models\User;
use App\Services\Feeds\CandidateToken;
use App\Services\Feeds\Discovery\DiscoveredFeed;
use App\Services\Feeds\Discovery\FeedSearch;
use App\Services\Feeds\Discovery\FeedSearchException;
use App\Services\Feeds\Resolvers\SourceResolverChain;
use App\Services\Http\HttpFetchException;
use App\Services\Images\ImageProxy;
use App\Support\ExpiryOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Managing subscriptions from the reader (the admin offers the same).
 */
class SubscriptionController extends Controller
{
    public function __construct(private readonly CandidateToken $tokens) {}

    /**
     * Feed candidates for a pasted address (YouTube, Mastodon, Bluesky or any
     * site) or for a search term (feed search, if the user allows it).
     */
    public function discover(Request $request, SourceResolverChain $resolvers, ImageProxy $images): JsonResponse
    {
        $input = (string) $request->validate(['input' => ['required', 'string', 'max:2000']])['input'];
        $user = $this->user($request);

        try {
            $found = $resolvers->resolve($input, $user->feedSearchEnabled());
        } catch (FeedSearchException $e) {
            if (! $e->disabled) {
                report($e);
            }

            return response()->json(['message' => $e->userMessage()], 422);
        } catch (HttpFetchException) {
            return response()->json(['message' => __('The address could not be loaded.')], 422);
        }

        return response()->json([
            'data' => array_map(fn (DiscoveredFeed $feed) => [
                'title' => $feed->title,
                'url' => $feed->url,
                'type' => $feed->type->value,
                'token' => $this->tokens->issue($feed, $user),
                'description' => $feed->description,
                'website' => $feed->website,
                'subscribers' => $feed->subscribers,
                'icon' => $images->urlOrNull($feed->iconUrl),
            ], $found),
            'meta' => ['search' => FeedSearch::isSearchTerm($input)],
        ]);
    }

    public function store(Request $request, SubscribeToFeed $subscribe): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'candidate' => ['required', 'string', 'max:8000'],
            'folder_id' => ['nullable', 'integer', Rule::exists('folders', 'id')->where('user_id', $user->id)],
            'title' => ['nullable', 'string', 'max:250'],
        ]);

        $candidate = $this->tokens->verify($data['candidate'], $user);
        abort_if($candidate === null, 422, __('Please search for the feed again.'));

        $subscription = $subscribe->handle(
            $user,
            $candidate->url,
            filled($data['folder_id'] ?? null) ? $user->folders()->whereKey((int) $data['folder_id'])->first() : null,
            $candidate->title,
            $candidate->type,
            $candidate->sourceConfig,
        );

        if (filled($data['title'] ?? null)) {
            $subscription->update(['title_override' => $data['title']]);
        }

        return (new SubscriptionResource($subscription->load('feed')))
            ->additional(['created' => $subscription->wasRecentlyCreated])
            ->response()
            ->setStatusCode($subscription->wasRecentlyCreated ? 201 : 200);
    }

    public function update(Request $request, int $subscriptionId): SubscriptionResource
    {
        $user = $this->user($request);
        $subscription = $user->subscriptions()->findOrFail($subscriptionId);
        $data = $request->validate([
            'title_override' => ['sometimes', 'nullable', 'string', 'max:250'],
            'folder_id' => ['sometimes', 'nullable', 'integer', Rule::exists('folders', 'id')->where('user_id', $user->id)],
            'expire_hours' => ['sometimes', 'nullable', 'integer', Rule::in(ExpiryOptions::allowed())],
        ]);

        $subscription->update($data);

        return new SubscriptionResource($subscription->load('feed'));
    }

    public function destroy(Request $request, int $subscriptionId): Response
    {
        $this->user($request)->subscriptions()->findOrFail($subscriptionId)->delete();

        return response()->noContent();
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
