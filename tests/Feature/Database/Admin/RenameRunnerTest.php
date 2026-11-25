<?php

use App\Database\Admin\RenameFailed;
use App\Database\Admin\RenamePlan;
use App\Database\Admin\RenameRunner;
use App\Database\Admin\RenameStep;
use App\Enums\DatabaseRenameStatus;
use App\Models\DatabaseRename;
use App\Models\SavedConnection;
use Illuminate\Database\Connection;
use Illuminate\Database\SQLiteConnection;

function runnerDb(): Connection
{
    $db = new SQLiteConnection(new PDO('sqlite::memory:'));
    $db->statement('create table log (v text)');

    return $db;
}

function runnerRecord(): DatabaseRename
{
    $server = SavedConnection::factory()->create(['database' => '']);

    return DatabaseRename::create([
        'saved_connection_id' => $server->id, 'user_id' => $server->user_id,
        'old_name' => 'a', 'new_name' => 'b', 'status' => DatabaseRenameStatus::Running,
    ]);
}

function runnerLog(Connection $db): array
{
    return array_column($db->select('select v from log order by rowid'), 'v');
}

it('runs every step and marks the rename done', function () {
    $db = runnerDb();
    $record = runnerRecord();
    $plan = new RenamePlan(steps: [
        new RenameStep('one', ["insert into log values ('1')"], ["insert into log values ('u1')"]),
        new RenameStep('two', ["insert into log values ('2a')", "insert into log values ('2b')"], []),
    ]);

    (new RenameRunner)->run($db, $plan, $record);

    expect(runnerLog($db))->toBe(['1', '2a', '2b'])
        ->and($record->fresh()->status)->toBe(DatabaseRenameStatus::Done)
        ->and($record->fresh()->step)->toBe(2);
});

it('undoes completed steps in reverse when a step fails', function () {
    $db = runnerDb();
    $record = runnerRecord();
    $plan = new RenamePlan(steps: [
        new RenameStep('one', ["insert into log values ('1')"], ["insert into log values ('u1')"]),
        new RenameStep('two', ['not valid sql'], ["insert into log values ('u2')"]),
        new RenameStep('three', ["insert into log values ('3')"], ["insert into log values ('u3')"]),
    ]);

    try {
        (new RenameRunner)->run($db, $plan, $record);
        $this->fail('expected RenameFailed');
    } catch (RenameFailed $e) {
        expect($e->step)->toBe(2)->and($e->label)->toBe('two')->and($e->undone)->toBeTrue();
    }

    expect(runnerLog($db))->toBe(['1', 'u2', 'u1'])
        ->and($record->fresh()->status)->toBe(DatabaseRenameStatus::Failed)
        ->and($record->fresh()->error)->toStartWith('Step 2 (two): ');
});

it('reports undo failure', function () {
    $db = runnerDb();
    $record = runnerRecord();
    $plan = new RenamePlan(steps: [
        new RenameStep('one', ["insert into log values ('1')"], ['broken undo']),
        new RenameStep('two', ['not valid sql'], []),
    ]);

    try {
        (new RenameRunner)->run($db, $plan, $record);
        $this->fail('expected RenameFailed');
    } catch (RenameFailed $e) {
        expect($e->step)->toBe(2)->and($e->undone)->toBeFalse();
    }

    expect($record->fresh()->status)->toBe(DatabaseRenameStatus::UndoFailed);
});
