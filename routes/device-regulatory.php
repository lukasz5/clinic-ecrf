<?php

use App\Http\Controllers\DeviceRegulatoryEvidenceController;
use App\Http\Controllers\RegulatedExecutionReleaseController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'throttle:60,1'])
    ->prefix('device-regulatory')
    ->name('device-regulatory.')
    ->group(function (): void {
        Route::post('/studies/{study}/plans', [DeviceRegulatoryEvidenceController::class, 'createPlan'])->name('plans.store');
        Route::post('/plans/{plan}/endpoints', [DeviceRegulatoryEvidenceController::class, 'addEndpoint'])->name('endpoints.store');
        Route::post('/plans/{plan}/jurisdictions', [DeviceRegulatoryEvidenceController::class, 'addJurisdiction'])->name('jurisdictions.store');
        Route::post('/plans/{plan}/artifacts', [DeviceRegulatoryEvidenceController::class, 'storeArtifact'])->name('artifacts.store');
        Route::post('/plans/{plan}/approve', [DeviceRegulatoryEvidenceController::class, 'approvePlan'])->name('plans.approve');
        Route::post('/plans/{plan}/submissions', [DeviceRegulatoryEvidenceController::class, 'createSubmission'])->name('submissions.store');
        Route::post('/submissions/{submission}/approve', [DeviceRegulatoryEvidenceController::class, 'approveSubmission'])->name('submissions.approve');
        Route::post('/submissions/{submission}/manual-submission', [DeviceRegulatoryEvidenceController::class, 'recordManualSubmission'])->name('submissions.manual');
        Route::post('/submissions/{submission}/receipts', [DeviceRegulatoryEvidenceController::class, 'recordReceipt'])->name('receipts.store');
        Route::post('/studies/{study}/execution-releases', [RegulatedExecutionReleaseController::class, 'store'])->name('execution-releases.store');
        Route::post('/execution-releases/{release}/approve', [RegulatedExecutionReleaseController::class, 'approve'])->name('execution-releases.approve');
    });
