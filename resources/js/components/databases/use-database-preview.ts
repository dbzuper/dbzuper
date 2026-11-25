import { useEffect, useState } from 'react';
import { actionMessage, databasesApi } from '@/lib/databases-api';
import type { DatabasePreview, PreviewInput } from '@/lib/databases-api';

export const PREVIEW_DEBOUNCE_MS = 300;

type Result = {
    key: string;
    preview: DatabasePreview | null;
    error: string | null;
};

/**
 * The server's preview of an action, fetched 300 ms after the input last changed. A response to an older input is
 * dropped: only the result for the current input is ever returned. `input` null means nothing to preview yet.
 */
export function useDatabasePreview(
    connectionId: number,
    input: PreviewInput | null,
) {
    const key = input === null ? null : JSON.stringify(input);
    const [result, setResult] = useState<Result | null>(null);

    useEffect(() => {
        if (key === null) return;
        const controller = new AbortController();
        const timer = setTimeout(() => {
            databasesApi
                .preview(
                    connectionId,
                    JSON.parse(key) as PreviewInput,
                    controller.signal,
                )
                .then((preview) => {
                    if (!controller.signal.aborted)
                        setResult({ key, preview, error: null });
                })
                .catch((e: unknown) => {
                    if (!controller.signal.aborted)
                        setResult({
                            key,
                            preview: null,
                            error: actionMessage(
                                e,
                                "Couldn't preview this change.",
                            ),
                        });
                });
        }, PREVIEW_DEBOUNCE_MS);
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [connectionId, key]);

    const current = key !== null && result?.key === key ? result : null;
    return {
        preview: current?.preview ?? null,
        error: current?.error ?? null,
        /** True from a change of input until its preview (or its error) arrives. */
        pending: key !== null && current === null,
        /** The preview is in for the current input and nothing blocks the action. */
        ready:
            current !== null &&
            current.error === null &&
            current.preview !== null &&
            current.preview.blockers.length === 0,
    };
}
