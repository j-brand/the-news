<?php

namespace App\Enums;

use Filament\Support\Contracts\Collapsible;
use Filament\Support\Contracts\HasLabel;

/**
 * Groups in the menu of the administration, in this order.
 */
enum NavigationGroup implements Collapsible, HasLabel
{
    case Sources;
    case Claude;
    case Organization;
    case Notifications;
    case System;

    public function getLabel(): string
    {
        return match ($this) {
            self::Sources => __('Sources'),
            self::Claude => 'Claude',
            self::Organization => __('Organization'),
            self::Notifications => __('Notifications'),
            self::System => __('System'),
        };
    }

    public function isCollapsible(): bool
    {
        return true;
    }

    /**
     * Rarely needed, so it does not take up room on a phone.
     */
    public function isCollapsed(): bool
    {
        return $this === self::System;
    }
}
