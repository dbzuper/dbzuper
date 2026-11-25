import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { databasesApi } from '@/lib/databases-api';
import type { DatabaseOptions } from '@/lib/databases-api';
import { ApiError } from '@/lib/http';
import type { ConnectionSummary } from '@/types/connection';
import { CollationDialog } from './collation-dialog';

const connection = { id: 5, ref: '5', driver: 'mysql' } as ConnectionSummary;

const options: DatabaseOptions = {
    charsets: [
        {
            name: 'utf8mb4',
            default_collation: 'utf8mb4_0900_ai_ci',
            collations: ['utf8mb4_0900_ai_ci', 'utf8mb4_bin'],
        },
    ],
    defaults: { charset: 'utf8mb4', collation: 'utf8mb4_0900_ai_ci' },
    current: { charset: 'utf8mb4', collation: 'utf8mb4_bin' },
    supports_collation: true,
};

function show(onChanged = vi.fn(), onOpenChange = vi.fn()) {
    render(
        <CollationDialog
            connection={connection}
            database="shop"
            open
            onOpenChange={onOpenChange}
            onChanged={onChanged}
        />,
    );
    return { onChanged, onOpenChange };
}

beforeEach(() => {
    vi.spyOn(databasesApi, 'options').mockResolvedValue(options);
    vi.spyOn(databasesApi, 'preview').mockResolvedValue({
        sql: ['SET SESSION lock_wait_timeout = 10', 'ALTER DATABASE `shop`'],
        blockers: [],
        warnings: [],
        inventory: null,
        steps: null,
    });
});
afterEach(() => vi.restoreAllMocks());

describe('CollationDialog', () => {
    it("is pre-filled with the database's own collation and says existing tables keep theirs", async () => {
        show();
        expect(await screen.findByLabelText('Collation')).toHaveTextContent(
            'utf8mb4_bin',
        );
        expect(screen.getByLabelText('Character set')).toHaveTextContent(
            'utf8mb4',
        );
        expect(databasesApi.options).toHaveBeenCalledWith(5, 'shop');
        expect(
            screen.getByText('Existing tables keep their collation.'),
        ).toBeInTheDocument();
    });

    it('previews and applies the change', async () => {
        const change = vi.spyOn(databasesApi, 'collation').mockResolvedValue({
            name: 'shop',
            charset: 'utf8mb4',
            collation: 'utf8mb4_bin',
        });
        const { onChanged, onOpenChange } = show();
        expect(
            await screen.findByText(/ALTER DATABASE `shop`/),
        ).toBeInTheDocument();
        expect(databasesApi.preview).toHaveBeenCalledWith(
            5,
            {
                action: 'collation',
                name: 'shop',
                charset: 'utf8mb4',
                collation: 'utf8mb4_bin',
            },
            expect.anything(),
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'Change collation' }),
        );
        await waitFor(() => expect(onChanged).toHaveBeenCalled());
        expect(change).toHaveBeenCalledWith(
            5,
            'shop',
            'utf8mb4',
            'utf8mb4_bin',
        );
        expect(onOpenChange).toHaveBeenCalledWith(false);
    });

    it('retries a failed options fetch', async () => {
        vi.mocked(databasesApi.options).mockRejectedValueOnce(
            new ApiError(500, { message: 'Options broke' }),
        );
        show();
        expect(await screen.findByText('Options broke')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Retry' }));
        expect(await screen.findByLabelText('Collation')).toHaveTextContent(
            'utf8mb4_bin',
        );
    });
});
