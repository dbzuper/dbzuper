<?php

use App\Database\Admin\DatabaseActions;
use App\Database\Admin\DatabaseDataMover;
use App\Database\Admin\RenamePlan;
use App\Database\Admin\RenameRunner;
use App\Enums\DatabaseRenameStatus;
use App\Enums\TransferDirection;
use App\Enums\TransferMethod;
use App\Models\DatabaseRename;
use App\Models\LayoutPosition;
use App\Models\PinnedTable;
use App\Models\QueryHistoryEntry;
use App\Models\SavedConnection;
use App\Models\User;
use App\Transfers\TransferStarter;
use Illuminate\Database\Connection;
use Tests\Support\Engines;

const ACT_DB = 'dbzuper_test_act';
const ACT_NEW = 'dbzuper_test_act_new';

function actQuote(string $engine, string $name): string
{
    return $engine === 'pgsql' ? '"'.str_replace('"', '""', $name).'"' : '`'.str_replace('`', '``', $name).'`';
}

function actCleanup(string $engine): void
{
    $pdo = Engines::serverPdo($engine);
    foreach ([ACT_DB, ACT_NEW] as $name) {
        $pdo->exec('drop database if exists '.actQuote($engine, $name).($engine === 'pgsql' ? ' with (force)' : ''));
    }
}

function actExists(string $engine, string $name): bool
{
    $pdo = Engines::serverPdo($engine);
    $sql = $engine === 'pgsql'
        ? 'select count(*) from pg_database where datname = ?'
        : 'select count(*) from information_schema.SCHEMATA where SCHEMA_NAME = ?';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$name]);

    return (int) $stmt->fetchColumn() > 0;
}

/** @return list<string> */
function actDropSql(string $engine): array
{
    $drop = 'DROP DATABASE '.actQuote($engine, ACT_DB);

    return $engine === 'pgsql' ? [$drop] : ['SET SESSION lock_wait_timeout = 10', $drop];
}

/** A database with two tables and (MySQL) a view, so a MySQL rename runs several steps. */
function actFixture(string $engine): void
{
    $pdo = Engines::serverPdo($engine);
    $pdo->exec('create database '.actQuote($engine, ACT_DB));
    if ($engine === 'pgsql') {
        $p = Engines::params('pgsql');
        $db = new PDO("pgsql:host={$p['host']};port={$p['port']};dbname=".ACT_DB, $p['username'], $p['password']);
        $db->exec('create table customers (id int primary key)');
        $db = null;
        // The server ends a closed session's backend asynchronously; wait so it doesn't count as another session.
        $check = $pdo->prepare('select count(*) from pg_stat_activity where datname = ?');
        for ($try = 0; $try < 50; $try++) {
            $check->execute([ACT_DB]);
            if ((int) $check->fetchColumn() === 0) {
                break;
            }
            usleep(100_000);
        }

        return;
    }
    $d = actQuote($engine, ACT_DB);
    $pdo->exec("create table {$d}.customers (id int primary key)");
    $pdo->exec("create table {$d}.orders (id int primary key, customer_id int, foreign key (customer_id) references {$d}.customers(id))");
    $pdo->exec("create view {$d}.v_orders as select id from {$d}.orders");
}

function actServer(string $engine): SavedConnection
{
    $connection = Engines::savedConnection($engine, ['database' => null, 'store_history' => true]);
    $connection->user()->associate(User::factory()->create());
    $connection->save();

    return $connection;
}

/** @return list<string> */
function actHistory(SavedConnection $server, string $database): array
{
    return QueryHistoryEntry::query()->where('connection_id', $server->id)->where('database', $database)->pluck('sql')->all();
}

beforeEach(function () {
    $this->actEngine = null;
});

afterEach(function () {
    if ($this->actEngine !== null) {
        actCleanup($this->actEngine);
    }
});

function actStart(string $engine): SavedConnection
{
    Engines::skipUnlessAvailable($engine);
    test()->actEngine = $engine;
    actCleanup($engine);

    return actServer($engine);
}

