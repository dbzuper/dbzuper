import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/http';
import { tablesApi } from '@/lib/tables-api';
import type { TableOptions, TablePreview } from '@/lib/tables-api';
import type { ConnectionSummary } from '@/types/connection';
import { copyName, DuplicateTableDialog } from './duplicate-table-dialog';
import { DropTableDialog } from './drop-table-dialog';
import { EmptyTableDialog } from './empty-table-dialog';
import { RenameTableDialog } from './rename-table-dialog';

const toastMock = vi.hoisted(() => ({ warning: vi.fn() }));
vi.mock('sonner', () => ({ toast: toastMock }));

const connection = {
    id: 5,
    ref: '5',
    driver: 'mysql',
    read_only: false,
} as ConnectionSummary;
const pg = { ...connection, driver: 'pgsql' } as ConnectionSummary;

const preview = (over: Partial<TablePreview> = {}): TablePreview => ({
    sql: ['SELECT 1'],
    blockers: [],
    warnings: [],
    ...over,
});
const options = (over: Partial<TableOptions> = {}): TableOptions => ({
    kind: 'table',
    actions: [],
    properties: null,
    engines: [],
    charsets: [],
    row_estimate: 1200,
    size_bytes: null,
    not_copied: [],
    ...over,
});

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));
const button = (name: string) => screen.getByRole('button', { name });

beforeEach(() => {
    vi.spyOn(tablesApi, 'preview').mockResolvedValue(preview());
    vi.spyOn(tablesApi, 'options').mockResolvedValue(options());
});
afterEach(() => vi.restoreAllMocks());

describe('copyName', () => {
    it('adds _copy and numbers it when taken, ignoring case', () => {
        expect(copyName('t', new Set(['t']))).toBe('t_copy');
        expect(copyName('t', new Set(['t', 't_copy']))).toBe('t_copy2');
        expect(copyName('t', new Set(['T_COPY', 't_copy2']))).toBe('t_copy3');
    });
});

describe('a warning that comes back with the result', () => {
    it('is shown as a toast once the dialog has closed', async () => {
        vi.spyOn(tablesApi, 'drop').mockResolvedValue({
            ok: true,
            table: null,
            warning:
                'The table was dropped, but DBZuper could not move its data.',
        });
        const onDone = vi.fn();
        render(
            <DropTableDialog
                connection={connection}
                table="users"
                kind="table"
                onClose={vi.fn()}
                onDone={onDone}
            />,
        );
        await screen.findByText(/SELECT 1/);
        fireEvent.change(screen.getByRole('textbox'), {
            target: { value: 'users' },
        });
        fireEvent.click(button('Drop table'));
        await waitFor(() => expect(onDone).toHaveBeenCalled());
        expect(toastMock.warning).toHaveBeenCalledWith(
            'The table was dropped, but DBZuper could not move its data.',
        );
    });
});

describe('RenameTableDialog', () => {
    const show = () => {
        const onClose = vi.fn();
        const onDone = vi.fn();
        render(
            <RenameTableDialog
                connection={connection}
                table="users"
                onClose={onClose}
                onDone={onDone}
            />,
        );
        return { onClose, onDone };
    };

    it('prefills the current name, previews nothing until it changes, then previews debounced', async () => {
        show();
        expect(screen.getByLabelText('New name')).toHaveValue('users');
        expect(button('Rename')).toBeDisabled();
        await sleep(400);
        expect(tablesApi.preview).not.toHaveBeenCalled();
        fireEvent.change(screen.getByLabelText('New name'), {
            target: { value: 'p' },
        });
        fireEvent.change(screen.getByLabelText('New name'), {
            target: { value: 'people' },
        });
        await screen.findByText(/SELECT 1/);
        expect(tablesApi.preview).toHaveBeenCalledTimes(1);
        expect(tablesApi.preview).toHaveBeenCalledWith(
            '5',
            { action: 'rename', table: 'users', new_name: 'people' },
            expect.anything(),
        );
        expect(button('Rename')).toBeEnabled();
    });

    it('stays disabled while a blocker stands', async () => {
        vi.mocked(tablesApi.preview).mockResolvedValue(
            preview({ blockers: ['people already exists'] }),
        );
        show();
        fireEvent.change(screen.getByLabelText('New name'), {
            target: { value: 'people' },
        });
        await screen.findAllByText('people already exists');
        expect(button('Rename')).toBeDisabled();
    });

    it('renames, closes and reports the result', async () => {
        const rename = vi
            .spyOn(tablesApi, 'rename')
            .mockResolvedValue({ ok: true, table: 'people' });
        const { onClose, onDone } = show();
        fireEvent.change(screen.getByLabelText('New name'), {
            target: { value: 'people' },
        });
        await screen.findByText(/SELECT 1/);
        fireEvent.click(button('Rename'));
        await waitFor(() => expect(onDone).toHaveBeenCalled());
        expect(rename).toHaveBeenCalledWith('5', {
            table: 'users',
            new_name: 'people',
        });
        expect(onClose).toHaveBeenCalled();
        expect(onDone).toHaveBeenCalledWith({ ok: true, table: 'people' });
    });

    it('shows the failure and stays open; a double click runs once', async () => {
        const rename = vi
            .spyOn(tablesApi, 'rename')
            .mockRejectedValue(
                new ApiError(409, { message: 'A backup is already running' }),
            );
        const { onClose, onDone } = show();
        fireEvent.change(screen.getByLabelText('New name'), {
            target: { value: 'people' },
        });
        await screen.findByText(/SELECT 1/);
        const confirm = button('Rename');
        fireEvent.click(confirm);
        fireEvent.click(confirm);
        expect(await screen.findByRole('alert')).toHaveTextContent(
            'A backup is already running',
        );
        expect(rename).toHaveBeenCalledTimes(1);
        expect(onClose).not.toHaveBeenCalled();
        expect(onDone).not.toHaveBeenCalled();
    });
});

