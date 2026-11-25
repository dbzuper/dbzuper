<?php

namespace App\Database\Admin;

use App\Database\Errors\DbErrorMapper;
use App\Database\Exceptions\DatabaseOperationFailed;
use App\Database\Query\HistoryRecorder;
use App\Models\SavedConnection;
use Closure;
use Illuminate\Database\Connection;
use Throwable;

/**
 * Runs an admin action's statements and leaves one history entry for it: the statements that ran, and on failure the
 * database's error, which is then rethrown mapped as a DatabaseOperationFailed.
 */
class AdminStatements
{
    public function __construct(
        private readonly DbErrorMapper $errors,
        private readonly HistoryRecorder $history,
    ) {}

    /**
     * @param  list<string>  $sql
     * @param  (Closure(Closure(string): void): void)|null  $script  runs the statements itself through the given
     *                                                               runner (e.g. inside a transaction, or with an undo
     *                                                               on failure); by default each of $sql in order
     *
     * @throws DatabaseOperationFailed
     */
    public function run(Connection $db, SavedConnection $scoped, string $summary, array $sql, ?Closure $script = null): void
    {
        $started = hrtime(true);
        $ran = [];
        $exec = function (string $statement) use ($db, &$ran): void {
            $ran[] = $statement;
            $db->statement($statement);
        };

        try {
            if ($script !== null) {
                $script($exec);
            } else {
                foreach ($sql as $statement) {
                    $exec($statement);
                }
            }
        } catch (Throwable $e) {
            $error = $this->errors->map($e);
            $this->history->recordAdmin($scoped, $summary, $ran, $error->message, self::since($started));

            throw new DatabaseOperationFailed($error);
        }

        $this->history->recordAdmin($scoped, $summary, $script === null ? $sql : $ran, null, self::since($started));
    }

    private static function since(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
