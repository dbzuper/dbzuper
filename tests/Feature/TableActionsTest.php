<?php

use App\Database\Admin\AdminGuard;
use App\Database\Admin\TableDataMover;
use App\Enums\DriverName;
use App\Enums\TransferDirection;
use App\Enums\TransferMethod;
use App\Enums\TransferStatus;
use App\Models\QueryHistoryEntry;
use App\Models\SavedConnection;
use App\Models\StoredSnapshot;
use App\Models\Transfer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Engines;

beforeEach(function () {
    $this->user = User::factory()->create();
    $pdo = taPdo();
    foreach ([
        'CREATE TABLE "parent" ("id" integer primary key autoincrement, "name" text)',
        'CREATE TABLE "child" ("id" integer primary key, "parent_id" integer references "parent" ("id"))',
        'CREATE TABLE "solo" ("id" integer primary key autoincrement, "label" text)',
        'CREATE INDEX "solo_label" ON "solo" ("label")',
        'CREATE VIEW "solo_view" AS SELECT "id" FROM "solo"',
        "INSERT INTO \"parent\" (\"name\") VALUES ('a'), ('b')",
        'INSERT INTO "child" ("id", "parent_id") VALUES (1, 1)',
        "INSERT INTO \"solo\" (\"label\") VALUES ('x'), ('y'), ('z')",
    ] as $sql) {
        $pdo->exec($sql);
    }
    $this->connection = SavedConnection::factory()->for($this->user)->create([
        'driver' => DriverName::Sqlite, 'host' => null, 'port' => null, 'database' => Engines::sqlitePath(), 'username' => null, 'password' => null,
    ]);
});

afterEach(fn () => Engines::resetSqlite());

