<?php

namespace App\Actions\Feeds;

use App\Models\Folder;
use App\Models\User;
use App\Support\Url;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;

class ImportOpml
{
    public function __construct(private readonly SubscribeToFeed $subscribe) {}

    /**
     * Import subscriptions from OPML. Nested outlines are flattened: a feed lands
     * in the folder named after its top-level parent outline.
     *
     * @return array{imported: int, skipped: int, folders: int}
     */
    public function handle(User $user, string $xml): array
    {
        $dom = new DOMDocument;

        if (! @$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new InvalidArgumentException(__('The file is not valid OPML.'));
        }

        $body = $dom->getElementsByTagName('body')->item(0);

        if ($body === null) {
            throw new InvalidArgumentException(__('The file is not valid OPML.'));
        }

        $stats = ['imported' => 0, 'skipped' => 0, 'folders' => 0];
        $this->walk($user, $body, null, $stats);

        return $stats;
    }

    /**
     * @param  array{imported: int, skipped: int, folders: int}  $stats
     */
    private function walk(User $user, DOMElement $parent, ?Folder $folder, array &$stats): void
    {
        foreach ($parent->childNodes as $node) {
            if (! $node instanceof DOMElement || $node->tagName !== 'outline') {
                continue;
            }

            $xmlUrl = trim($node->getAttribute('xmlUrl'));
            $title = trim($node->getAttribute('title') ?: $node->getAttribute('text'));

            if ($xmlUrl !== '') {
                if (Url::isHttp($xmlUrl)) {
                    $subscription = $this->subscribe->handle($user, $xmlUrl, $folder, $title ?: null);
                    $subscription->wasRecentlyCreated ? $stats['imported']++ : $stats['skipped']++;
                } else {
                    $stats['skipped']++;
                }

                continue;
            }

            // A category outline; only the top level becomes a folder.
            $target = $folder;
            if ($folder === null && $title !== '') {
                $target = Folder::query()->firstOrCreate(
                    ['user_id' => $user->id, 'name' => $title],
                    ['position' => $user->folders()->count()],
                );
                $stats['folders'] += $target->wasRecentlyCreated ? 1 : 0;
            }

            $this->walk($user, $node, $target, $stats);
        }
    }
}
