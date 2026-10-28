<?php

namespace App\Jobs;

use App\Models\Feed;
use App\Services\Http\HttpFetchException;
use App\Services\Http\SafeHttpClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * Asks a feed's WebSub hub to push updates (or to stop). The hub then
 * verifies the request with a GET to our callback (WebSubCallbackController).
 */
class WebSubSubscribeJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [300];

    /**
     * @param  'subscribe'|'unsubscribe'  $mode
     */
    public function __construct(
        public readonly int $feedId,
        public readonly string $mode = 'subscribe',
    ) {}

    public function uniqueId(): string
    {
        return "{$this->feedId}:{$this->mode}";
    }

    public function handle(SafeHttpClient $http): void
    {
        $feed = Feed::find($this->feedId);

        if ($feed === null || $feed->websub_hub === null || $feed->websub_topic === null) {
            return;
        }

        // Set before the request: some hubs verify while it is still running.
        $feed->forceFill([
            'websub_state' => $this->mode === 'subscribe' ? 'pending' : 'ending',
            'websub_secret' => $this->mode === 'subscribe' ? ($feed->websub_secret ?? Str::random(40)) : $feed->websub_secret,
        ])->save();

        try {
            $result = $http->post($feed->websub_hub, array_filter([
                'hub.mode' => $this->mode,
                'hub.topic' => $feed->websub_topic,
                'hub.callback' => route('websub.callback', ['feed' => $feed->id, 'token' => $feed->websubToken()]),
                'hub.secret' => $this->mode === 'subscribe' ? $feed->websub_secret : null,
                'hub.lease_seconds' => $this->mode === 'subscribe' ? (string) config('thenews.websub.lease_seconds') : null,
            ], fn (?string $value) => $value !== null));
        } catch (HttpFetchException) {
            $result = null;
        }

        // 202 Accepted: the hub verifies asynchronously; everything else means no push.
        $feed->refresh();

        if ($this->mode === 'unsubscribe') {
            $feed->forceFill(['websub_state' => null, 'websub_expires_at' => null])->save();
        } elseif ($result === null || ! $result->successful()) {
            $feed->forceFill(['websub_state' => 'denied'])->save();
        }
    }
}
