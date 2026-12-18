<?php

use Illuminate\Support\Facades\Route;
use Torgash\Guard\Http\Admin\AntispamController;
use Torgash\Guard\Http\Admin\AuditController;
use Torgash\Guard\Http\Admin\BlocksController;
use Torgash\Guard\Http\Admin\ErrorsController;
use Torgash\Guard\Http\Admin\InvariantsController;

// Registered before the wildcard {error} routes so "clear-resolved" is never
// captured as an id.
Route::post('errors/bulk', [ErrorsController::class, 'bulk'])->name('errors.bulk');
Route::post('errors/clear-resolved', [ErrorsController::class, 'clearResolved'])->name('errors.clear_resolved');

Route::get('errors', [ErrorsController::class, 'index'])->name('errors.index');
Route::get('errors/{error}', [ErrorsController::class, 'show'])->name('errors.show');
Route::post('errors/{error}/resolve', [ErrorsController::class, 'resolve'])->name('errors.resolve');
Route::post('errors/{error}/reopen', [ErrorsController::class, 'reopen'])->name('errors.reopen');
Route::delete('errors/{error}', [ErrorsController::class, 'destroy'])->name('errors.destroy');

// No delete on purpose: an audit trail with a delete button is not an audit
// trail. Rows leave by ageing out, and nothing else. Undoing a change writes
// to the THING changed (and so adds an entry), never to the trail.
Route::get('audit', [AuditController::class, 'index'])->name('audit.index');
Route::post('audit/{entry}/revert', [AuditController::class, 'revert'])->middleware('can:guard.revert')->name('audit.revert');
Route::post('audit/task/{task}/revert', [AuditController::class, 'revertTask'])->whereNumber('task')->middleware('can:guard.revert')->name('audit.revert_task');

Route::get('invariants', [InvariantsController::class, 'index'])->name('invariants.index');
Route::post('invariants/run', [InvariantsController::class, 'run'])->name('invariants.run');
Route::post('invariants/self-test', [InvariantsController::class, 'selfTest'])->name('invariants.self_test');
Route::post('invariants/findings/bulk', [InvariantsController::class, 'bulk'])->name('invariants.bulk');
Route::post('invariants/{finding}/ignore', [InvariantsController::class, 'ignore'])->name('invariants.ignore');
Route::post('invariants/{finding}/unignore', [InvariantsController::class, 'unignore'])->name('invariants.unignore');

// Blocking. The Release button here is a convenience; the way back in when the
// admin itself is behind the door is `php artisan guard:unblock` (PLAN §25.2/4).
Route::get('blocks', [BlocksController::class, 'index'])->name('blocks.index');
Route::post('blocks', [BlocksController::class, 'store'])->name('blocks.store');
Route::post('blocks/bulk', [BlocksController::class, 'bulk'])->name('blocks.bulk');
Route::post('blocks/{block}/release', [BlocksController::class, 'release'])->name('blocks.release');
Route::post('blocks/{block}/enforce', [BlocksController::class, 'enforce'])->name('blocks.enforce');

// The antispam: what it caught, and what it goes by. Changing the second is
// changing the module's settings, and needs the same right as the settings page.
Route::get('antispam', [AntispamController::class, 'index'])->name('antispam.index');
Route::post('antispam/bulk', [AntispamController::class, 'bulk'])->name('antispam.bulk');
Route::post('antispam/{message}/clear', [AntispamController::class, 'clear'])->whereNumber('message')->name('antispam.clear');
Route::get('antispam/rules', [AntispamController::class, 'rules'])->name('antispam.rules');
Route::post('antispam/try', [AntispamController::class, 'try'])->name('antispam.try');
Route::middleware('can:settings.manage')->group(function () {
    Route::put('antispam/rules', [AntispamController::class, 'save'])->name('antispam.save');
    Route::post('antispam/rules/{rule}/reset', [AntispamController::class, 'reset'])->name('antispam.reset');
    Route::post('antispam/sets', [AntispamController::class, 'remember'])->name('antispam.sets.remember');
    Route::post('antispam/sets/undo', [AntispamController::class, 'undo'])->name('antispam.sets.undo');
    Route::post('antispam/sets/{set}', [AntispamController::class, 'apply'])->name('antispam.sets.apply');
    Route::delete('antispam/sets/{set}', [AntispamController::class, 'forget'])->name('antispam.sets.forget');
});
