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

    expect(runnerLog($db))->toBe(['1', 'u1'])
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
        expect($e->step)->toBe(2)->and($e->undone)->toBeFalse()
            ->and($e->undoFailedStep)->toBe(1)
            ->and($e->undoFailure)->not->toBeEmpty();
    }

    $fresh = $record->fresh();
    expect($fresh->status)->toBe(DatabaseRenameStatus::UndoFailed)
        ->and($fresh->error)->toContain('Step 2 (two): ')
        ->and($fresh->error)->toContain('undo of step 1 (one) failed: ')
        ->and($fresh->error)->toContain('no steps were undone');
});

it('names which steps were undone when an earlier undo fails', function () {
    $db = runnerDb();
    $record = runnerRecord();
    $plan = new RenamePlan(steps: [
        new RenameStep('one', ["insert into log values ('1')"], ['broken undo']),
        new RenameStep('two', ["insert into log values ('2')"], ["insert into log values ('u2')"]),
        new RenameStep('three', ['not valid sql'], []),
    ]);

    expect(fn () => (new RenameRunner)->run($db, $plan, $record))->toThrow(RenameFailed::class);

    expect(runnerLog($db))->toBe(['1', '2', 'u2'])
        ->and($record->fresh()->error)->toContain('undo of step 1 (one) failed: ')
        ->and($record->fresh()->error)->toContain('step 2 was undone');
});

it('advances updated_at after each step', function () {
    $db = runnerDb();
    $record = runnerRecord();
    $seen = [];
    $plan = new RenamePlan(steps: [
        new RenameStep('one', ["insert into log values ('1')"]),
        new RenameStep('two', ["insert into log values ('2')"]),
    ]);

    $this->travelTo(now()->addMinutes(10));
    $before = $record->fresh()->updated_at;
    (new RenameRunner)->run($db, new RenamePlan(steps: [$plan->steps[0], new RenameStep('two', ['select 1'])]), $record);
    expect($record->fresh()->updated_at->gt($before))->toBeTrue();

    $this->travelTo(now()->addMinutes(10));
    $mid = $record->fresh()->updated_at;
    $record->forceFill(['step' => 0, 'status' => DatabaseRenameStatus::Running])->save();
    (new RenameRunner)->run($db, $plan, $record);
    expect($record->fresh()->updated_at->gt($mid))->toBeTrue();
});

it('runs a step check before its SQL and fails the step when the check throws', function () {
    $db = runnerDb();
    $record = runnerRecord();
    $plan = new RenamePlan(steps: [
        new RenameStep('one', ["insert into log values ('1')"], ["insert into log values ('u1')"]),
        new RenameStep('two', ["insert into log values ('2')"], ["insert into log values ('u2')"], function (Connection $c) {
            $c->statement("insert into log values ('checked')");
            throw new RuntimeException('not empty');
        }),
    ]);

    try {
        (new RenameRunner)->run($db, $plan, $record);
        $this->fail('expected RenameFailed');
    } catch (RenameFailed $e) {
        expect($e->step)->toBe(2)->and($e->failure)->toBe('not empty')->and($e->undone)->toBeTrue();
    }

    expect(runnerLog($db))->toBe(['1', 'checked', 'u1']);
});

it('runs a step whose check passes', function () {
    $db = runnerDb();
    $record = runnerRecord();
    $plan = new RenamePlan(steps: [
        new RenameStep('one', ["insert into log values ('1')"], [], fn (Connection $c) => null),
    ]);

    (new RenameRunner)->run($db, $plan, $record);

    expect(runnerLog($db))->toBe(['1']);
});

/** Makes the $nth save of a DatabaseRename (counting from now) throw, as a broken app database would. */
function failNthRenameSave(int $nth): void
{
    $saves = 0;
    DatabaseRename::saving(function () use (&$saves, $nth) {
        if (++$saves === $nth) {
            throw new RuntimeException('app database is gone');
        }
    });
}

it('keeps running when a journal write fails mid-run', function () {
    $db = runnerDb();
    $record = runnerRecord();
    failNthRenameSave(1);
    $plan = new RenamePlan(steps: [
        new RenameStep('one', ["insert into log values ('1')"], ["insert into log values ('u1')"]),
        new RenameStep('two', ["insert into log values ('2')"], ["insert into log values ('u2')"]),
    ]);

    (new RenameRunner)->run($db, $plan, $record);

    expect(runnerLog($db))->toBe(['1', '2'])
        ->and($record->status)->toBe(DatabaseRenameStatus::Done)
        ->and($record->fresh()->status)->toBe(DatabaseRenameStatus::Done);
});

it('still undoes when a journal write fails before a failing step', function () {
    $db = runnerDb();
    $record = runnerRecord();
    failNthRenameSave(2);
    $plan = new RenamePlan(steps: [
        new RenameStep('one', ["insert into log values ('1')"], ["insert into log values ('u1')"]),
        new RenameStep('two', ["insert into log values ('2')"], ["insert into log values ('u2')"]),
        new RenameStep('three', ['not valid sql'], []),
    ]);

    try {
        (new RenameRunner)->run($db, $plan, $record);
        $this->fail('expected RenameFailed');
    } catch (RenameFailed $e) {
        expect($e->step)->toBe(3)->and($e->undone)->toBeTrue();
    }

    expect(runnerLog($db))->toBe(['1', '2', 'u2', 'u1'])
        ->and($record->fresh()->status)->toBe(DatabaseRenameStatus::Failed);
});

it('reports success when only the final journal write fails', function () {
    $db = runnerDb();
    $record = runnerRecord();
    failNthRenameSave(2);
    $plan = new RenamePlan(steps: [new RenameStep('one', ["insert into log values ('1')"], ["insert into log values ('u1')"])]);

    (new RenameRunner)->run($db, $plan, $record);

    expect(runnerLog($db))->toBe(['1'])
        ->and($record->status)->toBe(DatabaseRenameStatus::Done)
        ->and($record->fresh()->step)->toBe(1);
});

it('throws RenameFailed when the failure record cannot be written', function () {
    $db = runnerDb();
    $record = runnerRecord();
    failNthRenameSave(2);
    $plan = new RenamePlan(steps: [
        new RenameStep('one', ["insert into log values ('1')"], ["insert into log values ('u1')"]),
        new RenameStep('two', ['not valid sql'], []),
    ]);

    expect(fn () => (new RenameRunner)->run($db, $plan, $record))->toThrow(RenameFailed::class);
    expect(runnerLog($db))->toBe(['1', 'u1'])
        ->and($record->error)->toStartWith('Step 2 (two): ');
});

it('fails the undo when its check throws, without running its SQL', function () {
    $db = runnerDb();
    $record = runnerRecord();
    $plan = new RenamePlan(steps: [
        new RenameStep('one', ["insert into log values ('1')"], ["insert into log values ('u1')"], undoCheck: function () {
            throw new RuntimeException('b still holds objects');
        }),
        new RenameStep('two', ['not valid sql'], []),
    ]);

    try {
        (new RenameRunner)->run($db, $plan, $record);
        $this->fail('expected RenameFailed');
    } catch (RenameFailed $e) {
        expect($e->undone)->toBeFalse()->and($e->undoFailedStep)->toBe(1)->and($e->undoFailure)->toBe('b still holds objects');
    }

    expect(runnerLog($db))->toBe(['1'])
        ->and($record->fresh()->status)->toBe(DatabaseRenameStatus::UndoFailed);
});
