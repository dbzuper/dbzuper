import { useState } from 'react';
import { tablesApi } from '@/lib/tables-api';
import type { TableActionResult } from '@/lib/tables-api';
import type { ConnectionSummary } from '@/types/connection';
import { NameField, TableDialogFrame } from './table-dialog-frame';
import { useTablePreview } from './use-table-preview';

export type TableDialogProps = {
    connection: ConnectionSummary;
    table: string;
    onClose: () => void;
    onDone: (result: TableActionResult) => void;
};

/** Rename a table or view (the name is sent exactly as typed). */
export function RenameTableDialog({
    connection,
    table,
    onClose,
    onDone,
}: TableDialogProps) {
    const [newName, setNewName] = useState(table);
    const changed = newName !== table;
    const state = useTablePreview(
        connection.ref,
        changed ? { action: 'rename', table, new_name: newName } : null,
    );
    return (
        <TableDialogFrame
            title={`Rename ${table}`}
            description="Gives this table a new name."
            state={state}
            blockedReason={changed ? '' : 'Enter a different name'}
            confirmLabel="Rename"
            busyLabel="Renaming…"
            failure="Couldn't rename the table."
            run={() =>
                tablesApi.rename(connection.ref, {
                    table,
                    new_name: newName,
                })
            }
            onClose={onClose}
            onDone={onDone}
        >
            <NameField label="New name" value={newName} onChange={setNewName} />
        </TableDialogFrame>
    );
}
