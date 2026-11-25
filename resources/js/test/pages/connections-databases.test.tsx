import {
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const visit = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({
        href,
        children,
        ...rest
    }: {
        href: unknown;
        children: ReactNode;
    }) => (
        <a href={String(href)} {...rest}>
            {children}
        </a>
    ),
    router: { visit },
}));

const api = vi.hoisted(() => ({
    list: vi.fn(),
    options: vi.fn(),
    preview: vi.fn(),
    create: vi.fn(),
    drop: vi.fn(),
    dismissRename: vi.fn(),
}));
vi.mock('@/lib/databases-api', async (orig) => ({
    ...(await orig<typeof import('@/lib/databases-api')>()),
    databasesApi: api,
}));

import { ApiError } from '@/lib/http';
import Databases from '@/pages/connections/databases';
import type { ConnectionSummary } from '@/types/connection';

const connection: ConnectionSummary = {
    id: 5,
    ref: '5',
    name: 'Local',
    driver: 'mysql',
    driver_label: 'MySQL',
    host: 'localhost',
    port: 3306,
    database: null,
    username: 'root',
    has_password: true,
    options: {},
    read_only: false,
    color: null,
    store_history: true,
    last_opened_at: null,
    server_level: true,
    last_database: 'shop staging',
};

const entry = (
    name: string,
    over: Partial<{
        system: boolean;
        tables: number | null;
        bytes: number | null;
        openable: boolean;
    }> = {},
) => ({
    name,
    system: false,
    tables: 3,
    bytes: 2048,
    openable: true,
    ...over,
});

beforeEach(() => {
    vi.clearAllMocks();
    localStorage.clear();
    api.list.mockResolvedValue({
        databases: [
            entry('blog', { tables: 12, bytes: 5 * 1024 * 1024 }),
            entry('information_schema', { system: true }),
            entry('shop staging'),
            entry('weird;name', { openable: false }),
        ],
        last_database: 'shop staging',
        server_version: '8.4.0',
        renames: [],
    });
});

const rows = async () =>
    within(await screen.findByRole('list', { name: 'Databases' })).getAllByRole(
        'listitem',
    );

describe('database list', () => {
    it('lists the databases with the last opened one first', async () => {
        render(<Databases connection={connection} />);

        const items = await rows();
        expect(items.map((li) => li.textContent)).toEqual([
            expect.stringContaining('shop staging'),
            expect.stringContaining('blog'),
            expect.stringContaining('weird;name'),
        ]);
        expect(within(items[0]).getByText('Last opened')).toBeInTheDocument();
        expect(within(items[1]).getByText('12 tables')).toBeInTheDocument();
        expect(within(items[1]).getByText('5 MB')).toBeInTheDocument();
        expect(api.list).toHaveBeenCalledWith(5);
    });

    it('shows the server version under the connection', async () => {
        render(<Databases connection={connection} />);

        expect(
            await screen.findByText('localhost:3306 · root · MySQL 8.4.0'),
        ).toBeInTheDocument();
    });

    it('links each database to its workspace', async () => {
        render(<Databases connection={connection} />);

        expect(
            await screen.findByRole('link', { name: /shop staging/ }),
        ).toHaveAttribute('href', '/c/5/shop%20staging');
    });

    it('shows system databases only when asked, and remembers it', async () => {
        const view = render(<Databases connection={connection} />);
        await rows();
        expect(screen.queryByText('information_schema')).toBeNull();

        fireEvent.click(
            screen.getByRole('checkbox', { name: 'Show system databases' }),
        );
        expect(screen.getByText('information_schema')).toBeInTheDocument();

        view.unmount();
        render(<Databases connection={connection} />);
        expect(
            await screen.findByText('information_schema'),
        ).toBeInTheDocument();
    });

    it('filters by name', async () => {
        render(<Databases connection={connection} />);
        await rows();

        fireEvent.change(
            screen.getByRole('searchbox', { name: 'Find a database' }),
            {
                target: { value: 'BLO' },
            },
        );

        expect((await rows()).map((li) => li.textContent)).toEqual([
            expect.stringContaining('blog'),
        ]);
    });

    it("greys out databases DBZuper can't open", async () => {
        render(<Databases connection={connection} />);
        await rows();

        expect(screen.queryByRole('link', { name: /weird;name/ })).toBeNull();
        expect(
            screen.getByText(
                "This name can't be used in a connection, so DBZuper can't open it.",
            ),
        ).toBeInTheDocument();
    });

    it('shows the database error and retries', async () => {
        api.list.mockRejectedValueOnce(
            new ApiError(422, {
                error: { kind: 'auth', message: 'Access denied for user root' },
            }),
        );
        render(<Databases connection={connection} />);

        expect(
            await screen.findByText('Access denied for user root'),
        ).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Retry' }));

        expect(await rows()).toHaveLength(3);
        expect(api.list).toHaveBeenCalledTimes(2);
    });
});

