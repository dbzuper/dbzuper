import { ApiError, apiFetch } from '@/lib/http';

/** One database on a server; counts and sizes are null when the server didn't say. */
export type DatabaseEntry = {
    name: string;
    system: boolean;
    tables: number | null;
    bytes: number | null;
    /** False when the name can't be used in a connection, so it can't be opened. */
    openable: boolean;
};

export type DatabaseList = {
    databases: DatabaseEntry[];
    last_database: string | null;
    /** The server's version, or null when it couldn't be read. */
    server_version: string | null;
    /** Renames that stopped half way and need the user's attention. */
    renames: RenameProblem[];
};

/** A rename that was interrupted, or whose undo failed; shown until dismissed. */
export type RenameProblem = {
    id: number;
    old_name: string;
    new_name: string;
    status: 'interrupted' | 'undo_failed';
    step: number | null;
    error: string | null;
    /** The views, triggers and routines to recreate by hand, when the rename left them undone. */
    definitions_sql: string | null;
    /** The database the definitions recreate their objects in (the old name). */
    definitions_database: string;
    /** What each of the two databases holds now; null when the server couldn't be read. */
    contents: DatabaseContents[] | null;
};

/** What one database holds after a rename stopped; objects by kind (empty on PostgreSQL, which only says if it exists). */
export type DatabaseContents = {
    name: string;
    exists: boolean;
    objects: Partial<Record<string, string[]>>;
};

export type CharsetInfo = {
    name: string;
    default_collation: string;
    collations: string[];
};

export type DatabaseOptions = {
    charsets: CharsetInfo[];
    defaults: { charset: string; collation: string } | null;
    /** The database's own charset and collation; only when asked for one (MySQL and MariaDB). */
    current: { charset: string; collation: string } | null;
    supports_collation: boolean;
};

export type PreviewInput = {
    action: 'create' | 'rename' | 'drop' | 'collation';
    name: string;
    new_name?: string;
    charset?: string;
    collation?: string;
};

export type DatabasePreview = {
    sql: string[];
    blockers: string[];
    warnings: string[];
    /** Only for a MySQL or MariaDB rename. */
    inventory: Record<
        'tables' | 'views' | 'triggers' | 'procedures' | 'functions' | 'events',
        number
    > | null;
    /** Only for a rename. */
    steps: { label: string; sql: string[] }[] | null;
};

/** The 422 body of a rename that failed part way. */
export type RenameFailure = {
    message: string;
    step: number;
    label: string;
    failure: string;
    undone: boolean;
    undo_failed_step: number | null;
    undo_failure: string | null;
    rename_id: number | null;
    definitions_sql: string | null;
    /** Set when the undo failed: the database the definitions recreate their objects in. */
    definitions_database: string | null;
    /** Set when the undo failed: what each database holds now (null when it couldn't be read). */
    contents: DatabaseContents[] | null;
};

/** The failed-rename details in an error, or null when it is some other error. */
export function renameFailureFrom(e: unknown): RenameFailure | null {
    if (!(e instanceof ApiError) || !e.body || typeof e.body !== 'object')
        return null;
    const body = e.body as Partial<RenameFailure>;
    return typeof body.step === 'number' && typeof body.undone === 'boolean'
        ? (body as RenameFailure)
        : null;
}

/** The label of a rename's definitions to copy, naming the database they recreate objects in. */
export function definitionsLabel(database: string | null): string {
    return database === null
        ? 'Definitions to recreate'
        : `Definitions to recreate in ${database}`;
}

/** The most useful line of an API error: a database error, a field error, or the server's message. */
export function actionMessage(e: unknown, fallback: string): string {
    if (e instanceof ApiError && e.body && typeof e.body === 'object') {
        const body = e.body as {
            message?: unknown;
            error?: { message?: unknown };
            errors?: Record<string, unknown>;
        };
        if (typeof body.error?.message === 'string' && body.error.message)
            return body.error.message;
        if (body.errors && typeof body.errors === 'object')
            for (const messages of Object.values(body.errors)) {
                const first = Array.isArray(messages) ? messages[0] : messages;
                if (typeof first === 'string' && first) return first;
            }
        if (typeof body.message === 'string' && body.message)
            return body.message;
    }
    return fallback;
}

const base = (id: number) => `/api/c/${id}/databases`;
const one = (id: number, name: string) =>
    `${base(id)}/${encodeURIComponent(name)}`;

export const databasesApi = {
    list: (connectionId: number) => apiFetch<DatabaseList>(base(connectionId)),
    /** The charsets a server offers; with a database, also that database's own. */
    options: (connectionId: number, database?: string) =>
        apiFetch<DatabaseOptions>(
            `${base(connectionId)}/options${database === undefined ? '' : `?database=${encodeURIComponent(database)}`}`,
        ),
    preview: (
        connectionId: number,
        input: PreviewInput,
        signal?: AbortSignal,
    ) =>
        apiFetch<DatabasePreview>(`${base(connectionId)}/preview`, {
            method: 'POST',
            body: input,
            signal,
        }),
    create: (
        connectionId: number,
        input: { name: string; charset?: string; collation?: string },
    ) =>
        apiFetch<{ name: string }>(base(connectionId), {
            method: 'POST',
            body: input,
        }),
    rename: (connectionId: number, name: string, newName: string) =>
        apiFetch<{ name: string; rename_id: number; warning: string | null }>(
            `${one(connectionId, name)}/rename`,
            { method: 'POST', body: { new_name: newName } },
        ),
    drop: (connectionId: number, name: string, confirm: string) =>
        apiFetch<{ name: string; warning: string | null }>(
            one(connectionId, name),
            {
                method: 'DELETE',
                body: { confirm },
            },
        ),
    collation: (
        connectionId: number,
        name: string,
        charset: string,
        collation: string,
    ) =>
        apiFetch<{ name: string; charset: string; collation: string }>(
            `${one(connectionId, name)}/collation`,
            { method: 'PUT', body: { charset, collation } },
        ),
    dismissRename: (connectionId: number, renameId: number) =>
        apiFetch<unknown>(
            `/api/c/${connectionId}/database-renames/${renameId}/dismiss`,
            { method: 'POST' },
        ),
};

const SYSTEM_KEY = 'dbzuper.show-system-databases';

/** Whether this viewer asked to see system databases (remembered per browser). */
export function readShowSystem(storage: Pick<Storage, 'getItem'>): boolean {
    return storage.getItem(SYSTEM_KEY) === '1';
}

export function writeShowSystem(
    storage: Pick<Storage, 'setItem'>,
    show: boolean,
): void {
    storage.setItem(SYSTEM_KEY, show ? '1' : '0');
}

/** Databases in list order: the last opened one first, then by name; system ones only when asked. */
export function visibleDatabases(
    list: DatabaseList,
    showSystem: boolean,
    query = '',
): DatabaseEntry[] {
    const q = query.trim().toLowerCase();
    return list.databases
        .filter((d) => showSystem || !d.system)
        .filter((d) => q === '' || d.name.toLowerCase().includes(q))
        .sort((a, b) =>
            a.name === list.last_database
                ? -1
                : b.name === list.last_database
                  ? 1
                  : a.name.localeCompare(b.name),
        );
}
