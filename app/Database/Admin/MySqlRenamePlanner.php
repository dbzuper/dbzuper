<?php

namespace App\Database\Admin;

use Closure;
use Illuminate\Database\Connection;
use RuntimeException;
use Throwable;

/**
 * Plans a MySQL/MariaDB rename as a move: there is no RENAME DATABASE, so the tables go across with one RENAME TABLE
 * and the views, triggers, routines and events are rebuilt in the new database from their SHOW CREATE output, then
 * the empty old database is dropped.
 *
 * Every step runs exactly one statement that changes something (plus, for a create, a SET SESSION of the
 * object's sql_mode and collation), with the exact inverse as its undo, because the runner undoes only completed
 * steps. The order keeps every undo runnable: views are dropped from the old database before its tables leave
 * (recreating a view needs its tables), routines and events reach the new database before the views that may call
 * them, and the old copies of routines and events go last.
 */
final class MySqlRenamePlanner
{
    public const GRANTS_WARNING = "User grants on this database won't move to the new name.";

    public const WRITES_WARNING = 'Stop writes to this database before renaming: its triggers are off for a moment during the move.';

    private const ROUTINE_KINDS = ['PROCEDURE' => 'procedures', 'FUNCTION' => 'functions'];

    public function __construct(
        private readonly MySqlDatabaseAdmin $admin,
        private readonly string $dialect,
    ) {}

