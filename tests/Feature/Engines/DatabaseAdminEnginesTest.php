<?php

use App\Database\Admin\DatabaseAdmin;
use App\Database\ConnectionFactory;
use App\Database\DriverRegistry;
use App\Enums\DriverName;
use Illuminate\Database\Connection;
use Tests\Support\Engines;

const ADMIN_DB = 'dbzuper_test_admin';

function adminDropDatabase(string $engine, string $name = ADMIN_DB): void
{
    $driver = app(DriverRegistry::class)->for(DriverName::from($engine));
    Engines::serverPdo($engine)->exec('drop database if exists '.$driver->quoteIdentifier($name).($engine === 'pgsql' ? ' with (force)' : ''));
}

/** Runs $fn with the admin and a server-level connection (PostgreSQL: the postgres maintenance database). */
function onAdmin(string $engine, callable $fn): mixed
{
    $driver = app(DriverRegistry::class)->for(DriverName::from($engine));
    $saved = Engines::savedConnection($engine, ['database' => null])->forMaintenance($driver->maintenanceDatabases()[0]);

    return app(ConnectionFactory::class)->using($saved, fn (Connection $db) => $fn($driver->databaseAdmin(), $db, $driver));
}

function adminRun(string $engine, array $statements): void
{
    $pdo = Engines::serverPdo($engine);
    foreach ($statements as $sql) {
        $pdo->exec($sql);
    }
}

it('creates and drops a database', function (string $engine) {
    Engines::skipUnlessAvailable($engine);
    adminDropDatabase($engine);
    try {
        onAdmin($engine, function (DatabaseAdmin $admin, Connection $db) use ($engine) {
            expect($admin->databaseDefaults($db, ADMIN_DB))->toBeNull();

            adminRun($engine, $admin->createSql(ADMIN_DB, null, null));
            expect($admin->databaseDefaults($db, ADMIN_DB))->toHaveKeys(['charset', 'collation']);

            adminRun($engine, $admin->dropSql(ADMIN_DB));
            expect($admin->databaseDefaults($db, ADMIN_DB))->toBeNull();
        });
    } finally {
        adminDropDatabase($engine);
    }
})->with(['mysql', 'mariadb', 'pgsql']);

it('changes a database collation', function (string $engine) {
    Engines::skipUnlessAvailable($engine);
    adminDropDatabase($engine);
    try {
        onAdmin($engine, function (DatabaseAdmin $admin, Connection $db) use ($engine) {
            adminRun($engine, $admin->createSql(ADMIN_DB, 'utf8mb4', 'utf8mb4_general_ci'));
            adminRun($engine, $admin->collationSql(ADMIN_DB, 'utf8mb4', 'utf8mb4_bin'));

            expect($admin->databaseDefaults($db, ADMIN_DB))->toBe(['charset' => 'utf8mb4', 'collation' => 'utf8mb4_bin']);
        });
    } finally {
        adminDropDatabase($engine);
    }
})->with(['mysql', 'mariadb']);

it('lists charsets with their collations and the server default', function (string $engine) {
    Engines::skipUnlessAvailable($engine);

    onAdmin($engine, function (DatabaseAdmin $admin, Connection $db) {
        $utf8mb4 = collect($admin->charsets($db))->firstWhere('name', 'utf8mb4');
        expect($utf8mb4->collations)->toContain('utf8mb4_bin', 'utf8mb4_unicode_ci')
            ->and($utf8mb4->collations)->toContain($utf8mb4->defaultCollation);
        $defaults = $admin->serverDefaults($db);
        expect($defaults['charset'])->not->toBe('')
            ->and($defaults['collation'])->not->toBe('');
    });
})->with(['mysql', 'mariadb']);

it('has no charset list or server default on PostgreSQL', function () {
    Engines::skipUnlessAvailable('pgsql');

    onAdmin('pgsql', function (DatabaseAdmin $admin, Connection $db) {
        expect($admin->charsets($db))->toBe([])
            ->and($admin->serverDefaults($db))->toBeNull();
    });
});

