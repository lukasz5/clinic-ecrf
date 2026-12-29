<?php

use App\Http\Controllers\AccessReviewController;
use App\Http\Controllers\ClinicalReconstructionImportController;
use App\Http\Controllers\ProfileAController;
use App\Http\Controllers\ProtocolAmendmentController;
use App\Http\Controllers\ProtocolDeviationController;
use App\Http\Controllers\SoftFreezeController;
use App\Http\Controllers\StudyCloseoutController;
use App\Http\Controllers\VisitExpectationController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function (): void {
    Route::get('/studies/{study}/profile-a', ProfileAController::class)->name('profile-a.index');

    Route::get('/studies/{study}/visit-expectations', [VisitExpectationController::class, 'index'])
        ->name('profile-a.visit-expectations.index');
    Route::post('/visit-expectations/{expectation}/status', [VisitExpectationController::class, 'transition'])
        ->name('profile-a.visit-expectations.transition');

    Route::get('/studies/{study}/closeout', [StudyCloseoutController::class, 'show'])->name('studies.closeout');
    Route::post('/studies/{study}/closeout-snapshots', [StudyCloseoutController::class, 'prepare'])
        ->middleware('throttle:clinical-signature')->name('profile-a.closeout.prepare');
    Route::post('/closeout-snapshots/{snapshot}/approve', [StudyCloseoutController::class, 'approve'])
        ->middleware('throttle:clinical-signature')->name('profile-a.closeout.approve');
    Route::post('/studies/{study}/reconstruction-imports', [ClinicalReconstructionImportController::class, 'store'])
        ->name('profile-a.reconstruction-imports.store');

    Route::post('/studies/{study}/protocol-amendments', [ProtocolAmendmentController::class, 'store'])
        ->name('profile-a.amendments.store');
    Route::get('/protocol-amendments/{amendment}', [ProtocolAmendmentController::class, 'show'])
        ->name('profile-a.amendments.show');
    Route::post('/protocol-amendments/{amendment}/transition', [ProtocolAmendmentController::class, 'transition'])
        ->name('profile-a.amendments.transition');

    Route::post('/studies/{study}/protocol-deviations', [ProtocolDeviationController::class, 'store'])
        ->name('profile-a.deviations.store');
    Route::patch('/protocol-deviations/{deviation}', [ProtocolDeviationController::class, 'update'])
        ->name('profile-a.deviations.update');

    Route::post('/studies/{study}/soft-freezes', [SoftFreezeController::class, 'store'])
        ->name('profile-a.soft-freezes.store');
    Route::post('/soft-freezes/{freeze}/release', [SoftFreezeController::class, 'release'])
        ->name('profile-a.soft-freezes.release');

    Route::post('/studies/{study}/access-reviews', [AccessReviewController::class, 'store'])
        ->name('profile-a.access-reviews.store');
    Route::post('/access-review-items/{item}/decision', [AccessReviewController::class, 'decide'])
        ->name('profile-a.access-review-items.decide');
});
