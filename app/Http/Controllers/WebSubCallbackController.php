<?php

namespace App\Http\Controllers;

use App\Jobs\FetchFeedJob;
use App\Models\Feed;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * WebSub callback, called by hubs (outside the `web` group: no session, no
 * CSRF; the feed's path token authorizes). GET verifies a (un)subscription,
 * POST announces new content: we only schedule a normal fetch and never
 * trust what the hub sends.
 */
class WebSubCallbackController extends Controller
{
    private const int MAX_NOTIFICATION_BYTES = 5 * 1024 * 1024;

    public function verify(Request $request, int $feed, string $token): Response
    {
        $model = $this->feed($feed, $token);
        $params = self::hubParams($request);
        $mode = $params['hub.mode'] ?? '';

        if ($mode === 'denied') {
            $model->forceFill(['websub_state' => 'denied'])->save();

            return response('', 200);
        }

        $expected = match ($mode) {
            'subscribe' => in_array($model->websub_state, ['pending', 'active'], true),
            'unsubscribe' => in_array($model->websub_state, ['ending', null], true),
            default => false,
        };

        abort_unless($expected && ($params['hub.topic'] ?? null) === $model->websub_topic, 404);

        $lease = (int) ($params['hub.lease_seconds'] ?? config('thenews.websub.lease_seconds'));
        $model->forceFill($mode === 'subscribe'
            ? ['websub_state' => 'active', 'websub_expires_at' => now()->addSeconds(max(60, $lease))]
            : ['websub_state' => null, 'websub_expires_at' => null])->save();

        return response($params['hub.challenge'] ?? '', 200, ['Content-Type' => 'text/plain']);
    }

    public function notify(Request $request, int $feed, string $token): Response
    {
        $model = $this->feed($feed, $token);
        $body = $request->getContent();

        abort_if(strlen($body) > self::MAX_NOTIFICATION_BYTES, 413);

        if (! $this->signatureValid((string) $request->header('X-Hub-Signature'), $body, $model->websub_secret)) {
            abort(403);
        }

        $model->forceFill(['next_check_at' => now()])->save();
        FetchFeedJob::dispatch($model->id);

        return response('', 202);
    }

    private function feed(int $id, string $token): Feed
    {
        $feed = Feed::query()->findOrFail($id);

        abort_unless(hash_equals($feed->websubToken(), $token), 404);

        return $feed;
    }

    /** `sha256=<hex>` (or sha1/sha384/sha512) HMAC of the body with our secret. */
    private function signatureValid(string $header, string $body, ?string $secret): bool
    {
        if ($secret === null || preg_match('/^(sha1|sha256|sha384|sha512)=([0-9a-f]+)$/i', $header, $m) !== 1) {
            return false;
        }

        return hash_equals(hash_hmac(strtolower($m[1]), $body, $secret), strtolower($m[2]));
    }

    /**
     * Query parameters with their real names: PHP turns "hub.mode" into "hub_mode".
     *
     * @return array<string, string>
     */
    private static function hubParams(Request $request): array
    {
        $params = [];

        foreach (explode('&', $request->server->getString('QUERY_STRING')) as $pair) {
            if ($pair !== '') {
                [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
                $params[urldecode($key)] = urldecode($value);
            }
        }

        return $params;
    }
}
