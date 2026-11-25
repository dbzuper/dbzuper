import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { databasesApi } from '@/lib/databases-api';
import type { DatabaseOptions, DatabasePreview } from '@/lib/databases-api';
import { ApiError } from '@/lib/http';
import type { ConnectionSummary } from '@/types/connection';
import { CreateDatabaseDialog } from './create-database-dialog';

const connection = {
    id: 5,
    ref: '5',
    name: 'Local',
    driver: 'mysql',
    driver_label: 'MySQL',
    database: null,
    read_only: false,
} as ConnectionSummary;

const mysqlOptions: DatabaseOptions = {
    charsets: [
        {
            name: 'utf8mb4',
            default_collation: 'utf8mb4_0900_ai_ci',
            collations: ['utf8mb4_0900_ai_ci', 'utf8mb4_bin'],
        },
        {
            name: 'latin1',
            default_collation: 'latin1_swedish_ci',
            collations: ['latin1_swedish_ci', 'latin1_bin'],
        },
    ],
    defaults: { charset: 'utf8mb4', collation: 'utf8mb4_0900_ai_ci' },
    current: null,
    supports_collation: true,
};

const pgOptions: DatabaseOptions = {
    charsets: [],
    defaults: null,
    current: null,
    supports_collation: false,
};

const previewOf = (name: string): DatabasePreview => ({
    sql: [`CREATE DATABASE \`${name}\``],
    blockers: [],
    warnings: [],
    inventory: null,
    steps: null,
});

const nameInput = () => screen.getByLabelText('Name');
const typeName = (value: string) =>
    fireEvent.change(nameInput(), { target: { value } });

function show(onCreated = vi.fn(), onOpenChange = vi.fn()) {
    render(
        <CreateDatabaseDialog
            connection={connection}
            open
            onOpenChange={onOpenChange}
            onCreated={onCreated}
        />,
    );
    return { onCreated, onOpenChange };
}

beforeEach(() => {
    vi.spyOn(databasesApi, 'options').mockResolvedValue(mysqlOptions);
    vi.spyOn(databasesApi, 'preview').mockImplementation(async (_id, i) =>
        previewOf(i.name),
    );
});
afterEach(() => vi.restoreAllMocks());

