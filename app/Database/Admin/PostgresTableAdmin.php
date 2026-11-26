<?php

namespace App\Database\Admin;

use App\Database\Contracts\Driver;
use App\Database\Sql\SqlLexer;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * Tables live in the connection's schema, which PostgresDriver puts on the search_path. Builders that receive a
 * Connection read it with current_schema() and qualify every name; renameSql() and dropSql() take no connection, so
 * they emit unqualified names that resolve through that same search_path.
 */
class PostgresTableAdmin implements TableAdmin
{
    private const COMMENT_MAX = 2048;

    private const IDENTIFIER_MAX = 63;

    public function __construct(private readonly Driver $driver) {}

    public function sessionSql(): array
    {
        return ["SET lock_timeout = '10s'"];
    }

    public function actions(string $kind): array
    {
        return $kind === 'view' ? ['rename', 'drop'] : ['rename', 'duplicate', 'empty', 'drop', 'properties'];
    }

    public function renameSql(string $table, string $kind, string $new): array
    {
        return [($kind === 'view' ? 'ALTER VIEW ' : 'ALTER TABLE ').$this->q($table).' RENAME TO '.$this->q($new)];
    }

    public function duplicateSql(Connection $db, string $table, string $new, bool $rows): array
    {
        $schema = $this->schema($db);
        $old = $this->qualified($schema, $table);
        $copy = $this->qualified($schema, $new);
        $regclass = $this->qualifiedLiteral($schema, $table);

        $columns = $db->select(
            'SELECT a.attname AS col, a.attidentity AS identity, a.attgenerated AS generated, pg_get_expr(d.adbin, d.adrelid) AS expr,
                    pg_get_serial_sequence(?, a.attname) IS NOT NULL AS has_sequence,
                    (SELECT s.seqtypid::regtype::text FROM pg_sequence s WHERE s.seqrelid = pg_get_serial_sequence(?, a.attname)::regclass) AS seq_type
             FROM pg_attribute a LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
             WHERE a.attrelid = ?::regclass AND a.attnum > 0 AND NOT a.attisdropped ORDER BY a.attnum',
            [$regclass, $regclass, $regclass],
        );

        $statements = ['CREATE TABLE '.$copy.' (LIKE '.$old.' INCLUDING ALL)'];
        // LIKE copies column, index and constraint comments but not the table's own.
        $comment = $db->selectOne("SELECT obj_description(?::regclass, 'pg_class') AS comment", [$regclass])?->comment;
        if ($comment !== null) {
            $statements[] = 'COMMENT ON TABLE '.$copy.' IS '.$db->getPdo()->quote((string) $comment);
        }

        $taken = [];
        $counted = [];

        foreach ($columns as $column) {
            $name = (string) $column->col;
            $serial = $column->identity === '' && $column->has_sequence && str_starts_with((string) $column->expr, 'nextval(');

            if ($serial) {
                // LIKE copied the default, which still draws from the original's sequence: give the copy its own.
                $sequence = $this->freeSequenceName($db, $schema, $new.'_'.$name.'_seq', $taken);
                $taken[] = $sequence;
                $qualifiedSequence = $this->qualified($schema, $sequence);
                $statements[] = 'CREATE SEQUENCE '.$qualifiedSequence.' AS '.$column->seq_type.' OWNED BY NONE';
                $statements[] = 'ALTER TABLE '.$copy.' ALTER COLUMN '.$this->q($name).' SET DEFAULT nextval('.$db->getPdo()->quote($this->qualifiedLiteral($schema, $sequence)).')';
                $statements[] = 'ALTER SEQUENCE '.$qualifiedSequence.' OWNED BY '.$copy.'.'.$this->q($name);
            }

            if ($serial || $column->identity !== '') {
                $counted[] = $name;
            }
        }

        if (! $rows) {
            return $statements;
        }

        $insertable = [];
        foreach ($columns as $column) {
            if ($column->generated === '') {
                $insertable[] = $this->q((string) $column->col);
            }
        }
        if ($insertable !== []) {
            $list = implode(', ', $insertable);
            $statements[] = 'INSERT INTO '.$copy.' ('.$list.') OVERRIDING SYSTEM VALUE SELECT '.$list.' FROM '.$old;
        }

        $copyLiteral = $db->getPdo()->quote($this->qualifiedLiteral($schema, $new));
        foreach ($counted as $name) {
            $sequence = 'pg_get_serial_sequence('.$copyLiteral.', '.$db->getPdo()->quote($name).')';
            // Not below the sequence's MINVALUE, which setval() refuses.
            $statements[] = 'SELECT setval('.$sequence.', GREATEST(COALESCE((SELECT MAX('.$this->q($name).') FROM '.$copy.'), 0) + 1, (SELECT seqmin FROM pg_sequence WHERE seqrelid = '.$sequence.'::regclass)), false)';
        }

        return $statements;
    }

