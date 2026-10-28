<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Archive\ArchiveImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Imports an uploaded archive (Google Reader JSON) in the background; the
 * result is shown on the import page (see lastResultFor()).
 */
class ImportArchiveJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public readonly int $userId,
        public readonly string $path,
    ) {}

    public function handle(ArchiveImporter $importer): void
    {
        $user = User::find($this->userId);

        try {
            if ($user === null) {
                return;
            }

            $stats = $importer->import($user, (string) Storage::get($this->path));
            Cache::put(self::cacheKey($this->userId), ['finished_at' => now()->toIso8601String(), ...$stats], now()->addDays(7));
        } catch (InvalidArgumentException $e) {
            Cache::put(self::cacheKey($this->userId), ['finished_at' => now()->toIso8601String(), 'error' => $e->getMessage()], now()->addDays(7));
        } finally {
            Storage::delete($this->path);
        }
    }

    /**
     * @return array{finished_at: string, imported?: int, updated?: int, skipped?: int, error?: string}|null
     */
    public static function lastResultFor(int $userId): ?array
    {
        /** @var array{finished_at: string, imported?: int, updated?: int, skipped?: int, error?: string}|null $result */
        $result = Cache::get(self::cacheKey($userId));

        return $result;
    }

    private static function cacheKey(int $userId): string
    {
        return "archive-import:{$userId}";
    }
}
