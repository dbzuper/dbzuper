import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { databasesApi } from '@/lib/databases-api';
import type { DatabasePreview } from '@/lib/databases-api';
import { ApiError } from '@/lib/http';
import type { ConnectionSummary } from '@/types/connection';
import { DropDatabaseDialog } from './drop-database-dialog';

const connection = { id: 5, ref: '5', driver: 'mysql' } as ConnectionSummary;

const preview = (over: Partial<DatabasePreview> = {}): DatabasePreview => ({
    sql: ['SET SESSION lock_wait_timeout = 10', 'DROP DATABASE `shop`'],
    blockers: [],
    warnings: [],
    inventory: null,
    steps: null,
    ...over,
});

function show(onChanged = vi.fn(), onOpenChange = vi.fn()) {
    render(
        <DropDatabaseDialog
            connection={connection}
            database="shop"
            open
            onOpenChange={onOpenChange}
            onChanged={onChanged}
        />,
    );
    return { onChanged, onOpenChange };
}

const confirmBox = () => screen.getByLabelText('Type shop to confirm');
const dropButton = () => screen.getByRole('button', { name: 'Drop database' });

beforeEach(() => {
    vi.spyOn(databasesApi, 'preview').mockResolvedValue(preview());
});
afterEach(() => vi.restoreAllMocks());

describe('DropDatabaseDialog', () => {
    it('previews the drop and shows warnings', async () => {
        vi.mocked(databasesApi.preview).mockResolvedValue(
            preview({ warnings: ['2 other sessions are connected'] }),
        );
        show();
        expect(
            await screen.findByText(/DROP DATABASE `shop`/),
        ).toBeInTheDocument();
        expect(
            screen.getByText('2 other sessions are connected'),
        ).toBeInTheDocument();
        expect(databasesApi.preview).toHaveBeenCalledWith(
            5,
            { action: 'drop', name: 'shop' },
            expect.anything(),
        );
    });

    it('enables Drop only when the typed name matches exactly', async () => {
        show();
        await screen.findByText(/DROP DATABASE/);
        expect(dropButton()).toBeDisabled();
        fireEvent.change(confirmBox(), { target: { value: 'Shop' } });
        expect(dropButton()).toBeDisabled();
        fireEvent.change(confirmBox(), { target: { value: 'shop ' } });
        expect(dropButton()).toBeDisabled();
        fireEvent.change(confirmBox(), { target: { value: 'shop' } });
        expect(dropButton()).toBeEnabled();
    });

    it('stays disabled while a blocker stands', async () => {
        vi.mocked(databasesApi.preview).mockResolvedValue(
            preview({ blockers: ['1 other session is connected to shop'] }),
        );
        show();
        await screen.findByText('1 other session is connected to shop');
        fireEvent.change(confirmBox(), { target: { value: 'shop' } });
        expect(dropButton()).toBeDisabled();
    });

    it('drops, closes and reloads', async () => {
        const drop = vi
            .spyOn(databasesApi, 'drop')
            .mockResolvedValue({ name: 'shop' });
        const { onChanged, onOpenChange } = show();
        await screen.findByText(/DROP DATABASE/);
        fireEvent.change(confirmBox(), { target: { value: 'shop' } });
        fireEvent.click(dropButton());
        await waitFor(() => expect(onChanged).toHaveBeenCalled());
        expect(drop).toHaveBeenCalledWith(5, 'shop', 'shop');
        expect(onOpenChange).toHaveBeenCalledWith(false);
    });

    it('shows the failure and stays open', async () => {
        vi.spyOn(databasesApi, 'drop').mockRejectedValue(
            new ApiError(422, {
                error: { kind: 'unknown', message: 'Lock wait timeout' },
            }),
        );
        const { onChanged } = show();
        await screen.findByText(/DROP DATABASE/);
        fireEvent.change(confirmBox(), { target: { value: 'shop' } });
        fireEvent.click(dropButton());
        expect(await screen.findByRole('alert')).toHaveTextContent(
            'Lock wait timeout',
        );
        expect(onChanged).not.toHaveBeenCalled();
    });
});
