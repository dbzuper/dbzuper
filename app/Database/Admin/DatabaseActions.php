<?php

namespace App\Database\Admin;

use App\Database\ConnectionFactory;
use App\Database\Contracts\Driver;
use App\Database\DriverRegistry;
use App\Database\Drivers\DsnValue;
use App\Database\Errors\DbErrorMapper;
use App\Database\Exceptions\DatabaseOperationFailed;
use App\Database\Query\HistoryRecorder;
use App\Enums\DatabaseRenameStatus;
use App\Enums\DriverName;
use App\Enums\TransferDirection;
use App\Enums\TransferStatus;
use App\Models\DatabaseRename;
use App\Models\SavedConnection;
use App\Models\Transfer;
use App\Models\User;
use App\Transfers\TransferStorage;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Creates, renames and drops whole databases, and changes a MySQL-family database's default collation, on a
 * server-level connection. Everything runs over a maintenance database (never connected to the database it changes),
 * is re-checked when it runs, and leaves one history entry under the database it concerns.
 */
class DatabaseActions
{
    public const ACTIONS = ['create', 'rename', 'drop', 'collation'];

    public const RENAME_RUNNING = 'A rename of this database is running';

    public const BACKUP_RUNNING = 'A backup of this database is already running';

    public const RESTORE_RUNNING = 'A restore of this database is already running';

    public const RENAME_DATA_WARNING = 'The database was renamed, but DBZuper couldn\'t move its saved layout, pins and history to the new name.';

    public const DROP_DATA_WARNING = 'The database was dropped, but DBZuper couldn\'t clear its saved layout and pins for it.';

    public function __construct(
        private readonly ConnectionFactory $factory,
        private readonly DriverRegistry $drivers,
        private readonly DbErrorMapper $errors,
        private readonly HistoryRecorder $history,
        private readonly RenameRunner $runner,
        private readonly DatabaseDataMover $mover,
    ) {}

    /** Why $name can't be a new database's name (without asking the server), or null. */
    public static function newNameError(Driver $driver, string $name): ?string
    {
        if (! DsnValue::isSafeDatabaseName($driver->name(), $name)) {
            return 'That name has characters DBZuper can\'t connect with';
        }
        if (in_array($name, $driver->systemDatabases(), true)) {
            return 'That name is reserved for a system database';
        }
        if ($driver->name() === DriverName::Postgres) {
            return strlen($name) > 63 ? 'Use at most 63 bytes' : null;
        }

        return mb_strlen($name) > 64 ? 'Use at most 64 characters' : null;
    }

    /** Why the existing database $name can't be renamed, dropped or altered (without asking the server), or null. */
    public static function existingNameError(Driver $driver, string $name): ?string
    {
        if (in_array($name, $driver->systemDatabases(), true)) {
            return 'System databases can\'t be renamed, dropped or altered';
        }

        return DsnValue::isSafeDatabaseName($driver->name(), $name) ? null : 'That name has characters DBZuper can\'t connect with';
    }

    /**
     * The server's character sets and default, and $database's current charset and collation when given.
     *
     * @return array{charsets: list<array{name: string, default_collation: string, collations: list<string>}>, defaults: array{charset: string, collation: string}|null, current: array{charset: string, collation: string}|null, supports_collation: bool}
     */
    public function options(SavedConnection $server, ?string $database = null): array
    {
        return $this->connect($server, fn (Connection $db, Driver $driver, DatabaseAdmin $admin) => [
            'charsets' => array_map(fn (CharsetInfo $c) => [
                'name' => $c->name,
                'default_collation' => $c->defaultCollation,
                'collations' => $c->collations,
            ], $admin->charsets($db)),
            'defaults' => $admin->serverDefaults($db),
            'current' => $database !== null && $admin->supportsCollation() ? $admin->databaseDefaults($db, $database) : null,
            'supports_collation' => $admin->supportsCollation(),
        ], timeout: (int) config('dbzuper.introspection_timeout'));
    }

    /**
     * The statements an action would run and what stands in its way. Invalid input throws a ValidationException.
     *
     * @param  array{name?: ?string, new_name?: ?string, charset?: ?string, collation?: ?string}  $input
     * @return array{sql: list<string>, blockers: list<string>, warnings: list<string>, inventory: array<string, int>|null, steps: list<array{label: string, sql: list<string>}>|null}
     */
    public function preview(SavedConnection $server, string $action, array $input): array
    {
        $name = (string) ($input['name'] ?? '');
        $charset = $input['charset'] ?? null;
        $collation = $input['collation'] ?? null;

        return match ($action) {
            'create' => $this->previewCreate($server, $name, $charset, $collation),
            'rename' => $this->previewRename($server, $name, (string) ($input['new_name'] ?? '')),
            'drop' => $this->previewDrop($server, $name),
            'collation' => $this->previewCollation($server, $name, $charset, $collation),
            default => throw ValidationException::withMessages(['action' => 'Choose create, rename, drop or collation']),
        };
    }

