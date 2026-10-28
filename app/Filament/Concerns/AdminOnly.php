<?php

namespace App\Filament\Concerns;

use App\Models\User;

/**
 * For pages and widgets about the whole installation (all feeds, queues).
 */
trait AdminOnly
{
    protected static function isAdmin(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->is_admin;
    }
}
