import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { databasesApi } from '@/lib/databases-api';
import type { DatabasePreview } from '@/lib/databases-api';
import { ApiError } from '@/lib/http';
import type { ConnectionSummary } from '@/types/connection';
import { RenameDatabaseDialog } from './rename-database-dialog';

const toastMock = vi.hoisted(() => ({ warning: vi.fn() }));
vi.mock('sonner', () => ({ toast: toastMock }));

const connection = {
    id: 5,
    ref: '5',
    driver: 'mysql',
    read_only: false,
} as ConnectionSummary;

const preview = (over: Partial<DatabasePreview> = {}): DatabasePreview => ({
    sql: ['CREATE DATABASE `b`', 'RENAME TABLE `a`.`t` TO `b`.`t`'],
    blockers: [],
    warnings: [],
    inventory: {
        tables: 2,
        views: 1,
        triggers: 0,
        procedures: 0,
        functions: 0,
        events: 0,
    },
    steps: [
        { label: 'Create database b', sql: ['CREATE DATABASE `b`'] },
        {
            label: 'Move 2 tables to b',
            sql: ['RENAME TABLE `a`.`t` TO `b`.`t`'],
        },
    ],
    ...over,
});

function show(onChanged = vi.fn(), onOpenChange = vi.fn()) {
    render(
        <RenameDatabaseDialog
            connection={connection}
            database="a"
            open
            onOpenChange={onOpenChange}
            onChanged={onChanged}
        />,
    );
    return { onChanged, onOpenChange };
}

const typeNewName = (v: string) =>
    fireEvent.change(screen.getByLabelText('New name'), {
        target: { value: v },
    });

const renameButton = () => screen.getByRole('button', { name: 'Rename' });

beforeEach(() => {
    vi.spyOn(databasesApi, 'preview').mockResolvedValue(preview());
});
afterEach(() => {
    vi.restoreAllMocks();
    toastMock.warning.mockReset();
});

