import { TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    actionMessage,
    databasesApi,
    definitionsLabel,
} from '@/lib/databases-api';
import type { RenameProblem } from '@/lib/databases-api';
import { DatabaseContentsList } from './database-contents';
import { SqlPreview } from './sql-preview';

/** `step` is the last step that completed. */
function completedSteps(step: number | null): string {
    if (step === null || step < 1) return 'No step had completed';
    return step === 1 ? 'Completed step 1' : `Completed steps 1–${step}`;
}

/** The undo step that failed, as the runner wrote it into the error ("undo of step K (label) failed"). */
function failedUndo(error: string | null): string | null {
    const match = error?.match(/undo of step (\d+) \((.*?)\) failed/);
    return match ? `step ${match[1]} (${match[2]})` : null;
}

/** Renames that stopped half way, with what to recreate by hand; each stays until dismissed. */
export function InterruptedRenames({
    connectionId,
    renames,
    onChanged,
}: {
    connectionId: number;
    renames: RenameProblem[];
    onChanged: () => void;
}) {
    if (renames.length === 0) return null;
    return (
        <div
            className="grid gap-3"
            role="region"
            aria-label="Interrupted renames"
        >
            {renames.map((r) => (
                <Problem
                    key={r.id}
                    rename={r}
                    connectionId={connectionId}
                    onChanged={onChanged}
                />
            ))}
        </div>
    );
}

function Problem({
    rename: r,
    connectionId,
    onChanged,
}: {
    rename: RenameProblem;
    connectionId: number;
    onChanged: () => void;
}) {
    const [dismissing, setDismissing] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const dismiss = () => {
        setDismissing(true);
        setError(null);
        databasesApi
            .dismissRename(connectionId, r.id)
            .then(onChanged)
            .catch((e: unknown) => {
                setError(actionMessage(e, "Couldn't dismiss this."));
                setDismissing(false);
            });
    };

    return (
        <div className="grid gap-2 rounded-[14px] border border-warning/40 bg-warning/10 p-4 text-sm">
            <div className="flex items-start gap-2">
                <TriangleAlert
                    className="mt-0.5 size-4 shrink-0 text-warning"
                    aria-hidden
                />
                <div className="grid min-w-0 flex-1 gap-1">
                    <p className="font-medium">
                        Renaming{' '}
                        <span className="font-mono">
                            {r.old_name} → {r.new_name}
                        </span>{' '}
                        did not finish
                    </p>
                    <p className="text-muted-foreground">
                        {r.status === 'undo_failed'
                            ? `The undo of ${failedUndo(r.error) ?? 'a step'} failed`
                            : `It was interrupted. ${completedSteps(r.step)}`}
                        .
                    </p>
                    {r.error && (
                        <p className="font-mono text-xs break-words whitespace-pre-wrap">
                            {r.error}
                        </p>
                    )}
                </div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={dismissing}
                    onClick={dismiss}
                >
                    Dismiss
                </Button>
            </div>
            <DatabaseContentsList contents={r.contents} />
            {r.definitions_sql && (
                <SqlPreview
                    sql={r.definitions_sql}
                    label={definitionsLabel(r.definitions_database)}
                />
            )}
            {error && (
                <p role="alert" className="text-xs text-destructive">
                    {error}
                </p>
            )}
        </div>
    );
}
