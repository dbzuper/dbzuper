<?php

namespace App\Database\Admin;

use Illuminate\Database\Connection;

/**
 * Rename, duplicate, empty, drop and properties SQL for the tables and views of one database. Methods return the
 * statements to run, in order; running them, guarding and history belong to the caller.
 */
interface TableAdmin
{
    /**
     * Statements to run on the connection before the action's own (e.g. a lock timeout).
     *
     * @return list<string>
     */
    public function sessionSql(): array;

    /**
     * The actions the engine offers for $kind, a subset of ['rename', 'duplicate', 'empty', 'drop', 'properties'].
     *
     * @param  'table'|'view'  $kind
     * @return list<string>
     */
    public function actions(string $kind): array;

    /**
     * Statements that rename $table (a table or view, per $kind) to $new.
     *
     * @param  'table'|'view'  $kind
     * @return list<string>
     */
    public function renameSql(string $table, string $kind, string $new): array;

    /**
     * Statements that copy $table to $new: its structure, and its rows when $rows is true.
     *
     * @return list<string>
     */
    public function duplicateSql(Connection $db, string $table, string $new, bool $rows): array;

    /** Whether duplicateSql()'s statements can run in one transaction (false when the engine commits DDL implicitly). */
    public function duplicateTransactional(): bool;

    /**
     * What a duplicate does not carry over, as human phrases (e.g. "foreign keys", "triggers", "grants").
     *
     * @return list<string>
     */
    public function notCopied(): array;

    /**
     * Statements that remove every row of $table, also restarting its identity or auto-increment counter when
     * $restartIdentity is true.
     *
     * @return list<string>
     */
    public function emptySql(Connection $db, string $table, bool $restartIdentity): array;

    /**
     * Statements that drop $table (a table or view, per $kind).
     *
     * @param  'table'|'view'  $kind
     * @return list<string>
     */
    public function dropSql(string $table, string $kind): array;

    /** The properties of $table as the engine reports them. */
    public function properties(Connection $db, string $table): TableProperties;

    /**
     * Statements that apply $changes to $table, or [] when nothing differs from $current.
     *
     * @param  array{engine?: string, charset?: string, collation?: string, convert?: bool, auto_increment?: int, comment?: string}  $changes
     * @return list<string>
     */
    public function propertiesSql(Connection $db, string $table, TableProperties $current, array $changes): array;

    /**
     * The storage engines the server accepts for a table (empty when the engine has no choice).
     *
     * @return list<string>
     */
    public function engines(Connection $db): array;

    /**
     * Foreign keys in other tables that reference $table, formatted "{child}.{column} → {table}".
     *
     * @return list<string>
     */
    public function referencingKeys(Connection $db, string $table): array;

    /**
     * What stands in the way of emptying $table because other tables reference it: blockers where the engine refuses
     * (or would empty or alter other tables), warnings where the delete merely fails while those rows exist.
     *
     * @return array{blockers: list<string>, warnings: list<string>}
     */
    public function emptyImpact(Connection $db, string $table): array;

    /**
     * Views that depend on $table.
     *
     * @return list<string>
     */
    public function dependentViews(Connection $db, string $table): array;

    /**
     * Objects that may break when $table is renamed, formatted "{kind} {name}".
     *
     * @return list<string>
     */
    public function mentions(Connection $db, string $table): array;
}