describe('DuplicateTableDialog', () => {
    const show = () => {
        const onDone = vi.fn();
        render(
            <DuplicateTableDialog
                connection={connection}
                table="users"
                existing={new Set(['users', 'users_copy'])}
                onClose={vi.fn()}
                onDone={onDone}
            />,
        );
        return { onDone };
    };

    it('defaults to a unique copy name with rows copied, and lists what is not copied', async () => {
        vi.mocked(tablesApi.preview).mockResolvedValue(
            preview({ warnings: ['Not copied: triggers, foreign keys'] }),
        );
        show();
        expect(screen.getByLabelText('New name')).toHaveValue('users_copy2');
        expect(screen.getByLabelText('Copy rows')).toBeChecked();
        // Once, as the preview's warning; the dialog adds no paragraph of its own.
        expect(
            await screen.findAllByText('Not copied: triggers, foreign keys'),
        ).toHaveLength(1);
        await screen.findByText(/SELECT 1/);
        expect(tablesApi.preview).toHaveBeenCalledWith(
            '5',
            {
                action: 'duplicate',
                table: 'users',
                new_name: 'users_copy2',
                rows: true,
            },
            expect.anything(),
        );
    });

    it('sends rows as a boolean false when unchecked', async () => {
        const duplicate = vi
            .spyOn(tablesApi, 'duplicate')
            .mockResolvedValue({ ok: true, table: 'users_copy2' });
        const { onDone } = show();
        fireEvent.click(screen.getByLabelText('Copy rows'));
        await screen.findByText(/SELECT 1/);
        await waitFor(() => expect(button('Duplicate')).toBeEnabled());
        fireEvent.click(button('Duplicate'));
        await waitFor(() => expect(onDone).toHaveBeenCalled());
        expect(duplicate).toHaveBeenCalledWith('5', {
            table: 'users',
            new_name: 'users_copy2',
            rows: false,
        });
    });
});

