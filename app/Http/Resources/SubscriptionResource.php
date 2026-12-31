<?php

namespace App\Http\Resources;

use App\Enums\FeedDelivery;
use App\Models\Subscription;
use App\Services\Images\ImageProxy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Subscription
 */
class SubscriptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $delivery = $this->feed->delivery();

        return [
            'id' => $this->id,
            'feed_id' => $this->feed_id,
            'folder_id' => $this->folder_id,
            'title' => $this->displayTitle(),
            'site_url' => $this->feed->site_url,
            'icon_url' => app(ImageProxy::class)->urlOrNull($this->feed->icon_url),
            'position' => $this->position,
            'view_mode' => $this->view_mode,
            'health' => $this->feed->health,
            'expire_hours' => $this->expire_hours,
            // Whether it still brings articles, and when it last did (null: never).
            'delivery' => [
                'state' => $delivery->value,
                'since' => match ($delivery) {
                    FeedDelivery::Ok => null,
                    FeedDelivery::Failing => $this->feed->last_success_at?->toIso8601ZuluString(),
                    FeedDelivery::Silent => $this->feed->newestEntryAt()?->toIso8601ZuluString(),
                },
            ],
        ];
    }
}
