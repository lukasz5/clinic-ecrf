<?php

namespace App\Services\Regulated;

use App\Models\E2bOutbox;
use App\Models\E2bReceipt;
use App\Models\E2bTransmission;
use App\Models\RegulatedSafetyCase;
use App\Models\RegulatedSafetyFollowup;
use App\Models\SusarSnapshot;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Local outbound draft and evidence ledger only. This is deliberately not an
 * official ICH XSD/business-rule validator and it does not connect to an EMA,
 * CTIS or pharmacovigilance gateway. A qualified adapter remains mandatory.
 */
class E2bTransmissionService
{
    public function __construct(
        private readonly RegulatedAccessService $access,
        private readonly AuditTrailService $audit,
        private readonly E2bR3DocumentBuilder $documentBuilder,
        private readonly E2bAcknowledgementParser $ackParser,
        private readonly E2bOutboxService $outbox,
        private readonly ProfileBLegacyWorkflowGuard $legacyWorkflows,
    ) {}

    public function draft(RegulatedSafetyCase $case, ?RegulatedSafetyFollowup $followup, User $actor, string $receiver): E2bTransmission
    {
        $case->loadMissing('study.tenant', 'event.subject.site');
        $this->access->assertScope($actor, $case->study, 'e2b_r3', RegulatedAccessService::PV_TRANSMIT);
        $this->legacyWorkflows->assertWriteAllowed($case->study, 'canonical safety v2 -> zatwierdzony snapshot SUSAR -> E2B');
        if ($case->initial_finalized_at === null || ($followup && $followup->safety_case_id !== $case->id)) {
            throw ValidationException::withMessages(['case' => 'E2B wymaga sfinalizowanej, zgodnej wersji safety case.']);
        }
        $messageId = 'E2B-'.$case->study_id.'-'.$case->case_number.'-'.Str::upper(Str::random(12));
        $xml = $this->buildXml($case, $followup, $messageId, $receiver);
        $this->assertStructurallyValid($xml, $messageId, $receiver);

        return DB::transaction(function () use ($case, $followup, $actor, $receiver, $messageId, $xml): E2bTransmission {
            $transmission = E2bTransmission::query()->create([
                'uuid' => (string) Str::uuid(), 'study_id' => $case->study_id,
                'safety_case_id' => $case->id, 'safety_followup_id' => $followup?->id,
                'message_identifier' => $messageId, 'report_type' => $followup ? 'follow_up' : 'initial',
                'receiver_identifier' => $receiver, 'payload_xml' => $xml,
                'payload_sha256' => hash('sha256', $xml), 'status' => 'draft', 'created_by' => $actor->id,
            ]);
            $this->audit->record($case->study->tenant, $case->study, $actor, 'e2b.draft_created', $transmission, [
                'message_identifier' => $messageId, 'report_type' => $transmission->report_type,
                'receiver' => $receiver, 'payload_sha256' => $transmission->payload_sha256,
            ], 'E2B(R3) outbound draft; no external transmission');

            return $transmission;
        });
    }

