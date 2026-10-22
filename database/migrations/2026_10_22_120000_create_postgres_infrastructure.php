<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Postgres-only building blocks shared by later migrations:
 * - `de_unaccent` text search configuration (German stemming, accent-insensitive)
 * - `the_news_set_txid()` trigger function that stamps rows with the current
 *   transaction id; the PWA sync cursor is based on these `xid8` values.
 * - `sync_tombstones` (+ trigger function) and `sync_mutations` (idempotency
 *   of client mutations) for the offline sync protocol.
 *
 * In production `CREATE EXTENSION unaccent` needs superuser rights once
 * (see docs/deployment.md); IF NOT EXISTS keeps this migration idempotent.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS unaccent');

        DB::statement(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_ts_config WHERE cfgname = 'de_unaccent') THEN
                    CREATE TEXT SEARCH CONFIGURATION de_unaccent (COPY = german);
                    ALTER TEXT SEARCH CONFIGURATION de_unaccent
                        ALTER MAPPING FOR hword, hword_part, word WITH unaccent, german_stem;
                END IF;
            END
            $$
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION the_news_set_txid() RETURNS trigger AS $$
            BEGIN
                NEW.txid := pg_current_xact_id();
                RETURN NEW;
            END
            $$ LANGUAGE plpgsql
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION the_news_write_tombstone() RETURNS trigger AS $$
            BEGIN
                -- Skip when the delete cascades from the user itself.
                IF EXISTS (SELECT 1 FROM users WHERE id = OLD.user_id) THEN
                    INSERT INTO sync_tombstones (user_id, entity, entity_id, txid, created_at)
                    VALUES (OLD.user_id, TG_ARGV[0], OLD.id, pg_current_xact_id(), now());
                END IF;
                RETURN OLD;
            END
            $$ LANGUAGE plpgsql
        SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE sync_tombstones (
                id bigserial PRIMARY KEY,
                user_id bigint NOT NULL REFERENCES users (id) ON DELETE CASCADE,
                entity varchar(32) NOT NULL,
                entity_id bigint NOT NULL,
                txid xid8 NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now()
            )
        SQL);
        DB::statement('CREATE INDEX sync_tombstones_user_txid_index ON sync_tombstones (user_id, txid)');

        DB::statement(<<<'SQL'
            CREATE TABLE sync_mutations (
                id uuid PRIMARY KEY,
                user_id bigint NOT NULL REFERENCES users (id) ON DELETE CASCADE,
                applied_at timestamptz NOT NULL DEFAULT now()
            )
        SQL);
        DB::statement('CREATE INDEX sync_mutations_applied_at_index ON sync_mutations (applied_at)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS sync_mutations');
        DB::statement('DROP TABLE IF EXISTS sync_tombstones');
        DB::statement('DROP FUNCTION IF EXISTS the_news_write_tombstone() CASCADE');
        DB::statement('DROP FUNCTION IF EXISTS the_news_set_txid() CASCADE');
        DB::statement('DROP TEXT SEARCH CONFIGURATION IF EXISTS de_unaccent');
    }
};
