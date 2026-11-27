import { useState } from 'react';
import { tablesApi } from '@/lib/tables-api';
import type { TableAdminKind } from '@/lib/tables-api';
import type { TableDialogProps } from './rename-table-dialog';
import {
    TableDialogFrame,
    TypedConfirm,
    typeNameReason,
} from './table-dialog-frame';
import { useTablePreview } from './use-table-preview';

/** Drop a table or view after typing its name. */
export function DropTableDialog({
    connection,
    table,
    kind,
    onClose,
    onDone,
}: TableDialogProps & { kind: TableAdminKind }) {
    const [confirm, setConfirm] = useState('');
    const state = useTablePreview(connection.ref, { action: 'drop', table });
    return (
        <TableDialogFrame
            title={`Drop ${table}`}
            description={`Permanently deletes this ${kind}.`}
            state={state}
            blockedReason={typeNameReason(confirm, table)}
            confirmLabel={`Drop ${kind}`}
            busyLabel="Dropping…"
            destructive
            failure={`Couldn't drop the ${kind}.`}
            run={() => tablesApi.drop(connection.ref, { table, confirm })}
            onClose={onClose}
            onDone={onDone}
        >
            <TypedConfirm
                table={table}
                message={
                    kind === 'view'
                        ? `This permanently deletes the view ${table}.`
                        : `This permanently deletes ${table} and all of its data.`
                }
                value={confirm}
                onChange={setConfirm}
            />
        </TableDialogFrame>
    );
}
