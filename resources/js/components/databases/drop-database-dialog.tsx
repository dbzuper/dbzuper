import { TriangleAlert } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { actionMessage, databasesApi } from '@/lib/databases-api';
import type { ConnectionSummary } from '@/types/connection';
import { ActionError, ConfirmReason, previewReason } from './action-ui';
import { PreviewPanel } from './sql-preview';
import { useDatabasePreview } from './use-database-preview';

type Props = {
    connection: ConnectionSummary;
    database: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** The database was dropped. */
    onChanged: () => void;
};

/** Drop a database after typing its name (compared exactly, with no trimming). */
export function DropDatabaseDialog(props: Props) {
    return props.open ? <DropForm {...props} /> : null;
}

function DropForm({ connection, database, onOpenChange, onChanged }: Props) {
    const [confirm, setConfirm] = useState('');
    const [dropping, setDropping] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const confirmId = useId();
    const reasonId = useId();
    const inFlight = useRef(false);
    const {
        preview,
        error: previewError,
        pending,
        ready,
    } = useDatabasePreview(connection.id, { action: 'drop', name: database });

    const canDrop = confirm === database && ready && !dropping;
    const reason =
        previewReason(previewError, preview?.blockers) ||
        (pending ? 'Waiting for the preview' : '') ||
        (confirm !== database ? 'Type the database name to confirm' : '');

    const submit = () => {
        if (!canDrop || inFlight.current) return;
        inFlight.current = true;
        setDropping(true);
        setError(null);
        databasesApi
            .drop(connection.id, database, confirm)
            .then((result) => {
                if (result.warning) toast.warning(result.warning);
                onOpenChange(false);
                onChanged();
            })
            .catch((e: unknown) => {
                setError(actionMessage(e, "Couldn't drop the database."));
                inFlight.current = false;
                setDropping(false);
            });
    };

    return (
        <Dialog open onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle className="text-base">
                        Drop {database}
                    </DialogTitle>
                    <DialogDescription className="sr-only">
                        Permanently deletes this database and everything in it.
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="grid gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    <PreviewPanel
                        preview={preview}
                        error={previewError}
                        pending={pending}
                    />
                    <div className="grid gap-2 rounded-md border border-warning/40 bg-warning/10 px-3 py-2.5 text-sm">
                        <div className="flex items-start gap-2">
                            <TriangleAlert
                                className="mt-0.5 size-4 shrink-0 text-warning"
                                aria-hidden
                            />
                            <p>
                                This permanently deletes {database} and all of
                                its data.
                            </p>
                        </div>
                        <label
                            htmlFor={confirmId}
                            className="text-sm text-muted-foreground"
                        >
                            Type{' '}
                            <span className="font-mono text-foreground">
                                {database}
                            </span>{' '}
                            to confirm
                        </label>
                        <Input
                            id={confirmId}
                            value={confirm}
                            onChange={(e) => setConfirm(e.target.value)}
                            autoFocus
                            autoComplete="off"
                            autoCapitalize="off"
                            autoCorrect="off"
                            spellCheck={false}
                            className="h-8 bg-background font-mono"
                        />
                    </div>
                    {error && <ActionError>{error}</ActionError>}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                        >
                            Cancel
                        </Button>
                        <ConfirmReason id={reasonId} text={reason} />
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={!canDrop}
                            aria-describedby={reasonId}
                        >
                            {dropping ? 'Dropping…' : 'Drop database'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
