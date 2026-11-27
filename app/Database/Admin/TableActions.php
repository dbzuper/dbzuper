<?php

namespace App\Database\Admin;

use App\Database\ConnectionFactory;
use App\Database\Contracts\Driver;
use App\Database\DriverRegistry;
use App\Database\Errors\DbErrorMapper;
use App\Database\Exceptions\DatabaseOperationFailed;
use App\Database\Query\HistoryRecorder;
use App\Database\Schema\SnapshotService;
use App\Database\Schema\TableInfo;
use App\Enums\DriverName;
use App\Models\SavedConnection;
use App\Models\User;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use PDOException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Renames, duplicates, empties and drops a table (or view) of one workspace's database, and changes its properties.
 * Every action is previewed with the exact statements it runs; when it runs it is re-checked, leaves one history
 * entry, keeps DBZuper's pins and layout in step and refreshes the schema snapshot.
 *
 * @phpstan-import-type TableArray from TableInfo
 *
 * @phpstan-type Plan array{sql: list<string>, blockers: list<string>, warnings: list<string>, summary: string}
 * @phpstan-type Changes array{engine?: string, charset?: string, collation?: string, convert?: bool, auto_increment?: int, comment?: string}
 */
class TableActions
{
    public const ACTIONS = ['rename', 'duplicate', 'empty', 'drop', 'properties'];

    public const MOVE_DATA_WARNING = "The table was %s, but DBZuper couldn't move its pins and diagram positions.";

    public const BIG_ROWS = 1_000_000;

    public const BIG_BYTES = 1_073_741_824;

    /** Each change key and the TableProperties::$editable key that allows it. */
    private const EDITABLE = ['engine' => 'engine', 'charset' => 'collation', 'collation' => 'collation', 'auto_increment' => 'auto_increment', 'comment' => 'comment'];

    private const LABELS = ['engine' => 'The storage engine', 'collation' => 'The collation', 'auto_increment' => 'The next ID value', 'comment' => 'The comment'];

    public function __construct(
        private readonly ConnectionFactory $factory,
        private readonly DriverRegistry $drivers,
        private readonly DbErrorMapper $errors,
        private readonly SnapshotService $snapshots,
        private readonly AdminGuard $guard,
        private readonly AdminStatements $statements,
        private readonly TableDataMover $mover,
    ) {}

    /** Why $name can't be a new table's name (without asking the server), or null. Names are never trimmed. */
    public static function newNameError(Driver $driver, string $name): ?string
    {
        return match (true) {
            $name === '' => 'Enter a name',
            str_contains($name, "\0") => 'Names can\'t contain NUL characters',
            $driver->name() === DriverName::Postgres && strlen($name) > 63 => 'Use at most 63 bytes',
            in_array($driver->name(), [DriverName::MySql, DriverName::MariaDb], true) && mb_strlen($name) > 64 => 'Use at most 64 characters',
            default => null,
        };
    }

    /**
     * What the dialogs need: the actions the table offers, its current properties and the pickers' choices.
     *
     * @return array{kind: string, actions: list<string>, properties: array<string, mixed>|null, engines: list<string>, charsets: list<array{name: string, default_collation: string, collations: list<string>}>, row_estimate: int|null, size_bytes: int|null, not_copied: list<string>}
     */
    public function options(SavedConnection $scoped, string $table): array
    {
        $info = $this->info($scoped, $table);

        return $this->connect($scoped, function (Connection $db, Driver $driver, TableAdmin $admin) use ($info) {
            $actions = $admin->actions(self::kind($info));
            $editable = in_array('properties', $actions, true);
            $charsets = $editable && $this->isMySql($driver) ? ($driver->databaseAdmin()?->charsets($db) ?? []) : [];

            return [
                'kind' => self::kind($info),
                'actions' => $actions,
                'properties' => self::kind($info) === 'table' ? $admin->properties($db, $info['name'])->toArray() : null,
                'engines' => $editable ? $admin->engines($db) : [],
                'charsets' => array_map(fn (CharsetInfo $c) => ['name' => $c->name, 'default_collation' => $c->defaultCollation, 'collations' => $c->collations], $charsets),
                'row_estimate' => $info['row_count']['count'] ?? null,
                'size_bytes' => $info['size_bytes'] ?? null,
                'not_copied' => in_array('duplicate', $actions, true) ? $admin->notCopied() : [],
            ];
        }, (int) config('dbzuper.introspection_timeout'));
    }

