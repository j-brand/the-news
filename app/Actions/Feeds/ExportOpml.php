<?php

namespace App\Actions\Feeds;

use App\Enums\FeedType;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Url;
use DOMDocument;
use DOMElement;

class ExportOpml
{
    public function handle(User $user): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $opml = $dom->appendChild($dom->createElement('opml'));
        $opml->setAttribute('version', '2.0');

        $head = $opml->appendChild($dom->createElement('head'));
        $head->appendChild($dom->createElement('title', 'The News'));
        $head->appendChild($dom->createElement('dateCreated', now()->toRfc2822String()));

        $body = $opml->appendChild($dom->createElement('body'));

        // Saved links are no real feed and cannot be exported as one.
        $subscriptions = $user->subscriptions()->with(['feed', 'folder'])
            ->whereRelation('feed', 'type', '!=', FeedType::Saved)
            ->get()
            ->sortBy(fn (Subscription $s) => mb_strtolower($s->displayTitle()));

        foreach ($subscriptions->whereNull('folder_id') as $subscription) {
            $body->appendChild($this->outline($dom, $subscription));
        }

        foreach ($user->folders()->orderBy('position')->orderBy('name')->get() as $folder) {
            $node = $body->appendChild($dom->createElement('outline'));
            $node->setAttribute('text', $folder->name);
            $node->setAttribute('title', $folder->name);

            foreach ($subscriptions->where('folder_id', $folder->id) as $subscription) {
                $node->appendChild($this->outline($dom, $subscription));
            }
        }

        return (string) $dom->saveXML();
    }

    private function outline(DOMDocument $dom, Subscription $subscription): DOMElement
    {
        $outline = $dom->createElement('outline');
        $outline->setAttribute('type', 'rss');
        $outline->setAttribute('text', $subscription->displayTitle());
        $outline->setAttribute('title', $subscription->displayTitle());
        $outline->setAttribute('xmlUrl', $subscription->feed->url);

        if ($subscription->feed->site_url !== null && Url::isHttp($subscription->feed->site_url)) {
            $outline->setAttribute('htmlUrl', $subscription->feed->site_url);
        }

        return $outline;
    }
}
