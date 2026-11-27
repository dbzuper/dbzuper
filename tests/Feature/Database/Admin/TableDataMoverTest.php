<?php

use App\Database\Admin\TableDataMover;
use App\Models\LayoutPosition;
use App\Models\PinnedTable;
use App\Models\SavedConnection;
use Illuminate\Support\Facades\DB;

function moverServer(): SavedConnection
{
    return SavedConnection::factory()->create(['database' => '']);
}

function moverPin(SavedConnection $scoped, string $table, int $position = 0): void
{
    DB::table('pinned_tables')->insert([
        'user_id' => $scoped->user_id, 'connection_id' => $scoped->id, 'database' => $scoped->storageDatabase(),
        'table_name' => $table, 'position' => $position, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** @param  list<string>  $tables */
function moverLayout(SavedConnection $scoped, array $tables): void
{
    DB::table('layout_positions')->insert([
        'connection_id' => $scoped->id, 'database' => $scoped->storageDatabase(),
        'payload' => json_encode(array_map(fn ($t, $i) => ['table' => $t, 'x' => $i * 10.0, 'y' => 5.0, 'pinned' => true], $tables, array_keys($tables))),
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** @return list<string> */
function moverPins(SavedConnection $scoped): array
{
    return DB::table('pinned_tables')->where('connection_id', $scoped->id)->where('database', $scoped->storageDatabase())
        ->orderBy('position')->pluck('table_name')->all();
}

/** @return list<string> */
function moverLayoutTables(SavedConnection $scoped): array
{
    $payload = DB::table('layout_positions')->where('connection_id', $scoped->id)->where('database', $scoped->storageDatabase())->value('payload');

    return array_column(json_decode((string) $payload, true), 'table');
}

it('moves pins and layout entries to the new name', function () {
    $scoped = moverServer()->forDatabase('shop');
    moverPin($scoped, 'orders', 0);
    moverPin($scoped, 'users', 1);
    moverLayout($scoped, ['orders', 'users']);

    app(TableDataMover::class)->rename($scoped, 'orders', 'sales');

    expect(moverPins($scoped))->toBe(['sales', 'users'])
        ->and(moverLayoutTables($scoped))->toBe(['sales', 'users'])
        ->and(LayoutPosition::query()->where('connection_id', $scoped->id)->first()->payload[0])
        ->toEqual(['table' => 'sales', 'x' => 0.0, 'y' => 5.0, 'pinned' => true]);
});

it('drops a stale pin under the new name before moving', function () {
    $scoped = moverServer()->forDatabase('shop');
    moverPin($scoped, 'orders', 0);
    moverPin($scoped, 'sales', 1);
    moverLayout($scoped, ['orders', 'sales']);

    app(TableDataMover::class)->rename($scoped, 'orders', 'sales');

    expect(moverPins($scoped))->toBe(['sales'])
        ->and(PinnedTable::query()->where('connection_id', $scoped->id)->value('position'))->toBe(0)
        ->and(moverLayoutTables($scoped))->toBe(['sales']);
});

it('forgets pins and layout entries of a dropped table', function () {
    $scoped = moverServer()->forDatabase('shop');
    moverPin($scoped, 'orders', 0);
    moverPin($scoped, 'users', 1);
    moverLayout($scoped, ['orders', 'users']);

    app(TableDataMover::class)->forget($scoped, 'orders');

    expect(moverPins($scoped))->toBe(['users'])
        ->and(moverLayoutTables($scoped))->toBe(['users']);
});

it('leaves other workspaces of the same server alone', function () {
    $server = moverServer();
    $shop = $server->forDatabase('shop');
    $other = $server->forDatabase('shop_v2');
    foreach ([$shop, $other] as $scoped) {
        moverPin($scoped, 'orders');
        moverLayout($scoped, ['orders']);
    }

    app(TableDataMover::class)->rename($shop, 'orders', 'sales');
    app(TableDataMover::class)->forget($shop, 'sales');

    expect(moverPins($shop))->toBe([])
        ->and(moverLayoutTables($shop))->toBe([])
        ->and(moverPins($other))->toBe(['orders'])
        ->and(moverLayoutTables($other))->toBe(['orders']);
});

it('does nothing for a workspace without a layout or pins', function () {
    $scoped = moverServer();

    app(TableDataMover::class)->rename($scoped, 'orders', 'sales');
    app(TableDataMover::class)->forget($scoped, 'sales');

    expect(moverPins($scoped))->toBe([])
        ->and(DB::table('layout_positions')->count())->toBe(0);
});
