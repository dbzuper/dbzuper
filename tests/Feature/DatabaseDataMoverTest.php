<?php

use App\Database\Admin\DatabaseDataMover;
use App\Models\SavedConnection;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->server = SavedConnection::factory()->for($this->user)->create(['database' => null, 'last_database' => 'shop']);
    $this->other = SavedConnection::factory()->for($this->user)->create(['database' => null, 'last_database' => 'shop']);

    $this->seed = function (SavedConnection $connection, string $database, string $tag = 'x') {
        $id = $connection->id;
        DB::table('schema_snapshots')->insert(['connection_id' => $id, 'database' => $database, 'hash' => str_repeat('a', 40), 'payload' => '{}']);
        DB::table('query_history')->insert(['connection_id' => $id, 'database' => $database, 'sql' => 'select 1', 'kind' => 'select', 'status' => 'ok', 'duration_ms' => 1]);
        DB::table('layout_positions')->insert(['connection_id' => $id, 'database' => $database, 'payload' => json_encode(['tag' => $tag])]);
        DB::table('pinned_tables')->insert(['user_id' => $this->user->id, 'connection_id' => $id, 'database' => $database, 'table_name' => 't', 'position' => 1]);
        DB::table('transfers')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $this->user->id, 'saved_connection_id' => $id, 'database' => $database,
            'direction' => 'export', 'method' => 'sql', 'options' => '{}', 'status' => 'done', 'file_name' => 'a.sql',
        ]);
    };
    $this->counts = fn (int $id, string $database) => collect(['schema_snapshots', 'query_history', 'layout_positions', 'pinned_tables'])
        ->mapWithKeys(fn ($t) => [$t => DB::table($t)->where('connection_id', $id)->where('database', $database)->count()])
        ->put('transfers', DB::table('transfers')->where('saved_connection_id', $id)->where('database', $database)->count())
        ->all();
});

it('moves every per-database row to the new name', function () {
    ($this->seed)($this->server, 'shop');

    (new DatabaseDataMover)->move($this->server, 'shop', 'shop_v2');

    expect(($this->counts)($this->server->id, 'shop'))->each->toBe(0);
    expect(($this->counts)($this->server->id, 'shop_v2'))->each->toBe(1);
    expect($this->server->fresh()->last_database)->toBe('shop_v2');
});

it('leaves other connections untouched', function () {
    ($this->seed)($this->server, 'shop');
    ($this->seed)($this->other, 'shop');

    (new DatabaseDataMover)->move($this->server, 'shop', 'shop_v2');

    expect(($this->counts)($this->other->id, 'shop'))->each->toBe(1);
    expect(($this->counts)($this->other->id, 'shop_v2'))->each->toBe(0);
    expect($this->other->fresh()->last_database)->toBe('shop');
});

it('replaces layout, pins and snapshots already under the new name but keeps history and transfers', function () {
    ($this->seed)($this->server, 'shop', 'old');
    ($this->seed)($this->server, 'shop_v2', 'stale');

    (new DatabaseDataMover)->move($this->server, 'shop', 'shop_v2');

    expect(DB::table('layout_positions')->where('connection_id', $this->server->id)->pluck('payload')->all())->toBe([json_encode(['tag' => 'old'])]);
    $counts = ($this->counts)($this->server->id, 'shop_v2');
    expect($counts['schema_snapshots'])->toBe(1)
        ->and($counts['pinned_tables'])->toBe(1)
        ->and($counts['query_history'])->toBe(2)
        ->and($counts['transfers'])->toBe(2);
});

it('leaves last_database alone when it is another database', function () {
    DB::table('connections')->where('id', $this->server->id)->update(['last_database' => 'blog']);
    (new DatabaseDataMover)->move($this->server, 'shop', 'shop_v2');
    expect($this->server->fresh()->last_database)->toBe('blog');
});

it('forgets snapshots, layout and pins but keeps history and transfers', function () {
    ($this->seed)($this->server, 'shop');
    ($this->seed)($this->server, 'blog');
    ($this->seed)($this->other, 'shop');

    (new DatabaseDataMover)->forget($this->server, 'shop');

    expect(($this->counts)($this->server->id, 'shop'))->toBe(['schema_snapshots' => 0, 'query_history' => 1, 'layout_positions' => 0, 'pinned_tables' => 0, 'transfers' => 1]);
    expect(($this->counts)($this->server->id, 'blog'))->each->toBe(1);
    expect(($this->counts)($this->other->id, 'shop'))->each->toBe(1);
    expect($this->server->fresh()->last_database)->toBeNull();
    expect($this->other->fresh()->last_database)->toBe('shop');
});

it('compares last_database exactly', function () {
    (new DatabaseDataMover)->move($this->server, 'Shop', 'X');
    expect($this->server->fresh()->last_database)->toBe('shop');
    (new DatabaseDataMover)->forget($this->server, 'SHOP');
    expect($this->server->fresh()->last_database)->toBe('shop');
});

it('does nothing when the name is unchanged', function () {
    ($this->seed)($this->server, 'shop');
    (new DatabaseDataMover)->move($this->server, 'shop', 'shop');
    expect(($this->counts)($this->server->id, 'shop'))->each->toBe(1);
});
