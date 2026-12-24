<?php

use App\Http\Controllers\DeviceUnitController;
use App\Http\Controllers\E2bTransmissionController;
use App\Http\Controllers\ImpSupplyController;
use App\Http\Controllers\IvdrControlledResultController;
use App\Http\Controllers\IvdrLabExecutionController;
use App\Http\Controllers\IvdrWorkflowController;
use App\Http\Controllers\MdrSafetyExecutionController;
use App\Http\Controllers\MdrWorkflowController;
use App\Http\Controllers\ProfileBSafetyV2Controller;
use App\Http\Controllers\PvReconciliationController;
use App\Http\Controllers\PvReconciliationV2Controller;
use App\Http\Controllers\RegulatedProfileController;
use App\Http\Controllers\RegulatedReportingPackageController;
use App\Http\Controllers\RegulatedSafetyController;
use App\Http\Controllers\RegulatedWorkbenchController;
use App\Http\Controllers\RegulatoryNotificationController;
use App\Http\Controllers\RtmsController;
use App\Http\Controllers\RtmsScheduleController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('regulated')->name('regulated.')->group(function (): void {
    Route::get('/studies/{study}', RegulatedWorkbenchController::class)->name('workbench');
    Route::post('/studies/{study}/profile', [RegulatedProfileController::class, 'configure'])->name('profile.configure');
    Route::post('/profiles/{profile}/activate', [RegulatedProfileController::class, 'activate'])->name('profile.activate');
    Route::post('/studies/{study}/access-grants', [RegulatedProfileController::class, 'requestGrant'])->name('access-grants.store');
    Route::post('/access-grants/{grant}/approve', [RegulatedProfileController::class, 'approveGrant'])
        ->middleware('throttle:clinical-signature')->name('access-grants.approve');
    Route::post('/access-grants/{grant}/revoke', [RegulatedProfileController::class, 'revokeGrant'])
        ->middleware('throttle:clinical-signature')->name('access-grants.revoke');
    Route::post('/access-grants/{grant}/renew', [RegulatedProfileController::class, 'renewGrant'])
        ->middleware('throttle:clinical-signature')->name('access-grants.renew');

    Route::post('/safety-events/{event}/cases', [RegulatedSafetyController::class, 'store'])->name('safety-cases.store');
    Route::post('/safety-cases/{case}/finalize', [RegulatedSafetyController::class, 'finalize'])->name('safety-cases.finalize');
    Route::post('/safety-cases/{case}/follow-ups', [RegulatedSafetyController::class, 'followUp'])->name('safety-followups.store');
    Route::post('/safety-cases/{case}/versions', [ProfileBSafetyV2Controller::class, 'version'])->name('safety-v2.versions.store');
    Route::post('/safety-case-versions/{version}/assessments', [ProfileBSafetyV2Controller::class, 'assessment'])->name('safety-v2.assessments.store');
    Route::post('/safety-case-versions/{version}/medical-reviews', [ProfileBSafetyV2Controller::class, 'medicalReview'])->name('safety-v2.medical-reviews.store');
    Route::post('/safety-case-versions/{version}/susar-snapshot', [ProfileBSafetyV2Controller::class, 'susar'])->name('safety-v2.susar.store');
    Route::post('/susar-snapshots/{snapshot}/e2b', [ProfileBSafetyV2Controller::class, 'e2b'])->name('safety-v2.e2b.store');
    Route::post('/studies/{study}/pv-reconciliations', [PvReconciliationController::class, 'store'])->name('pv-reconciliations.store');
    Route::post('/pv-reconciliations/{reconciliation}/approve', [PvReconciliationController::class, 'approve'])->name('pv-reconciliations.approve');
    Route::post('/studies/{study}/pv-reconciliations-v2', [PvReconciliationV2Controller::class, 'store'])->name('pv-reconciliations-v2.store');
    Route::post('/pv-reconciliation-items/{item}/resolve', [PvReconciliationV2Controller::class, 'resolve'])->name('pv-reconciliations-v2.resolve');
    Route::post('/pv-reconciliation-runs/{run}/approve', [PvReconciliationV2Controller::class, 'approve'])->name('pv-reconciliations-v2.approve');
    Route::post('/studies/{study}/reporting-packages', [RegulatedReportingPackageController::class, 'store'])->name('reporting-packages.store');
    Route::post('/reporting-packages/{package}/approve', [RegulatedReportingPackageController::class, 'approve'])->name('reporting-packages.approve');

    Route::post('/safety-cases/{case}/e2b', [E2bTransmissionController::class, 'store'])->name('e2b.store');
    Route::post('/e2b/{transmission}/approve', [E2bTransmissionController::class, 'approve'])->name('e2b.approve');
    Route::post('/e2b/{transmission}/queue', [E2bTransmissionController::class, 'queue'])->name('e2b.queue');

    Route::post('/studies/{study}/ctis-notifications', [RegulatoryNotificationController::class, 'store'])->name('ctis-notifications.store');
    Route::post('/ctis-notifications/{notification}/acknowledge', [RegulatoryNotificationController::class, 'acknowledge'])->name('ctis-notifications.acknowledge');
    Route::post('/ctis-notifications/{notification}/escalate', [RegulatoryNotificationController::class, 'escalate'])->name('ctis-notifications.escalate');
    Route::post('/ctis-notifications/{notification}/package', [RegulatoryNotificationController::class, 'preparePackage'])->name('ctis-notifications.package');
    Route::post('/ctis-notifications/{notification}/approve', [RegulatoryNotificationController::class, 'approvePackage'])->name('ctis-notifications.approve');
    Route::post('/ctis-notifications/{notification}/manual-receipt', [RegulatoryNotificationController::class, 'recordReceipt'])->name('ctis-notifications.manual-receipt');

    Route::post('/studies/{study}/rtms-kits', [RtmsController::class, 'registerKit'])->name('rtms-kits.store');
    Route::post('/studies/{study}/rtms-designs', [RtmsScheduleController::class, 'design'])->name('rtms-designs.store');
    Route::post('/rtms-designs/{design}/approve', [RtmsScheduleController::class, 'approveDesign'])->name('rtms-designs.approve');
    Route::post('/rtms-designs/{design}/schedule', [RtmsScheduleController::class, 'schedule'])->name('rtms-schedules.store');
    Route::post('/rtms-schedules/{schedule}/approve', [RtmsScheduleController::class, 'approveSchedule'])->name('rtms-schedules.approve');
    Route::post('/subjects/{subject}/scheduled-allocation', [RtmsScheduleController::class, 'allocate'])->name('rtms.scheduled-allocation');
    Route::post('/subjects/{subject}/allocate-kit', [RtmsController::class, 'allocate'])->name('rtms.allocate');
    Route::post('/rtms-kits/{kit}/accountability', [RtmsController::class, 'accountability'])->name('rtms.accountability');
    Route::post('/allocations/{randomization}/blind-breaks', [RtmsController::class, 'requestBlindBreak'])->name('blind-breaks.store');
    Route::post('/blind-breaks/{blindBreak}/approve', [RtmsController::class, 'approveBlindBreak'])->name('blind-breaks.approve');
    Route::post('/allocations/{randomization}/emergency-unblind/challenge', [RtmsController::class, 'emergencyChallenge'])->name('emergency-unblind.challenge');
    Route::post('/allocations/{randomization}/emergency-unblind', [RtmsController::class, 'emergencyUnblind'])->name('emergency-unblind.store');
    Route::post('/emergency-unblind/{disclosure}/review', [RtmsController::class, 'reviewEmergencyUnblind'])->name('emergency-unblind.review');
    Route::post('/studies/{study}/imp-products', [ImpSupplyController::class, 'product'])->name('imp-products.store');
    Route::post('/imp-products/{product}/batches', [ImpSupplyController::class, 'batch'])->name('imp-batches.store');
    Route::post('/imp-batches/{batch}/qp-decision', [ImpSupplyController::class, 'qpDecision'])->name('imp-batches.qp-decision');
    Route::post('/imp-batches/{batch}/shipments', [ImpSupplyController::class, 'dispatch'])->name('imp-shipments.store');
    Route::post('/imp-shipments/{shipment}/receive', [ImpSupplyController::class, 'receive'])->name('imp-shipments.receive');
    Route::post('/imp-shipments/{shipment}/quarantine-decision', [ImpSupplyController::class, 'quarantineDecision'])->name('imp-shipments.quarantine-decision');
    Route::post('/studies/{study}/imp-reconciliations', [ImpSupplyController::class, 'reconciliation'])->name('imp-reconciliations.store');
    Route::post('/imp-reconciliations/{reconciliation}/approve', [ImpSupplyController::class, 'approveReconciliation'])->name('imp-reconciliations.approve');

    Route::post('/studies/{study}/devices', [MdrWorkflowController::class, 'registerDevice'])->name('devices.store');
    Route::post('/devices/{device}/incidents', [MdrWorkflowController::class, 'reportIncident'])->name('device-incidents.store');
    Route::post('/devices/{device}/accountability', [MdrWorkflowController::class, 'accountability'])->name('device-accountability.store');
    Route::post('/devices/{device}/units', [DeviceUnitController::class, 'store'])->name('device-units.store');
    Route::post('/device-units/{unit}/events', [DeviceUnitController::class, 'event'])->name('device-unit-events.store');
    Route::post('/device-incidents/{incident}/safety-versions', [MdrSafetyExecutionController::class, 'version'])->name('mdr-safety.versions.store');
    Route::post('/mdr-safety-versions/{version}/assessments', [MdrSafetyExecutionController::class, 'assessment'])->name('mdr-safety.assessments.store');
    Route::post('/mdr-safety-versions/{version}/reportability-snapshot', [MdrSafetyExecutionController::class, 'finalize'])->name('mdr-safety.reportability.store');
    Route::post('/mdr-reportability/{snapshot}/capas', [MdrSafetyExecutionController::class, 'capa'])->name('mdr-capas.store');
    Route::post('/mdr-capas/{capa}/actions', [MdrSafetyExecutionController::class, 'action'])->name('mdr-capa-actions.store');
    Route::post('/mdr-capa-actions/{action}/complete', [MdrSafetyExecutionController::class, 'completeAction'])->name('mdr-capa-actions.complete');
    Route::post('/mdr-capas/{capa}/effectiveness', [MdrSafetyExecutionController::class, 'effectiveness'])->name('mdr-capas.effectiveness');
    Route::post('/mdr-capas/{capa}/close', [MdrSafetyExecutionController::class, 'close'])->name('mdr-capas.close');

    Route::post('/studies/{study}/analyzers', [IvdrWorkflowController::class, 'registerAnalyzer'])->name('analyzers.store');
    Route::post('/subjects/{subject}/specimens', [IvdrWorkflowController::class, 'collectSpecimen'])->name('specimens.store');
    Route::post('/specimens/{specimen}/custody', [IvdrWorkflowController::class, 'transfer'])->name('specimen-custody.store');
    Route::post('/specimens/{specimen}/aliquots', [IvdrWorkflowController::class, 'aliquot'])->name('specimen-aliquots.store');
    Route::post('/specimens/{specimen}/results', [IvdrWorkflowController::class, 'result'])->name('performance-results.store');
    Route::post('/studies/{study}/assays', [IvdrLabExecutionController::class, 'assay'])->name('assays.store');
    Route::post('/specimens/{specimen}/lab-runs', [IvdrLabExecutionController::class, 'run'])->name('lab-runs.store');
    Route::post('/lab-runs/{run}/qc-results', [IvdrLabExecutionController::class, 'qcResult'])->name('lab-qc-results.store');
    Route::post('/lab-runs/{run}/qc-decisions', [IvdrLabExecutionController::class, 'qcDecision'])->name('lab-qc-decisions.store');
    Route::post('/lab-qc-decisions/{decision}/approve-override', [IvdrLabExecutionController::class, 'approveOverride'])->name('lab-qc-overrides.approve');
    Route::post('/lab-runs/{run}/result-sources', [IvdrControlledResultController::class, 'stage'])->name('ivdr-result-sources.store');
    Route::post('/ivdr-result-sources/{source}/review', [IvdrControlledResultController::class, 'review'])->name('ivdr-result-sources.review');
    Route::post('/studies/{study}/ivdr-analysis-snapshots', [IvdrControlledResultController::class, 'analysis'])->name('ivdr-analysis.store');
    Route::post('/ivdr-analysis-snapshots/{snapshot}/approve', [IvdrControlledResultController::class, 'approve'])->name('ivdr-analysis.approve');
    Route::get('/ivdr-analysis-snapshots/{snapshot}/package', [IvdrControlledResultController::class, 'package'])->name('ivdr-analysis.package');
});
