<?php

namespace App\Enums;

enum FeedHealth: string
{
    case Ok = 'ok';
    case Warning = 'warning';
    case Error = 'error';
    case Dead = 'dead';

    public function label(): string
    {
        return match ($this) {
            self::Ok => __('OK'),
            self::Warning => __('Warning'),
            self::Error => __('Error'),
            self::Dead => __('Dead'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Ok => 'success',
            self::Warning => 'warning',
            self::Error, self::Dead => 'danger',
        };
    }
}
