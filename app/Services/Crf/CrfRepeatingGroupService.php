<?php

namespace App\Services\Crf;

use App\Enums\FormStatus;
use App\Models\CrfFormInstance;
use App\Models\CrfRepeatingGroupRow;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\ActiveConsentGate;
use App\Services\Clinical\ActiveStudyBuildGate;
use App\Services\Clinical\SoftFreezeService;
use App\Services\Clinical\VisitExpectationService;
use App\Services\DataManagement\DataReviewService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CrfRepeatingGroupService
{
    public function __construct(
        private readonly CrfSchemaValidator $validator,
        private readonly CrfRuleExecutionService $ruleExecutions,
        private readonly CrfRecordSnapshotService $snapshots,
        private readonly ActiveStudyBuildGate $studyBuilds,
        private readonly ActiveConsentGate $consents,
        private readonly VisitExpectationService $expectations,
        private readonly SoftFreezeService $softFreezes,
        private readonly DataReviewService $reviews,
        private readonly AuditTrailService $audit,
    ) {}

    public function create(
        CrfFormInstance $instance,
        string $groupPath,
        array $data,
        int $expectedInstanceRevision,
        ?string $reason,
        User $actor,
        Request $request,
    ): CrfRepeatingGroupRow {
        return DB::transaction(function () use ($instance, $groupPath, $data, $expectedInstanceRevision, $reason, $actor, $request): CrfRepeatingGroupRow {
            [$locked, $group] = $this->lockContext($instance, $groupPath, $expectedInstanceRevision, $reason, false);
            $activeCount = CrfRepeatingGroupRow::query()
                ->where('crf_form_instance_id', $locked->id)
                ->where('group_path', $groupPath)
                ->where('status', 'active')
                ->count();
            if (isset($group['max_rows']) && $activeCount >= (int) $group['max_rows']) {
                throw ValidationException::withMessages([
                    'group_path' => 'Tabela ma już największą dozwoloną liczbę wierszy.',
                ]);
            }
            $data = $this->asStored($data);
            $canonical = CanonicalJson::encode($data);
            if (strlen($canonical) > (int) config('clinic.crf.max_payload_bytes')) {
                throw ValidationException::withMessages(['data' => 'Wiersz grupy przekracza dopuszczalny rozmiar.']);
            }
            $position = ((int) CrfRepeatingGroupRow::query()
                ->where('crf_form_instance_id', $locked->id)
                ->where('group_path', $groupPath)
                ->max('position')) + 1;
            $row = CrfRepeatingGroupRow::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $locked->study_id,
                'crf_form_instance_id' => $locked->id,
                'study_build_release_id' => $locked->study_build_release_id,
                'group_path' => $groupPath,
                'position' => $position,
                'revision' => 1,
                'status' => 'active',
                'data' => $data,
                'data_sha256' => hash('sha256', $canonical),
                'created_by' => $actor->id,
                'last_changed_by' => $actor->id,
            ]);

            $this->recompute($locked, $expectedInstanceRevision, $actor, $request, 'repeating_group.create');
            $this->auditRow($locked, $row, $actor, $request, 'crf.repeating_group_row_created', null, $data, $reason);

            return $row->fresh(['formInstance']);
        }, 3);
    }

    public function update(
        CrfRepeatingGroupRow $row,
        array $data,
        int $expectedRowRevision,
        int $expectedInstanceRevision,
        string $reason,
        User $actor,
        Request $request,
    ): CrfRepeatingGroupRow {
        return DB::transaction(function () use ($row, $data, $expectedRowRevision, $expectedInstanceRevision, $reason, $actor, $request): CrfRepeatingGroupRow {
            $row = CrfRepeatingGroupRow::query()->whereKey($row->id)->lockForUpdate()->firstOrFail();
            [$instance] = $this->lockContext($row->formInstance, $row->group_path, $expectedInstanceRevision, $reason, true);
            if ($row->status !== 'active' || $row->revision !== $expectedRowRevision) {
                throw ValidationException::withMessages(['expected_row_revision' => 'Wiersz został zmieniony w innej sesji.']);
            }
            $before = $row->data;
            $data = $this->asStored($data);
            $canonical = CanonicalJson::encode($data);
            if (strlen($canonical) > (int) config('clinic.crf.max_payload_bytes')) {
                throw ValidationException::withMessages(['data' => 'Wiersz grupy przekracza dopuszczalny rozmiar.']);
            }
            $row->update([
                'revision' => $row->revision + 1,
                'data' => $data,
                'data_sha256' => hash('sha256', $canonical),
                'last_changed_by' => $actor->id,
            ]);

            $this->recompute($instance, $expectedInstanceRevision, $actor, $request, 'repeating_group.update');
            $this->auditRow($instance, $row, $actor, $request, 'crf.repeating_group_row_changed', $before, $data, $reason);

            return $row->fresh(['formInstance']);
        }, 3);
    }

    public function tombstone(
        CrfRepeatingGroupRow $row,
        int $expectedRowRevision,
        int $expectedInstanceRevision,
        string $reason,
        User $actor,
        Request $request,
    ): CrfRepeatingGroupRow {
        return DB::transaction(function () use ($row, $expectedRowRevision, $expectedInstanceRevision, $reason, $actor, $request): CrfRepeatingGroupRow {
            $row = CrfRepeatingGroupRow::query()->whereKey($row->id)->lockForUpdate()->firstOrFail();
            [$instance] = $this->lockContext($row->formInstance, $row->group_path, $expectedInstanceRevision, $reason, true);
            if ($row->status !== 'active' || $row->revision !== $expectedRowRevision) {
                throw ValidationException::withMessages(['expected_row_revision' => 'Wiersz został zmieniony albo usunięty w innej sesji.']);
            }
            $before = $row->data;
            $row->update([
                'revision' => $row->revision + 1,
                'status' => 'tombstoned',
                'last_changed_by' => $actor->id,
                'tombstoned_at' => now(),
                'tombstoned_by' => $actor->id,
                'tombstone_reason' => $reason,
            ]);

            $this->recompute($instance, $expectedInstanceRevision, $actor, $request, 'repeating_group.tombstone');
            $this->auditRow($instance, $row, $actor, $request, 'crf.repeating_group_row_tombstoned', $before, null, $reason);

            return $row->fresh(['formInstance']);
        }, 3);
    }

    private function lockContext(
        CrfFormInstance $instance,
        string $groupPath,
        int $expectedInstanceRevision,
        ?string $reason,
        bool $reasonAlwaysRequired,
    ): array {
        $instance->loadMissing('visit');
        Subject::query()->whereKey($instance->visit->subject_id)->lockForUpdate()->firstOrFail();
        $locked = CrfFormInstance::query()->whereKey($instance->id)->lockForUpdate()->firstOrFail();
        $locked->loadMissing('form', 'visit.subject.study.tenant');
        $this->softFreezes->assertInstanceWritable($locked);
        $build = $this->studyBuilds->assertInstance($locked);
        if ($build !== null) {
            $subject = $locked->visit->subject;
            $this->consents->assertActive($subject, 'main_icf', $subject->consentLanguage());
            $this->expectations->assertCompletable($locked);
        }
        if (! $locked->visit->subject->allowsClinicalDataCollection() && ! $locked->visit->subject->allowsCorrectionOf($locked)) {
            throw ValidationException::withMessages(['consent' => 'Zmiana tabeli wymaga aktywnej zgody głównej i aktywnego statusu uczestnika.']);
        }
        if ($locked->revision !== $expectedInstanceRevision) {
            throw ValidationException::withMessages(['expected_instance_revision' => 'Formularz został zmieniony w innej sesji. Sprawdź aktualne dane i zapisz ponownie.']);
        }
        if (in_array($locked->status, [FormStatus::Signed, FormStatus::Locked], true)) {
            throw ValidationException::withMessages(['status' => 'Podpisany lub zablokowany formularz nie może być edytowany.']);
        }
        if (($reasonAlwaysRequired || $locked->revision > 0) && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Powód zmiany jest wymagany.']);
        }
        $group = $this->validator->groupDefinition($locked->form->schema_definition, $groupPath);
        if (! $group) {
            throw ValidationException::withMessages(['group_path' => 'Tabela nie należy do opublikowanej wersji formularza.']);
        }

        return [$locked, $group];
    }

    private function recompute(
        CrfFormInstance $instance,
        int $previousRevision,
        User $actor,
        Request $request,
        string $trigger,
    ): void {
        $evaluation = $this->ruleExecutions->evaluate($instance, $instance->data ?? []);
        $nextRevision = $previousRevision + 1;
        $canonical = CanonicalJson::encode($this->snapshots->snapshot($instance, $evaluation['data']));
        if (strlen($canonical) > (int) config('clinic.crf.max_payload_bytes')) {
            throw ValidationException::withMessages(['data' => 'Łączny rekord CRF przekracza dopuszczalny rozmiar.']);
        }
        $instance->update([
            'status' => FormStatus::InProgress,
            'revision' => $nextRevision,
            'data' => $evaluation['data'],
            'data_sha256' => hash('sha256', $canonical),
            'validation_errors' => $evaluation['errors'],
            'last_changed_by' => $actor->id,
            'started_at' => $instance->started_at ?? now(),
        ]);
        $this->ruleExecutions->persist($instance, $nextRevision, $trigger, $actor, $evaluation['executions']);
        $this->reviews->invalidateAfterDataChange($instance, $previousRevision, $actor, $request);
    }

    private function auditRow(
        CrfFormInstance $instance,
        CrfRepeatingGroupRow $row,
        User $actor,
        Request $request,
        string $event,
        ?array $before,
        ?array $after,
        ?string $reason,
    ): void {
        $this->audit->record(
            $instance->visit->subject->study->tenant,
            $instance->visit->subject->study,
            $actor,
            $event,
            $row,
            [
                'form_instance_uuid' => $instance->uuid,
                'group_path' => $row->group_path,
                'row_uuid' => $row->uuid,
                'position' => $row->position,
                'row_revision' => $row->revision,
                'instance_revision' => $instance->revision,
                'before' => $before,
                'after' => $after,
                'data_sha256' => $row->data_sha256,
            ],
            $reason ?: 'Repeating group row recorded',
            $request,
        );
    }

    /** JSON keeps no difference between 2 and 2.0, so the hash is counted from the stored form. */
    private function asStored(array $data): array
    {
        return json_decode(json_encode($data, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }
}
