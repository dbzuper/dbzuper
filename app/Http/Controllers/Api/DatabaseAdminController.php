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
            $result = $this->actions->rename($connection, $this->user($request), $database, $new);
        } catch (RenameFailed $e) {
            $record = $e->renameId === null ? null : DatabaseRename::query()->find($e->renameId);
            $stranded = ! $e->undone;

            return response()->json([
                'message' => $e->getMessage(),
                'step' => $e->step,
                'label' => $e->label,
                'failure' => $e->failure,
                'undone' => $e->undone,
                'undo_failed_step' => $e->undoFailedStep,
                'undo_failure' => $e->undoFailure,
                'rename_id' => $e->renameId,
                'definitions_sql' => ! $stranded || $record === null ? null : self::definitionsSql($record),
                // The database the definitions recreate their objects in.
                'definitions_database' => $stranded ? $database : null,
                'contents' => $stranded ? self::contentsList($this->actions->contents($connection, [$database, $new]), [$database, $new]) : null,
            ], 422);
        }

        return response()->json(['name' => $new, 'rename_id' => $result['rename']->id, 'warning' => $result['warning']]);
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
        $warning = $this->actions->drop($connection, $this->user($request), $database);

        return response()->json(['name' => $database, 'warning' => $warning]);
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

    /**
     * What each of $names holds, in order, for the response; null when the server couldn't be read.
     *
     * @param  array<string, array{exists: bool, objects: array<string, list<string>>}>|null  $contents
     * @param  list<string>  $names
     * @return list<array{name: string, exists: bool, objects: array<string, list<string>>}>|null
     */
    public static function contentsList(?array $contents, array $names): ?array
    {
        if ($contents === null) {
            return null;
        }

        return array_values(array_map(fn (string $name) => ['name' => $name, 'exists' => $contents[$name]['exists'] ?? false, 'objects' => $contents[$name]['objects'] ?? []], array_filter($names, fn (string $name) => isset($contents[$name]))));
    }

    /** The captured definitions of a rename as one SQL script to copy; they recreate everything in the old database. */
    public static function definitionsSql(DatabaseRename $rename): string
    {
        $parts = $rename->definitions ? ["-- Recreates {$rename->old_name} and its objects as they were before the rename."] : [];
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