describe('EmptyTableDialog', () => {
    const show = (c = connection) => {
        const onDone = vi.fn();
        render(
            <EmptyTableDialog
                connection={c}
                table="users"
                onClose={vi.fn()}
                onDone={onDone}
            />,
        );
        return { onDone };
    };

    it('shows the row estimate and needs the name typed exactly', async () => {
        show();
        expect(await screen.findByText(/about 1,200 rows/)).toBeInTheDocument();
        await screen.findByText(/SELECT 1/);
        const box = screen.getByRole('textbox');
        expect(button('Empty table')).toBeDisabled();
        fireEvent.change(box, { target: { value: 'Users' } });
        expect(button('Empty table')).toBeDisabled();
        fireEvent.change(box, { target: { value: 'users' } });
        expect(button('Empty table')).toBeEnabled();
    });

    it('says the counter restarts off PostgreSQL, where it is always reset', () => {
        show();
        expect(
            screen.getByText('The ID counter restarts from 1.'),
        ).toBeInTheDocument();
    });

    it('has no ID counter checkbox off PostgreSQL and sends restart_identity true', async () => {
        const empty = vi
            .spyOn(tablesApi, 'empty')
            .mockResolvedValue({ ok: true, table: 'users' });
        const { onDone } = show();
        expect(screen.queryByLabelText('Reset ID counters')).toBeNull();
        await screen.findByText(/SELECT 1/);
        fireEvent.change(screen.getByRole('textbox'), {
            target: { value: 'users' },
        });
        fireEvent.click(button('Empty table'));
        await waitFor(() => expect(onDone).toHaveBeenCalled());
        expect(empty).toHaveBeenCalledWith('5', {
            table: 'users',
            confirm: 'users',
            restart_identity: true,
        });
    });

    it('on PostgreSQL offers Reset ID counters (on) and sends the choice as a boolean', async () => {
        const empty = vi
            .spyOn(tablesApi, 'empty')
            .mockResolvedValue({ ok: true, table: 'users' });
        const { onDone } = show(pg);
        expect(screen.getByLabelText('Reset ID counters')).toBeChecked();
        expect(
            screen.queryByText('The ID counter restarts from 1.'),
        ).toBeNull();
        fireEvent.click(screen.getByLabelText('Reset ID counters'));
        await screen.findByText(/SELECT 1/);
        expect(tablesApi.preview).toHaveBeenLastCalledWith(
            '5',
            { action: 'empty', table: 'users', restart_identity: false },
            expect.anything(),
        );
        fireEvent.change(screen.getByRole('textbox'), {
            target: { value: 'users' },
        });
        fireEvent.click(button('Empty table'));
        await waitFor(() => expect(onDone).toHaveBeenCalled());
        expect(empty).toHaveBeenCalledWith('5', {
            table: 'users',
            confirm: 'users',
            restart_identity: false,
        });
    });

    it('stays disabled on a blocker even with the name typed', async () => {
        vi.mocked(tablesApi.preview).mockResolvedValue(
            preview({ blockers: ['Referenced by orders.user_id → users'] }),
        );
        show();
        await screen.findAllByText('Referenced by orders.user_id → users');
        fireEvent.change(screen.getByRole('textbox'), {
            target: { value: 'users' },
        });
        expect(button('Empty table')).toBeDisabled();
    });
});

describe('DropTableDialog', () => {
    const show = (kind: 'table' | 'view' = 'table') => {
        const onDone = vi.fn();
        render(
            <DropTableDialog
                connection={connection}
                table="users"
                kind={kind}
                onClose={vi.fn()}
                onDone={onDone}
            />,
        );
        return { onDone };
    };

    it('previews at once and drops after the name is typed', async () => {
        const drop = vi
            .spyOn(tablesApi, 'drop')
            .mockResolvedValue({ ok: true, table: null });
        const { onDone } = show();
        await screen.findByText(/SELECT 1/);
        expect(tablesApi.preview).toHaveBeenCalledWith(
            '5',
            { action: 'drop', table: 'users' },
            expect.anything(),
        );
        expect(button('Drop table')).toBeDisabled();
        fireEvent.change(screen.getByRole('textbox'), {
            target: { value: 'users' },
        });
        fireEvent.click(button('Drop table'));
        await waitFor(() => expect(onDone).toHaveBeenCalled());
        expect(drop).toHaveBeenCalledWith('5', {
            table: 'users',
            confirm: 'users',
        });
    });

    it('says view for a view, and stays open on an error', async () => {
        vi.spyOn(tablesApi, 'drop').mockRejectedValue(
            new ApiError(422, { error: { message: 'Lock wait timeout' } }),
        );
        const { onDone } = show('view');
        await screen.findByText(/SELECT 1/);
        fireEvent.change(screen.getByRole('textbox'), {
            target: { value: 'users' },
        });
        fireEvent.click(button('Drop view'));
        expect(await screen.findByRole('alert')).toHaveTextContent(
            'Lock wait timeout',
        );
        expect(onDone).not.toHaveBeenCalled();
    });

    it('stays disabled while the preview is pending', async () => {
        vi.mocked(tablesApi.preview).mockReturnValue(new Promise(() => {}));
        show();
        fireEvent.change(screen.getByRole('textbox'), {
            target: { value: 'users' },
        });
        await sleep(400);
        expect(button('Drop table')).toBeDisabled();
    });
});
