import { create } from 'zustand';
import type { WorkspaceRef } from '@/types/connection';

type State = {
    /** By `${connection}:${table}`: bumped when a table's rows changed outside its tabs (emptied). */
    ticks: Record<string, number>;
    bump: (connectionId: WorkspaceRef, table: string) => void;
};

export const tableReloadKey = (connectionId: WorkspaceRef, table: string) =>
    `${connectionId}:${table}`;

/** Open tabs of a table watch its tick and refetch their rows when it changes. */
export const useTableReload = create<State>()((set) => ({
    ticks: {},
    bump: (connectionId, table) =>
        set((s) => {
            const key = tableReloadKey(connectionId, table);
            return { ticks: { ...s.ticks, [key]: (s.ticks[key] ?? 0) + 1 } };
        }),
}));
