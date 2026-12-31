<?php

namespace App\Notifications;

use App\Models\Movie;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * The cinema announced the first showtimes of films on the user's list.
 */
class MovieShowtimesAvailable extends CinemaPush
{
    /**
     * @param  Collection<int, Movie>  $movies
     */
    public function __construct(public readonly Collection $movies, public readonly string $cinema)
    {
        $this->onQueue('notifications');
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        return $this->message(
            __('Showtimes at :cinema', ['cinema' => $this->cinema]),
            self::listed(array_values($this->movies->map(fn (Movie $movie): string => $movie->displayTitle())->all())),
            'cinema-showtimes-'.$this->movies->modelKeys()[0],
            $this->movies->count() === 1 ? "/r/cinema/program/m/{$this->movies->modelKeys()[0]}" : '/r/cinema/watched',
        );
    }
}
