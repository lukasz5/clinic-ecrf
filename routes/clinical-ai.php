<?php

use App\Http\Controllers\ClinicalAiController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'throttle:clinical-ai'])
    ->prefix('clinical-ai')
    ->name('clinical-ai.')
    ->group(function (): void {
        Route::get('/studies/{study}', [ClinicalAiController::class, 'page'])->name('studies.show');
        Route::get('/studies/{study}/releases', [ClinicalAiController::class, 'releases'])->name('releases.index');
        Route::post('/studies/{study}/releases', [ClinicalAiController::class, 'createRelease'])->name('releases.store');
        Route::post('/releases/{release}/approve', [ClinicalAiController::class, 'approveRelease'])
            ->middleware('throttle:clinical-signature')->name('releases.approve');
        Route::post('/releases/{release}/suspend', [ClinicalAiController::class, 'suspendRelease'])->name('releases.suspend');
        Route::get('/studies/{study}/worklist', [ClinicalAiController::class, 'worklist'])->name('worklist');
        Route::post('/studies/{study}/drafts', [ClinicalAiController::class, 'requestDraft'])->name('drafts.store');
        Route::post('/cases/{case}/review', [ClinicalAiController::class, 'review'])->name('cases.review');
    });
