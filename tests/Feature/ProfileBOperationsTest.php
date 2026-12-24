<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\EligibilityAssessment;
use App\Models\ImpAccountabilityEntry;
use App\Models\ImpProduct;
use App\Models\ImpReconciliation;
use App\Models\PvReconciliationItem;
use App\Models\PvReconciliationRun;
use App\Models\RegulatedAccessGrant;
use App\Models\RegulatedReportingPackage;
use App\Models\RegulatedStudyProfile;
use App\Models\RegulatoryClockEvent;
use App\Models\RegulatoryNotification;
use App\Models\RtmsDesign;
use App\Models\RtmsKit;
use App\Models\RtmsRandomization;
use App\Models\RtmsSchedule;
use App\Models\RtmsScheduleSlot;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\SubjectConsent;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use App\Services\Regulated\EvidenceSignatureVerifier;
use App\Services\Regulated\RegulatedAccessService;
use App\Services\Regulated\RegulatedProfileService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

final class ProfileBOperationsTest extends TestCase
{
    use RefreshDatabase;

    private string $signingSecret;

    protected function setUp(): void
    {
        parent::setUp();
        $keyPair = sodium_crypto_sign_keypair();
        $this->signingSecret = sodium_crypto_sign_secretkey($keyPair);
        config()->set('services.regulated_evidence.trusted_ed25519_keys', [
            'test-statistician' => base64_encode(sodium_crypto_sign_publickey($keyPair)),
        ]);
        config()->set('clinic.release.require_active_study_build', false);
        $this->travelTo('2026-07-13 12:00:00');
    }