describe('CreateDatabaseDialog', () => {
    it('offers the charset and collation pickers when the server has charsets', async () => {
        show();
        expect(await screen.findByLabelText('Character set')).toHaveTextContent(
            'utf8mb4',
        );
        expect(screen.getByLabelText('Collation')).toHaveTextContent(
            'utf8mb4_0900_ai_ci',
        );
    });

    it('hides the pickers when the server offers no charsets', async () => {
        vi.mocked(databasesApi.options).mockResolvedValue(pgOptions);
        show();
        await waitFor(() => expect(databasesApi.options).toHaveBeenCalled());
        expect(screen.queryByLabelText('Character set')).toBeNull();
        expect(screen.queryByLabelText('Collation')).toBeNull();
    });

    it('lists the collations of the chosen charset', async () => {
        show();
        const charset = await screen.findByLabelText('Character set');
        fireEvent.keyDown(charset, { key: 'Enter' });
        fireEvent.click(await screen.findByRole('option', { name: 'latin1' }));
        expect(screen.getByLabelText('Collation')).toHaveTextContent(
            'latin1_swedish_ci',
        );
        fireEvent.keyDown(screen.getByLabelText('Collation'), {
            key: 'Enter',
        });
        expect(
            await screen.findByRole('option', { name: 'latin1_bin' }),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('option', { name: 'utf8mb4_bin' }),
        ).toBeNull();
    });

    it('previews the trimmed name, debounced by 300 ms', async () => {
        show();
        await screen.findByLabelText('Character set');
        typeName('s');
        typeName('sh');
        typeName('  shop_v2 ');
        expect(databasesApi.preview).not.toHaveBeenCalled();
        await waitFor(() =>
            expect(databasesApi.preview).toHaveBeenCalledTimes(1),
        );
        expect(databasesApi.preview).toHaveBeenCalledWith(
            5,
            {
                action: 'create',
                name: 'shop_v2',
                charset: 'utf8mb4',
                collation: 'utf8mb4_0900_ai_ci',
            },
            expect.anything(),
        );
        expect(
            await screen.findByText(/CREATE DATABASE `shop_v2`/),
        ).toBeInTheDocument();
    });

    it('ignores a stale preview that arrives late', async () => {
        const slow: ((p: DatabasePreview) => void)[] = [];
        vi.mocked(databasesApi.preview).mockImplementation(
            () => new Promise((r) => slow.push(r)),
        );
        show();
        await screen.findByLabelText('Character set');
        typeName('one');
        await waitFor(() => expect(slow).toHaveLength(1));
        typeName('two');
        await waitFor(() => expect(slow).toHaveLength(2));
        slow[1](previewOf('two'));
        await screen.findByText(/CREATE DATABASE `two`/);
        slow[0](previewOf('one'));
        await new Promise((r) => setTimeout(r, 20));
        expect(screen.queryByText(/CREATE DATABASE `one`/)).toBeNull();
        expect(screen.getByText(/CREATE DATABASE `two`/)).toBeInTheDocument();
    });

    it('creates with the trimmed name and reports it', async () => {
        const create = vi
            .spyOn(databasesApi, 'create')
            .mockResolvedValue({ name: 'shop_v2' });
        const { onCreated } = show();
        await screen.findByLabelText('Character set');
        expect(screen.getByRole('button', { name: 'Create' })).toBeDisabled();
        typeName(' shop_v2 ');
        await screen.findByText(/CREATE DATABASE `shop_v2`/);
        fireEvent.click(screen.getByRole('button', { name: 'Create' }));
        await waitFor(() => expect(onCreated).toHaveBeenCalledWith('shop_v2'));
        expect(create).toHaveBeenCalledWith(5, {
            name: 'shop_v2',
            charset: 'utf8mb4',
            collation: 'utf8mb4_0900_ai_ci',
        });
    });

    it('sends no charset on a server without charsets', async () => {
        vi.mocked(databasesApi.options).mockResolvedValue(pgOptions);
        const create = vi
            .spyOn(databasesApi, 'create')
            .mockResolvedValue({ name: 'x' });
        show();
        await waitFor(() => expect(databasesApi.options).toHaveBeenCalled());
        typeName('x');
        await screen.findByText(/CREATE DATABASE `x`/);
        fireEvent.click(screen.getByRole('button', { name: 'Create' }));
        await waitFor(() =>
            expect(create).toHaveBeenCalledWith(5, { name: 'x' }),
        );
    });

    it('shows a field error from the preview and keeps Create disabled', async () => {
        vi.mocked(databasesApi.preview).mockRejectedValue(
            new ApiError(422, {
                message: 'x',
                errors: { name: ['That database already exists'] },
            }),
        );
        show();
        await screen.findByLabelText('Character set');
        typeName('shop');
        expect(
            (await screen.findAllByText('That database already exists'))[0],
        ).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Create' })).toBeDisabled();
    });

    it('shows the server error when creating fails', async () => {
        vi.spyOn(databasesApi, 'create').mockRejectedValue(
            new ApiError(409, {
                message: 'A rename of this database is running',
            }),
        );
        const { onCreated } = show();
        await screen.findByLabelText('Character set');
        typeName('shop');
        await screen.findByText(/CREATE DATABASE `shop`/);
        fireEvent.click(screen.getByRole('button', { name: 'Create' }));
        expect(await screen.findByRole('alert')).toHaveTextContent(
            'A rename of this database is running',
        );
        expect(onCreated).not.toHaveBeenCalled();
    });

    it('retries a failed options fetch and then shows the pickers', async () => {
        vi.mocked(databasesApi.options).mockRejectedValueOnce(
            new ApiError(500, { message: 'Options broke' }),
        );
        show();
        expect(await screen.findByText('Options broke')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Retry' }));
        expect(
            await screen.findByLabelText('Character set'),
        ).toBeInTheDocument();
        expect(screen.queryByText('Options broke')).toBeNull();
        expect(databasesApi.options).toHaveBeenCalledTimes(2);
    });

    it('still creates by name alone when the options failed', async () => {
        vi.mocked(databasesApi.options).mockRejectedValue(
            new ApiError(500, { message: 'Options broke' }),
        );
        const create = vi
            .spyOn(databasesApi, 'create')
            .mockResolvedValue({ name: 'x' });
        show();
        await screen.findByText('Options broke');
        typeName('x');
        await screen.findByText(/CREATE DATABASE `x`/);
        expect(databasesApi.preview).toHaveBeenCalledWith(
            5,
            { action: 'create', name: 'x' },
            expect.anything(),
        );
        fireEvent.click(screen.getByRole('button', { name: 'Create' }));
        await waitFor(() =>
            expect(create).toHaveBeenCalledWith(5, { name: 'x' }),
        );
    });

    it('creates once on a double submit', async () => {
        const create = vi
            .spyOn(databasesApi, 'create')
            .mockReturnValue(new Promise(() => {}));
        show();
        await screen.findByLabelText('Character set');
        typeName('shop');
        await screen.findByText(/CREATE DATABASE `shop`/);
        const form = nameInput().closest('form')!;
        fireEvent.submit(form);
        fireEvent.submit(form);
        expect(create).toHaveBeenCalledTimes(1);
    });
});
