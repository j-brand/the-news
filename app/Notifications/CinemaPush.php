<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * What the push messages of the cinema section have in common.
 */
abstract class CinemaPush extends Notification implements ShouldQueue
{
    use Queueable;

    /** Films named in one line. */
    protected const int NAMED = 5;

    /** A phone that was off for longer gets no outdated message. */
    private const int TTL_SECONDS = 24 * 3600;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 300];

    /**
     * @return list<class-string>
     */
    public function via(object $notifiable): array
    {
        return [WebPushChannel::class];
    }

    abstract public function toWebPush(object $notifiable, Notification $notification): WebPushMessage;

    protected function message(string $title, string $body, string $tag, string $path): WebPushMessage
    {
        return (new WebPushMessage)
            ->title($title)
            ->body($body)
            ->icon('/icons/icon-192.png')
            ->badge('/icons/icon-192.png')
            ->tag($tag)
            ->renotify()
            ->options(['TTL' => self::TTL_SECONDS])
            ->data(['url' => $path]);
    }

    /**
     * "Fjord, Werwulf … and 3 more"
     *
     * @param  list<string>  $titles
     */
    protected static function listed(array $titles): string
    {
        $named = implode(', ', array_slice($titles, 0, self::NAMED));
        $more = count($titles) - self::NAMED;

        return $more > 0 ? $named.' '.__('… and :count more', ['count' => $more]) : $named;
    }
}