    /** @return array{sql: list<string>, blockers: list<string>, warnings: list<string>, inventory: null, steps: null} */
    private function previewCreate(SavedConnection $server, string $name, ?string $charset, ?string $collation): array
    {
        $this->assertNewName($this->drivers->for($server->driver), $name, 'name');

        return $this->connect($server, function (Connection $db, Driver $driver, DatabaseAdmin $admin) use ($server, $name, $charset, $collation) {
            $this->validateCreate($db, $admin, $name, $charset, $collation);

            return self::previewResult(sql: $admin->createSql($name, $charset, $collation), blockers: $this->busy($server, [$name]));
        }, [$name]);
    }

    /** @return array{sql: list<string>, blockers: list<string>, warnings: list<string>, inventory: array<string, int>|null, steps: list<array{label: string, sql: list<string>}>} */
    private function previewRename(SavedConnection $server, string $old, string $new): array
    {
        $this->assertRenameNames($this->drivers->for($server->driver), $old, $new);

        return $this->connect($server, function (Connection $db, Driver $driver, DatabaseAdmin $admin) use ($server, $old, $new) {
            $this->assertMissing($db, $admin, $new, 'new_name');
            $plan = $admin->planRename($db, $old, $new);

            return [
                'sql' => $plan->sql(),
                'blockers' => $this->renameBlockers($server, $plan, $old, $new),
                'warnings' => $plan->warnings,
                'inventory' => $plan->inventory === [] ? null : $plan->inventory,
                'steps' => array_map(fn (RenameStep $s) => ['label' => $s->label, 'sql' => $s->sql], $plan->steps),
            ];
        }, [$old, $new]);
    }

    /** @return array{sql: list<string>, blockers: list<string>, warnings: list<string>, inventory: null, steps: null} */
    private function previewDrop(SavedConnection $server, string $name): array
    {
        $this->assertExisting($this->drivers->for($server->driver), $name);

        return $this->connect($server, function (Connection $db, Driver $driver, DatabaseAdmin $admin) use ($server, $name) {
            $blockers = $this->busy($server, [$name]);
            $warnings = [];
            if ($admin->databaseDefaults($db, $name) === null) {
                $blockers[] = "Database {$name} does not exist";
            } else {
                $sessions = $admin->otherSessions($db, $name);
                if ($sessions > 0 && $driver->name() === DriverName::Postgres) {
                    $blockers[] = self::sessionsConnected($sessions, $name);
                } elseif ($sessions > 0) {
                    $warnings[] = $sessions.' other '.($sessions === 1 ? 'session is' : 'sessions are')." using {$name}";
                }
            }

            return self::previewResult(sql: $admin->dropSql($name), blockers: $blockers, warnings: $warnings);
        }, [$name]);
    }

    /** @return array{sql: list<string>, blockers: list<string>, warnings: list<string>, inventory: null, steps: null} */
    private function previewCollation(SavedConnection $server, string $name, ?string $charset, ?string $collation): array
    {
        $this->assertExisting($this->drivers->for($server->driver), $name);

        return $this->connect($server, function (Connection $db, Driver $driver, DatabaseAdmin $admin) use ($server, $name, $charset, $collation) {
            [$charset, $collation] = $this->validateCollation($db, $admin, $charset, $collation);
            $blockers = $this->busy($server, [$name]);
            if ($admin->databaseDefaults($db, $name) === null) {
                $blockers[] = "Database {$name} does not exist";
            }

            return self::previewResult(sql: $admin->collationSql($name, $charset, $collation), blockers: $blockers);
        }, [$name]);
    }

    /**
     * @param  list<string>  $sql
     * @param  list<string>  $blockers
     * @param  list<string>  $warnings
     * @return array{sql: list<string>, blockers: list<string>, warnings: list<string>, inventory: null, steps: null}
     */
    private static function previewResult(array $sql, array $blockers = [], array $warnings = []): array
    {
        return ['sql' => $sql, 'blockers' => $blockers, 'warnings' => $warnings, 'inventory' => null, 'steps' => null];
    }

