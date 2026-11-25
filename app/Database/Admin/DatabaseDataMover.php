<?php

namespace App\Database\Admin;

use App\Models\SavedConnection;
use Illuminate\Support\Facades\DB;

/**
 * Keeps DBZuper's own per-database rows in step with a database renamed or dropped on a server-level connection.
 */
class DatabaseDataMover
{
    /**
     * Per-database tables (a `database` column added by 2026_10_26_000001_add_database_scope, plus transfers.database):
     * schema_snapshots, query_history, layout_positions, pinned_tables, transfers.
     * connections.last_database is not binary-collated on MySQL, so it is compared in PHP, never in SQL.
     */

    /** Tables whose rows are replaced (not merged) when they already exist under the new name. */
    private const REPLACED = ['schema_snapshots', 'layout_positions', 'pinned_tables'];

    public function move(SavedConnection $server, string $old, string $new): void
    {
        if ($old === $new) {
            return;
        }

        DB::transaction(function () use ($server, $old, $new) {
            foreach (self::REPLACED as $table) {
                DB::table($table)->where('connection_id', $server->id)->where('database', $new)->delete();
            }

            foreach ([...self::REPLACED, 'query_history'] as $table) {
                DB::table($table)->where('connection_id', $server->id)->where('database', $old)->update(['database' => $new]);
            }
            DB::table('transfers')->where('saved_connection_id', $server->id)->where('database', $old)->update(['database' => $new]);

            if ($this->lastDatabase($server) === $old) {
                DB::table('connections')->where('id', $server->id)->update(['last_database' => $new]);
            }
        });
    }

    public function forget(SavedConnection $server, string $name): void
    {
        DB::transaction(function () use ($server, $name) {
            foreach (self::REPLACED as $table) {
                DB::table($table)->where('connection_id', $server->id)->where('database', $name)->delete();
            }

            if ($this->lastDatabase($server) === $name) {
                DB::table('connections')->where('id', $server->id)->update(['last_database' => null]);
            }
        });
    }

    private function lastDatabase(SavedConnection $server): ?string
    {
        $value = DB::table('connections')->where('id', $server->id)->value('last_database');

        return $value === null ? null : (string) $value;
    }
}
