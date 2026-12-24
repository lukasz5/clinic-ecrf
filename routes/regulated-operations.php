<?php

use App\Http\Controllers\RegulatedOperationsWorklistController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'throttle:60,1'])
    ->prefix('regulated-operations')
    ->name('regulated-operations.')
    ->group(function (): void {
        Route::get('/studies/{study}', [RegulatedOperationsWorklistController::class, 'index'])
            ->name('index');
        Route::get('/studies/{study}/worklist', [RegulatedOperationsWorklistController::class, 'worklist'])
            ->name('worklist');
        Route::get('/studies/{study}/resources/{resource}', [RegulatedOperationsWorklistController::class, 'resources'])
            ->where('resource', '[a-z0-9-]+')
            ->name('resources.index');
        Route::get('/studies/{study}/resources/{resource}/{uuid}', [RegulatedOperationsWorklistController::class, 'show'])
            ->where('resource', '[a-z0-9-]+')
            ->whereUuid('uuid')
            ->name('resources.show');
    });
