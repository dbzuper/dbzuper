import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { databasesApi } from '@/lib/databases-api';
import type { DatabasePreview } from '@/lib/databases-api';
import { ApiError } from '@/lib/http';
import type { ConnectionSummary } from '@/types/connection';
import { DropDatabaseDialog } from './drop-database-dialog';

const toastMock = vi.hoisted(() => ({ warning: vi.fn() }));
vi.mock('sonner', () => ({ toast: toastMock }));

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
afterEach(() => {
    vi.restoreAllMocks();
    toastMock.warning.mockReset();
});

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
        await screen.findAllByText('1 other session is connected to shop');
        fireEvent.change(confirmBox(), { target: { value: 'shop' } });
        expect(dropButton()).toBeDisabled();
    });

    it('drops, closes and reloads', async () => {
        const drop = vi
            .spyOn(databasesApi, 'drop')
            .mockResolvedValue({ name: 'shop', warning: null });
        const { onChanged, onOpenChange } = show();
        await screen.findByText(/DROP DATABASE/);
        fireEvent.change(confirmBox(), { target: { value: 'shop' } });
        fireEvent.click(dropButton());
        await waitFor(() => expect(onChanged).toHaveBeenCalled());
        expect(drop).toHaveBeenCalledWith(5, 'shop', 'shop');
        expect(onOpenChange).toHaveBeenCalledWith(false);
        expect(toastMock.warning).not.toHaveBeenCalled();
    });

    it("warns when DBZuper couldn't clear its own data", async () => {
        vi.spyOn(databasesApi, 'drop').mockResolvedValue({
            name: 'shop',
            warning: "DBZuper couldn't clear its saved layout",
        });
        const { onChanged } = show();
        await screen.findByText(/DROP DATABASE/);
        fireEvent.change(confirmBox(), { target: { value: 'shop' } });
        fireEvent.click(dropButton());
        await waitFor(() => expect(onChanged).toHaveBeenCalled());
        expect(toastMock.warning).toHaveBeenCalledWith(
            "DBZuper couldn't clear its saved layout",
        );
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

    it('keeps Drop disabled while the preview is pending', async () => {
        vi.mocked(databasesApi.preview).mockReturnValue(new Promise(() => {}));
        show();
        fireEvent.change(confirmBox(), { target: { value: 'shop' } });
        await new Promise((r) => setTimeout(r, 400));
        expect(dropButton()).toBeDisabled();
    });

    it('keeps Drop disabled, with the reason, when the preview failed', async () => {
        vi.mocked(databasesApi.preview).mockRejectedValue(
            new ApiError(500, { message: 'Preview broke' }),
        );
        show();
        fireEvent.change(confirmBox(), { target: { value: 'shop' } });
        const alert = await screen.findByRole('alert');
        expect(alert).toHaveTextContent('Preview broke');
        expect(dropButton()).toBeDisabled();
        const reason = document.getElementById(
            dropButton().getAttribute('aria-describedby') ?? '',
        );
        expect(reason).toHaveTextContent('Preview broke');
    });

    it('points the disabled button at what is missing', async () => {
        show();
        await screen.findByText(/DROP DATABASE/);
        const reason = () =>
            document.getElementById(
                dropButton().getAttribute('aria-describedby') ?? '',
            );
        expect(reason()).toHaveTextContent('Type the database name to confirm');
    });

    it('drops once on a double click', async () => {
        const drop = vi
            .spyOn(databasesApi, 'drop')
            .mockReturnValue(new Promise(() => {}));
        show();
        await screen.findByText(/DROP DATABASE/);
        fireEvent.change(confirmBox(), { target: { value: 'shop' } });
        fireEvent.submit(confirmBox().closest('form')!);
        fireEvent.submit(confirmBox().closest('form')!);
        expect(drop).toHaveBeenCalledTimes(1);
    });
});
