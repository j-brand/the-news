<?php

namespace App\Notifications;

use App\Models\Movie;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Films on the user's list start today.
 */
class MoviesReleased extends CinemaPush
{
    /**
     * @param  Collection<int, Movie>  $movies
     */
    public function __construct(public readonly Collection $movies)
    {
        $this->onQueue('notifications');
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        return $this->message(
            __('In cinemas from today'),
            self::listed(array_values($this->movies->map(fn (Movie $movie): string => $movie->displayTitle())->all())),
            'cinema-release',
            $this->movies->count() === 1 ? "/r/cinema/releases/m/{$this->movies->modelKeys()[0]}" : '/r/cinema/watched',
        );
    }
}