describe('database actions', () => {
    const openRowMenu = async (name: string) =>
        fireEvent.keyDown(
            await screen.findByRole('button', {
                name: `Actions for ${name}`,
            }),
            { key: 'Enter' },
        );

    it('has a menu on user databases only', async () => {
        render(<Databases connection={connection} />);
        await rows();
        fireEvent.click(
            screen.getByRole('checkbox', { name: 'Show system databases' }),
        );
        expect(
            screen.getByRole('button', { name: 'Actions for blog' }),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', {
                name: 'Actions for information_schema',
            }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Actions for weird;name' }),
        ).toBeNull();
    });

    it('creates a database and opens it', async () => {
        api.options.mockResolvedValue({
            charsets: [],
            defaults: null,
            current: null,
            supports_collation: false,
        });
        api.preview.mockResolvedValue({
            sql: ['CREATE DATABASE `fresh`'],
            blockers: [],
            warnings: [],
            inventory: null,
            steps: null,
        });
        api.create.mockResolvedValue({ name: 'fresh' });
        render(<Databases connection={connection} />);
        await rows();
        fireEvent.click(screen.getByRole('button', { name: 'New database' }));
        fireEvent.change(await screen.findByLabelText('Name'), {
            target: { value: ' fresh ' },
        });
        await screen.findByText(/CREATE DATABASE `fresh`/);
        fireEvent.click(screen.getByRole('button', { name: 'Create' }));
        await waitFor(() => expect(visit).toHaveBeenCalledWith('/c/5/fresh'));
    });

    it('drops a database and reloads the list', async () => {
        api.preview.mockResolvedValue({
            sql: ['DROP DATABASE `blog`'],
            blockers: [],
            warnings: [],
            inventory: null,
            steps: null,
        });
        api.drop.mockResolvedValue({ name: 'blog' });
        render(<Databases connection={connection} />);
        await rows();
        await openRowMenu('blog');
        fireEvent.click(screen.getByRole('menuitem', { name: /Drop/ }));
        fireEvent.change(await screen.findByLabelText('Type blog to confirm'), {
            target: { value: 'blog' },
        });
        await screen.findByText(/DROP DATABASE `blog`/);
        fireEvent.click(screen.getByRole('button', { name: 'Drop database' }));
        await waitFor(() => expect(api.list).toHaveBeenCalledTimes(2));
        expect(api.drop).toHaveBeenCalledWith(5, 'blog', 'blog');
    });

    it('disables New database and the menu items on a read-only connection', async () => {
        render(<Databases connection={{ ...connection, read_only: true }} />);
        await rows();
        const button = screen.getByRole('button', { name: 'New database' });
        expect(button).toHaveAttribute('aria-disabled', 'true');
        fireEvent.click(button);
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(
            screen.getAllByText('This connection is read-only').length,
        ).toBeGreaterThan(0);
        await openRowMenu('blog');
        for (const item of screen.getAllByRole('menuitem'))
            expect(item).toHaveAttribute('aria-disabled', 'true');
    });

    it('shows interrupted renames and dismisses them', async () => {
        api.list.mockResolvedValueOnce({
            databases: [entry('blog')],
            last_database: null,
            server_version: '8.4.0',
            renames: [
                {
                    id: 9,
                    old_name: 'shop',
                    new_name: 'shop_v2',
                    status: 'interrupted',
                    step: 3,
                    error: null,
                    definitions_sql: 'CREATE VIEW v AS SELECT 1;',
                    definitions_database: 'shop',
                    contents: [
                        {
                            name: 'shop',
                            exists: true,
                            objects: { tables: ['orders'] },
                        },
                        { name: 'shop_v2', exists: false, objects: {} },
                    ],
                },
            ],
        });
        api.dismissRename.mockResolvedValue(undefined);
        render(<Databases connection={connection} />);
        expect(await screen.findByText(/shop → shop_v2/)).toBeInTheDocument();
        expect(screen.getByText(/Completed steps 1–3/)).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Dismiss' }));
        await waitFor(() => expect(api.list).toHaveBeenCalledTimes(2));
        expect(api.dismissRename).toHaveBeenCalledWith(5, 9);
        await waitFor(() =>
            expect(
                screen.queryByText(/shop → shop_v2/),
            ).not.toBeInTheDocument(),
        );
    });
});
