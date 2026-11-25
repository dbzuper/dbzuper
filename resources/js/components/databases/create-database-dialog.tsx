import { useEffect, useId, useRef, useState } from 'react';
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
import { actionMessage, databasesApi } from '@/lib/databases-api';
import type { DatabaseOptions } from '@/lib/databases-api';
import type { ConnectionSummary } from '@/types/connection';
import {
    ActionError,
    ConfirmReason,
    OptionsError,
    previewReason,
} from './action-ui';
import { CollationFields } from './collation-fields';
import { PreviewPanel } from './sql-preview';
import { useDatabasePreview } from './use-database-preview';

type Props = {
    connection: ConnectionSummary;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** The database was created; the page opens it. */
    onCreated: (name: string) => void;
};

/** Create a database, with the server's SQL preview. Pickers appear only on servers that have charsets. */
export function CreateDatabaseDialog(props: Props) {
    // Mounted only while open, so every opening starts from an empty form.
    return props.open ? <CreateForm {...props} /> : null;
}

function CreateForm({ connection, onOpenChange, onCreated }: Props) {
    const [options, setOptions] = useState<DatabaseOptions | null>(null);
    const [optionsError, setOptionsError] = useState<string | null>(null);
    const [name, setName] = useState('');
    const [charset, setCharset] = useState('');
    const [collation, setCollation] = useState('');
    const [creating, setCreating] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const nameId = useId();
    const reasonId = useId();
    const inFlight = useRef(false);
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        let stopped = false;
        databasesApi
            .options(connection.id)
            .then((o) => {
                if (stopped) return;
                setOptions(o);
                const first = o.charsets[0];
                setCharset(o.defaults?.charset ?? first?.name ?? '');
                setCollation(
                    o.defaults?.collation ?? first?.default_collation ?? '',
                );
            })
            .catch(
                (e: unknown) =>
                    !stopped &&
                    setOptionsError(
                        actionMessage(e, "Couldn't read the server's options."),
                    ),
            );
        return () => {
            stopped = true;
        };
    }, [connection.id, attempt]);

    const trimmed = name.trim();
    const pickers = options !== null && options.charsets.length > 0;
    const fields = pickers ? { charset, collation } : {};
    const {
        preview,
        error: previewError,
        pending,
        ready,
    } = useDatabasePreview(
        connection.id,
        (options !== null || optionsError !== null) && trimmed !== ''
            ? { action: 'create', name: trimmed, ...fields }
            : null,
    );

    const submit = () => {
        if (!ready || inFlight.current) return;
        inFlight.current = true;
        setCreating(true);
        setError(null);
        databasesApi
            .create(connection.id, { name: trimmed, ...fields })
            .then((created) => {
                onOpenChange(false);
                onCreated(created.name);
            })
            .catch((e: unknown) => {
                setError(actionMessage(e, "Couldn't create the database."));
                inFlight.current = false;
                setCreating(false);
            });
    };

    return (
        <Dialog open onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle className="text-base">
                        New database
                    </DialogTitle>
                    <DialogDescription className="sr-only">
                        Creates a database on {connection.name}.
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
                        <Label htmlFor={nameId}>Name</Label>
                        <Input
                            id={nameId}
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                            autoFocus
                            autoComplete="off"
                            autoCapitalize="off"
                            autoCorrect="off"
                            spellCheck={false}
                            className="font-mono"
                        />
                    </div>
                    {pickers && (
                        <CollationFields
                            charsets={options.charsets}
                            charset={charset}
                            collation={collation}
                            onChange={(c, k) => {
                                setCharset(c);
                                setCollation(k);
                            }}
                        />
                    )}
                    {optionsError && (
                        <OptionsError
                            message={optionsError}
                            onRetry={() => {
                                setOptionsError(null);
                                setAttempt((n) => n + 1);
                            }}
                        />
                    )}
                    <PreviewPanel
                        preview={preview}
                        error={previewError}
                        pending={pending}
                    />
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
                                ) || (trimmed === '' ? 'Enter a name' : '')
                            }
                        />
                        <Button
                            type="submit"
                            disabled={!ready || creating}
                            aria-describedby={reasonId}
                        >
                            {creating ? 'Creating…' : 'Create'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
