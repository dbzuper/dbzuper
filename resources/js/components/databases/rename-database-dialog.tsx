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
import { Label } from '@/components/ui/label';
import {
    actionMessage,
    databasesApi,
    definitionsLabel,
    renameFailureFrom,
} from '@/lib/databases-api';
import type { DatabasePreview, RenameFailure } from '@/lib/databases-api';
import type { ConnectionSummary } from '@/types/connection';
import { ActionError, ConfirmReason, previewReason } from './action-ui';
import { DatabaseContentsList } from './database-contents';
import { PreviewPanel, SqlPreview } from './sql-preview';
import { useDatabasePreview } from './use-database-preview';

type Props = {
    connection: ConnectionSummary;
    database: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** The list needs reloading: the database was renamed, or a rename failed and left something behind. */
    onChanged: () => void;
};

const KINDS = [
    ['tables', 'table'],
    ['views', 'view'],
    ['triggers', 'trigger'],
    ['procedures', 'procedure'],
    ['functions', 'function'],
    ['events', 'event'],
] as const;

/** Rename a database. Lists what moves, any blockers and warnings, and the steps the server will run. */
export function RenameDatabaseDialog(props: Props) {
    return props.open ? <RenameForm {...props} /> : null;
}

function inventoryLines(inventory: NonNullable<DatabasePreview['inventory']>) {
    return KINDS.filter(([key]) => inventory[key] > 0).map(
        ([key, word]) =>
            `${inventory[key]} ${word}${inventory[key] === 1 ? '' : 's'}`,
    );
}

function RenameForm({ connection, database, onOpenChange, onChanged }: Props) {
    const [newName, setNewName] = useState('');
    const [renaming, setRenaming] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [failure, setFailure] = useState<RenameFailure | null>(null);
    const nameId = useId();
    const reasonId = useId();
    const inFlight = useRef(false);

    const trimmed = newName.trim();
    const {
        preview,
        error: previewError,
        pending,
        ready,
    } = useDatabasePreview(
        connection.id,
        trimmed === ''
            ? null
            : { action: 'rename', name: database, new_name: trimmed },
    );

    const submit = () => {
        if (!ready || inFlight.current) return;
        inFlight.current = true;
        setRenaming(true);
        setError(null);
        setFailure(null);
        databasesApi
            .rename(connection.id, database, trimmed)
            .then((result) => {
                if (result.warning) toast.warning(result.warning);
                onOpenChange(false);
                onChanged();
            })
            .catch((e: unknown) => {
                const failed = renameFailureFrom(e);
                if (failed) {
                    setFailure(failed);
                    // A rename that could not be undone shows up in the list's banner.
                    if (!failed.undone) onChanged();
                } else
                    setError(actionMessage(e, "Couldn't rename the database."));
                inFlight.current = false;
                setRenaming(false);
            });
    };

    const lines = preview?.inventory ? inventoryLines(preview.inventory) : [];

    return (
        <Dialog open onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle className="text-base">
                        Rename {database}
                    </DialogTitle>
                    <DialogDescription className="sr-only">
                        Gives this database a new name.
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="grid gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    <div className="grid gap-1.5">
                        <Label htmlFor={nameId}>New name</Label>
                        <Input
                            id={nameId}
                            value={newName}
                            onChange={(e) => {
                                setNewName(e.target.value);
                                setFailure(null);
                                setError(null);
                            }}
                            autoFocus
                            autoComplete="off"
                            autoCapitalize="off"
                            autoCorrect="off"
                            spellCheck={false}
                            className="font-mono"
                        />
                    </div>
                    {lines.length > 0 && (
                        <div className="grid gap-1 text-sm">
                            <span className="text-xs font-medium text-muted-foreground">
                                What moves
                            </span>
                            <ul className="flex flex-wrap gap-x-4 gap-y-1">
                                {lines.map((line) => (
                                    <li key={line} className="tabular-nums">
                                        {line}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                    {preview?.steps && preview.steps.length > 1 && (
                        <ol className="grid list-decimal gap-0.5 pl-5 text-sm text-muted-foreground">
                            {preview.steps.map((s) => (
                                <li key={s.label}>{s.label}</li>
                            ))}
                        </ol>
                    )}
                    <PreviewPanel
                        preview={preview}
                        error={previewError}
                        pending={pending}
                    />
                    {failure && <FailureNote failure={failure} />}
                    {error && <ActionError>{error}</ActionError>}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                        >
                            Cancel
                        </Button>
                        <ConfirmReason
                            id={reasonId}
                            text={
                                previewReason(
                                    previewError,
                                    preview?.blockers,
                                ) || (trimmed === '' ? 'Enter a new name' : '')
                            }
                        />
                        <Button
                            type="submit"
                            disabled={!ready || renaming}
                            aria-describedby={reasonId}
                        >
                            {renaming ? 'Renaming…' : 'Rename'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function FailureNote({ failure }: { failure: RenameFailure }) {
    return (
        <div
            role="alert"
            className="grid gap-2 rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm"
        >
            <p className="font-medium text-destructive">
                Step {failure.step} ({failure.label}) failed.
            </p>
            <p className="text-xs break-words whitespace-pre-wrap">
                {failure.failure}
            </p>
            <p className="font-medium">
                {failure.undone ? 'Undone' : 'Not undone'}
            </p>
            {!failure.undone && failure.undo_failure && (
                <p className="text-xs break-words whitespace-pre-wrap">
                    {failure.undo_failed_step !== null &&
                        `Undo stopped at step ${failure.undo_failed_step}: `}
                    {failure.undo_failure}
                </p>
            )}
            {!failure.undone && (
                <DatabaseContentsList contents={failure.contents} />
            )}
            {failure.definitions_sql && (
                <SqlPreview
                    sql={failure.definitions_sql}
                    label={definitionsLabel(failure.definitions_database)}
                />
            )}
        </div>
    );
}
