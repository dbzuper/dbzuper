import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/http';
import { tablesApi } from '@/lib/tables-api';
import type { TableOptions, TablePreview } from '@/lib/tables-api';
import type { ConnectionSummary } from '@/types/connection';
import { TablePropertiesDialog } from './table-properties-dialog';

// The real pickers are Radix selects; a stub keeps the test on the dialog's own logic.
vi.mock('@/components/databases/collation-fields', () => ({
    CollationFields: ({
        collation,
        onChange,
    }: {
        collation: string;
        onChange: (charset: string, collation: string) => void;
    }) => (
        <button
            type="button"
            onClick={() => onChange('latin1', 'latin1_swedish_ci')}
        >
            pick latin1 (now {collation})
        </button>
    ),
}));

const connection = {
    id: 5,
    ref: '5',
    driver: 'mysql',
    read_only: false,
} as ConnectionSummary;
const pg = { ...connection, driver: 'pgsql' } as ConnectionSummary;

const preview = (over: Partial<TablePreview> = {}): TablePreview => ({
    sql: ['ALTER TABLE `users` COMMENT = "x"'],
    blockers: [],
    warnings: [],
    ...over,
});
const mysqlOptions: TableOptions = {
    kind: 'table',
    actions: ['properties'],
    properties: {
        engine: 'InnoDB',
        charset: 'utf8mb4',
        collation: 'utf8mb4_general_ci',
        auto_increment: 42,
        auto_increment_column: 'id',
        comment: 'People',
        editable: ['engine', 'collation', 'auto_increment', 'comment'],
    },
    engines: ['InnoDB', 'MyISAM'],
    charsets: [
        {
            name: 'utf8mb4',
            default_collation: 'utf8mb4_general_ci',
            collations: ['utf8mb4_general_ci'],
        },
        {
            name: 'latin1',
            default_collation: 'latin1_swedish_ci',
            collations: ['latin1_swedish_ci'],
        },
    ],
    row_estimate: null,
    size_bytes: null,
    not_copied: [],
};
const pgOptions: TableOptions = {
    ...mysqlOptions,
    properties: {
        engine: null,
        charset: null,
        collation: null,
        auto_increment: 7,
        auto_increment_column: 'id',
        comment: null,
        editable: ['comment', 'auto_increment'],
    },
    engines: [],
    charsets: [],
};

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));
const button = (name: string | RegExp) => screen.getByRole('button', { name });

function show(conn = connection) {
    const onClose = vi.fn();
    const onDone = vi.fn();
    render(
        <TablePropertiesDialog
            connection={conn}
            table="users"
            onClose={onClose}
            onDone={onDone}
        />,
    );
    return { onClose, onDone };
}

beforeEach(() => {
    vi.spyOn(tablesApi, 'preview').mockResolvedValue(preview());
    vi.spyOn(tablesApi, 'options').mockResolvedValue(mysqlOptions);
    vi.spyOn(tablesApi, 'properties').mockResolvedValue({
        ok: true,
        table: 'users',
    });
});
afterEach(() => vi.restoreAllMocks());

