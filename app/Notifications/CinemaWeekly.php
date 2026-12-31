<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * The new films of the week, on the evening before most of them start.
 */
class CinemaWeekly extends CinemaPush
{
    /**
     * @param  list<string>  $atCinema  titles new at the user's cinema
     * @param  list<string>  $elsewhere  titles of the other releases
     */
    public function __construct(
        public readonly string $cinema,
        public readonly array $atCinema,
        public readonly array $elsewhere,
    ) {
        $this->onQueue('notifications');
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        $atCinema = $this->atCinema !== [] ? $this->cinema.': '.self::listed($this->atCinema) : '';
        $elsewhere = $this->elsewhere !== [] ? __('Also starting: :films', ['films' => self::listed($this->elsewhere)]) : '';

        return $this->message(__('New in cinemas this week'), trim("{$atCinema}\n{$elsewhere}"), 'cinema-weekly', '/r/cinema/releases');
    }
}
