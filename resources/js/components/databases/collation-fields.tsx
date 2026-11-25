import { useId } from 'react';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { CharsetInfo } from '@/lib/databases-api';

/** The character set and collation pickers; the collations offered follow the character set. */
export function CollationFields({
    charsets,
    charset,
    collation,
    onChange,
}: {
    charsets: CharsetInfo[];
    charset: string;
    collation: string;
    onChange: (charset: string, collation: string) => void;
}) {
    const charsetId = useId();
    const collationId = useId();
    const chosen = charsets.find((c) => c.name === charset);

    return (
        <div className="grid grid-cols-2 gap-3">
            <div className="grid gap-1.5">
                <Label htmlFor={charsetId}>Character set</Label>
                <Select
                    value={charset}
                    onValueChange={(name) =>
                        onChange(
                            name,
                            charsets.find((c) => c.name === name)
                                ?.default_collation ?? '',
                        )
                    }
                >
                    <SelectTrigger id={charsetId} className="w-full font-mono">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {charsets.map((c) => (
                            <SelectItem
                                key={c.name}
                                value={c.name}
                                className="font-mono"
                            >
                                {c.name}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </div>
            <div className="grid gap-1.5">
                <Label htmlFor={collationId}>Collation</Label>
                <Select
                    value={collation}
                    onValueChange={(name) => onChange(charset, name)}
                >
                    <SelectTrigger
                        id={collationId}
                        className="w-full font-mono"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {(chosen?.collations ?? []).map((c) => (
                            <SelectItem key={c} value={c} className="font-mono">
                                {c}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </div>
        </div>
    );
}