    /**
     * The statements an action would run (the session settings first) and what stands in its way. Invalid input
     * throws a ValidationException.
     *
     * @param  array{table?: string, new_name?: ?string, rows?: ?bool, restart_identity?: ?bool, changes?: ?array<string, mixed>}  $input
     * @return array{sql: list<string>, blockers: list<string>, warnings: list<string>}
     */
    public function preview(SavedConnection $scoped, string $action, array $input): array
    {
        $info = $this->info($scoped, (string) ($input['table'] ?? ''));

        return $this->connect($scoped, function (Connection $db, Driver $driver, TableAdmin $admin) use ($scoped, $action, $input, $info) {
            $plan = $this->plan($db, $driver, $admin, $info, $action, $input);

            return [
                'sql' => $plan['sql'] === [] ? [] : [...$admin->sessionSql(), ...$plan['sql']],
                'blockers' => array_values(array_unique([...$this->guard->busy($scoped, [$scoped->storageDatabase()]), ...$plan['blockers']])),
                'warnings' => $plan['warnings'],
            ];
        }, (int) config('dbzuper.introspection_timeout'));
    }

    /**
     * @return string|null a warning when the table was renamed but its pins and positions couldn't follow
     *
     * @throws DatabaseOperationFailed|DatabaseActionConflict|DatabaseActionBlocked|ValidationException
     */
    public function rename(SavedConnection $scoped, User $user, string $table, string $new): ?string
    {
        $this->execute($scoped, $table, 'rename', ['new_name' => $new]);
        $moved = $this->afterwards(fn () => $this->mover->rename($scoped, $table, $new));
        $this->refresh($scoped);

        return $moved ? null : sprintf(self::MOVE_DATA_WARNING, 'renamed');
    }

    /** @throws DatabaseOperationFailed|DatabaseActionConflict|DatabaseActionBlocked|ValidationException */
    public function duplicate(SavedConnection $scoped, User $user, string $table, string $new, bool $rows): void
    {
        $this->execute($scoped, $table, 'duplicate', ['new_name' => $new, 'rows' => $rows]);
        $this->refresh($scoped);
    }

    /** @throws DatabaseOperationFailed|DatabaseActionConflict|DatabaseActionBlocked|ValidationException */
    public function empty(SavedConnection $scoped, User $user, string $table, bool $restartIdentity): void
    {
        $this->execute($scoped, $table, 'empty', ['restart_identity' => $restartIdentity]);
        $this->refresh($scoped);
    }

    /**
     * @return string|null a warning when the table was dropped but its pins and positions couldn't be cleared
     *
     * @throws DatabaseOperationFailed|DatabaseActionConflict|DatabaseActionBlocked|ValidationException
     */
    public function drop(SavedConnection $scoped, User $user, string $table): ?string
    {
        $this->execute($scoped, $table, 'drop', []);
        $moved = $this->afterwards(fn () => $this->mover->forget($scoped, $table));
        $this->refresh($scoped);

        return $moved ? null : sprintf(self::MOVE_DATA_WARNING, 'dropped');
    }

    /**
     * @param  array<string, mixed>  $changes
     *
     * @throws DatabaseOperationFailed|DatabaseActionConflict|DatabaseActionBlocked|ValidationException
     */
    public function changeProperties(SavedConnection $scoped, User $user, string $table, array $changes): void
    {
        $this->execute($scoped, $table, 'properties', ['changes' => $changes]);
        $this->refresh($scoped);
    }

    /**
     * Re-plans the action while the guard holds the database (refusing it on any blocker), then runs it. Only checks:
     * a backup starting between the check and the statements isn't excluded, as with DatabaseActions::drop(), so the
     * app database isn't held locked while a long copy or rebuild runs.
     *
     * @param  array<string, mixed>  $input
     */
    private function execute(SavedConnection $scoped, string $table, string $action, array $input): void
    {
        $info = $this->info($scoped, $table);

        $this->connect($scoped, function (Connection $db, Driver $driver, TableAdmin $admin) use ($scoped, $action, $input, $info) {
            /** @var Plan $plan */
            $plan = $this->guard->lock($scoped, [$scoped->storageDatabase()], function () use ($db, $driver, $admin, $info, $action, $input) {
                $plan = $this->plan($db, $driver, $admin, $info, $action, $input);
                if ($plan['blockers'] !== []) {
                    throw new DatabaseActionBlocked($plan['blockers']);
                }

                return $plan;
            });

            $sql = [...$admin->sessionSql(), ...$plan['sql']];
            $script = $action === 'duplicate' ? $this->duplicateScript($db, $admin, $plan['sql'], (string) $input['new_name']) : null;

            // A copy or rebuild may take long; stopping half way would leave it to the server to clean up.
            $ignoringAbort = ignore_user_abort(true);
            set_time_limit(0);
            try {
                $this->statements->run($db, $scoped, $plan['summary'], $sql, $script);
            } finally {
                ignore_user_abort((bool) $ignoringAbort);
            }
        });
    }

