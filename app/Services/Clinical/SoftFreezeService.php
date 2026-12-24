<?php

namespace App\Services\Clinical;

use App\Models\CrfFormInstance;
use App\Models\SoftFreeze;
use App\Models\Study;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SoftFreezeService
{
    public function __construct(private readonly AuditTrailService $audit) {}

    public function create(Study $study, string $scopeType, ?int $subjectId, ?int $instanceId, string $reason, User $actor, Request $request): SoftFreeze
    {
        return DB::transaction(function () use ($study, $scopeType, $subjectId, $instanceId, $reason, $actor, $request): SoftFreeze {
            $study = Study::query()->whereKey($study->id)->lockForUpdate()->firstOrFail();
            $study->loadMissing('tenant');
            if ($study->released_at === null || ! in_array($study->status->value, ['recruiting', 'active', 'suspended'], true)) {
                throw ValidationException::withMessages(['study' => 'Blokada danych wymaga uruchomionego badania w rekrutacji, w toku lub wstrzymanego.']);
            }

            [$subjectId, $instanceId] = $this->validateScope($study, $scopeType, $subjectId, $instanceId);
            $duplicate = SoftFreeze::query()
                ->where('study_id', $study->id)
                ->where('scope_type', $scopeType)
                ->where('subject_id', $subjectId)
                ->where('crf_form_instance_id', $instanceId)
                ->where('status', 'active')
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['scope_type' => 'Ten zakres ma już aktywną blokadę danych.']);
            }

            $freeze = SoftFreeze::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $study->id,
                'scope_type' => $scopeType,
                'subject_id' => $subjectId,
                'crf_form_instance_id' => $instanceId,
                'status' => 'active',
                'reason' => $reason,
                'created_by' => $actor->id,
                'frozen_at' => now(),
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'data.soft_freeze_created', $freeze, [
                'scope_type' => $scopeType,
                'subject_id' => $subjectId,
                'crf_form_instance_id' => $instanceId,
            ], $reason, $request);

            return $freeze;
        }, 3);
    }

    public function release(SoftFreeze $freeze, string $reason, User $actor, Request $request): SoftFreeze
    {
        return DB::transaction(function () use ($freeze, $reason, $actor, $request): SoftFreeze {
            $locked = SoftFreeze::query()->whereKey($freeze->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('study.tenant');
            if ($locked->status !== 'active') {
                throw ValidationException::withMessages(['status' => 'Ta blokada danych została już zwolniona.']);
            }
            $locked->update([
                'status' => 'released',
                'release_reason' => $reason,
                'released_by' => $actor->id,
                'released_at' => now(),
            ]);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'data.soft_freeze_released', $locked, [
                'scope_type' => $locked->scope_type,
                'subject_id' => $locked->subject_id,
                'crf_form_instance_id' => $locked->crf_form_instance_id,
            ], $reason, $request);

            return $locked->fresh();
        }, 3);
    }

    public function assertSubjectWritable(Subject $subject): void
    {
        $blocked = SoftFreeze::query()
            ->where('study_id', $subject->study_id)
            ->where('status', 'active')
            ->where(fn ($query) => $query
                ->where('scope_type', 'study')
                ->orWhere(fn ($subjectScope) => $subjectScope
                    ->where('scope_type', 'subject')
                    ->where('subject_id', $subject->id)))
            ->exists();
        if ($blocked) {
            throw ValidationException::withMessages([
                'soft_freeze' => 'Zmiana danych uczestnika jest zatrzymana aktywną blokadą danych.',
            ]);
        }
    }

    public function assertStudyWritable(Study $study): void
    {
        if (SoftFreeze::query()
            ->where('study_id', $study->id)
            ->where('status', 'active')
            ->where('scope_type', 'study')
            ->exists()) {
            throw ValidationException::withMessages([
                'soft_freeze' => 'Zmiana danych badania jest zatrzymana aktywną blokadą danych.',
            ]);
        }
    }

    public function assertInstanceWritable(CrfFormInstance $instance): void
    {
        $instance->loadMissing('visit.subject');
        $this->assertSubjectWritable($instance->visit->subject);
        if (SoftFreeze::query()
            ->where('status', 'active')
            ->where('scope_type', 'form')
            ->where('crf_form_instance_id', $instance->id)
            ->exists()) {
            throw ValidationException::withMessages([
                'soft_freeze' => 'Zmiana tego formularza jest zatrzymana aktywną blokadą danych.',
            ]);
        }
    }

    private function validateScope(Study $study, string $scopeType, ?int $subjectId, ?int $instanceId): array
    {
        if ($scopeType === 'study') {
            return [null, null];
        }
        if ($scopeType === 'subject') {
            $subject = Subject::query()->where('study_id', $study->id)->find($subjectId);
            if (! $subject) {
                throw ValidationException::withMessages(['subject_id' => 'Uczestnik nie należy do tego badania.']);
            }

            return [$subject->id, null];
        }
        if ($scopeType === 'form') {
            $instance = CrfFormInstance::query()->where('study_id', $study->id)->find($instanceId);
            if (! $instance) {
                throw ValidationException::withMessages(['crf_form_instance_id' => 'Formularz nie należy do tego badania.']);
            }

            return [null, $instance->id];
        }

        throw ValidationException::withMessages(['scope_type' => 'Nieobsługiwany zakres blokady danych.']);
    }
}
