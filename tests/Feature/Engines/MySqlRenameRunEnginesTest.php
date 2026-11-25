<?php

use App\Database\Admin\DatabaseAdmin;
use App\Database\Admin\RenameFailed;
use App\Database\Admin\RenamePlan;
use App\Database\Admin\RenameRunner;
use App\Database\Admin\RenameStep;
use App\Enums\DatabaseRenameStatus;
use App\Models\DatabaseRename;
use App\Models\SavedConnection;
use Illuminate\Database\Connection;
use Tests\Support\Engines;
use Tests\Support\MySqlRename;

beforeEach(function () {
    $this->cleanupEngine = null;
});

afterEach(function () {
    if ($this->cleanupEngine !== null) {
        MySqlRename::cleanup($this->cleanupEngine);
    }
});

function runRecord(string $old, string $new): DatabaseRename
{
    $server = SavedConnection::factory()->create(['database' => '']);

    return DatabaseRename::create([
        'saved_connection_id' => $server->id, 'user_id' => $server->user_id,
        'old_name' => $old, 'new_name' => $new, 'status' => DatabaseRenameStatus::Running,
    ]);
}

/**
 * Plans the rename and runs it on one connection, $edit changing the plan first. Returns the failure, or null when
 * the rename finished.
 *
 * @param  (callable(RenamePlan): RenamePlan)|null  $edit
 */
function runRename(string $engine, DatabaseRename $record, ?callable $edit = null, ?RenamePlan $plan = null): ?RenameFailed
{
    return MySqlRename::onServer($engine, function (DatabaseAdmin $admin, Connection $db) use ($record, $edit, $plan) {
        $plan ??= $admin->planRename($db, $record->old_name, $record->new_name);
        expect($plan->blockers)->toBe([]);
        if ($edit !== null) {
            $plan = $edit($plan);
        }
        try {
            (new RenameRunner)->run($db, $plan, $record);
        } catch (RenameFailed $e) {
            return $e;
        }

        return null;
    });
}

/** $plan with $step inserted after step $after (1-based). */
function runInsertAfter(RenamePlan $plan, int $after, RenameStep $step): RenamePlan
{
    $steps = $plan->steps;
    array_splice($steps, $after, 0, [$step]);

    return new RenamePlan($plan->inventory, $plan->blockers, $plan->warnings, $steps, $plan->definitions);
}

function runExists(PDO $pdo, string $database): bool
{
    $statement = $pdo->prepare('select count(*) from information_schema.SCHEMATA where SCHEMA_NAME = ?');
    $statement->execute([$database]);

    return (bool) $statement->fetchColumn();
}

/** @return list<array<string, mixed>> */
function runRows(PDO $pdo, string $sql, array $bindings = []): array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($bindings);
    $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
    $statement->closeCursor();

    return $rows;
}

/**
 * Everything that must survive an undo unchanged: database defaults, each table's definition (foreign keys
 * included) and rows, and the SHOW CREATE output, definer, sql_mode and status of every view, trigger, routine and
 * event.
 *
 * @return array<string, mixed>
 */
