import { tablesApi } from '@/lib/tables-api';
import type { TablePreview, TablePreviewInput } from '@/lib/tables-api';
import type { WorkspaceRef } from '@/types/connection';
import { usePreview } from '@/components/databases/use-database-preview';

/** The server's preview of a table action (debounced; see `usePreview`). */
export function useTablePreview(
    ref: WorkspaceRef,
    input: TablePreviewInput | null,
) {
    return usePreview<TablePreviewInput, TablePreview>(
        (i, signal) => tablesApi.preview(ref, i, signal),
        input,
        ref,
    );
}
