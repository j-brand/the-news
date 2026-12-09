<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;
use NotificationChannels\Telegram\TelegramChannel;
use NotificationChannels\Telegram\TelegramMessage;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * "Send test" in the settings, to check a channel end to end.
 */
class TestNotification extends Notification
{
    /**
     * @param  'webpush'|'telegram'  $channel
     */
    public function __construct(public readonly string $channel) {}

    /**
     * @return list<class-string>
     */
    public function via(object $notifiable): array
    {
        return [$this->channel === 'telegram' ? TelegramChannel::class : WebPushChannel::class];
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        return (new WebPushMessage)
            ->title(__('Test notification'))
            ->body(__('Notifications from The News arrive on this device.'))
            ->icon('/icons/icon-192.png')
            ->data(['url' => '/r/unread']);
    }

    public function toTelegram(object $notifiable): TelegramMessage
    {
        return TelegramMessage::create(__('Test message from The News: Telegram notifications work.'));
    }
}
