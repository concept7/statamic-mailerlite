<?php

use Concept7\StatamicMailerlite\Http\Controllers\CP\FormConfigController;
use Illuminate\Support\Facades\Route;

Route::prefix('statamic-mailerlite')->name('statamic-mailerlite.')->group(function () {
    Route::get('form-config', [FormConfigController::class, 'index'])->name('form-config.index');
    Route::get('form-config/create', [FormConfigController::class, 'create'])->name('form-config.create');
    Route::post('form-config', [FormConfigController::class, 'store'])->name('form-config.store');
    Route::get('form-config/{id}', [FormConfigController::class, 'edit'])->name('form-config.edit');
    Route::patch('form-config/{id}', [FormConfigController::class, 'update'])->name('form-config.update');
    Route::delete('form-config/{id}', [FormConfigController::class, 'destroy'])->name('form-config.destroy');
});
