<?php

use App\Database\Admin\DatabaseActionBlocked;
use App\Database\Admin\DatabaseActionConflict;
use App\Database\Admin\DatabaseActions;
use App\Database\Admin\RenameFailed;
use App\Database\DatabaseLister;
use App\Database\DatabaseListing;
use App\Enums\DatabaseRenameStatus;
use App\Enums\DriverName;
use App\Models\DatabaseRename;
use App\Models\SavedConnection;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->server = SavedConnection::factory()->for($this->user)->create(['database' => null]);
    $this->actions = $this->mock(DatabaseActions::class);
});

/** @return array{string, string, array<string, mixed>} method, path below /api/c/{id}, body */
function adminRoutes(): array
{
    return [
        'options' => ['get', '/databases/options', []],
        'preview' => ['post', '/databases/preview', ['action' => 'create', 'name' => 'shop_v2']],
        'create' => ['post', '/databases', ['name' => 'shop_v2']],
        'rename' => ['post', '/databases/shop/rename', ['new_name' => 'shop_v2']],
        'collation' => ['put', '/databases/shop/collation', ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_bin']],
        'drop' => ['delete', '/databases/shop', ['confirm' => 'shop']],
    ];
}

function adminCall(string $method, string $ref, string $path, array $body = []): TestResponse
{
    if (str_contains($path, '{rename}')) {
        $server = test()->server;
        $rename = DatabaseRename::create([
            'saved_connection_id' => $server->id, 'user_id' => $server->user_id,
            'old_name' => 'shop', 'new_name' => 'shop_v2', 'status' => DatabaseRenameStatus::UndoFailed,
        ]);
        $path = str_replace('{rename}', (string) $rename->id, $path);
    }
    $url = '/api/c/'.$ref.$path;

    return $method === 'get' ? test()->getJson($url) : test()->{$method.'Json'}($url, $body);
}

it('has no database actions for fixed connections, scoped refs or SQLite', function (string $method, string $path, array $body) {
    $fixed = SavedConnection::factory()->for($this->user)->create(['database' => 'app']);
    $sqlite = SavedConnection::factory()->for($this->user)->create(['driver' => DriverName::Sqlite, 'database' => null, 'host' => null]);
    $this->actingAs($this->user);

    adminCall($method, (string) $fixed->id, $path, $body)->assertNotFound();
    adminCall($method, $this->server->id.':shop', $path, $body)->assertNotFound();
    adminCall($method, (string) $sqlite->id, $path, $body)->assertNotFound();
})->with([...adminRoutes(), 'dismiss' => ['post', '/database-renames/{rename}/dismiss', []]]);

it('forbids other users', function (string $method, string $path, array $body) {
    $this->actingAs(User::factory()->create());

    adminCall($method, (string) $this->server->id, $path, $body)->assertForbidden();
})->with(adminRoutes());

it('refuses every action on a read-only connection', function (string $method, string $path, array $body) {
    $this->server->forceFill(['read_only' => true])->save();
    $this->actingAs($this->user);

    adminCall($method, (string) $this->server->id, $path, $body)->assertForbidden()
        ->assertJson(['message' => 'This connection is read-only']);
})->with(adminRoutes());

it('returns the charset options', function () {
    $this->actions->shouldReceive('options')->once()->withArgs(fn ($s, $db) => $s->id === $this->server->id && $db === 'shop')->andReturn([
        'charsets' => [['name' => 'utf8mb4', 'default_collation' => 'utf8mb4_0900_ai_ci', 'collations' => ['utf8mb4_bin', 'utf8mb4_0900_ai_ci']]],
        'defaults' => ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_0900_ai_ci'],
        'current' => ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_bin'],
        'supports_collation' => true,
    ]);

    $this->actingAs($this->user)->getJson('/api/c/'.$this->server->id.'/databases/options?database=shop')->assertOk()
        ->assertJsonPath('charsets.0.name', 'utf8mb4')
        ->assertJsonPath('current.collation', 'utf8mb4_bin');
});

it('previews an action', function () {
    $this->actions->shouldReceive('preview')->once()
        ->withArgs(fn ($s, $action, $input) => $action === 'rename' && $input['name'] === 'shop' && $input['new_name'] === 'shop_v2')
        ->andReturn(['sql' => ['ALTER DATABASE "shop" RENAME TO "shop_v2"'], 'blockers' => [], 'warnings' => [], 'inventory' => null, 'steps' => null]);

    $this->actingAs($this->user)->postJson('/api/c/'.$this->server->id.'/databases/preview', ['action' => 'rename', 'name' => 'shop', 'new_name' => 'shop_v2'])
        ->assertOk()->assertJsonPath('sql.0', 'ALTER DATABASE "shop" RENAME TO "shop_v2"');
});

it('rejects an unknown preview action', function () {
    $this->actingAs($this->user)->postJson('/api/c/'.$this->server->id.'/databases/preview', ['action' => 'truncate', 'name' => 'shop'])
        ->assertUnprocessable()->assertJsonValidationErrors('action');
});

it('creates a database', function () {
    $this->actions->shouldReceive('create')->once()
        ->withArgs(fn ($s, $u, $name, $charset, $collation) => $u->is($this->user) && $name === 'shop_v2' && $charset === 'utf8mb4' && $collation === null);

    $this->actingAs($this->user)->postJson('/api/c/'.$this->server->id.'/databases', ['name' => 'shop_v2', 'charset' => 'utf8mb4'])
        ->assertCreated()->assertExactJson(['name' => 'shop_v2']);
});

it('rejects system database names and over-long names', function () {
    $this->actingAs($this->user);
    $url = '/api/c/'.$this->server->id.'/databases';

    $this->postJson($url, ['name' => 'mysql'])->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => 'That name is reserved for a system database']);
    $this->postJson($url, ['name' => str_repeat('a', 65)])->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => 'Use at most 64 characters']);
    $this->postJson($url, ['name' => 'a/b'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson($url.'/shop/rename', ['new_name' => 'sys'])->assertUnprocessable()
        ->assertJsonValidationErrors(['new_name' => 'That name is reserved for a system database']);
    $this->postJson($url.'/mysql/rename', ['new_name' => 'shop'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->deleteJson($url.'/mysql', ['confirm' => 'mysql'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->putJson($url.'/sys/collation', ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_bin'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson($url.'/preview', ['action' => 'drop', 'name' => 'performance_schema'])->assertUnprocessable()->assertJsonValidationErrors('name');
});

it('limits PostgreSQL names to 63 bytes', function () {
    $pg = SavedConnection::factory()->for($this->user)->create(['driver' => DriverName::Postgres, 'database' => null]);

    $this->actingAs($this->user)->postJson('/api/c/'.$pg->id.'/databases', ['name' => str_repeat('é', 32)])
        ->assertUnprocessable()->assertJsonValidationErrors(['name' => 'Use at most 63 bytes']);
    $this->actingAs($this->user)->postJson('/api/c/'.$pg->id.'/databases', ['name' => 'template1'])
        ->assertUnprocessable()->assertJsonValidationErrors(['name' => 'That name is reserved for a system database']);
});

it('drops a database only when the name is typed to confirm', function () {
    $this->actingAs($this->user);
    $url = '/api/c/'.$this->server->id.'/databases/shop';

    $this->deleteJson($url, ['confirm' => 'shops'])->assertUnprocessable()
        ->assertJsonValidationErrors(['confirm' => 'Type the database name to confirm']);
    $this->deleteJson($url, [])->assertUnprocessable()
        ->assertJsonValidationErrors(['confirm' => 'Type the database name to confirm']);

    $this->actions->shouldReceive('drop')->once()->withArgs(fn ($s, $u, $name) => $name === 'shop')->andReturn(null);
    $this->deleteJson($url, ['confirm' => 'shop'])->assertOk()->assertExactJson(['name' => 'shop', 'warning' => null]);
});

it('passes on a drop warning about DBZuper data', function () {
    $this->actions->shouldReceive('drop')->once()->andReturn(DatabaseActions::DROP_DATA_WARNING);

    $this->actingAs($this->user)->deleteJson('/api/c/'.$this->server->id.'/databases/shop', ['confirm' => 'shop'])
        ->assertOk()->assertExactJson(['name' => 'shop', 'warning' => DatabaseActions::DROP_DATA_WARNING]);
});

it('keeps spaces in names exactly as typed', function () {
    $this->actions->shouldReceive('drop')->once()->withArgs(fn ($s, $u, $name) => $name === 'shop ');

    $this->actingAs($this->user)->deleteJson('/api/c/'.$this->server->id.'/databases/'.rawurlencode('shop '), ['confirm' => 'shop '])
        ->assertOk();
});

it('changes a database collation', function () {
    $this->actions->shouldReceive('changeCollation')->once()
        ->withArgs(fn ($s, $u, $name, $charset, $collation) => $name === 'shop' && $charset === 'utf8mb4' && $collation === 'utf8mb4_bin');

    $this->actingAs($this->user)->putJson('/api/c/'.$this->server->id.'/databases/shop/collation', ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_bin'])
        ->assertOk()->assertExactJson(['name' => 'shop', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_bin']);
});

it('renames a database', function () {
    $record = DatabaseRename::create([
        'saved_connection_id' => $this->server->id, 'user_id' => $this->user->id,
        'old_name' => 'shop', 'new_name' => 'shop_v2', 'status' => DatabaseRenameStatus::Done,
    ]);
    $this->actions->shouldReceive('rename')->once()
        ->withArgs(fn ($s, $u, $old, $new) => $old === 'shop' && $new === 'shop_v2')->andReturn(['rename' => $record, 'warning' => null]);

    $this->actingAs($this->user)->postJson('/api/c/'.$this->server->id.'/databases/shop/rename', ['new_name' => 'shop_v2'])
        ->assertOk()->assertExactJson(['name' => 'shop_v2', 'rename_id' => $record->id, 'warning' => null]);
});

it('passes on a rename warning about DBZuper data', function () {
    $record = DatabaseRename::create([
        'saved_connection_id' => $this->server->id, 'user_id' => $this->user->id,
        'old_name' => 'shop', 'new_name' => 'shop_v2', 'status' => DatabaseRenameStatus::Done,
    ]);
    $this->actions->shouldReceive('rename')->once()->andReturn(['rename' => $record, 'warning' => DatabaseActions::RENAME_DATA_WARNING]);

    $this->actingAs($this->user)->postJson('/api/c/'.$this->server->id.'/databases/shop/rename', ['new_name' => 'shop_v2'])
        ->assertOk()->assertJsonPath('warning', DatabaseActions::RENAME_DATA_WARNING);
});

it('rejects renaming a database to its own name', function () {
    $this->actingAs($this->user)->postJson('/api/c/'.$this->server->id.'/databases/shop/rename', ['new_name' => 'shop'])
        ->assertUnprocessable()->assertJsonValidationErrors(['new_name' => 'Choose a different name']);
});

it('reports a failed rename with its step and whether it was undone', function () {
    $this->actions->shouldReceive('rename')->once()->andThrow(new RenameFailed(4, 'Move 2 tables to shop_v2', 'Lock wait timeout exceeded', true, renameId: 77));

    $this->actingAs($this->user)->postJson('/api/c/'.$this->server->id.'/databases/shop/rename', ['new_name' => 'shop_v2'])
        ->assertUnprocessable()
        ->assertJson([
            'message' => 'Step 4 (Move 2 tables to shop_v2): Lock wait timeout exceeded',
            'step' => 4,
            'label' => 'Move 2 tables to shop_v2',
            'undone' => true,
            'rename_id' => 77,
            'definitions_sql' => null,
            'definitions_database' => null,
            'contents' => null,
        ]);
});

it('says what is in each database when the undo of a rename failed', function () {
    $record = DatabaseRename::create([
        'saved_connection_id' => $this->server->id, 'user_id' => $this->user->id,
        'old_name' => 'shop', 'new_name' => 'shop_v2', 'status' => DatabaseRenameStatus::UndoFailed,
        'definitions' => [['kind' => 'view', 'name' => 'v', 'sql' => 'CREATE VIEW `shop`.`v` AS SELECT 1']],
    ]);
    $this->actions->shouldReceive('rename')->once()->andThrow(new RenameFailed(6, 'Create view shop_v2.v', 'boom', false, 4, 'gone', renameId: $record->id));
    $this->actions->shouldReceive('contents')->once()->withArgs(fn ($s, $names) => $names === ['shop', 'shop_v2'])->andReturn([
        'shop' => ['exists' => true, 'objects' => ['views' => ['v']]],
        'shop_v2' => ['exists' => true, 'objects' => ['tables' => ['orders', 'customers']]],
    ]);

    $response = $this->actingAs($this->user)->postJson('/api/c/'.$this->server->id.'/databases/shop/rename', ['new_name' => 'shop_v2'])
        ->assertUnprocessable()
        ->assertJson([
            'undone' => false,
            'definitions_database' => 'shop',
            'contents' => [
                ['name' => 'shop', 'exists' => true, 'objects' => ['views' => ['v']]],
                ['name' => 'shop_v2', 'exists' => true, 'objects' => ['tables' => ['orders', 'customers']]],
            ],
        ]);
    expect($response->json('definitions_sql'))->toStartWith('-- Recreates shop and its objects as they were before the rename.');
});

it('still reports a failed undo when the databases cannot be read', function () {
    $this->actions->shouldReceive('rename')->once()->andThrow(new RenameFailed(6, 'x', 'boom', false, 4, 'gone'));
    $this->actions->shouldReceive('contents')->once()->andReturn(null);

    $this->actingAs($this->user)->postJson('/api/c/'.$this->server->id.'/databases/shop/rename', ['new_name' => 'shop_v2'])
        ->assertUnprocessable()->assertJson(['undone' => false, 'contents' => null, 'definitions_database' => 'shop']);
});

it('trims input on other routes below a databases path', function () {
    Route::post('api/c/{connection}/databases/{database}/tables/{table}/echo', fn (Request $request) => ['v' => $request->input('v')])
        ->middleware('web');

    $this->actingAs($this->user)->postJson('/api/c/'.$this->server->id.'/databases/shop/tables/t/echo', ['v' => ' x '])
        ->assertExactJson(['v' => 'x']);
});

it('keeps a new database name exactly as typed', function () {
    $this->actions->shouldReceive('create')->once()->withArgs(fn ($s, $u, $name) => $name === ' shop ');

    $this->actingAs($this->user)->postJson('/api/c/'.$this->server->id.'/databases', ['name' => ' shop '])->assertCreated();
});

it('refuses an action with blockers or a conflict', function () {
    $this->actions->shouldReceive('rename')->once()->andThrow(new DatabaseActionBlocked(['1 other session is using shop']));
    $this->actions->shouldReceive('drop')->once()->andThrow(new DatabaseActionConflict('A backup of this database is already running'));
    $this->actingAs($this->user);

    $this->postJson('/api/c/'.$this->server->id.'/databases/shop/rename', ['new_name' => 'shop_v2'])
        ->assertUnprocessable()->assertExactJson(['message' => '1 other session is using shop', 'blockers' => ['1 other session is using shop']]);
    $this->deleteJson('/api/c/'.$this->server->id.'/databases/shop', ['confirm' => 'shop'])
        ->assertStatus(409)->assertExactJson(['message' => 'A backup of this database is already running']);
});

describe('renames needing attention', function () {
    beforeEach(function () {
        $this->mock(DatabaseLister::class)->shouldReceive('list')->andReturn(new DatabaseListing([], '8.4.0'));
        $this->rename = fn (array $attributes) => DatabaseRename::create($attributes + [
            'saved_connection_id' => $this->server->id, 'user_id' => $this->user->id,
            'old_name' => 'shop', 'new_name' => 'shop_v2', 'step' => 3,
            'definitions' => [['kind' => 'view', 'name' => 'v', 'sql' => 'CREATE VIEW `v` AS SELECT 1']],
        ]);
    });

    it('lists interrupted and undo-failed renames that were not dismissed', function () {
        $interrupted = ($this->rename)(['status' => DatabaseRenameStatus::Running]);
        $interrupted->forceFill(['updated_at' => now()->subMinutes(10)])->saveQuietly();
        $undoFailed = ($this->rename)(['status' => DatabaseRenameStatus::UndoFailed, 'error' => 'Step 4 failed']);
        ($this->rename)(['status' => DatabaseRenameStatus::Running]);
        ($this->rename)(['status' => DatabaseRenameStatus::Failed]);
        ($this->rename)(['status' => DatabaseRenameStatus::Done]);
        ($this->rename)(['status' => DatabaseRenameStatus::UndoFailed, 'dismissed_at' => now()]);
        $this->actions->shouldReceive('contents')->once()->withArgs(fn ($s, $names) => $names === ['shop', 'shop_v2'])->andReturn([
            'shop' => ['exists' => true, 'objects' => ['views' => ['v']]],
            'shop_v2' => ['exists' => false, 'objects' => []],
        ]);

        $renames = $this->actingAs($this->user)->getJson('/api/c/'.$this->server->id.'/databases')->assertOk()->json('renames');

        expect($renames)->toHaveCount(2)
            ->and(collect($renames)->pluck('status', 'id')->all())->toBe([$interrupted->id => 'interrupted', $undoFailed->id => 'undo_failed'])
            ->and($renames[1])->toMatchArray(['old_name' => 'shop', 'new_name' => 'shop_v2', 'step' => 3, 'error' => 'Step 4 failed'])
            ->and($renames[1]['definitions_sql'])->toContain('CREATE VIEW `v` AS SELECT 1')
            ->and($renames[1]['definitions_database'])->toBe('shop')
            ->and($renames[1]['contents'])->toBe([
                ['name' => 'shop', 'exists' => true, 'objects' => ['views' => ['v']]],
                ['name' => 'shop_v2', 'exists' => false, 'objects' => []],
            ]);
    });

    it('does not read the server when no rename needs attention', function () {
        $this->actions->shouldNotReceive('contents');

        $this->actingAs($this->user)->getJson('/api/c/'.$this->server->id.'/databases')->assertOk()->assertJsonPath('renames', []);
    });

    it('dismisses a rename', function () {
        $rename = ($this->rename)(['status' => DatabaseRenameStatus::UndoFailed]);

        $this->actingAs($this->user)->postJson('/api/c/'.$this->server->id.'/database-renames/'.$rename->id.'/dismiss')->assertNoContent();

        expect($rename->fresh()->dismissed_at)->not->toBeNull();
        expect($this->getJson('/api/c/'.$this->server->id.'/databases')->json('renames'))->toBe([]);
    });

    it('dismisses a rename on a read-only connection', function () {
        $this->server->forceFill(['read_only' => true])->save();
        $rename = ($this->rename)(['status' => DatabaseRenameStatus::UndoFailed]);

        $this->actingAs($this->user)->postJson('/api/c/'.$this->server->id.'/database-renames/'.$rename->id.'/dismiss')->assertNoContent();

        expect($rename->fresh()->dismissed_at)->not->toBeNull();
    });

    it('does not dismiss a rename that is still running', function () {
        $rename = ($this->rename)(['status' => DatabaseRenameStatus::Running]);

        $this->actingAs($this->user)->postJson('/api/c/'.$this->server->id.'/database-renames/'.$rename->id.'/dismiss')->assertStatus(409);

        expect($rename->fresh()->dismissed_at)->toBeNull();
    });

    it('only dismisses renames of the connection in the URL', function () {
        $other = SavedConnection::factory()->for($this->user)->create(['database' => null]);
        $rename = ($this->rename)(['status' => DatabaseRenameStatus::UndoFailed]);

        $this->actingAs($this->user)->postJson('/api/c/'.$other->id.'/database-renames/'.$rename->id.'/dismiss')->assertNotFound();
        $this->actingAs(User::factory()->create())->postJson('/api/c/'.$this->server->id.'/database-renames/'.$rename->id.'/dismiss')->assertForbidden();

        expect($rename->fresh()->dismissed_at)->toBeNull();
    });
});
