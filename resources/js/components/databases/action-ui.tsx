import { Button } from '@/components/ui/button';

/** A failed action's message, announced to screen readers. */
export function ActionError({ children }: { children: string }) {
    return (
        <p
            role="alert"
            className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm whitespace-pre-wrap text-destructive"
        >
            {children}
        </p>
    );
}

/** The options fetch failed: the message and a way to try again. */
export function OptionsError({
    message,
    onRetry,
}: {
    message: string;
    onRetry: () => void;
}) {
    return (
        <div className="flex items-center gap-2 text-xs text-destructive">
            <span>{message}</span>
            <Button type="button" variant="outline" size="sm" onClick={onRetry}>
                Retry
            </Button>
        </div>
    );
}

/** Why Confirm is disabled, for the button's aria-describedby (empty when nothing stands in the way). */
export function ConfirmReason({ id, text }: { id: string; text: string }) {
    return (
        <span id={id} hidden>
            {text}
        </span>
    );
}

/** The first thing the preview says against going ahead, or an empty string. */
export function previewReason(
    error: string | null,
    blockers: string[] | undefined,
): string {
    return error ?? blockers?.[0] ?? '';
}
