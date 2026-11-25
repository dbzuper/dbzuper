import { Check, Copy, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import type { DatabasePreview } from '@/lib/databases-api';

/** A read-only monospace block of SQL with a Copy button. Statements get a closing `;`; a ready-made text is kept. */
export function SqlPreview({
    sql,
    label = 'SQL',
}: {
    sql: string | string[];
    label?: string;
}) {
    const [copied, setCopied] = useState(false);
    const [failed, setFailed] = useState(false);
    const text = Array.isArray(sql) ? sql.map((s) => `${s};`).join('\n') : sql;

    const copy = () => {
        Promise.resolve()
            .then(() => navigator.clipboard.writeText(text))
            .then(() => {
                setCopied(true);
                setTimeout(() => setCopied(false), 1500);
            })
            .catch(() => {
                // No clipboard here: say so, and the text stays selectable.
                setFailed(true);
                setTimeout(() => setFailed(false), 2500);
            });
    };

    return (
        <div className="grid gap-1">
            <div className="flex items-center justify-between">
                <span className="text-xs font-medium text-muted-foreground">
                    {label}
                </span>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    className="h-6 px-2 text-xs"
                    onClick={copy}
                >
                    {copied ? (
                        <Check className="size-3" aria-hidden />
                    ) : (
                        <Copy className="size-3" aria-hidden />
                    )}
                    {copied ? 'Copied' : failed ? "Couldn't copy" : 'Copy'}
                </Button>
            </div>
            <pre
                tabIndex={0}
                aria-label={label}
                className="max-h-40 overflow-auto rounded-md border bg-muted/50 px-3 py-2 font-mono text-xs whitespace-pre-wrap"
            >
                {text}
            </pre>
        </div>
    );
}

/** What a preview says before the action runs: blockers (the action is refused), warnings, then the SQL. */
export function PreviewPanel({
    preview,
    error,
    pending,
}: {
    preview: DatabasePreview | null;
    error: string | null;
    pending: boolean;
}) {
    return (
        <div className="grid gap-3" aria-busy={pending}>
            {error && (
                <p role="alert" className="text-xs text-destructive">
                    {error}
                </p>
            )}
            {preview && preview.blockers.length > 0 && (
                <ul className="grid gap-1 rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm">
                    {preview.blockers.map((b) => (
                        <li key={b} className="text-destructive">
                            {b}
                        </li>
                    ))}
                </ul>
            )}
            {preview && preview.warnings.length > 0 && (
                <ul className="grid gap-1 rounded-md border border-warning/40 bg-warning/10 px-3 py-2 text-sm">
                    {preview.warnings.map((w) => (
                        <li key={w} className="flex items-start gap-2">
                            <TriangleAlert
                                className="mt-0.5 size-4 shrink-0 text-warning"
                                aria-hidden
                            />
                            {w}
                        </li>
                    ))}
                </ul>
            )}
            {preview && preview.sql.length > 0 && (
                <SqlPreview sql={preview.sql} />
            )}
        </div>
    );
}
