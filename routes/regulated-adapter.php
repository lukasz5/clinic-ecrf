<?php

use App\Http\Controllers\E2bOutboxController;
use App\Http\Controllers\E2bTransmissionController;
use Illuminate\Support\Facades\Route;

Route::post('/e2b/outbox/claim', [E2bOutboxController::class, 'claim'])
    ->name('e2b.outbox.claim');
Route::post('/e2b/outbox/{outbox}/transport-result', [E2bOutboxController::class, 'transportResult'])
    ->name('e2b.outbox.transport-result');
Route::post('/e2b/{transmission}/transport-result', [E2bTransmissionController::class, 'transportResult'])
    ->name('e2b.transport-result');
Route::post('/e2b/{transmission}/acknowledgement', [E2bTransmissionController::class, 'acknowledge'])
    ->name('e2b.acknowledge');
