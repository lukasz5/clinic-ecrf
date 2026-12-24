<?php

namespace App\Services\DataManagement;

use App\Enums\FormStatus;
use App\Models\CrfFormInstance;
use App\Models\CrfSignatureInvalidation;
use App\Models\CrfUnlockRequest;
use App\Models\StudyMembership;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Clinical\SoftFreezeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ControlledUnlockService
{
    public function __construct(
        private readonly AuditTrailService $audit,
        private readonly SoftFreezeService $softFreezes,
    ) {}

    public function requestUnlock(
        CrfFormInstance $instance,
        User $requester,
        string $reason,
        Request $request,
    ): CrfUnlockRequest {
        return DB::transaction(function () use ($instance, $requester, $reason, $request): CrfUnlockRequest {
            $locked = CrfFormInstance::query()->whereKey($instance->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('visit.subject.study.tenant');
            $this->assertDataLockDelegation($locked, $requester);

            if ($locked->status !== FormStatus::Locked) {
                throw ValidationException::withMessages(['status' => 'Wniosek o odblokowanie można złożyć tylko dla zablokowanego formularza.']);
            }
            if ($locked->unlockRequests()->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages(['status' => 'Dla tego formularza czeka już wniosek o odblokowanie.']);
            }

            $unlock = CrfUnlockRequest::query()->create([
                'uuid' => (string) Str::uuid(),
                'crf_form_instance_id' => $locked->id,
                'generation' => $locked->signature_generation,
                'status' => 'pending',
                'requested_by' => $requester->id,
                'request_reason' => $reason,
                'requested_at' => now(),
            ]);

            $this->audit->record(
                $locked->visit->subject->study->tenant,
                $locked->visit->subject->study,
                $requester,
                'crf.unlock_requested',
                $unlock,
                [
                    'form_instance_uuid' => $locked->uuid,
                    'generation' => $locked->signature_generation,
                    'revision' => $locked->revision,
                    'data_sha256' => $locked->data_sha256,
                ],
                $reason,
                $request,
            );

            return $unlock;
        }, 3);
    }

    public function approve(
        CrfUnlockRequest $unlockRequest,
        User $approver,
        string $password,
        string $reason,
        Request $request,
    ): CrfFormInstance {
        return DB::transaction(function () use ($unlockRequest, $approver, $password, $reason, $request): CrfFormInstance {
            $instanceId = $unlockRequest->crf_form_instance_id;
            $locked = CrfFormInstance::query()->whereKey($instanceId)->lockForUpdate()->firstOrFail();
            $unlock = CrfUnlockRequest::query()->whereKey($unlockRequest->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('visit.subject.study.tenant');
            $this->softFreezes->assertInstanceWritable($locked);

            $this->assertApprover($locked, $unlock, $approver, $password);
            if ($unlock->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'Wniosek o odblokowanie został już rozstrzygnięty.']);
            }
            if ($locked->status !== FormStatus::Locked
                || $locked->signature_generation !== $unlock->generation) {
                throw ValidationException::withMessages(['status' => 'Stan CRF nie odpowiada generacji wskazanej we wniosku.']);
            }

            $signatures = $locked->signatures()
                ->where('generation', $locked->signature_generation)
                ->lockForUpdate()
                ->get();
            if ($signatures->isEmpty()) {
                throw ValidationException::withMessages(['signature' => 'Zablokowany CRF nie ma podpisów bieżącej generacji.']);
            }

            foreach ($signatures as $signature) {
                CrfSignatureInvalidation::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'crf_signature_id' => $signature->id,
                    'crf_unlock_request_id' => $unlock->id,
                    'invalidated_by' => $approver->id,
                    'reason' => $reason,
                    'invalidated_at' => now(),
                ]);
            }

            $newGeneration = $locked->signature_generation + 1;
            $unlock->update([
                'status' => 'approved',
                'decided_by' => $approver->id,
                'decision_reason' => $reason,
                'decided_at' => now(),
                'new_generation' => $newGeneration,
            ]);
            $locked->update([
                'status' => FormStatus::InProgress,
                'signature_generation' => $newGeneration,
                'completed_at' => null,
                'signed_at' => null,
                'locked_at' => null,
            ]);

            $this->audit->record(
                $locked->visit->subject->study->tenant,
                $locked->visit->subject->study,
                $approver,
                'crf.unlocked',
                $locked,
                [
                    'unlock_request_uuid' => $unlock->uuid,
                    'generation_before' => $unlock->generation,
                    'generation_after' => $newGeneration,
                    'invalidated_signature_uuids' => $signatures->pluck('uuid')->all(),
                    'revision' => $locked->revision,
                    'data_sha256' => $locked->data_sha256,
                ],
                $reason,
                $request,
            );

            return $locked->fresh(['signatures.invalidation', 'unlockRequests']);
        }, 3);
    }

    public function reject(
        CrfUnlockRequest $unlockRequest,
        User $decider,
        string $password,
        string $reason,
        Request $request,
    ): CrfUnlockRequest {
        return DB::transaction(function () use ($unlockRequest, $decider, $password, $reason, $request): CrfUnlockRequest {
            $locked = CrfFormInstance::query()->whereKey($unlockRequest->crf_form_instance_id)->lockForUpdate()->firstOrFail();
            $unlock = CrfUnlockRequest::query()->whereKey($unlockRequest->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('visit.subject.study.tenant');
            $this->assertApprover($locked, $unlock, $decider, $password);

            if ($unlock->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'Wniosek o odblokowanie został już rozstrzygnięty.']);
            }

            $unlock->update([
                'status' => 'rejected',
                'decided_by' => $decider->id,
                'decision_reason' => $reason,
                'decided_at' => now(),
            ]);
            $this->audit->record(
                $locked->visit->subject->study->tenant,
                $locked->visit->subject->study,
                $decider,
                'crf.unlock_rejected',
                $unlock,
                ['form_instance_uuid' => $locked->uuid, 'generation' => $unlock->generation],
                $reason,
                $request,
            );

            return $unlock->fresh();
        }, 3);
    }

    private function assertApprover(
        CrfFormInstance $instance,
        CrfUnlockRequest $unlock,
        User $approver,
        string $password,
    ): void {
        if ($unlock->requested_by === $approver->id) {
            throw ValidationException::withMessages(['approver' => 'Wnioskodawca nie może zatwierdzić własnego wniosku o odblokowanie.']);
        }

        $lockedApprover = User::query()->whereKey($approver->id)->lockForUpdate()->firstOrFail();
        if ($lockedApprover->status !== 'active'
            || ! $lockedApprover->tenant()->where('status', 'active')->exists()
            || ! Hash::check($password, $lockedApprover->password)) {
            throw ValidationException::withMessages(['password' => 'Ponowne uwierzytelnienie nie powiodło się.']);
        }

        $this->assertDataLockDelegation($instance, $lockedApprover);
    }

    private function assertDataLockDelegation(CrfFormInstance $instance, User $user): void
    {
        $siteId = $instance->visit->subject->study_site_id;
        $delegated = StudyMembership::query()
            ->where('study_id', $instance->study_id)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->whereNotNull('training_confirmed_at')
            ->where(fn ($query) => $query->whereNull('training_expires_at')->orWhere('training_expires_at', '>', now()))
            ->where(fn ($query) => $query->whereNull('study_site_id')->orWhere('study_site_id', $siteId))
            ->get()
            ->contains(fn (StudyMembership $membership): bool => $membership->role->allows('data.lock')
                && $membership->hasCurrentAccessReview());

        if (! $delegated) {
            throw ValidationException::withMessages(['delegation' => 'Unlock wymaga aktywnej, aktualnie przeszkolonej delegacji Data Management.']);
        }
    }
}