it('counts other sessions using a database', function (string $engine) {
    Engines::skipUnlessAvailable($engine);
    adminDropDatabase($engine);
    try {
        onAdmin($engine, function (DatabaseAdmin $admin, Connection $db) use ($engine) {
            adminRun($engine, $admin->createSql(ADMIN_DB, null, null));
            expect($admin->otherSessions($db, ADMIN_DB))->toBe(0);

            $p = Engines::params($engine);
            $dsn = $engine === 'pgsql'
                ? "pgsql:host={$p['host']};port={$p['port']};dbname=".ADMIN_DB
                : "mysql:host={$p['host']};port={$p['port']};dbname=".ADMIN_DB;
            $other = new PDO($dsn, $p['username'], $p['password']);
            $other->query('select 1');

            expect($admin->otherSessions($db, ADMIN_DB))->toBe(1);
            unset($other);
        });
    } finally {
        adminDropDatabase($engine);
    }
})->with(['mysql', 'mariadb', 'pgsql']);

it('creates and drops a database whose name needs quoting and has non-ASCII', function (string $engine) {
    Engines::skipUnlessAvailable($engine);
    $name = 'dbzuper_test_admin café-1';
    adminDropDatabase($engine, $name);
    try {
        onAdmin($engine, function (DatabaseAdmin $admin, Connection $db) use ($engine, $name) {
            adminRun($engine, $admin->createSql($name, null, null));
            expect($admin->databaseDefaults($db, $name))->toHaveKeys(['charset', 'collation']);

            adminRun($engine, $admin->dropSql($name));
            expect($admin->databaseDefaults($db, $name))->toBeNull();
        });
    } finally {
        adminDropDatabase($engine, $name);
    }
})->with(['mysql', 'mariadb', 'pgsql']);

it('renames a PostgreSQL database', function () {
    Engines::skipUnlessAvailable('pgsql');
    $old = 'dbzuper_test_admin-a';
    $new = 'dbzuper_test_admin b';
    adminDropDatabase('pgsql', $old);
    adminDropDatabase('pgsql', $new);
    try {
        onAdmin('pgsql', function (DatabaseAdmin $admin, Connection $db) use ($old, $new) {
            adminRun('pgsql', $admin->createSql($old, null, null));
            $plan = $admin->planRename($db, $old, $new);

            expect($plan->blockers)->toBe([])
                ->and($plan->sql())->toBe(['ALTER DATABASE "dbzuper_test_admin-a" RENAME TO "dbzuper_test_admin b"']);

            foreach ($plan->steps as $step) {
                adminRun('pgsql', $step->sql);
            }
            expect($admin->databaseDefaults($db, $old))->toBeNull()
                ->and($admin->databaseDefaults($db, $new))->not->toBeNull();

            foreach ($plan->steps as $step) {
                adminRun('pgsql', $step->undo);
            }
            expect($admin->databaseDefaults($db, $old))->not->toBeNull();
        });
    } finally {
        adminDropDatabase('pgsql', $old);
        adminDropDatabase('pgsql', $new);
    }
});

it('blocks a PostgreSQL rename while another session is connected', function () {
    Engines::skipUnlessAvailable('pgsql');
    $old = 'dbzuper_test_admin-a';
    adminDropDatabase('pgsql', $old);
    try {
        onAdmin('pgsql', function (DatabaseAdmin $admin, Connection $db) use ($old) {
            adminRun('pgsql', $admin->createSql($old, null, null));
            $p = Engines::params('pgsql');
            $other = new PDO("pgsql:host={$p['host']};port={$p['port']};dbname=".$old, $p['username'], $p['password']);
            $other->query('select 1');

            $blockers = $admin->planRename($db, $old, 'dbzuper_test_admin b')->blockers;
            expect($blockers)->toHaveCount(1)
                ->and($blockers[0])->toContain('1 other session');
            unset($other);
        });
    } finally {
        adminDropDatabase('pgsql', $old);
    }
});

it('blocks a PostgreSQL rename onto an existing database', function () {
    Engines::skipUnlessAvailable('pgsql');
    $old = 'dbzuper_test_admin-a';
    $new = 'dbzuper_test_admin b';
    adminDropDatabase('pgsql', $old);
    adminDropDatabase('pgsql', $new);
    try {
        onAdmin('pgsql', function (DatabaseAdmin $admin, Connection $db) use ($old, $new) {
            adminRun('pgsql', array_merge($admin->createSql($old, null, null), $admin->createSql($new, null, null)));

            $blockers = $admin->planRename($db, $old, $new)->blockers;
            expect($blockers)->toHaveCount(1)
                ->and($blockers[0])->toContain('already exists');
        });
    } finally {
        adminDropDatabase('pgsql', $old);
        adminDropDatabase('pgsql', $new);
    }
});
