<?php

use App\Http\Controllers\PrivacyIncidentNotificationController;
use App\Http\Controllers\PrivacyPolicyController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function (): void {
    Route::post('/studies/{study}/privacy-policies', [PrivacyPolicyController::class, 'store'])
        ->name('studies.privacy-policies.store');
    Route::post('/privacy-policies/{privacyPolicyRelease}/approve', [PrivacyPolicyController::class, 'approve'])
        ->middleware('throttle:clinical-signature')->name('privacy-policies.approve');
    Route::post('/privacy/incidents/{personalDataIncident:uuid}/subject-notification-disposition', [PrivacyIncidentNotificationController::class, 'propose'])
        ->middleware('throttle:clinical-signature')->name('privacy-incidents.notification-disposition.propose');
    Route::post('/privacy/incidents/{personalDataIncident:uuid}/subject-notification-disposition/approve', [PrivacyIncidentNotificationController::class, 'approve'])
        ->middleware('throttle:clinical-signature')->name('privacy-incidents.notification-disposition.approve');
    Route::post('/privacy/incidents/{personalDataIncident:uuid}/public-communication', [PrivacyIncidentNotificationController::class, 'recordPublicCommunication'])
        ->middleware('throttle:clinical-signature')->name('privacy-incidents.public-communication.record');
});
