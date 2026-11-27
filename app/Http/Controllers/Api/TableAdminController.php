<?php

namespace App\Http\Controllers\Api;

use App\Database\Admin\TableActions;
use App\Http\Controllers\Controller;
use App\Http\Requests\TableActionRequest;
use App\Models\SavedConnection;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** Rename, duplicate, empty, drop and change the properties of a table in a workspace; see TableActions. */
class TableAdminController extends Controller
{
    public function __construct(private readonly TableActions $actions) {}

    /** What the dialogs need; allowed on read-only connections, which show the actions disabled. */
    public function options(SavedConnection $connection, string $table): JsonResponse
    {
        Gate::authorize('update', $connection);

        return response()->json($this->actions->options($connection, $table));
    }

    public function preview(TableActionRequest $request, SavedConnection $connection): JsonResponse
    {
        /** @var array{action: string, table: string, new_name?: ?string, rows?: ?bool, restart_identity?: ?bool, changes?: ?array<string, mixed>} $input */
        $input = $request->validated();

        return response()->json($this->actions->preview($connection, $input['action'], $input));
    }

    public function rename(TableActionRequest $request, SavedConnection $connection): JsonResponse
    {
        $new = (string) $request->validated('new_name');
        $warning = $this->actions->rename($connection, $this->user($request), $request->table(), $new);

        return self::done($new, $warning);
    }

    public function duplicate(TableActionRequest $request, SavedConnection $connection): JsonResponse
    {
        $new = (string) $request->validated('new_name');
        $this->actions->duplicate($connection, $this->user($request), $request->table(), $new, $request->boolean('rows', true));

        return self::done($new);
    }

    public function empty(TableActionRequest $request, SavedConnection $connection): JsonResponse
    {
        $this->actions->empty($connection, $this->user($request), $request->table(), $request->boolean('restart_identity', true));

        return self::done($request->table());
    }

    public function drop(TableActionRequest $request, SavedConnection $connection): JsonResponse
    {
        $warning = $this->actions->drop($connection, $this->user($request), $request->table());

        return self::done(null, $warning);
    }

    public function properties(TableActionRequest $request, SavedConnection $connection): JsonResponse
    {
        /** @var array<string, mixed> $changes */
        $changes = $request->validated('changes');
        $this->actions->changeProperties($connection, $this->user($request), $request->table(), $changes);

        return self::done($request->table());
    }

    /** The table the action leaves: the new name after a rename or duplicate, null after a drop; a warning when DBZuper's own data couldn't follow. */
    private static function done(?string $table, ?string $warning = null): JsonResponse
    {
        return response()->json(['ok' => true, 'table' => $table] + ($warning === null ? [] : ['warning' => $warning]));
    }

    private function user(TableActionRequest $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