describe('RenameDatabaseDialog', () => {
    it('previews the trimmed new name with the inventory and steps', async () => {
        show();
        typeNewName(' b ');
        expect(await screen.findByText('2 tables')).toBeInTheDocument();
        expect(screen.getByText('1 view')).toBeInTheDocument();
        expect(screen.queryByText(/trigger/)).toBeNull();
        expect(screen.getByText('Move 2 tables to b')).toBeInTheDocument();
        expect(databasesApi.preview).toHaveBeenCalledWith(
            5,
            { action: 'rename', name: 'a', new_name: 'b' },
            expect.anything(),
        );
        await waitFor(() => expect(renameButton()).toBeEnabled());
    });

    it('lists warnings but disables Rename on blockers', async () => {
        vi.mocked(databasesApi.preview).mockResolvedValue(
            preview({
                blockers: ['A backup of a is running'],
                warnings: ['Views are recreated'],
            }),
        );
        show();
        typeNewName('b');
        expect(
            (await screen.findAllByText('A backup of a is running'))[0],
        ).toBeInTheDocument();
        expect(screen.getByText('Views are recreated')).toBeInTheDocument();
        expect(renameButton()).toBeDisabled();
    });

    it('renames and reloads on success', async () => {
        const rename = vi
            .spyOn(databasesApi, 'rename')
            .mockResolvedValue({ name: 'b', rename_id: 1, warning: null });
        const { onChanged, onOpenChange } = show();
        typeNewName(' b ');
        await screen.findByText('2 tables');
        await waitFor(() => expect(renameButton()).toBeEnabled());
        fireEvent.click(renameButton());
        await waitFor(() => expect(onChanged).toHaveBeenCalled());
        expect(rename).toHaveBeenCalledWith(5, 'a', 'b');
        expect(onOpenChange).toHaveBeenCalledWith(false);
        expect(toastMock.warning).not.toHaveBeenCalled();
    });

    it("warns when the rename worked but DBZuper's data didn't move", async () => {
        vi.spyOn(databasesApi, 'rename').mockResolvedValue({
            name: 'b',
            rename_id: 1,
            warning: "DBZuper couldn't move its saved layout",
        });
        const { onChanged } = show();
        typeNewName('b');
        await screen.findByText('2 tables');
        await waitFor(() => expect(renameButton()).toBeEnabled());
        fireEvent.click(renameButton());
        await waitFor(() => expect(onChanged).toHaveBeenCalled());
        expect(toastMock.warning).toHaveBeenCalledWith(
            "DBZuper couldn't move its saved layout",
        );
    });

    it('shows the failing step and that it was undone', async () => {
        vi.spyOn(databasesApi, 'rename').mockRejectedValue(
            new ApiError(422, {
                message: 'Step 2 (Move 2 tables to b): boom',
                step: 2,
                label: 'Move 2 tables to b',
                failure: 'boom',
                undone: true,
                undo_failed_step: null,
                undo_failure: null,
                rename_id: 3,
                definitions_sql: null,
                definitions_database: null,
                contents: null,
            }),
        );
        const { onOpenChange } = show();
        typeNewName('b');
        await screen.findByText('2 tables');
        await waitFor(() => expect(renameButton()).toBeEnabled());
        fireEvent.click(renameButton());
        const alert = await screen.findByRole('alert');
        expect(alert).toHaveTextContent('Step 2');
        expect(alert).toHaveTextContent('Move 2 tables to b');
        expect(alert).toHaveTextContent('boom');
        expect(alert).toHaveTextContent('Undone');
        expect(alert).not.toHaveTextContent('Not undone');
        expect(alert).not.toHaveTextContent('What is where');
        expect(onOpenChange).not.toHaveBeenCalledWith(false);
    });

    it('shows Not undone with the definitions to copy', async () => {
        vi.spyOn(databasesApi, 'rename').mockRejectedValue(
            new ApiError(422, {
                message: 'm',
                step: 4,
                label: 'Move 2 tables to b',
                failure: 'boom',
                undone: false,
                undo_failed_step: 3,
                undo_failure: 'undo broke',
                rename_id: 3,
                definitions_sql: 'CREATE VIEW v AS SELECT 1;',
                definitions_database: 'a',
                contents: [
                    {
                        name: 'a',
                        exists: true,
                        objects: { views: ['v'], triggers: ['t'] },
                    },
                    {
                        name: 'b',
                        exists: true,
                        objects: { tables: ['orders', 'customers'] },
                    },
                ],
            }),
        );
        show();
        typeNewName('b');
        await screen.findByText('2 tables');
        await waitFor(() => expect(renameButton()).toBeEnabled());
        fireEvent.click(renameButton());
        const alert = await screen.findByRole('alert');
        expect(alert).toHaveTextContent('Not undone');
        expect(alert).toHaveTextContent('undo broke');
        expect(alert).toHaveTextContent('CREATE VIEW v AS SELECT 1;');
        expect(alert).toHaveTextContent('What is where now');
        expect(alert).toHaveTextContent('Views: v');
        expect(alert).toHaveTextContent('Triggers: t');
        expect(alert).toHaveTextContent('Tables: orders, customers');
        expect(
            screen.getByText('Definitions to recreate in a'),
        ).toBeInTheDocument();
    });

    it("says when what is where couldn't be read", async () => {
        vi.spyOn(databasesApi, 'rename').mockRejectedValue(
            new ApiError(422, {
                message: 'm',
                step: 4,
                label: 'x',
                failure: 'boom',
                undone: false,
                undo_failed_step: 3,
                undo_failure: 'undo broke',
                rename_id: 3,
                definitions_sql: null,
                definitions_database: 'a',
                contents: null,
            }),
        );
        show();
        typeNewName('b');
        await screen.findByText('2 tables');
        await waitFor(() => expect(renameButton()).toBeEnabled());
        fireEvent.click(renameButton());
        expect(await screen.findByRole('alert')).toHaveTextContent(
            "couldn't read what each database holds",
        );
    });
});
