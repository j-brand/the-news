<?php

namespace App\Http\Resources;

use App\Models\Digest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use stdClass;

/**
 * @mixin Digest
 */
class DigestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'folder_id' => $this->folder_id,
            'period_start' => $this->period_start->toIso8601ZuluString(),
            'created_at' => $this->created_at->toIso8601ZuluString(),
            'items' => array_map(fn (array $item): array => [
                ...$item,
                'sources' => $this->sources($item['entry_ids']),
            ], $this->items),
        ];
    }

    /**
     * Sources in the order Claude named them, as far as they still exist.
     *
     * @param  list<int>  $entryIds
     * @return list<array{entry_id: int, feed_id: int, title: string|null}>
     */
    private function sources(array $entryIds): array
    {
        $known = $this->resource->relationLoaded('sources') ? $this->resource->getRelation('sources') : null;

        if (! $known instanceof Collection) {
            return [];
        }

        $sources = [];

        foreach ($entryIds as $entryId) {
            $row = $known->get($entryId);

            if ($row instanceof stdClass) {
                $sources[] = ['entry_id' => (int) $row->entry_id, 'feed_id' => (int) $row->feed_id, 'title' => $row->title];
            }
        }

        return $sources;
    }
}
