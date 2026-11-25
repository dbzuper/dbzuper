import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { actionMessage, databasesApi } from '@/lib/databases-api';
import type { DatabaseOptions } from '@/lib/databases-api';
import type { ConnectionSummary } from '@/types/connection';
import { CollationFields } from './collation-fields';
import { PreviewPanel } from './sql-preview';
import { useDatabasePreview } from './use-database-preview';

type Props = {
    connection: ConnectionSummary;
    database: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** The collation was changed. */
    onChanged: () => void;
};

/** Change a MySQL or MariaDB database's default character set and collation. */
export function CollationDialog(props: Props) {
    return props.open ? <CollationForm {...props} /> : null;
}

function CollationForm({
    connection,
    database,
    onOpenChange,
    onChanged,
}: Props) {
    const [options, setOptions] = useState<DatabaseOptions | null>(null);
    const [optionsError, setOptionsError] = useState<string | null>(null);
    const [charset, setCharset] = useState('');
    const [collation, setCollation] = useState('');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        let stopped = false;
        databasesApi
            .options(connection.id, database)
            .then((o) => {
                if (stopped) return;
                setOptions(o);
                const start = o.current ?? o.defaults;
                setCharset(start?.charset ?? o.charsets[0]?.name ?? '');
                setCollation(
                    start?.collation ?? o.charsets[0]?.default_collation ?? '',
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
    }, [connection.id, database]);

    const {
        preview,
        error: previewError,
        pending,
        ready,
    } = useDatabasePreview(
        connection.id,
        options !== null && charset !== '' && collation !== ''
            ? { action: 'collation', name: database, charset, collation }
            : null,
    );

    const submit = () => {
        if (!ready || saving) return;
        setSaving(true);
        setError(null);
        databasesApi
            .collation(connection.id, database, charset, collation)
            .then(() => {
                onOpenChange(false);
                onChanged();
            })
            .catch((e: unknown) => {
                setError(actionMessage(e, "Couldn't change the collation."));
                setSaving(false);
            });
    };

    return (
        <Dialog open onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle className="text-base">
                        Change collation of {database}
                    </DialogTitle>
                    <DialogDescription>
                        Existing tables keep their collation.
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="grid gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    {options !== null && (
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
                        <p className="text-xs text-destructive">
                            {optionsError}
                        </p>
                    )}
                    <PreviewPanel
                        preview={preview}
                        error={previewError}
                        pending={pending}
                    />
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
                        <Button type="submit" disabled={!ready || saving}>
                            {saving ? 'Changing…' : 'Change collation'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
