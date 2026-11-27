import { TriangleAlert } from 'lucide-react';
import { useId, useRef, useState, type ReactNode } from 'react';
import { toast } from 'sonner';
import {
    ActionError,
    ConfirmReason,
    previewReason,
} from '@/components/databases/action-ui';
import { PreviewPanel } from '@/components/databases/sql-preview';
import type { Preview } from '@/components/databases/use-database-preview';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { actionMessage } from '@/lib/databases-api';
import type { TableActionResult } from '@/lib/tables-api';

type PreviewState = {
    preview: Preview | null;
    error: string | null;
    pending: boolean;
    ready: boolean;
};

/**
 * The shared body of a table action dialog: title, fields, the preview panel, an error line and Cancel / Confirm.
 * Confirm stays disabled until the preview is ready and blocker-free and `blockedReason` is empty; a second submit
 * while one is in flight is ignored.
 */
export function TableDialogFrame({
    title,
    description,
    state,
    blockedReason = '',
    confirmLabel,
    busyLabel,
    destructive = false,
    failure,
    run,
    onClose,
    onDone,
    children,
}: {
    title: string;
    description: string;
    state: PreviewState;
    /** Why Confirm is disabled for a reason the preview doesn't know (a name not typed yet); '' when none. */
    blockedReason?: string;
    confirmLabel: string;
    busyLabel: string;
    destructive?: boolean;
    failure: string;
    run: () => Promise<TableActionResult>;
    onClose: () => void;
    onDone: (result: TableActionResult) => void;
    children: ReactNode;
}) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const inFlight = useRef(false);
    const reasonId = useId();
    const canSubmit = state.ready && blockedReason === '' && !busy;
    const reason =
        previewReason(state.error, state.preview?.blockers) ||
        (state.pending ? 'Waiting for the preview' : '') ||
        blockedReason;

    const submit = () => {
        if (!canSubmit || inFlight.current) return;
        inFlight.current = true;
        setBusy(true);
        setError(null);
        run()
            .then((result) => {
                onClose();
                if (result.warning) toast.warning(result.warning);
                onDone(result);
            })
            .catch((e: unknown) => {
                setError(actionMessage(e, failure));
                inFlight.current = false;
                setBusy(false);
            });
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle className="text-base">{title}</DialogTitle>
                    <DialogDescription className="sr-only">
                        {description}
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="grid gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    {children}
                    <PreviewPanel
                        preview={state.preview}
                        error={state.error}
                        pending={state.pending}
                    />
                    {error && <ActionError>{error}</ActionError>}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <ConfirmReason id={reasonId} text={reason} />
                        <Button
                            type="submit"
                            variant={destructive ? 'destructive' : 'default'}
                            disabled={!canSubmit}
                            aria-describedby={reasonId}
                        >
                            {busy ? busyLabel : confirmLabel}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** A name input with its label; names are sent exactly as typed (no trimming). */
export function NameField({
    label,
    value,
    onChange,
}: {
    label: string;
    value: string;
    onChange: (value: string) => void;
}) {
    const id = useId();
    return (
        <div className="grid gap-1.5">
            <Label htmlFor={id}>{label}</Label>
            <Input
                id={id}
                value={value}
                onChange={(e) => onChange(e.target.value)}
                autoFocus
                autoComplete="off"
                autoCapitalize="off"
                autoCorrect="off"
                spellCheck={false}
                className="font-mono"
            />
        </div>
    );
}

/** The warning box with a "type the name to confirm" input. */
export function TypedConfirm({
    table,
    message,
    value,
    onChange,
}: {
    table: string;
    message: string;
    value: string;
    onChange: (value: string) => void;
}) {
    const id = useId();
    return (
        <div className="grid gap-2 rounded-md border border-warning/40 bg-warning/10 px-3 py-2.5 text-sm">
            <div className="flex items-start gap-2">
                <TriangleAlert
                    className="mt-0.5 size-4 shrink-0 text-warning"
                    aria-hidden
                />
                <p>{message}</p>
            </div>
            <label htmlFor={id} className="text-sm text-muted-foreground">
                Type <span className="font-mono text-foreground">{table}</span>{' '}
                to confirm
            </label>
            <Input
                id={id}
                value={value}
                onChange={(e) => onChange(e.target.value)}
                autoFocus
                autoComplete="off"
                autoCapitalize="off"
                autoCorrect="off"
                spellCheck={false}
                className="h-8 bg-background font-mono"
            />
        </div>
    );
}

/** Empty when the typed text equals the table name, else why Confirm is off. */
export const typeNameReason = (typed: string, table: string): string =>
    typed === table ? '' : 'Type the table name to confirm';