    /**
     * The duplicate's statements in one transaction where the engine allows DDL in one; elsewhere (MySQL) the new
     * table is dropped again when a statement after its CREATE fails, since nothing else can use it yet.
     *
     * @param  list<string>  $sql
     * @return Closure(Closure(string): void): void
     */
    private function duplicateScript(Connection $db, TableAdmin $admin, array $sql, string $new): Closure
    {
        return function (Closure $exec) use ($db, $admin, $sql, $new): void {
            foreach ($admin->sessionSql() as $statement) {
                $exec($statement);
            }
            if ($admin->duplicateTransactional()) {
                $db->transaction(function () use ($exec, $sql) {
                    foreach ($sql as $statement) {
                        $exec($statement);
                    }
                });

                return;
            }

            $exec($sql[0]);
            try {
                foreach (array_slice($sql, 1) as $statement) {
                    $exec($statement);
                }
            } catch (Throwable $e) {
                try {
                    foreach ($admin->dropSql($new, 'table') as $statement) {
                        $exec($statement);
                    }
                } catch (Throwable $undo) {
                    report($undo);
                }

                throw $e;
            }
        };
    }

    /**
     * @param  TableArray  $info
     * @param  array<string, mixed>  $input
     * @return Plan
     */
    private function plan(Connection $db, Driver $driver, TableAdmin $admin, array $info, string $action, array $input): array
    {
        $table = $info['name'];
        $kind = self::kind($info);
        $plan = ['sql' => [], 'blockers' => [], 'warnings' => [], 'summary' => ''];

        if (in_array($action, ['rename', 'duplicate'], true)) {
            $new = is_string($input['new_name'] ?? null) ? $input['new_name'] : '';
            $error = self::newNameError($driver, $new) ?? ($new === $table ? 'Choose a different name' : null);
            if ($error !== null) {
                throw ValidationException::withMessages(['new_name' => $error]);
            }
        }
        if (! in_array($action, $admin->actions($kind), true)) {
            return ['blockers' => [ucfirst($action)." isn't available for this {$kind}"]] + $plan;
        }

        return match ($action) {
            'rename' => $this->planRename($db, $driver, $admin, $table, $kind, (string) $input['new_name']),
            'duplicate' => $this->planDuplicate($db, $driver, $admin, $info, (string) $input['new_name'], self::flag($input['rows'] ?? null)),
            'empty' => $this->planEmpty($db, $driver, $admin, $table, $driver->name() !== DriverName::Postgres || self::flag($input['restart_identity'] ?? null)),
            'drop' => $this->planDrop($db, $admin, $table, $kind),
            'properties' => $this->planProperties($db, $driver, $admin, $info, is_array($input['changes'] ?? null) ? $input['changes'] : []),
            default => throw ValidationException::withMessages(['action' => 'Choose rename, duplicate, empty, drop or properties']),
        };
    }

    /**
     * @param  'table'|'view'  $kind
     * @return Plan
     */
    private function planRename(Connection $db, Driver $driver, TableAdmin $admin, string $table, string $kind, string $new): array
    {
        return [
            'sql' => $admin->renameSql($table, $kind, $new),
            'blockers' => $this->nameTaken($db, $driver, $new, $table),
            'warnings' => array_map(fn (string $m) => "{$m} may stop working", $admin->mentions($db, $table)),
            'summary' => $kind === 'view' ? "-- Rename view: {$table} → {$new}" : "-- Rename table: {$table} → {$new}",
        ];
    }

    /**
     * @param  TableArray  $info
     * @return Plan
     */
    private function planDuplicate(Connection $db, Driver $driver, TableAdmin $admin, array $info, string $new, bool $rows): array
    {
        $table = $info['name'];
        $blockers = $this->nameTaken($db, $driver, $new, $table);
        $warnings = ['Not copied: '.implode(', ', $admin->notCopied())];
        if ($rows && self::isBig($info)) {
            $warnings[] = self::bigWarning($info, 'copies');
        }

        $sql = [];
        if ($blockers === []) {
            try {
                // Built only for a free name: the engine reads the source's definition to write the copy's.
                $sql = $admin->duplicateSql($db, $table, $new, $rows);
            } catch (InvalidArgumentException $e) {
                $blockers[] = $e->getMessage();
            }
        }

        return [
            'sql' => $sql,
            'blockers' => $blockers,
            'warnings' => $warnings,
            'summary' => "-- Duplicate table: {$table} → {$new}",
        ];
    }

