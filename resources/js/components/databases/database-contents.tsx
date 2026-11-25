import type { DatabaseContents } from '@/lib/databases-api';

const KINDS: [string, string][] = [
    ['tables', 'Tables'],
    ['views', 'Views'],
    ['triggers', 'Triggers'],
    ['procedures', 'Procedures'],
    ['functions', 'Functions'],
    ['events', 'Events'],
    ['packages', 'Packages'],
];

/** What each database holds after a rename stopped part way, so the user can tell what is where. */
export function DatabaseContentsList({
    contents,
}: {
    contents: DatabaseContents[] | null | undefined;
}) {
    if (contents === undefined) return null;
    if (contents === null)
        return (
            <p className="text-xs text-muted-foreground">
                DBZuper couldn't read what each database holds now.
            </p>
        );
    return (
        <div className="grid gap-1.5" aria-label="What is where">
            <span className="text-xs font-medium text-muted-foreground">
                What is where now
            </span>
            <ul className="grid gap-1 text-xs">
                {contents.map((db) => (
                    <li key={db.name} className="grid gap-0.5">
                        <span className="font-mono font-medium break-all">
                            {db.name}
                        </span>
                        <ContentLines db={db} />
                    </li>
                ))}
            </ul>
        </div>
    );
}

function ContentLines({ db }: { db: DatabaseContents }) {
    if (!db.exists)
        return <span className="text-muted-foreground">Does not exist</span>;
    const lines = KINDS.flatMap(([key, label]) => {
        const names = db.objects[key] ?? [];
        return names.length > 0 ? [`${label}: ${names.join(', ')}`] : [];
    });
    if (lines.length === 0)
        return <span className="text-muted-foreground">Exists</span>;
    return (
        <>
            {lines.map((line) => (
                <span key={line} className="pl-3 break-words">
                    {line}
                </span>
            ))}
        </>
    );
}
