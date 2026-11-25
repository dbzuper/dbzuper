<?php

use App\Database\Admin\RenameStep;
use Tests\Support\Engines;
use Tests\Support\MySqlRename;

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
        MySqlRename::cleanup($this->cleanupEngine);
    }
});

it('inventories the database and plans one RENAME TABLE', function (string $engine) {
    MySqlRename::start($engine);
    MySqlRename::fixture($engine);

    $plan = MySqlRename::plan($engine);

    expect($plan->blockers)->toBe([])
        ->and($plan->inventory)->toBe(['tables' => 2, 'views' => 2, 'triggers' => 1, 'procedures' => 1, 'functions' => 1, 'events' => 1]);

    $renames = array_values(array_filter($plan->sql(), fn (string $sql) => str_starts_with($sql, 'RENAME TABLE')));
    expect($renames)->toHaveCount(1)
        ->and($renames[0])->toContain('`'.MySqlRename::OLD.'`.`orders` TO `'.MySqlRename::NEW.'`.`orders`')
        ->and($renames[0])->toContain('`'.MySqlRename::OLD.'`.`customers` TO `'.MySqlRename::NEW.'`.`customers`');

    $procedure = collect($plan->sql())->first(fn (string $sql) => str_contains($sql, 'PROCEDURE `'.MySqlRename::NEW.'`.`p_count`'));
    expect($procedure)->toContain('`'.MySqlRename::NEW.'`.`orders`')
        ->and($procedure)->not->toContain('`'.MySqlRename::OLD.'`.`orders`');

    expect($plan->steps[0]->sql)->toBe(['SET SESSION lock_wait_timeout = 10'])
        ->and($plan->steps[1]->sql)->toBe(['CREATE DATABASE `'.MySqlRename::NEW.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'])
        ->and($plan->steps[1]->undo)->toBe(['DROP DATABASE `'.MySqlRename::NEW.'`'])
        ->and($plan->steps[count($plan->steps) - 1]->sql)->toBe(['DROP DATABASE `'.MySqlRename::OLD.'`'])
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

it('plans only create and drop for an empty database', function (string $engine) {
    MySqlRename::start($engine);
    Engines::serverPdo($engine)->exec('create database `'.MySqlRename::OLD.'` character set utf8mb4 collate utf8mb4_bin');

    $plan = MySqlRename::plan($engine);

    expect($plan->blockers)->toBe([])
        ->and($plan->inventory)->toBe(['tables' => 0, 'views' => 0, 'triggers' => 0, 'procedures' => 0, 'functions' => 0, 'events' => 0])
        ->and($plan->sql())->toBe([
            'SET SESSION lock_wait_timeout = 10',
            'CREATE DATABASE `'.MySqlRename::NEW.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin',
            'DROP DATABASE `'.MySqlRename::OLD.'`',
        ]);
})->with(['mysql', 'mariadb']);

it('moves MariaDB sequences with RENAME TABLE', function () {
    MySqlRename::start('mariadb');
    $pdo = Engines::serverPdo('mariadb');
    $pdo->exec('create database `'.MySqlRename::OLD.'`');
    $pdo->exec('create sequence `'.MySqlRename::OLD.'`.seq_ids');

    $plan = MySqlRename::plan('mariadb');

    expect($plan->inventory['tables'])->toBe(1)
        ->and(collect($plan->sql())->first(fn (string $sql) => str_starts_with($sql, 'RENAME TABLE')))
        ->toBe('RENAME TABLE `'.MySqlRename::OLD.'`.`seq_ids` TO `'.MySqlRename::NEW.'`.`seq_ids`');
});

it('blocks when the target database exists', function (string $engine) {
    MySqlRename::start($engine);
    MySqlRename::fixture($engine);
    Engines::serverPdo($engine)->exec('create database `'.MySqlRename::NEW.'`');

    $blockers = MySqlRename::plan($engine)->blockers;

    expect($blockers)->toHaveCount(1)
        ->and($blockers[0])->toContain('already exists');
})->with(['mysql', 'mariadb']);

it('blocks a case-only rename when the server folds database names', function (string $engine) {
    MySqlRename::start($engine);
    $pdo = Engines::serverPdo($engine);
    if ((int) $pdo->query('select @@lower_case_table_names')->fetchColumn() === 0) {
        test()->markTestSkipped('The test server keeps database name case (lower_case_table_names = 0).');
    }
    $pdo->exec('create database `'.MySqlRename::OLD.'`');

    $blockers = MySqlRename::plan($engine, MySqlRename::OLD, strtoupper(MySqlRename::OLD))->blockers;

    expect($blockers)->toHaveCount(1)
        ->and($blockers[0])->toContain('already exists');
})->with(['mysql', 'mariadb']);

/** Blockers containing $needle. */
function renBlockersWith(array $blockers, string $needle): array
{
    return array_values(array_filter($blockers, fn (string $b) => str_contains($b, $needle)));
}

/** A login with every database-level privilege on the dbzuper_test_ren* databases, plus $extra statements run as root. */
function renLogin(string $engine, array $extra = []): array
{
    $pdo = Engines::serverPdo($engine);
    $login = "'".MySqlRename::LOGIN."'@'%'";
    $pdo->exec("create user {$login} identified by 'secret'");
    $pdo->exec("grant all on `dbzuper\\_test\\_ren%`.* to {$login}");
    foreach ($extra as $sql) {
        $pdo->exec(str_replace('{login}', $login, $sql));
    }

    return ['username' => MySqlRename::LOGIN, 'password' => 'secret'];
}

/** A database with one table whose trigger is defined by $definer (created by root). */
function renDefinedTrigger(string $engine, string $definer): void
{
    $pdo = Engines::serverPdo($engine);
    $d = MySqlRename::OLD;
    $pdo->exec("create database `{$d}`");
    $pdo->exec("create table `{$d}`.customers (id int primary key, name varchar(20))");
    $pdo->exec("create definer = {$definer} trigger `{$d}`.trg_customers before insert on `{$d}`.customers for each row set new.name = upper(new.name)");
}

it('blocks when an object has another definer and the login cannot set definers', function (string $engine) {
    MySqlRename::start($engine);
    $pdo = Engines::serverPdo($engine);
    $definer = "'".MySqlRename::DEFINER."'@'%'";
    $pdo->exec("create user {$definer} identified by 'secret'");
    renDefinedTrigger($engine, $definer);
    $login = renLogin($engine);
    $pdo->exec("create definer = '".MySqlRename::LOGIN."'@'%' procedure `".MySqlRename::OLD.'`.p_mine() select 1');

    $plan = MySqlRename::plan($engine, overrides: $login);
    $definerBlockers = renBlockersWith($plan->blockers, 'defined by other users');

    expect($plan->inventory)->toMatchArray(['tables' => 1, 'triggers' => 1, 'procedures' => 1])
        ->and($definerBlockers)->toHaveCount(1)
        ->and($definerBlockers[0])->toContain('trg_customers')
        ->and($definerBlockers[0])->toContain($engine === 'mysql' ? 'SET_ANY_DEFINER' : 'SET USER')
        ->and(renBlockersWith($plan->blockers, 'p_mine'))->toBe([]);
})->with(['mysql', 'mariadb']);

it('does not take SUPER as the right to set a definer on MariaDB', function () {
    MySqlRename::start('mariadb');
    $definer = "'".MySqlRename::DEFINER."'@'%'";
    Engines::serverPdo('mariadb')->exec("create user {$definer} identified by 'secret'");
    renDefinedTrigger('mariadb', $definer);
    $login = renLogin('mariadb', ['grant super on *.* to {login}']);

    $blockers = renBlockersWith(MySqlRename::plan('mariadb', overrides: $login)->blockers, 'defined by other users');

    expect($blockers)->toHaveCount(1)
        ->and($blockers[0])->toContain('SET USER')
        ->and($blockers[0])->not->toContain('SUPER')
        ->and($blockers[0])->toContain('trg_customers');
});

it('blocks when a definer account no longer exists and the login lacks ALLOW_NONEXISTENT_DEFINER', function () {
    MySqlRename::start('mysql');
    renDefinedTrigger('mysql', "'".MySqlRename::DEFINER."'@'%'");
    $login = renLogin('mysql', [
        'grant set_any_definer on *.* to {login}',
        'grant select on mysql.user to {login}',
        'grant select on mysql.global_grants to {login}',
    ]);

    $blockers = MySqlRename::plan('mysql', overrides: $login)->blockers;
    $missing = renBlockersWith($blockers, 'ALLOW_NONEXISTENT_DEFINER');

    expect($missing)->toHaveCount(1)
        ->and($missing[0])->toContain('trg_customers')
        ->and(renBlockersWith($blockers, 'defined by other users'))->toBe([]);
});

it('blocks when a definer holds SYSTEM_USER and the login does not', function () {
    MySqlRename::start('mysql');
    $pdo = Engines::serverPdo('mysql');
    $definer = "'".MySqlRename::DEFINER."'@'%'";
    $pdo->exec("create user {$definer} identified by 'secret'");
    $pdo->exec("grant system_user on *.* to {$definer}");
    renDefinedTrigger('mysql', $definer);
    $login = renLogin('mysql', [
        'grant set_any_definer on *.* to {login}',
        'grant select on mysql.user to {login}',
        'grant select on mysql.global_grants to {login}',
    ]);

    $systemUser = renBlockersWith(MySqlRename::plan('mysql', overrides: $login)->blockers, 'SYSTEM_USER');

    expect($systemUser)->toHaveCount(1)
        ->and($systemUser[0])->toContain('trg_customers');
});

it('blocks triggers and functions without SUPER while binary logging is on', function () {
    MySqlRename::start('mysql');
    $row = Engines::serverPdo('mysql')->query('select @@log_bin, @@log_bin_trust_function_creators')->fetch(PDO::FETCH_NUM);
    if ((int) $row[0] === 0 || (int) $row[1] !== 0) {
        test()->markTestSkipped('The test server has binary logging off or trusts function creators.');
    }
    $login = renLogin('mysql');
    renDefinedTrigger('mysql', "'".MySqlRename::LOGIN."'@'%'");

    $binlog = renBlockersWith(MySqlRename::plan('mysql', overrides: $login)->blockers, 'Binary logging');

    expect($binlog)->toHaveCount(1)
        ->and($binlog[0])->toContain('trigger trg_customers');
});

it('blocks when the login cannot see every routine and event', function (string $engine) {
    MySqlRename::start($engine);
    MySqlRename::fixture($engine);
    $pdo = Engines::serverPdo($engine);
    $login = "'".MySqlRename::LOGIN."'@'%'";
    $pdo->exec("create user {$login} identified by 'secret'");
    $pdo->exec("grant create, drop, alter, insert, select on `dbzuper\\_test\\_ren%`.* to {$login}");

    $plan = MySqlRename::plan($engine, overrides: ['username' => MySqlRename::LOGIN, 'password' => 'secret']);
    $hidden = renBlockersWith($plan->blockers, 'hidden procedures or events');

    expect($plan->inventory)->toMatchArray(['procedures' => 0, 'functions' => 0, 'events' => 0])
        ->and($hidden)->toHaveCount(1)
        ->and($hidden[0])->toBe("Can't check that `".MySqlRename::OLD.'` has no hidden procedures or events: this login needs EVENT and '
            .($engine === 'mysql' ? 'CREATE ROUTINE or ALTER ROUTINE (or SHOW_ROUTINE)' : 'CREATE ROUTINE or ALTER ROUTINE (or SHOW CREATE ROUTINE)').' on it.');
})->with(['mysql', 'mariadb']);

it('blocks when the login lacks a privilege the objects need', function (string $engine) {
    MySqlRename::start($engine);
    MySqlRename::fixture($engine);
    $login = renLogin($engine, [
        'revoke create routine on `dbzuper\\_test\\_ren%`.* from {login}',
        $engine === 'mysql' ? 'grant set_any_definer, show_routine on *.* to {login}' : 'grant set user, show create routine on *.* to {login}',
    ]);

    $blockers = MySqlRename::plan($engine, overrides: $login)->blockers;
    $routine = renBlockersWith($blockers, 'CREATE ROUTINE privilege');

    expect($routine)->toHaveCount(1)
        ->and($routine[0])->toContain('p_count')
        ->and(renBlockersWith($blockers, 'hidden'))->toBe([]);
})->with(['mysql', 'mariadb']);

it('blocks a view whose reference to the old name cannot be rewritten', function (string $engine) {
    MySqlRename::start($engine);
    MySqlRename::fixture($engine);
    // A table alias named like the database: `old`.id could mean the alias's column. (A column alias named like
    // the database is fine since the whole-branch review; see the next test.)
    Engines::serverPdo($engine)->exec('create view `'.MySqlRename::OLD.'`.v_alias as select `'.MySqlRename::OLD.'`.id from `'.MySqlRename::OLD.'`.orders `'.MySqlRename::OLD.'`');

    $plan = MySqlRename::plan($engine);

    expect($plan->blockers)->toHaveCount(1)
        ->and($plan->blockers[0])->toStartWith("View v_alias can't be moved")
        ->and(collect($plan->warnings)->first(fn ($w) => str_contains($w, 'v_alias') && str_contains($w, 'left as written')))->toBeNull();
})->with(['mysql', 'mariadb']);

it('rewrites views with a column or a table named like the database', function (string $engine) {
    MySqlRename::start($engine);
    MySqlRename::fixture($engine);
    $pdo = Engines::serverPdo($engine);
    $d = MySqlRename::q(MySqlRename::OLD);
    $pdo->exec("create view {$d}.v_named as select id as {$d} from {$d}.orders");
    $pdo->exec("create table {$d}.{$d} (id int primary key)");
    $pdo->exec("create view {$d}.v_self as select {$d}.id from {$d}.{$d}");

    $plan = MySqlRename::plan($engine);
    $creates = collect($plan->steps)->filter(fn ($s) => str_starts_with($s->label, 'Create view '.MySqlRename::NEW.'.v_'))
        ->mapWithKeys(fn ($s) => [$s->label => implode('
', $s->sql)]);

    expect($plan->blockers)->toBe([])
        ->and(collect($plan->warnings)->first(fn ($w) => str_contains($w, 'left as written')))->toBeNull()
        ->and($creates['Create view '.MySqlRename::NEW.'.v_named'])->toContain('from `'.MySqlRename::NEW.'`.`orders`')
        ->and($creates['Create view '.MySqlRename::NEW.'.v_self'])->toContain('from `'.MySqlRename::NEW.'`.`'.MySqlRename::OLD.'`')
        ->and($creates['Create view '.MySqlRename::NEW.'.v_self'])->not->toContain('`'.MySqlRename::OLD.'`.`'.MySqlRename::OLD.'`');
})->with(['mysql', 'mariadb']);

it('blocks while another session uses the database', function (string $engine) {
    MySqlRename::start($engine);
    MySqlRename::fixture($engine);
    $p = Engines::params($engine);
    $other = new PDO("mysql:host={$p['host']};port={$p['port']};dbname=".MySqlRename::OLD, $p['username'], $p['password']);
    $other->query('select 1');

    $blockers = MySqlRename::plan($engine)->blockers;
    unset($other);

    expect($blockers)->toHaveCount(1)
        ->and($blockers[0])->toContain('1 other session');
})->with(['mysql', 'mariadb']);

it('warns about grants and about objects in other databases that mention the old name', function (string $engine) {
    MySqlRename::start($engine);
    MySqlRename::fixture($engine);
    $pdo = Engines::serverPdo($engine);
    $pdo->exec("create user '".MySqlRename::LOGIN."'@'%' identified by 'secret'");
    $pdo->exec('grant select on `'.MySqlRename::OLD."`.* to '".MySqlRename::LOGIN."'@'%'");
    $pdo->exec('create database `'.MySqlRename::OTHER.'`');
    $pdo->exec('create view `'.MySqlRename::OTHER.'`.v_remote as select id from `'.MySqlRename::OLD.'`.orders');
    $pdo->exec('create procedure `'.MySqlRename::OTHER.'`.p_remote() select id from '.MySqlRename::OLD.'.orders');
    // Only shares a suffix with the old name: not a mention.
    $pdo->exec('create procedure `'.MySqlRename::OTHER.'`.p_lookalike() select id from x'.MySqlRename::OLD.'.orders');

    $warnings = MySqlRename::plan($engine)->warnings;
    $elsewhere = collect($warnings)->first(fn ($w) => str_contains($w, 'in other databases'));

    expect(collect($warnings)->first(fn ($w) => str_starts_with($w, "User grants on this database won't move to the new name.") && str_contains($w, MySqlRename::LOGIN)))->not->toBeNull()
        ->and($elsewhere)->toContain(MySqlRename::OTHER.'.v_remote')
        ->and($elsewhere)->toContain(MySqlRename::OTHER.'.p_remote')
        ->and($elsewhere)->not->toContain('p_lookalike');
})->with(['mysql', 'mariadb']);

it('blocks when the old database does not exist', function (string $engine) {
    MySqlRename::start($engine);

    $blockers = MySqlRename::plan($engine)->blockers;

    expect($blockers)->toHaveCount(1)
        ->and($blockers[0])->toContain('does not exist');
})->with(['mysql', 'mariadb']);

it('blocks a view with an unrewritable reference to the old name even when another reference is rewritten', function (string $engine) {
    MySqlRename::start($engine);
    MySqlRename::fixture($engine);
    $pdo = Engines::serverPdo($engine);
    $d = '`'.MySqlRename::OLD.'`';
    // `old`.orders is rewritten; `old`.gone names nothing in the database, so it is left as written.
    $pdo->exec("create table {$d}.gone (id int)");
    $pdo->exec("create view {$d}.v_mixed as select o.id from {$d}.orders o join {$d}.gone g on g.id = o.id");
    $pdo->exec("drop table {$d}.gone");

    $plan = MySqlRename::plan($engine);
    $mixed = renBlockersWith($plan->blockers, 'v_mixed');

    expect($mixed)->toHaveCount(1)
        ->and($mixed[0])->toStartWith("View v_mixed can't be moved")
        ->and($mixed[0])->toContain('gone');
})->with(['mysql', 'mariadb']);

it('blocks a function that binary logging would refuse to recreate, even for root', function () {
    MySqlRename::start('mysql');
    $pdo = Engines::serverPdo('mysql');
    $row = $pdo->query('select @@log_bin, @@log_bin_trust_function_creators')->fetch(PDO::FETCH_NUM);
    if ((int) $row[0] === 0 || (int) $row[1] !== 0) {
        test()->markTestSkipped('The test server has binary logging off or trusts function creators.');
    }
    $d = '`'.MySqlRename::OLD.'`';
    $pdo->exec("create database {$d}");
    $pdo->exec('set global log_bin_trust_function_creators = 1');
    try {
        $pdo->exec("create function {$d}.f_unsafe(x int) returns int return x + 1");
        $pdo->exec("create function {$d}.f_reads(x int) returns int reads sql data return x + 1");
        $pdo->exec("create function {$d}.f_nosql(x int) returns int no sql return x + 1");
    } finally {
        $pdo->exec('set global log_bin_trust_function_creators = 0');
    }

    $blockers = renBlockersWith(MySqlRename::plan('mysql')->blockers, 'DETERMINISTIC');

    expect($blockers)->toHaveCount(1)
        ->and($blockers[0])->toContain('f_unsafe')
        ->and($blockers[0])->not->toContain('f_reads')
        ->and($blockers[0])->not->toContain('f_nosql');
});
