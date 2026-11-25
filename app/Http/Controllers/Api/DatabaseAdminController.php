<?php

namespace App\Http\Controllers\Api;

use App\Database\Admin\DatabaseActions;
use App\Database\Admin\RenameFailed;
use App\Enums\DatabaseRenameStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\DatabaseActionRequest;
use App\Models\DatabaseRename;
use App\Models\SavedConnection;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Create, rename, drop and re-collate databases on a server-level connection; see DatabaseActions. */
class DatabaseAdminController extends Controller
{
    public function __construct(private readonly DatabaseActions $actions) {}

    /** Character sets and defaults for the dialogs; ?database= adds that database's current charset and collation. */
    public function options(Request $request, SavedConnection $connection): JsonResponse
    {
        DatabaseActionRequest::authorizeServer($connection);
        $database = $request->query('database');

        return response()->json($this->actions->options($connection, is_string($database) && $database !== '' ? $database : null));
    }

    public function preview(DatabaseActionRequest $request, SavedConnection $connection): JsonResponse
    {
        /** @var array{action: string, name: string, new_name?: ?string, charset?: ?string, collation?: ?string} $input */
        $input = $request->validated();

        return response()->json($this->actions->preview($connection, $input['action'], $input));
    }

    public function store(DatabaseActionRequest $request, SavedConnection $connection): JsonResponse
    {
        $name = (string) $request->validated('name');
        $this->actions->create($connection, $this->user($request), $name, $request->validated('charset'), $request->validated('collation'));

        return response()->json(['name' => $name], 201);
    }

    public function rename(DatabaseActionRequest $request, SavedConnection $connection, string $database): JsonResponse
    {
        $new = (string) $request->validated('new_name');
        try {
            $record = $this->actions->rename($connection, $this->user($request), $database, $new);
        } catch (RenameFailed $e) {
            $record = DatabaseRename::query()
                ->where('saved_connection_id', $connection->getKey())
                ->where('old_name', $database)->where('new_name', $new)
                ->latest('id')->first();

            return response()->json([
                'message' => $e->getMessage(),
                'step' => $e->step,
                'label' => $e->label,
                'failure' => $e->failure,
                'undone' => $e->undone,
                'undo_failed_step' => $e->undoFailedStep,
                'undo_failure' => $e->undoFailure,
                'rename_id' => $record?->id,
                'definitions_sql' => $e->undone || $record === null ? null : self::definitionsSql($record),
            ], 422);
        }

        return response()->json(['name' => $new, 'rename_id' => $record->id]);
    }

    public function collation(DatabaseActionRequest $request, SavedConnection $connection, string $database): JsonResponse
    {
        $charset = (string) $request->validated('charset');
        $collation = (string) $request->validated('collation');
        $this->actions->changeCollation($connection, $this->user($request), $database, $charset, $collation);

        return response()->json(['name' => $database, 'charset' => $charset, 'collation' => $collation]);
    }

    public function destroy(DatabaseActionRequest $request, SavedConnection $connection, string $database): JsonResponse
    {
        $this->actions->drop($connection, $this->user($request), $database);

        return response()->json(['name' => $database]);
    }

    /** Hides an interrupted or undo-failed rename once the user has sorted it out; that also releases its lock. */
    public function dismiss(SavedConnection $connection, DatabaseRename $rename): Response|JsonResponse
    {
        // Read-only connections may still clear a banner left from before they were made read-only.
        DatabaseActionRequest::authorizeServer($connection, readOnlyAllowed: true);
        abort_if($rename->saved_connection_id !== $connection->getKey(), 404);
        if ($rename->status === DatabaseRenameStatus::Running && ! $rename->isInterrupted()) {
            return response()->json(['message' => 'This rename is still running'], 409);
        }

        $rename->forceFill(['dismissed_at' => now()])->save();

        return response()->noContent();
    }

    /** The captured definitions of a rename as one SQL script to copy. */
    public static function definitionsSql(DatabaseRename $rename): string
    {
        $parts = [];
        foreach ($rename->definitions ?? [] as $definition) {
            $parts[] = "-- {$definition['kind']} {$definition['name']}\n{$definition['sql']};";
        }

        return implode("\n\n", $parts);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
