<?php

use App\Http\Controllers\MonitoringController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'throttle:60,1'])
    ->prefix('monitoring')
    ->name('monitoring.')
    ->group(function (): void {
        Route::get('/studies/{study}', [MonitoringController::class, 'index'])->name('index');
        Route::post('/studies/{study}/plans', [MonitoringController::class, 'createPlan'])->name('plans.store');
        Route::post('/plans/{plan}/approve', [MonitoringController::class, 'approvePlan'])->name('plans.approve');
        Route::post('/studies/{study}/risk-snapshots', [MonitoringController::class, 'snapshot'])->name('risk-snapshots.store');
        Route::post('/studies/{study}/findings', [MonitoringController::class, 'openFinding'])->name('findings.store');
        Route::post('/findings/{finding}/respond', [MonitoringController::class, 'respond'])->name('findings.respond');
        Route::post('/findings/{finding}/verify', [MonitoringController::class, 'verify'])->name('findings.verify');
        Route::post('/findings/{finding}/close', [MonitoringController::class, 'close'])->name('findings.close');
        Route::post('/findings/{finding}/capa', [MonitoringController::class, 'createCapa'])->name('capa.store');
        Route::post('/capa/{action}/start', [MonitoringController::class, 'startCapa'])->name('capa.start');
        Route::post('/capa/{action}/complete', [MonitoringController::class, 'completeCapa'])->name('capa.complete');
        Route::post('/capa/{action}/verify', [MonitoringController::class, 'verifyCapa'])->name('capa.verify');
    });
