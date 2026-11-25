<?php

namespace App\Http\Requests;

use App\Database\Admin\DatabaseActions;
use App\Database\DriverRegistry;
use App\Models\SavedConnection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Input of the database actions on a server-level connection (create, rename, drop, change collation, preview).
 * Checks that need no server run here; DatabaseActions repeats them and adds the ones that ask the server.
 */
class DatabaseActionRequest extends FormRequest
{
    public const CONFIRM_MESSAGE = 'Type the database name to confirm';

    /**
     * The connection must belong to the user (403), be server-level and not a scoped ref (404), and, for anything
     * but $readOnlyAllowed calls, writable (403).
     */
    public static function authorizeServer(SavedConnection $connection, bool $readOnlyAllowed = false): void
    {
        Gate::authorize('update', $connection);
        abort_if(! $connection->isServerLevel() || $connection->scopedDatabase() !== null, 404);
        abort_if(! $readOnlyAllowed && $connection->read_only, 403, 'This connection is read-only');
    }

    public function authorize(): bool
    {
        if ($this->user() === null) {
            return false;
        }
        self::authorizeServer($this->savedConnection());

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $name = ['required', 'string', 'max:255'];
        $charset = ['nullable', 'string', 'max:64'];

        return match ($this->route()?->getName()) {
            'api.databases.preview' => [
                'action' => ['required', 'string', Rule::in(DatabaseActions::ACTIONS)],
                'name' => $name,
                'new_name' => ['nullable', 'required_if:action,rename', 'string', 'max:255'],
                'charset' => $charset,
                'collation' => $charset,
            ],
            'api.databases.store' => ['name' => $name, 'charset' => $charset, 'collation' => $charset],
            'api.databases.rename' => ['new_name' => $name],
            'api.databases.collation' => ['charset' => ['required', 'string', 'max:64'], 'collation' => ['required', 'string', 'max:64']],
            'api.databases.destroy' => ['confirm' => ['required', 'string']],
            default => [],
        };
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'confirm.required' => self::CONFIRM_MESSAGE,
            'action.in' => 'Choose create, rename, drop or collation',
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $driver = app(DriverRegistry::class)->for($this->savedConnection()->driver);
            $errors = $validator->errors();
            $check = function (string $field, ?string $message) use ($errors): void {
                if ($message !== null && ! $errors->has($field)) {
                    $errors->add($field, $message);
                }
            };
            $string = fn (string $key): ?string => is_string($this->input($key)) ? $this->input($key) : null;

            $route = $this->route()?->getName();
            $action = $route === 'api.databases.preview' ? $string('action') : null;
            $existing = $route === 'api.databases.preview' ? $string('name') : $this->database();
            $new = match (true) {
                $route === 'api.databases.store', $action === 'create' => ['name', $string('name')],
                $route === 'api.databases.rename', $action === 'rename' => ['new_name', $string('new_name')],
                default => null,
            };

            if ($existing !== null && $action !== 'create' && $route !== 'api.databases.store') {
                $check('name', DatabaseActions::existingNameError($driver, $existing));
            }
            if ($new !== null && $new[1] !== null) {
                $check($new[0], DatabaseActions::newNameError($driver, $new[1]));
                if ($new[0] === 'new_name' && $new[1] === $existing) {
                    $check('new_name', 'Choose a different name');
                }
            }
            if ($route === 'api.databases.destroy' && $this->input('confirm') !== $this->database()) {
                $check('confirm', self::CONFIRM_MESSAGE);
            }
        }];
    }

    /** The {database} of the URL, for rename, collation and drop. */
    public function database(): ?string
    {
        $database = $this->route('database');

        return is_string($database) ? $database : null;
    }

    public function savedConnection(): SavedConnection
    {
        $connection = $this->route('connection');
        abort_unless($connection instanceof SavedConnection, 404);

        return $connection;
    }
}
