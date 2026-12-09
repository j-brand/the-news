<?php

namespace App\Http\Resources;

use App\Services\Images\ImageProxy;
use Illuminate\Http\Request;

/**
 * A single entry including its (sanitized) content, images routed through the proxy,
 * and its podcast episode if it has one.
 */
class EntryDetailResource extends EntryResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $entry = $this->entry;

        return [
            ...parent::toArray($request),
            'content_html' => app(ImageProxy::class)->rewriteHtml($entry->full_html ?? $entry->content_html),
            'has_full_text' => $entry->full_html !== null,
            // Podcast episode for the player; streamed from its host, not proxied.
            'audio' => $entry->audio(),
        ];
    }
}
