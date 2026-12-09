<?php

namespace App\Support;

/**
 * Choices for how long unread articles stay unread (in hours). Stored as
 * `expire_hours` on subscriptions and folders and as `settings.expire_hours`
 * on the user; 0 means never, null inherits.
 */
final class ExpiryOptions
{
    /** @var list<int> */
    public const HOURS = [6, 12, 24, 48, 72, 168];

    /**
     * Options for a subscription or folder: "never" overrides an inherited value.
     *
     * @return array<int, string>
     */
    public static function withNever(): array
    {
        return [0 => __('Never'), ...self::durations()];
    }

    /**
     * @return array<int, string>
     */
    public static function durations(): array
    {
        $options = [];

        foreach (self::HOURS as $hours) {
            $options[$hours] = $hours < 48
                ? __(':count hours', ['count' => $hours])
                : __(':count days', ['count' => intdiv($hours, 24)]);
        }

        return $options;
    }

    /**
     * @return list<int>
     */
    public static function allowed(): array
    {
        return [0, ...self::HOURS];
    }
}
