import { useMemo } from 'react';
import { useBrowse } from '@/browse/browse-store';
import { usePins } from '@/browse/pins-store';
import { openTableTab } from '@/browse/table-actions';
import { useTableReload } from '@/browse/table-reload';
import type { TableActionResult, TableAdminAction } from '@/lib/tables-api';
import type { ConnectionSummary } from '@/types/connection';
import type { SchemaSnapshot } from '@/types/schema';
import { DropTableDialog } from './drop-table-dialog';
import { DuplicateTableDialog } from './duplicate-table-dialog';
import { EmptyTableDialog } from './empty-table-dialog';
import { RenameTableDialog } from './rename-table-dialog';
import { TablePropertiesDialog } from './table-properties-dialog';

/** The table action being shown: which one, on which table. */
export type TableAdminRequest = { action: TableAdminAction; table: string };

/** Closes the open tabs of a dropped table (and its records tab), through the store so close guards apply. */
function closeTabsOf(ref: string, table: string): void {
    const browse = useBrowse.getState();
    for (const t of browse.get(ref).tabs)
        if (t.kind === 'table' && t.table === table) browse.closeTab(ref, t.id);
        else if (
            t.kind === 'records' &&
            t.title.startsWith(`Records · ${table} #`)
        )
            browse.closeRecords(ref);
}

type Props = {
    connection: ConnectionSummary;
    snapshot: SchemaSnapshot;
    /** The dialog to show; null shows none. */
    request: TableAdminRequest | null;
    onClose: () => void;
    /** Reloads the schema (and reconciles tabs); resolves once the new snapshot is in. */
    onRefresh: () => Promise<void>;
};

/**
 * Hosts the table action dialogs. A dialog that succeeds closes itself, then this applies the result: rename moves
 * the open tabs, then every action refreshes the schema and does its own follow-up (pins, opening the copy,
 * reloading an emptied table's tabs).
 */
export function TableAdminDialogs({
    connection,
    snapshot,
    request,
    onClose,
    onRefresh,
}: Props) {
    const ref = connection.ref;
    const existing = useMemo(
        () => new Set(snapshot.tables.map((t) => t.name)),
        [snapshot],
    );
    if (!request) return null;
    const { action, table } = request;
    const kind = snapshot.tables.find((t) => t.name === table)?.kind ?? 'table';

    const done = (result: TableActionResult) => {
        if (action === 'rename' && result.table)
            useBrowse.getState().renameTable(ref, table, result.table);
        const follow = () => {
            if (action === 'rename' || action === 'drop')
                void usePins.getState().load(ref);
            if (action === 'drop') closeTabsOf(ref, table);
            if (action === 'duplicate' && result.table)
                openTableTab(ref, result.table, { mode: 'permanent' });
            if (action === 'empty') useTableReload.getState().bump(ref, table);
        };
        // A failed refresh reports itself in the workspace page; nothing more to do here.
        void onRefresh()
            .then(follow)
            .catch(() => undefined);
    };
    const common = { connection, table, onClose, onDone: done };

    switch (action) {
        case 'rename':
            return <RenameTableDialog key={table} {...common} />;
        case 'duplicate':
            return (
                <DuplicateTableDialog
                    key={table}
                    {...common}
                    existing={existing}
                />
            );
        case 'empty':
            return <EmptyTableDialog key={table} {...common} />;
        case 'drop':
            return <DropTableDialog key={table} {...common} kind={kind} />;
        case 'properties':
            return <TablePropertiesDialog key={table} {...common} />;
        default:
            return null;
    }
}
