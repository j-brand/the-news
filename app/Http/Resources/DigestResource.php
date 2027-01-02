<?php

namespace App\Http\Resources;

use App\Models\Digest;
use App\Services\Images\ImageProxy;
use App\Support\Url;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use stdClass;

/**
 * @mixin Digest
 */
class DigestResource extends JsonResource
{
    /** Pictures sent per point: the first one is shown, the others stand in when it does not load. */
    private const int MAX_IMAGES = 3;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $images = $this->images();

        return [
            'id' => $this->id,
            'folder_id' => $this->folder_id,
            'period_start' => $this->period_start->toIso8601ZuluString(),
            'created_at' => $this->created_at->toIso8601ZuluString(),
            'items' => array_map(fn (array $item, array $urls): array => [
                ...$item,
                'sources' => $this->sources($item['entry_ids']),
                'images' => $urls,
            ], $this->items, $images),
        ];
    }

    /**
     * Pictures of each point's articles, in the order Claude named them. A
     * picture that already stands above an earlier point is not repeated.
     *
     * @return list<list<string>>
     */
    private function images(): array
    {
        $proxy = app(ImageProxy::class);
        $shown = [];
        $images = [];

        foreach ($this->items as $item) {
            $urls = collect($this->sourceRows($item['entry_ids']))
                ->pluck('thumbnail_url')
                ->filter(fn (?string $url): bool => $url !== null && Url::isHttp($url))
                ->unique()
                ->diff($shown)
                ->take(self::MAX_IMAGES)
                ->values();

            if ($urls->isNotEmpty()) {
                $shown[] = $urls->first();
            }

            $images[] = array_values($urls->map(fn (string $url): string => $proxy->url($url))->all());
        }

        return $images;
    }

    /**
     * Sources in the order Claude named them, as far as they still exist.
     *
     * @param  list<int>  $entryIds
     * @return list<array{entry_id: int, feed_id: int, title: string|null}>
     */
    private function sources(array $entryIds): array
    {
        return array_map(
            fn (stdClass $row): array => ['entry_id' => (int) $row->entry_id, 'feed_id' => (int) $row->feed_id, 'title' => $row->title],
            $this->sourceRows($entryIds),
        );
    }

    /**
     * @param  list<int>  $entryIds
     * @return list<stdClass>
     */
    private function sourceRows(array $entryIds): array
    {
        $known = $this->resource->relationLoaded('sources') ? $this->resource->getRelation('sources') : null;

        if (! $known instanceof Collection) {
            return [];
        }

        return array_values(array_filter(
            array_map(fn (int $entryId): mixed => $known->get($entryId), $entryIds),
            fn (mixed $row): bool => $row instanceof stdClass,
        ));
    }
}
