<?php

namespace App\Services\DataManagement;

use App\Models\CrfFormInstance;
use App\Models\DataReviewMark;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DataReviewService
{
    public function __construct(private readonly AuditTrailService $audit) {}

    public function record(
        CrfFormInstance $instance,
        User $reviewer,
        string $reviewType,
        ?string $fieldPath,
        ?string $notes,
        Request $request,
    ): DataReviewMark {
        $reviewType = strtolower($reviewType);
        $fieldPath = $fieldPath !== null ? trim($fieldPath) : null;

        if (! in_array($reviewType, ['sdv', 'sdr'], true)) {
            throw ValidationException::withMessages(['review_type' => 'Dozwolone typy przeglądu to SDV i SDR.']);
        }

        return DB::transaction(function () use ($instance, $reviewer, $reviewType, $fieldPath, $notes, $request): DataReviewMark {
            $locked = CrfFormInstance::query()->whereKey($instance->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('form', 'visit.subject.study.tenant');

            if ($locked->revision < 1 || ! $locked->data_sha256) {
                throw ValidationException::withMessages(['data' => 'SDV/SDR wymaga zapisanej wersji danych CRF.']);
            }

            if ($fieldPath !== null) {
                $knownPaths = collect($locked->form->schema_definition['fields'] ?? [])->pluck('path');
                if (! $knownPaths->contains($fieldPath)) {
                    throw ValidationException::withMessages(['field_path' => 'Pole nie istnieje w tej wersji CRF.']);
                }
            }

            $scopeKey = $fieldPath ?? '*';
            if (DataReviewMark::query()
                ->where('crf_form_instance_id', $locked->id)
                ->where('review_type', $reviewType)
                ->where('scope_key', $scopeKey)
                ->where('revision', $locked->revision)
                ->exists()) {
                throw ValidationException::withMessages(['review_type' => 'Ta wersja i zakres danych zostały już zweryfikowane.']);
            }

            $mark = DataReviewMark::query()->create([
                'uuid' => (string) Str::uuid(),
                'crf_form_instance_id' => $locked->id,
                'review_type' => $reviewType,
                'field_path' => $fieldPath,
                'scope_key' => $scopeKey,
                'revision' => $locked->revision,
                'data_sha256' => $locked->data_sha256,
                'status' => 'active',
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'notes' => $notes,
            ]);

            $this->audit->record(
                $locked->visit->subject->study->tenant,
                $locked->visit->subject->study,
                $reviewer,
                'crf.review_recorded',
                $mark,
                [
                    'form_instance_uuid' => $locked->uuid,
                    'review_type' => $reviewType,
                    'field_path' => $fieldPath,
                    'revision' => $locked->revision,
                    'data_sha256' => $locked->data_sha256,
                ],
                'Source data review evidence recorded',
                $request,
            );

            return $mark;
        }, 3);
    }

    public function invalidateAfterDataChange(
        CrfFormInstance $instance,
        int $previousRevision,
        User $actor,
        Request $request,
    ): int {
        $instance->loadMissing('visit.subject.study.tenant');
        $marks = DataReviewMark::query()
            ->where('crf_form_instance_id', $instance->id)
            ->where('status', 'active')
            ->lockForUpdate()
            ->get();

        if ($marks->isEmpty()) {
            return 0;
        }

        $reason = sprintf('CRF data changed from revision %d to revision %d.', $previousRevision, $instance->revision);
        foreach ($marks as $mark) {
            $mark->update([
                'status' => 'invalidated',
                'invalidated_at' => now(),
                'invalidated_by_revision' => $instance->revision,
                'invalidation_reason' => $reason,
            ]);
        }

        $this->audit->record(
            $instance->visit->subject->study->tenant,
            $instance->visit->subject->study,
            $actor,
            'crf.reviews_invalidated',
            $instance,
            [
                'review_uuids' => $marks->pluck('uuid')->all(),
                'revision_before' => $previousRevision,
                'revision_after' => $instance->revision,
                'data_sha256' => $instance->data_sha256,
            ],
            $reason,
            $request,
        );

        return $marks->count();
    }
}
