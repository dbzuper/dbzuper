<?php

use App\Database\Admin\MySqlPrivileges;
use Illuminate\Database\Connection;

it('blocks the rename when the login privileges cannot be read', function () {
    $db = Mockery::mock(Connection::class);
    $db->shouldReceive('selectOne')->andThrow(new RuntimeException('SHOW GRANTS denied'));
    $db->shouldReceive('select')->andThrow(new RuntimeException('SHOW GRANTS denied'));

    $blockers = MySqlPrivileges::missing($db, 'old', 'new', ['tables' => ['t']], []);

    expect($blockers)->toBe(["Couldn't read this login's privileges, so the rename can't check it's safe."]);
});
