<?php

namespace App\Services\Clinical;

use App\Models\ReconsentTask;
use App\Models\SubjectConsent;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use Illuminate\Http\Request;

class ReconsentService
{
    public function __construct(private readonly AuditTrailService $audit) {}

    public function recordDecision(SubjectConsent $consent, User $actor, Request $request): void
    {
        if ($consent->consent_document_id === null) {
            return;
        }

        $consent->loadMissing('subject.study.tenant');
        $tasks = ReconsentTask::query()
            ->where('subject_id', $consent->subject_id)
            ->where('consent_document_id', $consent->consent_document_id)
            ->whereIn('status', ['pending', 'overdue'])
            ->lockForUpdate()
            ->get();

        foreach ($tasks as $task) {
            $status = $consent->status === 'given' ? 'completed' : 'declined';
            $task->update([
                'status' => $status,
                'subject_consent_id' => $consent->id,
                'decided_at' => $consent->decision_at,
            ]);
            $this->audit->record(
                $consent->subject->study->tenant,
                $consent->subject->study,
                $actor,
                'reconsent.'.$status,
                $task,
                [
                    'subject_key' => $consent->subject->subject_key,
                    'document_version' => $consent->document_version,
                    'protocol_amendment_id' => $task->protocol_amendment_id,
                ],
                'Re-consent worklist decision recorded',
                $request,
            );
        }
    }
}
