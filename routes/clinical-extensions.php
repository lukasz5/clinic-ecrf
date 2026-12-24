<?php

use App\Http\Controllers\MedicalCodingController;
use App\Http\Controllers\ParticipantEvidenceReviewController;
use App\Http\Controllers\StudyBuildReleaseController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('clinical-extensions')->name('clinical-extensions.')->group(function (): void {
    Route::get('/studies/{study}/study-builds', [StudyBuildReleaseController::class, 'console'])
        ->name('study-builds.console');
    Route::post('/studies/{study}/study-builds', [StudyBuildReleaseController::class, 'store'])
        ->name('study-builds.store');
    Route::post('/study-builds/{release}/approve', [StudyBuildReleaseController::class, 'approve'])
        ->middleware('throttle:clinical-signature')->name('study-builds.approve');

    Route::post('/studies/{study}/terminology-releases', [MedicalCodingController::class, 'importRelease'])
        ->name('terminology-releases.store');
    Route::post('/terminology-releases/{release}/approve', [MedicalCodingController::class, 'approveRelease'])
        ->middleware('throttle:clinical-signature')->name('terminology-releases.approve');
    Route::post('/studies/{study}/coding-assignments', [MedicalCodingController::class, 'propose'])
        ->name('coding-assignments.store');
    Route::post('/coding-assignments/{assignment}/review', [MedicalCodingController::class, 'review'])
        ->middleware('throttle:clinical-signature')->name('coding-assignments.review');
    Route::post('/participant-evidence/{envelope}/review', [ParticipantEvidenceReviewController::class, 'update'])
        ->name('participant-evidence.review');
});
