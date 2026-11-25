<?php

use App\Enums\DatabaseRenameStatus;
use App\Models\DatabaseRename;
use App\Models\SavedConnection;

function makeRename(SavedConnection $server, array $attrs = []): DatabaseRename
{
    return DatabaseRename::create($attrs + [
        'saved_connection_id' => $server->id, 'user_id' => $server->user_id,
        'old_name' => 'shop', 'new_name' => 'store', 'status' => DatabaseRenameStatus::Running,
    ]);
}

it('finds an active rename by old and by new name', function () {
    $server = SavedConnection::factory()->create(['database' => '']);
    $rename = makeRename($server);

    expect(DatabaseRename::activeFor($server, 'shop')?->is($rename))->toBeTrue()
        ->and(DatabaseRename::activeFor($server, 'store')?->is($rename))->toBeTrue()
        ->and(DatabaseRename::activeFor($server, 'other'))->toBeNull();
});

it('scopes the lock to the server and to unfinished renames', function () {
    $server = SavedConnection::factory()->create(['database' => '']);
    $other = SavedConnection::factory()->create(['database' => '']);
    makeRename($server, ['status' => DatabaseRenameStatus::Done]);
    makeRename($server, ['status' => DatabaseRenameStatus::Failed]);
    makeRename($other);

    expect(DatabaseRename::activeFor($server, 'shop'))->toBeNull();

    $undo = makeRename($server, ['status' => DatabaseRenameStatus::UndoFailed]);
    expect(DatabaseRename::activeFor($server, 'shop')?->is($undo))->toBeTrue();
});

it('detects an interrupted rename by its age', function () {
    $server = SavedConnection::factory()->create(['database' => '']);
    $rename = makeRename($server);

    $this->travel(4)->minutes();
    expect($rename->isInterrupted())->toBeFalse();
    $this->travel(2)->minutes();
    expect($rename->isInterrupted())->toBeTrue();
});

it('keeps an interrupted rename active until it is dismissed', function () {
    $server = SavedConnection::factory()->create(['database' => '']);
    $rename = makeRename($server);
    $this->travel(6)->minutes();

    expect(DatabaseRename::activeFor($server, 'shop')?->is($rename))->toBeTrue()
        ->and(DatabaseRename::query()->needsAttention()->count())->toBe(1);

    $rename->update(['dismissed_at' => now()]);

    expect(DatabaseRename::activeFor($server, 'shop'))->toBeNull()
        ->and(DatabaseRename::query()->needsAttention()->count())->toBe(0);
});

it('needs attention when undo failed but not when freshly running or finished', function () {
    $server = SavedConnection::factory()->create(['database' => '']);
    makeRename($server);
    makeRename($server, ['status' => DatabaseRenameStatus::Done]);
    expect(DatabaseRename::query()->needsAttention()->count())->toBe(0);

    makeRename($server, ['status' => DatabaseRenameStatus::UndoFailed]);
    expect(DatabaseRename::query()->needsAttention()->count())->toBe(1)
        ->and($server->renames()->count())->toBe(3);
});
