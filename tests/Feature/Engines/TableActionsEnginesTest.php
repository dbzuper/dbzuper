<?php

use App\Enums\TransferDirection;
use App\Enums\TransferMethod;
use App\Enums\TransferStatus;
use App\Models\QueryHistoryEntry;
use App\Models\SavedConnection;
use App\Models\Transfer;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Support\Engines;

const TACT_DB = 'dbzuper_test_tact';

function tactQuote(string $engine, string $name): string
{
    return in_array($engine, ['mysql', 'mariadb'], true)
        ? '`'.str_replace('`', '``', $name).'`'
        : '"'.str_replace('"', '""', $name).'"';
}

function tactPdo(string $engine): PDO
{
    if ($engine === 'sqlite') {
        return new PDO('sqlite:'.Engines::sqlitePath(), options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
    $p = Engines::params($engine);
    $dsn = $engine === 'pgsql'
        ? "pgsql:host={$p['host']};port={$p['port']};dbname=".TACT_DB
        : "mysql:host={$p['host']};port={$p['port']};dbname=".TACT_DB.';charset=utf8mb4';

    return new PDO($dsn, $p['username'], $p['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

function tactDrop(string $engine): void
{
    if ($engine === 'sqlite') {
        Engines::resetSqlite();

        return;
    }
    $server = Engines::serverPdo($engine);
    if ($engine === 'pgsql') {
        // Backends exit asynchronously after their PDO closes; wait for them before dropping.
        for ($i = 0; $i < 50; $i++) {
            if ((int) $server->query("select count(*) from pg_stat_activity where datname = '".TACT_DB."'")->fetchColumn() === 0) {
                break;
            }
            usleep(100_000);
        }
        $server->exec('drop database if exists '.TACT_DB.' with (force)');

        return;
    }
    $server->exec('drop database if exists '.TACT_DB);
}

/** A fresh test database holding $setup, and a saved connection to it owned by a new user. */
function tactSetup(string $engine, array $setup): SavedConnection
{
    Engines::skipUnlessAvailable($engine);
    tactDrop($engine);
    if ($engine !== 'sqlite') {
        Engines::serverPdo($engine)->exec('create database '.TACT_DB.($engine === 'pgsql' ? '' : ' character set utf8mb4 collate utf8mb4_general_ci'));
    }
    $pdo = tactPdo($engine);
    foreach ($setup as $sql) {
        $pdo->exec($sql);
    }
    $pdo = null;

    $connection = Engines::savedConnection($engine, ['database' => $engine === 'sqlite' ? Engines::sqlitePath() : TACT_DB, 'store_history' => true]);
    $connection->user()->associate(User::factory()->create());
    $connection->save();
    test()->actingAs($connection->user);

    return $connection;
}

function tactCall(SavedConnection $connection, string $action, array $body): TestResponse
{
    return test()->postJson(route('api.table-actions.'.$action, [$connection]), $body);
}

function tactCount(string $engine, string $table): int
{
    return (int) tactPdo($engine)->query('select count(*) from '.tactQuote($engine, $table))->fetchColumn();
}

/** @return list<string> tables and views of the test database */
function tactTables(string $engine): array
{
    $sql = match ($engine) {
        'sqlite' => "select name from sqlite_master where type in ('table', 'view') and name not like 'sqlite_%' order by name",
        'pgsql' => "select table_name from information_schema.tables where table_schema = 'public' order by table_name",
        default => 'select table_name from information_schema.tables where table_schema = database() order by table_name',
    };

    $tables = tactPdo($engine)->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    sort($tables);

    return $tables;
}

function tactCreate(string $engine, string $name): string
{
    $id = match ($engine) {
        'sqlite' => 'id integer primary key autoincrement',
        'pgsql' => 'id serial primary key',
        default => 'id int auto_increment primary key',
    };

    return 'create table '.tactQuote($engine, $name)." ({$id}, name varchar(50))";
}

function tactInsert(string $engine, string $name): string
{
    return 'insert into '.tactQuote($engine, $name)." (name) values ('a'), ('b'), ('c')";
}

afterEach(function () {
    foreach (Engines::ENGINES as $engine) {
        if ($engine === 'sqlite') {
            Engines::resetSqlite();
        }
    }
});

it('duplicates, renames, changes properties of, empties and drops a table over HTTP', function (string $engine) {
    $connection = tactSetup($engine, [tactCreate($engine, 'src'), tactInsert($engine, 'src')]);

    try {
        tactCall($connection, 'duplicate', ['table' => 'src', 'new_name' => 'dup', 'rows' => true])->assertOk()->assertExactJson(['ok' => true, 'table' => 'dup']);
        expect(tactCount($engine, 'dup'))->toBe(3);

        tactCall($connection, 'rename', ['table' => 'dup', 'new_name' => 'dup2'])->assertOk()->assertExactJson(['ok' => true, 'table' => 'dup2']);
        expect(tactTables($engine))->toBe(['dup2', 'src']);

        $summaries = ['-- Duplicate table: src → dup', '-- Rename table: dup → dup2'];
        if ($engine !== 'sqlite') {
            $preview = tactCall($connection, 'preview', ['action' => 'properties', 'table' => 'dup2', 'changes' => ['comment' => "it's a copy"]])->assertOk();
            expect($preview->json('blockers'))->toBe([])
                ->and($preview->json('sql.0'))->toBe($engine === 'pgsql' ? "SET lock_timeout = '10s'" : 'SET SESSION lock_wait_timeout = 10');
            tactCall($connection, 'properties', ['table' => 'dup2', 'changes' => ['comment' => "it's a copy"]])->assertOk()->assertExactJson(['ok' => true, 'table' => 'dup2']);
            test()->getJson(route('api.table-actions.options', [$connection, 'dup2']))->assertOk()->assertJsonPath('properties.comment', "it's a copy");
            tactCall($connection, 'preview', ['action' => 'properties', 'table' => 'dup2', 'changes' => ['comment' => "it's a copy"]])->assertOk()
                ->assertJsonPath('blockers', ['Nothing to change']);
            tactCall($connection, 'preview', ['action' => 'properties', 'table' => 'dup2', 'changes' => []])->assertOk()
                ->assertJsonPath('blockers', ['Nothing to change'])->assertJsonPath('sql', []);
            tactCall($connection, 'properties', ['table' => 'dup2', 'changes' => []])->assertUnprocessable()
                ->assertJsonPath('blockers', ['Nothing to change']);
            $summaries[] = '-- Change table properties: dup2';
        }

        tactCall($connection, 'empty', ['table' => 'dup2', 'confirm' => 'dup2'])->assertOk();
        expect(tactCount($engine, 'dup2'))->toBe(0)->and(tactCount($engine, 'src'))->toBe(3);

        tactCall($connection, 'drop', ['table' => 'dup2', 'confirm' => 'dup2'])->assertOk()->assertExactJson(['ok' => true, 'table' => null]);
        expect(tactTables($engine))->toBe(['src']);

        $summaries = [...$summaries, '-- Empty table: dup2', '-- Drop table: dup2'];
        $entries = QueryHistoryEntry::query()->where('connection_id', $connection->id)->orderBy('id')->get();
        expect($entries->map(fn ($e) => strtok($e->sql, "\n"))->all())->toBe($summaries)
            ->and($entries->pluck('status')->unique()->all())->toBe(['ok']);
        if ($engine !== 'sqlite') {
            // The session setting runs first and is part of the record.
            expect(explode("\n", $entries[0]->sql)[1])->toBe($engine === 'pgsql' ? "SET lock_timeout = '10s'" : 'SET SESSION lock_wait_timeout = 10');
        }
    } finally {
        tactDrop($engine);
    }
})->with(['mysql', 'mariadb', 'pgsql', 'sqlite']);

it('handles awkward table names', function (string $engine) {
    $names = ['order items', 'we"ird', 'a`b', 'a.b', 'café'];
    $setup = [];
    foreach ($names as $name) {
        $setup[] = tactCreate($engine, $name);
        $setup[] = tactInsert($engine, $name);
    }
    $connection = tactSetup($engine, $setup);

    try {
        foreach ($names as $name) {
            test()->getJson(route('api.table-actions.options', [$connection, $name]))->assertOk()->assertJsonPath('kind', 'table');
            $preview = tactCall($connection, 'preview', ['action' => 'rename', 'table' => $name, 'new_name' => "{$name} 2"])->assertOk();
            expect($preview->json('blockers'))->toBe([])
                ->and(end($preview->json()['sql']))->toContain(tactQuote($engine, "{$name} 2"));

            tactCall($connection, 'rename', ['table' => $name, 'new_name' => "{$name} 2"])->assertOk();
            tactCall($connection, 'duplicate', ['table' => "{$name} 2", 'new_name' => "{$name} c", 'rows' => true])->assertOk();
            expect(tactCount($engine, "{$name} c"))->toBe(3);
            tactCall($connection, 'empty', ['table' => "{$name} c", 'confirm' => "{$name} c"])->assertOk();
            expect(tactCount($engine, "{$name} c"))->toBe(0);
            tactCall($connection, 'drop', ['table' => "{$name} c", 'confirm' => "{$name} c"])->assertOk();
        }

        $expected = array_map(fn ($n) => "{$n} 2", $names);
        sort($expected);
        $actual = tactTables($engine);
        sort($actual);
        expect($actual)->toBe($expected);
    } finally {
        tactDrop($engine);
    }
})->with(['mysql', 'mariadb', 'pgsql', 'sqlite']);

it('refuses a rename to an existing name, including a case-only difference where names ignore case', function (string $engine) {
    $connection = tactSetup($engine, [tactCreate($engine, 'orders'), tactCreate($engine, 'items')]);

    try {
        tactCall($connection, 'preview', ['action' => 'rename', 'table' => 'items', 'new_name' => 'orders'])->assertOk()
            ->assertJsonPath('blockers', ['orders already exists']);
        tactCall($connection, 'rename', ['table' => 'items', 'new_name' => 'orders'])->assertUnprocessable()
            ->assertJsonPath('blockers', ['orders already exists']);

        // SQLite names always ignore case; MySQL/MariaDB ones only when lower_case_table_names > 0; quoted PostgreSQL
        // names never do.
        $ignoresCase = match ($engine) {
            'sqlite' => true,
            'pgsql' => false,
            default => (int) tactPdo($engine)->query('select @@lower_case_table_names')->fetchColumn() > 0,
        };
        $caseOnly = tactCall($connection, 'rename', ['table' => 'items', 'new_name' => 'Orders']);
        if (! $ignoresCase) {
            // A case-sensitive server: "Orders" is another table.
            $caseOnly->assertOk()->assertExactJson(['ok' => true, 'table' => 'Orders']);
            expect(tactTables($engine))->toBe(['Orders', 'orders']);
        } else {
            $caseOnly->assertUnprocessable()->assertJsonPath('blockers', ['orders already exists']);
            expect(tactTables($engine))->toBe(['items', 'orders']);
        }

        // A case-only rename of the table itself is not a clash with itself.
        if ($ignoresCase) {
            tactCall($connection, 'preview', ['action' => 'rename', 'table' => 'items', 'new_name' => 'Items'])->assertOk()
                ->assertJsonPath('blockers', []);
        }
    } finally {
        tactDrop($engine);
    }
})->with(['mysql', 'mariadb', 'pgsql', 'sqlite']);

it('refuses names longer than the engine allows', function (string $engine, string $name) {
    $connection = tactSetup($engine, [tactCreate($engine, 'src')]);

    try {
        tactCall($connection, 'preview', ['action' => 'rename', 'table' => 'src', 'new_name' => $name])->assertUnprocessable()
            ->assertJsonValidationErrors('new_name');
        tactCall($connection, 'duplicate', ['table' => 'src', 'new_name' => $name, 'rows' => false])->assertUnprocessable()
            ->assertJsonValidationErrors('new_name');
    } finally {
        tactDrop($engine);
    }
})->with([
    'mysql 65 characters' => ['mysql', str_repeat('é', 65)],
    'mariadb 65 characters' => ['mariadb', str_repeat('a', 65)],
    'pgsql 64 bytes' => ['pgsql', str_repeat('é', 32)],
]);

it('refuses a property the table doesn\'t have', function (string $engine) {
    $connection = tactSetup($engine, ['create table plain (code varchar(10) primary key)']);

    try {
        tactCall($connection, 'preview', ['action' => 'properties', 'table' => 'plain', 'changes' => ['auto_increment' => 5]])->assertUnprocessable()
            ->assertJsonValidationErrors('changes');
        tactCall($connection, 'properties', ['table' => 'plain', 'changes' => ['auto_increment' => 5]])->assertUnprocessable()
            ->assertJsonValidationErrors('changes');
    } finally {
        tactDrop($engine);
    }
})->with(['mysql', 'mariadb', 'pgsql']);

it('previews MySQL properties with their warnings', function (string $engine) {
    $connection = tactSetup($engine, [
        'create table parent (id int auto_increment primary key) engine = InnoDB',
        'create table child (id int primary key, parent_id int, foreign key (parent_id) references parent (id)) engine = InnoDB',
    ]);

    try {
        $options = test()->getJson(route('api.table-actions.options', [$connection, 'parent']))->assertOk();
        expect($options->json('engines'))->toContain('InnoDB')
            ->and($options->json('charsets'))->not->toBe([])
            ->and($options->json('properties.editable'))->toContain('auto_increment');

        $preview = tactCall($connection, 'preview', ['action' => 'properties', 'table' => 'parent', 'changes' => [
            'engine' => 'MyISAM', 'charset' => 'latin1', 'collation' => 'latin1_swedish_ci', 'convert' => false, 'auto_increment' => 100,
        ]])->assertOk();
        expect($preview->json('sql'))->toBe(['SET SESSION lock_wait_timeout = 10', 'ALTER TABLE `parent` ENGINE = MyISAM, DEFAULT CHARACTER SET latin1 COLLATE latin1_swedish_ci, AUTO_INCREMENT = 100'])
            ->and($preview->json('blockers'))->toBe([])
            ->and($preview->json('warnings'))->toBe([
                'Foreign keys need InnoDB; MyISAM doesn\'t support them',
                'Existing columns keep their collation',
                'InnoDB won\'t go below the highest existing value + 1',
            ]);

        tactCall($connection, 'preview', ['action' => 'empty', 'table' => 'parent'])->assertOk()
            ->assertJsonPath('blockers', ['Referenced by child.parent_id → parent']);
    } finally {
        tactDrop($engine);
    }
})->with(['mysql', 'mariadb']);

it('restarts PostgreSQL identities only when asked', function () {
    $connection = tactSetup('pgsql', [tactCreate('pgsql', 'src'), tactInsert('pgsql', 'src')]);

    try {
        tactCall($connection, 'preview', ['action' => 'empty', 'table' => 'src', 'restart_identity' => false])->assertOk()
            ->assertJsonPath('sql', ["SET lock_timeout = '10s'", 'TRUNCATE TABLE "public"."src"']);
        tactCall($connection, 'preview', ['action' => 'empty', 'table' => 'src'])->assertOk()
            ->assertJsonPath('sql', ["SET lock_timeout = '10s'", 'TRUNCATE TABLE "public"."src" RESTART IDENTITY']);
    } finally {
        tactDrop('pgsql');
    }
});

it('acts on the database of a server-level workspace', function (string $engine) {
    $fixed = tactSetup($engine, [tactCreate($engine, 'src')]);
    $server = Engines::savedConnection($engine, ['database' => null, 'store_history' => true]);
    $server->user()->associate($fixed->user);
    $server->save();
    $scoped = $server->forDatabase(TACT_DB);

    try {
        tactCall($scoped, 'rename', ['table' => 'src', 'new_name' => 'moved'])->assertOk();
        expect(tactTables($engine))->toBe(['moved'])
            ->and(QueryHistoryEntry::query()->where('connection_id', $server->id)->where('database', TACT_DB)->count())->toBe(1);

        // A backup of another database of the server doesn't hold this one.
        Transfer::create([
            'user_id' => $server->user_id, 'saved_connection_id' => $server->id, 'database' => 'elsewhere',
            'direction' => TransferDirection::Export, 'method' => TransferMethod::Builtin, 'options' => [], 'file_name' => 'd.sql', 'status' => TransferStatus::Running,
        ]);
        tactCall($scoped, 'preview', ['action' => 'drop', 'table' => 'moved'])->assertOk()->assertJsonPath('blockers', []);
    } finally {
        tactDrop($engine);
    }
})->with(['mysql', 'pgsql']);

it('allows a case-only variant of an existing name on a case-sensitive MySQL server', function (string $engine) {
    $connection = tactSetup($engine, [tactCreate($engine, 'orders'), tactCreate($engine, 'items')]);

    try {
        if ((int) tactPdo($engine)->query('select @@lower_case_table_names')->fetchColumn() !== 0) {
            test()->markTestSkipped('The test server ignores table name case (lower_case_table_names > 0).');
        }
        tactCall($connection, 'preview', ['action' => 'rename', 'table' => 'items', 'new_name' => 'Orders'])->assertOk()
            ->assertJsonPath('blockers', []);
        tactCall($connection, 'rename', ['table' => 'orders', 'new_name' => 'Orders'])->assertOk()->assertExactJson(['ok' => true, 'table' => 'Orders']);
        expect(tactTables($engine))->toBe(['Orders', 'items']);
    } finally {
        tactDrop($engine);
    }
})->with(['mysql', 'mariadb']);

it('records a view rename as a view rename', function (string $engine) {
    $connection = tactSetup($engine, [tactCreate($engine, 'src'), 'create view v_src as select id from src']);

    try {
        tactCall($connection, 'rename', ['table' => 'v_src', 'new_name' => 'v_new'])->assertOk()->assertExactJson(['ok' => true, 'table' => 'v_new']);

        expect(tactTables($engine))->toBe(['src', 'v_new'])
            ->and(strtok((string) QueryHistoryEntry::query()->where('connection_id', $connection->id)->sole()->sql, "\n"))->toBe('-- Rename view: v_src → v_new');
    } finally {
        tactDrop($engine);
    }
})->with(['mysql', 'mariadb', 'pgsql']);

it('leaves no half-made copy when a duplicate fails', function (string $engine) {
    // Rows the source holds but a copy with the same definition refuses on insert.
    $setup = match ($engine) {
        // MySQL 8's default sql_mode is strict with NO_ZERO_DATE: a zero date stored without it can't be copied.
        'mysql' => ["set session sql_mode = ''", 'create table src (id int primary key, d date)', "insert into src values (1, '0000-00-00')"],
        // MariaDB can switch CHECK constraints off for a session; the copy's CHECK applies again.
        'mariadb' => ['create table src (id int primary key, n int, constraint positive check (n > 0))', 'set session check_constraint_checks = 0', 'insert into src values (1, -1)'],
        // A NOT VALID CHECK leaves existing rows alone; the copy's (INCLUDING ALL) checks every inserted row.
        'pgsql' => ['create table src (id int primary key, n int)', 'insert into src values (1, -1)', 'alter table src add constraint positive check (n > 0) not valid'],
        'sqlite' => ['create table src (id integer primary key, n int check (n > 0))', 'pragma ignore_check_constraints = on', 'insert into src values (1, -1)'],
    };
    $connection = tactSetup($engine, $setup);

    try {
        $res = tactCall($connection, 'duplicate', ['table' => 'src', 'new_name' => 'dup', 'rows' => true])->assertUnprocessable();

        expect($res->json('error.message'))->not->toBe('')
            ->and(tactTables($engine))->toBe(['src'])
            ->and(tactCount($engine, 'src'))->toBe(1);
        $entry = QueryHistoryEntry::query()->where('connection_id', $connection->id)->sole();
        $ran = explode("\n", (string) $entry->sql);
        expect($entry->status)->toBe('error')
            ->and($entry->error)->not->toBeNull()
            ->and($ran[0])->toBe('-- Duplicate table: src → dup');
        if (in_array($engine, ['mysql', 'mariadb'], true)) {
            // No transactional DDL: the new table is dropped again, and the record says so.
            expect($ran)->toBe([
                '-- Duplicate table: src → dup',
                'SET SESSION lock_wait_timeout = 10',
                'CREATE TABLE `dup` LIKE `src`',
                'INSERT INTO `dup` (`id`, `'.($engine === 'mysql' ? 'd' : 'n').'`) SELECT `id`, `'.($engine === 'mysql' ? 'd' : 'n').'` FROM `src`',
                'DROP TABLE `dup`',
            ]);
        }
    } finally {
        tactDrop($engine);
    }
})->with(['mysql', 'mariadb', 'pgsql', 'sqlite']);

it('renames and duplicates in a PostgreSQL schema whose name is not lowercase', function () {
    $connection = tactSetup('pgsql', [
        'create schema "MySchema"',
        'create table "MySchema".src (id serial primary key, name varchar(50))',
        'create table "MySchema".taken (id int)',
        "insert into \"MySchema\".src (name) values ('a'), ('b')",
    ]);
    $connection->options = ['schema' => 'MySchema'];
    $connection->save();

    try {
        tactCall($connection, 'preview', ['action' => 'rename', 'table' => 'src', 'new_name' => 'taken'])->assertOk()
            ->assertJsonPath('blockers', ['taken already exists']);
        tactCall($connection, 'duplicate', ['table' => 'src', 'new_name' => 'taken', 'rows' => true])->assertUnprocessable();
        tactCall($connection, 'duplicate', ['table' => 'src', 'new_name' => 'src_copy', 'rows' => true])->assertOk();
        tactCall($connection, 'rename', ['table' => 'src_copy', 'new_name' => 'moved'])->assertOk();
        expect((int) tactPdo('pgsql')->query('select count(*) from "MySchema".moved')->fetchColumn())->toBe(2);
    } finally {
        tactDrop('pgsql');
    }
});

it('blocks emptying a SQLite table whose delete would cascade into another table', function () {
    $connection = tactSetup('sqlite', [
        'create table parent (id integer primary key)',
        'create table kid (id integer primary key, parent_id int references parent (id) on delete cascade)',
        'create table plain (id integer primary key, parent_id int references parent (id))',
        'insert into parent (id) values (1)',
        'insert into kid (id, parent_id) values (1, 1)',
    ]);

    try {
        tactCall($connection, 'preview', ['action' => 'empty', 'table' => 'parent'])->assertOk()
            ->assertJsonPath('blockers', ['Referenced by kid.parent_id → parent (ON DELETE CASCADE)'])
            ->assertJsonPath('warnings', ['The delete will fail while rows in plain reference these (plain.parent_id → parent)']);
        tactCall($connection, 'empty', ['table' => 'parent', 'confirm' => 'parent'])->assertUnprocessable();
        expect(tactCount('sqlite', 'kid'))->toBe(1);
    } finally {
        tactDrop('sqlite');
    }
});
