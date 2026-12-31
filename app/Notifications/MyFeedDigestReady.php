<?php

namespace App\Notifications;

use App\Models\Digest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * The briefing of "my feed" was written: its first headlines, a tap opens it.
 */
class MyFeedDigestReady extends Notification implements ShouldQueue
{
    use Queueable;

    /** Headlines listed in the message. */
    private const int HEADLINES = 3;

    /** A phone that was off for longer gets no outdated briefing. */
    private const int TTL_SECONDS = 12 * 3600;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 300];

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly Digest $digest)
    {
        $this->onQueue('notifications');
    }

    /**
     * @return list<class-string>
     */
    public function via(object $notifiable): array
    {
        return [WebPushChannel::class];
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        $headlines = array_column($this->digest->items, 'headline');
        $lines = array_slice($headlines, 0, self::HEADLINES);
        $more = count($headlines) - count($lines);

        if ($more > 0) {
            $lines[] = __('… and :count more', ['count' => $more]);
        }

        return (new WebPushMessage)
            ->title(__('Your briefing is ready'))
            ->body(implode("\n", $lines))
            ->icon('/icons/icon-192.png')
            ->badge('/icons/icon-192.png')
            // Replaces the previous one, on the phone and while still waiting for it.
            ->tag('my-feed-digest')
            ->renotify()
            ->options(['TTL' => self::TTL_SECONDS, 'topic' => 'my-feed-digest'])
            ->data(['url' => "/r/mine/digest/{$this->digest->id}"]);
    }
}
