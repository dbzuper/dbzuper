import { useEffect, useId, useState } from 'react';
import { OptionsError } from '@/components/databases/action-ui';
import { CollationFields } from '@/components/databases/collation-fields';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { actionMessage } from '@/lib/databases-api';
import { tablesApi } from '@/lib/tables-api';
import type { TableChanges, TableOptions } from '@/lib/tables-api';
import type { TableDialogProps } from './rename-table-dialog';
import { TableDialogFrame } from './table-dialog-frame';
import { useTablePreview } from './use-table-preview';

const COMMENT_MAX = 2048;

/** The table's current properties as the options route reports them (every key may be null or missing). */
type Current = {
    engine: string | null;
    charset: string | null;
    collation: string | null;
    auto_increment: number | null;
    auto_increment_column: string | null;
    comment: string | null;
    editable: string[];
};

const currentOf = (options: TableOptions | null): Current | null =>
    options?.properties
        ? {
              engine: null,
              charset: null,
              collation: null,
              auto_increment: null,
              auto_increment_column: null,
              comment: null,
              editable: [],
              ...(options.properties as Partial<Current>),
          }
        : null;

/** Change a table's engine, character set, ID counter and comment; only the fields that changed are sent. */
export function TablePropertiesDialog({
    connection,
    table,
    onClose,
    onDone,
}: TableDialogProps) {
    const [options, setOptions] = useState<TableOptions | null>(null);
    const [optionsError, setOptionsError] = useState<string | null>(null);
    const [attempt, setAttempt] = useState(0);
    // What the user typed or picked; null means "still the current value".
    const [engine, setEngine] = useState<string | null>(null);
    const [pair, setPair] = useState<[string, string] | null>(null);
    const [counter, setCounter] = useState<string | null>(null);
    const [comment, setComment] = useState<string | null>(null);
    const [convert, setConvert] = useState(true);

    useEffect(() => {
        let live = true;
        tablesApi
            .options(connection.ref, table)
            .then((o) => {
                if (!live) return;
                setOptionsError(null);
                setOptions(o);
            })
            .catch(
                (e: unknown) =>
                    live &&
                    setOptionsError(
                        actionMessage(e, "Couldn't read the table's options."),
                    ),
            );
        return () => {
            live = false;
        };
    }, [connection.ref, table, attempt]);

    const current = currentOf(options);
    const can = (key: string) => current?.editable.includes(key) ?? false;
    const showCollation =
        can('collation') && (options?.charsets.length ?? 0) > 0;

    const changes: TableChanges = {};
    let invalid = '';
    if (current) {
        if (can('engine') && engine !== null && engine !== current.engine)
            changes.engine = engine;
        if (
            showCollation &&
            pair !== null &&
            (pair[0] !== current.charset || pair[1] !== current.collation)
        ) {
            changes.charset = pair[0];
            changes.collation = pair[1];
            changes.convert = convert;
        }
        if (can('auto_increment') && counter !== null) {
            const n = Number(counter);
            if (!/^\d+$/.test(counter) || n < 1)
                invalid = 'Enter a whole number of at least 1';
            else if (n !== current.auto_increment) changes.auto_increment = n;
        }
        if (can('comment') && comment !== null)
            if (comment !== (current.comment ?? '')) changes.comment = comment;
    }
    const changed = Object.keys(changes).length > 0;
    const state = useTablePreview(
        connection.ref,
        changed && invalid === ''
            ? { action: 'properties', table, changes }
            : null,
    );

    const engines = options?.engines ?? [];
    const idLabel =
        (connection.driver === 'pgsql'
            ? 'Next ID value'
            : 'Next auto-increment') +
        (current?.auto_increment_column
            ? ` (${current.auto_increment_column})`
            : '');

    return (
        <TableDialogFrame
            title={`Properties of ${table}`}
            description="Changes this table's storage engine, character set, ID counter and comment."
            state={state}
            blockedReason={
                current === null
                    ? 'Waiting for the table'
                    : invalid || (changed ? '' : 'Nothing changed')
            }
            confirmLabel="Apply"
            busyLabel="Applying…"
            failure="Couldn't change the table's properties."
            run={() => tablesApi.properties(connection.ref, { table, changes })}
            onClose={onClose}
            onDone={onDone}
        >
            {optionsError !== null && (
                <OptionsError
                    message={optionsError}
                    onRetry={() => {
                        setOptionsError(null);
                        setAttempt((a) => a + 1);
                    }}
                />
            )}
            {current && can('engine') && (
                <EngineField
                    engines={engines}
                    value={engine ?? current.engine ?? ''}
                    onChange={setEngine}
                />
            )}
            {current && showCollation && options && (
                <>
                    <CollationFields
                        charsets={options.charsets}
                        charset={pair?.[0] ?? current.charset ?? ''}
                        collation={pair?.[1] ?? current.collation ?? ''}
                        onChange={(c, k) => setPair([c, k])}
                    />
                    <div className="flex items-center gap-2">
                        <Checkbox
                            id="properties-convert"
                            checked={convert}
                            onCheckedChange={(v) => setConvert(v === true)}
                        />
                        <Label htmlFor="properties-convert">
                            Convert existing text columns
                        </Label>
                    </div>
                </>
            )}
            {current && can('auto_increment') && (
                <CounterField
                    label={idLabel}
                    value={counter ?? String(current.auto_increment ?? '')}
                    onChange={setCounter}
                />
            )}
            {current && can('comment') && (
                <CommentField
                    value={comment ?? current.comment ?? ''}
                    onChange={setComment}
                />
            )}
        </TableDialogFrame>
    );
}

function EngineField({
    engines,
    value,
    onChange,
}: {
    engines: string[];
    value: string;
    onChange: (value: string) => void;
}) {
    const id = useId();
    // The current engine stays pickable even if the server's list leaves it out.
    const list = engines.includes(value) ? engines : [value, ...engines];
    return (
        <div className="grid gap-1.5">
            <Label htmlFor={id}>Storage engine</Label>
            <Select value={value} onValueChange={onChange}>
                <SelectTrigger id={id} className="w-full font-mono">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {list.map((e) => (
                        <SelectItem key={e} value={e} className="font-mono">
                            {e}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </div>
    );
}

function CounterField({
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
                type="number"
                min={1}
                step={1}
                inputMode="numeric"
                value={value}
                onChange={(e) => onChange(e.target.value)}
                className="font-mono"
            />
        </div>
    );
}

function CommentField({
    value,
    onChange,
}: {
    value: string;
    onChange: (value: string) => void;
}) {
    const id = useId();
    return (
        <div className="grid gap-1.5">
            <Label htmlFor={id}>Comment</Label>
            <textarea
                id={id}
                value={value}
                maxLength={COMMENT_MAX}
                rows={3}
                onChange={(e) => onChange(e.target.value)}
                className="min-h-16 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
            />
        </div>
    );
}