describe('TablePropertiesDialog', () => {
    it('shows the MySQL fields prefilled with the current values', async () => {
        show();
        expect(
            await screen.findByLabelText('Storage engine'),
        ).toHaveTextContent('InnoDB');
        expect(screen.getByLabelText(/Next auto-increment/)).toHaveValue(42);
        expect(
            screen.getByLabelText(/Next auto-increment/),
        ).toHaveAccessibleName(/id/);
        expect(screen.getByLabelText('Comment')).toHaveValue('People');
        expect(screen.getByLabelText('Comment')).toHaveAttribute(
            'maxlength',
            '2048',
        );
        expect(
            screen.getByLabelText('Convert existing text columns'),
        ).toBeChecked();
        expect(button('Apply')).toBeDisabled();
        await sleep(400);
        expect(tablesApi.preview).not.toHaveBeenCalled();
    });

    it('shows only the comment and the ID counter on PostgreSQL', async () => {
        vi.mocked(tablesApi.options).mockResolvedValue(pgOptions);
        show(pg);
        expect(await screen.findByLabelText('Comment')).toHaveValue('');
        expect(screen.getByLabelText(/Next ID value/)).toHaveValue(7);
        expect(screen.queryByLabelText('Storage engine')).toBeNull();
        expect(screen.queryByText(/Convert existing/)).toBeNull();
    });

    it('sends only the comment when only the comment changed', async () => {
        const { onClose, onDone } = show();
        const box = await screen.findByLabelText('Comment');
        fireEvent.change(box, { target: { value: 'Customers' } });
        await waitFor(() =>
            expect(tablesApi.preview).toHaveBeenCalledWith(
                '5',
                {
                    action: 'properties',
                    table: 'users',
                    changes: { comment: 'Customers' },
                },
                expect.anything(),
            ),
        );
        await waitFor(() => expect(button('Apply')).toBeEnabled());
        fireEvent.click(button('Apply'));
        await waitFor(() => expect(onDone).toHaveBeenCalled());
        expect(tablesApi.properties).toHaveBeenCalledWith('5', {
            table: 'users',
            changes: { comment: 'Customers' },
        });
        expect(onClose).toHaveBeenCalled();
    });

    it('goes back to disabled when a change is reverted', async () => {
        show();
        const box = await screen.findByLabelText('Comment');
        fireEvent.change(box, { target: { value: 'Customers' } });
        fireEvent.change(box, { target: { value: 'People' } });
        await sleep(400);
        expect(button('Apply')).toBeDisabled();
    });

    it('sends convert false when unchecked, with the warning from the server', async () => {
        vi.mocked(tablesApi.preview).mockResolvedValue(
            preview({ warnings: ['Existing columns keep their collation'] }),
        );
        show();
        fireEvent.click(await screen.findByText(/pick latin1/));
        fireEvent.click(screen.getByLabelText('Convert existing text columns'));
        await waitFor(() =>
            expect(tablesApi.preview).toHaveBeenLastCalledWith(
                '5',
                {
                    action: 'properties',
                    table: 'users',
                    changes: {
                        charset: 'latin1',
                        collation: 'latin1_swedish_ci',
                        convert: false,
                    },
                },
                expect.anything(),
            ),
        );
        expect(
            await screen.findByText('Existing columns keep their collation'),
        ).toBeInTheDocument();
    });

    it('sends the auto-increment as a number', async () => {
        show();
        fireEvent.change(await screen.findByLabelText(/Next auto-increment/), {
            target: { value: '100' },
        });
        await waitFor(() =>
            expect(tablesApi.preview).toHaveBeenCalledWith(
                '5',
                {
                    action: 'properties',
                    table: 'users',
                    changes: { auto_increment: 100 },
                },
                expect.anything(),
            ),
        );
    });

    it('shows a failed save and keeps the dialog open', async () => {
        vi.mocked(tablesApi.properties).mockRejectedValue(
            new ApiError(422, { message: 'Nope' }),
        );
        const { onClose } = show();
        fireEvent.change(await screen.findByLabelText('Comment'), {
            target: { value: 'x' },
        });
        await waitFor(() => expect(button('Apply')).toBeEnabled());
        fireEvent.click(button('Apply'));
        expect(await screen.findByText('Nope')).toBeInTheDocument();
        expect(onClose).not.toHaveBeenCalled();
    });

    it('offers Retry when the options fail', async () => {
        vi.mocked(tablesApi.options).mockRejectedValueOnce(
            new ApiError(500, { message: 'Down' }),
        );
        show();
        expect(await screen.findByText('Down')).toBeInTheDocument();
        fireEvent.click(button('Retry'));
        expect(await screen.findByLabelText('Comment')).toBeInTheDocument();
        expect(tablesApi.options).toHaveBeenCalledTimes(2);
    });
});
