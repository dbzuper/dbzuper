<?php

namespace App\Database\Admin;

use App\Database\Contracts\Driver;
use Illuminate\Database\Connection;
use InvalidArgumentException;

class MySqlDatabaseAdmin implements DatabaseAdmin
{
    public function __construct(private readonly Driver $driver) {}

    public function createSql(string $name, ?string $charset, ?string $collation): array
    {
        return ['CREATE DATABASE '.$this->driver->quoteIdentifier($name).$this->charsetClause($charset, $collation)];
    }

    /**
     * Both statements wait for every metadata lock on the database's tables; a session idling in an open transaction
     * would otherwise hold them up for the server's lock_wait_timeout (a year by default), and the queued exclusive
     * lock would block every new query on the database meanwhile.
     */
    public const LOCK_WAIT = 'SET SESSION lock_wait_timeout = 10';

    public function dropSql(string $name): array
    {
        return [self::LOCK_WAIT, $this->dropStatement($name)];
    }

    /** The bare DROP DATABASE, for callers that set the lock wait themselves (the rename steps). */
    public function dropStatement(string $name): string
    {
        return 'DROP DATABASE '.$this->driver->quoteIdentifier($name);
    }

    public function collationSql(string $name, string $charset, string $collation): array
    {
        return [self::LOCK_WAIT, 'ALTER DATABASE '.$this->driver->quoteIdentifier($name).$this->charsetClause($charset, $collation)];
    }

    public function supportsCollation(): bool
    {
        return true;
    }

    public function charsets(Connection $db): array
    {
        $defaults = [];
        foreach ($db->select('SELECT CHARACTER_SET_NAME AS name, DEFAULT_COLLATE_NAME AS collation FROM information_schema.CHARACTER_SETS') as $row) {
            $defaults[(string) $row->name] = (string) $row->collation;
        }

        $collations = [];
        foreach ($db->select('SELECT CHARACTER_SET_NAME AS charset, COLLATION_NAME AS name FROM information_schema.COLLATIONS ORDER BY COLLATION_NAME') as $row) {
            $collations[(string) $row->charset][] = (string) $row->name;
        }

        ksort($defaults);

        // MariaDB 11.4 leaves its own default (utf8mb4_uca1400_ai_ci) out of COLLATIONS, so make sure it is offered.
        return array_map(function (string $name, string $default) use ($collations) {
            $list = $collations[$name] ?? [];
            if (! in_array($default, $list, true)) {
                array_unshift($list, $default);
            }

            return new CharsetInfo($name, $default, $list);
        }, array_keys($defaults), $defaults);
    }

    public function serverDefaults(Connection $db): ?array
    {
        $row = $db->selectOne('SELECT @@character_set_server AS charset, @@collation_server AS collation');

        return ['charset' => (string) $row->charset, 'collation' => (string) $row->collation];
    }

    public function databaseDefaults(Connection $db, string $name): ?array
    {
        $row = $db->selectOne('SELECT DEFAULT_CHARACTER_SET_NAME AS charset, DEFAULT_COLLATION_NAME AS collation FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$name]);

        return $row === null ? null : ['charset' => (string) $row->charset, 'collation' => (string) $row->collation];
    }

    public function otherSessions(Connection $db, string $name): int
    {
        return (int) $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.PROCESSLIST WHERE DB = ? AND ID <> CONNECTION_ID()', [$name])->n;
    }

    public function planRename(Connection $db, string $old, string $new): RenamePlan
    {
        return $this->planner()->plan($db, $old, $new);
    }

    public function contents(Connection $db, string $name): ?array
    {
        return $this->planner()->contents($db, $name);
    }

    private function planner(): MySqlRenamePlanner
    {
        return new MySqlRenamePlanner($this, $this->driver->name()->value);
    }

    private function charsetClause(?string $charset, ?string $collation): string
    {
        $sql = '';
        if ($charset !== null) {
            $sql .= ' CHARACTER SET '.self::word($charset);
        }
        if ($collation !== null) {
            $sql .= ' COLLATE '.self::word($collation);
        }

        return $sql;
    }

    private static function word(string $value): string
    {
        if (! preg_match('/^[A-Za-z0-9_]+$/', $value)) {
            throw new InvalidArgumentException("Invalid character set or collation name: {$value}");
        }

        return $value;
    }
}
