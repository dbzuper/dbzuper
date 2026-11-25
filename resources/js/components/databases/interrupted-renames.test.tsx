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
    definitions_database: 'shop',
    contents: [
        { name: 'shop', exists: true, objects: { views: ['v'] } },
        { name: 'shop_v2', exists: true, objects: { tables: ['orders'] } },
    ],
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
        expect(screen.getByText(/Completed steps 1–3/)).toBeInTheDocument();
        expect(screen.getByText('Views: v')).toBeInTheDocument();
        expect(screen.getByText('Tables: orders')).toBeInTheDocument();
        expect(
            screen.getByText('Definitions to recreate in shop'),
        ).toBeInTheDocument();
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
                        error: 'Step 6 (Create view shop_v2.v): boom; undo of step 4 (Move 1 table to shop_v2) failed: gone; step 5 was undone',
                        definitions_sql: null,
                    }),
                ]}
                onChanged={() => {}}
            />,
        );
        expect(
            screen.getByText(
                /The undo of step 4 \(Move 1 table to shop_v2\) failed\./,
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(/undo of step 4/, { selector: '.font-mono' }),
        ).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Copy' })).toBeNull();
    });

    it('says when one step had completed, or none', () => {
        const { rerender } = render(
            <InterruptedRenames
                connectionId={5}
                renames={[problem({ step: 1 })]}
                onChanged={() => {}}
            />,
        );
        expect(screen.getByText(/Completed step 1\./)).toBeInTheDocument();
        rerender(
            <InterruptedRenames
                connectionId={5}
                renames={[problem({ step: 0 })]}
                onChanged={() => {}}
            />,
        );
        expect(screen.getByText(/No step had completed\./)).toBeInTheDocument();
    });

    it('shows a database that does not exist, and when the server could not be read', () => {
        const { rerender } = render(
            <InterruptedRenames
                connectionId={5}
                renames={[
                    problem({
                        contents: [
                            { name: 'shop', exists: false, objects: {} },
                            { name: 'shop_v2', exists: true, objects: {} },
                        ],
                    }),
                ]}
                onChanged={() => {}}
            />,
        );
        expect(screen.getByText('Does not exist')).toBeInTheDocument();
        expect(screen.getByText('Exists')).toBeInTheDocument();
        rerender(
            <InterruptedRenames
                connectionId={5}
                renames={[problem({ contents: null })]}
                onChanged={() => {}}
            />,
        );
        expect(
            screen.getByText(/couldn't read what each database holds/),
        ).toBeInTheDocument();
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
