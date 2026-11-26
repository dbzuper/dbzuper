<?php

use App\Database\Admin\TableAdmin;
use App\Database\Admin\TableProperties;
use App\Database\ConnectionFactory;
use App\Database\DriverRegistry;
use App\Enums\DriverName;
use Illuminate\Database\Connection;
use Tests\Support\Engines;

const PGT_DB = 'dbzuper_test_tbl';

function pgtDrop(): void
{
    $server = Engines::serverPdo('pgsql');
    // Backends exit asynchronously after their PDO closes; wait for them before dropping.
    for ($i = 0; $i < 50; $i++) {
        $n = $server->query("select count(*) from pg_stat_activity where datname = '".PGT_DB."'")->fetchColumn();
        if ((int) $n === 0) {
            break;
        }
        usleep(100_000);
    }
    $server->exec('drop database if exists '.PGT_DB.' with (force)');
}

/** Creates the test database, runs $setup in it, then $fn with the admin and a connection (to $schema, default public). */
function onPgTables(array $setup, callable $fn, string $schema = 'public'): mixed
{
    pgtDrop();
    Engines::serverPdo('pgsql')->exec('create database '.PGT_DB);

    $p = Engines::params('pgsql');
    $pdo = new PDO("pgsql:host={$p['host']};port={$p['port']};dbname=".PGT_DB, $p['username'], $p['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if ($schema !== 'public') {
        $pdo->exec('create schema "'.$schema.'"');
    }
    foreach ($setup as $sql) {
        $pdo->exec($sql);
    }
    $pdo = null;

    try {
        $driver = app(DriverRegistry::class)->for(DriverName::Postgres);
        $saved = Engines::savedConnection('pgsql', ['database' => PGT_DB, 'options' => ['schema' => $schema]]);

        return app(ConnectionFactory::class)->using($saved, fn (Connection $db) => $fn($driver->tableAdmin(), $db));
    } finally {
        pgtDrop();
    }
}

function pgtRun(Connection $db, array $statements): void
{
    foreach ($statements as $sql) {
        $db->statement($sql);
    }
}

function pgtCount(Connection $db, string $table): int
{
    return (int) $db->selectOne('select count(*) as c from '.$table)->c;
}

function pgtQuote(string $name): string
{
    return '"'.str_replace('"', '""', $name).'"';
}

it('duplicates serial, identity and generated columns with independent counters', function () {
    Engines::skipUnlessAvailable('pgsql');
    onPgTables([
        "create table t (id serial primary key, gid int generated always as identity, n int, doubled int generated always as (n * 2) stored, label text default 'x')",
        'insert into t (n) values (1), (2), (3)',
    ], function (TableAdmin $admin, Connection $db) {
        pgtRun($db, $admin->duplicateSql($db, 't', 'copy', true));

        expect(pgtCount($db, 'copy'))->toBe(3)
            ->and((int) $db->selectOne('select doubled as d from copy where id = 3')->d)->toBe(6)
            ->and($db->selectOne('select label from copy limit 1')->label)->toBe('x');

        $db->statement('insert into copy (n) values (9)');
        $db->statement('insert into t (n) values (9)');
        expect((int) $db->selectOne('select max(id) as m from copy')->m)->toBe(4)
            ->and((int) $db->selectOne('select max(gid) as m from copy')->m)->toBe(4)
            ->and((int) $db->selectOne('select max(id) as m from t')->m)->toBe(4);

        $db->statement('insert into t (n) values (10)');
        expect((int) $db->selectOne('select max(id) as m from t')->m)->toBe(5)
            ->and((int) $db->selectOne('select max(id) as m from copy')->m)->toBe(4);

        // The copy's serial sequence is its own, owned by the copy: dropping the original leaves it working.
        $db->statement('drop table t');
        $db->statement('insert into copy (n) values (11)');
        expect((int) $db->selectOne('select max(id) as m from copy')->m)->toBe(5);
    });
});

it('duplicates a structure only, a table without rows and one whose every column is generated', function () {
    Engines::skipUnlessAvailable('pgsql');
    onPgTables([
        'create table t (id serial primary key, n int)',
        'insert into t (n) values (1)',
        'create table allgen (a int generated always as (1) stored)',
        'create table nothing (id serial primary key)',
    ], function (TableAdmin $admin, Connection $db) {
        $sql = $admin->duplicateSql($db, 't', 'shell', false);
        expect(implode(' ', $sql))->not->toContain('INSERT');
        pgtRun($db, $sql);
        expect(pgtCount($db, 'shell'))->toBe(0);
        $db->statement('insert into shell (n) values (5)');
        expect((int) $db->selectOne('select id from shell')->id)->toBe(1);

        $gen = $admin->duplicateSql($db, 'allgen', 'allgen2', true);
        expect(implode(' ', $gen))->not->toContain('INSERT');
        pgtRun($db, $gen);

        pgtRun($db, $admin->duplicateSql($db, 'nothing', 'nothing2', true));
        $db->statement('insert into nothing2 default values');
        expect((int) $db->selectOne('select id from nothing2')->id)->toBe(1);
    });
});

it('keeps the table comment on duplicate', function () {
    Engines::skipUnlessAvailable('pgsql');
    $comment = "it's the \"original\" \ 100%";
    onPgTables(['create table t (id int)', 'create table plain (id int)'], function (TableAdmin $admin, Connection $db) use ($comment) {
        pgtRun($db, $admin->propertiesSql($db, 't', $admin->properties($db, 't'), ['comment' => $comment]));
        pgtRun($db, $admin->duplicateSql($db, 't', 'copy', false));
        pgtRun($db, $admin->duplicateSql($db, 'plain', 'plain2', true));

        expect($admin->properties($db, 'copy')->comment)->toBe($comment)
            ->and($admin->properties($db, 'plain2')->comment)->toBeNull();
    });
});

it('renames and duplicates awkwardly named tables', function () {
    Engines::skipUnlessAvailable('pgsql');
    $names = ['we"ird', 'a.b', 'order items', 'café'];
    $setup = [];
    foreach ($names as $i => $name) {
        $q = pgtQuote($name);
        $setup[] = "create table {$q} (id serial primary key, v int)";
        $setup[] = "insert into {$q} (v) values ({$i}), ({$i})";
    }

    onPgTables($setup, function (TableAdmin $admin, Connection $db) use ($names) {
        foreach ($names as $name) {
            $copy = $name.' copy"';
            pgtRun($db, $admin->duplicateSql($db, $name, $copy, true));
            expect(pgtCount($db, pgtQuote($copy)))->toBe(2);

            $db->statement('insert into '.pgtQuote($copy).' (v) values (1)');
            expect((int) $db->selectOne('select max(id) as m from '.pgtQuote($copy))->m)->toBe(3);

            pgtRun($db, $admin->renameSql($copy, 'table', 'renamed '.$name));
            expect(pgtCount($db, pgtQuote('renamed '.$name)))->toBe(3);

            pgtRun($db, $admin->dropSql('renamed '.$name, 'table'));
            expect($db->selectOne('select to_regclass(?) as r', [pgtQuote('renamed '.$name)])->r)->toBeNull();
        }
    });
});

it('renames and drops views', function () {
    Engines::skipUnlessAvailable('pgsql');
    onPgTables(['create table t (id int)', 'create view v as select id from t'], function (TableAdmin $admin, Connection $db) {
        pgtRun($db, $admin->renameSql('v', 'view', 'v2'));
        expect($db->selectOne("select to_regclass('v2') as r")->r)->not->toBeNull();
        pgtRun($db, $admin->dropSql('v2', 'view'));
        expect($db->selectOne("select to_regclass('v2') as r")->r)->toBeNull();
    });
});

it('restarts identity when emptying if asked', function () {
    Engines::skipUnlessAvailable('pgsql');
    onPgTables([
        'create table t (id serial primary key, g int generated always as identity)',
        'insert into t default values', 'insert into t default values',
    ], function (TableAdmin $admin, Connection $db) {
        pgtRun($db, $admin->emptySql($db, 't', false));
        expect(pgtCount($db, 't'))->toBe(0);
        $db->statement('insert into t default values');
        expect((int) $db->selectOne('select id from t')->id)->toBe(3);

        pgtRun($db, $admin->emptySql($db, 't', true));
        $db->statement('insert into t default values');
        $row = $db->selectOne('select id, g from t');
        expect((int) $row->id)->toBe(1)->and((int) $row->g)->toBe(1);
    });
});

it('reads properties and the next ID counter value', function () {
    Engines::skipUnlessAvailable('pgsql');
    onPgTables([
        'create table t (id serial primary key, n int)',
        "comment on table t is 'hello'",
        'create table fresh (id bigint generated by default as identity primary key)',
        'create table plain (x int)',
        'create table two (a serial, b serial)',
        'create table pkpick (a serial, b serial primary key)',
        'insert into t (n) values (1), (2)',
    ], function (TableAdmin $admin, Connection $db) {
        $p = $admin->properties($db, 't');
        expect($p)->toBeInstanceOf(TableProperties::class)
            ->and($p->engine)->toBeNull()->and($p->charset)->toBeNull()->and($p->collation)->toBeNull()
            ->and($p->autoIncrement)->toBe(3)
            ->and($p->autoIncrementColumn)->toBe('id')
            ->and($p->comment)->toBe('hello')
            ->and($p->editable)->toBe(['comment', 'auto_increment']);

        $fresh = $admin->properties($db, 'fresh');
        expect($fresh->autoIncrement)->toBe(1)->and($fresh->autoIncrementColumn)->toBe('id');

        $plain = $admin->properties($db, 'plain');
        expect($plain->autoIncrement)->toBeNull()->and($plain->autoIncrementColumn)->toBeNull()
            ->and($plain->comment)->toBeNull()->and($plain->editable)->toBe(['comment']);

        expect($admin->properties($db, 'two')->autoIncrementColumn)->toBeNull()
            ->and($admin->properties($db, 'pkpick')->autoIncrementColumn)->toBe('b');
    });
});

it('round-trips a comment with quotes, backslash, newline and percent', function () {
    Engines::skipUnlessAvailable('pgsql');
    $comment = "it's a \"test\" \\ with\nnewline and 100% :x ?";
    onPgTables(['create table t (x int)'], function (TableAdmin $admin, Connection $db) use ($comment) {
        pgtRun($db, $admin->propertiesSql($db, 't', $admin->properties($db, 't'), ['comment' => $comment]));
        expect($admin->properties($db, 't')->comment)->toBe($comment);

        $sql = $admin->propertiesSql($db, 't', $admin->properties($db, 't'), ['comment' => '']);
        expect($sql)->toBe(['COMMENT ON TABLE "public"."t" IS NULL']);
        pgtRun($db, $sql);
        expect($admin->properties($db, 't')->comment)->toBeNull();
    });
});

it('restarts the ID counter for serial and identity tables', function () {
    Engines::skipUnlessAvailable('pgsql');
    onPgTables([
        'create table s (id serial primary key)',
        'create table i (id int generated always as identity primary key)',
        'insert into s default values', 'insert into i default values',
    ], function (TableAdmin $admin, Connection $db) {
        foreach (['s' => 'ALTER SEQUENCE', 'i' => 'ALTER TABLE'] as $table => $prefix) {
            $sql = $admin->propertiesSql($db, $table, $admin->properties($db, $table), ['auto_increment' => 500]);
            expect($sql)->toHaveCount(1)->and($sql[0])->toStartWith($prefix)->and($sql[0])->toEndWith('RESTART WITH 500');
            pgtRun($db, $sql);

            $after = $admin->properties($db, $table);
            expect($after->autoIncrement)->toBe(500)
                ->and($admin->propertiesSql($db, $table, $after, ['auto_increment' => 500]))->toBe([]);
            $db->statement("insert into {$table} default values");
            expect((int) $db->selectOne("select max(id) as m from {$table}")->m)->toBe(500);
        }
    });
});

it('rejects invalid property changes with a user-facing message', function () {
    Engines::skipUnlessAvailable('pgsql');
    onPgTables(['create table t (id serial primary key)', 'create table plain (x int)'], function (TableAdmin $admin, Connection $db) {
        $t = $admin->properties($db, 't');
        $plain = $admin->properties($db, 'plain');

        expect(fn () => $admin->propertiesSql($db, 'plain', $plain, ['auto_increment' => 5]))
            ->toThrow(InvalidArgumentException::class, 'This table has no ID column to restart.')
            ->and(fn () => $admin->propertiesSql($db, 't', $t, ['auto_increment' => 0]))
            ->toThrow(InvalidArgumentException::class, 'The auto-increment value must be at least 1.')
            ->and(fn () => $admin->propertiesSql($db, 't', $t, ['comment' => str_repeat('x', 2049)]))
            ->toThrow(InvalidArgumentException::class, 'The comment can be at most 2048 characters.');
    });
});

it('lists referencing keys and dependent views', function () {
    Engines::skipUnlessAvailable('pgsql');
    onPgTables([
        'create table parent (id int primary key, up int references parent (id))',
        'create table child (id int primary key, parent_id int references parent (id))',
        'create table other (id int)',
        'create view v_parent as select id from parent',
        'create view v_nested as select id from v_parent',
        'create view v_other as select id from other',
    ], function (TableAdmin $admin, Connection $db) {
        expect($admin->referencingKeys($db, 'parent'))->toBe(['child.parent_id → parent'])
            ->and($admin->referencingKeys($db, 'child'))->toBe([])
            ->and($admin->dependentViews($db, 'parent'))->toBe(['v_parent'])
            ->and($admin->dependentViews($db, 'other'))->toBe(['v_other']);
    });
});

it('lists functions that mention the table', function () {
    Engines::skipUnlessAvailable('pgsql');
    onPgTables([
        'create table t (id int primary key)',
        'create table tt (id int)',
        'create function fn_t() returns int language sql as $$ select count(*)::int from t $$',
        'create function fn_quoted() returns int language plpgsql as $$ begin return (select count(*) from "t"); end $$',
        "create function fn_other() returns text language sql as \$\$ select 'table tt only' \$\$",
        'create function fn_tt() returns int language sql as $$ select count(*)::int from tt $$',
        'create view v_t as select id from t',
    ], function (TableAdmin $admin, Connection $db) {
        expect($admin->mentions($db, 't'))->toEqualCanonicalizing(['function fn_t', 'function fn_quoted'])
            ->and($admin->mentions($db, 'nothing'))->toBe([]);
    });
});

it('works in a non-public schema', function () {
    Engines::skipUnlessAvailable('pgsql');
    onPgTables([
        'create table app.t (id serial primary key, n int)',
        "comment on table app.t is 'c'",
        'insert into app.t (n) values (1), (2)',
        'create table app.child (id int, t_id int references app.t (id))',
        'create view app.v as select id from app.t',
        'create table public.t (id int)',
    ], function (TableAdmin $admin, Connection $db) {
        pgtRun($db, $admin->duplicateSql($db, 't', 'copy', true));
        expect(pgtCount($db, 'app.copy'))->toBe(2)
            ->and($db->selectOne("select to_regclass('public.copy') as r")->r)->toBeNull();
        $db->statement('insert into copy (n) values (3)');
        expect((int) $db->selectOne('select max(id) as m from copy')->m)->toBe(3);

        expect($admin->properties($db, 't')->comment)->toBe('c')
            ->and($admin->properties($db, 't')->autoIncrement)->toBe(3)
            ->and($admin->referencingKeys($db, 't'))->toBe(['child.t_id → t'])
            ->and($admin->dependentViews($db, 't'))->toBe(['v']);

        pgtRun($db, $admin->emptySql($db, 'copy', true));
        expect(pgtCount($db, 'app.copy'))->toBe(0);

        pgtRun($db, $admin->renameSql('copy', 'table', 'moved'));
        expect($db->selectOne("select to_regclass('app.moved') as r")->r)->not->toBeNull();
        pgtRun($db, $admin->dropSql('moved', 'table'));
        expect($db->selectOne("select to_regclass('app.moved') as r")->r)->toBeNull()
            ->and($db->selectOne("select to_regclass('public.t') as r")->r)->not->toBeNull();
    }, 'app');
});

it('works in a schema whose name is not lowercase', function () {
    Engines::skipUnlessAvailable('pgsql');
    onPgTables([
        'create table "MySchema".t (id serial primary key, n int)',
        'create table "MySchema".taken (id int)',
        'create function "MySchema".fn_t() returns int language sql as $$ select count(*)::int from "MySchema".t $$',
        'insert into "MySchema".t (n) values (1), (2)',
    ], function (TableAdmin $admin, Connection $db) {
        // Sequence naming looks the schema up by name: a serial copy needs it.
        pgtRun($db, $admin->duplicateSql($db, 't', 'copy', true));
        expect(pgtCount($db, '"MySchema".copy'))->toBe(2)
            ->and($admin->mentions($db, 't'))->toBe(['function fn_t']);
        $db->statement('insert into copy (n) values (3)');
        expect((int) $db->selectOne('select max(id) as m from copy')->m)->toBe(3);
    }, 'MySchema');
});

it('copies an empty table whose sequence has a MINVALUE above 1', function () {
    Engines::skipUnlessAvailable('pgsql');
    onPgTables([
        'create table t (id int generated by default as identity (minvalue 100 start with 100) primary key, n int)',
    ], function (TableAdmin $admin, Connection $db) {
        pgtRun($db, $admin->duplicateSql($db, 't', 'copy', true));
        $db->statement('insert into copy (n) values (1)');
        expect((int) $db->selectOne('select id from copy')->id)->toBe(100);
    });
});