    public function plan(Connection $db, string $old, string $new): RenamePlan
    {
        $folds = (int) $db->selectOne('SELECT @@lower_case_table_names AS l')->l !== 0;
        $databases = array_map(fn ($row) => (string) array_values((array) $row)[0], $db->select('SHOW DATABASES'));
        $exists = fn (string $name) => array_any($databases, fn (string $d) => $folds ? mb_strtolower($d) === mb_strtolower($name) : $d === $name);

        $defaults = $this->admin->databaseDefaults($db, $old);
        if (! in_array($old, $databases, true) || $defaults === null) {
            return new RenamePlan(blockers: ["Database {$old} does not exist"]);
        }

        $blockers = [];
        if ($exists($new)) {
            $blockers[] = "A database named {$new} already exists";
        }
        $sessions = $this->admin->otherSessions($db, $old);
        if ($sessions > 0) {
            $blockers[] = $sessions.' other '.($sessions === 1 ? 'session is' : 'sessions are')." using {$old}";
        }

        $objects = $this->objects($db, $old);
        if ($objects['packages'] !== []) {
            $blockers[] = 'Packages can\'t be moved to another database: '.implode(', ', $objects['packages']);
        }
        $names = array_merge(
            $objects['tables'], $objects['views'],
            array_column($objects['triggers'], 'name'), array_column($objects['routines'], 'name'), array_column($objects['events'], 'name'),
        );

        $sessionMode = (string) $db->selectOne('SELECT @@SESSION.sql_mode AS m')->m;
        $current = (string) $db->selectOne('SELECT CURRENT_USER() AS u')->u;

        $captured = [];
        $rewritten = [];
        $ambiguous = [];
        $definers = [];
        foreach ($this->showCreates($db, $old, $objects, $sessionMode) as $item) {
            if (is_string($item)) {
                $blockers[] = $item;

                continue;
            }
            $label = $item['kind'].' '.$item['name'];
            $result = DefinitionRewriter::rewrite($item['statement']->body, $old, $new, $names, $this->dialect);
            if ($result->changed) {
                $rewritten[] = $label;
            }
            if ($item['kind'] === 'view' && $result->ambiguous !== []) {
                // The part left as written would still read from the old database, so creating the view in the new
                // one fails once the tables have moved.
                $blockers[] = "View {$item['name']} can't be moved: its definition uses {$old} in a way that can't be rewritten safely ("
                    .implode(', ', $result->ambiguous).')';
            } elseif ($result->ambiguous !== []) {
                $ambiguous[] = $label.' ('.implode(', ', $result->ambiguous).')';
            }
            if ($item['definer'] !== $current) {
                $definers[] = ['object' => $label, 'definer' => $item['definer']];
            }
            $captured[] = $item + ['newBody' => $result->changed ? $result->sql : null];
        }

        $byKind = [
            'tables' => $objects['tables'],
            'views' => $objects['views'],
            'triggers' => array_column($objects['triggers'], 'name'),
            'procedures' => array_column(array_filter($objects['routines'], fn ($r) => $r['type'] === 'PROCEDURE'), 'name'),
            'functions' => array_column(array_filter($objects['routines'], fn ($r) => $r['type'] === 'FUNCTION'), 'name'),
            'events' => array_column($objects['events'], 'name'),
        ];
        $blockers = array_merge($blockers, MySqlPrivileges::missing($db, $old, $new, $byKind, $definers));
        $unsafe = $this->binlogUnsafeFunctions($db, $old);
        if ($unsafe !== []) {
            $blockers[] = "Binary logging is on, so these functions can't be recreated: they aren't declared DETERMINISTIC, NO SQL or READS SQL DATA (or set log_bin_trust_function_creators): "
                .implode(', ', $unsafe);
        }

        $warnings = $this->grantWarnings($db, $old);
        if ($rewritten !== []) {
            $warnings[] = "These definitions name {$old} and will be rewritten to {$new}: ".implode(', ', $rewritten);
        }
        if ($ambiguous !== []) {
            $warnings[] = "These definitions look like they mention {$old} but are left as written, so they may still refer to it: ".implode(', ', $ambiguous);
        }
        $elsewhere = $this->mentionsElsewhere($db, $old);
        if ($elsewhere !== []) {
            $warnings[] = "These objects in other databases mention {$old} and may break after the rename: ".implode(', ', $elsewhere);
        }
        if ($objects['triggers'] !== []) {
            $warnings[] = self::WRITES_WARNING;
        }

        $definitions = [['kind' => 'database', 'name' => $old, 'sql' => $this->admin->createSql($old, $defaults['charset'], $defaults['collation'])[0]]];
        foreach ($captured as $item) {
            $definitions[] = ['kind' => $item['kind'], 'name' => $item['name'], 'sql' => $item['set'].";\n".$item['statement']->in($old)];
        }

        return new RenamePlan(
            inventory: array_map('count', $byKind),
            blockers: $blockers,
            warnings: $warnings,
            steps: $this->steps($old, $new, $defaults, $objects['tables'], $captured),
            definitions: $definitions,
        );
    }

