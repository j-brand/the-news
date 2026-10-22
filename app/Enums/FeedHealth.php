<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum FeedHealth: string implements HasColor, HasLabel
{
    case Ok = 'ok';
    case Warning = 'warning';
    case Error = 'error';
    case Dead = 'dead';

    public function getLabel(): string
    {
        return match ($this) {
            self::Ok => __('OK'),
            self::Warning => __('Warning'),
            self::Error => __('Error'),
            self::Dead => __('Dead'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Ok => 'success',
            self::Warning => 'warning',
            self::Error, self::Dead => 'danger',
        };
    }
}
