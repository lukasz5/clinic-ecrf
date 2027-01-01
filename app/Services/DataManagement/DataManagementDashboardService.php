<?php

namespace App\Services\DataManagement;

use App\Enums\SubjectProcessingPurpose;
use App\Models\ClinicalExport;
use App\Models\CrfFormInstance;
use App\Models\CrfUnlockRequest;
use App\Models\DataQuery;
use App\Models\DataReviewMark;
use App\Models\Study;
use App\Models\User;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Privacy\PrivacyProcessingGuard;
use App\Support\CrfFieldCatalog;

class DataManagementDashboardService
{
    public function __construct(private readonly PrivacyProcessingGuard $privacy) {}

    public function build(Study $study, User $user, ClinicalAccessService $access): array
    {
        $siteIds = $access->visibleSiteIds($user, $study);
        $scopeSubjects = function ($query) use ($siteIds): void {
            $this->privacy->scopeSubjectsForPurpose($query, SubjectProcessingPurpose::DataReview);
            $query->when(
                $siteIds !== null,
                fn ($query) => $query->whereIn('study_site_id', $siteIds),
            );
        };
        $hasRestrictedSubjects = $study->subjects()
            ->whereHas('processingRestrictions', fn ($query) => $query->where('status', 'active'))
            ->exists();

        $openQueries = DataQuery::query()
            ->whereIn('status', ['open', 'answered'])
            ->whereHas('instance.visit.subject', function ($query) use ($study, $scopeSubjects): void {
                $query->where('study_id', $study->id);
                $scopeSubjects($query);
            })
            ->with('instance.form', 'instance.repeatingGroupRows', 'instance.visit.subject.site')
            ->orderBy('opened_at')
            ->limit(100)
            ->get();

        $forms = CrfFormInstance::query()
            ->where('study_id', $study->id)
            ->whereIn('status', ['in_progress', 'completed', 'signed'])
            ->whereHas('visit.subject', $scopeSubjects)
            ->with(['form', 'visit.subject.site', 'signatures'])
            ->orderBy('updated_at')
            ->limit(200)
            ->get();

        $invalidatedReviews = DataReviewMark::query()
            ->where('status', 'invalidated')
            ->whereHas('instance.visit.subject', function ($query) use ($study, $scopeSubjects): void {
                $query->where('study_id', $study->id);
                $scopeSubjects($query);
            })
            ->with('instance.form', 'instance.repeatingGroupRows', 'instance.visit.subject.site')
            ->latest('invalidated_at')
            ->limit(100)
            ->get();

        $pendingUnlocks = CrfUnlockRequest::query()
            ->where('status', 'pending')
            ->whereHas('instance.visit.subject', function ($query) use ($study, $scopeSubjects): void {
                $query->where('study_id', $study->id);
                $scopeSubjects($query);
            })
            ->with('instance.form', 'instance.visit.subject.site', 'requester:id,uuid,name')
            ->oldest('requested_at')
            ->limit(100)
            ->get();

        $exports = ClinicalExport::query()
            ->where('study_id', $study->id)
            ->when($hasRestrictedSubjects, fn ($query) => $query->where('export_type', 'privacy_rights_export'))
            ->when($siteIds !== null, fn ($query) => $query
                ->whereNotNull('subject_id')
                ->whereHas('subject', fn ($query) => $query->whereIn('study_site_id', $siteIds)))
            ->latest('requested_at')
            ->limit(20)
            ->get();

        $formTasks = $forms->map(function (CrfFormInstance $instance): array {
            $currentSignatures = $instance->signatures->where('generation', $instance->signature_generation);
            $action = match ($instance->status->value) {
                'completed' => 'investigator_signature_required',
                'signed' => $currentSignatures->contains('meaning', 'data_management_approval')
                    ? 'lock_ready'
                    : 'data_management_signature_required',
                default => 'data_entry_or_completion_required',
            };

            return $this->task($action, $instance, [
                'revision' => $instance->revision,
                'validation_error_count' => count($instance->validation_errors ?? []),
            ]);
        });

        $queryTasks = $openQueries->map(fn (DataQuery $query): array => $this->task(
            $query->status->value === 'answered' ? 'query_resolution_required' : 'query_response_required',
            $query->instance,
            [
                'query_uuid' => $query->uuid,
                'field_path' => $query->field_path,
                'field_label' => CrfFieldCatalog::label($query->instance, $query->field_path),
                'opened_at' => $query->opened_at?->toIso8601String(),
                'age_days' => $query->opened_at?->diffInDays(now()),
            ],
        ));

        $reviewTasks = $invalidatedReviews->map(fn (DataReviewMark $review): array => $this->task(
            'review_reverification_required',
            $review->instance,
            [
                'review_uuid' => $review->uuid,
                'review_type' => $review->review_type,
                'field_path' => $review->field_path,
                'field_label' => $review->field_path === null ? null : CrfFieldCatalog::label($review->instance, $review->field_path),
                'invalidated_by_revision' => $review->invalidated_by_revision,
            ],
        ));

        $unlockTasks = $pendingUnlocks->map(fn (CrfUnlockRequest $unlock): array => $this->task(
            'unlock_decision_required',
            $unlock->instance,
            [
                'unlock_request_uuid' => $unlock->uuid,
                'generation' => $unlock->generation,
                'requested_at' => $unlock->requested_at?->toIso8601String(),
                'requester_uuid' => $unlock->requester?->uuid,
            ],
        ));

        $tasks = $unlockTasks
            ->concat($queryTasks)
            ->concat($reviewTasks)
            ->concat($formTasks)
            ->values();

        return [
            'study' => $study,
            'site_scope' => $siteIds,
            'metrics' => [
                'tasks' => $tasks->count(),
                'open_queries' => $openQueries->count(),
                'invalidated_reviews' => $invalidatedReviews->count(),
                'pending_unlocks' => $pendingUnlocks->count(),
                'forms_in_progress' => $forms->where('status.value', 'in_progress')->count(),
                'forms_awaiting_signature' => $forms->whereIn('status.value', ['completed', 'signed'])->count(),
            ],
            'tasks' => $tasks,
            'exports' => $exports,
        ];
    }

    private function task(string $type, CrfFormInstance $instance, array $details = []): array
    {
        return [
            'type' => $type,
            'form_instance_uuid' => $instance->uuid,
            'subject_uuid' => $instance->visit->subject->uuid,
            'subject_url' => route('subjects.show', $instance->visit->subject),
            'subject_key' => $instance->visit->subject->subject_key,
            'site_code' => $instance->visit->subject->site->code,
            'visit_code' => $instance->visit->code,
            'form_code' => $instance->form->code,
            'form_version' => $instance->form->version,
            'form_status' => $instance->status->value,
            ...$details,
        ];
    }
}