    public function test_signed_schedule_imp_supply_and_accountability_form_one_controlled_blinded_flow(): void
    {
        [$tenant, $study, $site, $subject, $grantor] = $this->domain();
        $maker = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'imp-maker@example.test');
        $checker = $this->member($tenant, $study, StudyRole::SponsorAdmin, 'imp-checker@example.test');
        $independent = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'imp-independent@example.test');
        $investigator = $this->member($tenant, $study, StudyRole::Investigator, 'rtms-investigator@example.test', $site);
        $witness = $this->member($tenant, $study, StudyRole::StudyCoordinator, 'rtms-witness@example.test', $site);
        $outsider = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'No delegation',
            'email' => 'no-delegation@example.test', 'password' => Hash::make('Password!2026'),
            'tenant_role' => TenantRole::Member, 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $profile = $this->profile($study, ['rtms' => true, 'imp_accountability' => true]);
        foreach ([$maker, $checker, $independent] as $actor) {
            $this->grant($study, $actor, RegulatedAccessService::RTSM_UNBLINDED, $grantor);
            $this->grant($study, $actor, RegulatedAccessService::IMP_SUPPLY, $grantor);
        }
        foreach ([$investigator, $witness] as $actor) {
            $this->grant($study, $actor, RegulatedAccessService::RTSM_BLINDED, $grantor, $site);
            $this->grant($study, $actor, RegulatedAccessService::IMP_SUPPLY, $grantor, $site);
        }
        $this->consentAndEligibility($subject, $investigator);

        $this->actingAs($outsider)->postJson("/regulated/studies/{$study->id}/imp-products", [
            'product_code' => 'IMP-A', 'blinded_name' => 'Study treatment', 'treatment_arm' => 'Active 50 mg',
        ])->assertForbidden();
        $productResponse = $this->actingAs($maker)->postJson("/regulated/studies/{$study->id}/imp-products", [
            'product_code' => 'IMP-A', 'blinded_name' => 'Study treatment',
            'treatment_arm' => 'Active 50 mg', 'description' => 'Controlled active investigational medicinal product.',
        ])->assertCreated()->assertJsonMissingPath('treatment_arm');
        $product = ImpProduct::query()->findOrFail($productResponse->json('id'));
        $batchResponse = $this->actingAs($maker)->postJson("/regulated/imp-products/{$product->id}/batches", [
            'batch_number' => 'BATCH-2026-01', 'expires_at' => '2027-12-31', 'released_quantity' => 1,
        ])->assertCreated()->assertJsonPath('qp_status', 'pending');
        $batchId = $batchResponse->json('id');
        $this->actingAs($maker)->postJson("/regulated/imp-batches/{$batchId}/qp-decision", [
            'decision' => 'released', 'evidence' => ['certificate_sha256' => str_repeat('1', 64)],
        ])->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($checker)->postJson("/regulated/imp-batches/{$batchId}/qp-decision", [
            'decision' => 'released', 'evidence' => ['certificate_sha256' => str_repeat('1', 64)],
        ])->assertOk()->assertJsonPath('qp_status', 'released')->assertJsonMissingPath('qp_release_evidence');
        $shipmentResponse = $this->actingAs($maker)->postJson("/regulated/imp-batches/{$batchId}/shipments", [
            'destination_site_id' => $site->id, 'shipment_number' => 'SHIP-001',
            'origin_depot' => 'EU Central Depot', 'quantity' => 1,
            'dispatch_evidence' => ['awb_sha256' => str_repeat('2', 64)],
        ])->assertCreated()->assertJsonPath('status', 'dispatched');
        $shipmentId = $shipmentResponse->json('id');
        $this->actingAs($checker)->postJson("/regulated/imp-shipments/{$shipmentId}/receive", [
            'receipt_evidence' => ['receipt_sha256' => str_repeat('3', 64)],
            'temperature_excursion' => true,
            'temperature_evidence' => ['logger_sha256' => str_repeat('4', 64)],
        ])->assertOk()->assertJsonPath('status', 'quarantined');
        $quarantineCutoff = now('UTC');
        $quarantineEventId = (int) DB::table('regulated_imp_supply_events')
            ->where('imp_shipment_id', $shipmentId)->max('id');
        $this->travel(1)->minute();
        $this->actingAs($maker)->postJson("/regulated/studies/{$study->id}/rtms-kits", [
            'study_site_id' => $site->id, 'imp_batch_id' => $batchId, 'imp_shipment_id' => $shipmentId,
            'kit_code' => 'KIT-001', 'blinded_label' => 'KIT A001', 'treatment_arm' => 'Active 50 mg',
        ])->assertUnprocessable()->assertJsonValidationErrors('supply');
        $this->actingAs($independent)->postJson("/regulated/imp-shipments/{$shipmentId}/quarantine-decision", [
            'decision' => 'released', 'evidence' => ['assessment_sha256' => str_repeat('5', 64)],
        ])->assertOk()->assertJsonPath('status', 'released');
        $kitResponse = $this->actingAs($maker)->postJson("/regulated/studies/{$study->id}/rtms-kits", [
            'study_site_id' => $site->id, 'imp_batch_id' => $batchId, 'imp_shipment_id' => $shipmentId,
            'kit_code' => 'KIT-001', 'blinded_label' => 'KIT A001', 'treatment_arm' => 'Active 50 mg',
        ])->assertCreated()->assertJsonMissingPath('treatment_arm');
        $kit = RtmsKit::query()->findOrFail($kitResponse->json('id'));
        $this->assertNotNull($kit->supply_binding_sha256);

        $designResponse = $this->actingAs($maker)->postJson("/regulated/studies/{$study->id}/rtms-designs", [
            'description' => 'Externally generated blocked schedule for the principal treatment stratum.',
            'strata_codes' => ['ALL'],
        ])->assertCreated()->assertJsonPath('status', 'draft')->assertJsonMissingPath('definition_payload');
        $design = RtmsDesign::query()->findOrFail($designResponse->json('id'));
        $this->assertSame($profile->id, $design->regulated_profile_id);
        $this->actingAs($maker)->postJson("/regulated/rtms-designs/{$design->id}/approve")
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($checker)->postJson("/regulated/rtms-designs/{$design->id}/approve")
            ->assertOk()->assertJsonPath('status', 'active');
        $rows = [[
            'sequence' => 1, 'stratum_code' => 'ALL',
            'allocation_code' => 'ALLOC-0001', 'treatment_arm' => 'Active 50 mg',
        ]];
        $scheduleDocument = [
            'contract' => 'clinic-rtms-schedule.v1', 'study_id' => $study->id,
            'design_uuid' => $design->uuid, 'design_sha256' => $design->definition_sha256,
            'rows' => $rows,
        ];
        $scheduleHash = hash('sha256', CanonicalJson::encode($scheduleDocument));
        $scheduleResponse = $this->actingAs($maker)->postJson("/regulated/rtms-designs/{$design->id}/schedule", [
            'source_name' => 'independent-statistician-schedule.csv',
            'statistician_identifier' => 'STAT-EXT-001', 'signing_key_id' => 'test-statistician',
            'detached_signature' => $this->signature('clinic-rtms-schedule.v1', $design->definition_sha256, $scheduleHash),
            'schedule_sha256' => $scheduleHash, 'rows' => $rows,
        ])->assertCreated()->assertJsonPath('status', 'imported')->assertJsonMissingPath('detached_signature');
        $schedule = RtmsSchedule::query()->findOrFail($scheduleResponse->json('id'));
        $this->actingAs($maker)->postJson("/regulated/rtms-schedules/{$schedule->id}/approve")
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($checker)->postJson("/regulated/rtms-schedules/{$schedule->id}/approve")
            ->assertOk()->assertJsonPath('status', 'approved');

        $allocationResponse = $this->actingAs($investigator)->postJson("/regulated/subjects/{$subject->id}/scheduled-allocation", [
            'stratum_code' => 'ALL', 'reason' => 'Protocol eligibility confirmed before dispensing.',
            'witnessed_by' => $witness->id, 'witness_evidence_sha256' => str_repeat('6', 64),
        ])->assertCreated()->assertJsonPath('allocation_reference', 'ALLOC-0001')
            ->assertJsonPath('allocation_method', 'external_signed_schedule')
            ->assertJsonMissingPath('treatment_arm')->assertJsonMissingPath('randomization_number');
        $allocation = RtmsRandomization::query()->findOrFail($allocationResponse->json('id'));
        $slot = RtmsScheduleSlot::query()->sole();
        $this->assertSame('consumed', $slot->status);
        $this->assertSame($subject->id, $slot->consumed_subject_id);
        $this->assertSame($slot->id, $allocation->rtms_schedule_slot_id);
        $this->assertSame(2, ImpAccountabilityEntry::query()->where('kit_id', $kit->id)->count());
        $this->assertSame(str_repeat('6', 64), ImpAccountabilityEntry::query()->where('kit_id', $kit->id)->latest('sequence')->value('witness_evidence_sha256'));
        $this->actingAs($investigator)->postJson("/regulated/subjects/{$subject->id}/scheduled-allocation", [
            'stratum_code' => 'ALL', 'reason' => 'A duplicate allocation must be rejected.',
            'witnessed_by' => $witness->id, 'witness_evidence_sha256' => str_repeat('6', 64),
        ])->assertUnprocessable()->assertJsonValidationErrors('subject');
        $secondSubject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'PL01-002', 'status' => 'active', 'screened_at' => now()->subWeek(),
            'enrolled_at' => now()->subDays(4), 'attributes' => ['consent_language' => 'pl'], 'created_by' => $grantor->id,
        ]);
        $this->consentAndEligibility($secondSubject, $investigator);
        $this->actingAs($investigator)->postJson("/regulated/subjects/{$secondSubject->id}/scheduled-allocation", [
            'stratum_code' => 'ALL', 'reason' => 'A consumed schedule row must never be allocated twice.',
            'witnessed_by' => $witness->id, 'witness_evidence_sha256' => str_repeat('6', 64),
        ])->assertUnprocessable()->assertJsonValidationErrors('schedule');

        config()->set('clinic.auth.mfa_required', false);
        $this->actingAs($investigator)->postJson("/regulated/allocations/{$allocation->id}/emergency-unblind", [
            'password' => 'Password!2026',
            'reason' => 'Emergency treatment decision requires immediate investigator code break.',
            'emergency_attestation' => true,
        ])->assertOk()->assertJsonPath('allocation_reference', 'ALLOC-0001')
            ->assertJsonPath('treatment_arm', 'Active 50 mg');

        $rawKitTreatment = DB::table('regulated_rtms_kits')->where('id', $kit->id)->value('treatment_arm');
        $rawSlotTreatment = DB::table('regulated_rtms_schedule_slots')->where('id', $slot->id)->value('treatment_arm');
        $rawAllocationTreatment = DB::table('regulated_rtms_randomizations')->where('id', $allocation->id)->value('treatment_arm');
        $this->assertNotSame('Active 50 mg', $rawKitTreatment);
        $this->assertNotSame('Active 50 mg', $rawSlotTreatment);
        $this->assertNotSame('Active 50 mg', $rawAllocationTreatment);

        $this->actingAs($maker)->postJson("/regulated/rtms-kits/{$kit->id}/accountability", [
            'subject_id' => $subject->id, 'action' => 'returned', 'quantity' => 1,
            'reason' => 'Participant returned the complete dispensed unit.',
        ])->assertUnprocessable()->assertJsonValidationErrors('witnessed_by');
        $this->actingAs($maker)->postJson("/regulated/rtms-kits/{$kit->id}/accountability", [
            'subject_id' => $subject->id, 'action' => 'returned', 'quantity' => 1,
            'reason' => 'Participant returned the complete dispensed unit.',
            'witnessed_by' => $checker->id, 'witness_evidence_sha256' => str_repeat('7', 64),
        ])->assertCreated()->assertJsonPath('action', 'returned');
        $returnedCutoff = now('UTC');
        $returnedEventId = (int) DB::table('regulated_imp_accountability')
            ->where('kit_id', $kit->id)->max('id');
        $this->travel(1)->minute();
        $this->actingAs($maker)->postJson("/regulated/rtms-kits/{$kit->id}/accountability", [
            'action' => 'destroyed', 'quantity' => -1,
            'reason' => 'Authorized witnessed destruction after reconciliation.',
            'witnessed_by' => $checker->id, 'witness_evidence_sha256' => str_repeat('8', 64),
        ])->assertCreated()->assertJsonPath('action', 'destroyed');
        $entries = ImpAccountabilityEntry::query()->where('kit_id', $kit->id)->orderBy('sequence')->get();
        $this->assertCount(4, $entries);
        $this->assertSame($entries[2]->event_sha256, $entries[3]->previous_event_sha256);
        $this->assertSame('destroyed', $kit->fresh()->status);
        $lateBackdatedEntry = (array) DB::table('regulated_imp_accountability')->where('id', $entries->last()->id)->first();
        unset($lateBackdatedEntry['id']);
        DB::table('regulated_imp_accountability')->insert(array_replace($lateBackdatedEntry, [
            'uuid' => (string) Str::uuid(), 'sequence' => $entries->last()->sequence + 1,
            'action' => 'reconciled', 'quantity' => 0, 'balance_after' => 0,
            'previous_event_sha256' => $entries->last()->event_sha256,
            'event_sha256' => hash('sha256', 'late-backdated-reconciliation-event'),
            'recorded_at' => $returnedCutoff->copy()->subSecond(),
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]));

        $quarantineReconciliationResponse = $this->actingAs($maker)->postJson("/regulated/studies/{$study->id}/imp-reconciliations", [
            'study_site_id' => $site->id, 'imp_batch_id' => $batchId,
            'reconciliation_type' => 'periodic', 'cutoff_at' => $quarantineCutoff->toIso8601String(),
        ])->assertCreated()->assertJsonPath('status', 'open')->assertJsonPath('unresolved_count', 1);
        $quarantineReconciliation = ImpReconciliation::query()->findOrFail($quarantineReconciliationResponse->json('id'));
        $this->assertSame(1, $quarantineReconciliation->counts_snapshot['quarantined_shipments']);
        $this->assertSame(0, $quarantineReconciliation->counts_snapshot['registered_kits']);
        $this->assertSame($quarantineEventId, $quarantineReconciliation->counts_snapshot['_snapshot_boundary']['shipment_event_id']);
        $this->assertSame('shipment_quarantined', $quarantineReconciliation->unresolved_items[0]['type']);

        $returnedReconciliationResponse = $this->actingAs($maker)->postJson("/regulated/studies/{$study->id}/imp-reconciliations", [
            'study_site_id' => $site->id, 'imp_batch_id' => $batchId,
            'reconciliation_type' => 'closeout', 'cutoff_at' => $returnedCutoff->toIso8601String(),
        ])->assertCreated()->assertJsonPath('status', 'open')->assertJsonPath('unresolved_count', 1);
        $returnedReconciliation = ImpReconciliation::query()->findOrFail($returnedReconciliationResponse->json('id'));
        $this->assertSame(1, $returnedReconciliation->counts_snapshot['returned_kits']);
        $this->assertSame(0, $returnedReconciliation->counts_snapshot['destroyed_kits']);
        $this->assertSame($returnedEventId, $returnedReconciliation->counts_snapshot['_snapshot_boundary']['kit_event_id']);
        $this->assertSame('kit_not_destroyed_at_closeout', $returnedReconciliation->unresolved_items[0]['type']);

        $reconciliation = $this->actingAs($maker)->postJson("/regulated/studies/{$study->id}/imp-reconciliations", [
            'study_site_id' => $site->id, 'imp_batch_id' => $batchId,
            'reconciliation_type' => 'closeout', 'cutoff_at' => now()->toIso8601String(),
        ])->assertCreated()->assertJsonPath('status', 'ready')->assertJsonPath('unresolved_count', 0);
        $reconciliationId = $reconciliation->json('id');
        $this->actingAs($maker)->postJson("/regulated/imp-reconciliations/{$reconciliationId}/approve")
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($checker)->postJson("/regulated/imp-reconciliations/{$reconciliationId}/approve")
            ->assertOk()->assertJsonPath('status', 'approved');
        $this->actingAs($independent)->postJson("/regulated/imp-reconciliations/{$reconciliationId}/approve")
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->assertSame($checker->id, ImpReconciliation::query()->findOrFail($reconciliationId)->approved_by);

        [, $otherStudy, $otherSite, $otherSubject] = $this->domain();
        $otherProfile = $this->profile($otherStudy, ['rtms' => true, 'imp_accountability' => true]);
        $otherProduct = ImpProduct::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $otherStudy->id,
            'product_code' => 'OTHER-IMP', 'blinded_name' => 'Other study product',
            'treatment_arm' => 'Other study arm', 'status' => 'active', 'created_by' => $grantor->id,
        ]);

        $this->assertRawInsertRejected('regulated_rtms_designs', $design->id, [
            'uuid' => (string) Str::uuid(), 'regulated_profile_id' => $otherProfile->id,
            'version' => 99, 'status' => 'draft', 'approved_by' => null, 'approved_at' => null, 'superseded_at' => null,
        ], 'invalid RTSM design insert state or study scope');
        $this->assertRawInsertRejected('regulated_rtms_schedules', $schedule->id, [
            'uuid' => (string) Str::uuid(), 'schedule_sha256' => hash('sha256', 'raw-approved-schedule'),
        ], 'invalid RTSM schedule insert state or design scope');
        $this->assertRawInsertRejected('regulated_rtms_schedule_slots', $slot->id, [
            'uuid' => (string) Str::uuid(), 'sequence' => 99, 'allocation_code' => 'RAW-CONSUMED',
            'row_sha256' => hash('sha256', 'raw-consumed-slot'),
        ], 'invalid RTSM slot insert state or schedule scope');
        $this->assertRawInsertRejected('regulated_imp_products', $product->id, [
            'uuid' => (string) Str::uuid(), 'product_code' => 'RAW-RETIRED', 'status' => 'retired',
        ], 'IMP products must be inserted active');
        $this->assertRawInsertRejected('regulated_imp_batches', $batchId, [
            'uuid' => (string) Str::uuid(), 'batch_number' => 'RAW-QP-RELEASED',
            'qp_evidence_sha256' => hash('sha256', 'raw-qp-release'),
        ], 'invalid IMP batch insert state or product scope');
        $this->assertRawInsertRejected('regulated_imp_batches', $batchId, [
            'uuid' => (string) Str::uuid(), 'batch_number' => 'RAW-CROSS-PRODUCT',
            'imp_product_id' => $otherProduct->id, 'qp_status' => 'pending',
            'qp_release_evidence' => null, 'qp_evidence_sha256' => null, 'qp_decided_by' => null, 'qp_decided_at' => null,
        ], 'invalid IMP batch insert state or product scope');
        $this->assertRawInsertRejected('regulated_imp_shipments', $shipmentId, [
            'uuid' => (string) Str::uuid(), 'shipment_number' => 'RAW-RECEIVED',
            'dispatch_sha256' => hash('sha256', 'raw-received-dispatch'),
            'receipt_sha256' => hash('sha256', 'raw-received-receipt'),
            'temperature_sha256' => hash('sha256', 'raw-received-temperature'),
            'quarantine_decision_sha256' => hash('sha256', 'raw-received-decision'),
        ], 'invalid IMP shipment insert state or destination scope');
        $this->assertRawInsertRejected('regulated_imp_shipments', $shipmentId, [
            'uuid' => (string) Str::uuid(), 'destination_site_id' => $otherSite->id,
            'shipment_number' => 'RAW-CROSS-SITE', 'status' => 'dispatched',
            'dispatch_sha256' => hash('sha256', 'raw-cross-site-dispatch'),
            'receipt_evidence' => null, 'receipt_sha256' => null, 'received_by' => null, 'received_at' => null,
            'temperature_excursion' => null, 'temperature_evidence' => null, 'temperature_sha256' => null,
            'quarantine_decided_by' => null, 'quarantine_decided_at' => null,
            'quarantine_decision_evidence' => null, 'quarantine_decision_sha256' => null,
        ], 'invalid IMP shipment insert state or destination scope');

        $lastSupplyEvent = DB::table('regulated_imp_supply_events')->where('imp_shipment_id', $shipmentId)->orderByDesc('sequence')->first();
        $this->assertNotNull($lastSupplyEvent);
        $this->assertRawInsertRejected('regulated_imp_supply_events', $lastSupplyEvent->id, [
            'uuid' => (string) Str::uuid(), 'sequence' => $lastSupplyEvent->sequence + 2,
            'event_sha256' => hash('sha256', 'raw-supply-chain-gap'),
        ], 'invalid IMP supply event sequence');
        $this->assertRawInsertRejected('regulated_imp_reconciliations', $reconciliationId, [
            'uuid' => (string) Str::uuid(), 'snapshot_sha256' => hash('sha256', 'raw-approved-imp-reconciliation'),
        ], 'invalid IMP reconciliation insert state or scope');
        $this->assertRawInsertRejected('regulated_imp_reconciliations', $reconciliationId, [
            'uuid' => (string) Str::uuid(), 'study_site_id' => $otherSite->id,
            'status' => 'ready', 'approved_by' => null, 'approved_at' => null,
            'snapshot_sha256' => hash('sha256', 'raw-cross-site-reconciliation'),
        ], 'invalid IMP reconciliation insert state or scope');
        $this->assertRawInsertRejected('regulated_rtms_kits', $kit->id, [
            'uuid' => (string) Str::uuid(), 'kit_code' => 'RAW-DESTROYED-KIT',
            'supply_binding_sha256' => hash('sha256', 'raw-destroyed-kit'),
        ], 'invalid RTSM kit insert state or supply binding');
        $this->assertRawInsertRejected('regulated_rtms_randomizations', $allocation->id, [
            'uuid' => (string) Str::uuid(), 'randomization_number' => 'RAW-UNBLINDED',
        ], 'invalid RTSM allocation insert state or cross-scope reference');
        $this->assertRawInsertRejected('regulated_imp_accountability', $entries->last()->id, [
            'uuid' => (string) Str::uuid(), 'sequence' => $entries->last()->sequence + 2,
            'event_sha256' => hash('sha256', 'raw-accountability-chain-gap'),
        ], 'invalid IMP accountability sequence');
        $this->assertRawWriteRejected(fn () => DB::table('regulated_blind_break_requests')->insert([
            'uuid' => (string) Str::uuid(), 'randomization_id' => $allocation->id,
            'reason' => 'Raw terminal bypass', 'status' => 'approved', 'requested_by' => $maker->id,
            'approved_by' => $checker->id, 'approved_at' => now(), 'unblinded_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]), 'blind break requests must be inserted pending');

        $availableSlot = (array) DB::table('regulated_rtms_schedule_slots')->where('id', $slot->id)->first();
        unset($availableSlot['id']);
        $availableSlotId = DB::table('regulated_rtms_schedule_slots')->insertGetId(array_replace($availableSlot, [
            'uuid' => (string) Str::uuid(), 'sequence' => 2, 'allocation_code' => 'RAW-AVAILABLE',
            'row_sha256' => hash('sha256', 'raw-available-slot'), 'status' => 'available',
            'consumed_subject_id' => null, 'consumed_by' => null, 'consumed_at' => null,
        ]));
        $this->assertRawWriteRejected(fn () => DB::table('regulated_rtms_schedule_slots')->where('id', $availableSlotId)->update([
            'status' => 'consumed', 'consumed_subject_id' => $otherSubject->id,
            'consumed_by' => $maker->id, 'consumed_at' => now(),
        ]), 'slot consumption');

        try {
            DB::table('regulated_imp_accountability')->where('id', $entries->last()->id)->update(['event_sha256' => str_repeat('f', 64)]);
            $this->fail('Direct SQL must not mutate the IMP ledger.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    public function test_signed_pv_reconciliation_reporting_packages_and_scheduled_overdue_escalation(): void
    {
        [$tenant, $study, , , $grantor] = $this->domain();
        $owner = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'pv-owner@example.test');
        $approver = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'pv-approver@example.test');
        $this->profile($study, ['ctr_pv' => true, 'e2b_r3' => true]);
        foreach ([$owner, $approver] as $actor) {
            $this->grant($study, $actor, RegulatedAccessService::PV_CASE, $grantor);
        }
        $lines = [[
            'case_number' => 'PV-EXT-0001', 'case_version' => 2,
            'message_identifier' => 'MSG-EXT-0001', 'ack_code' => 'ACK',
        ]];
        $source = [
            'contract' => 'clinic-pv-reconciliation-source.v2', 'study_id' => $study->id,
            'period_from' => '2026-07-01', 'period_to' => '2026-07-12',
            'source_system' => 'PV-VENDOR', 'lines' => $lines,
        ];
        $context = [
            'contract' => 'clinic-pv-reconciliation-context.v2', 'study_id' => $study->id,
            'period_from' => '2026-07-01', 'period_to' => '2026-07-12',
            'source_system' => 'PV-VENDOR',
        ];
        $sourceHash = hash('sha256', CanonicalJson::encode($source));
        $contextHash = hash('sha256', CanonicalJson::encode($context));
        $runResponse = $this->actingAs($owner)->postJson("/regulated/studies/{$study->id}/pv-reconciliations-v2", [
            'period_from' => '2026-07-01', 'period_to' => '2026-07-12', 'source_system' => 'PV-VENDOR',
            'source_snapshot_sha256' => $sourceHash, 'signing_key_id' => 'test-statistician',
            'detached_signature' => $this->signature('clinic-pv-reconciliation.v2', $contextHash, $sourceHash),
            'default_owner_id' => $owner->id, 'default_due_at' => now()->addDay()->toIso8601String(),
            'lines' => $lines,
        ])->assertCreated()->assertJsonPath('status', 'open')->assertJsonPath('unresolved_count', 1)
            ->assertJsonMissingPath('source_snapshot')->assertJsonMissingPath('detached_signature');
        $run = PvReconciliationRun::query()->findOrFail($runResponse->json('id'));
        $item = PvReconciliationItem::query()->sole();
        $this->assertSame('missing_local_case', $item->discrepancy_type);
        $this->assertSame('MSG-EXT-0001', $item->external_message_identifier);
        $this->actingAs($approver)->postJson("/regulated/pv-reconciliation-runs/{$run->id}/approve")
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($approver)->postJson("/regulated/pv-reconciliation-items/{$item->id}/resolve", [
            'resolution_code' => 'not_applicable',
            'resolution_notes' => 'Only the assigned discrepancy owner may record the controlled resolution.',
        ])->assertForbidden();
        $this->actingAs($owner)->postJson("/regulated/pv-reconciliation-items/{$item->id}/resolve", [
            'resolution_code' => 'source_corrected',
            'resolution_notes' => 'Vendor confirmed that the external-only line was removed from the corrected source system extract.',
        ])->assertOk()->assertJsonPath('status', 'resolved')->assertJsonMissingPath('resolution_notes');
        $this->assertSame('ready', $run->fresh()->status);
        $this->actingAs($owner)->postJson("/regulated/pv-reconciliation-runs/{$run->id}/approve")
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($approver)->postJson("/regulated/pv-reconciliation-runs/{$run->id}/approve")
            ->assertOk()->assertJsonPath('status', 'approved');

        $packageResponse = $this->actingAs($owner)->postJson("/regulated/studies/{$study->id}/reporting-packages", [
            'package_type' => 'dsur', 'reporting_period_from' => '2026-07-01',
            'reporting_period_to' => '2026-07-12', 'data_cutoff_at' => now()->toIso8601String(),
        ])->assertCreated()->assertJsonPath('status', 'draft')
            ->assertJsonMissingPath('source_hashes')->assertJsonMissingPath('listing_snapshot');
        $package = RegulatedReportingPackage::query()->findOrFail($packageResponse->json('id'));
        $this->assertContains(
            $sourceHash,
            $package->source_hashes['pv_reconciliations'],
            json_encode($package->source_hashes, JSON_THROW_ON_ERROR),
        );
        $this->actingAs($owner)->postJson("/regulated/reporting-packages/{$package->id}/approve")
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($approver)->postJson("/regulated/reporting-packages/{$package->id}/approve")
            ->assertOk()->assertJsonPath('status', 'approved');

        $this->assertRawInsertRejected('regulated_pv_reconciliation_runs', $run->id, [
            'uuid' => (string) Str::uuid(), 'source_snapshot_sha256' => hash('sha256', 'raw-approved-pv-run'),
        ], 'invalid PV reconciliation run insert state');
        $this->assertRawInsertRejected('regulated_pv_reconciliation_items', $item->id, [
            'uuid' => (string) Str::uuid(), 'sequence' => 99,
            'source_line_sha256' => hash('sha256', 'raw-resolved-pv-item'),
        ], 'invalid PV reconciliation item insert state');
        $this->assertRawInsertRejected('regulated_reporting_packages', $package->id, [
            'uuid' => (string) Str::uuid(), 'package_type' => 'psur',
            'snapshot_sha256' => hash('sha256', 'raw-approved-reporting-package'),
        ], 'reporting packages must be inserted as unapproved drafts');
        $this->assertRawWriteRejected(fn () => DB::table('regulated_pv_reconciliations')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'period_from' => '2026-07-01', 'period_to' => '2026-07-12', 'external_source' => 'RAW-PV',
            'edc_case_count' => 0, 'external_case_count' => 0, 'discrepancies' => '{}',
            'status' => 'approved', 'evidence_sha256' => hash('sha256', 'raw-approved-pv-v1'),
            'performed_by' => $owner->id, 'approved_by' => $approver->id, 'approved_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]), 'PV reconciliation must be inserted unapproved and non-terminal');

        RegulatoryNotification::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'reference_number' => 'CTIS-OVERDUE-001', 'notification_type' => 'serious_breach',
            'summary' => 'Controlled overdue companion test.', 'clock_started_at' => now()->subDays(3),
            'deadline_at' => now()->subDay(), 'deadline_policy_version' => 'test-v1',
            'deadline_policy_snapshot' => ['automatic_submission' => false],
            'owner_id' => $owner->id, 'status' => 'open', 'created_by' => $owner->id,
        ]);
        $ctisCutoff = now('UTC');
        $this->travel(1)->minute();
        $this->artisan('clinic:regulated-operations-sweep')
            ->expectsOutputToContain('"ctis_notifications_overdue":1')
            ->assertFailed();
        $this->artisan('clinic:regulated-operations-sweep')
            ->expectsOutputToContain('"ctis_notifications_overdue":1')
            ->assertFailed();
        $this->assertSame(1, RegulatoryClockEvent::query()
            ->where('event_type', 'escalated')->where('escalation_level', 'critical')->count());

        $ctisPackageResponse = $this->actingAs($owner)->postJson("/regulated/studies/{$study->id}/reporting-packages", [
            'package_type' => 'ctis', 'reporting_period_from' => '2026-07-01',
            'reporting_period_to' => '2026-07-12', 'data_cutoff_at' => $ctisCutoff->toIso8601String(),
        ])->assertCreated()->assertJsonPath('status', 'draft');
        $ctisPackage = RegulatedReportingPackage::query()->findOrFail($ctisPackageResponse->json('id'));
        $ctisNotification = $ctisPackage->listing_snapshot['notifications'][0];
        $this->assertSame('open', $ctisNotification['status']);
        $this->assertSame([], $ctisNotification['clock_event_hashes']);
        $this->assertSame([], $ctisPackage->source_hashes['ctis_evidence']);
        $this->assertSame(1, $ctisPackage->counts_snapshot['open_or_prepared']);
        $this->assertSame(0, $ctisPackage->listing_snapshot['_snapshot_boundary']['clock_event_id']);

        try {
            DB::table('regulated_reporting_packages')->where('id', $package->id)->update(['snapshot_sha256' => str_repeat('a', 64)]);
            $this->fail('Direct SQL must not mutate an approved reporting package.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    public function test_rtms_design_fails_closed_without_the_required_active_study_build(): void
    {
        config()->set('clinic.release.require_active_study_build', true);
        [$tenant, $study, , , $grantor] = $this->domain();
        $actor = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'build-gate@example.test');
        $this->profile($study, ['rtms' => true]);
        $this->grant($study, $actor, RegulatedAccessService::RTSM_UNBLINDED, $grantor);

        $this->actingAs($actor)->postJson("/regulated/studies/{$study->id}/rtms-designs", [
            'description' => 'This design must remain blocked until a study build is active.',
            'strata_codes' => ['ALL'],
        ])->assertUnprocessable()->assertJsonValidationErrors('study_build');
    }

    #[Group('postgres')]
    public function test_postgres_rejects_direct_mutation_of_profile_b_wave_two_evidence(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL integrity test.');
        }
        [$tenant, $study, , , $grantor] = $this->domain();
        $actor = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'pg-imp@example.test');
        $this->profile($study, ['rtms' => true, 'imp_accountability' => true]);
        $this->grant($study, $actor, RegulatedAccessService::IMP_SUPPLY, $grantor);
        $product = $this->actingAs($actor)->postJson("/regulated/studies/{$study->id}/imp-products", [
            'product_code' => 'PG-IMP', 'blinded_name' => 'PG blinded product', 'treatment_arm' => 'PG treatment',
        ])->assertCreated();

        $this->expectException(QueryException::class);
        DB::table('regulated_imp_products')->where('id', $product->json('id'))->update(['product_code' => 'MUTATED']);
    }

    /** @return array{Tenant,Study,StudySite,Subject,User} */
    private function domain(): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Profile B Operations Sponsor',
            'slug' => 'profile-b-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $grantor = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'Grant approver',
            'email' => Str::lower(Str::random(8)).'@grantor.test', 'password' => Hash::make('Password!2026'),
            'tenant_role' => TenantRole::TenantAdmin, 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'code' => 'PB-'.Str::upper(Str::random(5)), 'protocol_number' => 'PB-'.Str::upper(Str::random(8)),
            'title' => 'Profile B operations', 'sponsor_name' => 'Profile B Operations Sponsor',
            'protocol_version' => 1, 'status' => 'active', 'released_at' => now()->subMonth(), 'created_by' => $grantor->id,
        ]);
        StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $grantor->id, 'study_site_id' => null,
            'role' => StudyRole::SponsorAdmin, 'is_active' => true,
            'training_confirmed_at' => now(), 'training_expires_at' => now()->addYear(),
            'last_access_reviewed_at' => now(), 'access_review_due_at' => now()->addMonths(6),
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'PL01',
            'name' => 'Site PL01', 'country_code' => 'PL', 'status' => 'active',
            'timezone' => 'Europe/Warsaw', 'activated_at' => now()->subMonth(),
        ]);
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'PL01-001', 'status' => 'active', 'screened_at' => now()->subWeek(),
            'enrolled_at' => now()->subDays(5), 'attributes' => ['consent_language' => 'pl'], 'created_by' => $grantor->id,
        ]);

        return [$tenant, $study, $site, $subject, $grantor];
    }

    private function member(Tenant $tenant, Study $study, StudyRole $role, string $email, ?StudySite $site = null): User
    {
        $user = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $email,
            'email' => $email, 'password' => Hash::make('Password!2026'),
            'tenant_role' => TenantRole::Member, 'status' => 'active', 'email_verified_at' => now(),
        ]);
        StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $user->id, 'study_site_id' => $site?->id,
            'role' => $role, 'is_active' => true, 'training_confirmed_at' => now()->subDay(),
            'training_expires_at' => now()->addYear(), 'last_access_reviewed_at' => now()->subDay(),
            'access_review_due_at' => now()->addMonths(6),
        ]);

        return $user;
    }

    private function profile(Study $study, array $features): RegulatedStudyProfile
    {
        if (($features['rtms'] ?? false) || ($features['imp_accountability'] ?? false)) {
            $features['ctr_pv'] = true;
        }
        [$configurer, $approver] = $this->trustManagers($study);
        $profile = app(RegulatedProfileService::class)->configure($study, $configurer, 'B', array_merge([
            'ctr_pv' => false, 'e2b_r3' => false, 'rtms' => false,
            'imp_accountability' => false, 'mdr' => false, 'ivdr' => false,
        ], $features));

        return app(RegulatedProfileService::class)->activate($profile, $approver);
    }

    private function grant(Study $study, User $user, string $scope, User $grantor, ?StudySite $site = null): RegulatedAccessGrant
    {
        [$requester, $approver] = $this->trustManagers($study, [$user->id]);
        $grant = app(RegulatedProfileService::class)->requestGrant($study, $user, $requester, [
            'study_site_id' => $site?->id, 'scope' => $scope,
            'training_evidence_reference' => 'test-lms:'.$user->id.':'.$scope,
            'expires_at' => now()->addYear(),
        ]);

        return app(RegulatedProfileService::class)->approveGrant($grant, $approver, 'Password!2026');
    }

    /** @return array{User,User} */
    private function trustManagers(Study $study, array $excludedUserIds = []): array
    {
        $managers = StudyMembership::query()->with('user')->where('study_id', $study->id)
            ->whereNull('study_site_id')->where('is_active', true)
            ->whereIn('role', [StudyRole::SponsorAdmin, StudyRole::DataManager])
            ->when($excludedUserIds !== [], fn ($query) => $query->whereNotIn('user_id', $excludedUserIds))
            ->get()->pluck('user');
        while ($managers->count() < 2) {
            $managers->push($this->member(
                Tenant::query()->findOrFail($study->tenant_id),
                $study,
                StudyRole::DataManager,
                'trust-manager-'.Str::random(8).'@example.test',
            ));
        }

        return [$managers->values()[0], $managers->values()[1]];
    }

    private function consentAndEligibility(Subject $subject, User $actor): void
    {
        SubjectConsent::query()->create([
            'uuid' => (string) Str::uuid(), 'subject_id' => $subject->id,
            'consent_type' => 'main_icf', 'document_version' => '1.0',
            'document_sha256' => str_repeat('c', 64), 'status' => 'given', 'method' => 'paper',
            'decision_at' => now()->subDays(5), 'effective_at' => now()->subDays(5), 'recorded_by' => $actor->id,
        ]);
        EligibilityAssessment::query()->create([
            'uuid' => (string) Str::uuid(), 'subject_id' => $subject->id,
            'criteria_version' => '1.0', 'eligible' => true,
            'responses' => ['all_inclusion' => true, 'any_exclusion' => false],
            'attestation' => 'All eligibility criteria were independently verified.',
            'assessed_by' => $actor->id, 'assessed_at' => now()->subHour(),
        ]);
    }

    private function signature(string $purpose, string $contextHash, string $sourceHash): string
    {
        $message = app(EvidenceSignatureVerifier::class)->message($purpose, $contextHash, $sourceHash);

        return base64_encode(sodium_crypto_sign_detached($message, $this->signingSecret));
    }

    private function assertRawInsertRejected(string $table, int $sourceId, array $overrides, string $message): void
    {
        $row = (array) DB::table($table)->where('id', $sourceId)->first();
        unset($row['id']);
        $this->assertRawWriteRejected(
            fn () => DB::table($table)->insert(array_replace($row, $overrides)),
            $message,
        );
    }

    private function assertRawWriteRejected(callable $write, string $message): void
    {
        try {
            DB::transaction(function () use ($write): void {
                $write();
            });
            $this->fail('Expected a database insert/update gate to reject the raw write.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }
}
