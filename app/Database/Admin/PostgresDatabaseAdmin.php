<?php

namespace App\Database\Admin;

use App\Database\Contracts\Driver;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use LogicException;

class PostgresDatabaseAdmin implements DatabaseAdmin
{
    public function __construct(private readonly Driver $driver) {}

    public function createSql(string $name, ?string $charset, ?string $collation): array
    {
        if ($charset !== null || $collation !== null) {
            throw new InvalidArgumentException('PostgreSQL databases are created with the server defaults; encoding and collation are not supported.');
        }

        return ['CREATE DATABASE '.$this->driver->quoteIdentifier($name)];
    }

    public function dropSql(string $name): array
    {
        return ['DROP DATABASE '.$this->driver->quoteIdentifier($name)];
    }

    public function collationSql(string $name, string $charset, string $collation): array
    {
        throw new LogicException('PostgreSQL cannot change a database collation in place.');
    }

    public function supportsCollation(): bool
    {
        return false;
    }

    public function charsets(Connection $db): array
    {
        return [];
    }

    public function serverDefaults(Connection $db): ?array
    {
        return null;
    }

    public function databaseDefaults(Connection $db, string $name): ?array
    {
        $row = $db->selectOne('SELECT pg_encoding_to_char(encoding) AS charset, datcollate AS collation FROM pg_database WHERE datname = ?', [$name]);

        return $row === null ? null : ['charset' => (string) $row->charset, 'collation' => (string) $row->collation];
    }

    public function otherSessions(Connection $db, string $name): int
    {
        return (int) $db->selectOne('SELECT COUNT(*) AS n FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()', [$name])->n;
    }

    /** A rename is one statement, so only whether the database exists matters. */
    public function contents(Connection $db, string $name): ?array
    {
        return $this->databaseDefaults($db, $name) === null ? null : [];
    }

    public function planRename(Connection $db, string $old, string $new): RenamePlan
    {
        $blockers = [];

        $row = $db->selectOne(
            'SELECT pg_has_role(current_user, d.datdba, \'MEMBER\') AS owner, r.rolsuper AS super, r.rolcreatedb AS createdb FROM pg_database d, pg_roles r WHERE d.datname = ? AND r.rolname = current_user',
            [$old],
        );
        if ($row === null) {
            $blockers[] = "Database {$old} does not exist";
        } elseif (! $row->super && ! ($row->owner && $row->createdb)) {
            $blockers[] = "The connected user must own {$old} and have the CREATEDB privilege (or be a superuser) to rename it";
        }

        if ($row !== null) {
            $sessions = $this->otherSessions($db, $old);
            if ($sessions > 0) {
                $blockers[] = $sessions.' other '.($sessions === 1 ? 'session is' : 'sessions are')." connected to {$old}";
            }
        }

        if ($this->databaseDefaults($db, $new) !== null) {
            $blockers[] = "A database named {$new} already exists";
        }

        $q = $this->driver->quoteIdentifier(...);

        return new RenamePlan(
            blockers: $blockers,
            steps: [new RenameStep(
                'Rename the database',
                ['ALTER DATABASE '.$q($old).' RENAME TO '.$q($new)],
                ['ALTER DATABASE '.$q($new).' RENAME TO '.$q($old)],
            )],
        );
    }
}
