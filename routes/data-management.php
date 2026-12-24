<?php

use App\Http\Controllers\ClinicalExportController;
use App\Http\Controllers\CrfUnlockController;
use App\Http\Controllers\DataManagementDashboardController;
use App\Http\Controllers\DataReviewController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function (): void {
    Route::get('/studies/{study}/data-management', DataManagementDashboardController::class)
        ->name('studies.data-management');
    Route::post('/form-instances/{instance}/reviews', [DataReviewController::class, 'store'])
        ->name('form-instances.reviews.store');
    Route::post('/form-instances/{instance}/unlock-requests', [CrfUnlockController::class, 'store'])
        ->name('form-instances.unlock-requests.store');
    Route::post('/unlock-requests/{unlockRequest}/approve', [CrfUnlockController::class, 'approve'])
        ->middleware('throttle:clinical-signature')->name('unlock-requests.approve');
    Route::post('/unlock-requests/{unlockRequest}/reject', [CrfUnlockController::class, 'reject'])
        ->middleware('throttle:clinical-signature')->name('unlock-requests.reject');
    Route::post('/studies/{study}/exports', [ClinicalExportController::class, 'storeStudy'])
        ->name('studies.exports.store');
    Route::post('/subjects/{subject}/certified-copies', [ClinicalExportController::class, 'storeCertifiedCopy'])
        ->name('subjects.certified-copies.store');
    Route::get('/clinical-exports/{clinicalExport}/download', [ClinicalExportController::class, 'download'])
        ->name('clinical-exports.download');
});
