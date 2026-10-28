<?php

namespace App\Notifications;

use App\Models\Entry;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use NotificationChannels\Telegram\Enums\ParseMode;
use NotificationChannels\Telegram\TelegramChannel;
use NotificationChannels\Telegram\TelegramMessage;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * New entries matched a rule with a notification action. Several entries of
 * one fetch are bundled into one message.
 */
class EntriesMatched extends Notification
{
    /** Entries listed by title in a bundled Telegram message. */
    private const int TELEGRAM_LIST_LIMIT = 10;

    /**
     * @param  Collection<int, Entry>  $entries  newest first, with feed loaded
     * @param  string  $channel  `webpush` or `telegram`
     */
    public function __construct(
        public readonly Collection $entries,
        public readonly string $channel,
    ) {}

    /**
     * @return list<class-string>
     */
    public function via(object $notifiable): array
    {
        return [$this->channel === 'telegram' ? TelegramChannel::class : WebPushChannel::class];
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        /** @var Entry $first */
        $first = $this->entries->first();
        $single = $this->entries->count() === 1;

        return (new WebPushMessage)
            ->title($single ? ($first->title ?? __('New article')) : __(':count new articles', ['count' => $this->entries->count()]))
            ->body($single
                ? $first->feed->displayTitle()
                : $this->entries->take(3)->map(fn (Entry $e) => $e->title)->filter()->implode(' · '))
            ->icon('/icons/icon-192.png')
            ->badge('/icons/icon-192.png')
            ->tag($single ? "entry-{$first->id}" : 'entries')
            ->data(['url' => $single ? "/r/all/e/{$first->id}" : '/r/unread']);
    }

    public function toTelegram(object $notifiable): TelegramMessage
    {
        $lines = $this->entries->take(self::TELEGRAM_LIST_LIMIT)->map(function (Entry $entry): string {
            $title = e($entry->title ?? __('New article'));
            $link = $entry->url !== null ? '<a href="'.e($entry->url).'">'.$title.'</a>' : $title;

            return $link."\n<i>".e($entry->feed->displayTitle()).'</i>';
        })->all();

        $more = $this->entries->count() - self::TELEGRAM_LIST_LIMIT;

        if ($more > 0) {
            $lines[] = e(__('… and :count more', ['count' => $more]));
        }

        return TelegramMessage::create(implode("\n\n", $lines))
            ->parseMode(ParseMode::HTML)
            ->linkPreviewOptions(['is_disabled' => $this->entries->count() > 1])
            ->button(__('Open in the reader'), url($this->entries->count() === 1 ? "/r/all/e/{$this->entries->first()?->id}" : '/r/unread'));
    }
}