    public function approve(E2bTransmission $transmission, User $actor): E2bTransmission
    {
        $transmission->loadMissing('safetyCase.study.tenant');
        $this->access->assertScope($actor, $transmission->safetyCase->study, 'e2b_r3', RegulatedAccessService::PV_TRANSMIT);
        $this->assertCanonicalSource($transmission);

        return DB::transaction(function () use ($transmission, $actor): E2bTransmission {
            $locked = E2bTransmission::query()->lockForUpdate()->findOrFail($transmission->id);
            $locked->loadMissing('safetyCase.study.tenant');
            $this->assertCanonicalSource($locked);
            if ($locked->created_by === $actor->id) {
                throw ValidationException::withMessages(['approval' => 'E2B wymaga niezależnego zatwierdzenia.']);
            }
            $this->assertStatus($locked, ['draft']);
            if (! hash_equals($locked->payload_sha256, hash('sha256', $locked->payload_xml))) {
                throw ValidationException::withMessages(['payload' => 'Integralność zaszyfrowanego payloadu E2B jest nieprawidłowa.']);
            }
            $this->assertStructurallyValid($locked->payload_xml, $locked->message_identifier, $locked->receiver_identifier);
            $locked->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()]);
            $this->audit->record($locked->safetyCase->study->tenant, $locked->safetyCase->study, $actor, 'e2b.approved', $locked, [
                'message_identifier' => $locked->message_identifier, 'payload_sha256' => $locked->payload_sha256,
            ], 'Independent outbound payload approval');

            return $locked->fresh();
        }, 3);
    }

    public function draftFromSusar(SusarSnapshot $snapshot, User $actor, string $receiver): E2bTransmission
    {
        $snapshot->loadMissing('caseVersion.safetyCase.study.tenant');
        $caseVersion = $snapshot->caseVersion;
        $case = $caseVersion->safetyCase;
        $this->access->assertScope($actor, $case->study, 'e2b_r3', RegulatedAccessService::PV_TRANSMIT);
        if ($snapshot->decision !== 'susar') {
            throw ValidationException::withMessages(['snapshot' => 'Tylko zatwierdzony snapshot SUSAR może utworzyć outbound E2B.']);
        }
        $payload = $snapshot->snapshot_payload;
        if (! is_array($payload)
            || ! hash_equals($snapshot->payload_sha256, hash('sha256', CanonicalJson::encode($payload)))) {
            throw ValidationException::withMessages(['snapshot' => 'Integralność snapshotu SUSAR jest nieprawidłowa.']);
        }
        $reportType = match ($caseVersion->version_type) {
            'initial' => 'initial',
            'nullification' => 'nullification',
            'correction' => 'correction',
            default => 'follow_up',
        };
        $existing = E2bTransmission::query()
            ->where('susar_snapshot_id', $snapshot->id)
            ->where('receiver_identifier', $receiver)
            ->where('report_type', $reportType)
            ->first();
        if ($existing) {
            return $existing;
        }
        $messageId = implode('-', [
            'E2B', $case->study_id, preg_replace('/[^A-Za-z0-9]/', '', $case->case_number),
            'V'.$caseVersion->version, strtoupper(substr(hash('sha256', $snapshot->uuid.'|'.$receiver.'|'.$reportType), 0, 16)),
        ]);
        $xml = $this->documentBuilder->build($payload, $messageId, $receiver);
        $this->assertStructurallyValid($xml, $messageId, $receiver);

        return DB::transaction(function () use ($snapshot, $caseVersion, $case, $actor, $receiver, $reportType, $messageId, $xml): E2bTransmission {
            $locked = SusarSnapshot::query()->lockForUpdate()->findOrFail($snapshot->id);
            $existing = E2bTransmission::query()
                ->where('susar_snapshot_id', $locked->id)
                ->where('receiver_identifier', $receiver)
                ->where('report_type', $reportType)
                ->first();
            if ($existing) {
                return $existing;
            }
            $transmission = E2bTransmission::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $case->study_id,
                'safety_case_id' => $case->id,
                'safety_followup_id' => $caseVersion->source_followup_id,
                'safety_case_version_id' => $caseVersion->id,
                'susar_snapshot_id' => $locked->id,
                'message_identifier' => $messageId,
                'report_type' => $reportType,
                'receiver_identifier' => $receiver,
                'payload_xml' => $xml,
                'payload_sha256' => hash('sha256', $xml),
                'source_snapshot_sha256' => $locked->payload_sha256,
                'validation_status' => 'local_structural_only',
                'validator_profile' => E2bR3DocumentBuilder::PROFILE,
                'validator_version' => '1',
                'validation_report' => [
                    'xml_well_formed' => true,
                    'local_profile' => E2bR3DocumentBuilder::PROFILE,
                    'official_ich_xsd_validated' => false,
                    'eu_business_rules_validated' => false,
                    'eudravigilance_gateway_qualified' => false,
                ],
                'status' => 'draft',
                'created_by' => $actor->id,
            ]);
            $this->audit->record($case->study->tenant, $case->study, $actor, 'e2b.susar_draft_created', $transmission, [
                'message_identifier' => $messageId,
                'report_type' => $reportType,
                'receiver' => $receiver,
                'payload_sha256' => $transmission->payload_sha256,
                'source_snapshot_sha256' => $transmission->source_snapshot_sha256,
                'validation_status' => $transmission->validation_status,
                'official_gateway_submission' => false,
            ], 'Deterministic E2B(R3) local draft from an immutable SUSAR snapshot');

            return $transmission;
        }, 3);
    }

    public function queue(E2bTransmission $transmission, User $actor): E2bTransmission
    {
        $transmission->loadMissing('safetyCase.study.tenant');
        $this->access->assertScope($actor, $transmission->safetyCase->study, 'e2b_r3', RegulatedAccessService::PV_TRANSMIT);
        $this->assertCanonicalSource($transmission);

        return DB::transaction(function () use ($transmission, $actor): E2bTransmission {
            $locked = E2bTransmission::query()->lockForUpdate()->findOrFail($transmission->id);
            $locked->loadMissing('safetyCase.study.tenant');
            $this->assertCanonicalSource($locked);
            $this->assertStatus($locked, ['approved', 'failed', 'nack']);
            $locked->update([
                'status' => 'queued', 'queued_by' => $actor->id, 'queued_at' => now(),
                'next_attempt_at' => null, 'last_error' => null,
            ]);
            $outbox = $this->outbox->enqueue($locked);
            $this->audit->record($locked->safetyCase->study->tenant, $locked->safetyCase->study, $actor, 'e2b.queued', $locked, [
                'message_identifier' => $locked->message_identifier, 'attempt' => $locked->attempts + 1,
                'outbox_uuid' => $outbox->uuid, 'idempotency_key' => $outbox->idempotency_key,
            ], 'Human-authorized queueing; qualified transport adapter must execute separately');

            return $locked->fresh();
        }, 3);
    }

    /** @param array{adapter_identifier:string,nonce:string,signed_at:CarbonImmutable,request_body_sha256:string,signature_sha256:string,body:string} $verifiedReceipt */
    /** @param array{adapter_identifier:string,nonce:string,signed_at:CarbonImmutable,request_body_sha256:string,signature_sha256:string,body:string} $verifiedReceipt */
    public function recordClaimTransportResult(
        E2bOutbox $outbox,
        array $verifiedReceipt,
        string $claimToken,
        bool $acceptedByGateway,
        ?string $error = null,
    ): E2bTransmission {
        return DB::transaction(function () use ($outbox, $verifiedReceipt, $claimToken, $acceptedByGateway, $error): E2bTransmission {
            $lockedOutbox = E2bOutbox::query()->lockForUpdate()->findOrFail($outbox->id);
            $this->outbox->assertClaim($lockedOutbox, $verifiedReceipt['adapter_identifier'], $claimToken);
            $locked = E2bTransmission::query()->lockForUpdate()->findOrFail($lockedOutbox->transmission_id);
            $locked->loadMissing('safetyCase.study.tenant');
            $this->assertCanonicalSource($locked);
            $this->assertStatus($locked, ['queued']);
            $receipt = $this->recordAdapterReceipt($locked, 'transport_result', $verifiedReceipt, [
                'outbox_uuid' => $lockedOutbox->uuid,
                'idempotency_key' => $lockedOutbox->idempotency_key,
                'attempt' => $lockedOutbox->attempts,
                'accepted_by_gateway' => $acceptedByGateway,
                'error' => $error,
            ]);
            $attempts = $locked->attempts + 1;
            if ($acceptedByGateway) {
                $lockedOutbox->update([
                    'status' => 'delivered',
                    'delivered_at' => now('UTC'),
                    'last_error' => null,
                ]);
                $locked->update([
                    'status' => 'awaiting_ack',
                    'attempts' => $attempts,
                    'last_error' => null,
                    'next_attempt_at' => null,
                ]);
            } elseif ($lockedOutbox->attempts >= $lockedOutbox->max_attempts) {
                $lockedOutbox->update([
                    'status' => 'dead_letter',
                    'last_error' => $error ?: 'Transport rejected without details',
                    'dead_lettered_at' => now('UTC'),
                ]);
                $locked->update([
                    'status' => 'failed',
                    'attempts' => $attempts,
                    'last_error' => $error ?: 'Transport rejected without details',
                    'next_attempt_at' => null,
                ]);
            } else {
                $retryAt = $this->outbox->retryAt($lockedOutbox);
                $lockedOutbox->update([
                    'status' => 'pending',
                    'available_at' => $retryAt,
                    'claimed_at' => null,
                    'lease_expires_at' => null,
                    'claim_token_sha256' => null,
                    'claimed_by_adapter' => null,
                    'last_error' => $error ?: 'Transport rejected without details',
                ]);
                $locked->update([
                    'status' => 'queued',
                    'attempts' => $attempts,
                    'last_error' => $error ?: 'Transport rejected without details',
                    'next_attempt_at' => $retryAt,
                ]);
            }
            $this->audit->record($locked->safetyCase->study->tenant, $locked->safetyCase->study, null, 'e2b.claim_transport_result_recorded', $receipt, [
                'message_identifier' => $locked->message_identifier,
                'outbox_uuid' => $lockedOutbox->uuid,
                'outbox_status' => $lockedOutbox->status,
                'transmission_status' => $locked->status,
                'attempts' => $lockedOutbox->attempts,
                'receipt_sha256' => $receipt->receipt_sha256,
            ], 'Authenticated adapter result for a leased transactional outbox item');

            return $locked->fresh();
        }, 3);
    }

    /** @param array{adapter_identifier:string,nonce:string,signed_at:CarbonImmutable,request_body_sha256:string,signature_sha256:string,body:string} $verifiedReceipt */
    public function acknowledge(E2bTransmission $transmission, array $verifiedReceipt, string $code, ?string $message, array $metadata = []): E2bTransmission
    {
        return DB::transaction(function () use ($transmission, $verifiedReceipt, $code, $message, $metadata): E2bTransmission {
            $locked = E2bTransmission::query()->lockForUpdate()->findOrFail($transmission->id);
            $locked->loadMissing('safetyCase.study.tenant');
            $this->assertCanonicalSource($locked);
            $this->assertStatus($locked, ['awaiting_ack']);
            $status = $code === 'ACK' ? 'ack' : 'nack';
            $receipt = $this->recordAdapterReceipt($locked, 'acknowledgement', $verifiedReceipt, [
                'code' => $code,
                'message' => $message,
                'metadata' => $metadata,
            ]);
            $locked->update([
                'status' => $status, 'ack_code' => $code, 'ack_message' => $message,
                'acknowledged_at' => now(), 'next_attempt_at' => $status === 'nack' ? now()->addMinutes(15) : null,
            ]);
            $this->audit->record($locked->safetyCase->study->tenant, $locked->safetyCase->study, null, 'e2b.ack_recorded', $receipt, [
                'message_identifier' => $locked->message_identifier, 'ack_code' => $code, 'status' => $status,
                'adapter_identifier' => $receipt->adapter_identifier, 'receipt_sha256' => $receipt->receipt_sha256,
            ], 'HMAC-authenticated immutable ACK/NACK receipt; NACK retry remains manual');

            return $locked->fresh();
        }, 3);
    }

    /** @param array{adapter_identifier:string,nonce:string,signed_at:CarbonImmutable,request_body_sha256:string,signature_sha256:string,body:string} $verifiedReceipt */
    public function acknowledgeXml(E2bTransmission $transmission, array $verifiedReceipt, string $ackXml): E2bTransmission
    {
        $parsed = $this->ackParser->parse($ackXml);
        if (! hash_equals($transmission->message_identifier, $parsed['message_identifier'])) {
            throw ValidationException::withMessages(['ack_xml' => 'ACK wskazuje inną wiadomość E2B.']);
        }

        return $this->acknowledge($transmission, $verifiedReceipt, $parsed['code'], $parsed['message'], [
            'type_code' => $parsed['type_code'],
            'message_identifier' => $parsed['message_identifier'],
            'errors' => $parsed['errors'],
            'raw_ack_sha256' => $parsed['raw_sha256'],
        ]);
    }

    /**
     * @param  array{adapter_identifier:string,nonce:string,signed_at:CarbonImmutable,request_body_sha256:string,signature_sha256:string,body:string}  $verified
     */
    private function recordAdapterReceipt(E2bTransmission $transmission, string $type, array $verified, array $payload): E2bReceipt
    {
        if (E2bReceipt::query()->where('nonce', $verified['nonce'])->exists()) {
            throw ValidationException::withMessages(['nonce' => 'Receipt adaptera E2B został już zarejestrowany.']);
        }
        $sequence = ((int) E2bReceipt::query()
            ->where('transmission_id', $transmission->id)
            ->where('receipt_type', $type)
            ->max('sequence')) + 1;
        $receivedAt = CarbonImmutable::now('UTC');
        $document = [
            'transmission_id' => $transmission->id,
            'receipt_type' => $type,
            'sequence' => $sequence,
            'adapter_identifier' => $verified['adapter_identifier'],
            'nonce' => $verified['nonce'],
            'signed_at' => $verified['signed_at']->toIso8601String(),
            'request_body_sha256' => $verified['request_body_sha256'],
            'signature_sha256' => $verified['signature_sha256'],
            'payload' => $payload,
            'received_at' => $receivedAt->toIso8601String(),
        ];

        return E2bReceipt::query()->create([
            'uuid' => (string) Str::uuid(),
            'transmission_id' => $transmission->id,
            'receipt_type' => $type,
            'sequence' => $sequence,
            'adapter_identifier' => $verified['adapter_identifier'],
            'nonce' => $verified['nonce'],
            'signed_at' => $verified['signed_at'],
            'request_body_sha256' => $verified['request_body_sha256'],
            'signature_sha256' => $verified['signature_sha256'],
            'receipt_payload' => $payload,
            'receipt_sha256' => hash('sha256', CanonicalJson::encode($document)),
            'received_at' => $receivedAt,
        ]);
    }

    private function assertStatus(E2bTransmission $transmission, array $allowed): void
    {
        if (! in_array($transmission->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => 'Niedozwolona zmiana stanu E2B z '.$transmission->status.'.']);
        }
    }

    private function assertCanonicalSource(E2bTransmission $transmission): void
    {
        if ($transmission->safety_case_version_id === null
            || $transmission->susar_snapshot_id === null
            || $transmission->source_snapshot_sha256 === null) {
            throw ValidationException::withMessages([
                'legacy_workflow' => 'E2B wymaga canonical safety v2 oraz zatwierdzonego snapshotu SUSAR.',
            ]);
        }
    }

    private function buildXml(RegulatedSafetyCase $case, ?RegulatedSafetyFollowup $followup, string $messageId, string $receiver): string
    {
        $value = fn (?string $text): string => htmlspecialchars((string) $text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $initial = $case->initial_snapshot;
        if (! is_array($initial)
            || ! hash_equals($case->payload_sha256, hash('sha256', CanonicalJson::encode($initial)))) {
            throw ValidationException::withMessages(['case' => 'Integralność niezmiennego initial safety case jest nieprawidłowa.']);
        }
        $reportVersion = $followup?->sequence ?? 0;
        $awareness = CarbonImmutable::parse((string) ($initial['sponsor_awareness_at'] ?? ''))->utc();

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<MCCI_IN200100UV01 xmlns="urn:hl7-org:v3">'
            .'<id extension="'.$value($messageId).'"/>'
            .'<receiver><device><id extension="'.$value($receiver).'"/></device></receiver>'
            .'<sender><device><id extension="clinic.strefaankiet.pl"/></device></sender>'
            .'<controlActProcess><subject><investigationEvent>'
            .'<id extension="'.$value($initial['case_number'] ?? null).'"/>'
            .'<code code="'.$value($initial['classification'] ?? null).'"/>'
            .'<statusCode code="active"/>'
            .'<effectiveTime value="'.$awareness->format('YmdHis').'"/>'
            .'<subjectOf2><observationEvent><code code="SUBJECT_KEY"/><value value="'.$value($initial['subject_key'] ?? null).'"/></observationEvent></subjectOf2>'
            .'<subjectOf2><observationEvent><code code="REPORT_VERSION"/><value value="'.$reportVersion.'"/></observationEvent></subjectOf2>'
            .'<subjectOf2><observationEvent><code code="CAUSALITY"/><value value="'.$value($followup?->causality ?? ($initial['causality'] ?? null)).'"/></observationEvent></subjectOf2>'
            .'<subjectOf2><observationEvent><code code="EXPECTEDNESS"/><value value="'.$value($followup?->expectedness ?? ($initial['expectedness'] ?? null)).'"/></observationEvent></subjectOf2>'
            .'<subjectOf2><observationEvent><code code="OUTCOME"/><value value="'.$value($followup?->outcome ?? ($initial['outcome'] ?? null)).'"/></observationEvent></subjectOf2>'
            .'</investigationEvent></subject></controlActProcess></MCCI_IN200100UV01>';
    }

    private function assertStructurallyValid(string $xml, string $messageId, string $receiver): void
    {
        if (strlen($xml) > 5_242_880 || str_contains(strtoupper($xml), '<!DOCTYPE') || str_contains(strtoupper($xml), '<!ENTITY')) {
            throw ValidationException::withMessages(['payload_xml' => 'Payload nie spełnia lokalnego, podstawowego kontraktu strukturalnego E2B(R3).']);
        }
        $document = new DOMDocument;
        $document->resolveExternals = false;
        $document->substituteEntities = false;
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (! $loaded || $document->documentElement?->localName !== 'MCCI_IN200100UV01') {
            throw ValidationException::withMessages(['payload_xml' => 'Payload nie jest poprawnym lokalnym dokumentem E2B(R3).']);
        }
        $xpath = new DOMXPath($document);
        $messageNode = $xpath->query('/*[local-name()="MCCI_IN200100UV01"]/*[local-name()="id"]')->item(0);
        $receiverNode = $xpath->query('/*[local-name()="MCCI_IN200100UV01"]/*[local-name()="receiver"]//*[local-name()="id"]')->item(0);
        if (! hash_equals($messageId, (string) $messageNode?->attributes?->getNamedItem('extension')?->nodeValue)
            || ! hash_equals($receiver, (string) $receiverNode?->attributes?->getNamedItem('extension')?->nodeValue)) {
            throw ValidationException::withMessages(['payload_xml' => 'Payload E2B nie zgadza się z identyfikatorem wiadomości lub odbiorcy.']);
        }
    }
}
