<?php

use Illuminate\Support\Facades\Route;
use KareliaLabs\ScheduledChanges\Http\Controllers\ScheduledChangesController;

Route::prefix('scheduled-changes')->name('karelia-scheduled-changes.')->group(function () {
    Route::get('/', [ScheduledChangesController::class, 'index'])->name('index');
    Route::get('list', [ScheduledChangesController::class, 'list'])->name('list');
    Route::patch('{change}', [ScheduledChangesController::class, 'update'])->name('update');
    Route::delete('{change}', [ScheduledChangesController::class, 'destroy'])->name('destroy');
});
