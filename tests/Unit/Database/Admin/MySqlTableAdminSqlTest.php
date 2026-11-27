<?php

use App\Database\Admin\MySqlTableAdmin;
use App\Database\Drivers\MariaDbDriver;
use App\Database\Drivers\MySqlDriver;

it('renames, drops and sets the lock wait with quoted identifiers', function () {
    $admin = (new MySqlDriver)->tableAdmin();

    expect($admin)->toBeInstanceOf(MySqlTableAdmin::class)
        ->and($admin->renameSql('a`b', 'table', 'café'))->toBe(['RENAME TABLE `a``b` TO `café`'])
        ->and($admin->renameSql('café', 'view', 'a`b'))->toBe(['RENAME TABLE `café` TO `a``b`'])
        ->and($admin->dropSql('a`b', 'table'))->toBe(['DROP TABLE `a``b`'])
        ->and($admin->dropSql('café', 'view'))->toBe(['DROP VIEW `café`'])
        ->and($admin->sessionSql())->toBe(['SET SESSION lock_wait_timeout = 10']);
});

it('offers every action for tables and rename and drop for views', function () {
    $admin = (new MariaDbDriver)->tableAdmin();

    expect($admin)->toBeInstanceOf(MySqlTableAdmin::class)
        ->and($admin->actions('table'))->toBe(['rename', 'duplicate', 'empty', 'drop', 'properties'])
        ->and($admin->actions('view'))->toBe(['rename', 'drop'])
        ->and($admin->duplicateTransactional())->toBeFalse()
        ->and($admin->notCopied())->toBe(['foreign keys', 'triggers', 'grants']);
});
