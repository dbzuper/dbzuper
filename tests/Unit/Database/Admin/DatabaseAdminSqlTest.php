<?php

use App\Database\Drivers\MariaDbDriver;
use App\Database\Drivers\MySqlDriver;
use App\Database\Drivers\PostgresDriver;
use App\Database\Drivers\SqliteDriver;
use App\Database\SqlitePathPolicy;

it('builds MySQL create, drop and collation SQL', function () {
    $admin = (new MySqlDriver)->databaseAdmin();

    expect($admin->createSql('shop-new', 'utf8mb4', 'utf8mb4_unicode_ci'))->toBe(['CREATE DATABASE `shop-new` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'])
        ->and($admin->createSql('shop-new', null, null))->toBe(['CREATE DATABASE `shop-new`'])
        ->and($admin->dropSql('shop-new'))->toBe(['DROP DATABASE `shop-new`'])
        ->and($admin->collationSql('x', 'utf8mb4', 'utf8mb4_bin'))->toBe(['ALTER DATABASE `x` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'])
        ->and($admin->supportsCollation())->toBeTrue();
});

it('shares the MySQL admin with MariaDB and has none for SQLite', function () {
    expect((new MariaDbDriver)->databaseAdmin())->not->toBeNull()
        ->and(new SqliteDriver(new SqlitePathPolicy([]))->databaseAdmin())->toBeNull();
});

it('builds PostgreSQL create and drop SQL and refuses collation changes', function () {
    $admin = (new PostgresDriver)->databaseAdmin();

    expect($admin->createSql('shop new', null, null))->toBe(['CREATE DATABASE "shop new"'])
        ->and($admin->createSql('a"b', null, null))->toBe(['CREATE DATABASE "a""b"'])
        ->and($admin->dropSql('shop new'))->toBe(['DROP DATABASE "shop new"'])
        ->and($admin->supportsCollation())->toBeFalse();
    $admin->collationSql('x', 'UTF8', 'C');
})->throws(LogicException::class);

it('rejects unsafe charset and collation names', function (string $charset, string $collation) {
    (new MySqlDriver)->databaseAdmin()->createSql('x', $charset, $collation);
})->with([
    ['utf8mb4; DROP DATABASE y', 'utf8mb4_bin'],
    ['utf8mb4', 'a b'],
])->throws(InvalidArgumentException::class);

it('rejects unsafe PostgreSQL encoding names', function () {
    (new PostgresDriver)->databaseAdmin()->createSql('x', "UTF8' --", null);
})->throws(InvalidArgumentException::class);