it('creates a database and records it under the new name', function (string $engine) {
    $server = actStart($engine);

    $this->actingAs($server->user)->postJson('/api/c/'.$server->id.'/databases', ['name' => ACT_DB])
        ->assertCreated()->assertExactJson(['name' => ACT_DB]);

    expect(actExists($engine, ACT_DB))->toBeTrue()
        ->and(actHistory($server, ACT_DB))->toBe(['-- Create database: '.ACT_DB."\nCREATE DATABASE ".actQuote($engine, ACT_DB)]);
    expect(QueryHistoryEntry::query()->where('connection_id', $server->id)->value('kind'))->toBe('admin');

    $this->postJson('/api/c/'.$server->id.'/databases', ['name' => ACT_DB])->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => 'That database already exists']);
})->with(['mysql', 'mariadb', 'pgsql']);

it('creates a MySQL database with a charset and collation', function (string $engine) {
    $server = actStart($engine);

    $this->actingAs($server->user)->postJson('/api/c/'.$server->id.'/databases', ['name' => ACT_DB, 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_bin'])
        ->assertCreated();

    $options = $this->getJson('/api/c/'.$server->id.'/databases/options?database='.ACT_DB)->assertOk()->json();
    expect($options['current'])->toBe(['charset' => 'utf8mb4', 'collation' => 'utf8mb4_bin'])
        ->and($options['supports_collation'])->toBeTrue()
        ->and(collect($options['charsets'])->firstWhere('name', 'utf8mb4')['collations'])->toContain('utf8mb4_bin');

    $this->putJson('/api/c/'.$server->id.'/databases/'.ACT_DB.'/collation', ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'])->assertOk();
    expect($this->getJson('/api/c/'.$server->id.'/databases/options?database='.ACT_DB)->json('current'))
        ->toBe(['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'])
        ->and(actHistory($server, ACT_DB)[1])->toBe('-- Change collation: '.ACT_DB.' → utf8mb4 / utf8mb4_unicode_ci
SET SESSION lock_wait_timeout = 10
ALTER DATABASE `'.ACT_DB.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

    $this->postJson('/api/c/'.$server->id.'/databases', ['name' => ACT_NEW, 'charset' => 'utf8mb4', 'collation' => 'latin1_swedish_ci'])
        ->assertUnprocessable()->assertJsonValidationErrors('collation');
    $this->postJson('/api/c/'.$server->id.'/databases', ['name' => ACT_NEW, 'charset' => 'no_such_charset'])
        ->assertUnprocessable()->assertJsonValidationErrors('charset');
})->with(['mysql', 'mariadb']);

it('reports PostgreSQL options without charsets and refuses a create charset', function () {
    $server = actStart('pgsql');

    $this->actingAs($server->user)->getJson('/api/c/'.$server->id.'/databases/options')->assertOk()
        ->assertExactJson(['charsets' => [], 'defaults' => null, 'current' => null, 'supports_collation' => false]);
    $this->postJson('/api/c/'.$server->id.'/databases', ['name' => ACT_DB, 'charset' => 'UTF8'])
        ->assertUnprocessable()->assertJsonValidationErrors('charset');
});

it('renames a database, carrying its pins and layout, running the SQL it previewed', function (string $engine) {
    $server = actStart($engine);
    actFixture($engine);
    $scoped = $server->forDatabase(ACT_DB);
    $scoped->pins()->create(['user_id' => $server->user_id, 'table_name' => 'customers', 'position' => 1]);
    $scoped->layout()->create(['payload' => ['nodes' => []]]);

    $preview = $this->actingAs($server->user)->postJson('/api/c/'.$server->id.'/databases/preview', ['action' => 'rename', 'name' => ACT_DB, 'new_name' => ACT_NEW])
        ->assertOk()->json();
    expect($preview['blockers'])->toBe([])
        ->and($preview['steps'])->not->toBeEmpty();

    $response = $this->postJson('/api/c/'.$server->id.'/databases/'.ACT_DB.'/rename', ['new_name' => ACT_NEW])->assertOk();

    expect($response->json('name'))->toBe(ACT_NEW)
        ->and(DatabaseRename::find($response->json('rename_id'))->status)->toBe(DatabaseRenameStatus::Done)
        ->and(actExists($engine, ACT_DB))->toBeFalse()
        ->and(actExists($engine, ACT_NEW))->toBeTrue()
        ->and(PinnedTable::query()->where('connection_id', $server->id)->value('database'))->toBe(ACT_NEW)
        ->and(LayoutPosition::query()->where('connection_id', $server->id)->value('database'))->toBe(ACT_NEW)
        ->and(actHistory($server, ACT_NEW))->toBe(['-- Rename database: '.ACT_DB.' → '.ACT_NEW."\n".implode("\n", $preview['sql'])]);
})->with(['mysql', 'mariadb', 'pgsql']);

it('refuses a rename with blockers', function () {
    $server = actStart('pgsql');
    actFixture('pgsql');
    $p = Engines::params('pgsql');
    $holder = new PDO("pgsql:host={$p['host']};port={$p['port']};dbname=".ACT_DB, $p['username'], $p['password']);
    $holder->query('select 1');

    $this->actingAs($server->user)->postJson('/api/c/'.$server->id.'/databases/'.ACT_DB.'/rename', ['new_name' => ACT_NEW])
        ->assertUnprocessable()->assertJson(['blockers' => ['1 other session is connected to '.ACT_DB]]);
    $this->deleteJson('/api/c/'.$server->id.'/databases/'.ACT_DB, ['confirm' => ACT_DB])
        ->assertUnprocessable()->assertJsonPath('blockers.0', '1 other session is connected to '.ACT_DB);

    expect(DatabaseRename::query()->count())->toBe(0)
        ->and(actExists('pgsql', ACT_DB))->toBeTrue();
    $holder = null;
});

it('drops a database and forgets its layout', function (string $engine) {
    $server = actStart($engine);
    actFixture($engine);
    $server->forDatabase(ACT_DB)->layout()->create(['payload' => ['nodes' => []]]);

    $preview = $this->actingAs($server->user)->postJson('/api/c/'.$server->id.'/databases/preview', ['action' => 'drop', 'name' => ACT_DB])->assertOk()->json();
    expect($preview['sql'])->toBe(actDropSql($engine))
        ->and($preview['blockers'])->toBe([]);

    $this->deleteJson('/api/c/'.$server->id.'/databases/'.ACT_DB, ['confirm' => ACT_DB])->assertOk();

    expect(actExists($engine, ACT_DB))->toBeFalse()
        ->and(LayoutPosition::query()->where('connection_id', $server->id)->count())->toBe(0)
        ->and(actHistory($server, ACT_DB))->toBe(['-- Drop database: '.ACT_DB."\n".implode("\n", actDropSql($engine))]);
})->with(['mysql', 'mariadb', 'pgsql']);

it('gives up a drop that waits on another session\'s metadata lock', function (string $engine) {
    $server = actStart($engine);
    actFixture($engine);
    // No default database, so PROCESSLIST doesn't show the session as using the database.
    $holder = Engines::serverPdo($engine);
    $holder->exec('begin');
    $holder->query('select * from '.actQuote($engine, ACT_DB).'.customers')->fetchAll();

    try {
        $started = microtime(true);
        $this->actingAs($server->user)->deleteJson('/api/c/'.$server->id.'/databases/'.ACT_DB, ['confirm' => ACT_DB])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['kind', 'message']]);
        expect(microtime(true) - $started)->toBeLessThan(15.0);
    } finally {
        $holder->exec('rollback');
        $holder = null;
    }

    $entry = QueryHistoryEntry::query()->where('connection_id', $server->id)->where('database', ACT_DB)->sole();
    expect($entry->status)->toBe('error')
        ->and($entry->sql)->toBe('-- Drop database: '.ACT_DB."\n".implode("\n", actDropSql($engine)))
        ->and(actExists($engine, ACT_DB))->toBeTrue();
})->with(['mysql', 'mariadb']);

it('records a failed rename under the old name', function () {
    $server = actStart('mysql');
    actFixture('mysql');
    $holder = Engines::serverPdo('mysql');
    $holder->exec('begin');
    $holder->query('select * from '.actQuote('mysql', ACT_DB).'.customers')->fetchAll();

    try {
        $response = $this->actingAs($server->user)->postJson('/api/c/'.$server->id.'/databases/'.ACT_DB.'/rename', ['new_name' => ACT_NEW])
            ->assertUnprocessable()->assertJson(['undone' => true]);
    } finally {
        $holder->exec('rollback');
        $holder = null;
    }

    $record = DatabaseRename::query()->sole();
    expect($response->json('rename_id'))->toBe($record->id)
        ->and($record->status)->toBe(DatabaseRenameStatus::Failed)
        ->and(actHistory($server, ACT_NEW))->toBe([])
        ->and(actExists('mysql', ACT_DB))->toBeTrue()
        ->and(actExists('mysql', ACT_NEW))->toBeFalse();
    $entry = QueryHistoryEntry::query()->where('connection_id', $server->id)->where('database', ACT_DB)->sole();
    expect($entry->status)->toBe('error')
        ->and($entry->sql)->toStartWith('-- Rename database: '.ACT_DB.' → '.ACT_NEW."\nSET SESSION lock_wait_timeout = 10\n")
        ->and($entry->sql)->toContain('RENAME TABLE')
        ->and($entry->error)->toBe($record->error);
});

it('refuses to drop or rename a database while it is being backed up', function () {
    $server = actStart('mysql');
    actFixture('mysql');
    TransferStarter::start($server->forDatabase(ACT_DB), $server->user, TransferDirection::Export, TransferMethod::Builtin, [], 'dump.sql', null);
    $this->actingAs($server->user);

    $this->deleteJson('/api/c/'.$server->id.'/databases/'.ACT_DB, ['confirm' => ACT_DB])
        ->assertStatus(409)->assertExactJson(['message' => 'A backup of this database is already running']);
    $this->putJson('/api/c/'.$server->id.'/databases/'.ACT_DB.'/collation', ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_bin'])
        ->assertStatus(409);
    $this->postJson('/api/c/'.$server->id.'/databases/'.ACT_DB.'/rename', ['new_name' => ACT_NEW])
        ->assertUnprocessable()->assertJsonPath('blockers', ['A backup of this database is already running']);
    expect($this->postJson('/api/c/'.$server->id.'/databases/preview', ['action' => 'drop', 'name' => ACT_DB])->json('blockers'))
        ->toBe(['A backup of this database is already running']);

    expect(actExists('mysql', ACT_DB))->toBeTrue();
});

it('records a failed create with the database error', function () {
    $server = actStart('mysql');
    // Passes DBZuper's checks, but MySQL refuses names that end in a space.
    $name = ACT_DB.' ';

    $this->actingAs($server->user)->postJson('/api/c/'.$server->id.'/databases', ['name' => $name])
        ->assertUnprocessable()->assertJsonStructure(['error' => ['kind', 'message']]);

    $entry = QueryHistoryEntry::query()->where('connection_id', $server->id)->sole();
    expect($entry->database)->toBe($name)
        ->and($entry->status)->toBe('error')
        ->and($entry->sql)->toBe("-- Create database: {$name}
CREATE DATABASE `{$name}`")
        ->and($entry->error)->not->toBeEmpty();
});

it('reports a login the server refuses as a database error, without a history entry', function () {
    $server = actStart('mysql');
    $server->forceFill(['username' => 'dbzuper_test_act_nobody', 'password' => 'x'])->save();

    $this->actingAs($server->user)->postJson('/api/c/'.$server->id.'/databases', ['name' => ACT_DB])
        ->assertUnprocessable()->assertJsonPath('error.kind', 'auth');

    expect(QueryHistoryEntry::query()->where('connection_id', $server->id)->count())->toBe(0);
});

it('records a failed drop in history as an error', function () {
    $server = actStart('mysql');

    // Validation can't see a database that vanished between the preview and the drop: the server's error is final.
    $this->actingAs($server->user)->deleteJson('/api/c/'.$server->id.'/databases/'.ACT_DB, ['confirm' => ACT_DB])
        ->assertUnprocessable()->assertJsonStructure(['error' => ['kind', 'message']]);

    $entry = QueryHistoryEntry::query()->where('connection_id', $server->id)->where('database', ACT_DB)->sole();
    expect($entry->status)->toBe('error')
        ->and($entry->error)->toContain(ACT_DB);
});

it('lists what each database holds for a rename that needs attention', function (string $engine) {
    $server = actStart($engine);
    actFixture($engine);
    DatabaseRename::create([
        'saved_connection_id' => $server->id, 'user_id' => $server->user_id,
        'old_name' => ACT_DB, 'new_name' => ACT_NEW, 'status' => DatabaseRenameStatus::UndoFailed, 'step' => 4,
    ]);

    $renames = $this->actingAs($server->user)->getJson('/api/c/'.$server->id.'/databases')->assertOk()->json('renames');

    expect($renames)->toHaveCount(1)
        ->and($renames[0]['contents'])->toBe([
            ['name' => ACT_DB, 'exists' => true, 'objects' => $engine === 'pgsql' ? [] : ['tables' => ['customers', 'orders'], 'views' => ['v_orders']]],
            ['name' => ACT_NEW, 'exists' => false, 'objects' => []],
        ]);
})->with(['mysql', 'mariadb', 'pgsql']);

it('keeps a rename running past the time limit and a client that goes away', function () {
    $server = actStart('pgsql');
    actFixture('pgsql');
    $seen = new ArrayObject;
    $this->app->instance(RenameRunner::class, new class($seen) extends RenameRunner
    {
        public function __construct(private ArrayObject $seen) {}

        public function run(Connection $db, RenamePlan $plan, DatabaseRename $record): void
        {
            $this->seen['abort'] = ignore_user_abort();
            $this->seen['limit'] = ini_get('max_execution_time');
            parent::run($db, $plan, $record);
        }
    });
    $before = ignore_user_abort(false);
    set_time_limit(300);

    try {
        $this->actingAs($server->user)->postJson('/api/c/'.$server->id.'/databases/'.ACT_DB.'/rename', ['new_name' => ACT_NEW])->assertOk();
        expect($seen['abort'])->toBe(1)
            ->and($seen['limit'])->toBe('0')
            ->and(ignore_user_abort())->toBe(0);
    } finally {
        set_time_limit(0);
        ignore_user_abort((bool) $before);
    }
});

it('warns when the rename succeeded but DBZuper data did not move, and when a drop could not forget it', function () {
    $server = actStart('pgsql');
    actFixture('pgsql');
    $mover = $this->mock(DatabaseDataMover::class);
    $mover->shouldReceive('move')->once()->andThrow(new RuntimeException('app database is gone'));
    $mover->shouldReceive('forget')->once()->andThrow(new RuntimeException('app database is gone'));

    $this->actingAs($server->user)->postJson('/api/c/'.$server->id.'/databases/'.ACT_DB.'/rename', ['new_name' => ACT_NEW])
        ->assertOk()->assertJsonPath('warning', DatabaseActions::RENAME_DATA_WARNING);
    expect(actExists('pgsql', ACT_NEW))->toBeTrue();

    $this->deleteJson('/api/c/'.$server->id.'/databases/'.ACT_NEW, ['confirm' => ACT_NEW])
        ->assertOk()->assertJsonPath('warning', DatabaseActions::DROP_DATA_WARNING);
    expect(actExists('pgsql', ACT_NEW))->toBeFalse();
});