function runSnapshot(PDO $pdo, string $database): array
{
    $q = MySqlRename::q($database);
    $in = fn (string $name) => $q.'.'.MySqlRename::q($name);
    $snapshot = ['schema' => runRows($pdo, 'select DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME from information_schema.SCHEMATA where SCHEMA_NAME = ?', [$database])];

    foreach (runRows($pdo, 'select TABLE_NAME, TABLE_TYPE from information_schema.TABLES where TABLE_SCHEMA = ? order by TABLE_NAME', [$database]) as $t) {
        $name = $t['TABLE_NAME'];
        if ($t['TABLE_TYPE'] === 'VIEW') {
            $snapshot["view {$name}"] = runRows($pdo, 'show create view '.$in($name))[0]['Create View'];

            continue;
        }
        $create = runRows($pdo, 'show create table '.$in($name))[0]['Create Table'];
        $snapshot["table {$name}"] = [preg_replace('/ AUTO_INCREMENT=\d+/', '', $create), runRows($pdo, 'select * from '.$in($name).' order by 1')];
    }
    // Not SHOW CREATE TRIGGER: MariaDB keeps a trigger's statement as written, and the recreated one names the
    // trigger and table fully quoted. information_schema holds everything that defines the trigger.
    foreach (runRows($pdo, 'select TRIGGER_NAME, EVENT_MANIPULATION, EVENT_OBJECT_TABLE, ACTION_ORDER, ACTION_TIMING, ACTION_STATEMENT, DEFINER, SQL_MODE,
        CHARACTER_SET_CLIENT, COLLATION_CONNECTION, DATABASE_COLLATION from information_schema.TRIGGERS where TRIGGER_SCHEMA = ? order by TRIGGER_NAME', [$database]) as $t) {
        $snapshot["trigger {$t['TRIGGER_NAME']}"] = [$t];
    }
    foreach (runRows($pdo, 'select TABLE_NAME, DEFINER, SECURITY_TYPE, CHARACTER_SET_CLIENT, COLLATION_CONNECTION from information_schema.VIEWS where TABLE_SCHEMA = ? order by TABLE_NAME', [$database]) as $v) {
        $snapshot["view {$v['TABLE_NAME']} context"] = $v;
    }
    foreach (runRows($pdo, 'select ROUTINE_NAME, ROUTINE_TYPE, DEFINER, SQL_MODE, CHARACTER_SET_CLIENT, COLLATION_CONNECTION, DATABASE_COLLATION from information_schema.ROUTINES where ROUTINE_SCHEMA = ? order by ROUTINE_NAME', [$database]) as $r) {
        $type = $r['ROUTINE_TYPE'];
        $snapshot["{$type} {$r['ROUTINE_NAME']}"] = [$r, runRows($pdo, "show create {$type} ".$in($r['ROUTINE_NAME']))[0]['Create '.ucfirst(strtolower($type))]];
    }
    foreach (runRows($pdo, 'select EVENT_NAME, DEFINER, STATUS, SQL_MODE, TIME_ZONE, CHARACTER_SET_CLIENT, COLLATION_CONNECTION, DATABASE_COLLATION from information_schema.EVENTS where EVENT_SCHEMA = ? order by EVENT_NAME', [$database]) as $e) {
        $snapshot["event {$e['EVENT_NAME']}"] = [$e, runRows($pdo, 'show create event '.$in($e['EVENT_NAME']))[0]['Create Event']];
    }

    return $snapshot;
}

/** The fixture's objects work in $database: FK enforced, views select, trigger fires, routines run, event disabled. */
function runBehaves(PDO $pdo, string $database, string $context = ''): void
{
    $d = MySqlRename::q($database);
    $because = $context === '' ? $database : "{$database} ({$context})";

    $pdo->exec("insert into {$d}.orders (id, customer_id, total) values (99, 1, 20)");
    expect((int) runRows($pdo, "select total from {$d}.orders where id = 99")[0]['total'])->toBe(21, "trigger fires in {$because}");
    expect(array_map('intval', array_column(runRows($pdo, "select id from {$d}.v_big order by id"), 'id')))->toBe([1, 99], "views select in {$because}");
    expect((int) runRows($pdo, "call {$d}.p_count()")[0]['n'])->toBe(2, "procedure runs in {$because}");
    $pdo->exec("delete from {$d}.orders where id = 99");

    expect((int) array_values(runRows($pdo, "select {$d}.f_double(4) as v")[0])[0])->toBe(8, "function runs in {$because}");
    expect(runRows($pdo, 'select STATUS from information_schema.EVENTS where EVENT_SCHEMA = ? and EVENT_NAME = ?', [$database, 'e_tick'])[0]['STATUS'] ?? null)
        ->toBe('DISABLED', "event exists and is disabled in {$because}");

    $violated = false;
    try {
        $pdo->exec("insert into {$d}.orders (id, customer_id, total) values (98, 999, 1)");
    } catch (PDOException) {
        $violated = true;
    }
    expect($violated)->toBeTrue("foreign key enforced in {$because}");
}

function runSeed(PDO $pdo, string $database): void
{
    $d = MySqlRename::q($database);
    $pdo->exec("insert into {$d}.customers values (1, 'a'), (2, 'b')");
    $pdo->exec("insert into {$d}.orders (id, customer_id, total) values (1, 1, 50)");
}

/** Objects defined by another account (created by root): a procedure and an invoker view. */
function runForeignDefiner(PDO $pdo, string $database): void
{
    $definer = "'".MySqlRename::FOREIGN_DEFINER."'@'%'";
    $d = MySqlRename::q($database);
    $pdo->exec("create user {$definer} identified by 'secret'");
    $pdo->exec("create definer = {$definer} procedure {$d}.p_def() select 1 as one");
    $pdo->exec("create definer = {$definer} sql security invoker view {$d}.v_def as select id from {$d}.customers");
}

it('renames the database end to end, keeping data, definers, status and behaviour', function (string $engine) {
    MySqlRename::start($engine);
    MySqlRename::fixture($engine);
    $pdo = Engines::serverPdo($engine);
    runSeed($pdo, MySqlRename::OLD);
    runForeignDefiner($pdo, MySqlRename::OLD);
    $before = runSnapshot($pdo, MySqlRename::OLD);
    $record = runRecord(MySqlRename::OLD, MySqlRename::NEW);

    expect(runRename($engine, $record))->toBeNull();

    expect($record->fresh()->status)->toBe(DatabaseRenameStatus::Done)
        ->and(runExists($pdo, MySqlRename::OLD))->toBeFalse()
        ->and(runExists($pdo, MySqlRename::NEW))->toBeTrue();

    $after = runSnapshot($pdo, MySqlRename::NEW);
    expect(array_keys($after))->toBe(array_keys($before))
        ->and($after['schema'])->toBe($before['schema'])
        ->and($after['table customers'])->toBe($before['table customers'])
        ->and($after['table orders'][1])->toBe($before['table orders'][1])
        ->and($after['table orders'][0])->toContain('FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`)')
        ->and($after['PROCEDURE p_count'][1])->toContain(MySqlRename::q(MySqlRename::NEW).'.`orders`')
        ->and($after['PROCEDURE p_def'][0]['DEFINER'])->toBe(MySqlRename::FOREIGN_DEFINER.'@%')
        ->and($after['view v_def'])->toContain('`'.MySqlRename::FOREIGN_DEFINER.'`@`%`')
        ->and($after['PROCEDURE p_count'][0]['DEFINER'])->toBe($before['PROCEDURE p_count'][0]['DEFINER'])
        ->and($after['trigger trg_orders'][0])->toBe($before['trigger trg_orders'][0])
        ->and($after['event e_tick'][0])->toBe($before['event e_tick'][0]);
    runBehaves($pdo, MySqlRename::NEW);
})->with(['mysql', 'mariadb']);

it('renames between names that need quoting', function (string $engine) {
    MySqlRename::start($engine);
    MySqlRename::fixture($engine, MySqlRename::ODD_OLD);
    $pdo = Engines::serverPdo($engine);
    runSeed($pdo, MySqlRename::ODD_OLD);
    $record = runRecord(MySqlRename::ODD_OLD, MySqlRename::ODD_NEW);

    expect(runRename($engine, $record))->toBeNull();

    expect($record->fresh()->status)->toBe(DatabaseRenameStatus::Done)
        ->and(runExists($pdo, MySqlRename::ODD_OLD))->toBeFalse()
        ->and(runExists($pdo, MySqlRename::ODD_NEW))->toBeTrue();
    runBehaves($pdo, MySqlRename::ODD_NEW);
    expect(runRows($pdo, 'show create event '.MySqlRename::q(MySqlRename::ODD_NEW).'.e_tick')[0]['Create Event'])
        ->toContain('delete from '.MySqlRename::q(MySqlRename::ODD_NEW).'.orders')
        ->not->toContain(MySqlRename::ODD_OLD);
})->with(['mysql', 'mariadb']);

it('renames a database with a table and a view column named like it', function (string $engine) {
    MySqlRename::start($engine);
    MySqlRename::fixture($engine);
    $pdo = Engines::serverPdo($engine);
    runSeed($pdo, MySqlRename::OLD);
    $d = MySqlRename::q(MySqlRename::OLD);
    $pdo->exec("create view {$d}.v_named as select id as {$d} from {$d}.orders");
    $pdo->exec("create table {$d}.{$d} (id int primary key)");
    $pdo->exec("insert into {$d}.{$d} values (5)");
    $pdo->exec("create view {$d}.v_self as select {$d}.id from {$d}.{$d}");
    $record = runRecord(MySqlRename::OLD, MySqlRename::NEW);

    expect(runRename($engine, $record))->toBeNull();

    $n = MySqlRename::q(MySqlRename::NEW);
    expect($record->fresh()->status)->toBe(DatabaseRenameStatus::Done)
        ->and(runExists($pdo, MySqlRename::OLD))->toBeFalse()
        ->and(runRows($pdo, "select id from {$n}.v_self"))->toBe([['id' => 5]])
        ->and(count(runRows($pdo, "select * from {$n}.v_named")))->toBe(count(runRows($pdo, "select id from {$n}.orders")));
    runBehaves($pdo, MySqlRename::NEW);
})->with(['mysql', 'mariadb']);

it('moves a table created after the first plan, because the rename plans again', function (string $engine) {
    MySqlRename::start($engine);
    MySqlRename::fixture($engine);
    $pdo = Engines::serverPdo($engine);
    runSeed($pdo, MySqlRename::OLD);

    $first = MySqlRename::plan($engine);
    $pdo->exec('create table '.MySqlRename::q(MySqlRename::OLD).'.late (id int primary key)');
    $pdo->exec('insert into '.MySqlRename::q(MySqlRename::OLD).'.late values (7)');
    $record = runRecord(MySqlRename::OLD, MySqlRename::NEW);

    $moves = fn (RenamePlan $plan) => collect($plan->sql())->first(fn (string $sql) => str_starts_with($sql, 'RENAME TABLE'));
    expect($moves($first))->not->toContain('`late`');

    expect(runRename($engine, $record))->toBeNull();

    expect($record->fresh()->status)->toBe(DatabaseRenameStatus::Done)
        ->and(runExists($pdo, MySqlRename::OLD))->toBeFalse()
        ->and(runRows($pdo, 'select id from '.MySqlRename::q(MySqlRename::NEW).'.late'))->toBe([['id' => 7]]);
    runBehaves($pdo, MySqlRename::NEW);
})->with(['mysql', 'mariadb']);

it('undoes a stale plan that would leave a new table behind in the old database', function (string $engine) {
    MySqlRename::start($engine);
    MySqlRename::fixture($engine);
    $pdo = Engines::serverPdo($engine);
    runSeed($pdo, MySqlRename::OLD);

    $stale = MySqlRename::plan($engine);
    $pdo->exec('create table '.MySqlRename::q(MySqlRename::OLD).'.late (id int primary key)');
    $before = runSnapshot($pdo, MySqlRename::OLD);
    $record = runRecord(MySqlRename::OLD, MySqlRename::NEW);

    $failure = runRename($engine, $record, plan: $stale);

    expect($failure)->not->toBeNull()
        ->and($failure->step)->toBe(count($stale->steps))
        ->and($failure->failure)->toContain('still holds objects')
        ->and($failure->failure)->toContain('table late')
        ->and($failure->undone)->toBeTrue()
        ->and($record->fresh()->status)->toBe(DatabaseRenameStatus::Failed)
        ->and(runExists($pdo, MySqlRename::NEW))->toBeFalse()
        ->and(runSnapshot($pdo, MySqlRename::OLD))->toBe($before);
    runBehaves($pdo, MySqlRename::OLD);
})->with(['mysql', 'mariadb']);

it('does not drop the new database in the undo once something else is in it', function (string $engine) {
    MySqlRename::start($engine);
    MySqlRename::fixture($engine);
    $pdo = Engines::serverPdo($engine);
    $before = runSnapshot($pdo, MySqlRename::OLD);
    $record = runRecord(MySqlRename::OLD, MySqlRename::NEW);

    // After "Create database new", someone else puts a table there, and the next step fails.
    $failure = runRename($engine, $record, fn (RenamePlan $plan) => runInsertAfter($plan, 2, new RenameStep(
        'Injected failure', [], [], function (Connection $db) {
            $db->statement('create table '.MySqlRename::q(MySqlRename::NEW).'.outsider (id int)');
            throw new RuntimeException('injected');
        },
    )));

    expect($failure)->not->toBeNull()
        ->and($failure->undone)->toBeFalse()
        ->and($failure->undoFailedStep)->toBe(2)
        ->and($failure->undoFailure)->toBe(MySqlRename::NEW.' still holds objects, so it was not dropped: table outsider')
        ->and($record->fresh()->status)->toBe(DatabaseRenameStatus::UndoFailed)
        ->and(runRows($pdo, 'select count(*) as n from '.MySqlRename::q(MySqlRename::NEW).'.outsider'))->toBe([['n' => 0]])
        ->and(runSnapshot($pdo, MySqlRename::OLD))->toBe($before);
})->with(['mysql', 'mariadb']);

it('restores the old database exactly when the rename fails after any step', function (string $engine) {
    MySqlRename::start($engine);
    MySqlRename::fixture($engine);
    $pdo = Engines::serverPdo($engine);
    runSeed($pdo, MySqlRename::OLD);
    runForeignDefiner($pdo, MySqlRename::OLD);
    $before = runSnapshot($pdo, MySqlRename::OLD);
    $original = MySqlRename::plan($engine);
    expect($original->blockers)->toBe([]);
    $count = count($original->steps);

    // After the last step the old database is gone and the rename is done: nothing is left to fail.
    for ($k = 1; $k < $count; $k++) {
        $label = $original->steps[$k - 1]->label;
        $context = "failure after step {$k} ({$label})";
        $record = runRecord(MySqlRename::OLD, MySqlRename::NEW);

        $failure = runRename($engine, $record, fn (RenamePlan $plan) => runInsertAfter($plan, $k, new RenameStep(
            'Injected failure', [], [], function () {
                throw new RuntimeException('injected');
            },
        )));

        expect($failure)->not->toBeNull($context)
            ->and($failure->step)->toBe($k + 1, $context)
            ->and($failure->undone)->toBeTrue($context.': '.$failure->getMessage().' '.$failure->undoFailure)
            ->and($record->fresh()->status)->toBe(DatabaseRenameStatus::Failed, $context)
            ->and(runExists($pdo, MySqlRename::NEW))->toBeFalse($context)
            ->and(runSnapshot($pdo, MySqlRename::OLD))->toBe($before, $context)
            ->and(MySqlRename::plan($engine)->sql())->toBe($original->sql(), $context);
        runBehaves($pdo, MySqlRename::OLD, $context);
    }
})->with(['mysql', 'mariadb']);

it('restores the old database when a step of the plan itself fails', function (string $engine, string $conflict, string $failing) {
    MySqlRename::start($engine);
    MySqlRename::fixture($engine);
    $pdo = Engines::serverPdo($engine);
    runSeed($pdo, MySqlRename::OLD);
    $before = runSnapshot($pdo, MySqlRename::OLD);
    $record = runRecord(MySqlRename::OLD, MySqlRename::NEW);
    $slot = MySqlRename::q(MySqlRename::NEW).'.'.MySqlRename::q($conflict);

    // Something else takes a name in the new database just before the plan needs it.
    $failure = runRename($engine, $record, function (RenamePlan $plan) use ($failing, $slot) {
        $at = collect($plan->steps)->search(fn (RenameStep $step) => str_starts_with($step->label, $failing));
        expect($at)->toBeInt();

        return runInsertAfter($plan, $at, new RenameStep('Take the name', ["create table {$slot} (id int)"], ["drop table {$slot}"]));
    });

    expect($failure)->not->toBeNull()
        ->and($failure->label)->toStartWith($failing)
        ->and($failure->failure)->toContain('exists')
        ->and($failure->undone)->toBeTrue()
        ->and($record->fresh()->status)->toBe(DatabaseRenameStatus::Failed)
        ->and(runExists($pdo, MySqlRename::NEW))->toBeFalse()
        ->and(runSnapshot($pdo, MySqlRename::OLD))->toBe($before);
    runBehaves($pdo, MySqlRename::OLD);
})->with(['mysql', 'mariadb'])->with([
    'a table name, when the tables move' => ['orders', 'Move 2 tables'],
    'a view name, when the view is created' => ['v_orders', 'Create view '.MySqlRename::NEW.'.v_orders'],
]);
