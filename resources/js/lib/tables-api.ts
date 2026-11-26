import { apiBase, apiFetch } from '@/lib/http';
import type { DriverValue } from '@/types/connection';
import type { WorkspaceRef } from '@/types/connection';

export type TableAdminAction =
    | 'rename'
    | 'duplicate'
    | 'empty'
    | 'drop'
    | 'properties';
export type TableAdminKind = 'table' | 'view';

/** The actions a driver offers on a table or view, known without a request (mirrors the server's `actions()`). */
export function tableAdminActions(
    driver: DriverValue,
    kind: TableAdminKind,
): TableAdminAction[] {
    if (driver === 'sqlite')
        return kind === 'view'
            ? ['drop']
            : ['rename', 'duplicate', 'empty', 'drop'];
    return kind === 'view'
        ? ['rename', 'drop']
        : ['rename', 'duplicate', 'properties', 'empty', 'drop'];
}

export type TableCharset = {
    name: string;
    default_collation: string;
    collations: string[];
};

export type TableOptions = {
    kind: TableAdminKind;
    actions: TableAdminAction[];
    /** The table's current properties (engine, charset, ...); null for views. */
    properties: Record<string, unknown> | null;
    engines: string[];
    charsets: TableCharset[];
    row_estimate: number | null;
    size_bytes: number | null;
    /** What a duplicate leaves behind. */
    not_copied: string[];
};

export type TableChanges = Partial<{
    engine: string | null;
    charset: string | null;
    collation: string | null;
    convert: boolean | null;
    auto_increment: number | null;
    comment: string | null;
}>;

export type TablePreviewInput = {
    action: TableAdminAction;
    table: string;
    new_name?: string;
    rows?: boolean;
    restart_identity?: boolean;
    changes?: TableChanges;
};

export type TablePreview = {
    sql: string[];
    blockers: string[];
    warnings: string[];
};

/**
 * Write routes answer with the table's name afterwards (null after a drop), and a warning when the action
 * happened but DBZuper couldn't move its own pins and positions.
 */
export type TableActionResult = {
    ok: true;
    table: string | null;
    warning?: string;
};

const base = (ref: WorkspaceRef) => `${apiBase(ref)}/table-actions`;
const post = <T>(ref: WorkspaceRef, path: string, body: unknown) =>
    apiFetch<T>(`${base(ref)}/${path}`, { method: 'POST', body });

export const tablesApi = {
    options: (ref: WorkspaceRef, table: string) =>
        apiFetch<TableOptions>(
            `${apiBase(ref)}/tables/${encodeURIComponent(table)}/admin`,
        ),
    preview: (
        ref: WorkspaceRef,
        input: TablePreviewInput,
        signal?: AbortSignal,
    ) =>
        apiFetch<TablePreview>(`${base(ref)}/preview`, {
            method: 'POST',
            body: input,
            signal,
        }),
    rename: (ref: WorkspaceRef, body: { table: string; new_name: string }) =>
        post<TableActionResult>(ref, 'rename', body),
    duplicate: (
        ref: WorkspaceRef,
        body: { table: string; new_name: string; rows: boolean },
    ) => post<TableActionResult>(ref, 'duplicate', body),
    empty: (
        ref: WorkspaceRef,
        body: { table: string; confirm: string; restart_identity: boolean },
    ) => post<TableActionResult>(ref, 'empty', body),
    drop: (ref: WorkspaceRef, body: { table: string; confirm: string }) =>
        post<TableActionResult>(ref, 'drop', body),
    properties: (
        ref: WorkspaceRef,
        body: { table: string; changes: TableChanges },
    ) => post<TableActionResult>(ref, 'properties', body),
};
