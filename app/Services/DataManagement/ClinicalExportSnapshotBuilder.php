<?php

namespace App\Services\DataManagement;

use App\Models\AuditEvent;
use App\Models\ClinicalExport;
use App\Models\Study;
use App\Models\Subject;
use App\Models\User;
use App\Support\CrfFieldCatalog;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class ClinicalExportSnapshotBuilder
{
    public function __construct(
        private readonly RegulatedEvidenceIndexService $regulatedEvidence,
        private readonly RegulatedReconstructionDatasetService $reconstructionDatasets,
    ) {}

    public function build(ClinicalExport $export): array
    {
        return DB::transaction(function () use ($export): array {
            if (DB::getDriverName() === 'pgsql' && DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }

            $export->loadMissing(['study.tenant', 'subject']);
            $study = Study::query()->with('activeBuildRelease')->whereKey($export->study_id)->firstOrFail();
            $cutoff = AuditEvent::query()->where('tenant_id', $export->tenant_id)->max('id');

            $subjects = Subject::query()
                ->where('study_id', $study->id)
                ->when($export->subject_id !== null, fn ($query) => $query->whereKey($export->subject_id))
                ->with([
                    'site',
                    'consents' => fn ($query) => $query->orderBy('decision_at')->orderBy('id'),
                    'visits' => fn ($query) => $query->with([
                        'studyBuildRelease',
                        'formExpectations.form',
                        'formExpectations.events',
                        'formInstances.form',
                        'formInstances.queries',
                        'formInstances.signatures.invalidation',
                        'formInstances.reviews',
                        'formInstances.unlockRequests',
                        'formInstances.studyBuildRelease',
                        'formInstances.repeatingGroupRows',
                        'formInstances.ruleExecutions',
                    ]),
                    'safetyEvents' => fn ($query) => $query->orderBy('onset_at'),
                ])
                ->orderBy('subject_key')
                ->get();

            $auditEventsQuery = AuditEvent::query()
                ->where('study_id', $study->id)
                ->when($cutoff !== null, fn ($query) => $query->where('id', '<=', $cutoff));
            if ($export->subject_id !== null) {
                $this->scopeAuditEventsToSubjectGraph($auditEventsQuery, $subjects, $export);
            }
            $auditEvents = $auditEventsQuery
                ->orderBy('id')
                ->get();
            $hashEventsQuery = AuditEvent::query()->where('tenant_id', $export->tenant_id);
            if ($export->subject_id !== null) {
                $hashEventsQuery->whereIn('id', $auditEvents->pluck('id'));
            } else {
                $hashEventsQuery->when($cutoff !== null, fn ($query) => $query->where('id', '<=', $cutoff));
            }
            $hashEvents = $hashEventsQuery->orderBy('id')
                ->get(['id', 'uuid', 'study_id', 'occurred_at', 'previous_hash', 'event_hash']);
            $tenantChainCutoffHash = $cutoff === null
                ? null
                : AuditEvent::query()
                    ->where('tenant_id', $export->tenant_id)
                    ->whereKey($cutoff)
                    ->value('event_hash');

            $userIds = collect();
            foreach ($subjects as $subject) {
                $userIds->push($subject->created_by);
                $userIds->push(...$subject->consents->pluck('recorded_by'));
                $userIds->push(...$subject->safetyEvents->pluck('reported_by'));
                foreach ($subject->visits as $visit) {
                    $userIds->push(...$visit->formExpectations->pluck('status_changed_by'));
                    foreach ($visit->formExpectations as $expectation) {
                        $userIds->push(...$expectation->events->pluck('actor_id'));
                    }
                    foreach ($visit->formInstances as $instance) {
                        $userIds->push($instance->last_changed_by);
                        $userIds->push(...$instance->signatures->pluck('signer_id'));
                        $userIds->push(...$instance->reviews->pluck('reviewed_by'));
                        $userIds->push(...$instance->unlockRequests->pluck('requested_by'));
                        $userIds->push(...$instance->unlockRequests->pluck('decided_by'));
                        $userIds->push(...$instance->repeatingGroupRows->pluck('created_by'));
                        $userIds->push(...$instance->repeatingGroupRows->pluck('last_changed_by'));
                        $userIds->push(...$instance->repeatingGroupRows->pluck('tombstoned_by'));
                        $userIds->push(...$instance->ruleExecutions->pluck('executed_by'));
                        foreach ($instance->queries as $query) {
                            $userIds->push($query->opened_by, $query->answered_by, $query->resolved_by);
                        }
                    }
                }
            }
            $userIds->push(...$auditEvents->pluck('actor_id'));
            $userUuids = User::query()
                ->whereIn('id', $userIds->filter()->unique())
                ->pluck('uuid', 'id');

            $studyUuids = Study::query()
                ->where('tenant_id', $export->tenant_id)
                ->whereIn('id', $hashEvents->pluck('study_id')->filter()->unique())
                ->pluck('uuid', 'id');

            $regulatedReconstruction = $export->subject_id === null
                ? $this->reconstructionDatasets->forStudy($study)
                : $this->reconstructionDatasets->forSubject($study, $subjects->firstOrFail());

            $clinicalData = [
                'export' => [
                    'uuid' => $export->uuid,
                    'type' => $export->export_type,
                    'scope' => $export->subject_id === null ? 'study' : 'subject',
                ],
                'study' => [
                    'uuid' => $study->uuid,
                    'tenant_uuid' => $study->tenant->uuid,
                    'code' => $study->code,
                    'protocol_number' => $study->protocol_number,
                    'protocol_version' => $study->protocol_version,
                    'title' => $study->title,
                    'sponsor_name' => $study->sponsor_name,
                    'status' => $this->scalar($study->status),
                ],
                'study_build' => $study->activeBuildRelease ? [
                    'uuid' => $study->activeBuildRelease->uuid,
                    'version' => $study->activeBuildRelease->version,
                    'protocol_version' => $study->activeBuildRelease->protocol_version,
                    'manifest_sha256' => $study->activeBuildRelease->manifest_sha256,
                ] : null,
                'sites' => $subjects->pluck('site')->unique('id')->values()->map(fn ($site): array => [
                    'uuid' => $site->uuid,
                    'code' => $site->code,
                    'name' => $site->name,
                    'country_code' => $site->country_code,
                    'timezone' => $site->timezone,
                    'status' => $this->scalar($site->status),
                ])->all(),
                'subjects' => $subjects->map(fn (Subject $subject): array => $this->subject($subject, $userUuids->all()))->all(),
                'regulated_evidence_index' => $export->subject_id === null
                    ? $this->regulatedEvidence->forStudy($study)
                    : $regulatedReconstruction,
                ...($export->subject_id === null ? [
                    'regulated_reconstruction' => $regulatedReconstruction,
                ] : []),
                'privacy_notice' => [
                    'identity_vault_reference_excluded' => true,
                    'staff_contact_details_excluded' => true,
                    'network_identifiers_excluded' => true,
                    'safety_free_text_narrative_excluded' => true,
                ],
            ];

            $queries = [];
            $signatures = [];
            foreach ($clinicalData['subjects'] as $subject) {
                foreach ($subject['visits'] as $visit) {
                    foreach ($visit['forms'] as $form) {
                        array_push($queries, ...$form['queries']);
                        array_push($signatures, ...$form['signatures']);
                    }
                }
            }

            $audit = $auditEvents->map(fn (AuditEvent $event): array => [
                'uuid' => $event->uuid,
                'sequence_id' => $event->id,
                'occurred_at_utc' => $event->occurred_at?->utc()->toIso8601String(),
                'actor_uuid' => $event->actor_id ? ($userUuids[$event->actor_id] ?? null) : null,
                'event_type' => $event->event_type,
                'entity_type' => class_basename($event->entity_type),
                'entity_id' => $event->entity_id,
                'reason' => $event->reason,
                'payload' => $event->payload,
                'previous_hash' => $event->previous_hash,
                'event_hash' => $event->event_hash,
            ])->all();

            $hashIndex = $hashEvents->map(fn (AuditEvent $event): array => [
                'sequence_id' => $event->id,
                'event_uuid' => $event->uuid,
                'study_uuid' => $event->study_id ? ($studyUuids[$event->study_id] ?? null) : null,
                'occurred_at_utc' => $event->occurred_at?->utc()->toIso8601String(),
                'previous_hash' => $event->previous_hash,
                'event_hash' => $event->event_hash,
            ])->all();

            $counts = [
                'subjects' => count($clinicalData['subjects']),
                'visits' => collect($clinicalData['subjects'])->sum(fn (array $subject): int => count($subject['visits'])),
                'form_instances' => collect($clinicalData['subjects'])->sum(
                    fn (array $subject): int => collect($subject['visits'])->sum(fn (array $visit): int => count($visit['forms'])),
                ),
                'form_expectations' => collect($clinicalData['subjects'])->sum(
                    fn (array $subject): int => collect($subject['visits'])->sum(
                        fn (array $visit): int => count($visit['expectations'] ?? []),
                    ),
                ),
                'queries' => count($queries),
                'signatures' => count($signatures),
                'audit_events' => count($audit),
            ];

            return [
                'clinical_data' => $clinicalData,
                'queries' => $queries,
                'signatures' => $signatures,
                'audit_events' => $audit,
                'audit_hash_index' => $hashIndex,
                'counts' => $counts,
                'cutoff_audit_event_id' => $cutoff,
                'tenant_chain_cutoff_hash' => $tenantChainCutoffHash,
                'audit_event_scope' => $export->subject_id === null ? 'study' : 'subject_record_graph',
                'audit_hash_index_scope' => $export->subject_id === null ? 'tenant' : 'subject_record_graph',
            ];
        }, 3);
    }

    /**
     * A site-scoped certified copy must never inherit unrelated study audit
     * payloads. Keep only evidence whose entity belongs to the exported
     * subject record graph plus the export request itself.
     */
    private function scopeAuditEventsToSubjectGraph($query, $subjects, ClinicalExport $export): void
    {
        $entities = [];
        $remember = static function (?Model $model) use (&$entities): void {
            if ($model === null || ! $model->exists) {
                return;
            }

            $entities[$model::class][] = (string) $model->getKey();
        };

        $remember($export);
        foreach ($subjects as $subject) {
            $remember($subject);
            foreach ($subject->consents as $consent) {
                $remember($consent);
            }
            foreach ($subject->visits as $visit) {
                $remember($visit);
                foreach ($visit->formExpectations as $expectation) {
                    $remember($expectation);
                    foreach ($expectation->events as $event) {
                        $remember($event);
                    }
                }
                foreach ($visit->formInstances as $instance) {
                    $remember($instance);
                    foreach ($instance->repeatingGroupRows as $row) {
                        $remember($row);
                    }
                    foreach ($instance->ruleExecutions as $execution) {
                        $remember($execution);
                    }
                    foreach ($instance->queries as $dataQuery) {
                        $remember($dataQuery);
                    }
                    foreach ($instance->signatures as $signature) {
                        $remember($signature);
                        $remember($signature->invalidation);
                    }
                    foreach ($instance->reviews as $review) {
                        $remember($review);
                    }
                    foreach ($instance->unlockRequests as $unlockRequest) {
                        $remember($unlockRequest);
                    }
                }
            }
            foreach ($subject->safetyEvents as $safetyEvent) {
                $remember($safetyEvent);
            }
        }

        $query->where(function ($scoped) use ($entities): void {
            foreach ($entities as $entityType => $entityIds) {
                $scoped->orWhere(function ($entity) use ($entityType, $entityIds): void {
                    $entity->where('entity_type', $entityType)
                        ->whereIn('entity_id', array_values(array_unique($entityIds)));
                });
            }
        });
    }

    public function toCsv(array $clinicalData): string
    {
        $rows = [[
            'study_code', 'site_code', 'subject_key', 'visit_code', 'form_code',
            'form_version', 'instance_uuid', 'revision', 'status', 'field_path', 'value_json',
        ]];
        foreach ($clinicalData['subjects'] as $subject) {
            foreach ($subject['visits'] as $visit) {
                foreach ($visit['forms'] as $form) {
                    $flat = $this->flatten($form['data']);
                    foreach ($form['repeating_group_rows'] ?? [] as $row) {
                        // This file has no row status, so a deleted row would look like a current answer.
                        if ($row['status'] !== 'active') {
                            continue;
                        }
                        foreach ($this->flatten($row['data']) as $path => $value) {
                            $flat['groups.'.$row['group_path'].'.'.$row['uuid'].'.'.$path] = $value;
                        }
                    }
                    if ($flat === []) {
                        $flat = ['' => null];
                    }
                    foreach ($flat as $path => $value) {
                        $rows[] = [
                            $clinicalData['study']['code'], $subject['site_code'], $subject['subject_key'],
                            $visit['code'], $form['form']['code'], $form['form']['version'], $form['uuid'],
                            $form['revision'], $form['status'], $path,
                            json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                        ];
                    }
                }
            }
        }

        return $this->csv($rows);
    }

    public function auditHashIndexCsv(array $events): string
    {
        $rows = [['sequence_id', 'event_uuid', 'study_uuid', 'occurred_at_utc', 'previous_hash', 'event_hash']];
        foreach ($events as $event) {
            $rows[] = array_values($event);
        }

        return $this->csv($rows);
    }

    public function toHtml(array $clinicalData, array $counts): string
    {
        $title = $clinicalData['export']['type'] === 'subject_certified_copy'
            ? 'Certified copy uczestnika'
            : 'Kontrolowany eksport badania';
        $subjectSections = '';
        $zones = array_column($clinicalData['sites'] ?? [], 'timezone', 'code');
        foreach ($clinicalData['subjects'] as $subject) {
            $formSections = '';
            foreach ($subject['visits'] as $visit) {
                foreach ($visit['forms'] as $form) {
                    $formSections .= '<section><h4>'.$this->h($visit['code'].' / '.$form['form']['code'].' v'.$form['form']['version']).'</h4>'
                        .'<p>Status: '.$this->h($form['status']).'; rewizja: '.$this->h((string) $form['revision']).'; SHA-256: '.$this->h((string) $form['data_sha256']).'</p>'
                        .'<pre>'.$this->h(json_encode($form['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)).'</pre>'
                        .$this->groupTablesHtml($form, $zones[$subject['site_code']] ?? 'UTC').'</section>';
                }
            }
            $subjectSections .= '<article><h3>'.$this->h('Uczestnik '.$subject['subject_key']).'</h3>'
                .'<p>Ośrodek: '.$this->h($subject['site_code']).'; status: '.$this->h($subject['status']).'</p>'.$formSections.'</article>';
        }

        return '<!doctype html><html lang="pl"><head><meta charset="utf-8"><title>'.$this->h($title).'</title>'
            .'<style>body{font:14px/1.5 system-ui,sans-serif;color:#172033;max-width:1100px;margin:40px auto;padding:0 24px}h1,h2,h3,h4{color:#123c69}article,section{border:1px solid #d8e0ea;border-radius:8px;padding:16px;margin:16px 0}pre{white-space:pre-wrap;background:#f5f7fa;padding:12px;border-radius:6px}table{border-collapse:collapse}td,th{border:1px solid #d8e0ea;padding:6px 10px}</style>'
            .'</head><body><h1>'.$this->h($title).'</h1><p>Badanie '.$this->h($clinicalData['study']['code'].' / '.$clinicalData['study']['protocol_number']).'</p>'
            .'<table><tr><th>Uczestnicy</th><th>Wizyty</th><th>CRF</th><th>Query</th><th>Podpisy</th><th>Audit</th></tr><tr>'
            .'<td>'.$counts['subjects'].'</td><td>'.$counts['visits'].'</td><td>'.$counts['form_instances'].'</td><td>'.$counts['queries'].'</td><td>'.$counts['signatures'].'</td><td>'.$counts['audit_events'].'</td></tr></table>'
            .'<p>Dokument nie zawiera identity vault reference, adresów e-mail personelu, adresów IP ani user-agent.</p>'.$subjectSections.'</body></html>';
    }

    /** A printed copy shows deleted rows too, marked and with the reason. */
    private function groupTablesHtml(array $form, string $timezone): string
    {
        $html = '';
        foreach ($form['form']['schema_definition']['groups'] ?? [] as $group) {
            $html .= '<h5>'.$this->h((string) $group['label']).'</h5><table><tr><th>Nr</th>';
            foreach ($group['fields'] as $field) {
                $html .= '<th>'.$this->h($field['label'].(($field['unit'] ?? null) ? " ({$field['unit']})" : '')).'</th>';
            }
            $html .= '<th>Stan</th></tr>';
            foreach (collect($form['repeating_group_rows'] ?? [])->where('group_path', $group['path'])->sortBy('position') as $row) {
                $html .= '<tr><td>'.$this->h((string) $row['position']).'</td>';
                foreach ($group['fields'] as $field) {
                    $html .= '<td>'.$this->h(CrfFieldCatalog::display($field, data_get($row['data'], $field['path']), $timezone, 'Y-m-d H:i P')).'</td>';
                }
                $html .= '<td>'.$this->h($row['status'] === 'active'
                    ? 'aktualny, rewizja '.$row['revision']
                    : 'usunięty '.CrfFieldCatalog::localTime((string) $row['tombstoned_at'], $timezone, 'Y-m-d H:i P').', powód: '.$row['tombstone_reason']).'</td></tr>';
            }
            $html .= '</table>';
        }

        return $html;
    }

    private function subject(Subject $subject, array $userUuids): array
    {
        return [
            'uuid' => $subject->uuid,
            'subject_key' => $subject->subject_key,
            'screening_number' => $subject->screening_number,
            'randomization_number' => $subject->randomization_number,
            'site_uuid' => $subject->site->uuid,
            'site_code' => $subject->site->code,
            'status' => $this->scalar($subject->status),
            'year_month_of_birth' => $subject->year_month_of_birth?->format('Y-m'),
            'sex_at_birth' => $subject->sex_at_birth,
            'screened_at' => $subject->screened_at?->utc()->toIso8601String(),
            'enrolled_at' => $subject->enrolled_at?->utc()->toIso8601String(),
            'withdrawn_at' => $subject->withdrawn_at?->utc()->toIso8601String(),
            'consents' => $subject->consents->map(fn ($consent): array => [
                'uuid' => $consent->uuid,
                'consent_type' => $consent->consent_type,
                'document_version' => $consent->document_version,
                'document_sha256' => $consent->document_sha256,
                'status' => $consent->status,
                'method' => $consent->method,
                'decision_at' => $consent->decision_at?->utc()->toIso8601String(),
                'effective_at' => $consent->effective_at?->utc()->toIso8601String(),
                'withdrawn_at' => $consent->withdrawn_at?->utc()->toIso8601String(),
                'recorded_by_uuid' => $consent->recorded_by ? ($userUuids[$consent->recorded_by] ?? null) : null,
                'study_build_release_id' => $consent->study_build_release_id,
                'consent_requirement_id' => $consent->study_build_consent_requirement_id,
                'study_site_id' => $consent->study_site_id,
                'country_code' => $consent->country_code,
                'language_code' => $consent->language_code,
                'authentication_method' => $consent->authentication_method,
                'authenticated_at' => $consent->authenticated_at?->utc()->toIso8601String(),
                'supersedes_subject_consent_id' => $consent->supersedes_subject_consent_id,
                'decision_evidence_sha256' => $consent->decision_evidence_sha256,
            ])->all(),
            'visits' => $subject->visits->map(fn ($visit): array => [
                'uuid' => $visit->uuid,
                'code' => $visit->code,
                'name' => $visit->name,
                'sequence' => $visit->sequence,
                'visit_type' => $visit->visit_type,
                'occurrence_number' => $visit->occurrence_number,
                'schedule_source' => $visit->schedule_source,
                'schedule_definition_sha256' => $visit->schedule_definition_sha256,
                'status' => $this->scalar($visit->status),
                'window_opens_at' => $visit->window_opens_at?->format('Y-m-d'),
                'target_date' => $visit->target_date?->format('Y-m-d'),
                'window_closes_at' => $visit->window_closes_at?->format('Y-m-d'),
                'study_build' => $visit->studyBuildRelease ? [
                    'uuid' => $visit->studyBuildRelease->uuid,
                    'version' => $visit->studyBuildRelease->version,
                    'manifest_sha256' => $visit->studyBuildRelease->manifest_sha256,
                ] : null,
                'started_at' => $visit->started_at?->utc()->toIso8601String(),
                'completed_at' => $visit->completed_at?->utc()->toIso8601String(),
                'expectations' => $visit->formExpectations->map(fn ($expectation): array => [
                    'uuid' => $expectation->uuid,
                    'expectation_key' => $expectation->expectation_key,
                    'form_uuid' => $expectation->form?->uuid,
                    'required' => $expectation->required,
                    'status' => $expectation->status,
                    'window_opens_at' => $expectation->window_opens_at?->format('Y-m-d'),
                    'target_date' => $expectation->target_date?->format('Y-m-d'),
                    'window_closes_at' => $expectation->window_closes_at?->format('Y-m-d'),
                    'reason_code' => $expectation->reason_code,
                    'reason_text' => $expectation->reason_text,
                    'fulfilled_at' => $expectation->fulfilled_at?->utc()->toIso8601String(),
                    'definition_sha256' => $expectation->definition_sha256,
                    'events' => $expectation->events->map(fn ($event): array => [
                        'uuid' => $event->uuid,
                        'from_status' => $event->from_status,
                        'to_status' => $event->to_status,
                        'reason_code' => $event->reason_code,
                        'reason_text' => $event->reason_text,
                        'actor_uuid' => $event->actor_id ? ($userUuids[$event->actor_id] ?? null) : null,
                        'occurred_at' => $event->occurred_at?->utc()->toIso8601String(),
                        'evidence_sha256' => $event->evidence_sha256,
                    ])->all(),
                ])->all(),
                'forms' => $visit->formInstances->map(fn ($instance): array => [
                    'uuid' => $instance->uuid,
                    'form' => [
                        'uuid' => $instance->form->uuid,
                        'code' => $instance->form->code,
                        'name' => $instance->form->name,
                        'version' => $instance->form->version,
                        'schema_sha256' => $instance->form->schema_sha256,
                        'schema_definition' => $instance->form->schema_definition,
                    ],
                    'status' => $this->scalar($instance->status),
                    'source' => $instance->source,
                    'revision' => $instance->revision,
                    'signature_generation' => $instance->signature_generation,
                    'data_sha256' => $instance->data_sha256,
                    'study_build' => $instance->studyBuildRelease ? [
                        'uuid' => $instance->studyBuildRelease->uuid,
                        'version' => $instance->studyBuildRelease->version,
                        'manifest_sha256' => $instance->studyBuildRelease->manifest_sha256,
                    ] : null,
                    'data' => $instance->data,
                    'validation_errors' => $instance->validation_errors,
                    'completed_at' => $instance->completed_at?->utc()->toIso8601String(),
                    'signed_at' => $instance->signed_at?->utc()->toIso8601String(),
                    'locked_at' => $instance->locked_at?->utc()->toIso8601String(),
                    'repeating_group_rows' => $instance->repeatingGroupRows->map(fn ($row): array => [
                        'uuid' => $row->uuid,
                        'group_path' => $row->group_path,
                        'position' => $row->position,
                        'revision' => $row->revision,
                        'status' => $row->status,
                        'data' => $row->data,
                        'data_sha256' => $row->data_sha256,
                        'created_by_uuid' => $row->created_by ? ($userUuids[$row->created_by] ?? null) : null,
                        'last_changed_by_uuid' => $row->last_changed_by ? ($userUuids[$row->last_changed_by] ?? null) : null,
                        'tombstoned_by_uuid' => $row->tombstoned_by ? ($userUuids[$row->tombstoned_by] ?? null) : null,
                        'tombstoned_at' => $row->tombstoned_at?->utc()->toIso8601String(),
                        'tombstone_reason' => $row->tombstone_reason,
                    ])->all(),
                    'rule_executions' => $instance->ruleExecutions->map(fn ($execution): array => [
                        'uuid' => $execution->uuid,
                        'instance_revision' => $execution->instance_revision,
                        'trigger' => $execution->trigger,
                        'scope' => $execution->scope,
                        'rule_id' => $execution->rule_id,
                        'status' => $execution->status,
                        'severity' => $execution->severity,
                        'engine_version' => $execution->engine_version,
                        'input_snapshot' => $execution->input_snapshot,
                        'output_snapshot' => $execution->output_snapshot,
                        'input_sha256' => $execution->input_sha256,
                        'schema_sha256' => $execution->schema_sha256,
                        'output_sha256' => $execution->output_sha256,
                        'executed_by_uuid' => $execution->executed_by ? ($userUuids[$execution->executed_by] ?? null) : null,
                        'executed_at' => $execution->executed_at?->utc()->toIso8601String(),
                    ])->all(),
                    'reviews' => $instance->reviews->map(fn ($review): array => [
                        'uuid' => $review->uuid,
                        'review_type' => $review->review_type,
                        'field_path' => $review->field_path,
                        'revision' => $review->revision,
                        'data_sha256' => $review->data_sha256,
                        'status' => $review->status,
                        'reviewed_by_uuid' => $review->reviewed_by ? ($userUuids[$review->reviewed_by] ?? null) : null,
                        'reviewed_at' => $review->reviewed_at?->utc()->toIso8601String(),
                        'notes' => $review->notes,
                        'invalidated_at' => $review->invalidated_at?->utc()->toIso8601String(),
                        'invalidated_by_revision' => $review->invalidated_by_revision,
                    ])->all(),
                    'signatures' => $instance->signatures->map(fn ($signature): array => [
                        'uuid' => $signature->uuid,
                        'generation' => $signature->generation,
                        'signature_version' => $signature->signature_version,
                        'meaning' => $signature->meaning,
                        'statement' => $signature->statement,
                        'signer_uuid' => $signature->signer_id ? ($userUuids[$signature->signer_id] ?? null) : null,
                        'data_sha256' => $signature->data_sha256,
                        'form_schema_sha256' => $signature->form_schema_sha256,
                        'signer_uuid_snapshot' => $signature->signer_uuid_snapshot,
                        'signer_name_snapshot' => $signature->signer_name_snapshot,
                        'signer_role_snapshot' => $signature->signer_role_snapshot,
                        'signer_site_uuid_snapshot' => $signature->signer_site_uuid_snapshot,
                        'attestation_code' => $signature->attestation_code,
                        'authentication_method' => $signature->authentication_method,
                        'authenticated_at' => $signature->authenticated_at?->utc()->toIso8601String(),
                        'signed_record_sha256' => $signature->signed_record_sha256,
                        'study_build_manifest_sha256' => $signature->study_build_manifest_sha256,
                        'reason' => $signature->reason,
                        'signature_sha256' => $signature->signature_sha256,
                        'signed_at' => $signature->signed_at?->utc()->toIso8601String(),
                        'invalidated' => $signature->invalidation !== null,
                        'invalidated_at' => $signature->invalidation?->invalidated_at?->utc()->toIso8601String(),
                    ])->all(),
                    'queries' => $instance->queries->map(fn ($query): array => [
                        'uuid' => $query->uuid,
                        'form_instance_uuid' => $instance->uuid,
                        'field_path' => $query->field_path,
                        'status' => $this->scalar($query->status),
                        'question' => $query->question,
                        'response' => $query->response,
                        'opened_by_uuid' => $query->opened_by ? ($userUuids[$query->opened_by] ?? null) : null,
                        'answered_by_uuid' => $query->answered_by ? ($userUuids[$query->answered_by] ?? null) : null,
                        'resolved_by_uuid' => $query->resolved_by ? ($userUuids[$query->resolved_by] ?? null) : null,
                        'opened_at' => $query->opened_at?->utc()->toIso8601String(),
                        'answered_at' => $query->answered_at?->utc()->toIso8601String(),
                        'resolved_at' => $query->resolved_at?->utc()->toIso8601String(),
                    ])->all(),
                    'unlock_history' => $instance->unlockRequests->map(fn ($unlock): array => [
                        'uuid' => $unlock->uuid,
                        'generation' => $unlock->generation,
                        'status' => $unlock->status,
                        'requested_by_uuid' => $unlock->requested_by ? ($userUuids[$unlock->requested_by] ?? null) : null,
                        'request_reason' => $unlock->request_reason,
                        'requested_at' => $unlock->requested_at?->utc()->toIso8601String(),
                        'decided_by_uuid' => $unlock->decided_by ? ($userUuids[$unlock->decided_by] ?? null) : null,
                        'decision_reason' => $unlock->decision_reason,
                        'decided_at' => $unlock->decided_at?->utc()->toIso8601String(),
                        'new_generation' => $unlock->new_generation,
                    ])->all(),
                ])->all(),
            ])->all(),
            'safety_events' => $subject->safetyEvents->map(fn ($event): array => [
                'uuid' => $event->uuid,
                'event_number' => $event->event_number,
                'type' => $event->type,
                'term' => $event->term,
                'severity' => $event->severity,
                'serious' => $event->serious,
                'seriousness_criteria' => $event->seriousness_criteria,
                'causality' => $event->causality,
                'expectedness' => $event->expectedness,
                'outcome' => $event->outcome,
                'onset_at' => $event->onset_at?->utc()->toIso8601String(),
                'resolved_at' => $event->resolved_at?->utc()->toIso8601String(),
                'reported_at' => $event->reported_at?->utc()->toIso8601String(),
                'status' => $event->status,
                'narrative_excluded' => true,
            ])->all(),
        ];
    }

    private function flatten(mixed $value, string $prefix = ''): array
    {
        if (! is_array($value)) {
            return [$prefix => $value];
        }

        $flat = [];
        foreach ($value as $key => $item) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            $flat += $this->flatten($item, $path);
        }

        return $flat;
    }

    private function csv(array $rows): string
    {
        $stream = fopen('php://temp', 'w+');
        foreach ($rows as $row) {
            fputcsv($stream, $row, ',', '"', '');
        }
        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);

        return "\xEF\xBB\xBF".$contents;
    }

    private function scalar(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }

    private function h(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