    public function duplicateTransactional(): bool
    {
        return true;
    }

    public function notCopied(): array
    {
        return ['foreign keys', 'triggers', 'grants', 'row-level security policies'];
    }

    public function emptySql(Connection $db, string $table, bool $restartIdentity): array
    {
        return ['TRUNCATE TABLE '.$this->qualified($this->schema($db), $table).($restartIdentity ? ' RESTART IDENTITY' : '')];
    }

    public function dropSql(string $table, string $kind): array
    {
        return [($kind === 'view' ? 'DROP VIEW ' : 'DROP TABLE ').$this->q($table)];
    }

    public function properties(Connection $db, string $table): TableProperties
    {
        $schema = $this->schema($db);
        $regclass = $this->qualifiedLiteral($schema, $table);

        $row = $db->selectOne("SELECT obj_description(?::regclass, 'pg_class') AS comment", [$regclass]);
        $comment = $row?->comment !== null ? (string) $row->comment : null;

        $counter = $this->counterColumn($db, $schema, $table);
        $value = null;
        if ($counter !== null) {
            $state = $db->selectOne('SELECT last_value, is_called FROM '.$this->qualified($counter['schema'], $counter['sequence']));
            $value = $state === null ? null : (int) $state->last_value + ($state->is_called ? (int) $counter['increment'] : 0);
        }

        return new TableProperties(
            engine: null,
            charset: null,
            collation: null,
            autoIncrement: $value,
            autoIncrementColumn: $counter['column'] ?? null,
            comment: $comment,
            editable: $counter === null ? ['comment'] : ['comment', 'auto_increment'],
        );
    }

    public function propertiesSql(Connection $db, string $table, TableProperties $current, array $changes): array
    {
        $schema = $this->schema($db);
        $statements = [];

        if (isset($changes['comment']) && $changes['comment'] !== ($current->comment ?? '')) {
            if (mb_strlen($changes['comment']) > self::COMMENT_MAX) {
                throw new InvalidArgumentException('The comment can be at most '.self::COMMENT_MAX.' characters.');
            }
            $text = $changes['comment'] === '' ? 'NULL' : $db->getPdo()->quote($changes['comment']);
            $statements[] = 'COMMENT ON TABLE '.$this->qualified($schema, $table).' IS '.$text;
        }

        if (isset($changes['auto_increment']) && $changes['auto_increment'] !== $current->autoIncrement) {
            $counter = $this->counterColumn($db, $schema, $table);
            if ($counter === null) {
                throw new InvalidArgumentException('This table has no ID column to restart.');
            }
            if ($changes['auto_increment'] < 1) {
                throw new InvalidArgumentException('The auto-increment value must be at least 1.');
            }
            $statements[] = $counter['identity']
                ? 'ALTER TABLE '.$this->qualified($schema, $table).' ALTER COLUMN '.$this->q($counter['column']).' RESTART WITH '.(int) $changes['auto_increment']
                : 'ALTER SEQUENCE '.$this->qualified($counter['schema'], $counter['sequence']).' RESTART WITH '.(int) $changes['auto_increment'];
        }

        return $statements;
    }

    public function engines(Connection $db): array
    {
        return [];
    }

    public function referencingKeys(Connection $db, string $table): array
    {
        $schema = $this->schema($db);
        $rows = $db->select(
            'SELECT DISTINCT n.nspname AS child_schema, cl.relname AS child, a.attname AS col
             FROM pg_constraint c
             JOIN pg_class cl ON cl.oid = c.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)
             WHERE c.contype = \'f\' AND c.confrelid = ?::regclass AND c.conrelid <> c.confrelid
             ORDER BY child_schema, child, col',
            [$this->qualifiedLiteral($schema, $table)],
        );