    /** @return Plan */
    private function planEmpty(Connection $db, Driver $driver, TableAdmin $admin, string $table, bool $restartIdentity): array
    {
        $impact = $admin->emptyImpact($db, $table);

        return [
            'sql' => $admin->emptySql($db, $table, $restartIdentity),
            'blockers' => $impact['blockers'],
            'warnings' => $impact['warnings'],
            'summary' => "-- Empty table: {$table}",
        ];
    }

    /**
     * @param  'table'|'view'  $kind
     * @return Plan
     */
    private function planDrop(Connection $db, TableAdmin $admin, string $table, string $kind): array
    {
        return [
            'sql' => $admin->dropSql($table, $kind),
            'blockers' => $kind === 'table' ? array_map(fn (string $k) => "Referenced by {$k}", $admin->referencingKeys($db, $table)) : [],
            // A view isn't its own dependent (SQLite's lookup finds a view's own name in its definition).
            'warnings' => array_values(array_map(fn (string $v) => "View {$v} uses {$table}", array_filter($admin->dependentViews($db, $table), fn (string $v) => $v !== $table))),
            'summary' => $kind === 'view' ? "-- Drop view: {$table}" : "-- Drop table: {$table}",
        ];
    }

    /**
     * @param  TableArray  $info
     * @param  array<string, mixed>  $raw
     * @return Plan
     */
    private function planProperties(Connection $db, Driver $driver, TableAdmin $admin, array $info, array $raw): array
    {
        $table = $info['name'];
        $changes = self::changes($raw);
        $current = $admin->properties($db, $table);
        foreach (array_keys($changes) as $key) {
            $needs = self::EDITABLE[$key] ?? null;
            if ($needs !== null && ! in_array($needs, $current->editable, true)) {
                throw ValidationException::withMessages(['changes' => self::LABELS[$needs]." can't be changed on this table"]);
            }
        }

        try {
            $sql = $admin->propertiesSql($db, $table, $current, $changes);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['changes' => $e->getMessage()]);
        }

        $warnings = [];
        if ($sql !== [] && $this->isMySql($driver)) {
            $warnings = $this->mySqlPropertyWarnings($db, $admin, $info, $current, $changes);
        }