    /** @throws DatabaseOperationFailed|DatabaseActionConflict|ValidationException */
    public function create(SavedConnection $server, User $user, string $name, ?string $charset, ?string $collation): void
    {
        $this->assertNewName($this->drivers->for($server->driver), $name, 'name');
        if (DatabaseRename::activeFor($server, $name) !== null) {
            throw new DatabaseActionConflict(self::RENAME_RUNNING);
        }

        $this->connect($server, function (Connection $db, Driver $driver, DatabaseAdmin $admin) use ($server, $name, $charset, $collation) {
            $this->validateCreate($db, $admin, $name, $charset, $collation);
            $this->execute($db, $server->forDatabase($name), "-- Create database: {$name}", $admin->createSql($name, $charset, $collation));
        }, [$name]);
    }

    /**
     * @return string|null a warning when DBZuper's own data about the database couldn't be cleared
     *
     * @throws DatabaseOperationFailed|DatabaseActionConflict|DatabaseActionBlocked|ValidationException
     */
    public function drop(SavedConnection $server, User $user, string $name): ?string
    {
        $this->assertExisting($this->drivers->for($server->driver), $name);
        // Only checks: a rename or backup starting between this and the DROP isn't excluded (a residual window,
        // accepted because DROP is one statement and a rename re-checks the database when it plans).
        $this->lock($server, [$name], fn () => null);

        $this->connect($server, function (Connection $db, Driver $driver, DatabaseAdmin $admin) use ($server, $name) {
            if ($driver->name() === DriverName::Postgres) {
                $sessions = $admin->otherSessions($db, $name);
                if ($sessions > 0) {
                    throw new DatabaseActionBlocked([self::sessionsConnected($sessions, $name)]);
                }
            }
            $this->execute($db, $server->forDatabase($name), "-- Drop database: {$name}", $admin->dropSql($name));
        }, [$name]);

        try {
            $this->mover->forget($server, $name);
        } catch (Throwable $e) {
            report($e);

            return self::DROP_DATA_WARNING;
        }

        return null;
    }

    /** @throws DatabaseOperationFailed|DatabaseActionConflict|ValidationException */
    public function changeCollation(SavedConnection $server, User $user, string $name, string $charset, string $collation): void
    {
        $this->assertExisting($this->drivers->for($server->driver), $name);
        // Only checks, like drop: the residual window before the ALTER is accepted.
        $this->lock($server, [$name], fn () => null);

        $this->connect($server, function (Connection $db, Driver $driver, DatabaseAdmin $admin) use ($server, $name, $charset, $collation) {
            $this->validateCollation($db, $admin, $charset, $collation);
            $this->execute($db, $server->forDatabase($name), "-- Change collation: {$name} → {$charset} / {$collation}", $admin->collationSql($name, $charset, $collation));
        }, [$name]);
    }

    /**
     * Re-plans the rename, refuses it on any blocker, and runs it with a journal row that locks both names.
     *
     * @return array{rename: DatabaseRename, warning: string|null} the warning says DBZuper's own data didn't move
     *
     * @throws RenameFailed|DatabaseOperationFailed|DatabaseActionConflict|DatabaseActionBlocked|ValidationException
     */
    public function rename(SavedConnection $server, User $user, string $old, string $new): array
    {
        $this->assertRenameNames($this->drivers->for($server->driver), $old, $new);

        $record = $this->connect($server, function (Connection $db, Driver $driver, DatabaseAdmin $admin) use ($server, $user, $old, $new) {
            $this->assertMissing($db, $admin, $new, 'new_name');
            $plan = $admin->planRename($db, $old, $new);
            $blockers = $this->renameBlockers($server, $plan, $old, $new);
            if ($blockers !== []) {
                throw new DatabaseActionBlocked($blockers);
            }

            $record = $this->lock($server, [$old, $new], fn () => DatabaseRename::create([
                'saved_connection_id' => $server->getKey(),
                'user_id' => $user->getKey(),
                'old_name' => $old,
                'new_name' => $new,
                'status' => DatabaseRenameStatus::Running,
                'step' => 0,
                'definitions' => $plan->definitions,
            ]));

            $started = hrtime(true);
            // Stopping half way leaves the database split between two names, so neither a client that goes away nor
            // PHP's time limit may end the run.
            $ignoringAbort = ignore_user_abort(true);
            set_time_limit(0);
            try {
                $this->runner->run($db, $plan, $record);
            } catch (RenameFailed $e) {
                $ran = array_merge([], ...array_map(fn (RenameStep $s) => $s->sql, array_slice($plan->steps, 0, $e->step)));
                $this->history->recordAdmin($server->forDatabase($old), "-- Rename database: {$old} → {$new}", $ran, $record->error ?? $e->getMessage(), self::since($started));

                throw $e->forRename($record->id);
            } finally {
                ignore_user_abort((bool) $ignoringAbort);
            }
            $this->history->recordAdmin($server->forDatabase($new), "-- Rename database: {$old} → {$new}", $plan->sql(), null, self::since($started));

            return $record;
        }, [$old, $new]);

        try {
            $this->mover->move($server, $old, $new);
        } catch (Throwable $e) {
            report($e);

            return ['rename' => $record, 'warning' => self::RENAME_DATA_WARNING];
        }

        return ['rename' => $record, 'warning' => null];
    }

