<?php

namespace App\Database\Admin;

use App\Enums\TransferDirection;
use App\Enums\TransferStatus;
use App\Models\DatabaseRename;
use App\Models\SavedConnection;
use App\Models\Transfer;
use App\Transfers\TransferStorage;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The check every database and table action goes through: nothing runs against a database while a rename of it is
 * running or a backup or restore of it is active.
 */
class AdminGuard
{
    public const RENAME_RUNNING = 'A rename of this database is running';

    public const BACKUP_RUNNING = 'A backup of this database is already running';

    public const RESTORE_RUNNING = 'A restore of this database is already running';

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
    public function lock(SavedConnection $server, array $databases, Closure $then): mixed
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
    public function busy(SavedConnection $server, array $databases, bool $lock = false): array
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
}
