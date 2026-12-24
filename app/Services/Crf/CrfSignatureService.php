<?php

namespace App\Services\Crf;

use App\Enums\FormStatus;
use App\Models\CrfFormInstance;
use App\Models\CrfSignature;
use App\Models\StudyMembership;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\ActiveConsentGate;
use App\Services\Clinical\ActiveStudyBuildGate;
use App\Services\Clinical\SoftFreezeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CrfSignatureService
{
    public function __construct(
        private readonly AuditTrailService $audit,
        private readonly SoftFreezeService $softFreezes,
        private readonly ActiveStudyBuildGate $studyBuilds,
        private readonly ActiveConsentGate $consents,
    ) {}

    public function sign(CrfFormInstance $instance, User $signer, string $password, string $meaning, Request $request): CrfSignature
    {
        if (! Hash::check($password, $signer->password)) {
            $instance->loadMissing('visit.subject.study.tenant');
            $this->audit->record(
                $instance->visit->subject->study->tenant,
                $instance->visit->subject->study,
                $signer,
                'crf.signature_failed',
                $instance,
                ['meaning' => $meaning, 'reason_code' => 'reauthentication_failed'],
                'Electronic signature re-authentication failed',
                $request,
            );
            throw ValidationException::withMessages(['password' => 'Ponowne uwierzytelnienie nie powiodło się.']);
        }
        if (! in_array($meaning, ['investigator_approval', 'data_management_approval'], true)) {
            throw ValidationException::withMessages(['meaning' => 'Nieobsługiwane znaczenie podpisu.']);
        }

        return DB::transaction(function () use ($instance, $signer, $password, $meaning, $request): CrfSignature {
            $lockedSigner = User::query()->whereKey($signer->id)->lockForUpdate()->firstOrFail();
            if ($lockedSigner->status !== 'active'
                || ! $lockedSigner->tenant()->where('status', 'active')->exists()
                || ! Hash::check($password, $lockedSigner->password)) {
                throw ValidationException::withMessages(['password' => 'Ponowne uwierzytelnienie nie powiodło się.']);
            }

            $locked = CrfFormInstance::query()->whereKey($instance->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('form', 'visit.subject.study.tenant');
            $this->softFreezes->assertInstanceWritable($locked);
            $build = $this->studyBuilds->assertInstance($locked);
            if ($build !== null) {
                $this->consents->assertActive(
                    $locked->visit->subject,
                    'main_icf',
                    $locked->visit->subject->consentLanguage(),
                );
            }
            $allowedRoles = $meaning === 'investigator_approval'
                ? ['investigator']
                : ['sponsor_admin', 'data_manager'];
            $delegation = StudyMembership::query()
                ->where('study_id', $locked->visit->subject->study_id)
                ->where('user_id', $lockedSigner->id)
                ->where('is_active', true)
                ->whereNotNull('training_confirmed_at')
                ->where(fn ($query) => $query
                    ->whereNull('training_expires_at')
                    ->orWhere('training_expires_at', '>', now()))
                ->whereIn('role', $allowedRoles)
                ->where(fn ($query) => $query->whereNull('study_site_id')->orWhere('study_site_id', $locked->visit->subject->study_site_id))
                ->lockForUpdate()
                ->first();
            if (! $delegation || ! $delegation->hasCurrentAccessReview()) {
                throw ValidationException::withMessages(['signature' => 'Ten podpis wymaga aktywnej roli z aktualnym szkoleniem.']);
            }
            if (! $locked->data_sha256 || $locked->queries()->whereIn('status', ['open', 'answered'])->exists()) {
                throw ValidationException::withMessages(['status' => 'Podpisać można tylko formularz z zapisanymi danymi i bez nierozstrzygniętych zapytań.']);
            }
            if ($meaning === 'investigator_approval' && $locked->status !== FormStatus::Completed) {
                throw ValidationException::withMessages(['status' => 'Podpis badacza wymaga ukończonego formularza.']);
            }
            if ($meaning === 'data_management_approval'
                && ($locked->status !== FormStatus::Signed
                    || ! $locked->signatures()
                        ->where('generation', $locked->signature_generation)
                        ->where('meaning', 'investigator_approval')
                        ->exists())) {
                throw ValidationException::withMessages(['status' => 'Zatwierdzenie menedżera danych wymaga wcześniejszego podpisu badacza.']);
            }
            if ($locked->signatures()
                ->where('generation', $locked->signature_generation)
                ->where('meaning', $meaning)
                ->exists()) {
                throw ValidationException::withMessages(['signature' => 'Ten wymagany podpis został już złożony.']);
            }
            if ($locked->signatures()
                ->where('generation', $locked->signature_generation)
                ->where('signer_id', $lockedSigner->id)
                ->where('meaning', '!=', $meaning)
                ->exists()) {
                throw ValidationException::withMessages([
                    'signature' => 'Ta sama osoba nie może złożyć obu podpisów pod formularzem.',
                ]);
            }

            $statement = match ($meaning) {
                'investigator_approval' => 'Potwierdzam, że dane są kompletne i zgodne z moją najlepszą wiedzą.',
                default => 'Potwierdzam zatwierdzenie danych do dalszego procesu zarządzania danymi.',
            };
            $attestationCode = $meaning === 'investigator_approval'
                ? 'investigator_complete_and_accurate'
                : 'data_management_release_approval';
            $reason = trim($request->string('reason')->toString()) ?: match ($meaning) {
                'investigator_approval' => 'Investigator review and approval of completed CRF',
                default => 'Independent Data Management approval',
            };
            $authenticatedAt = now();
            $signedAt = now();
            $delegation->loadMissing('site');
            $recordSnapshot = [
                'contract' => 'clinic-crf-signature-record.v2',
                'instance_uuid' => $locked->uuid,
                'instance_revision' => $locked->revision,
                'signature_generation' => $locked->signature_generation,
                'data_sha256' => $locked->data_sha256,
                'form_schema_sha256' => $locked->form->schema_sha256,
                'study_build_uuid' => $build?->uuid,
                'study_build_manifest_sha256' => $build?->manifest_sha256,
            ];
            $signedRecordSha256 = hash('sha256', CanonicalJson::encode($recordSnapshot));
            $signatureVersion = $build ? 2 : 1;
            $signatureEvidence = [
                ...$recordSnapshot,
                'signer_uuid' => $lockedSigner->uuid,
                'signer_name' => $lockedSigner->name,
                'signer_role' => $delegation->role->value,
                'signer_site_uuid' => $delegation->site?->uuid,
                'meaning' => $meaning,
                'statement' => $statement,
                'attestation_code' => $attestationCode,
                'authentication_method' => 'password_reauthentication',
                'authenticated_at' => $authenticatedAt->utc()->toIso8601String(),
                'signed_at' => $signedAt->utc()->toIso8601String(),
                'reason' => $reason,
                'signed_record_sha256' => $signedRecordSha256,
            ];
            $signature = CrfSignature::query()->create([
                'uuid' => (string) Str::uuid(),
                'signature_version' => $signatureVersion,
                'crf_form_instance_id' => $locked->id,
                'study_id' => $build ? $locked->study_id : null,
                'study_build_release_id' => $build?->id,
                'study_site_id' => $build ? $locked->visit->subject->study_site_id : null,
                'generation' => $locked->signature_generation,
                'signer_id' => $lockedSigner->id,
                'signer_uuid_snapshot' => $build ? $lockedSigner->uuid : null,
                'signer_name_snapshot' => $build ? $lockedSigner->name : null,
                'signer_role_snapshot' => $build ? $delegation->role->value : null,
                'signer_site_uuid_snapshot' => $build ? $delegation->site?->uuid : null,
                'meaning' => $meaning,
                'statement' => $statement,
                'attestation_code' => $build ? $attestationCode : null,
                'authentication_method' => $build ? 'password_reauthentication' : null,
                'authenticated_at' => $build ? $authenticatedAt : null,
                'data_sha256' => $locked->data_sha256,
                'form_schema_sha256' => $locked->form->schema_sha256,
                'signed_record_sha256' => $build ? $signedRecordSha256 : null,
                'study_build_manifest_sha256' => $build?->manifest_sha256,
                'reason' => $build ? $reason : null,
                'signature_sha256' => $build ? hash('sha256', CanonicalJson::encode($signatureEvidence)) : null,
                'signed_at' => $signedAt,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
            if ($meaning === 'investigator_approval') {
                $locked->update(['status' => FormStatus::Signed, 'signed_at' => $signature->signed_at]);
            }

            $this->audit->record(
                $locked->visit->subject->study->tenant,
                $locked->visit->subject->study,
                $lockedSigner,
                'crf.signed',
                $locked,
                [
                    'signature_uuid' => $signature->uuid,
                    'meaning' => $meaning,
                    'generation' => $locked->signature_generation,
                    'statement' => $statement,
                    'data_sha256' => $locked->data_sha256,
                    'form_schema_sha256' => $locked->form->schema_sha256,
                    'signed_record_sha256' => $signature->signed_record_sha256,
                    'study_build_manifest_sha256' => $signature->study_build_manifest_sha256,
                    'signature_sha256' => $signature->signature_sha256,
                    'signer_role_snapshot' => $signature->signer_role_snapshot,
                    'authentication_method' => $signature->authentication_method,
                ],
                'Electronic signature after re-authentication',
                $request,
            );

            return $signature;
        }, 3);
    }
}
