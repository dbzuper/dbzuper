<?php

namespace App\Database\Admin;

use App\Models\SavedConnection;
use Illuminate\Support\Facades\DB;

/**
 * Keeps DBZuper's own per-database rows in step with a database renamed or dropped on a server-level connection.
 */
class DatabaseDataMover
{
    /** Tables whose rows are replaced (not merged) when they already exist under the new name. */
    private const REPLACED = ['schema_snapshots', 'layout_positions', 'pinned_tables'];

    public function move(SavedConnection $server, string $old, string $new): void
    {
        DB::transaction(function () use ($server, $old, $new) {
            foreach (self::REPLACED as $table) {
                DB::table($table)->where('connection_id', $server->id)->where('database', $new)->delete();
            }

            foreach ([...self::REPLACED, 'query_history'] as $table) {
                DB::table($table)->where('connection_id', $server->id)->where('database', $old)->update(['database' => $new]);
            }
            DB::table('transfers')->where('saved_connection_id', $server->id)->where('database', $old)->update(['database' => $new]);

            DB::table('connections')->where('id', $server->id)->where('last_database', $old)->update(['last_database' => $new]);
        });
    }

    public function forget(SavedConnection $server, string $name): void
    {
        DB::transaction(function () use ($server, $name) {
            foreach (self::REPLACED as $table) {
                DB::table($table)->where('connection_id', $server->id)->where('database', $name)->delete();
            }

            DB::table('connections')->where('id', $server->id)->where('last_database', $name)->update(['last_database' => null]);
        });
    }
}
