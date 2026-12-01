<?php

use App\Http\AdminAccess;
use App\Http\AdminController;
use App\Http\AdminWorkspaceController;
use App\Http\MetricsController;
use App\Http\ReadinessController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, ValidateCsrfToken::class])->group(function () {
    Route::get('/ping', fn () => response()->json(['meta' => (object) [], 'data' => []]));
    Route::get('/ready', ReadinessController::class);
    Route::get('/ready/workers', [ReadinessController::class, 'workers']);
    Route::get('/metrics', MetricsController::class);
    Route::get('/openapi', \App\Http\OpenApiController::class);
});

Route::match(['get', 'post'], '/preferences/unsubscribe/{recipient}', \App\Http\UnsubscribeController::class)
    ->whereNumber('recipient')->middleware('signed')->name('preferences.unsubscribe');

Route::prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [AdminController::class, 'login'])->name('login');
    Route::post('/login', [AdminController::class, 'authenticate'])->middleware('throttle:5,1')->name('authenticate');
    Route::post('/logout', [AdminController::class, 'logout'])->name('logout');
    Route::get('/templates', [\App\Http\AdminTemplatesController::class, 'index'])->middleware(AdminAccess::class.':list')->name('templates');
    Route::post('/templates/publish', [\App\Http\AdminTemplatesController::class, 'publish'])->middleware(AdminAccess::class.':write')->name('templates.publish');
    Route::get('/queue', [AdminWorkspaceController::class, 'queue'])->middleware(AdminAccess::class.':list')->name('queue');
    Route::post('/scenario/preview/{key?}', [AdminController::class, 'preview'])->whereNumber('key')
        ->middleware(AdminAccess::class.':write')->name('scenario.preview');
    Route::middleware(AdminAccess::class.':admin')->group(function () {
        Route::get('/dead-letters', [\App\Http\AdminDeadLetterController::class, 'index'])->name('dead-letters');
        Route::post('/dead-letters/replay', [\App\Http\AdminDeadLetterController::class, 'replay'])->name('dead-letters.replay');
        Route::post('/dead-letters/quarantine', [\App\Http\AdminDeadLetterController::class, 'quarantine'])->name('dead-letters.quarantine');
        Route::get('/accounts', [AdminWorkspaceController::class, 'accounts'])->name('accounts');
        Route::get('/accounts/new', [AdminWorkspaceController::class, 'accountForm'])->name('account.create');
        Route::get('/accounts/{id}', [AdminWorkspaceController::class, 'accountForm'])->whereNumber('id')->name('account.edit');
        Route::post('/accounts/{id?}', [AdminWorkspaceController::class, 'saveAccount'])->whereNumber('id')->name('account.save');
        Route::get('/audit', [AdminWorkspaceController::class, 'audit'])->name('audit');
    });
    $editable = ['channel', 'scenario', 'recipient', 'message', 'sending'];
    Route::get('/{resource}', [AdminController::class, 'index'])
        ->whereIn('resource', [...$editable, 'eventlog'])->middleware(AdminAccess::class.':list')->name('directory');
    Route::get('/{resource}/new', [AdminController::class, 'form'])
        ->whereIn('resource', $editable)->middleware(AdminAccess::class.':write')->name('create');
    Route::get('/{resource}/record/{key}', [AdminController::class, 'form'])
        ->whereIn('resource', [...$editable, 'eventlog'])->middleware(AdminAccess::class.':read')->name('edit');
    Route::get('/{resource}/export', [AdminController::class, 'export'])
        ->whereIn('resource', [...$editable, 'eventlog'])->middleware(AdminAccess::class.':read')->name('export');
    Route::post('/{resource}/import', [AdminController::class, 'import'])
        ->whereIn('resource', $editable)->middleware(AdminAccess::class.':write')->name('import');
    Route::post('/{resource}/remove/{key}', [AdminController::class, 'delete'])
        ->whereIn('resource', $editable)->middleware(AdminAccess::class.':write')->name('delete');
    Route::post('/{resource}/{key?}', [AdminController::class, 'save'])
        ->whereIn('resource', $editable)->middleware(AdminAccess::class.':write')->name('save');
});
