<?php

namespace App\Database\Admin;

use App\Database\Contracts\Driver;
use App\Database\Sql\SqlLexer;
use App\Enums\DriverName;
use Illuminate\Database\Connection;
use InvalidArgumentException;

class MySqlTableAdmin implements TableAdmin
{
    private const COMMENT_MAX = 2048;

    public function __construct(private readonly Driver $driver) {}

    public function sessionSql(): array
    {
        return [MySqlDatabaseAdmin::LOCK_WAIT];
    }

    public function actions(string $kind): array
    {
        return $kind === 'view' ? ['rename', 'drop'] : ['rename', 'duplicate', 'empty', 'drop', 'properties'];
    }

    public function renameSql(string $table, string $kind, string $new): array
    {
        return ['RENAME TABLE '.$this->q($table).' TO '.$this->q($new)];
    }

    public function duplicateSql(Connection $db, string $table, string $new, bool $rows): array
    {
        $statements = ['CREATE TABLE '.$this->q($new).' LIKE '.$this->q($table)];

        if ($rows) {
            // Virtual and stored generated columns cannot be inserted into; DEFAULT_GENERATED ones can.
            $columns = [];
            foreach ($db->select('SELECT COLUMN_NAME AS name, EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table]) as $row) {
                if (! preg_match('/\b(VIRTUAL|STORED|PERSISTENT) GENERATED\b/i', (string) $row->extra)) {
                    $columns[] = $this->q((string) $row->name);
                }
            }
            $list = implode(', ', $columns);
            $statements[] = 'INSERT INTO '.$this->q($new).' ('.$list.') SELECT '.$list.' FROM '.$this->q($table);
        }

        return $statements;
    }

    public function duplicateTransactional(): bool
    {
        return false;
    }

    public function notCopied(): array
    {
        return ['foreign keys', 'triggers', 'grants'];
    }

    public function emptySql(Connection $db, string $table, bool $restartIdentity): array
    {
        return ['TRUNCATE TABLE '.$this->q($table)];
    }

    public function dropSql(string $table, string $kind): array
    {
        return [($kind === 'view' ? 'DROP VIEW ' : 'DROP TABLE ').$this->q($table)];
    }

    public function properties(Connection $db, string $table): TableProperties
    {
        if ($this->driver->name() === DriverName::MySql) {
            // MySQL 8 caches AUTO_INCREMENT in information_schema; read it live without ANALYZE TABLE.
            $db->statement('SET SESSION information_schema_stats_expiry = 0');
        }

        $row = $db->selectOne('SELECT ENGINE AS engine, TABLE_COLLATION AS collation, TABLE_COMMENT AS comment, AUTO_INCREMENT AS auto_increment FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
        $collation = $row?->collation !== null ? (string) $row->collation : null;

        $charset = null;
        if ($collation !== null) {
            $found = $db->selectOne('SELECT CHARACTER_SET_NAME AS charset FROM information_schema.COLLATIONS WHERE COLLATION_NAME = ?', [$collation]);
            // MariaDB 11.4's default collation is missing from COLLATIONS; the charset is its name's first part.
            $charset = $found !== null ? (string) $found->charset : explode('_', $collation)[0];
        }

        $column = $db->selectOne("SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND EXTRA LIKE '%auto_increment%' LIMIT 1", [$table]);
        $columnName = $column !== null ? (string) $column->name : null;

        $editable = ['engine', 'collation', 'auto_increment', 'comment'];
        if ($columnName === null) {
            $editable = array_values(array_diff($editable, ['auto_increment']));
        }

        return new TableProperties(
            engine: $row?->engine !== null ? (string) $row->engine : null,
            charset: $charset,
            collation: $collation,
            autoIncrement: $columnName !== null && $row?->auto_increment !== null ? (int) $row->auto_increment : null,
            autoIncrementColumn: $columnName,
            comment: $row !== null ? (string) $row->comment : null,
            editable: $editable,
        );
    }

    public function propertiesSql(Connection $db, string $table, TableProperties $current, array $changes): array
    {
        $parts = [];

        if (isset($changes['engine']) && $changes['engine'] !== $current->engine) {
            $engine = $changes['engine'];
            if (! in_array($engine, $this->engines($db), true)) {
                throw new InvalidArgumentException("Unknown storage engine: {$engine}");
            }
            $parts[] = 'ENGINE = '.$engine;
        }

        $collationPart = $this->collationPart($db, $current, $changes);
        if ($collationPart !== null) {
            $parts[] = $collationPart;
        }

        if (isset($changes['auto_increment']) && $changes['auto_increment'] !== $current->autoIncrement) {
            if ($changes['auto_increment'] < 1) {
                throw new InvalidArgumentException('The auto-increment value must be at least 1.');
            }
            $parts[] = 'AUTO_INCREMENT = '.(int) $changes['auto_increment'];
        }

        if (isset($changes['comment']) && $changes['comment'] !== $current->comment) {
            if (mb_strlen($changes['comment']) > self::COMMENT_MAX) {
                throw new InvalidArgumentException('The comment can be at most '.self::COMMENT_MAX.' characters.');
            }
            $parts[] = 'COMMENT = '.$db->getPdo()->quote($changes['comment']);
        }

        return $parts === [] ? [] : ['ALTER TABLE '.$this->q($table).' '.implode(', ', $parts)];
    }

    /** @param array{charset?: string, collation?: string, convert?: bool} $changes */
    private function collationPart(Connection $db, TableProperties $current, array $changes): ?string
    {
        $charset = $changes['charset'] ?? null;
        $collation = $changes['collation'] ?? null;
        if ($charset === null && $collation === null) {
            return null;
        }

        if ($collation !== null) {
            $row = $db->selectOne('SELECT CHARACTER_SET_NAME AS charset FROM information_schema.COLLATIONS WHERE COLLATION_NAME = ?', [$collation]);
            if ($row === null && $collation !== $current->collation) {
                throw new InvalidArgumentException("Unknown collation: {$collation}");
            }
            $owner = $row !== null ? (string) $row->charset : $current->charset;
            if ($charset !== null && $charset !== $owner) {
                throw new InvalidArgumentException("The collation {$collation} does not belong to the character set {$charset}.");
            }
            $charset ??= $owner;
        } else {
            $row = $db->selectOne('SELECT DEFAULT_COLLATE_NAME AS collation FROM information_schema.CHARACTER_SETS WHERE CHARACTER_SET_NAME = ?', [$charset]);
            if ($row === null) {
                throw new InvalidArgumentException("Unknown character set: {$charset}");
            }
            $collation = (string) $row->collation;
        }

        if ($charset === null || ($charset === $current->charset && $collation === $current->collation)) {
            return null;
        }

        return (($changes['convert'] ?? false) ? 'CONVERT TO CHARACTER SET ' : 'DEFAULT CHARACTER SET ').$charset.' COLLATE '.$collation;
    }

    public function engines(Connection $db): array
    {
        $engines = [];
        foreach ($db->select('SHOW ENGINES') as $row) {
            $row = array_change_key_case((array) $row, CASE_LOWER);
            if (in_array(strtoupper((string) $row['support']), ['YES', 'DEFAULT'], true)) {
                $engines[] = (string) $row['engine'];
            }
        }

        return $engines;
    }

    public function referencingKeys(Connection $db, string $table): array
    {
        $rows = $db->select('SELECT DISTINCT TABLE_NAME AS child, COLUMN_NAME AS col FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ? AND TABLE_NAME <> ? ORDER BY TABLE_NAME, COLUMN_NAME', [$table, $table]);

        return array_values(array_map(fn ($row) => "{$row->child}.{$row->col} → {$table}", $rows));
    }

    public function emptyImpact(Connection $db, string $table): array
    {
        // TRUNCATE refuses a table other tables reference.
        return ['blockers' => array_map(fn (string $k) => "Referenced by {$k}", $this->referencingKeys($db, $table)), 'warnings' => []];
    }

    public function dependentViews(Connection $db, string $table): array
    {
        return $this->mentioning($db, $table, 'SELECT TABLE_NAME AS name, VIEW_DEFINITION AS body FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME');
    }

    public function mentions(Connection $db, string $table): array
    {
        $sources = [
            'view' => 'SELECT TABLE_NAME AS name, VIEW_DEFINITION AS body FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME',
            'trigger' => 'SELECT TRIGGER_NAME AS name, ACTION_STATEMENT AS body FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME',
            'routine' => 'SELECT ROUTINE_NAME AS name, ROUTINE_DEFINITION AS body FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() ORDER BY ROUTINE_NAME',
            'event' => 'SELECT EVENT_NAME AS name, EVENT_DEFINITION AS body FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE() ORDER BY EVENT_NAME',
        ];

        $found = [];
        foreach ($sources as $kind => $sql) {
            foreach ($this->mentioning($db, $table, $sql) as $name) {
                $found[] = "{$kind} {$name}";
            }
        }

        return $found;
    }

    /** @return list<string> the names whose definition has $table as a word or quoted identifier token */
    private function mentioning(Connection $db, string $table, string $sql): array
    {
        $names = [];
        foreach ($db->select($sql) as $row) {
            foreach (SqlLexer::tokenize((string) $row->body, 'mysql') as $token) {
                if (($token->type === 'word' || $token->type === 'quoted') && $token->identifier() === $table) {
                    $names[] = (string) $row->name;
                    break;
                }
            }
        }

        return $names;
    }

    private function q(string $name): string
    {
        return $this->driver->quoteIdentifier($name);
    }
}
