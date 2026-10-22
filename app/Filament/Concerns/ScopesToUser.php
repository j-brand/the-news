<?php

namespace App\Filament\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Restricts a resource to the signed-in user's records. Every user-owned
 * resource must use this; tests assert foreign records stay invisible.
 */
trait ScopesToUser
{
    /**
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        return $query->where($query->getModel()->getTable().'.user_id', auth()->id());
    }
}
