<?php

namespace App\Database\Admin;

use App\Database\Contracts\Driver;
use App\Database\Sql\SqlLexer;
use App\Database\Sql\Token;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * SQLite has no ALTER for structure we need, so a duplicate replays the original's CREATE statements from
 * sqlite_master with the names swapped in at token offsets (never by text replacement).
 */
class SqliteTableAdmin implements TableAdmin
{
    public function __construct(private readonly Driver $driver) {}

    public function sessionSql(): array
    {
        return [];
    }

    public function actions(string $kind): array
    {
        return $kind === 'view' ? ['drop'] : ['rename', 'duplicate', 'empty', 'drop'];
    }

    public function renameSql(string $table, string $kind, string $new): array
    {
        return ['ALTER TABLE '.$this->q($table).' RENAME TO '.$this->q($new)];
    }

    public function duplicateSql(Connection $db, string $table, string $new, bool $rows): array
    {
        $create = $db->selectOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$table])?->sql;
        if ($create === null) {
            throw new InvalidArgumentException("Table {$table} does not exist.");
        }

        $statements = [$this->renameCreateTable((string) $create, $table, $new)];

        $taken = array_map('strtolower', array_column($db->select('SELECT name FROM sqlite_master'), 'name'));
        $indexes = $db->select("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL ORDER BY name", [$table]);
        foreach ($indexes as $index) {
            $name = $this->freeIndexName((string) $index->name.'_'.$new, $taken);
            $taken[] = strtolower($name);
            $statements[] = $this->renameCreateIndex((string) $index->sql, $name, $new);
        }

        if (! $rows) {
            return $statements;
        }

        $columns = array_map(
            fn ($row) => $this->q((string) $row->name),
            $db->select('SELECT name FROM pragma_table_xinfo(?) WHERE hidden = 0 ORDER BY cid', [$table]),
        );
        if ($columns !== []) {
            $list = implode(', ', $columns);
            $statements[] = 'INSERT INTO '.$this->q($new).' ('.$list.') SELECT '.$list.' FROM '.$this->q($table);
        }

        if ($this->hasSequenceTable($db) && $db->selectOne('SELECT 1 AS found FROM sqlite_sequence WHERE name = ?', [$table]) !== null) {
            $pdo = $db->getPdo();
            $statements[] = 'DELETE FROM sqlite_sequence WHERE name = '.$pdo->quote($new);
            $statements[] = 'INSERT INTO sqlite_sequence (name, seq) SELECT '.$pdo->quote($new).', seq FROM sqlite_sequence WHERE name = '.$pdo->quote($table);
        }

        return $statements;
    }

    public function duplicateTransactional(): bool
    {
        return true;
    }

    public function notCopied(): array
    {
        return ['triggers'];
    }

    public function emptySql(Connection $db, string $table, bool $restartIdentity): array
    {
        $statements = ['DELETE FROM '.$this->q($table)];
        if ($restartIdentity && $this->hasSequenceTable($db)) {
            $statements[] = 'DELETE FROM sqlite_sequence WHERE name = '.$db->getPdo()->quote($table);
        }

        return $statements;
    }

    public function dropSql(string $table, string $kind): array
    {
        return [($kind === 'view' ? 'DROP VIEW ' : 'DROP TABLE ').$this->q($table)];
    }

    public function properties(Connection $db, string $table): TableProperties
    {
        return new TableProperties(null, null, null, null, null, null, []);
    }

    public function propertiesSql(Connection $db, string $table, TableProperties $current, array $changes): array
    {
        return [];
    }

    public function engines(Connection $db): array
    {
        return [];
    }

    public function referencingKeys(Connection $db, string $table): array
    {
        $found = [];
        $children = $db->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' ORDER BY name");
        foreach ($children as $child) {
            $child = (string) $child->name;
            if (strcasecmp($child, $table) === 0) {
                continue;
            }
            $keys = $db->select('SELECT "from" AS col FROM pragma_foreign_key_list(?) WHERE lower("table") = lower(?) ORDER BY "from"', [$child, $table]);
            foreach ($keys as $key) {
                $found[] = "{$child}.{$key->col} → {$table}";
            }
        }

        return array_values(array_unique($found));
    }

    public function emptyImpact(Connection $db, string $table): array
    {
        // foreign_keys is on: DELETE cascades, nulls or defaults the children's rows, or fails while they reference these.
        $blockers = [];
        $warnings = [];
        $children = $db->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\_%' ESCAPE '\' ORDER BY name");
        foreach ($children as $child) {
            $child = (string) $child->name;
            if (strcasecmp($child, $table) === 0) {
                continue;
            }
            $keys = $db->select('SELECT "from" AS col, upper(on_delete) AS rule FROM pragma_foreign_key_list(?) WHERE lower("table") = lower(?) ORDER BY "from"', [$child, $table]);
            foreach ($keys as $key) {
                $rule = (string) $key->rule;
                if (in_array($rule, ['CASCADE', 'SET NULL', 'SET DEFAULT'], true)) {
                    $blockers[] = "Referenced by {$child}.{$key->col} → {$table} (ON DELETE {$rule})";
                } else {
                    $warnings[] = "The delete will fail while rows in {$child} reference these ({$child}.{$key->col} → {$table})";
                }
            }
        }

        return ['blockers' => array_values(array_unique($blockers)), 'warnings' => array_values(array_unique($warnings))];
    }

    public function dependentViews(Connection $db, string $table): array
    {
        return $this->objectsMentioning($db, $table, ['view']);
    }

    public function mentions(Connection $db, string $table): array
    {
        return array_map(
            fn (array $object) => $object['type'].' '.$object['name'],
            $this->mentioningObjects($db, $table, ['view', 'trigger']),
        );
    }

    /**
     * $sql (a CREATE TABLE) with its table name replaced by $new, quoted. Handles TEMP/TEMPORARY, IF NOT EXISTS and a
     * schema prefix; also repoints self-referencing foreign keys (REFERENCES old) to $new.
     */
    public function renameCreateTable(string $sql, string $old, string $new): string
    {
        $tokens = $this->significant(SqlLexer::tokenize($sql, 'sqlite'));
        $i = 0;
        if (($tokens[$i] ?? null)?->upper() !== 'CREATE') {
            throw new InvalidArgumentException('Not a CREATE TABLE statement.');
        }
        $i++;
        if (in_array(($tokens[$i] ?? null)?->upper(), ['TEMP', 'TEMPORARY'], true)) {
            $i++;
        }
        if (($tokens[$i] ?? null)?->upper() !== 'TABLE') {
            throw new InvalidArgumentException('Only ordinary tables can be duplicated.');
        }
        $i = $this->skipIfNotExists($tokens, $i + 1);
        $span = $this->nameSpan($tokens, $i);
        if ($span === null) {
            throw new InvalidArgumentException('Could not find the table name.');
        }

        $quoted = $this->q($new);
        $edits = [[$span[0], $span[1], $quoted]];
        for ($j = $span[2]; $j < count($tokens); $j++) {
            if ($tokens[$j]->type === 'word' && $tokens[$j]->upper() === 'REFERENCES') {
                $target = $this->nameSpan($tokens, $j + 1);
                $unqualified = $target !== null && $target[2] === $j + 2 && $this->isName($tokens[$j + 1], $old);
                if ($unqualified) {
                    $edits[] = [$target[0], $target[1], $quoted];
                }
            }
        }

        return $this->splice($sql, $edits);
    }

    /** $sql (a CREATE INDEX) with its index name replaced by $index and its ON table by $new, both quoted. */
    public function renameCreateIndex(string $sql, string $index, string $new): string
    {
        $tokens = $this->significant(SqlLexer::tokenize($sql, 'sqlite'));
        $i = 0;
        if (($tokens[$i] ?? null)?->upper() !== 'CREATE') {
            throw new InvalidArgumentException('Not a CREATE INDEX statement.');
        }
        $i++;
        if (($tokens[$i] ?? null)?->upper() === 'UNIQUE') {
            $i++;
        }
        if (($tokens[$i] ?? null)?->upper() !== 'INDEX') {
            throw new InvalidArgumentException('Not a CREATE INDEX statement.');
        }
        $i = $this->skipIfNotExists($tokens, $i + 1);
        $name = $this->nameSpan($tokens, $i);
        if ($name === null || ($tokens[$name[2]] ?? null)?->upper() !== 'ON') {
            throw new InvalidArgumentException('Could not find the index name.');
        }
        $table = $this->nameSpan($tokens, $name[2] + 1);
        if ($table === null) {
            throw new InvalidArgumentException('Could not find the indexed table.');
        }

        return $this->splice($sql, [[$name[0], $name[1], $this->q($index)], [$table[0], $table[1], $this->q($new)]]);
    }

    /**
     * @param  list<string>  $types
     * @return list<string>
     */
    private function objectsMentioning(Connection $db, string $table, array $types): array
    {
        return array_map(fn (array $object) => $object['name'], $this->mentioningObjects($db, $table, $types));
    }

    /**
     * @param  list<string>  $types  sqlite_master types
     * @return list<array{type: string, name: string}>
     */
    private function mentioningObjects(Connection $db, string $table, array $types): array
    {
        $in = implode(', ', array_fill(0, count($types), '?'));
        $rows = $db->select("SELECT type, name, sql FROM sqlite_master WHERE type IN ({$in}) AND sql IS NOT NULL ORDER BY type DESC, name", $types);

        $found = [];
        foreach ($rows as $row) {
            foreach (SqlLexer::tokenize((string) $row->sql, 'sqlite') as $token) {
                if ($this->isName($token, $table)) {
                    $found[] = ['type' => (string) $row->type, 'name' => (string) $row->name];
                    break;
                }
            }
        }

        return $found;
    }

    private function isName(Token $token, string $name): bool
    {
        return ($token->type === 'word' || $token->type === 'quoted') && strcasecmp($token->identifier(), $name) === 0;
    }

    /**
     * @param  list<Token>  $tokens
     * @return list<Token>
     */
    private function significant(array $tokens): array
    {
        return array_values(array_filter($tokens, fn (Token $t) => $t->type !== 'comment'));
    }

    /** @param list<Token> $tokens */
    private function skipIfNotExists(array $tokens, int $i): int
    {
        $isIf = ($tokens[$i] ?? null)?->upper() === 'IF' && ($tokens[$i + 1] ?? null)?->upper() === 'NOT' && ($tokens[$i + 2] ?? null)?->upper() === 'EXISTS';

        return $isIf ? $i + 3 : $i;
    }

    /**
     * Byte span of the (possibly schema-qualified) name starting at token $i, and the index after it.
     *
     * @param  list<Token>  $tokens
     * @return array{int, int, int}|null
     */
    private function nameSpan(array $tokens, int $i): ?array
    {
        $first = $tokens[$i] ?? null;
        if ($first === null || ! in_array($first->type, ['word', 'quoted', 'string'], true)) {
            return null;
        }
        $dot = $tokens[$i + 1] ?? null;
        $second = $tokens[$i + 2] ?? null;
        if ($dot !== null && $dot->type === 'punct' && $dot->value === '.' && $second !== null && in_array($second->type, ['word', 'quoted', 'string'], true)) {
            return [$first->start, $second->end, $i + 3];
        }

        return [$first->start, $first->end, $i + 1];
    }

    /** @param list<array{int, int, string}> $edits */
    private function splice(string $sql, array $edits): string
    {
        usort($edits, fn (array $a, array $b) => $b[0] <=> $a[0]);
        foreach ($edits as [$start, $end, $text]) {
            $sql = substr($sql, 0, $start).$text.substr($sql, $end);
        }

        return $sql;
    }

    /** @param list<string> $taken lowercase names already used by the schema or this batch */
    private function freeIndexName(string $base, array $taken): string
    {
        $name = $base;
        for ($n = 2; in_array(strtolower($name), $taken, true); $n++) {
            $name = $base.'_'.$n;
        }

        return $name;
    }

    private function hasSequenceTable(Connection $db): bool
    {
        return $db->selectOne("SELECT 1 AS found FROM sqlite_master WHERE name = 'sqlite_sequence'") !== null;
    }

    private function q(string $name): string
    {
        return $this->driver->quoteIdentifier($name);
    }
}
