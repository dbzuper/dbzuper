<?php

use App\Database\Admin\DatabaseAdmin;
use App\Database\Admin\RenamePlan;
use App\Database\Admin\RenameRunner;
use App\Database\Admin\RenameStep;
use App\Database\ConnectionFactory;
use App\Database\DriverRegistry;
use App\Enums\DatabaseRenameStatus;
use App\Enums\DriverName;
use App\Models\DatabaseRename;
use App\Models\SavedConnection;
use Illuminate\Database\Connection;
use Tests\Support\Engines;

const REN_OLD = 'dbzuper_test_ren';
const REN_NEW = 'dbzuper_test_ren_new';
const REN_OTHER = 'dbzuper_test_ren_other';
const REN_DEFINER = 'dbzuper_test_ren_definer';
const REN_LOGIN = 'dbzuper_test_ren_login';

function renCleanup(string $engine): void
{
    $pdo = Engines::serverPdo($engine);
    foreach ([REN_OLD, REN_NEW, REN_OTHER, 'DBZUPER_TEST_REN'] as $db) {
        $pdo->exec("drop database if exists `{$db}`");
    }
    foreach ([REN_DEFINER, REN_LOGIN] as $user) {
        $pdo->exec("drop user if exists '{$user}'@'%'");
    }
}

/** The fixture: two tables + FK, a view on a view, a trigger, a procedure, a function and a disabled event. */
function renFixture(string $engine): void
{
    $pdo = Engines::serverPdo($engine);
    $d = REN_OLD;
    foreach ([
        "create database `{$d}` character set utf8mb4 collate utf8mb4_bin",
        "create table `{$d}`.customers (id int primary key, name varchar(20))",
        "create table `{$d}`.orders (id int primary key, customer_id int, total int, foreign key (customer_id) references `{$d}`.customers(id))",
        "create view `{$d}`.v_orders as select id, total from `{$d}`.orders",
        "create view `{$d}`.v_big as select id from `{$d}`.v_orders where total > 10",
        "create trigger `{$d}`.trg_orders before insert on `{$d}`.orders for each row set new.total = coalesce(new.total, 0) + 1",
        "create procedure `{$d}`.p_count() select count(*) as n from `{$d}`.`orders`",
        "create function `{$d}`.f_double(x int) returns int deterministic return x * 2",
        "create event `{$d}`.e_tick on schedule every 1 day disable do delete from `{$d}`.orders where id < 0",
    ] as $sql) {
        $pdo->exec($sql);
    }
}

/** Runs $fn with the admin and a server-level connection (no default database), optionally as another login. */
function renOnServer(string $engine, callable $fn, array $overrides = []): mixed
{
    $driver = app(DriverRegistry::class)->for(DriverName::from($engine));
    $saved = Engines::savedConnection($engine, array_merge(['database' => null], $overrides))->forMaintenance('');

    return app(ConnectionFactory::class)->using($saved, fn (Connection $db) => $fn($driver->databaseAdmin(), $db));
}

function renPlan(string $engine, string $old = REN_OLD, string $new = REN_NEW, array $overrides = []): RenamePlan
{
    return renOnServer($engine, fn (DatabaseAdmin $admin, Connection $db) => $admin->planRename($db, $old, $new), $overrides);
}

/** Statements of a step other than session settings. */
function renEffectful(RenameStep $step): array
{
    return array_values(array_filter($step->sql, fn (string $sql) => ! preg_match('/^SET SESSION /i', $sql)));
}

beforeEach(function () {
    $this->cleanupEngine = null;
});

afterEach(function () {
    if ($this->cleanupEngine !== null) {
        renCleanup($this->cleanupEngine);
    }
});

function renStart(string $engine): void
{
    Engines::skipUnlessAvailable($engine);
    test()->cleanupEngine = $engine;
    renCleanup($engine);
}

