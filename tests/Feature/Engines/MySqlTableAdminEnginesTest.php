<?php

use App\Database\Admin\TableAdmin;
use App\Database\ConnectionFactory;
use App\Database\DriverRegistry;
use App\Enums\DriverName;
use Illuminate\Database\Connection;
use Tests\Support\Engines;

const TBL_DB = 'dbzuper_test_tbl';

function tblDrop(string $engine): void
{
    Engines::serverPdo($engine)->exec('drop database if exists '.TBL_DB);
}

/** Creates the test database, runs $setup statements in it, then $fn with the admin and a connection to it. */
function onTables(string $engine, array $setup, callable $fn): mixed
{
    tblDrop($engine);
    $server = Engines::serverPdo($engine);
    $server->exec('create database '.TBL_DB.' character set utf8mb4 collate utf8mb4_general_ci');
    $server->exec('use '.TBL_DB);
    foreach ($setup as $sql) {
        $server->exec($sql);
    }

    try {
        $driver = app(DriverRegistry::class)->for(DriverName::from($engine));

        return app(ConnectionFactory::class)->using(Engines::savedConnection($engine, ['database' => TBL_DB]), fn (Connection $db) => $fn($driver->tableAdmin(), $db));
    } finally {
        tblDrop($engine);
    }
}

function tblRun(Connection $db, array $statements): void
{
    foreach ($statements as $sql) {
        $db->statement($sql);
    }
}

it('reads properties', function (string $engine) {
    Engines::skipUnlessAvailable($engine);
    onTables($engine, ["create table t (id int auto_increment primary key, name varchar(20)) engine=InnoDB auto_increment=42 comment='hello'"], function (TableAdmin $admin, Connection $db) {
        $p = $admin->properties($db, 't');

        expect($p->engine)->toBe('InnoDB')
            ->and($p->charset)->toBe('utf8mb4')
            ->and($p->collation)->toBe('utf8mb4_general_ci')
            ->and($p->autoIncrement)->toBe(42)
            ->and($p->autoIncrementColumn)->toBe('id')
            ->and($p->comment)->toBe('hello')
            ->and($p->editable)->toBe(['engine', 'collation', 'auto_increment', 'comment'])
            ->and($admin->engines($db))->toContain('InnoDB');

        tblRun($db, ['create table plain (x int)']);
        expect($admin->properties($db, 'plain')->editable)->toBe(['engine', 'collation', 'comment']);
    });
})->with(['mysql', 'mariadb']);