        return array_values(array_map(fn ($row) => $this->display($schema, $row->child_schema, $row->child).".{$row->col} → {$table}", $rows));
    }

    public function emptyImpact(Connection $db, string $table): array
    {
        // TRUNCATE refuses a table other tables reference.
        return ['blockers' => array_map(fn (string $k) => "Referenced by {$k}", $this->referencingKeys($db, $table)), 'warnings' => []];
    }

    public function dependentViews(Connection $db, string $table): array
    {
        $schema = $this->schema($db);
        $rows = $db->select(
            'SELECT DISTINCT n.nspname AS view_schema, v.relname AS name
             FROM pg_depend d
             JOIN pg_rewrite r ON r.oid = d.objid
             JOIN pg_class v ON v.oid = r.ev_class
             JOIN pg_namespace n ON n.oid = v.relnamespace
             WHERE d.classid = \'pg_rewrite\'::regclass AND d.refobjid = ?::regclass AND d.deptype = \'n\'
               AND v.oid <> d.refobjid AND v.relkind IN (\'v\', \'m\')
             ORDER BY view_schema, name',
            [$this->qualifiedLiteral($schema, $table)],
        );

        return array_values(array_map(fn ($row) => $this->display($schema, $row->view_schema, $row->name), $rows));
    }

    public function mentions(Connection $db, string $table): array
    {
        $rows = $db->select(
            'SELECT p.proname AS name, p.prokind AS kind, p.prosrc AS body
             FROM pg_proc p JOIN pg_language l ON l.oid = p.prolang
             WHERE p.pronamespace = (SELECT oid FROM pg_namespace WHERE nspname = current_schema()) AND p.prokind IN (\'f\', \'p\') AND l.lanname NOT IN (\'c\', \'internal\')
             ORDER BY p.proname, p.oid',
        );

        $found = [];
        foreach ($rows as $row) {
            foreach (SqlLexer::tokenize((string) $row->body, 'pgsql') as $token) {
                if (($token->type === 'word' || $token->type === 'quoted') && $token->identifier() === $table) {
                    $found[] = ($row->kind === 'p' ? 'procedure ' : 'function ').$row->name;
                    break;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * The sequence behind the table's ID counter: the primary key's identity or serial column, else the table's only
     * one, else null.
     *
     * @return array{column: string, identity: bool, schema: string, sequence: string, increment: int}|null
     */
    private function counterColumn(Connection $db, string $schema, string $table): ?array
    {
        $regclass = $this->qualifiedLiteral($schema, $table);
        $rows = $db->select(
            'SELECT a.attname AS col, a.attidentity <> \'\' AS identity, sn.nspname AS seq_schema, sc.relname AS seq, ps.seqincrement AS increment,
                    EXISTS (SELECT 1 FROM pg_index i WHERE i.indrelid = a.attrelid AND i.indisprimary AND a.attnum = ANY (i.indkey)) AS pk
             FROM pg_attribute a
             JOIN pg_class sc ON sc.oid = pg_get_serial_sequence(?, a.attname)::regclass
             JOIN pg_namespace sn ON sn.oid = sc.relnamespace
             JOIN pg_sequence ps ON ps.seqrelid = sc.oid
             WHERE a.attrelid = ?::regclass AND a.attnum > 0 AND NOT a.attisdropped
             ORDER BY a.attnum',
            [$regclass, $regclass],
        );

        $chosen = null;
        foreach ($rows as $row) {
            if ($row->pk) {
                $chosen = $row;
                break;
            }
        }
        $chosen ??= count($rows) === 1 ? $rows[0] : null;

        return $chosen === null ? null : [
            'column' => (string) $chosen->col,
            'identity' => (bool) $chosen->identity,
            'schema' => (string) $chosen->seq_schema,
            'sequence' => (string) $chosen->seq,
            'increment' => (int) $chosen->increment,
        ];
    }

    /** @param list<string> $taken names already claimed by this batch of statements */
    private function freeSequenceName(Connection $db, string $schema, string $base, array $taken): string
    {
        $name = $this->truncate($base);
        for ($n = 1; ; $n++) {
            $exists = $db->selectOne('SELECT 1 AS found FROM pg_class WHERE relnamespace = (SELECT oid FROM pg_namespace WHERE nspname = ?) AND relname = ?', [$schema, $name]);
            if ($exists === null && ! in_array($name, $taken, true)) {
                return $name;
            }
            $suffix = '_'.$n;
            $name = $this->truncate($base, self::IDENTIFIER_MAX - strlen($suffix)).$suffix;
        }
    }

    private function truncate(string $name, int $max = self::IDENTIFIER_MAX): string
    {
        return mb_strcut($name, 0, $max);
    }

    private function schema(Connection $db): string
    {
        return (string) $db->selectOne('SELECT current_schema() AS schema')->schema;
    }

    private function display(string $current, string $schema, string $name): string
    {
        return $schema === $current ? $name : "{$schema}.{$name}";
    }

    private function qualified(string $schema, string $name): string
    {
        return $this->q($schema).'.'.$this->q($name);
    }

    /** A qualified name as text for ::regclass casts and pg_get_serial_sequence(). */
    private function qualifiedLiteral(string $schema, string $name): string
    {
        return $this->qualified($schema, $name);
    }

    private function q(string $name): string
    {
        return $this->driver->quoteIdentifier($name);
    }
}
