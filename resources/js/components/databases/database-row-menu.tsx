import { Languages, MoreHorizontal, Pencil, Trash2 } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useId } from 'react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { READ_ONLY_REASON } from '@/components/transfers/transfers-menu';
import type { DatabaseEntry } from '@/lib/databases-api';
import type { DriverValue } from '@/types/connection';

type Props = {
    database: DatabaseEntry;
    driver: DriverValue;
    readOnly: boolean;
    onRename: () => void;
    onCollation: () => void;
    onDrop: () => void;
};

/** The ⋯ menu of a database row. Absent for system databases and names DBZuper can't open. */
export function DatabaseRowMenu({
    database,
    driver,
    readOnly,
    onRename,
    onCollation,
    onDrop,
}: Props) {
    const reasonId = useId();
    if (database.system || !database.openable) return null;

    const items: {
        label: string;
        icon: LucideIcon;
        run: () => void;
        destructive?: boolean;
    }[] = [
        { label: 'Rename…', icon: Pencil, run: onRename },
        ...(driver === 'mysql' || driver === 'mariadb'
            ? [
                  {
                      label: 'Change collation…',
                      icon: Languages,
                      run: onCollation,
                  },
              ]
            : []),
        { label: 'Drop…', icon: Trash2, run: onDrop, destructive: true },
    ];

    return (
        // A local provider: Radix tooltips throw without one, and the app-level one is absent in tests.
        <TooltipProvider delayDuration={0}>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        variant="ghost"
                        size="icon"
                        className="mr-2 size-8 shrink-0"
                        aria-label={`Actions for ${database.name}`}
                    >
                        <MoreHorizontal aria-hidden />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" className="w-48">
                    {readOnly && (
                        <span id={reasonId} className="sr-only">
                            {READ_ONLY_REASON}
                        </span>
                    )}
                    {items.map(({ label, icon: Icon, run, destructive }) =>
                        readOnly ? (
                            <Tooltip key={label}>
                                <TooltipTrigger asChild>
                                    {/* Not Radix-disabled: a disabled item can't be focused or hovered, so the reason
                                        would never show. It does nothing when chosen. */}
                                    <DropdownMenuItem
                                        aria-disabled="true"
                                        aria-describedby={reasonId}
                                        className="cursor-not-allowed opacity-50"
                                        onSelect={(e) => e.preventDefault()}
                                    >
                                        <Icon aria-hidden />
                                        {label}
                                    </DropdownMenuItem>
                                </TooltipTrigger>
                                <TooltipContent side="left">
                                    {READ_ONLY_REASON}
                                </TooltipContent>
                            </Tooltip>
                        ) : (
                            <DropdownMenuItem
                                key={label}
                                variant={
                                    destructive ? 'destructive' : 'default'
                                }
                                onSelect={run}
                            >
                                <Icon aria-hidden />
                                {label}
                            </DropdownMenuItem>
                        ),
                    )}
                </DropdownMenuContent>
            </DropdownMenu>
        </TooltipProvider>
    );
}