function taPdo(): PDO
{
    $pdo = new PDO('sqlite:'.Engines::sqlitePath());
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/** @return list<string> */
function taTables(): array
{
    return taPdo()->query("SELECT name FROM sqlite_master WHERE type IN ('table', 'view') AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
}

function taPost(string $action, array $body, ?SavedConnection $connection = null): TestResponse
{
    return test()->actingAs(test()->user)->postJson(route('api.table-actions.'.$action, [$connection ?? test()->connection]), $body);
}

/** @return array<string, array{string, array<string, mixed>}> route action => body */
function taWriteRoutes(): array
{
    return [
        'preview' => ['preview', ['action' => 'rename', 'table' => 'solo', 'new_name' => 'solo2']],
        'rename' => ['rename', ['table' => 'solo', 'new_name' => 'solo2']],
        'duplicate' => ['duplicate', ['table' => 'solo', 'new_name' => 'solo2', 'rows' => true]],
        'empty' => ['empty', ['table' => 'solo', 'confirm' => 'solo']],
        'drop' => ['drop', ['table' => 'solo', 'confirm' => 'solo']],
        'properties' => ['properties', ['table' => 'solo', 'changes' => ['comment' => 'x']]],
    ];
}

function taBackup(SavedConnection $connection): void
{
    Transfer::create([
        'user_id' => $connection->user_id, 'saved_connection_id' => $connection->id, 'database' => $connection->storageDatabase(),
        'direction' => TransferDirection::Export, 'method' => TransferMethod::Builtin, 'options' => [], 'file_name' => 'dump.sql', 'status' => TransferStatus::Running,
    ]);
}

it('refuses guests', function (string $action, array $body) {
    $this->postJson(route('api.table-actions.'.$action, [$this->connection]), $body)->assertUnauthorized();
})->with(taWriteRoutes());

it('refuses another user\'s connection', function (string $action, array $body) {
    $other = User::factory()->create();
    $this->actingAs($other)->postJson(route('api.table-actions.'.$action, [$this->connection]), $body)->assertForbidden();
    $this->actingAs($other)->getJson(route('api.table-actions.options', [$this->connection, 'solo']))->assertForbidden();
})->with(taWriteRoutes());

it('refuses read-only connections on every write route and the preview, before running anything', function (string $action, array $body) {
    $this->connection->update(['read_only' => true]);

    taPost($action, $body)->assertForbidden()->assertJsonPath('message', 'This connection is read-only');
    expect(taTables())->toBe(['child', 'parent', 'solo', 'solo_view']);
})->with(taWriteRoutes());

it('serves the options of a read-only connection', function () {
    $this->connection->update(['read_only' => true]);

    $this->actingAs($this->user)->getJson(route('api.table-actions.options', [$this->connection, 'solo']))
        ->assertOk()
        ->assertJsonPath('kind', 'table')
        ->assertJsonPath('actions', ['rename', 'duplicate', 'empty', 'drop'])
        ->assertJsonPath('engines', [])
        ->assertJsonPath('charsets', [])
        ->assertJsonPath('not_copied', ['triggers'])
        ->assertJsonPath('properties.editable', [])
        ->assertJsonPath('row_estimate', 3)
        ->assertJsonStructure(['kind', 'actions', 'properties' => ['engine', 'charset', 'collation', 'auto_increment', 'auto_increment_column', 'comment', 'editable'], 'engines', 'charsets', 'row_estimate', 'size_bytes', 'not_copied']);
    $this->actingAs($this->user)->getJson(route('api.table-actions.options', [$this->connection, 'solo_view']))
        ->assertOk()->assertJsonPath('kind', 'view')->assertJsonPath('actions', ['drop'])->assertJsonPath('properties', null);
});

it('needs a database on a server-level connection', function (string $action, array $body) {
    $server = SavedConnection::factory()->for($this->user)->create(['database' => null]);

    taPost($action, $body, $server)->assertNotFound();
    $this->actingAs($this->user)->getJson(route('api.table-actions.options', [$server, 'solo']))->assertNotFound();
})->with(taWriteRoutes());

it('only acts on tables in the schema snapshot', function (string $action, array $body) {
    taPost($action, ['table' => 'nope', 'confirm' => 'nope'] + $body)->assertNotFound();
    $this->actingAs($this->user)->getJson(route('api.table-actions.options', [$this->connection, 'nope']))->assertNotFound();
})->with(taWriteRoutes());

it('needs the table name typed to empty or drop', function (string $action) {
    taPost($action, ['table' => 'solo', 'confirm' => 'Solo'])->assertUnprocessable()->assertJsonValidationErrors(['confirm' => 'Type the table name to confirm']);
    taPost($action, ['table' => 'solo'])->assertUnprocessable()->assertJsonValidationErrors(['confirm' => 'Type the table name to confirm']);
    taPost($action, ['table' => 'solo', 'confirm' => 'solo '])->assertUnprocessable()->assertJsonValidationErrors('confirm');
    expect(taPdo()->query('SELECT count(*) FROM "solo"')->fetchColumn())->toBe(3);
})->with(['empty', 'drop']);

it('validates the input', function () {
    taPost('preview', ['action' => 'truncate', 'table' => 'solo'])->assertUnprocessable()->assertJsonValidationErrors('action');
    taPost('preview', ['action' => 'rename', 'table' => 'solo'])->assertUnprocessable()->assertJsonValidationErrors('new_name');
    taPost('rename', ['table' => 'solo', 'new_name' => ''])->assertUnprocessable()->assertJsonValidationErrors('new_name');
    taPost('rename', ['table' => 'solo', 'new_name' => 'solo'])->assertUnprocessable()->assertJsonValidationErrors(['new_name' => 'Choose a different name']);
    taPost('duplicate', ['table' => 'solo', 'new_name' => 'x', 'rows' => 'many'])->assertUnprocessable()->assertJsonValidationErrors('rows');
    taPost('properties', ['table' => 'solo', 'changes' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('changes');
    taPost('properties', ['table' => 'solo'])->assertUnprocessable()->assertJsonValidationErrors('changes');
    taPost('properties', ['table' => 'solo', 'changes' => ['owner' => 'bob']])->assertUnprocessable()->assertJsonValidationErrors('changes');
    taPost('properties', ['table' => 'solo', 'changes' => ['auto_increment' => 0]])->assertUnprocessable()->assertJsonValidationErrors('changes.auto_increment');
});

it('previews each action with the exact SQL', function () {
    taPost('preview', ['action' => 'rename', 'table' => 'solo', 'new_name' => 'so"lo'])->assertOk()
        ->assertExactJson(['sql' => ['ALTER TABLE "solo" RENAME TO "so""lo"'], 'blockers' => [], 'warnings' => ['view solo_view may stop working']]);
    taPost('preview', ['action' => 'duplicate', 'table' => 'solo', 'new_name' => 'copy', 'rows' => false])->assertOk()
        ->assertJsonPath('blockers', [])
        ->assertJsonPath('warnings', ['Not copied: triggers'])
        ->assertJsonPath('sql.0', 'CREATE TABLE "copy" ("id" integer primary key autoincrement, "label" text)');
    taPost('preview', ['action' => 'empty', 'table' => 'solo'])->assertOk()
        ->assertExactJson(['sql' => ['DELETE FROM "solo"', "DELETE FROM sqlite_sequence WHERE name = 'solo'"], 'blockers' => [], 'warnings' => []]);
    taPost('preview', ['action' => 'empty', 'table' => 'solo', 'restart_identity' => false])->assertOk()
        ->assertJsonPath('sql', ['DELETE FROM "solo"', "DELETE FROM sqlite_sequence WHERE name = 'solo'"]);
    taPost('preview', ['action' => 'drop', 'table' => 'solo'])->assertOk()
        ->assertExactJson(['sql' => ['DROP TABLE "solo"'], 'blockers' => [], 'warnings' => ['View solo_view uses solo']]);
    taPost('preview', ['action' => 'drop', 'table' => 'solo_view'])->assertOk()
        ->assertExactJson(['sql' => ['DROP VIEW "solo_view"'], 'blockers' => [], 'warnings' => []]);
});

it('blocks what the engine or the table doesn\'t allow', function () {
    taPost('preview', ['action' => 'properties', 'table' => 'solo', 'changes' => ['comment' => 'x']])->assertOk()
        ->assertJsonPath('blockers', ['Properties isn\'t available for this table']);
    taPost('preview', ['action' => 'rename', 'table' => 'solo_view', 'new_name' => 'v2'])->assertOk()
        ->assertJsonPath('blockers', ['Rename isn\'t available for this view']);
    taPost('rename', ['table' => 'solo_view', 'new_name' => 'v2'])->assertUnprocessable()
        ->assertJsonPath('blockers', ['Rename isn\'t available for this view']);
    taPost('properties', ['table' => 'solo', 'changes' => ['comment' => 'x']])->assertUnprocessable();
});

it('blocks dropping a referenced table everywhere, and only warns when emptying one that the delete would not touch on SQLite', function () {
    taPost('preview', ['action' => 'drop', 'table' => 'parent'])->assertOk()
        ->assertJsonPath('blockers', ['Referenced by child.parent_id → parent']);
    taPost('drop', ['table' => 'parent', 'confirm' => 'parent'])->assertUnprocessable()
        ->assertJsonPath('blockers', ['Referenced by child.parent_id → parent']);

    $preview = taPost('preview', ['action' => 'empty', 'table' => 'parent'])->assertOk();
    expect($preview->json('blockers'))->toBe([])
        ->and($preview->json('warnings'))->toBe(['The delete will fail while rows in child reference these (child.parent_id → parent)']);
    expect(taTables())->toContain('parent');
});

it('blocks emptying a SQLite table whose delete would cascade or null rows of another table', function (string $rule) {
    $pdo = taPdo();
    $pdo->exec('DROP TABLE "child"');
    $pdo->exec('CREATE TABLE "child" ("id" integer primary key, "parent_id" integer references "parent" ("id") on delete '.$rule.')');
    $pdo->exec('INSERT INTO "child" ("id", "parent_id") VALUES (1, 1)');
    $pdo = null;
    $expected = ["Referenced by child.parent_id → parent (ON DELETE {$rule})"];

    taPost('preview', ['action' => 'empty', 'table' => 'parent'])->assertOk()
        ->assertJsonPath('blockers', $expected)->assertJsonPath('warnings', []);
    taPost('empty', ['table' => 'parent', 'confirm' => 'parent'])->assertUnprocessable()
        ->assertJsonPath('blockers', $expected);
    expect(taPdo()->query('select count(*) from parent')->fetchColumn())->toBe(2)
        ->and(taPdo()->query('select count(*) from child')->fetchColumn())->toBe(1);
})->with(['CASCADE', 'SET NULL', 'SET DEFAULT']);

it('blocks duplicating a SQLite virtual table instead of failing', function () {
    $pdo = taPdo();
    $pdo->exec('CREATE VIRTUAL TABLE "notes" USING fts5(body)');
    $pdo = null;

    taPost('preview', ['action' => 'duplicate', 'table' => 'notes', 'new_name' => 'notes2', 'rows' => true])->assertOk()
        ->assertJsonPath('blockers', ['Only ordinary tables can be duplicated.'])->assertJsonPath('sql', []);
    taPost('duplicate', ['table' => 'notes', 'new_name' => 'notes2', 'rows' => true])->assertUnprocessable()
        ->assertJsonPath('blockers', ['Only ordinary tables can be duplicated.']);
});

it('reads rows and restart_identity the same way when previewing and running', function () {
    taPost('preview', ['action' => 'duplicate', 'table' => 'solo', 'new_name' => 'solo2', 'rows' => '0'])->assertOk();
    $statements = taPost('preview', ['action' => 'duplicate', 'table' => 'solo', 'new_name' => 'solo2', 'rows' => '0'])->json('sql');
    expect(implode(';', $statements))->not->toContain('INSERT INTO');
    $statements = taPost('preview', ['action' => 'duplicate', 'table' => 'solo', 'new_name' => 'solo2', 'rows' => 0])->json('sql');
    expect(implode(';', $statements))->not->toContain('INSERT INTO');
    taPost('duplicate', ['table' => 'solo', 'new_name' => 'solo2', 'rows' => '0'])->assertOk();
    expect(taPdo()->query('select count(*) from solo2')->fetchColumn())->toBe(0);
});

it('warns when DBZuper could not move its pins and positions after a rename or drop', function () {
    $this->mock(TableDataMover::class, function ($mock) {
        $mock->shouldReceive('rename', 'forget')->andThrow(new RuntimeException('boom'));
    });

    taPost('rename', ['table' => 'solo', 'new_name' => 'solo_new'])->assertOk()
        ->assertExactJson(['ok' => true, 'table' => 'solo_new', 'warning' => "The table was renamed, but DBZuper couldn't move its pins and diagram positions."]);
    taPost('drop', ['table' => 'solo_new', 'confirm' => 'solo_new'])->assertOk()
        ->assertJsonPath('warning', "The table was dropped, but DBZuper couldn't move its pins and diagram positions.");
});

it('refuses a new name that is taken, as a blocker and on execute', function (string $taken) {
    taPost('preview', ['action' => 'rename', 'table' => 'solo', 'new_name' => $taken])->assertOk()
        ->assertJsonPath('blockers', ['parent already exists']);
    taPost('rename', ['table' => 'solo', 'new_name' => $taken])->assertUnprocessable()
        ->assertJsonPath('blockers', ['parent already exists']);
    taPost('duplicate', ['table' => 'solo', 'new_name' => $taken, 'rows' => true])->assertUnprocessable()
        ->assertJsonPath('blockers', ['parent already exists']);
    expect(taTables())->toBe(['child', 'parent', 'solo', 'solo_view']);
})->with(['same case' => 'parent', 'other case (SQLite names ignore case)' => 'PARENT']);

it('refuses while a backup of the database runs', function () {
    taBackup($this->connection);

    taPost('preview', ['action' => 'drop', 'table' => 'solo'])->assertOk()
        ->assertJsonPath('blockers', [AdminGuard::BACKUP_RUNNING]);
    taPost('drop', ['table' => 'solo', 'confirm' => 'solo'])->assertConflict()
        ->assertJsonPath('message', 'A backup of this database is already running');
    expect(taTables())->toContain('solo');
});

it('renames a table and moves its pins and layout, recording one history entry', function () {
    DB::table('pinned_tables')->insert(['user_id' => $this->user->id, 'connection_id' => $this->connection->id, 'database' => '', 'table_name' => 'solo', 'position' => 0, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('layout_positions')->insert([
        'connection_id' => $this->connection->id, 'database' => '', 'payload' => json_encode([['table' => 'solo', 'x' => 1.0, 'y' => 2.0], ['table' => 'parent', 'x' => 3.0, 'y' => 4.0]]),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    taPost('rename', ['table' => 'solo', 'new_name' => ' solo 2 '])->assertOk()->assertExactJson(['ok' => true, 'table' => ' solo 2 ']);

    expect(taTables())->toContain(' solo 2 ')->not->toContain('solo')
        ->and($this->connection->pins()->pluck('table_name')->all())->toBe([' solo 2 '])
        ->and(array_column(json_decode((string) DB::table('layout_positions')->value('payload'), true), 'table'))->toBe([' solo 2 ', 'parent']);
    $entries = QueryHistoryEntry::query()->where('connection_id', $this->connection->id)->get();
    expect($entries)->toHaveCount(1)
        ->and($entries[0]->sql)->toBe("-- Rename table: solo →  solo 2 \nALTER TABLE \"solo\" RENAME TO \" solo 2 \"")
        ->and($entries[0]->status)->toBe('ok')
        ->and($entries[0]->kind)->toBe('admin');
});

it('drops a table and forgets its pins', function () {
    DB::table('pinned_tables')->insert(['user_id' => $this->user->id, 'connection_id' => $this->connection->id, 'database' => '', 'table_name' => 'solo_view', 'position' => 0, 'created_at' => now(), 'updated_at' => now()]);

    taPost('drop', ['table' => 'solo_view', 'confirm' => 'solo_view'])->assertOk()->assertExactJson(['ok' => true, 'table' => null]);

    expect(taTables())->not->toContain('solo_view')
        ->and($this->connection->pins()->count())->toBe(0)
        ->and(QueryHistoryEntry::query()->value('sql'))->toBe("-- Drop view: solo_view\nDROP VIEW \"solo_view\"");
});

it('duplicates and empties a table', function () {
    taPost('duplicate', ['table' => 'solo', 'new_name' => 'copy', 'rows' => true])->assertOk()->assertExactJson(['ok' => true, 'table' => 'copy']);
    expect(taPdo()->query('SELECT count(*) FROM "copy"')->fetchColumn())->toBe(3);

    taPost('empty', ['table' => 'copy', 'confirm' => 'copy'])->assertOk()->assertExactJson(['ok' => true, 'table' => 'copy']);
    expect(taPdo()->query('SELECT count(*) FROM "copy"')->fetchColumn())->toBe(0);

    expect(QueryHistoryEntry::query()->orderBy('id')->pluck('sql')->map(fn ($s) => strtok($s, "\n"))->all())
        ->toBe(['-- Duplicate table: solo → copy', '-- Empty table: copy']);
});

it('records a failed statement with the database\'s error and changes nothing else', function () {
    taPdo()->exec('CREATE TRIGGER "keep" BEFORE DELETE ON "solo" BEGIN SELECT RAISE(ABORT, \'rows are kept\'); END');

    $res = taPost('empty', ['table' => 'solo', 'confirm' => 'solo'])->assertUnprocessable();

    expect($res->json('error.message'))->toContain('rows are kept');
    $entry = QueryHistoryEntry::query()->sole();
    expect($entry->status)->toBe('error')
        ->and($entry->error)->toContain('rows are kept')
        ->and($entry->sql)->toBe("-- Empty table: solo\nDELETE FROM \"solo\"");
});

it('refreshes the schema snapshot after each action', function () {
    $this->actingAs($this->user)->getJson(route('api.table-actions.options', [$this->connection, 'solo']))->assertOk();
    $before = StoredSnapshot::query()->max('id');

    taPost('rename', ['table' => 'solo', 'new_name' => 'renamed'])->assertOk();

    $latest = StoredSnapshot::query()->latest('id')->first();
    expect($latest->id)->toBeGreaterThan($before)
        ->and($latest->table('renamed'))->not->toBeNull()
        ->and($latest->table('solo'))->toBeNull();
});

it('warns before copying a big table', function () {
    $this->actingAs($this->user)->getJson(route('api.table-actions.options', [$this->connection, 'solo']))->assertOk();
    $snapshot = StoredSnapshot::query()->latest('id')->first();
    $payload = $snapshot->payload;
    foreach ($payload['tables'] as $i => $table) {
        if ($table['name'] === 'solo') {
            $payload['tables'][$i]['row_count'] = ['count' => 2_500_000, 'kind' => 'estimate'];
            $payload['tables'][$i]['size_bytes'] = 3 * 1024 * 1024 * 1024;
        }
    }
    $snapshot->update(['payload' => $payload]);

    taPost('preview', ['action' => 'duplicate', 'table' => 'solo', 'new_name' => 'copy', 'rows' => true])->assertOk()
        ->assertJsonPath('warnings', ['Not copied: triggers', 'This copies the whole table (≈ 2,500,000 rows, 3 GB). It may take a while and blocks writes to the table meanwhile.']);
    taPost('preview', ['action' => 'duplicate', 'table' => 'solo', 'new_name' => 'copy', 'rows' => false])->assertOk()
        ->assertJsonPath('warnings', ['Not copied: triggers']);
});
