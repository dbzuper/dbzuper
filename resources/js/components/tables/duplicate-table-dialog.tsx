import { useEffect, useState } from 'react';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { tablesApi } from '@/lib/tables-api';
import type { TableDialogProps } from './rename-table-dialog';
import { NameField, TableDialogFrame } from './table-dialog-frame';
import { useTablePreview } from './use-table-preview';

/** `{table}_copy`, or `_copy2`, `_copy3`... when that name is taken (case-insensitively). */
export function copyName(table: string, taken: ReadonlySet<string>): string {
    const lower = new Set([...taken].map((n) => n.toLowerCase()));
    let name = `${table}_copy`;
    for (let n = 2; lower.has(name.toLowerCase()); n++)
        name = `${table}_copy${n}`;
    return name;
}

/** Copy a table's structure, and by default its rows, under a new name. */
export function DuplicateTableDialog({
    connection,
    table,
    existing,
    onClose,
    onDone,
}: TableDialogProps & { existing: ReadonlySet<string> }) {
    const [newName, setNewName] = useState(() => copyName(table, existing));
    const [rows, setRows] = useState(true);
    const [notCopied, setNotCopied] = useState<string[]>([]);
    const state = useTablePreview(connection.ref, {
        action: 'duplicate',
        table,
        new_name: newName,
        rows,
    });

    useEffect(() => {
        let live = true;
        tablesApi
            .options(connection.ref, table)
            .then((o) => {
                if (live) setNotCopied(o.not_copied);
            })
            .catch(() => undefined);
        return () => {
            live = false;
        };
    }, [connection.ref, table]);

    return (
        <TableDialogFrame
            title={`Duplicate ${table}`}
            description="Creates a copy of this table under a new name."
            state={state}
            confirmLabel="Duplicate"
            busyLabel="Duplicating…"
            failure="Couldn't duplicate the table."
            run={() =>
                tablesApi.duplicate(connection.ref, {
                    table,
                    new_name: newName,
                    rows,
                })
            }
            onClose={onClose}
            onDone={onDone}
        >
            <NameField label="New name" value={newName} onChange={setNewName} />
            <div className="flex items-center gap-2">
                <Checkbox
                    id="duplicate-rows"
                    checked={rows}
                    onCheckedChange={(v) => setRows(v === true)}
                />
                <Label htmlFor="duplicate-rows">Copy rows</Label>
            </div>
            {notCopied.length > 0 && (
                <p className="text-xs text-muted-foreground">
                    Not copied: {notCopied.join(', ')}
                </p>
            )}
        </TableDialogFrame>
    );
}
