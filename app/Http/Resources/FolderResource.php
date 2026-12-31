<?php

namespace App\Http\Resources;

use App\Models\Folder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Folder
 */
class FolderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'position' => $this->position,
            'unread_indicator' => $this->unread_indicator->value,
            'expire_hours' => $this->expire_hours,
            // Its rated articles can appear in "My feed".
            'in_my_feed' => $this->ai_enabled && $this->in_my_feed,
        ];
    }
}
