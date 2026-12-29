<?php

namespace App\Services\Clinical;

use App\Enums\FormStatus;
use App\Enums\StudyStatus;
use App\Models\CrfFormInstance;
use App\Models\Study;
use App\Models\StudyUnlockRequest;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StudyLifecycleService
{
    public function __construct(
        private readonly AuditTrailService $audit,
        private readonly StudyCloseoutService $closeout,
        private readonly ActiveStudyBuildGate $studyBuilds,
    ) {}

    public function suspend(Study $study, User $actor, string $password, string $reason, Request $request): Study
    {
        $this->reauthenticate($actor, $password);

        return DB::transaction(function () use ($study, $actor, $reason, $request): Study {
            $locked = $this->lockedStudy($study);
            if (! in_array($locked->status, [StudyStatus::Recruiting, StudyStatus::Active], true)) {
                $this->invalid('status', 'Wstrzymać można tylko badanie w rekrutacji lub w toku.');
            }

            $before = $locked->status;
            $locked->update([
                'status' => StudyStatus::Suspended,
                'status_before_suspension' => $before->value,
                'suspended_at' => now(),
                'suspended_by' => $actor->id,
            ]);
            $this->record($locked, $actor, 'study.suspended', $before, StudyStatus::Suspended, $reason, $request);

            return $locked->fresh();
        }, 3);
    }

    public function resume(Study $study, User $actor, string $password, string $reason, Request $request): Study
    {
        $this->reauthenticate($actor, $password);

        return DB::transaction(function () use ($study, $actor, $reason, $request): Study {
            $locked = $this->lockedStudy($study);
            if ($locked->status !== StudyStatus::Suspended) {
                $this->invalid('status', 'Wznowić można wyłącznie wstrzymane badanie.');
            }
            $target = StudyStatus::tryFrom((string) $locked->status_before_suspension);
            if (! in_array($target, [StudyStatus::Recruiting, StudyStatus::Active], true)) {
                $target = StudyStatus::Active;
            }
            $locked->update([
                'status' => $target,
                'status_before_suspension' => null,
                'suspended_at' => null,
                'suspended_by' => null,
            ]);
            $this->record($locked, $actor, 'study.resumed', StudyStatus::Suspended, $target, $reason, $request);

            return $locked->fresh();
        }, 3);
    }

    public function lockDatabase(Study $study, User $actor, string $password, string $reason, Request $request): Study
    {
        $this->reauthenticate($actor, $password);

        return DB::transaction(function () use ($study, $actor, $reason, $request): Study {
            $locked = $this->lockedStudy($study);
            if (! in_array($locked->status, [StudyStatus::Active, StudyStatus::Suspended], true)) {
                $this->invalid('status', 'Zablokować bazę można tylko w badaniu w toku lub wstrzymanym.');
            }
            if ($locked->subjects()->whereNotIn('status', ['screen_failed', 'withdrawn', 'completed'])->exists()) {
                $this->invalid('subjects', 'Przed zablokowaniem bazy każdy uczestnik musi mieć status: ukończony, wycofany albo niezakwalifikowany.');
            }
            if (! CrfFormInstance::query()->where('study_id', $locked->id)->where('status', FormStatus::Locked)->exists()) {
                $this->invalid('forms', 'Zablokowanie bazy wymaga co najmniej jednego wypełnionego formularza CRF.');
            }
            if (CrfFormInstance::query()->where('study_id', $locked->id)->awaitingLock()->exists()) {
                $this->invalid('forms', 'Przed zablokowaniem bazy zablokuj wszystkie wypełnione formularze CRF, a pozostałe oznacz jako pominięte albo niedotyczące.');
            }
            if (DB::table('data_queries')->join('crf_form_instances', 'crf_form_instances.id', '=', 'data_queries.crf_form_instance_id')
                ->where('crf_form_instances.study_id', $locked->id)->whereIn('data_queries.status', ['open', 'answered'])->exists()) {
                $this->invalid('queries', 'Zablokowanie bazy uniemożliwiają nierozstrzygnięte zapytania do danych.');
            }
            if (DB::table('crf_unlock_requests')->join('crf_form_instances', 'crf_form_instances.id', '=', 'crf_unlock_requests.crf_form_instance_id')
                ->where('crf_form_instances.study_id', $locked->id)->where('crf_unlock_requests.status', 'pending')->exists()) {
                $this->invalid('unlock', 'Zablokowanie bazy uniemożliwia oczekujący wniosek o odblokowanie formularza.');
            }
            $closeoutSnapshot = null;
            if (Schema::hasTable('study_closeout_snapshots')
                && $this->studyBuilds->required()) {
                $this->studyBuilds->assertActive($locked);
                $closeoutSnapshot = $this->closeout->assertApprovedForLock($locked);
            }

            $before = $locked->status;
            $locked->update([
                'status' => StudyStatus::DatabaseLocked,
                'lock_generation' => $locked->lock_generation + 1,
                'database_locked_at' => now(),
                'database_locked_by' => $actor->id,
                'status_before_suspension' => null,
            ]);
            $this->record($locked, $actor, 'study.database_locked', $before, StudyStatus::DatabaseLocked, $reason, $request, [
                'lock_generation' => $locked->lock_generation,
                'closeout_snapshot_uuid' => $closeoutSnapshot?->uuid,
                'closeout_manifest_sha256' => $closeoutSnapshot?->manifest_sha256,
            ]);

            return $locked->fresh();
        }, 3);
    }

    public function requestUnlock(Study $study, User $actor, string $password, string $reason, Request $request): StudyUnlockRequest
    {
        $this->reauthenticate($actor, $password);

        return DB::transaction(function () use ($study, $actor, $reason, $request): StudyUnlockRequest {
            $locked = $this->lockedStudy($study);
            if ($locked->status !== StudyStatus::DatabaseLocked) {
                $this->invalid('status', 'Kontrolowane odblokowanie dotyczy tylko badania z zablokowaną bazą.');
            }
            if ($locked->unlockRequests()->where('status', 'pending')->exists()) {
                $this->invalid('unlock', 'Dla tego badania czeka już wniosek o odblokowanie.');
            }

            $unlock = $locked->unlockRequests()->create([
                'uuid' => (string) Str::uuid(),
                'lock_generation' => $locked->lock_generation,
                'status' => 'pending',
                'requested_by' => $actor->id,
                'request_reason' => $reason,
                'requested_at' => now(),
            ]);
            $this->audit->record($locked->tenant, $locked, $actor, 'study.database_unlock_requested', $unlock, [
                'lock_generation' => $locked->lock_generation,
            ], $reason, $request);

            return $unlock;
        }, 3);
    }

    public function decideUnlock(
        StudyUnlockRequest $unlockRequest,
        User $actor,
        string $password,
        string $reason,
        bool $approve,
        Request $request,
    ): StudyUnlockRequest {
        $this->reauthenticate($actor, $password);

        return DB::transaction(function () use ($unlockRequest, $actor, $reason, $approve, $request): StudyUnlockRequest {
            $unlock = StudyUnlockRequest::query()->whereKey($unlockRequest->id)->lockForUpdate()->firstOrFail();
            $study = Study::query()->whereKey($unlock->study_id)->lockForUpdate()->with('tenant')->firstOrFail();
            if ($unlock->status !== 'pending') {
                $this->invalid('unlock', 'Wniosek o odblokowanie został już rozstrzygnięty.');
            }
            if ($unlock->requested_by === $actor->id) {
                $this->invalid('approver', 'Wnioskodawca nie może rozstrzygać własnego wniosku o odblokowanie.');
            }
            if ($study->status !== StudyStatus::DatabaseLocked || $study->lock_generation !== $unlock->lock_generation) {
                $this->invalid('status', 'Stan blokady badania zmienił się od złożenia wniosku. Złóż nowy wniosek.');
            }

            $unlock->update([
                'status' => $approve ? 'approved' : 'rejected',
                'decided_by' => $actor->id,
                'decision_reason' => $reason,
                'decided_at' => now(),
            ]);
            if ($approve) {
                $study->update([
                    'status' => StudyStatus::Suspended,
                    'status_before_suspension' => StudyStatus::Active->value,
                    'suspended_at' => now(),
                    'suspended_by' => $actor->id,
                    'database_locked_at' => null,
                    'database_locked_by' => null,
                ]);
            }
            $this->audit->record($study->tenant, $study, $actor,
                $approve ? 'study.database_unlocked' : 'study.database_unlock_rejected',
                $unlock,
                ['lock_generation' => $unlock->lock_generation, 'status_after' => $study->fresh()->status->value],
                $reason,
                $request,
            );

            return $unlock->fresh();
        }, 3);
    }

    public function close(Study $study, User $actor, string $password, string $reason, Request $request): Study
    {
        $this->reauthenticate($actor, $password);

        return DB::transaction(function () use ($study, $actor, $reason, $request): Study {
            $locked = $this->lockedStudy($study);
            if ($locked->status !== StudyStatus::DatabaseLocked) {
                $this->invalid('status', 'Zamknąć można tylko badanie z zablokowaną bazą.');
            }
            if ($locked->unlockRequests()->where('status', 'pending')->exists()) {
                $this->invalid('unlock', 'Najpierw rozstrzygnij oczekujący wniosek o odblokowanie.');
            }
            $closeoutSnapshot = null;
            if (Schema::hasTable('study_closeout_snapshots')
                && $this->studyBuilds->required()) {
                $this->studyBuilds->assertActive($locked);
                $closeoutSnapshot = $this->closeout->assertApprovedForClose($locked);
            }
            $locked->update(['status' => StudyStatus::Closed, 'closed_at' => now(), 'closed_by' => $actor->id]);
            $this->record($locked, $actor, 'study.closed', StudyStatus::DatabaseLocked, StudyStatus::Closed, $reason, $request, [
                'closeout_snapshot_uuid' => $closeoutSnapshot?->uuid,
                'closeout_manifest_sha256' => $closeoutSnapshot?->manifest_sha256,
            ]);

            return $locked->fresh();
        }, 3);
    }

    private function lockedStudy(Study $study): Study
    {
        return Study::query()->whereKey($study->id)->lockForUpdate()->with('tenant')->firstOrFail();
    }

    private function reauthenticate(User $actor, string $password): void
    {
        if (! Hash::check($password, $actor->password)) {
            $this->invalid('password', 'Ponowne uwierzytelnienie nie powiodło się.');
        }
    }

    private function record(
        Study $study,
        User $actor,
        string $event,
        StudyStatus $before,
        StudyStatus $after,
        string $reason,
        Request $request,
        array $extra = [],
    ): void {
        $this->audit->record($study->tenant, $study, $actor, $event, $study, [
            'status_before' => $before->value,
            'status_after' => $after->value,
            ...$extra,
        ], $reason, $request);
    }

    private function invalid(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
