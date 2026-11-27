import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { pendingKey, usePending } from '@/editing/pending-store';
import { READ_ONLY_REASON } from '@/lib/read-only';
import { tableAdminActions } from '@/lib/tables-api';
import type { DriverValue } from '@/types/connection';
import {
    PENDING_REASON,
    TableContextMenu,
    type TableActions,
    type TableAdminMenu,
} from './table-context-menu';

const actions: TableActions = {
    open: vi.fn(),
    structure: vi.fn(),
    openInSql: vi.fn(),
    showInUniverse: vi.fn(),
};

function show(admin?: Partial<TableAdminMenu> & { driver?: DriverValue }) {
    const full: TableAdminMenu | undefined = admin && {
        driver: 'mysql',
        readOnly: false,
        kind: 'table',
        actions: tableAdminActions(
            admin.driver ?? 'mysql',
            admin.kind ?? 'table',
        ),
        onAction: vi.fn(),
        ...admin,
    };
    render(
        <TableContextMenu
            connectionId="1"
            table="users"
            actions={actions}
            admin={full}
        >
            <div data-testid="row">users</div>
        </TableContextMenu>,
    );
    fireEvent.contextMenu(screen.getByTestId('row'));
    return full;
}

const labels = () => screen.getAllByRole('menuitem').map((e) => e.textContent);

beforeEach(() => usePending.setState({ byTable: {}, errors: {} }));

describe('TableContextMenu admin items', () => {
    it('has none without the admin prop', () => {
        show();
        expect(labels()).not.toContain('Rename…');
    });

    it('lists all five for a MySQL table, in order', () => {
        show({ driver: 'mysql' });
        expect(labels().slice(-5)).toEqual([
            'Rename…',
            'Duplicate…',
            'Properties…',
            'Empty…',
            'Drop…',
        ]);
    });

    it('offers only rename and drop for a MySQL view', () => {
        show({ driver: 'mysql', kind: 'view' });
        expect(labels().slice(-2)).toEqual(['Rename…', 'Drop…']);
        expect(labels()).not.toContain('Duplicate…');
    });

    it('leaves out Properties for a SQLite table and offers only Drop for a SQLite view', () => {
        show({ driver: 'sqlite' });
        expect(labels()).toContain('Empty…');
        expect(labels()).not.toContain('Properties…');
    });

    it('offers only Drop for a SQLite view', () => {
        show({ driver: 'sqlite', kind: 'view' });
        expect(labels().slice(-1)).toEqual(['Drop…']);
        expect(labels()).not.toContain('Rename…');
    });

    it('calls onAction with the action and table', () => {
        const admin = show({ driver: 'pgsql' });
        fireEvent.click(screen.getByRole('menuitem', { name: 'Duplicate…' }));
        expect(admin?.onAction).toHaveBeenCalledWith('duplicate', 'users');
    });

    it('disables every item with the read-only reason on a read-only connection', () => {
        const admin = show({ readOnly: true });
        for (const name of ['Rename…', 'Duplicate…', 'Empty…', 'Drop…']) {
            const item = screen.getByRole('menuitem', { name });
            expect(item).toHaveAttribute('data-disabled');
            expect(item).toHaveAttribute('aria-description', READ_ONLY_REASON);
        }
        fireEvent.click(screen.getByRole('menuitem', { name: 'Drop…' }));
        expect(admin?.onAction).not.toHaveBeenCalled();
    });

    it('disables all but Duplicate while the table has pending changes', () => {
        usePending.setState({
            byTable: {
                [pendingKey('1', 'users')]: {
                    'new:1': { kind: 'new', values: {} },
                } as never,
            },
        });
        show({});
        for (const name of ['Rename…', 'Properties…', 'Empty…', 'Drop…']) {
            const item = screen.getByRole('menuitem', { name });
            expect(item).toHaveAttribute('data-disabled');
            expect(item).toHaveAttribute('aria-description', PENDING_REASON);
        }
        expect(
            screen.getByRole('menuitem', { name: 'Duplicate…' }),
        ).not.toHaveAttribute('data-disabled');
    });
});