    /**
     * @param  array{charset: string, collation: string}  $defaults
     * @param  list<string>  $tables
     * @param  list<array{kind: string, name: string, statement: MySqlCreateStatement, set: string, definer: string, newBody: ?string}>  $captured
     * @return list<RenameStep>
     */
    private function steps(string $old, string $new, array $defaults, array $tables, array $captured): array
    {
        $q = fn (string $name) => '`'.str_replace('`', '``', $name).'`';
        $in = fn (string $database, string $name) => $q($database).'.'.$q($name);
        $of = fn (string ...$kinds) => array_values(array_filter($captured, fn ($item) => in_array($item['kind'], $kinds, true)));
        $drop = fn (array $item, string $database) => 'DROP '.strtoupper($item['kind']).' '.$in($database, $item['name']);
        $create = fn (array $item, string $database) => [$item['set'], $item['statement']->in($database, $database === $new ? $item['newBody'] : null)];
        $label = fn (string $verb, array $item, string $database) => "{$verb} {$item['kind']} {$database}.{$item['name']}";

        $views = $of('view');
        $triggers = $of('trigger');
        $routines = $of('procedure', 'function', 'event');

        $steps = [
            new RenameStep('Set a 10-second lock wait timeout', [MySqlDatabaseAdmin::LOCK_WAIT]),
            // The undo drops the new database only while it is empty: anything in it then was put there by someone else.
            new RenameStep(
                "Create database {$new}",
                $this->admin->createSql($new, $defaults['charset'], $defaults['collation']),
                [$this->admin->dropStatement($new)],
                undoCheck: $this->mustBeEmpty($new),
            ),
        ];

        // Dependents first, so each undo recreates a view after the views it reads.
        foreach (array_reverse($views) as $view) {
            $steps[] = new RenameStep($label('Drop', $view, $old), [$drop($view, $old)], $create($view, $old));
        }
        // A table with triggers can't move to another database. Last created first, so the undo keeps their order.
        foreach (array_reverse($triggers) as $trigger) {
            $steps[] = new RenameStep($label('Drop', $trigger, $old), [$drop($trigger, $old)], $create($trigger, $old));
        }
        if ($tables !== []) {
            $steps[] = new RenameStep(
                'Move '.count($tables).' '.(count($tables) === 1 ? 'table' : 'tables')." to {$new}",
                ['RENAME TABLE '.implode(', ', array_map(fn (string $t) => $in($old, $t).' TO '.$in($new, $t), $tables))],
                ['RENAME TABLE '.implode(', ', array_map(fn (string $t) => $in($new, $t).' TO '.$in($old, $t), $tables))],
            );
        }
        foreach ([...$routines, ...$views, ...$triggers] as $item) {
            $steps[] = new RenameStep($label('Create', $item, $new), $create($item, $new), [$drop($item, $new)]);
        }
        foreach ($routines as $item) {
            $steps[] = new RenameStep($label('Drop', $item, $old), [$drop($item, $old)], $create($item, $old));
        }

        $steps[] = new RenameStep("Drop database {$old}", [$this->admin->dropStatement($old)], [], $this->mustBeEmpty($old));

        return $steps;
    }

    /** @return Closure(Connection): void a check that throws while $database still holds objects */
    private function mustBeEmpty(string $database): Closure
    {
        return function (Connection $db) use ($database) {
            $left = array_merge(...array_map(
                fn (array $kind) => array_map(fn (string $name) => "{$kind[0]} {$name}", $kind[1]),
                $this->leftovers($db, $database),
            ));
            if ($left !== []) {
                throw new RuntimeException("{$database} still holds objects, so it was not dropped: ".implode(', ', $left));
            }
        };
    }

