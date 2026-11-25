import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { databasesApi } from '@/lib/databases-api';
import type { RenameProblem } from '@/lib/databases-api';
import { InterruptedRenames } from './interrupted-renames';

const problem = (over: Partial<RenameProblem> = {}): RenameProblem => ({
    id: 7,
    old_name: 'shop',
    new_name: 'shop_v2',
    status: 'interrupted',
    step: 3,
    error: null,
    definitions_sql: '-- view v\nCREATE VIEW v AS SELECT 1;',
    ...over,
});

afterEach(() => vi.restoreAllMocks());

describe('InterruptedRenames', () => {
    it('renders nothing without problems', () => {
        const { container } = render(
            <InterruptedRenames
                connectionId={5}
                renames={[]}
                onChanged={() => {}}
            />,
        );
        expect(container).toBeEmptyDOMElement();
    });

    it('shows the names and step, and copies the definitions', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        Object.defineProperty(navigator, 'clipboard', {
            value: { writeText },
            configurable: true,
        });
        render(
            <InterruptedRenames
                connectionId={5}
                renames={[problem()]}
                onChanged={() => {}}
            />,
        );
        expect(screen.getByText(/shop → shop_v2/)).toBeInTheDocument();
        expect(screen.getByText(/stopped at step 3/i)).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Copy' }));
        await waitFor(() =>
            expect(writeText).toHaveBeenCalledWith(
                '-- view v\nCREATE VIEW v AS SELECT 1;',
            ),
        );
    });

    it('says when the undo failed and shows the error', () => {
        render(
            <InterruptedRenames
                connectionId={5}
                renames={[
                    problem({
                        status: 'undo_failed',
                        error: 'undo broke',
                        definitions_sql: null,
                    }),
                ]}
                onChanged={() => {}}
            />,
        );
        expect(screen.getByText(/undo failed/i)).toBeInTheDocument();
        expect(screen.getByText('undo broke')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Copy' })).toBeNull();
    });

    it('dismisses through the API and reloads', async () => {
        const dismiss = vi
            .spyOn(databasesApi, 'dismissRename')
            .mockResolvedValue(undefined);
        const onChanged = vi.fn();
        render(
            <InterruptedRenames
                connectionId={5}
                renames={[problem()]}
                onChanged={onChanged}
            />,
        );
        fireEvent.click(screen.getByRole('button', { name: 'Dismiss' }));
        await waitFor(() => expect(onChanged).toHaveBeenCalled());
        expect(dismiss).toHaveBeenCalledWith(5, 7);
    });

    it("says when the clipboard can't be written", async () => {
        Object.defineProperty(navigator, 'clipboard', {
            value: { writeText: vi.fn().mockRejectedValue(new Error('no')) },
            configurable: true,
        });
        render(
            <InterruptedRenames
                connectionId={5}
                renames={[problem()]}
                onChanged={() => {}}
            />,
        );
        fireEvent.click(screen.getByRole('button', { name: 'Copy' }));
        expect(
            await screen.findByRole('button', { name: "Couldn't copy" }),
        ).toBeInTheDocument();
    });
});
