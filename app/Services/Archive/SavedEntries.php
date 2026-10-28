<?php

namespace App\Services\Archive;

use App\Models\User;
use App\Models\UserEntry;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What an archive export contains: starred, read-later and tagged entries
 * of a user, with their tags, read in chunks (exports can be large).
 */
class SavedEntries
{
    private const int CHUNK = 200;

    /**
     * @return Builder<UserEntry>
     */
    public function query(User $user): Builder
    {
        return UserEntry::query()
            ->where('user_id', $user->id)
            ->where(fn (Builder $q) => $q->where('is_starred', true)
                ->orWhere('is_read_later', true)
                ->orWhereExists(fn ($tags) => $tags->selectRaw('1')
                    ->from('entry_tag')
                    ->whereColumn('entry_tag.user_id', 'user_entries.user_id')
                    ->whereColumn('entry_tag.entry_id', 'user_entries.entry_id')));
    }

    /**
     * @return Generator<int, array{row: UserEntry, tags: list<string>}>
     */
    public function each(User $user): Generator
    {
        foreach ($this->query($user)->with('entry.feed')->lazyById(self::CHUNK) as $row) {
            $buffer[] = $row;

            if (count($buffer) === self::CHUNK) {
                yield from $this->withTags($user, $buffer);
                $buffer = [];
            }
        }

        if (($buffer ?? []) !== []) {
            yield from $this->withTags($user, $buffer);
        }
    }

    /**
     * @param  list<UserEntry>  $rows
     * @return Generator<int, array{row: UserEntry, tags: list<string>}>
     */
    private function withTags(User $user, array $rows): Generator
    {
        $tags = DB::table('entry_tag')
            ->join('tags', 'tags.id', '=', 'entry_tag.tag_id')
            ->where('entry_tag.user_id', $user->id)
            ->whereIn('entry_tag.entry_id', array_map(fn (UserEntry $r) => $r->entry_id, $rows))
            ->orderBy('tags.name')
            ->get(['entry_tag.entry_id', 'tags.name'])
            ->groupBy('entry_id');

        foreach ($rows as $row) {
            yield [
                'row' => $row,
                'tags' => array_values($tags->get($row->entry_id, collect())->pluck('name')->map(fn (mixed $n) => (string) $n)->all()),
            ];
        }
    }
}
