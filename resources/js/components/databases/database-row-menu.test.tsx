import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { DatabaseEntry } from '@/lib/databases-api';
import { DatabaseRowMenu } from './database-row-menu';

const entry = (over: Partial<DatabaseEntry> = {}): DatabaseEntry => ({
    name: 'shop',
    system: false,
    tables: 3,
    bytes: 1,
    openable: true,
    ...over,
});

const handlers = () => ({
    onRename: vi.fn(),
    onCollation: vi.fn(),
    onDrop: vi.fn(),
});

/** Radix menus open on a key, not a click. */
const openMenu = () =>
    fireEvent.keyDown(
        screen.getByRole('button', { name: 'Actions for shop' }),
        { key: 'Enter' },
    );

describe('DatabaseRowMenu', () => {
    it('is absent for system databases', () => {
        const { container } = render(
            <DatabaseRowMenu
                database={entry({ system: true })}
                driver="mysql"
                readOnly={false}
                {...handlers()}
            />,
        );
        expect(container).toBeEmptyDOMElement();
    });

    it('is absent for names DBZuper cannot open', () => {
        const { container } = render(
            <DatabaseRowMenu
                database={entry({ openable: false })}
                driver="mysql"
                readOnly={false}
                {...handlers()}
            />,
        );
        expect(container).toBeEmptyDOMElement();
    });

    it('offers rename, collation and drop on MySQL and calls the handlers', () => {
        const h = handlers();
        render(
            <DatabaseRowMenu
                database={entry()}
                driver="mysql"
                readOnly={false}
                {...h}
            />,
        );
        openMenu();
        fireEvent.click(screen.getByRole('menuitem', { name: /Rename/ }));
        expect(h.onRename).toHaveBeenCalled();
        openMenu();
        fireEvent.click(
            screen.getByRole('menuitem', { name: /Change collation/ }),
        );
        expect(h.onCollation).toHaveBeenCalled();
        openMenu();
        fireEvent.click(screen.getByRole('menuitem', { name: /Drop/ }));
        expect(h.onDrop).toHaveBeenCalled();
    });

    it('offers change collation on MariaDB too', () => {
        render(
            <DatabaseRowMenu
                database={entry()}
                driver="mariadb"
                readOnly={false}
                {...handlers()}
            />,
        );
        openMenu();
        expect(
            screen.getByRole('menuitem', { name: /Change collation/ }),
        ).toBeInTheDocument();
    });

    it('has no change collation on PostgreSQL', () => {
        render(
            <DatabaseRowMenu
                database={entry()}
                driver="pgsql"
                readOnly={false}
                {...handlers()}
            />,
        );
        openMenu();
        expect(screen.getByRole('menuitem', { name: /Rename/ })).toBeVisible();
        expect(
            screen.queryByRole('menuitem', { name: /Change collation/ }),
        ).toBeNull();
    });

    it('shows every item disabled with the reason when read-only', () => {
        const h = handlers();
        render(
            <DatabaseRowMenu
                database={entry()}
                driver="mysql"
                readOnly
                {...h}
            />,
        );
        openMenu();
        const items = screen.getAllByRole('menuitem');
        expect(items).toHaveLength(3);
        for (const item of items) {
            expect(item).toHaveAttribute('aria-disabled', 'true');
            fireEvent.click(item);
        }
        expect(
            screen.getByText('This connection is read-only'),
        ).toBeInTheDocument();
        expect(h.onRename).not.toHaveBeenCalled();
        expect(h.onCollation).not.toHaveBeenCalled();
        expect(h.onDrop).not.toHaveBeenCalled();
    });
});