    /**
     * What each of $names holds now, read best effort over a maintenance database: for each name, whether it exists
     * and its objects by kind (PostgreSQL only says whether it exists). Null when the server can't be read.
     *
     * @param  list<string>  $names
     * @return array<string, array{exists: bool, objects: array<string, list<string>>}>|null
     */
    public function contents(SavedConnection $server, array $names): ?array
    {
        try {
            return $this->connect($server, function (Connection $db, Driver $driver, DatabaseAdmin $admin) use ($names) {
                $found = [];
                foreach (array_values(array_unique($names)) as $name) {
                    $objects = $admin->contents($db, $name);
                    $found[$name] = ['exists' => $objects !== null, 'objects' => $objects ?? []];
                }

                return $found;
            }, $names, (int) config('dbzuper.introspection_timeout'));
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Runs $fn over the first maintenance database that accepts the login and isn't one of $avoid. Only connecting
     * moves on to the next one; once connected, $fn runs exactly once and a database error becomes a
     * DatabaseOperationFailed.
     *
     * @template T
     *
     * @param  Closure(Connection, Driver, DatabaseAdmin): T  $fn
     * @param  list<string>  $avoid
     * @return T
     */
    private function connect(SavedConnection $server, Closure $fn, array $avoid = [], ?int $timeout = null): mixed
    {
        $driver = $this->drivers->for($server->driver);
        $admin = $driver->databaseAdmin() ?? throw new LogicException("{$driver->name()->value} has no database actions.");

        $first = null;
        foreach ($driver->maintenanceDatabases() as $maintenance) {
            if (in_array($maintenance, $avoid, true)) {
                continue;
            }
            try {
                $db = $this->factory->make($server->forMaintenance($maintenance));
            } catch (Throwable $e) {
                $first ??= $e;

                continue;
            }
            try {
                $db->getPdo();
                if ($timeout !== null) {
                    $driver->applyStatementTimeout($db, $timeout);
                }
            } catch (Throwable $e) {
                $first ??= $e;
                $this->factory->release($db);

                continue;
            }

            try {
                return $fn($db, $driver, $admin);
            } catch (QueryException|PDOException $e) {
                throw new DatabaseOperationFailed($this->errors->map($e));
            } finally {
                $this->factory->release($db);
            }
        }

        throw new DatabaseOperationFailed($this->errors->map($first ?? new RuntimeException('No database to connect through')));
    }

    /**
     * Runs the statements and records them; a failure is recorded with the database's error and rethrown mapped.
     *
     * @param  list<string>  $sql
     */
    private function execute(Connection $db, SavedConnection $scoped, string $summary, array $sql): void
    {
        $started = hrtime(true);
        $ran = [];
        try {
            foreach ($sql as $statement) {
                $ran[] = $statement;
                $db->statement($statement);
            }
        } catch (Throwable $e) {
            $error = $this->errors->map($e);
            $this->history->recordAdmin($scoped, $summary, $ran, $error->message, self::since($started));

            throw new DatabaseOperationFailed($error);
        }

        $this->history->recordAdmin($scoped, $summary, $sql, null, self::since($started));
    }

    /**
     * Refuses while a rename or an active backup or restore holds any of $databases, then runs $then in the same
     * transaction. The connection row is locked first, as TransferStarter does, so the two can't both start.
     *
     * @template T
     *
     * @param  list<string>  $databases
     * @param  Closure(): T  $then
     * @return T
     *
     * @throws DatabaseActionConflict
     */
    private function lock(SavedConnection $server, array $databases, Closure $then): mixed
    {
        TransferStorage::prune();

        return DB::transaction(function () use ($server, $databases, $then) {
            // The connection row first, as TransferStarter does: renames and transfers of one server queue here, so
            // two can't both see the other's absence (a row lock on missing transfer rows guards nothing).
            SavedConnection::query()->whereKey($server->getKey())->lockForUpdate()->first();
            $message = $this->busy($server, $databases, lock: true)[0] ?? null;
            if ($message !== null) {
                throw new DatabaseActionConflict($message);
            }

            return $then();
        });
    }

    /**
     * Running renames and active transfers of $databases, as messages.
     *
     * @param  list<string>  $databases
     * @return list<string>
     */
    private function busy(SavedConnection $server, array $databases, bool $lock = false): array
    {
        $messages = [];
        foreach ($databases as $database) {
            if (DatabaseRename::activeFor($server, $database) !== null) {
                $messages[] = self::RENAME_RUNNING;
            }
        }

        $active = array_map(fn (TransferStatus $s) => $s->value, array_values(array_filter(TransferStatus::cases(), fn (TransferStatus $s) => $s->isActive())));
        $query = Transfer::query()
            ->where('saved_connection_id', $server->getKey())
            ->whereIn('database', $databases)
            ->whereIn('status', $active);
        if ($lock) {
            $query->lockForUpdate();
        }
        foreach ($query->get() as $transfer) {
            $messages[] = $transfer->direction === TransferDirection::Export ? self::BACKUP_RUNNING : self::RESTORE_RUNNING;
        }

        return array_values(array_unique($messages));
    }

    /** @return list<string> */
    private function renameBlockers(SavedConnection $server, RenamePlan $plan, string $old, string $new): array
    {
        return array_values(array_unique([...$this->busy($server, [$old, $new]), ...$plan->blockers]));
    }

    private function assertNewName(Driver $driver, string $name, string $field): void
    {
        $error = self::newNameError($driver, $name);
        if ($error !== null) {
            throw ValidationException::withMessages([$field => $error]);
        }
    }

    private function assertExisting(Driver $driver, string $name): void
    {
        $error = self::existingNameError($driver, $name);
        if ($error !== null) {
            throw ValidationException::withMessages(['name' => $error]);
        }
    }

    private function assertRenameNames(Driver $driver, string $old, string $new): void
    {
        $this->assertExisting($driver, $old);
        $this->assertNewName($driver, $new, 'new_name');
        if ($old === $new) {
            throw ValidationException::withMessages(['new_name' => 'Choose a different name']);
        }
    }

    private function assertMissing(Connection $db, DatabaseAdmin $admin, string $name, string $field): void
    {
        if ($admin->databaseDefaults($db, $name) !== null) {
            throw ValidationException::withMessages([$field => 'That database already exists']);
        }
    }

    private function validateCreate(Connection $db, DatabaseAdmin $admin, string $name, ?string $charset, ?string $collation): void
    {
        $this->assertMissing($db, $admin, $name, 'name');
        if (! $admin->supportsCollation()) {
            if ($charset !== null || $collation !== null) {
                throw ValidationException::withMessages([$charset !== null ? 'charset' : 'collation' => 'New databases on this server use its default encoding and collation']);
            }

            return;
        }
        $this->validateCharset($db, $admin, $charset, $collation);
    }

    /** @return array{string, string} the charset and collation, both present and offered by the server */
    private function validateCollation(Connection $db, DatabaseAdmin $admin, ?string $charset, ?string $collation): array
    {
        if (! $admin->supportsCollation()) {
            throw ValidationException::withMessages(['collation' => 'This server can\'t change a database\'s collation']);
        }
        if ($charset === null || $collation === null) {
            throw ValidationException::withMessages(array_filter([
                'charset' => $charset === null ? 'Choose a character set' : null,
                'collation' => $collation === null ? 'Choose a collation' : null,
            ]));
        }
        $this->validateCharset($db, $admin, $charset, $collation);

        return [$charset, $collation];
    }

    private function validateCharset(Connection $db, DatabaseAdmin $admin, ?string $charset, ?string $collation): void
    {
        if ($charset === null && $collation === null) {
            return;
        }
        $charsets = [];
        foreach ($admin->charsets($db) as $info) {
            $charsets[$info->name] = $info->collations;
        }

        if ($charset !== null && ! array_key_exists($charset, $charsets)) {
            throw ValidationException::withMessages(['charset' => 'Choose a character set the server offers']);
        }
        if ($collation === null) {
            return;
        }
        $allowed = $charset !== null ? $charsets[$charset] : array_merge([], ...array_values($charsets));
        if (! in_array($collation, $allowed, true)) {
            throw ValidationException::withMessages(['collation' => $charset !== null
                ? "Choose a collation of {$charset}"
                : 'Choose a collation the server offers']);
        }
    }

    private static function sessionsConnected(int $sessions, string $name): string
    {
        return $sessions.' other '.($sessions === 1 ? 'session is' : 'sessions are')." connected to {$name}";
    }

    private static function since(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
