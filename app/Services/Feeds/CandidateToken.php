<?php

namespace App\Services\Feeds;

use App\Models\User;
use App\Services\Feeds\Discovery\DiscoveredFeed;

/**
 * Discovery results travel through the client as signed tokens, so a
 * subscribe request can only use a candidate the server itself found (no
 * injected scraper selectors, types or configs).
 */
class CandidateToken
{
    public function issue(DiscoveredFeed $feed, User $user): string
    {
        $payload = rtrim(strtr(base64_encode((string) json_encode($feed->toArray())), '+/', '-_'), '=');

        return $payload.'.'.$this->sign($payload, $user);
    }

    public function verify(string $token, User $user): ?DiscoveredFeed
    {
        [$payload, $signature] = array_pad(explode('.', $token, 2), 2, '');

        if ($payload === '' || ! hash_equals($this->sign($payload, $user), $signature)) {
            return null;
        }

        $data = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);

        return is_array($data) && is_string($data['url'] ?? null) ? DiscoveredFeed::fromArray($data) : null;
    }

    private function sign(string $payload, User $user): string
    {
        return hash_hmac('sha256', "feed-candidate|{$user->id}|{$payload}", (string) config('app.key'));
    }
}