        return [
            'sql' => $sql,
            'blockers' => $sql === [] ? ['Nothing to change'] : [],
            'warnings' => $warnings,
            'summary' => "-- Change table properties: {$table}",
        ];
    }

    /**
     * @param  TableArray  $info
     * @param  Changes  $changes
     * @return list<string>
     */
    private function mySqlPropertyWarnings(Connection $db, TableAdmin $admin, array $info, TableProperties $current, array $changes): array
    {
        $table = $info['name'];
        $warnings = [];
        $engine = $changes['engine'] ?? null;
        $engineChanges = $engine !== null && $engine !== $current->engine;
        if ($engineChanges && strcasecmp($engine, 'InnoDB') !== 0) {
            $hasOwn = $db->selectOne('SELECT 1 AS found FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL LIMIT 1', [$table]) !== null;
            if ($hasOwn || $admin->referencingKeys($db, $table) !== []) {
                $warnings[] = "Foreign keys need InnoDB; {$engine} doesn't support them";
            }
        }

        $collationChanges = (isset($changes['charset']) && $changes['charset'] !== $current->charset)
            || (isset($changes['collation']) && $changes['collation'] !== $current->collation);
        $convert = $collationChanges && ($changes['convert'] ?? false);
        if ($collationChanges && ! $convert) {
            $warnings[] = 'Existing columns keep their collation';
        }
        if (isset($changes['auto_increment']) && $changes['auto_increment'] !== $current->autoIncrement) {
            $warnings[] = 'InnoDB won\'t go below the highest existing value + 1';
        }
        if (($engineChanges || $convert) && self::isBig($info)) {
            $warnings[] = self::bigWarning($info, 'rewrites');
        }

        return $warnings;
    }

    /**
     * The properties changes typed as TableAdmin::propertiesSql() takes them; null values mean "leave as is".
     *
     * @param  array<string, mixed>  $raw
     * @return Changes
     */
    private static function changes(array $raw): array
    {
        $changes = [];
        foreach (['engine', 'charset', 'collation', 'comment'] as $key) {
            if (is_string($raw[$key] ?? null)) {
                $changes[$key] = $raw[$key];
            }
        }
        if (isset($raw['convert'])) {
            $changes['convert'] = filter_var($raw['convert'], FILTER_VALIDATE_BOOLEAN);
        }
        if (isset($raw['auto_increment']) && is_numeric($raw['auto_increment'])) {
            $changes['auto_increment'] = (int) $raw['auto_increment'];
        }

        return $changes;
    }

    /**
     * A blocker when $new is already the name of a table or view (PostgreSQL: any relation; SQLite: also an index)
     * of the database. SQLite compares ignoring ASCII case, as it does; MySQL/MariaDB ignore case only when the
     * server's lower_case_table_names is above 0; PostgreSQL compares exactly. The table itself doesn't count.
     *
     * @return list<string>
     */
    private function nameTaken(Connection $db, Driver $driver, string $new, string $table): array
    {
        $names = match ($driver->name()) {
            DriverName::Postgres => array_column($db->select('SELECT relname AS name FROM pg_class WHERE relnamespace = (SELECT oid FROM pg_namespace WHERE nspname = current_schema()) AND relname = ?', [$new]), 'name'),
            DriverName::Sqlite => array_column($db->select("SELECT name FROM sqlite_master WHERE type IN ('table', 'view', 'index')"), 'name'),
            DriverName::MySql, DriverName::MariaDb => array_column($db->select('SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'), 'name'),
        };
        $fold = match ($driver->name()) {
            DriverName::Postgres => fn (string $s) => $s,
            DriverName::Sqlite => strtolower(...),
            default => (int) ($db->selectOne('SELECT @@lower_case_table_names AS lctn')->lctn ?? 0) > 0 ? mb_strtolower(...) : fn (string $s) => $s,
        };

        foreach ($names as $name) {
            $name = (string) $name;
            if ($name !== $table && $fold($name) === $fold($new)) {
                return ["{$name} already exists"];
            }
        }

        return [];
    }

    /** A boolean input that defaults to true: false, 0, "0", "false" and the like turn it off. */
    private static function flag(mixed $value): bool
    {
        return $value === null || filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
    }

    /** @param  TableArray  $info */
    private static function isBig(array $info): bool
    {
        return ($info['row_count']['count'] ?? 0) > self::BIG_ROWS || ($info['size_bytes'] ?? 0) > self::BIG_BYTES;
    }

    /** @param  TableArray  $info */
    private static function bigWarning(array $info, string $verb): string
    {
        $count = $info['row_count']['count'] ?? null;
        $size = $info['size_bytes'] ?? null;
        $rows = $count === null ? '?' : number_format($count);
        $bytes = $size === null ? 'size unknown' : HistoryRecorder::bytesForHumans($size);

        return "This {$verb} the whole table (≈ {$rows} rows, {$bytes}). It may take a while and blocks writes to the table meanwhile.";
    }

    /**
     * @param  TableArray  $info
     * @return 'table'|'view'
     */
    private static function kind(array $info): string
    {
        return $info['kind'] === 'view' ? 'view' : 'table';
    }

    private function isMySql(Driver $driver): bool
    {
        return in_array($driver->name(), [DriverName::MySql, DriverName::MariaDb], true);
    }

    /**
     * The table as the current schema snapshot has it; actions only touch objects the snapshot lists.
     *
     * @return TableArray
     */
    private function info(SavedConnection $scoped, string $table): array
    {
        return $this->snapshots->current($scoped)->table($table) ?? throw new NotFoundHttpException;
    }

    /** DBZuper's own data follows the action best effort: the action itself already happened. */
    private function afterwards(Closure $fn): bool
    {
        try {
            $fn();

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private function refresh(SavedConnection $scoped): void
    {
        $this->afterwards(fn () => $this->snapshots->refresh($scoped));
    }

    /**
     * Runs $fn over a connection to the workspace's database; a database error becomes a DatabaseOperationFailed.
     *
     * @template T
     *
     * @param  Closure(Connection, Driver, TableAdmin): T  $fn
     * @return T
     */
    private function connect(SavedConnection $scoped, Closure $fn, ?int $timeout = null): mixed
    {
        $driver = $this->drivers->for($scoped->driver);
        $admin = $driver->tableAdmin() ?? throw new LogicException("{$driver->name()->value} has no table actions.");

        try {
            return $this->factory->using($scoped, fn (Connection $db) => $fn($db, $driver, $admin), $timeout);
        } catch (QueryException|PDOException $e) {
            throw new DatabaseOperationFailed($this->errors->map($e));
        }
    }
}
