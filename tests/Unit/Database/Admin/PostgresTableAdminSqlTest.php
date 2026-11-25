<?php

use App\Database\Admin\PostgresTableAdmin;
use App\Database\Drivers\PostgresDriver;
use Illuminate\Database\Connection;

function schemaConnection(string $schema): Connection
{
    $db = Mockery::mock(Connection::class);
    $db->shouldReceive('selectOne')->andReturn((object) ['schema' => $schema]);

    return $db;
}

it('renames and drops with quoted identifiers, resolved through the search path', function () {
    $admin = (new PostgresDriver)->tableAdmin();

    expect($admin)->toBeInstanceOf(PostgresTableAdmin::class)
        ->and($admin->renameSql('we"ird', 'table', 'café'))->toBe(['ALTER TABLE "we""ird" RENAME TO "café"'])
        ->and($admin->renameSql('we"ird', 'view', 'a.b'))->toBe(['ALTER VIEW "we""ird" RENAME TO "a.b"'])
        ->and($admin->dropSql('we"ird', 'table'))->toBe(['DROP TABLE "we""ird"'])
        ->and($admin->dropSql('we"ird', 'view'))->toBe(['DROP VIEW "we""ird"'])
        ->and($admin->sessionSql())->toBe(["SET lock_timeout = '10s'"]);
});

it('empties with schema-qualified names, restarting identity when asked', function () {
    $admin = (new PostgresDriver)->tableAdmin();
    $db = schemaConnection('ap"p');

    expect($admin->emptySql($db, 'we"ird', false))->toBe(['TRUNCATE TABLE "ap""p"."we""ird"'])
        ->and($admin->emptySql($db, 'we"ird', true))->toBe(['TRUNCATE TABLE "ap""p"."we""ird" RESTART IDENTITY']);
});

it('offers every action for tables and rename and drop for views', function () {
    $admin = (new PostgresDriver)->tableAdmin();

    expect($admin->actions('table'))->toBe(['rename', 'duplicate', 'empty', 'drop', 'properties'])
        ->and($admin->actions('view'))->toBe(['rename', 'drop'])
        ->and($admin->duplicateTransactional())->toBeTrue()
        ->and($admin->engines(schemaConnection('app')))->toBe([])
        ->and($admin->notCopied())->toBe(['foreign keys', 'triggers', 'grants', 'row-level security policies']);
});
