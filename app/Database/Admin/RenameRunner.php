<?php

namespace App\Database\Admin;

use App\Enums\DatabaseRenameStatus;
use App\Models\DatabaseRename;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Throwable;

/** Executes a rename plan step by step, journalling progress and reversing completed steps on failure. */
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
                foreach ($step->sql as $sql) {
                    $db->statement($sql);
                }
            } catch (Throwable $e) {
                $message = $this->message($e);
                $undone = $this->undo($db, $step, $completed);
                $record->forceFill([
                    'status' => $undone ? DatabaseRenameStatus::Failed : DatabaseRenameStatus::UndoFailed,
                    'error' => "Step {$number} ({$step->label}): {$message}",
                ])->save();

                throw new RenameFailed($number, $step->label, $message, $undone);
            }

            $completed[] = $step;
            $record->forceFill(['step' => $number])->save();
            $record->touch();
        }

        $record->forceFill(['status' => DatabaseRenameStatus::Done])->save();
    }

    /**
     * @param  list<RenameStep>  $completed
     */
    private function undo(Connection $db, RenameStep $failing, array $completed): bool
    {
        // The failing step may have half-applied; reverse it best effort.
        foreach ($failing->undo as $sql) {
            try {
                $db->statement($sql);
            } catch (Throwable) {
            }
        }

        foreach (array_reverse($completed) as $step) {
            try {
                foreach ($step->undo as $sql) {
                    $db->statement($sql);
                }
            } catch (Throwable) {
                return false;
            }
        }

        return true;
    }

    private function message(Throwable $e): string
    {
        return $e instanceof QueryException && $e->getPrevious() !== null
            ? $e->getPrevious()->getMessage()
            : $e->getMessage();
    }
}
