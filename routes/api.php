<?php

use App\Http\Controllers\Api\CapabilityController;
use App\Http\Controllers\Api\Hl7GateController;
use App\Http\Controllers\Api\Hl7V2Controller;
use App\Http\Controllers\Api\LivenessController;
use App\Http\Controllers\Api\OperationalReadinessController;
use App\Http\Controllers\Api\ParticipantEvidenceController;
use App\Http\Controllers\Api\PersonalDataIncidentController;
use App\Http\Controllers\Api\PrivacyRequestController;
use Illuminate\Support\Facades\Route;

Route::get('/capabilities', CapabilityController::class);
Route::get('/operations/live', LivenessController::class)->name('operations.live');
Route::get('/operations/readiness', OperationalReadinessController::class)
    ->middleware('throttle:10,1')
    ->name('operations.readiness');
Route::post('/integrations/fhir', [Hl7GateController::class, 'store'])->middleware('throttle:hl7-gate');
Route::post('/integrations/hl7-v2', [Hl7V2Controller::class, 'store'])->middleware('throttle:hl7-gate');
Route::post('/integrations/participant-evidence', [ParticipantEvidenceController::class, 'store'])
    ->middleware('throttle:hl7-gate');
Route::post('/privacy/requests', [PrivacyRequestController::class, 'store'])->middleware('throttle:privacy-ops');
Route::post('/privacy/requests/{privacyRequest:uuid}/actions', [PrivacyRequestController::class, 'act'])->middleware('throttle:privacy-ops');
Route::post('/privacy/incidents', [PersonalDataIncidentController::class, 'store'])->middleware('throttle:privacy-ops');
Route::post('/privacy/incidents/{personalDataIncident:uuid}/actions', [PersonalDataIncidentController::class, 'act'])->middleware('throttle:privacy-ops');
