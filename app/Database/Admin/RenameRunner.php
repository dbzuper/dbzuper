<?php

namespace App\Database\Admin;

use App\Enums\DatabaseRenameStatus;
use App\Models\DatabaseRename;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * Executes a rename plan step by step, journalling progress and reversing completed steps on failure.
 *
 * The journal is advisory while the request lives: a failed write to it is reported and the run carries on, so
 * neither the database work nor the decision to undo ever depends on DBZuper's own database.
 */
class RenameRunner
{
    /**
     * @throws RenameFailed
     */
    public function run(Connection $db, RenamePlan $plan, DatabaseRename $record): void
    {
        $completed = [];

        foreach ($plan->steps as $index => $step) {
            $number = $index + 1;
            try {
                if ($step->check !== null) {
                    ($step->check)($db);
                }
                foreach ($step->sql as $sql) {
                    $db->statement($sql);
                }
            } catch (Throwable $e) {
                $message = $this->message($e);
                $undoFailure = $this->undo($db, $completed);
                $error = "Step {$number} ({$step->label}): {$message}";
                if ($undoFailure !== null) {
                    ['step' => $k, 'label' => $label, 'message' => $undoMessage] = $undoFailure;
                    $error .= "; undo of step {$k} ({$label}) failed: {$undoMessage}; ".match (true) {
                        $k === $number - 1 => 'no steps were undone',
                        $k === $number - 2 => 'step '.($k + 1).' was undone',
                        default => 'steps '.($k + 1).'..'.($number - 1).' were undone',
                    };
                }
                $this->journal($record, [
                    'status' => $undoFailure === null ? DatabaseRenameStatus::Failed : DatabaseRenameStatus::UndoFailed,
                    'error' => $error,
                ]);

                throw new RenameFailed($number, $step->label, $message, $undoFailure === null, $undoFailure['step'] ?? null, $undoFailure['message'] ?? null);
            }

            $completed[$number] = $step;
            $this->journal($record, ['step' => $number]);
        }

        $this->journal($record, ['status' => DatabaseRenameStatus::Done]);
    }

    /**
     * Records progress; a failure to write is reported, never thrown. The attributes stay set on $record either way.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function journal(DatabaseRename $record, array $attributes): void
    {
        $record->forceFill($attributes);
        try {
            $record->save();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Reverses only the completed steps (a failing step's undo assumes it finished), newest first.
     *
     * @param  array<int, RenameStep>  $completed  keyed by step number
     * @return array{step: int, label: string, message: string}|null the undo that failed, or null when all were undone
     */
    private function undo(Connection $db, array $completed): ?array
    {
        foreach (array_reverse($completed, true) as $number => $step) {
            try {
                if ($step->undoCheck !== null) {
                    ($step->undoCheck)($db);
                }
                foreach ($step->undo as $sql) {
                    $db->statement($sql);
                }
            } catch (Throwable $e) {
                return ['step' => $number, 'label' => $step->label, 'message' => $this->message($e)];
            }
        }

        return null;
    }

    private function message(Throwable $e): string
    {
        return $e instanceof QueryException && $e->getPrevious() !== null
            ? $e->getPrevious()->getMessage()
            : $e->getMessage();
    }
}
