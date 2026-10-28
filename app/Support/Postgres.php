<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Raw-SQL helpers for Postgres features the schema builder does not cover.
 */
final class Postgres
{
    /**
     * Timestamp for a query binding with milliseconds and offset. Laravel
     * formats Carbon bindings as `Y-m-d H:i:s`, which drops both; last-write-wins
     * comparisons need the milliseconds.
     */
    public static function timestamp(CarbonInterface $time): string
    {
        return $time->copy()->utc()->format('Y-m-d H:i:s.vP');
    }

    /**
     * Add an `xid8` column that is stamped with the writing transaction's id on
     * every insert/update. The PWA sync pulls everything with `txid >= cursor`
     * per user, hence the (user_id, txid) index.
     */
    public static function addTxid(string $table): void
    {
        DB::statement("ALTER TABLE {$table} ADD COLUMN txid xid8 NOT NULL DEFAULT pg_current_xact_id()");
        DB::statement("CREATE INDEX {$table}_user_txid_index ON {$table} (user_id, txid)");
        DB::statement(<<<SQL
            CREATE TRIGGER {$table}_set_txid
            BEFORE INSERT OR UPDATE ON {$table}
            FOR EACH ROW EXECUTE FUNCTION the_news_set_txid()
        SQL);
    }

    /**
     * Record deletes of a user-owned table in `sync_tombstones`, so offline
     * clients learn about rows that disappeared since their last cursor.
     */
    public static function addTombstoneTrigger(string $table, string $entity): void
    {
        DB::statement(<<<SQL
            CREATE TRIGGER {$table}_tombstone
            AFTER DELETE ON {$table}
            FOR EACH ROW EXECUTE FUNCTION the_news_write_tombstone('{$entity}')
        SQL);
    }
}
