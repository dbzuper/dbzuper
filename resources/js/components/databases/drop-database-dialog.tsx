import { TriangleAlert } from 'lucide-react';
import { useId, useState } from 'react';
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
    const {
        preview,
        error: previewError,
        pending,
    } = useDatabasePreview(connection.id, { action: 'drop', name: database });

    const blocked = (preview?.blockers.length ?? 0) > 0;
    const canDrop = confirm === database && !blocked && !dropping;

    const submit = () => {
        if (!canDrop) return;
        setDropping(true);
        setError(null);
        databasesApi
            .drop(connection.id, database, confirm)
            .then(() => {
                onOpenChange(false);
                onChanged();
            })
            .catch((e: unknown) => {
                setError(actionMessage(e, "Couldn't drop the database."));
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
                    {error && (
                        <p
                            role="alert"
                            className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm whitespace-pre-wrap text-destructive"
                        >
                            {error}
                        </p>
                    )}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={!canDrop}
                        >
                            {dropping ? 'Dropping…' : 'Drop database'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
