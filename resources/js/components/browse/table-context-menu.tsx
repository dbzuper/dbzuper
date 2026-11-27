import { Fragment, type ReactNode } from 'react';
import type { OpenMode } from '@/browse/browse-store';
import { usePins } from '@/browse/pins-store';
import { openTableInNewTab } from '@/browse/table-actions';
import {
    ContextMenu,
    ContextMenuContent,
    ContextMenuItem,
    ContextMenuSeparator,
    ContextMenuTrigger,
} from '@/components/ui/context-menu';
import { usePending, pendingKey } from '@/editing/pending-store';
import { writeClipboard } from '@/grid/copy';
import { READ_ONLY_REASON } from '@/lib/read-only';
import type { TableAdminAction, TableAdminKind } from '@/lib/tables-api';
import type { DriverValue, WorkspaceRef } from '@/types/connection';

export type TableActions = {
    open: (table: string, mode: OpenMode) => void;
    structure: (table: string) => void;
    openInSql: (table: string) => void;
    showInUniverse: (table: string) => void;
};

/** What the table admin items need; without it the menu has none. */
export type TableAdminMenu = {
    driver: DriverValue;
    readOnly: boolean;
    kind: TableAdminKind;
    actions: TableAdminAction[];
    onAction: (action: TableAdminAction, table: string) => void;
};

export const PENDING_REASON =
    "Save or discard this table's pending changes first";

const ADMIN_ITEMS: {
    action: TableAdminAction;
    label: string;
    destructive?: boolean;
    /** Refused while the table has staged edits. */
    needsClean: boolean;
}[] = [
    { action: 'rename', label: 'Rename…', needsClean: true },
    { action: 'duplicate', label: 'Duplicate…', needsClean: false },
    { action: 'properties', label: 'Properties…', needsClean: true },
    { action: 'empty', label: 'Empty…', destructive: true, needsClean: true },
    { action: 'drop', label: 'Drop…', destructive: true, needsClean: true },
];

function AdminItems({
    connectionId,
    table,
    admin,
}: {
    connectionId: WorkspaceRef;
    table: string;
    admin: TableAdminMenu;
}) {
    const dirty = usePending(
        (s) =>
            Object.keys(s.byTable[pendingKey(connectionId, table)] ?? {})
                .length > 0,
    );
    const items = ADMIN_ITEMS.filter((i) => admin.actions.includes(i.action));
    if (items.length === 0) return null;
    return (
        <>
            <ContextMenuSeparator />
            {items.map((item, i) => {
                const reason = admin.readOnly
                    ? READ_ONLY_REASON
                    : item.needsClean && dirty
                      ? PENDING_REASON
                      : null;
                return (
                    <Fragment key={item.action}>
                        {item.destructive &&
                            !items[i - 1]?.destructive &&
                            i > 0 && <ContextMenuSeparator />}
                        {/* A disabled item takes no pointer events, so the hover text sits on a wrapper. */}
                        <div title={reason ?? undefined}>
                            <ContextMenuItem
                                disabled={reason !== null}
                                aria-description={reason ?? undefined}
                                variant={
                                    item.destructive ? 'destructive' : undefined
                                }
                                onSelect={() =>
                                    admin.onAction(item.action, table)
                                }
                            >
                                {item.label}
                            </ContextMenuItem>
                        </div>
                    </Fragment>
                );
            })}
        </>
    );
}

export function TableContextMenu({
    connectionId,
    table,
    actions,
    admin,
    children,
}: {
    connectionId: WorkspaceRef;
    table: string;
    actions: TableActions;
    admin?: TableAdminMenu;
    children: ReactNode;
}) {
    const pinned = usePins((s) =>
        s.byConnection[connectionId]?.some((p) => p.table === table),
    );
    return (
        <ContextMenu>
            <ContextMenuTrigger asChild>{children}</ContextMenuTrigger>
            <ContextMenuContent>
                <ContextMenuItem
                    onSelect={() => actions.open(table, 'permanent')}
                >
                    Open
                </ContextMenuItem>
                <ContextMenuItem
                    onSelect={() => openTableInNewTab(connectionId, table)}
                >
                    Open in new tab
                </ContextMenuItem>
                <ContextMenuItem onSelect={() => actions.structure(table)}>
                    Structure
                </ContextMenuItem>
                <ContextMenuItem onSelect={() => actions.openInSql(table)}>
                    Open in SQL
                </ContextMenuItem>
                <ContextMenuItem onSelect={() => actions.showInUniverse(table)}>
                    Show in Universe
                </ContextMenuItem>
                <ContextMenuSeparator />
                <ContextMenuItem
                    onSelect={() =>
                        void usePins.getState().toggle(connectionId, table)
                    }
                >
                    {pinned ? 'Unpin' : 'Pin'}
                </ContextMenuItem>
                <ContextMenuItem onSelect={() => void writeClipboard(table)}>
                    Copy name
                </ContextMenuItem>
                {admin && (
                    <AdminItems
                        connectionId={connectionId}
                        table={table}
                        admin={admin}
                    />
                )}
            </ContextMenuContent>
        </ContextMenu>
    );
}
