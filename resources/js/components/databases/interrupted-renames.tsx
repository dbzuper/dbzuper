import { TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { actionMessage, databasesApi } from '@/lib/databases-api';
import type { RenameProblem } from '@/lib/databases-api';
import { SqlPreview } from './sql-preview';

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
                            ? 'The undo failed'
                            : 'It was interrupted'}
                        {r.step !== null && ` (stopped at step ${r.step})`}.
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
            {r.definitions_sql && (
                <SqlPreview
                    sql={r.definitions_sql}
                    label="Definitions to recreate"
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
