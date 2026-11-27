import { useEffect, useRef, useState } from 'react';
import { actionMessage, databasesApi } from '@/lib/databases-api';
import type { DatabasePreview, PreviewInput } from '@/lib/databases-api';

export const PREVIEW_DEBOUNCE_MS = 300;

/** What every action preview carries. */
export type Preview = {
    sql: string[];
    blockers: string[];
    warnings: string[];
};

type Result<P> = {
    key: string;
    preview: P | null;
    error: string | null;
};

/**
 * The server's preview of an action, fetched 300 ms after the input last changed. A response to an older input is
 * dropped: only the result for the current input is ever returned. `input` null means nothing to preview yet.
 */
export function usePreview<I, P extends Preview = Preview>(
    fetch: (input: I, signal: AbortSignal) => Promise<P>,
    input: I | null,
    scope: string | number = '',
) {
    const key = input === null ? null : JSON.stringify(input);
    const [result, setResult] = useState<Result<P> | null>(null);
    const fetchRef = useRef(fetch);
    fetchRef.current = fetch;

    useEffect(() => {
        if (key === null) return;
        const controller = new AbortController();
        const timer = setTimeout(() => {
            fetchRef
                .current(JSON.parse(key) as I, controller.signal)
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
    }, [scope, key]);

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

/** The preview of a database action. */
export function useDatabasePreview(
    connectionId: number,
    input: PreviewInput | null,
) {
    return usePreview<PreviewInput, DatabasePreview>(
        (i, signal) => databasesApi.preview(connectionId, i, signal),
        input,
        connectionId,
    );
}