it('inventories the database and plans one RENAME TABLE', function (string $engine) {
    renStart($engine);
    renFixture($engine);

    $plan = renPlan($engine);

    expect($plan->blockers)->toBe([])
        ->and($plan->inventory)->toBe(['tables' => 2, 'views' => 2, 'triggers' => 1, 'procedures' => 1, 'functions' => 1, 'events' => 1]);

    $renames = array_values(array_filter($plan->sql(), fn (string $sql) => str_starts_with($sql, 'RENAME TABLE')));
    expect($renames)->toHaveCount(1)
        ->and($renames[0])->toContain('`'.REN_OLD.'`.`orders` TO `'.REN_NEW.'`.`orders`')
        ->and($renames[0])->toContain('`'.REN_OLD.'`.`customers` TO `'.REN_NEW.'`.`customers`');

    $procedure = collect($plan->sql())->first(fn (string $sql) => str_contains($sql, 'PROCEDURE `'.REN_NEW.'`.`p_count`'));
    expect($procedure)->toContain('`'.REN_NEW.'`.`orders`')
        ->and($procedure)->not->toContain('`'.REN_OLD.'`.`orders`');

    expect($plan->steps[0]->sql)->toBe(['SET SESSION lock_wait_timeout = 10'])
        ->and($plan->steps[1]->sql)->toBe(['CREATE DATABASE `'.REN_NEW.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'])
        ->and($plan->steps[1]->undo)->toBe(['DROP DATABASE `'.REN_NEW.'`'])
        ->and($plan->steps[count($plan->steps) - 1]->sql)->toBe(['DROP DATABASE `'.REN_OLD.'`'])
        ->and($plan->steps[count($plan->steps) - 1]->check)->not->toBeNull();

    foreach (array_slice($plan->steps, 1) as $step) {
        expect(renEffectful($step))->toHaveCount(1, $step->label);
    }
    foreach (array_slice($plan->steps, 1, -1) as $step) {
        expect(array_values(array_filter($step->undo, fn (string $sql) => ! preg_match('/^SET SESSION /i', $sql))))->toHaveCount(1, $step->label);
    }

    $kinds = array_column($plan->definitions, 'kind');
    expect($kinds)->toContain('database', 'view', 'trigger', 'procedure', 'function', 'event');
    $trigger = collect($plan->definitions)->firstWhere('kind', 'trigger');
    expect($trigger['sql'])->toContain('sql_mode');

    expect(collect($plan->warnings)->first(fn ($w) => str_contains($w, 'p_count')))->not->toBeNull()
        ->and($plan->warnings)->toContain('Stop writes to this database before renaming: its triggers are off for a moment during the move.');
})->with(['mysql', 'mariadb']);

it('renames the database end to end, keeping definers, status and behaviour', function (string $engine) {
    renStart($engine);
    renFixture($engine);
    $pdo = Engines::serverPdo($engine);
    $pdo->exec('insert into `'.REN_OLD."`.customers values (1, 'a')");
    $pdo->exec('insert into `'.REN_OLD.'`.orders (id, customer_id, total) values (1, 1, 50)');

    $server = SavedConnection::factory()->create(['database' => '']);
    $record = DatabaseRename::create([
        'saved_connection_id' => $server->id, 'user_id' => $server->user_id,
        'old_name' => REN_OLD, 'new_name' => REN_NEW, 'status' => DatabaseRenameStatus::Running,
    ]);

    renOnServer($engine, function (DatabaseAdmin $admin, Connection $db) use ($record) {
        $plan = $admin->planRename($db, REN_OLD, REN_NEW);
        expect($plan->blockers)->toBe([]);
        (new RenameRunner)->run($db, $plan, $record);
    });

    expect($record->fresh()->status)->toBe(DatabaseRenameStatus::Done);
    $exists = fn (string $name) => (bool) $pdo->query("select count(*) from information_schema.SCHEMATA where SCHEMA_NAME = '{$name}'")->fetchColumn();
    expect($exists(REN_OLD))->toBeFalse()
        ->and($exists(REN_NEW))->toBeTrue();

    $n = REN_NEW;
    $pdo->exec("insert into `{$n}`.orders (id, customer_id, total) values (2, 1, 20)");
    expect((int) $pdo->query("select total from `{$n}`.orders where id = 2")->fetchColumn())->toBe(21)
        ->and($pdo->query("select id from `{$n}`.v_big order by id")->fetchAll(PDO::FETCH_COLUMN))->toBe([1, 2])
        ->and((int) $pdo->query("call `{$n}`.p_count()")->fetchColumn())->toBe(2)
        ->and((int) $pdo->query("select `{$n}`.f_double(4)")->fetchColumn())->toBe(8)
        ->and($pdo->query("select STATUS from information_schema.EVENTS where EVENT_SCHEMA = '{$n}' and EVENT_NAME = 'e_tick'")->fetchColumn())->toBe('DISABLED')
        ->and($pdo->query("select DEFINER from information_schema.ROUTINES where ROUTINE_SCHEMA = '{$n}' and ROUTINE_NAME = 'p_count'")->fetchColumn())->toBe('root@%')
        ->and($pdo->query("select DEFAULT_COLLATION_NAME from information_schema.SCHEMATA where SCHEMA_NAME = '{$n}'")->fetchColumn())->toBe('utf8mb4_bin');
})->with(['mysql', 'mariadb']);

it('plans only create and drop for an empty database', function (string $engine) {
    renStart($engine);
    Engines::serverPdo($engine)->exec('create database `'.REN_OLD.'` character set utf8mb4 collate utf8mb4_bin');

    $plan = renPlan($engine);

    expect($plan->blockers)->toBe([])
        ->and($plan->inventory)->toBe(['tables' => 0, 'views' => 0, 'triggers' => 0, 'procedures' => 0, 'functions' => 0, 'events' => 0])
        ->and($plan->sql())->toBe([
            'SET SESSION lock_wait_timeout = 10',
            'CREATE DATABASE `'.REN_NEW.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin',
            'DROP DATABASE `'.REN_OLD.'`',
        ]);
})->with(['mysql', 'mariadb']);

it('moves MariaDB sequences with RENAME TABLE', function () {
    renStart('mariadb');
    $pdo = Engines::serverPdo('mariadb');
    $pdo->exec('create database `'.REN_OLD.'`');
    $pdo->exec('create sequence `'.REN_OLD.'`.seq_ids');

    $plan = renPlan('mariadb');

    expect($plan->inventory['tables'])->toBe(1)
        ->and(collect($plan->sql())->first(fn (string $sql) => str_starts_with($sql, 'RENAME TABLE')))
        ->toBe('RENAME TABLE `'.REN_OLD.'`.`seq_ids` TO `'.REN_NEW.'`.`seq_ids`');
});

it('blocks when the target database exists', function (string $engine) {
    renStart($engine);
    renFixture($engine);
    Engines::serverPdo($engine)->exec('create database `'.REN_NEW.'`');

    $blockers = renPlan($engine)->blockers;

    expect($blockers)->toHaveCount(1)
        ->and($blockers[0])->toContain('already exists');
})->with(['mysql', 'mariadb']);

it('blocks a case-only rename when the server folds database names', function (string $engine) {
    renStart($engine);
    $pdo = Engines::serverPdo($engine);
    if ((int) $pdo->query('select @@lower_case_table_names')->fetchColumn() === 0) {
        test()->markTestSkipped('The test server keeps database name case (lower_case_table_names = 0).');
    }
    $pdo->exec('create database `'.REN_OLD.'`');

    $blockers = renPlan($engine, REN_OLD, strtoupper(REN_OLD))->blockers;

    expect($blockers)->toHaveCount(1)
        ->and($blockers[0])->toContain('already exists');
})->with(['mysql', 'mariadb']);

it('blocks when an object has another definer and the login cannot set definers', function (string $engine) {
    renStart($engine);
    $pdo = Engines::serverPdo($engine);
    $d = REN_OLD;
    $definer = "'".REN_DEFINER."'@'%'";
    $login = "'".REN_LOGIN."'@'%'";
    foreach ([
        "create database `{$d}`",
        "create table `{$d}`.customers (id int primary key, name varchar(20))",
        "create user {$definer} identified by 'secret'",
        "grant all on `{$d}`.* to {$definer}",
        "create user {$login} identified by 'secret'",
        "grant all on `dbzuper\_test\_ren%`.* to {$login}",
        "create definer = {$definer} trigger `{$d}`.trg_customers before insert on `{$d}`.customers for each row set new.name = upper(new.name)",
        "create definer = {$login} procedure `{$d}`.p_mine() select 1",
    ] as $sql) {
        $pdo->exec($sql);
    }

    $plan = renPlan($engine, overrides: ['username' => REN_LOGIN, 'password' => 'secret']);

    expect($plan->inventory)->toMatchArray(['tables' => 1, 'triggers' => 1, 'procedures' => 1])
        ->and($plan->blockers)->toHaveCount(1)
        ->and($plan->blockers[0])->toContain('trg_customers')
        ->and($plan->blockers[0])->toContain($engine === 'mysql' ? 'SET_ANY_DEFINER' : 'SUPER')
        ->and($plan->blockers[0])->not->toContain('p_mine');
})->with(['mysql', 'mariadb']);

it('blocks when the login lacks a privilege the objects need', function (string $engine) {
    renStart($engine);
    renFixture($engine);
    $pdo = Engines::serverPdo($engine);
    $login = "'".REN_LOGIN."'@'%'";
    $pdo->exec("create user {$login} identified by 'secret'");
    $pdo->exec("grant all on `dbzuper\_test\_ren%`.* to {$login}");
    $pdo->exec("revoke create routine on `dbzuper\_test\_ren%`.* from {$login}");
    $pdo->exec($engine === 'mysql'
        ? "grant set_any_definer, show_routine on *.* to {$login}"
        : "grant set user, show create routine on *.* to {$login}");

    $blockers = renPlan($engine, overrides: ['username' => REN_LOGIN, 'password' => 'secret'])->blockers;

    expect($blockers)->toHaveCount(1)
        ->and($blockers[0])->toContain('CREATE ROUTINE')
        ->and($blockers[0])->toContain('p_count');
})->with(['mysql', 'mariadb']);

it('blocks while another session uses the database', function (string $engine) {
    renStart($engine);
    renFixture($engine);
    $p = Engines::params($engine);
    $other = new PDO("mysql:host={$p['host']};port={$p['port']};dbname=".REN_OLD, $p['username'], $p['password']);
    $other->query('select 1');

    $blockers = renPlan($engine)->blockers;
    unset($other);

    expect($blockers)->toHaveCount(1)
        ->and($blockers[0])->toContain('1 other session');
})->with(['mysql', 'mariadb']);

it('warns about grants and about objects in other databases that mention the old name', function (string $engine) {
    renStart($engine);
    renFixture($engine);
    $pdo = Engines::serverPdo($engine);
    $pdo->exec("create user '".REN_LOGIN."'@'%' identified by 'secret'");
    $pdo->exec('grant select on `'.REN_OLD."`.* to '".REN_LOGIN."'@'%'");
    $pdo->exec('create database `'.REN_OTHER.'`');
    $pdo->exec('create view `'.REN_OTHER.'`.v_remote as select id from `'.REN_OLD.'`.orders');

    $warnings = renPlan($engine)->warnings;

    expect(collect($warnings)->first(fn ($w) => str_starts_with($w, "User grants on this database won't move to the new name.") && str_contains($w, REN_LOGIN)))->not->toBeNull()
        ->and(collect($warnings)->first(fn ($w) => str_contains($w, REN_OTHER.'.v_remote')))->not->toBeNull();
})->with(['mysql', 'mariadb']);

it('blocks when the old database does not exist', function (string $engine) {
    renStart($engine);

    $blockers = renPlan($engine)->blockers;

    expect($blockers)->toHaveCount(1)
        ->and($blockers[0])->toContain('does not exist');
})->with(['mysql', 'mariadb']);
