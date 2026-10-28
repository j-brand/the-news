<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Read model over Laravel's `failed_jobs` table, for the admin page.
 *
 * @property int $id
 * @property string $uuid
 * @property string $connection
 * @property string $queue
 * @property string $payload
 * @property string $exception
 * @property Carbon $failed_at
 */
class FailedJob extends Model
{
    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['failed_at' => 'datetime'];
    }

    /** Job class without namespace, e.g. "FetchFeedJob". */
    public function jobName(): string
    {
        $name = json_decode($this->payload, true)['displayName'] ?? 'Job';

        return class_basename(is_string($name) ? $name : 'Job');
    }

    /** First line of the exception message. */
    public function reason(): string
    {
        return Str::limit(strtok($this->exception, "\n") ?: '', 200);
    }
}
