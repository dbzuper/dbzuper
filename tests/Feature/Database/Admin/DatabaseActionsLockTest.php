<?php

use App\Database\Admin\DatabaseActionConflict;
use App\Database\Admin\DatabaseActions;
use App\Enums\DatabaseRenameStatus;
use App\Models\DatabaseRename;
use App\Models\SavedConnection;
use Illuminate\Support\Facades\DB;

/** Calls DatabaseActions::lock, the check every rename, drop and collation change goes through. */
function actionsLock(SavedConnection $server, array $databases): mixed
{
    $lock = new ReflectionMethod(DatabaseActions::class, 'lock');

    return $lock->invoke(app(DatabaseActions::class), $server, $databases, fn () => 'ran');
}

it('locks the connection row before looking for renames and transfers', function () {
    $server = SavedConnection::factory()->create(['database' => '']);
    $inTransaction = [];
    $outer = DB::transactionLevel();
    DB::listen(function ($query) use (&$inTransaction, $outer) {
        if (DB::transactionLevel() > $outer) {
            $inTransaction[] = $query->sql;
        }
    });

    expect(actionsLock($server, ['shop']))->toBe('ran')
        ->and($inTransaction[0] ?? '')->toMatch('/^select \* from "connections" where "connections"\."id" = \?/');
});

it('still refuses while a rename holds the database', function () {
    $server = SavedConnection::factory()->create(['database' => '']);
    DatabaseRename::create([
        'saved_connection_id' => $server->id, 'user_id' => $server->user_id,
        'old_name' => 'shop', 'new_name' => 'shop_v2', 'status' => DatabaseRenameStatus::Running,
    ]);

    expect(fn () => actionsLock($server, ['shop_v2']))->toThrow(DatabaseActionConflict::class, DatabaseActions::RENAME_RUNNING);
});
