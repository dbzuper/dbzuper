import { useEffect, useState } from 'react';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { tablesApi } from '@/lib/tables-api';
import type { TableDialogProps } from './rename-table-dialog';
import {
    TableDialogFrame,
    TypedConfirm,
    typeNameReason,
} from './table-dialog-frame';
import { useTablePreview } from './use-table-preview';

/** Delete every row of a table after typing its name; PostgreSQL can also reset the ID counters, the other engines always do. */
export function EmptyTableDialog({
    connection,
    table,
    onClose,
    onDone,
}: TableDialogProps) {
    const pg = connection.driver === 'pgsql';
    const [confirm, setConfirm] = useState('');
    const [reset, setReset] = useState(true);
    const [estimate, setEstimate] = useState<number | null>(null);
    const state = useTablePreview(connection.ref, {
        action: 'empty',
        table,
        ...(pg ? { restart_identity: reset } : {}),
    });

    useEffect(() => {
        let live = true;
        tablesApi
            .options(connection.ref, table)
            .then((o) => {
                if (live) setEstimate(o.row_estimate);
            })
            .catch(() => undefined);
        return () => {
            live = false;
        };
    }, [connection.ref, table]);

    return (
        <TableDialogFrame
            title={`Empty ${table}`}
            description="Permanently deletes every row of this table."
            state={state}
            blockedReason={typeNameReason(confirm, table)}
            confirmLabel="Empty table"
            busyLabel="Emptying…"
            destructive
            failure="Couldn't empty the table."
            run={() =>
                tablesApi.empty(connection.ref, {
                    table,
                    confirm,
                    restart_identity: pg ? reset : true,
                })
            }
            onClose={onClose}
            onDone={onDone}
        >
            {pg && (
                <div className="flex items-center gap-2">
                    <Checkbox
                        id="empty-reset"
                        checked={reset}
                        onCheckedChange={(v) => setReset(v === true)}
                    />
                    <Label htmlFor="empty-reset">Reset ID counters</Label>
                </div>
            )}
            {!pg && (
                <p className="text-xs text-muted-foreground">
                    The ID counter restarts from 1.
                </p>
            )}
            <TypedConfirm
                table={table}
                message={
                    estimate === null
                        ? `This permanently deletes every row of ${table}.`
                        : `This permanently deletes every row of ${table} (about ${estimate.toLocaleString('en')} rows).`
                }
                value={confirm}
                onChange={setConfirm}
            />
        </TableDialogFrame>
    );
}
