<?php

namespace App\Database\Admin;

use App\Models\SavedConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Keeps DBZuper's own per-table rows (pins and saved layout positions) in step with a table renamed or dropped in one
 * workspace: the connection id plus its storage database, so other databases of the same server are left alone.
 */
class TableDataMover
{
    public function rename(SavedConnection $scoped, string $old, string $new): void
    {
        if ($old === $new) {
            return;
        }

        DB::transaction(function () use ($scoped, $old, $new) {
            // A stale pin under the new name would break the unique index; the renamed table's pin replaces it.
            $this->pins($scoped)->where('table_name', $new)->delete();
            $this->pins($scoped)->where('table_name', $old)->update(['table_name' => $new]);

            $this->editLayout($scoped, function (array $entries) use ($old, $new) {
                $entries = array_values(array_filter($entries, fn ($e) => ($e['table'] ?? null) !== $new));

                return array_map(fn ($e) => ($e['table'] ?? null) === $old ? [...$e, 'table' => $new] : $e, $entries);
            });
        });
    }

    public function forget(SavedConnection $scoped, string $table): void
    {
        DB::transaction(function () use ($scoped, $table) {
            $this->pins($scoped)->where('table_name', $table)->delete();

            $this->editLayout($scoped, fn (array $entries) => array_values(array_filter($entries, fn ($e) => ($e['table'] ?? null) !== $table)));
        });
    }

    private function pins(SavedConnection $scoped): Builder
    {
        return DB::table('pinned_tables')
            ->where('connection_id', $scoped->getKey())->where('database', $scoped->storageDatabase());
    }

    /** @param  callable(list<array<string, mixed>>): list<array<string, mixed>>  $edit */
    private function editLayout(SavedConnection $scoped, callable $edit): void
    {
        $row = DB::table('layout_positions')
            ->where('connection_id', $scoped->getKey())->where('database', $scoped->storageDatabase())
            ->lockForUpdate()->first();
        if ($row === null) {
            return;
        }

        $entries = json_decode((string) $row->payload, true);
        $entries = is_array($entries) ? array_values($entries) : [];
        $edited = $edit($entries);
        if ($edited !== $entries) {
            DB::table('layout_positions')->where('id', $row->id)->update(['payload' => json_encode($edited), 'updated_at' => now()]);
        }
    }
}
