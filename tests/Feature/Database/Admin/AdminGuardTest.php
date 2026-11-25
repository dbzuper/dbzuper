<?php

use App\Database\Admin\AdminGuard;
use App\Database\Admin\DatabaseActionConflict;
use App\Enums\DatabaseRenameStatus;
use App\Enums\TransferDirection;
use App\Enums\TransferMethod;
use App\Enums\TransferStatus;
use App\Models\DatabaseRename;
use App\Models\SavedConnection;
use App\Models\Transfer;
use Illuminate\Support\Facades\DB;

function guardServer(): SavedConnection
{
    return SavedConnection::factory()->create(['database' => '']);
}

function guardTransfer(SavedConnection $server, string $database, TransferDirection $direction, TransferStatus $status = TransferStatus::Running): Transfer
{
    return Transfer::create([
        'user_id' => $server->user_id, 'saved_connection_id' => $server->id, 'database' => $database,
        'direction' => $direction, 'method' => TransferMethod::Builtin, 'options' => [], 'file_name' => 'dump.sql', 'status' => $status,
    ]);
}

it('locks the connection row before looking for renames and transfers', function () {
    $server = guardServer();
    $inTransaction = [];
    $outer = DB::transactionLevel();
    DB::listen(function ($query) use (&$inTransaction, $outer) {
        if (DB::transactionLevel() > $outer) {
            $inTransaction[] = $query->sql;
        }
    });

    expect(app(AdminGuard::class)->lock($server, ['shop'], fn () => 'ran'))->toBe('ran')
        ->and($inTransaction[0] ?? '')->toMatch('/^select \* from "connections" where "connections"\."id" = \?/');
});

it('refuses while a rename holds the database', function () {
    $server = guardServer();
    DatabaseRename::create([
        'saved_connection_id' => $server->id, 'user_id' => $server->user_id,
        'old_name' => 'shop', 'new_name' => 'shop_v2', 'status' => DatabaseRenameStatus::Running,
    ]);

    expect(fn () => app(AdminGuard::class)->lock($server, ['shop_v2'], fn () => 'ran'))
        ->toThrow(DatabaseActionConflict::class, AdminGuard::RENAME_RUNNING)
        ->and(app(AdminGuard::class)->busy($server, ['shop']))->toBe([AdminGuard::RENAME_RUNNING]);
});

it('refuses while a backup or a restore of the database is active', function () {
    $server = guardServer();
    guardTransfer($server, 'shop', TransferDirection::Export);
    guardTransfer($server, 'blog', TransferDirection::Import, TransferStatus::Pending);
    $guard = app(AdminGuard::class);

    expect(fn () => $guard->lock($server, ['shop'], fn () => 'ran'))->toThrow(DatabaseActionConflict::class, AdminGuard::BACKUP_RUNNING)
        ->and(fn () => $guard->lock($server, ['blog'], fn () => 'ran'))->toThrow(DatabaseActionConflict::class, AdminGuard::RESTORE_RUNNING)
        ->and($guard->busy($server, ['shop', 'blog']))->toEqualCanonicalizing([AdminGuard::BACKUP_RUNNING, AdminGuard::RESTORE_RUNNING]);
});

it('ignores a finished transfer and one on another database', function () {
    $server = guardServer();
    guardTransfer($server, 'shop', TransferDirection::Export, TransferStatus::Done);
    guardTransfer($server, 'blog', TransferDirection::Export);
    $guard = app(AdminGuard::class);

    expect($guard->busy($server, ['shop']))->toBe([])
        ->and($guard->lock($server, ['shop'], fn () => 'ran'))->toBe('ran');
});
