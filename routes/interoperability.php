<?php

use App\Http\Controllers\ClinicalMappingController;
use App\Http\Controllers\ClinicalReconciliationController;
use App\Http\Controllers\InteroperabilityWorkbenchController;
use App\Http\Controllers\RetentionController;
use App\Http\Controllers\StudyArchiveController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function (): void {
    Route::get('/studies/{study}/interoperability', InteroperabilityWorkbenchController::class)
        ->name('studies.interoperability');
    Route::post('/studies/{study}/clinical-mappings', [ClinicalMappingController::class, 'store'])
        ->name('studies.clinical-mappings.store');
    Route::post('/clinical-mappings/{mapping}/approve', [ClinicalMappingController::class, 'approve'])
        ->middleware('throttle:clinical-signature')->name('clinical-mappings.approve');
    Route::post('/studies/{study}/reconciliations', [ClinicalReconciliationController::class, 'store'])
        ->name('studies.reconciliations.store');
    Route::post('/clinical-reconciliations/{reconciliation}/apply', [ClinicalReconciliationController::class, 'apply'])
        ->name('clinical-reconciliations.apply');
    Route::post('/clinical-reconciliations/{reconciliation}/reject', [ClinicalReconciliationController::class, 'reject'])
        ->name('clinical-reconciliations.reject');
    Route::get('/studies/{study}/retention', [RetentionController::class, 'index'])->name('studies.retention');
    Route::post('/studies/{study}/retention-policies', [RetentionController::class, 'storePolicy'])->name('studies.retention-policies.store');
    Route::post('/retention-policies/{policy}/approve', [RetentionController::class, 'approvePolicy'])
        ->middleware('throttle:clinical-signature')->name('retention-policies.approve');
    Route::post('/studies/{study}/legal-holds', [RetentionController::class, 'placeHold'])->name('studies.legal-holds.store');
    Route::post('/legal-holds/{hold}/release', [RetentionController::class, 'releaseHold'])
        ->middleware('throttle:clinical-signature')->name('legal-holds.release');
    Route::post('/studies/{study}/archive-checkpoints', [RetentionController::class, 'stageArchive'])->name('studies.archive-checkpoints.store');
    Route::post('/archive-checkpoints/{checkpoint}/worm-evidence', [RetentionController::class, 'recordWormEvidence'])
        ->middleware('throttle:clinical-signature')->name('archive-checkpoints.worm-evidence');
    Route::post('/archive-checkpoints/{checkpoint}/receipt-document', [RetentionController::class, 'receiptDocument'])
        ->name('archive-checkpoints.receipt-document');
    Route::post('/studies/{study}/archive-requests', [StudyArchiveController::class, 'prepare'])
        ->middleware('throttle:clinical-signature')->name('studies.archive-requests.store');
    Route::post('/study-archive-requests/{archiveRequest}/approve', [StudyArchiveController::class, 'approve'])
        ->middleware('throttle:clinical-signature')->name('study-archive-requests.approve');
    Route::post('/study-archive-requests/{archiveRequest}/reject', [StudyArchiveController::class, 'reject'])
        ->middleware('throttle:clinical-signature')->name('study-archive-requests.reject');
});
