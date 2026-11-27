<?php

namespace App\Http\Requests;

use App\Database\Admin\TableActions;
use App\Models\SavedConnection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Input of the table actions (preview, rename, duplicate, empty, drop, properties). Names arrive exactly as typed:
 * the routes are exempt from trimming and empty-to-null conversion. Checks that need the database run in
 * TableActions.
 */
class TableActionRequest extends FormRequest
{
    public const CONFIRM_MESSAGE = 'Type the table name to confirm';

    public const READ_ONLY_MESSAGE = 'This connection is read-only';

    public function authorize(): bool
    {
        if ($this->user() === null) {
            return false;
        }
        $connection = $this->route('connection');
        abort_unless($connection instanceof SavedConnection, 404);
        Gate::authorize('update', $connection);
        abort_if($connection->read_only, 403, self::READ_ONLY_MESSAGE);

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $table = ['table' => ['required', 'string']];
        $newName = ['required', 'string'];
        $confirm = ['confirm' => ['required', 'string']];
        $changes = [
            'changes.engine' => ['nullable', 'string', 'max:64'],
            'changes.charset' => ['nullable', 'string', 'max:64'],
            'changes.collation' => ['nullable', 'string', 'max:64'],
            'changes.convert' => ['nullable', 'boolean'],
            'changes.auto_increment' => ['nullable', 'integer', 'min:1'],
            'changes.comment' => ['nullable', 'string', 'max:65535'],
        ];
        $changesArray = ['array:engine,charset,collation,convert,auto_increment,comment'];

        return match ($this->route()?->getName()) {
            'api.table-actions.preview' => $table + [
                'action' => ['required', 'string', Rule::in(TableActions::ACTIONS)],
                'new_name' => ['nullable', 'required_if:action,rename,duplicate', 'string'],
                'rows' => ['nullable', 'boolean'],
                'restart_identity' => ['nullable', 'boolean'],
                // An empty object is "nothing to change" (a blocker), not invalid input.
                'changes' => ['nullable', ...$changesArray],
            ] + $changes,
            'api.table-actions.rename' => $table + ['new_name' => $newName],
            'api.table-actions.duplicate' => $table + ['new_name' => $newName, 'rows' => ['sometimes', 'boolean']],
            'api.table-actions.empty' => $table + $confirm + ['restart_identity' => ['sometimes', 'boolean']],
            'api.table-actions.drop' => $table + $confirm,
            'api.table-actions.properties' => $table + ['changes' => ['present', ...$changesArray]] + $changes,
            default => [],
        };
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'confirm.required' => self::CONFIRM_MESSAGE,
            'action.in' => 'Choose rename, duplicate, empty, drop or properties',
            'new_name.required' => 'Enter a name',
            'new_name.required_if' => 'Enter a name',
            'changes.array' => 'Choose what to change',
            'changes.auto_increment.min' => 'The auto-increment value must be at least 1.',
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! in_array($this->route()?->getName(), ['api.table-actions.empty', 'api.table-actions.drop'], true)) {
                return;
            }
            if (! $validator->errors()->has('confirm') && $this->input('confirm') !== $this->input('table')) {
                $validator->errors()->add('confirm', self::CONFIRM_MESSAGE);
            }
        }];
    }

    public function savedConnection(): SavedConnection
    {
        $connection = $this->route('connection');
        abort_unless($connection instanceof SavedConnection, 404);

        return $connection;
    }

    public function table(): string
    {
        return (string) $this->validated('table');
    }
}
