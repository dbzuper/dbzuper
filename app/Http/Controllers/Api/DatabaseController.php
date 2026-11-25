<?php

namespace App\Http\Controllers\Api;

use App\Database\Admin\DatabaseActions;
use App\Database\DatabaseEntry;
use App\Database\DatabaseLister;
use App\Http\Controllers\Controller;
use App\Models\DatabaseRename;
use App\Models\SavedConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class DatabaseController extends Controller
{
    /** The databases of a server-level connection; fixed connections and refs naming a database have none. */
    public function __invoke(SavedConnection $connection, DatabaseLister $lister, DatabaseActions $actions): JsonResponse
    {
        Gate::authorize('view', $connection);
        abort_if(! $connection->isServerLevel() || $connection->scopedDatabase() !== null, 404);

        $listing = $lister->list($connection);
        $renames = $connection->renames()->needsAttention()->orderBy('id')->get();
        // What is in each database now, so the user can see where things stopped (best effort, one connection).
        $contents = $renames->isEmpty() ? null : $actions->contents(
            $connection,
            array_values(array_unique(array_merge(...$renames->map(fn (DatabaseRename $r) => [$r->old_name, $r->new_name])->all()))),
        );

        return response()->json([
            'databases' => array_map(fn (DatabaseEntry $e) => $e->toArray(), $listing->databases),
            'last_database' => $connection->last_database,
            'server_version' => $listing->version,
            // Renames the user must look at: interrupted (the request died mid-way) or failed with a failed undo.
            'renames' => $renames->map(fn (DatabaseRename $r) => [
                'id' => $r->id,
                'old_name' => $r->old_name,
                'new_name' => $r->new_name,
                'status' => $r->isInterrupted() ? 'interrupted' : 'undo_failed',
                'step' => $r->step,
                'error' => $r->error,
                'definitions_sql' => DatabaseAdminController::definitionsSql($r),
                'definitions_database' => $r->old_name,
                'contents' => DatabaseAdminController::contentsList($contents, [$r->old_name, $r->new_name]),
            ])->all(),
        ]);
    }
}