    /**
     * Objects in $database by kind; triggers in creation order (which fixes their ACTION_ORDER).
     *
     * @return array{tables: list<string>, views: list<string>, triggers: list<array{name: string, definer: string}>, routines: list<array{name: string, type: string, definer: string}>, events: list<array{name: string, definer: string}>, packages: list<string>}
     */
    private function objects(Connection $db, string $database): array
    {
        $tables = [];
        $views = [];
        foreach ($this->rows($db, 'SELECT TABLE_SCHEMA AS s, TABLE_NAME AS n, TABLE_TYPE AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME', $database) as $row) {
            // MariaDB sequences (and system-versioned tables) are tables and move with RENAME TABLE.
            if ($row['t'] === 'VIEW') {
                $views[] = $row['n'];
            } else {
                $tables[] = $row['n'];
            }
        }

        $triggers = array_map(
            fn (array $row) => ['name' => $row['n'], 'definer' => $row['d']],
            $this->rows($db, 'SELECT TRIGGER_SCHEMA AS s, TRIGGER_NAME AS n, DEFINER AS d FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?
                ORDER BY EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_TIMING, ACTION_ORDER', $database),
        );

        $routines = [];
        $packages = [];
        foreach ($this->rows($db, 'SELECT ROUTINE_SCHEMA AS s, ROUTINE_NAME AS n, ROUTINE_TYPE AS t, DEFINER AS d FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? ORDER BY ROUTINE_TYPE DESC, ROUTINE_NAME', $database) as $row) {
            if (isset(self::ROUTINE_KINDS[$row['t']])) {
                $routines[] = ['name' => $row['n'], 'type' => $row['t'], 'definer' => $row['d']];
            } else {
                $packages[] = strtolower($row['t']).' '.$row['n'];
            }
        }

        $events = array_map(
            fn (array $row) => ['name' => $row['n'], 'definer' => $row['d']],
            $this->rows($db, 'SELECT EVENT_SCHEMA AS s, EVENT_NAME AS n, DEFINER AS d FROM information_schema.EVENTS WHERE EVENT_SCHEMA = ? ORDER BY EVENT_NAME', $database),
        );

        return ['tables' => $tables, 'views' => $views, 'triggers' => $triggers, 'routines' => $routines, 'events' => $events, 'packages' => $packages];
    }

    /**
     * Functions that binary logging won't let anyone, root included, create (error 1418) unless
     * log_bin_trust_function_creators is set: the move would drop them and fail to recreate them.
     *
     * @return list<string>
     */
    private function binlogUnsafeFunctions(Connection $db, string $database): array
    {
        $row = $db->selectOne('SELECT @@log_bin AS b, @@log_bin_trust_function_creators AS t');
        if ((int) $row->b === 0 || (int) $row->t !== 0) {
            return [];
        }

        return array_column($this->rows($db, "SELECT ROUTINE_SCHEMA AS s, ROUTINE_NAME AS n FROM information_schema.ROUTINES
            WHERE ROUTINE_SCHEMA = ? AND ROUTINE_TYPE = 'FUNCTION' AND IS_DETERMINISTIC = 'NO' AND SQL_DATA_ACCESS NOT IN ('NO SQL', 'READS SQL DATA')
            ORDER BY ROUTINE_NAME", $database), 'n');
    }

    /**
     * Rows of an information_schema query on one schema. The schema is compared again here, exactly: some servers
     * compare information_schema names without regard to case.
     *
     * @return list<array<string, string>>
     */
    private function rows(Connection $db, string $sql, string $database): array
    {
        $rows = array_map(fn ($row) => array_map(fn ($v) => (string) $v, (array) $row), $db->select($sql, [$database]));

        return array_values(array_filter($rows, fn (array $row) => $row['s'] === $database));
    }

    /**
     * SHOW CREATE output for every view (dependency order), trigger, routine and event, or a blocker message for
     * one that can't be read.
     *
     * @param  array{tables: list<string>, views: list<string>, triggers: list<array{name: string, definer: string}>, routines: list<array{name: string, type: string, definer: string}>, events: list<array{name: string, definer: string}>, packages: list<string>}  $objects
     * @return list<array{kind: string, name: string, statement: MySqlCreateStatement, set: string, definer: string}|string>
     */
    private function showCreates(Connection $db, string $old, array $objects, string $sessionMode): array
    {
        $in = fn (string $name) => '`'.str_replace('`', '``', $old).'`.`'.str_replace('`', '``', $name).'`';
        $items = [];

        $viewDefiners = [];
        foreach ($db->select('SELECT TABLE_SCHEMA AS s, TABLE_NAME AS n, DEFINER AS d FROM information_schema.VIEWS WHERE TABLE_SCHEMA = ?', [$old]) as $row) {
            if ((string) $row->s === $old) {
                $viewDefiners[(string) $row->n] = (string) $row->d;
            }
        }
        $views = [];
        foreach ($objects['views'] as $name) {
            $views[] = $this->capture($db, 'view', $name, 'SHOW CREATE VIEW '.$in($name), 'Create View', $viewDefiners[$name] ?? '', $sessionMode);
        }
        $readable = array_values(array_filter($views, 'is_array'));
        $order = MySqlViewOrder::order(array_column($readable, 'name'), array_column($readable, 'text'));
        foreach ($order as $i) {
            $items[] = $readable[$i];
        }
        array_push($items, ...array_filter($views, 'is_string'));

        foreach ($objects['triggers'] as $t) {
            $items[] = $this->capture($db, 'trigger', $t['name'], 'SHOW CREATE TRIGGER '.$in($t['name']), 'SQL Original Statement', $t['definer'], null);
        }
        foreach ($objects['routines'] as $r) {
            $kind = strtolower($r['type']);
            $items[] = $this->capture($db, $kind, $r['name'], "SHOW CREATE {$r['type']} ".$in($r['name']), 'Create '.ucfirst($kind), $r['definer'], null);
        }
        foreach ($objects['events'] as $e) {
            $items[] = $this->capture($db, 'event', $e['name'], 'SHOW CREATE EVENT '.$in($e['name']), 'Create Event', $e['definer'], null);
        }

        return array_map(fn ($item) => is_array($item) ? [
            'kind' => $item['kind'], 'name' => $item['name'], 'statement' => $item['statement'], 'set' => $item['set'], 'definer' => $item['definer'],
        ] : $item, $items);
    }

    /**
     * @return array{kind: string, name: string, statement: MySqlCreateStatement, set: string, definer: string, text: string}|string
     */
    private function capture(Connection $db, string $kind, string $name, string $show, string $column, string $definer, ?string $sqlMode): array|string
    {
        try {
            $row = (array) $db->selectOne($show);
            $text = $row[$column] ?? null;
            if (! is_string($text) || $text === '') {
                return "The connected user can't read the definition of {$kind} {$name}";
            }
            $statement = MySqlCreateStatement::parse($text, match ($kind) {
                'view' => 'VIEW', 'trigger' => 'TRIGGER', 'procedure' => 'PROCEDURE', 'function' => 'FUNCTION', default => 'EVENT',
            });
            $set = self::sessionSql(
                $sqlMode ?? (string) ($row['sql_mode'] ?? ''),
                (string) ($row['collation_connection'] ?? ''),
                $kind === 'event' ? (string) ($row['time_zone'] ?? '') : null,
            );
        } catch (Throwable $e) {
            return "Can't capture the definition of {$kind} {$name}: ".$e->getMessage();
        }

        return ['kind' => $kind, 'name' => $name, 'statement' => $statement, 'set' => $set, 'definer' => $definer, 'text' => $text];
    }

    /** The session settings an object was created under, which its recreation reuses. */
    private static function sessionSql(string $sqlMode, string $collation, ?string $timeZone): string
    {
        if (! preg_match('/^[A-Z0-9_,]*$/', $sqlMode)) {
            throw new RuntimeException("unexpected sql_mode {$sqlMode}");
        }
        $sql = "SET SESSION sql_mode = '{$sqlMode}'";
        if ($collation !== '') {
            if (! preg_match('/^\w+$/', $collation)) {
                throw new RuntimeException("unexpected collation {$collation}");
            }
            $sql .= ", collation_connection = '{$collation}'";
        }
        if ($timeZone !== null && $timeZone !== '') {
            if (! preg_match('#^[A-Za-z0-9_+:/-]+$#', $timeZone)) {
                throw new RuntimeException("unexpected time zone {$timeZone}");
            }
            $sql .= ", time_zone = '{$timeZone}'";
        }

        return $sql;
    }

    /**
     * Database, table and routine grants naming $database, which stay with the old name. A general warning when the
     * grant tables can't be read.
     *
     * @return list<string>
     */
    private function grantWarnings(Connection $db, string $database): array
    {
        try {
            $grants = [];
            foreach ($db->select('SELECT User AS u, Host AS h FROM mysql.db WHERE Db = ?', [$database]) as $row) {
                $grants[] = "'{$row->u}'@'{$row->h}' on the database";
            }
            foreach ($db->select('SELECT User AS u, Host AS h, Table_name AS n FROM mysql.tables_priv WHERE Db = ?', [$database]) as $row) {
                $grants[] = "'{$row->u}'@'{$row->h}' on table {$row->n}";
            }
            foreach ($db->select('SELECT User AS u, Host AS h, Routine_name AS n, Routine_type AS t FROM mysql.procs_priv WHERE Db = ?', [$database]) as $row) {
                $grants[] = "'{$row->u}'@'{$row->h}' on ".strtolower((string) $row->t)." {$row->n}";
            }
        } catch (Throwable) {
            return [self::GRANTS_WARNING];
        }

        return $grants === [] ? [] : [self::GRANTS_WARNING.' Grants found: '.implode(', ', $grants)];
    }

    /**
     * Views and routines in other databases whose text mentions `$database.` (best effort; triggers and events
     * elsewhere aren't scanned).
     *
     * @return list<string>
     */
    private function mentionsElsewhere(Connection $db, string $database): array
    {
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $database);
        $patterns = ['%`'.str_replace('`', '``', $like).'`.%', '%'.$like.'.%'];
        // LIKE can't say where an identifier starts, so `xold.t` matches too; the text is checked again here.
        $mentions = '/`'.preg_quote(str_replace('`', '``', $database), '/').'`\s*\.|(?<![A-Za-z0-9_$`.\x80-\xff])'
            .preg_quote($database, '/').'\s*\./';
        $found = [];

        try {
            foreach ($db->select('SELECT TABLE_SCHEMA AS s, TABLE_NAME AS n, VIEW_DEFINITION AS d FROM information_schema.VIEWS
                WHERE (VIEW_DEFINITION LIKE ? OR VIEW_DEFINITION LIKE ?) ORDER BY TABLE_SCHEMA, TABLE_NAME', $patterns) as $row) {
                if ((string) $row->s !== $database && preg_match($mentions, (string) $row->d) === 1) {
                    $found[] = "view {$row->s}.{$row->n}";
                }
            }
            foreach ($db->select('SELECT ROUTINE_SCHEMA AS s, ROUTINE_NAME AS n, ROUTINE_TYPE AS t, ROUTINE_DEFINITION AS d FROM information_schema.ROUTINES
                WHERE (ROUTINE_DEFINITION LIKE ? OR ROUTINE_DEFINITION LIKE ?) ORDER BY ROUTINE_SCHEMA, ROUTINE_NAME', $patterns) as $row) {
                if ((string) $row->s !== $database && preg_match($mentions, (string) $row->d) === 1) {
                    $found[] = strtolower((string) $row->t)." {$row->s}.{$row->n}";
                }
            }
        } catch (Throwable) {
            return [];
        }

        return $found;
    }

    /**
     * Every object in $database by kind, or null when it doesn't exist.
     *
     * @return array<string, list<string>>|null
     */
    public function contents(Connection $db, string $database): ?array
    {
        if ($this->admin->databaseDefaults($db, $database) === null) {
            return null;
        }
        $objects = $this->objects($db, $database);
        $routines = fn (string $type) => array_column(array_values(array_filter($objects['routines'], fn ($r) => $r['type'] === $type)), 'name');

        return array_filter([
            'tables' => $objects['tables'],
            'views' => $objects['views'],
            'triggers' => array_column($objects['triggers'], 'name'),
            'procedures' => $routines('PROCEDURE'),
            'functions' => $routines('FUNCTION'),
            'events' => array_column($objects['events'], 'name'),
            'packages' => $objects['packages'],
        ], fn (array $names) => $names !== []);
    }

    /**
     * What is still in $database, by kind label.
     *
     * @return list<array{string, list<string>}>
     */
    private function leftovers(Connection $db, string $database): array
    {
        $objects = $this->objects($db, $database);

        return [
            ['table', $objects['tables']],
            ['view', $objects['views']],
            ['trigger', array_column($objects['triggers'], 'name')],
            ['routine', [...array_column($objects['routines'], 'name'), ...$objects['packages']]],
            ['event', array_column($objects['events'], 'name')],
        ];
    }
}
