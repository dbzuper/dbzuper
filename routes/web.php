<?php

use App\Http\Controllers\Api\DatabaseAdminController;
use App\Http\Controllers\Api\DatabaseController;
use App\Http\Controllers\Api\HistoryController;
use App\Http\Controllers\Api\LayoutController;
use App\Http\Controllers\Api\PinController;
use App\Http\Controllers\Api\QueryController;
use App\Http\Controllers\Api\RecordController;
use App\Http\Controllers\Api\SchemaController;
use App\Http\Controllers\Api\TableAdminController;
use App\Http\Controllers\Api\TableChangesController;
use App\Http\Controllers\Api\TableController;
use App\Http\Controllers\Api\TableCountController;
use App\Http\Controllers\Api\TableRowsController;
use App\Http\Controllers\Api\TransferController;
use App\Http\Controllers\ConnectionController;
use App\Http\Controllers\ConnectionTestController;
use App\Http\Controllers\DemoConnectionController;
use App\Http\Controllers\HistoryPageController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Middleware\RequireDatabase;
use Illuminate\Support\Facades\Route;

Route::get('setup', [SetupController::class, 'show'])->name('setup.show');
Route::post('setup', [SetupController::class, 'store'])->middleware('throttle:10,1')->name('setup.store');

Route::middleware('auth')->group(function () {
    Route::redirect('/', '/connections')->name('home');
    Route::redirect('dashboard', '/connections')->name('dashboard');
    Route::post('connections/test', ConnectionTestController::class)
        ->middleware('throttle:dbzuper-api')->name('connections.test');
    Route::post('connections/demo', DemoConnectionController::class)->name('connections.demo');
    Route::resource('connections', ConnectionController::class)->except('show')->where(['connection' => '[0-9]+']);

    Route::get('c/{connection}/{database?}', WorkspaceController::class)->where(['connection' => '[0-9]+', 'database' => '[^/]+'])->name('workspace.show');

    Route::get('history', HistoryPageController::class)->name('history.index');
    Route::get('api/history', [HistoryController::class, 'all'])->middleware('throttle:dbzuper-api')->name('api.history.all');

    Route::get('api/c/{connection}/databases', DatabaseController::class)
        ->middleware('throttle:dbzuper-api')->name('api.databases.index');

    // Database actions: server-level connections only (DatabaseActionRequest::authorizeServer), no RequireDatabase.
    Route::prefix('api/c/{connection}')->name('api.')->middleware('throttle:dbzuper-api')->group(function () {
        Route::get('databases/options', [DatabaseAdminController::class, 'options'])->name('databases.options');
        Route::post('databases/preview', [DatabaseAdminController::class, 'preview'])->name('databases.preview');
        Route::post('databases', [DatabaseAdminController::class, 'store'])->name('databases.store');
        Route::post('databases/{database}/rename', [DatabaseAdminController::class, 'rename'])->where('database', '[^/]+')->name('databases.rename');
        Route::put('databases/{database}/collation', [DatabaseAdminController::class, 'collation'])->where('database', '[^/]+')->name('databases.collation');
        Route::delete('databases/{database}', [DatabaseAdminController::class, 'destroy'])->where('database', '[^/]+')->name('databases.destroy');
        Route::post('database-renames/{rename}/dismiss', [DatabaseAdminController::class, 'dismiss'])->whereNumber('rename')->name('database-renames.dismiss');
    });

    Route::prefix('api/c/{connection}')->name('api.')->middleware(['throttle:dbzuper-api', RequireDatabase::class])->group(function () {
        Route::get('schema', [SchemaController::class, 'show'])->name('schema.show');
        Route::post('schema/refresh', [SchemaController::class, 'refresh'])->name('schema.refresh');
        Route::get('layout', [LayoutController::class, 'show'])->name('layout.show');
        Route::put('layout', [LayoutController::class, 'update'])->name('layout.update');
        Route::get('pins', [PinController::class, 'index'])->name('pins.index');
        Route::post('pins', [PinController::class, 'store'])->name('pins.store');
        Route::put('pins/order', [PinController::class, 'reorder'])->name('pins.order');
        Route::delete('pins/{pin}', [PinController::class, 'destroy'])->whereNumber('pin')->name('pins.destroy');
        Route::get('tables/{table}/sample', [TableController::class, 'sample'])->where('table', '.+')->name('tables.sample');
        Route::get('tables/{table}/ddl', [TableController::class, 'ddl'])->where('table', '.+')->name('tables.ddl');
        Route::post('tables/{table}/rows', TableRowsController::class)->where('table', '.+')->name('tables.rows');
        Route::post('tables/{table}/count', TableCountController::class)->where('table', '.+')->name('tables.count');
        Route::post('tables/{table}/changes', TableChangesController::class)->where('table', '.+')->name('tables.changes');
        // Table actions: the table travels in the body (names are any characters); the options route takes it in the path.
        Route::get('tables/{table}/admin', [TableAdminController::class, 'options'])->where('table', '.+')->name('table-actions.options');
        Route::post('table-actions/preview', [TableAdminController::class, 'preview'])->name('table-actions.preview');
        Route::post('table-actions/rename', [TableAdminController::class, 'rename'])->name('table-actions.rename');
        Route::post('table-actions/duplicate', [TableAdminController::class, 'duplicate'])->name('table-actions.duplicate');
        Route::post('table-actions/empty', [TableAdminController::class, 'empty'])->name('table-actions.empty');
        Route::post('table-actions/drop', [TableAdminController::class, 'drop'])->name('table-actions.drop');
        Route::post('table-actions/properties', [TableAdminController::class, 'properties'])->name('table-actions.properties');
        Route::get('transfers/capabilities', [TransferController::class, 'capabilities'])->name('transfers.capabilities');
        // POST takes the chosen tables as JSON: a long list doesn't fit a query string (414, max_input_vars).
        Route::post('transfers/capabilities', [TransferController::class, 'capabilities'])->name('transfers.capabilities.post');
        Route::get('transfers/objects', [TransferController::class, 'objects'])->name('transfers.objects');
        // The backup dialog polls the progress every second and the list while a transfer runs: the transfers
        // limit, so a busy workspace can't freeze the progress display.
        Route::get('transfers', [TransferController::class, 'index'])
            ->withoutMiddleware('throttle:dbzuper-api')->middleware('throttle:dbzuper-transfers')->name('transfers.index');
        Route::post('transfers/export', [TransferController::class, 'export'])->name('transfers.export');
        Route::post('transfers/import', [TransferController::class, 'import'])->name('transfers.import');
        // A restore upload sends one request per 4 MiB chunk (up to 8 MiB accepted): its own, higher limit.
        // Its own limiter too: the progress polling (dbzuper-transfers) and the chunks don't compete for one budget.
        Route::put('transfers/{transfer}/upload', [TransferController::class, 'upload'])->whereUuid('transfer')
            ->withoutMiddleware('throttle:dbzuper-api')->middleware('throttle:dbzuper-uploads')->name('transfers.upload');
        Route::get('transfers/{transfer}', [TransferController::class, 'show'])->whereUuid('transfer')
            ->withoutMiddleware('throttle:dbzuper-api')->middleware('throttle:dbzuper-transfers')->name('transfers.show');
        Route::post('transfers/{transfer}/cancel', [TransferController::class, 'cancel'])->whereUuid('transfer')->name('transfers.cancel');
        // Downloads are few and long; a resumed one must not trip the API limit.
        Route::get('transfers/{transfer}/download', [TransferController::class, 'download'])->whereUuid('transfer')
            ->withoutMiddleware('throttle:dbzuper-api')->name('transfers.download');
        Route::post('query', [QueryController::class, 'run'])->name('query.run');
        Route::post('query/explain', [QueryController::class, 'explain'])->name('query.explain');
        Route::get('history', [HistoryController::class, 'index'])->name('history.index');
        Route::delete('history', [HistoryController::class, 'clear'])->name('history.clear');
        Route::get('history/{entry}', [HistoryController::class, 'show'])->whereNumber('entry')->name('history.show');
        // Record reads use their own, higher limit instead of the group's dbzuper-api limit.
        Route::withoutMiddleware('throttle:dbzuper-api')->middleware('throttle:dbzuper-records')->group(function () {
            Route::get('records/{table}/related', [RecordController::class, 'related'])->where('table', '.+')->name('records.related');
            Route::get('records/{table}', [RecordController::class, 'show'])->where('table', '.+')->name('records.show');
        });
    });
});

require __DIR__.'/settings.php';