it('changes engine, collation with convert, auto-increment and comment in one ALTER', function (string $engine) {
    Engines::skipUnlessAvailable($engine);
    onTables($engine, ['create table t (id int auto_increment primary key, name varchar(20)) engine=InnoDB'], function (TableAdmin $admin, Connection $db) {
        $current = $admin->properties($db, 't');
        $sql = $admin->propertiesSql($db, 't', $current, ['engine' => 'MyISAM', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_bin', 'convert' => true, 'auto_increment' => 500, 'comment' => 'new']);

        expect($sql)->toBe(["ALTER TABLE `t` ENGINE = MyISAM, CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_bin, AUTO_INCREMENT = 500, COMMENT = 'new'"]);
        tblRun($db, $sql);

        $row = $db->selectOne("select ENGINE as e, TABLE_COLLATION as c, TABLE_COMMENT as m from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME = 't'");
        $col = $db->selectOne("select COLLATION_NAME as c from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = 't' and COLUMN_NAME = 'name'");
        $after = $admin->properties($db, 't');
        expect($row->e)->toBe('MyISAM')->and($row->c)->toBe('utf8mb4_bin')->and($row->m)->toBe('new')
            ->and($col->c)->toBe('utf8mb4_bin')
            ->and($after->autoIncrement)->toBe(500)
            ->and($admin->propertiesSql($db, 't', $after, []))->toBe([]);
    });
})->with(['mysql', 'mariadb']);

it('changes only the default collation without convert', function (string $engine) {
    Engines::skipUnlessAvailable($engine);
    onTables($engine, ['create table t (name varchar(20)) default charset=utf8mb4 collate=utf8mb4_general_ci'], function (TableAdmin $admin, Connection $db) {
        $sql = $admin->propertiesSql($db, 't', $admin->properties($db, 't'), ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_bin']);
        expect($sql)->toBe(['ALTER TABLE `t` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin']);
        tblRun($db, $sql);

        expect($admin->properties($db, 't')->collation)->toBe('utf8mb4_bin');
        $col = $db->selectOne("select COLLATION_NAME as c from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = 't' and COLUMN_NAME = 'name'");
        expect($col->c)->toBe('utf8mb4_general_ci');
    });
})->with(['mysql', 'mariadb']);

it('round-trips a comment with quotes, backslash, newline and percent', function (string $engine) {
    Engines::skipUnlessAvailable($engine);
    $comment = "it's a \"test\" \\ with\nnewline and 100% :x ?";
    onTables($engine, ['create table t (x int)'], function (TableAdmin $admin, Connection $db) use ($comment) {
        tblRun($db, $admin->propertiesSql($db, 't', $admin->properties($db, 't'), ['comment' => $comment]));

        expect($admin->properties($db, 't')->comment)->toBe($comment);
    });
})->with(['mysql', 'mariadb']);

it('duplicates with rows, skipping generated columns, and keeps counters independent', function (string $engine) {
    Engines::skipUnlessAvailable($engine);
    onTables($engine, [
        'create table t (id int auto_increment primary key, n int, doubled int generated always as (n * 2) stored, label varchar(10) default null)',
        "insert into t (n, label) values (1, 'a'), (2, 'b'), (3, 'c')",
    ], function (TableAdmin $admin, Connection $db) {
        $sql = $admin->duplicateSql($db, 't', 'copy', true);
        expect($sql[0])->toBe('CREATE TABLE `copy` LIKE `t`')
            ->and($sql[1])->toBe('INSERT INTO `copy` (`id`, `n`, `label`) SELECT `id`, `n`, `label` FROM `t`');
        tblRun($db, $sql);

        expect((int) $db->selectOne('select count(*) as c from copy')->c)->toBe(3)
            ->and((int) $db->selectOne('select doubled as d from copy where id = 3')->d)->toBe(6);

        $db->statement('insert into copy (n) values (9)');
        $db->statement('insert into t (n) values (9)');
        expect((int) $db->selectOne('select max(id) as m from copy')->m)->toBe(4)
            ->and((int) $db->selectOne('select max(id) as m from t')->m)->toBe(4);

        $db->statement('insert into t (n) values (10)');
        expect((int) $db->selectOne('select max(id) as m from t')->m)->toBe(5)
            ->and((int) $db->selectOne('select max(id) as m from copy')->m)->toBe(4);

        expect($admin->duplicateSql($db, 't', 'empty_copy', false))->toBe(['CREATE TABLE `empty_copy` LIKE `t`']);
    });
})->with(['mysql', 'mariadb']);

it('empties and drops', function (string $engine) {
    Engines::skipUnlessAvailable($engine);
    onTables($engine, ['create table t (id int auto_increment primary key)', 'insert into t values (), ()'], function (TableAdmin $admin, Connection $db) {
        tblRun($db, $admin->emptySql($db, 't', true));
        expect((int) $db->selectOne('select count(*) as c from t')->c)->toBe(0);
        tblRun($db, $admin->dropSql('t', 'table'));
        expect($db->select("show tables like 't'"))->toBe([]);
    });
})->with(['mysql', 'mariadb']);

it('lists referencing keys from other tables but not self references', function (string $engine) {
    Engines::skipUnlessAvailable($engine);
    onTables($engine, [
        'create table parent (id int primary key, up int, foreign key (up) references parent (id))',
        'create table child (id int primary key, parent_id int, foreign key (parent_id) references parent (id))',
    ], function (TableAdmin $admin, Connection $db) {
        expect($admin->referencingKeys($db, 'parent'))->toBe(['child.parent_id → parent'])
            ->and($admin->referencingKeys($db, 'child'))->toBe([]);
    });
})->with(['mysql', 'mariadb']);

it('lists views, triggers and routines that mention the table', function (string $engine) {
    Engines::skipUnlessAvailable($engine);
    onTables($engine, [
        'create table t (id int primary key)',
        'create table other (id int primary key, t_id int)',
        'create table tt (id int)',
        'create view v_t as select id from t',
        'create view v_other as select id from other',
        'create view v_tt as select id from tt',
        'create trigger trg after insert on other for each row insert into t (id) values (new.id)',
        'create function fn_t() returns int deterministic return (select count(*) from `t`)',
        "create procedure pr_other() select 'a table t is not here' as s",
    ], function (TableAdmin $admin, Connection $db) {
        expect($admin->dependentViews($db, 't'))->toBe(['v_t'])
            ->and($admin->mentions($db, 't'))->toEqualCanonicalizing(['view v_t', 'trigger trg', 'routine fn_t'])
            ->and($admin->mentions($db, 'nothing'))->toBe([]);
    });
})->with(['mysql', 'mariadb']);

it('rejects an unknown engine or collation', function (string $engine) {
    Engines::skipUnlessAvailable($engine);
    onTables($engine, ['create table t (x int)'], function (TableAdmin $admin, Connection $db) {
        $current = $admin->properties($db, 't');
        $bad = [
            ['engine' => 'Nope'],
            ['collation' => 'utf8mb4_nope'],
            ['charset' => 'nope'],
            ['charset' => 'latin1', 'collation' => 'utf8mb4_bin'],
            ['auto_increment' => 0],
            ['comment' => str_repeat('x', 2049)],
        ];
        foreach ($bad as $changes) {
            expect(fn () => $admin->propertiesSql($db, 't', $current, $changes))->toThrow(InvalidArgumentException::class);
        }
    });
})->with(['mysql', 'mariadb']);
