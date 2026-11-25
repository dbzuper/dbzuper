<?php

namespace Tests\Support;

use App\Database\Admin\DatabaseAdmin;
use App\Database\Admin\RenamePlan;
use App\Database\ConnectionFactory;
use App\Database\DriverRegistry;
use App\Enums\DriverName;
use Illuminate\Database\Connection;

/**
 * The MySQL/MariaDB rename fixture and helpers shared by the plan and run engine tests. Every database and user it
 * touches is named dbzuper_test_ren*.
 */
final class MySqlRename
{
    public const OLD = 'dbzuper_test_ren';

    public const NEW = 'dbzuper_test_ren_new';

    public const OTHER = 'dbzuper_test_ren_other';

    /** Names that need quoting everywhere. */
    public const ODD_OLD = 'dbzuper_test_ren-old';

    public const ODD_NEW = 'dbzuper_test_ren new';

    public const DEFINER = 'dbzuper_test_ren_definer';

    /** The foreign definer of the undo fixture's extra objects. */
    public const FOREIGN_DEFINER = 'dbzuper_test_ren_def';

    public const LOGIN = 'dbzuper_test_ren_login';

    /** Skips when the engine is down, and drops leftovers now and (via the test's afterEach) after the test. */
    public static function start(string $engine): void
    {
        Engines::skipUnlessAvailable($engine);
        test()->cleanupEngine = $engine;
        self::cleanup($engine);
    }

    public static function cleanup(string $engine): void
    {
        $pdo = Engines::serverPdo($engine);
        foreach ([self::OLD, self::NEW, self::OTHER, self::ODD_OLD, self::ODD_NEW, 'DBZUPER_TEST_REN'] as $db) {
            $pdo->exec('drop database if exists '.self::q($db));
        }
        foreach ([self::DEFINER, self::FOREIGN_DEFINER, self::LOGIN] as $user) {
            $pdo->exec("drop user if exists '{$user}'@'%'");
        }
    }

    /** The fixture: two tables + FK, a view on a view, a trigger, a procedure, a function and a disabled event. */
    public static function fixture(string $engine, string $database = self::OLD): void
    {
        $pdo = Engines::serverPdo($engine);
        $d = self::q($database);
        foreach ([
            "create database {$d} character set utf8mb4 collate utf8mb4_bin",
            "create table {$d}.customers (id int primary key, name varchar(20))",
            "create table {$d}.orders (id int primary key, customer_id int, total int, foreign key (customer_id) references {$d}.customers(id))",
            "create view {$d}.v_orders as select id, total from {$d}.orders",
            "create view {$d}.v_big as select id from {$d}.v_orders where total > 10",
            "create trigger {$d}.trg_orders before insert on {$d}.orders for each row set new.total = coalesce(new.total, 0) + 1",
            "create procedure {$d}.p_count() select count(*) as n from {$d}.`orders`",
            "create function {$d}.f_double(x int) returns int deterministic return x * 2",
            "create event {$d}.e_tick on schedule every 1 day disable do delete from {$d}.orders where id < 0",
        ] as $sql) {
            $pdo->exec($sql);
        }
    }

    /** Runs $fn with the admin and a server-level connection (no default database), optionally as another login. */
    public static function onServer(string $engine, callable $fn, array $overrides = []): mixed
    {
        $driver = app(DriverRegistry::class)->for(DriverName::from($engine));
        $saved = Engines::savedConnection($engine, array_merge(['database' => null], $overrides))->forMaintenance('');

        return app(ConnectionFactory::class)->using($saved, fn (Connection $db) => $fn($driver->databaseAdmin(), $db));
    }

    public static function plan(string $engine, string $old = self::OLD, string $new = self::NEW, array $overrides = []): RenamePlan
    {
        return self::onServer($engine, fn (DatabaseAdmin $admin, Connection $db) => $admin->planRename($db, $old, $new), $overrides);
    }

    public static function q(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }
}
