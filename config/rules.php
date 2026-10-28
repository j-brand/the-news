<?php

use App\Services\Rules\Actions;

return [

    /*
    | Actions available to filters and rules, by the `type` stored in a rule.
    | New actions (e.g. a webhook) are added here as another RuleAction class.
    */
    'actions' => [
        'hide' => Actions\HideAction::class,
        'mark_read' => Actions\MarkReadAction::class,
        'star' => Actions\StarAction::class,
        'read_later' => Actions\ReadLaterAction::class,
        'tag' => Actions\TagAction::class,
        'notify_webpush' => Actions\NotifyWebPushAction::class,
        'notify_telegram' => Actions\NotifyTelegramAction::class,
    ],

    // Duplicate detection defaults (per user overridable in the settings).
    'duplicates' => [
        'enabled' => true,
        'by_title' => false,
        'window_hours' => 48,
        'action' => 'hide',
    ],

    // How many recent entries "test rule" looks at.
    'test_limit' => 500,

];
