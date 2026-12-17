<?php

namespace App\Http\Resources;

use App\Models\UserEntry;
use App\Services\Images\ImageProxy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A list row: the global entry merged with the user's state. The id is the entry id.
 *
 * @mixin UserEntry
 */
class EntryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $entry = $this->entry;

        return [
            'id' => $this->entry_id,
            'feed_id' => $this->feed_id,
            // Fallback for entries whose feed the user no longer subscribes to.
            'feed_title' => $entry->feed->displayTitle(),
            'title' => $entry->title,
            'url' => $entry->url,
            'author' => $entry->author,
            'summary' => $entry->summary,
            'thumbnail_url' => app(ImageProxy::class)->urlOrNull($entry->thumbnail_url),
            'published_at' => $this->published_at->toIso8601ZuluString(),
            'is_read' => $this->is_read,
            'is_starred' => $this->is_starred,
            'is_read_later' => $this->is_read_later,
            'read_changed_at' => $this->read_changed_at?->toIso8601ZuluString('millisecond'),
            'content_rev' => $this->content_rev,
            'tag_ids' => $this->tagIds(),
            'story_id' => $this->story_id,
            'relevance' => $this->relevance,
            'topic' => $this->topic,
            'ai_summary' => $this->ai_summary,
            'feedback' => $this->feedback,
        ];
    }
}
