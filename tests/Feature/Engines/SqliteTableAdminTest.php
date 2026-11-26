<?php

use App\Database\Admin\SqliteTableAdmin;
use App\Database\Admin\TableAdmin;
use App\Database\ConnectionFactory;
use App\Database\DriverRegistry;
use App\Enums\DriverName;
use Illuminate\Database\Connection;
use Tests\Support\Engines;

/** Creates a temp-file SQLite database, runs $setup in it, then $fn with the admin and a connection. */
function onSqliteTables(array $setup, callable $fn): mixed
{
    $dir = Engines::sqliteDirectory();
    if (! is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $path = $dir.DIRECTORY_SEPARATOR.'tables-'.bin2hex(random_bytes(4)).'.sqlite';

    $pdo = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    foreach ($setup as $sql) {
        $pdo->exec($sql);
    }
    $pdo = null;

    try {
        $driver = app(DriverRegistry::class)->for(DriverName::Sqlite);
        $saved = Engines::savedConnection('sqlite', ['database' => $path]);

        return app(ConnectionFactory::class)->using($saved, fn (Connection $db) => $fn($driver->tableAdmin(), $db));
    } finally {
        @unlink($path);
    }
}

function sqliteRun(Connection $db, array $statements): void
{
    foreach ($statements as $sql) {
        $db->statement($sql);
    }
}

function sqliteQ(string $name): string
{
    return '"'.str_replace('"', '""', $name).'"';
}

function sqliteCount(Connection $db, string $table): int
{
    return (int) $db->selectOne('select count(*) as c from '.sqliteQ($table))->c;
}

it('duplicates a table with indexes, a WITHOUT ROWID option and an autoincrement counter', function () {
    onSqliteTables([
        "create table t (id integer primary key autoincrement, n int, label text default 'x', doubled int generated always as (n * 2) virtual)",
        'create unique index t_n on t (n)',
        'create index "t_label_idx" on t (label) where n > 1',
        'insert into t (n) values (1), (2), (3)',
        'delete from t where id = 3',
        'create table w (k text primary key, v int) without rowid',
        "insert into w values ('a', 1)",
    ], function (TableAdmin $admin, Connection $db) {
        sqliteRun($db, $admin->duplicateSql($db, 't', 'copy', true));

        expect(sqliteCount($db, 'copy'))->toBe(2)
            ->and((int) $db->selectOne('select doubled as d from copy where id = 2')->d)->toBe(4)
            ->and($db->selectOne('select label from copy limit 1')->label)->toBe('x');

        $indexes = collect($db->select("select name from sqlite_master where type = 'index' and tbl_name = 'copy' order by name"))->pluck('name')->all();
        expect($indexes)->toBe(['t_label_idx_copy', 't_n_copy']);

        // The copy's counter continues from the original's (seq = 3 although id 3 was deleted).
        $db->statement('insert into copy (n) values (9)');
        expect((int) $db->selectOne('select max(id) as m from copy')->m)->toBe(4);
        $db->statement('insert into t (n) values (8)');
        expect((int) $db->selectOne('select max(id) as m from t')->m)->toBe(4);

        sqliteRun($db, $admin->duplicateSql($db, 'w', 'w2', true));
        expect(sqliteCount($db, 'w2'))->toBe(1)
            ->and($db->selectOne("select sql from sqlite_master where name = 'w2'")->sql)->toContain('without rowid');

        // An index name that is already taken gets a numeric suffix.
        $db->statement('create index t_n_other on t (n)');
        $db->statement('create index t_n_other_2 on t (n)');
        $db->statement('create index t_label_idx_other on t (label)');
        sqliteRun($db, $admin->duplicateSql($db, 't', 'other', false));
        $names = collect($db->select("select name from sqlite_master where type = 'index' and tbl_name = 'other' order by name"))->pluck('name')->all();
        expect($names)->toBe(['t_label_idx_other_2', 't_label_idx_other_other', 't_n_other_2_other', 't_n_other_3', 't_n_other_other']);
    });
});

it('duplicates structure only and repoints self references', function () {
    onSqliteTables([
        'create table t (id integer primary key autoincrement, n int, parent int references t (id))',
        'insert into t (n, parent) values (1, null), (2, 1)',
    ], function (TableAdmin $admin, Connection $db) {
        $sql = $admin->duplicateSql($db, 't', 'shell', false);
        expect(implode(' ', $sql))->not->toContain('INSERT');
        sqliteRun($db, $sql);
        expect(sqliteCount($db, 'shell'))->toBe(0);
        $db->statement('insert into shell (n) values (5)');
        expect((int) $db->selectOne('select id from shell')->id)->toBe(1);

        sqliteRun($db, $admin->duplicateSql($db, 't', 'full', true));
        expect(sqliteCount($db, 'full'))->toBe(2)
            ->and(collect($db->select('select "table" as t from pragma_foreign_key_list(?)', ['full']))->pluck('t')->all())->toBe(['full']);

        expect($admin->notCopied())->toBe(['triggers'])
            ->and($admin->duplicateTransactional())->toBeTrue();
    });
});

it('duplicates a table whose name needs quoting', function () {
    $names = ['order items', 'we"ird', 'a.b', 'café'];
    $setup = [];
    foreach ($names as $name) {
        $setup[] = 'create table '.sqliteQ($name).' (id integer primary key autoincrement, v text)';
        $setup[] = 'create index '.sqliteQ('idx '.$name).' on '.sqliteQ($name).' (v)';
        $setup[] = 'insert into '.sqliteQ($name)." (v) values ('one'), ('two')";
    }

    onSqliteTables($setup, function (TableAdmin $admin, Connection $db) use ($names) {
        foreach ($names as $name) {
            $copy = $name.' copy';
            sqliteRun($db, $admin->duplicateSql($db, $name, $copy, true));
            expect(sqliteCount($db, $copy))->toBe(2)
                ->and((int) $db->selectOne('select seq from sqlite_sequence where name = ?', [$copy])->seq)->toBe(2);

            $renamed = 'r '.$name;
            sqliteRun($db, $admin->renameSql($copy, 'table', $renamed));
            expect(sqliteCount($db, $renamed))->toBe(2);

            sqliteRun($db, $admin->emptySql($db, $renamed, true));
            expect(sqliteCount($db, $renamed))->toBe(0)
                ->and($db->selectOne('select seq from sqlite_sequence where name = ?', [$renamed]))->toBeNull()
                ->and(sqliteCount($db, $name))->toBe(2);

            sqliteRun($db, $admin->dropSql($renamed, 'table'));
            expect($db->selectOne('select 1 as x from sqlite_master where name = ?', [$renamed]))->toBeNull();
        }
    });
});

it('empties and resets the sequence', function () {
    onSqliteTables([
        'create table t (id integer primary key autoincrement, v int)',
        'insert into t (v) values (1), (2), (3)',
        'create table plain (id integer primary key, v int)',
        'insert into plain (v) values (1)',
    ], function (TableAdmin $admin, Connection $db) {
        sqliteRun($db, $admin->emptySql($db, 't', false));
        expect(sqliteCount($db, 't'))->toBe(0);
        $db->statement('insert into t (v) values (1)');
        expect((int) $db->selectOne('select id from t')->id)->toBe(4);

        sqliteRun($db, $admin->emptySql($db, 't', true));
        $db->statement('insert into t (v) values (1)');
        expect((int) $db->selectOne('select id from t')->id)->toBe(1);

        sqliteRun($db, $admin->emptySql($db, 'plain', true));
        expect(sqliteCount($db, 'plain'))->toBe(0);
    });
});

it('empties a database that has no sqlite_sequence table', function () {
    onSqliteTables(['create table plain (id integer primary key)', 'insert into plain default values'], function (TableAdmin $admin, Connection $db) {
        $sql = $admin->emptySql($db, 'plain', true);
        expect($sql)->toBe(['DELETE FROM "plain"']);
        sqliteRun($db, $sql);
        expect(sqliteCount($db, 'plain'))->toBe(0);
    });
});

it('renames and drops tables and views', function () {
    onSqliteTables([
        'create table t (id integer primary key)',
        'create view v as select * from t',
    ], function (TableAdmin $admin, Connection $db) {
        expect($admin->actions('table'))->toBe(['rename', 'duplicate', 'empty', 'drop'])
            ->and($admin->actions('view'))->toBe(['drop'])
            ->and($admin->sessionSql())->toBe([])
            ->and($admin->engines($db))->toBe([])
            ->and($admin->renameSql('t', 'table', 'we"ird'))->toBe(['ALTER TABLE "t" RENAME TO "we""ird"']);

        sqliteRun($db, $admin->dropSql('v', 'view'));
        sqliteRun($db, $admin->renameSql('t', 'table', 'we"ird'));
        expect($db->selectOne("select name from sqlite_master where type = 'table'")->name)->toBe('we"ird');
        sqliteRun($db, $admin->dropSql('we"ird', 'table'));

        expect($db->select("select name from sqlite_master where name not like 'sqlite_%'"))->toBe([]);
    });
});

it('reports empty properties', function () {
    onSqliteTables(['create table t (id integer primary key)'], function (TableAdmin $admin, Connection $db) {
        $p = $admin->properties($db, 't');
        expect($p->toArray())->toBe(['engine' => null, 'charset' => null, 'collation' => null, 'auto_increment' => null, 'auto_increment_column' => null, 'comment' => null, 'editable' => []])
            ->and($admin->propertiesSql($db, 't', $p, []))->toBe([]);
    });
});

it('lists referencing keys and dependent views', function () {
    onSqliteTables([
        'create table "order items" (id integer primary key, parent int references "order items" (id))',
        'create table child (id integer primary key, oid int references "order items" (id), other int references "order items" (id))',
        'create table unrelated (id integer primary key)',
        'create view v_items as select * from main."order items"',
        "create view v_other as select * from unrelated where 1 = 0 /* order items */ and 'order items' = 'x'",
        'create trigger trg after insert on unrelated begin update child set oid = (select id from [order items] limit 1); end',
    ], function (TableAdmin $admin, Connection $db) {
        expect($admin->referencingKeys($db, 'order items'))->toBe(['child.oid → order items', 'child.other → order items'])
            ->and($admin->referencingKeys($db, 'unrelated'))->toBe([])
            ->and($admin->dependentViews($db, 'order items'))->toBe(['v_items'])
            ->and($admin->mentions($db, 'order items'))->toBe(['view v_items', 'trigger trg'])
            ->and($admin->mentions($db, 'nothing'))->toBe([]);
    });
});

it('tells what emptying a referenced table would do to the tables that reference it', function () {
    onSqliteTables([
        'create table p (id integer primary key)',
        'create table c_cascade (id integer primary key, p_id int references p (id) on delete cascade)',
        'create table c_null (id integer primary key, p_id int references p (id) on delete set null)',
        'create table c_default (id integer primary key, p_id int default 1 references p (id) on delete set default)',
        'create table c_restrict (id integer primary key, p_id int references p (id) on delete restrict)',
        'create table c_none (id integer primary key, p_id int references p (id))',
        'create table free (id integer primary key)',
    ], function (TableAdmin $admin, Connection $db) {
        expect($admin->emptyImpact($db, 'p'))->toBe([
            'blockers' => [
                'Referenced by c_cascade.p_id → p (ON DELETE CASCADE)',
                'Referenced by c_default.p_id → p (ON DELETE SET DEFAULT)',
                'Referenced by c_null.p_id → p (ON DELETE SET NULL)',
            ],
            'warnings' => [
                'The delete will fail while rows in c_none reference these (c_none.p_id → p)',
                'The delete will fail while rows in c_restrict reference these (c_restrict.p_id → p)',
            ],
        ])->and($admin->emptyImpact($db, 'free'))->toBe(['blockers' => [], 'warnings' => []]);
    });
});

it('rewrites the table name in every CREATE TABLE form', function () {
    $admin = new SqliteTableAdmin(app(DriverRegistry::class)->for(DriverName::Sqlite));

    expect($admin->renameCreateTable('CREATE TABLE t (a)', 't', 'n"w'))->toBe('CREATE TABLE "n""w" (a)')
        ->and($admin->renameCreateTable('CREATE TEMP TABLE IF NOT EXISTS main."t" (a)', 't', 'new'))->toBe('CREATE TEMP TABLE IF NOT EXISTS "new" (a)')
        ->and($admin->renameCreateTable('create temporary table [t](a)', 't', 'new'))->toBe('create temporary table "new"(a)')
        ->and($admin->renameCreateTable('CREATE TABLE `t` (a, p REFERENCES `t`(a), q REFERENCES other(a))', 't', 'new'))->toBe('CREATE TABLE "new" (a, p REFERENCES "new"(a), q REFERENCES other(a))')
        ->and($admin->renameCreateTable("CREATE TABLE /* c */ t (a DEFAULT 't')", 't', 'new'))->toBe("CREATE TABLE /* c */ \"new\" (a DEFAULT 't')")
        ->and($admin->renameCreateIndex('CREATE UNIQUE INDEX IF NOT EXISTS main.[i] ON main.[t] (a)', 'i2', 'new'))->toBe('CREATE UNIQUE INDEX IF NOT EXISTS "i2" ON "new" (a)')
        ->and($admin->renameCreateIndex('CREATE INDEX i ON t (a)', 'i2', 'new'))->toBe('CREATE INDEX "i2" ON "new" (a)');
});
