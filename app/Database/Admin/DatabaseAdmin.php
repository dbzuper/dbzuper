<?php

namespace App\Database\Admin;

use Illuminate\Database\Connection;

/** Engine-specific SQL and catalog reads for creating, dropping and altering whole databases. */
interface DatabaseAdmin
{
    /**
     * @return list<string> statements that create the database; a null charset or collation leaves the server default
     */
    public function createSql(string $name, ?string $charset, ?string $collation): array;

    /** @return list<string> */
    public function dropSql(string $name): array;

    /**
     * @return list<string>
     *
     * @throws \LogicException when the engine cannot change a database's collation in place
     */
    public function collationSql(string $name, string $charset, string $collation): array;

    public function supportsCollation(): bool;

    /** @return list<CharsetInfo> empty when the engine has no per-database charset choice */
    public function charsets(Connection $db): array;

    /** @return array{charset: string, collation: string}|null null when the engine has no server-wide default */
    public function serverDefaults(Connection $db): ?array;

    /** @return array{charset: string, collation: string}|null null when the database does not exist */
    public function databaseDefaults(Connection $db, string $name): ?array;

    /** Sessions other than the caller's that currently use the database. */
    public function otherSessions(Connection $db, string $name): int;

    /**
     * The objects in a database by kind (tables, views, triggers, procedures, functions, events), for telling the
     * user what is where after a failed rename.
     *
     * @return array<string, list<string>>|null null when the database does not exist; empty when the engine
     *                                          doesn't list objects
     */
    public function contents(Connection $db, string $name): ?array;

    /** What renaming the database would involve; $db is a connection that is not using $old. */
    public function planRename(Connection $db, string $old, string $new): RenamePlan;
}
