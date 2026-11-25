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
}
