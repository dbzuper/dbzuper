import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useBrowse } from '@/browse/browse-store';
import { usePins } from '@/browse/pins-store';
import { useTableReload } from '@/browse/table-reload';
import { tablesApi } from '@/lib/tables-api';
import type { ConnectionSummary } from '@/types/connection';
import { makeSnapshot } from '@/universe/__fixtures__/snapshot';
import {
    TableAdminDialogs,
    type TableAdminRequest,
} from './table-admin-dialogs';

const connection = {
    id: 5,
    ref: '5',
    driver: 'mysql',
    read_only: false,
} as ConnectionSummary;
const snapshot = makeSnapshot([{ name: 'users' }, { name: 'orders' }]);

const load = vi.fn();
const realLoad = usePins.getState().load;
function show(request: TableAdminRequest) {
    const onClose = vi.fn();
    const onRefresh = vi.fn().mockResolvedValue(undefined);
    render(
        <TableAdminDialogs
            connection={connection}
            snapshot={snapshot}
            request={request}
            onClose={onClose}
            onRefresh={onRefresh}
        />,
    );
    return { onClose, onRefresh };
}

beforeEach(() => {
    useBrowse.setState({ byConnection: {} });
    useTableReload.setState({ ticks: {} });
    usePins.setState({ load });
    vi.spyOn(tablesApi, 'preview').mockResolvedValue({
        sql: ['SELECT 1'],
        blockers: [],
        warnings: [],
    });
    vi.spyOn(tablesApi, 'options').mockResolvedValue({
        kind: 'table',
        actions: [],
        properties: null,
        engines: [],
        charsets: [],
        row_estimate: null,
        size_bytes: null,
        not_copied: [],
    });
});
afterEach(() => {
    usePins.setState({ load: realLoad });
    vi.restoreAllMocks();
    load.mockReset();
});

describe('TableAdminDialogs', () => {
    it('renders nothing without a request', () => {
        const { container } = render(
            <TableAdminDialogs
                connection={connection}
                snapshot={snapshot}
                request={null}
                onClose={vi.fn()}
                onRefresh={vi.fn()}
            />,
        );
        expect(container).toBeEmptyDOMElement();
    });

    it('rename: moves the open tab, refreshes and reloads pins', async () => {
        useBrowse.getState().openTable('5', 'users', { mode: 'permanent' });
        vi.spyOn(tablesApi, 'rename').mockResolvedValue({
            ok: true,
            table: 'people',
        });
        const { onClose, onRefresh } = show({
            action: 'rename',
            table: 'users',
        });
        fireEvent.change(screen.getByLabelText('New name'), {
            target: { value: 'people' },
        });
        await screen.findByText(/SELECT 1/);
        fireEvent.click(screen.getByRole('button', { name: 'Rename' }));
        await waitFor(() => expect(load).toHaveBeenCalledWith('5'));
        expect(onClose).toHaveBeenCalled();
        expect(onRefresh).toHaveBeenCalled();
        const tab = useBrowse
            .getState()
            .get('5')
            .tabs.find((t) => t.kind === 'table');
        expect(tab?.kind === 'table' && tab.table).toBe('people');
    });

    it('drop: closes every tab of the dropped table and keeps others', async () => {
        useBrowse.getState().openTable('5', 'users', { mode: 'permanent' });
        useBrowse.getState().openNewView('5', 'users');
        useBrowse.getState().openTable('5', 'orders', { mode: 'permanent' });
        vi.spyOn(tablesApi, 'drop').mockResolvedValue({
            ok: true,
            table: null,
        });
        show({ action: 'drop', table: 'users' });
        await screen.findByText(/SELECT 1/);
        fireEvent.change(screen.getByRole('textbox'), {
            target: { value: 'users' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Drop table' }));
        await waitFor(() => expect(load).toHaveBeenCalled());
        const tables = useBrowse
            .getState()
            .get('5')
            .tabs.flatMap((t) => (t.kind === 'table' ? [t.table] : []));
        expect(tables).toEqual(['orders']);
    });

    it('drop: refreshes and reloads pins', async () => {
        vi.spyOn(tablesApi, 'drop').mockResolvedValue({
            ok: true,
            table: null,
        });
        const { onRefresh } = show({ action: 'drop', table: 'users' });
        await screen.findByText(/SELECT 1/);
        fireEvent.change(screen.getByRole('textbox'), {
            target: { value: 'users' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Drop table' }));
        await waitFor(() => expect(load).toHaveBeenCalledWith('5'));
        expect(onRefresh).toHaveBeenCalled();
    });

    it('duplicate: refreshes then opens the copy', async () => {
        vi.spyOn(tablesApi, 'duplicate').mockResolvedValue({
            ok: true,
            table: 'users_copy',
        });
        const { onRefresh } = show({ action: 'duplicate', table: 'users' });
        await screen.findByText(/SELECT 1/);
        await waitFor(() =>
            expect(
                screen.getByRole('button', { name: 'Duplicate' }),
            ).toBeEnabled(),
        );
        fireEvent.click(screen.getByRole('button', { name: 'Duplicate' }));
        await waitFor(() =>
            expect(
                useBrowse
                    .getState()
                    .get('5')
                    .tabs.some(
                        (t) => t.kind === 'table' && t.table === 'users_copy',
                    ),
            ).toBe(true),
        );
        expect(onRefresh).toHaveBeenCalled();
    });

    it('empty: refreshes and bumps the table reload tick', async () => {
        vi.spyOn(tablesApi, 'empty').mockResolvedValue({
            ok: true,
            table: 'users',
        });
        const { onRefresh } = show({ action: 'empty', table: 'users' });
        await screen.findByText(/SELECT 1/);
        fireEvent.change(screen.getByRole('textbox'), {
            target: { value: 'users' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Empty table' }));
        await waitFor(() =>
            expect(useTableReload.getState().ticks['5:users']).toBe(1),
        );
        expect(onRefresh).toHaveBeenCalled();
    });

    it('properties: refreshes the schema after applying', async () => {
        vi.mocked(tablesApi.options).mockResolvedValue({
            kind: 'table',
            actions: ['properties'],
            properties: {
                engine: null,
                charset: null,
                collation: null,
                auto_increment: null,
                auto_increment_column: null,
                comment: '',
                editable: ['comment'],
            },
            engines: [],
            charsets: [],
            row_estimate: null,
            size_bytes: null,
            not_copied: [],
        });
        vi.spyOn(tablesApi, 'properties').mockResolvedValue({
            ok: true,
            table: 'users',
        });
        const { onRefresh, onClose } = show({
            action: 'properties',
            table: 'users',
        });
        fireEvent.change(await screen.findByLabelText('Comment'), {
            target: { value: 'hello' },
        });
        const apply = screen.getByRole('button', { name: 'Apply' });
        await waitFor(() => expect(apply).toBeEnabled());
        fireEvent.click(apply);
        await waitFor(() => expect(onRefresh).toHaveBeenCalled());
        expect(onClose).toHaveBeenCalled();
    });
});
