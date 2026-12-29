<?php

namespace App\Services\Clinical;

use App\Models\ConsentDocument;
use App\Models\ProtocolAmendment;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProtocolAmendmentService
{
    private const TRANSITIONS = [
        'draft' => 'test',
        'test' => 'uat',
        'uat' => 'production',
    ];

    public function __construct(
        private readonly AuditTrailService $audit,
        private readonly ActiveStudyBuildGate $studyBuilds,
        private readonly StudyBuildReleaseService $buildReleases,
        private readonly StudyConfigurationGate $configuration,
    ) {}

    public function create(Study $study, array $data, User $actor, Request $request): ProtocolAmendment
    {
        return DB::transaction(function () use ($study, $data, $actor, $request): ProtocolAmendment {
            $lockedStudy = Study::query()->whereKey($study->id)->lockForUpdate()->firstOrFail();
            $lockedStudy->loadMissing('tenant');
            if ($lockedStudy->released_at === null || ! in_array($lockedStudy->status->value, ['recruiting', 'active', 'suspended'], true)) {
                throw ValidationException::withMessages([
                    'study' => 'Kontrolowana poprawka wymaga zwolnionego, niezablokowanego badania.',
                ]);
            }
            if ($lockedStudy->protocolAmendments()->whereIn('status', ['draft', 'test', 'uat'])->exists()) {
                throw ValidationException::withMessages([
                    'amendment' => 'Najpierw zakończ istniejącą poprawkę w toku.',
                ]);
            }
            $baseBuild = $this->studyBuilds->assertActive($lockedStudy);

            $toVersion = (int) $data['to_version'];
            if ($toVersion !== $lockedStudy->protocol_version + 1) {
                throw ValidationException::withMessages([
                    'to_version' => 'Kolejna wersja protokołu musi być dokładnie o jeden większa od wersji produkcyjnej.',
                ]);
            }

            $document = null;
            if ((bool) ($data['requires_reconsent'] ?? false)) {
                $document = ConsentDocument::query()
                    ->where('study_id', $lockedStudy->id)
                    ->where('status', 'approved')
                    ->where('requires_reconsent', true)
                    ->find($data['consent_document_id'] ?? null);
                if (! $document) {
                    throw ValidationException::withMessages([
                        'consent_document_id' => 'Re-consent wymaga zatwierdzonego dokumentu tego badania oznaczonego jako wymagający ponownej zgody.',
                    ]);
                }
            }

            $baseSnapshot = $this->currentSnapshot($lockedStudy);
            $proposedSnapshot = $data['proposed_snapshot'];
            if (($proposedSnapshot['protocol_number'] ?? null) !== $lockedStudy->protocol_number
                || (int) ($proposedSnapshot['protocol_version'] ?? 0) !== $toVersion
                || trim((string) ($proposedSnapshot['title'] ?? '')) === '') {
                throw ValidationException::withMessages([
                    'proposed_snapshot' => 'Snapshot musi zachować numer protokołu oraz zawierać docelową wersję i tytuł.',
                ]);
            }
            $diff = $this->diff($baseSnapshot, $proposedSnapshot);
            if ($diff === []) {
                throw ValidationException::withMessages([
                    'proposed_snapshot' => 'Poprawka musi zawierać co najmniej jedną rzeczywistą zmianę względem wersji produkcyjnej.',
                ]);
            }

            $amendment = ProtocolAmendment::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $lockedStudy->id,
                'base_study_build_release_id' => $baseBuild?->id,
                'sequence' => ((int) $lockedStudy->protocolAmendments()->max('sequence')) + 1,
                'from_version' => $lockedStudy->protocol_version,
                'to_version' => $toVersion,
                'title' => $data['title'],
                'summary' => $data['summary'],
                'base_snapshot' => $baseSnapshot,
                'proposed_snapshot' => $proposedSnapshot,
                'diff' => $diff,
                'impact_analysis' => $data['impact_analysis'],
                'risk_level' => $data['risk_level'],
                'requires_reconsent' => (bool) ($data['requires_reconsent'] ?? false),
                'reconsent_due_days' => $data['reconsent_due_days'] ?? 30,
                'consent_document_id' => $document?->id,
                'status' => 'draft',
                'created_by' => $actor->id,
            ]);
            $this->audit->record($lockedStudy->tenant, $lockedStudy, $actor, 'protocol_amendment.created', $amendment, [
                'sequence' => $amendment->sequence,
                'from_version' => $amendment->from_version,
                'to_version' => $amendment->to_version,
                'risk_level' => $amendment->risk_level,
                'requires_reconsent' => $amendment->requires_reconsent,
                'base_study_build_uuid' => $baseBuild?->uuid,
                'changed_paths' => array_column($diff, 'path'),
            ], 'Controlled protocol change initiated', $request);

            return $amendment->fresh();
        }, 3);
    }

    public function transition(ProtocolAmendment $amendment, string $targetStatus, User $actor, string $reason, Request $request, ?string $password = null): ProtocolAmendment
    {
        return DB::transaction(function () use ($amendment, $targetStatus, $actor, $reason, $request, $password): ProtocolAmendment {
            $locked = ProtocolAmendment::query()->whereKey($amendment->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('consentDocument', 'targetStudyBuildRelease');
            $study = Study::query()->whereKey($locked->study_id)->lockForUpdate()->firstOrFail();
            $this->configuration->assertOpen($study);
            $study->loadMissing('tenant');
            $locked->setRelation('study', $study);
            $expectedTarget = self::TRANSITIONS[$locked->status] ?? null;
            $fromStatus = $locked->status;
            if ($targetStatus !== $expectedTarget) {
                throw ValidationException::withMessages([
                    'status' => 'Dozwolone jest tylko przejście '.$locked->status.' → '.($expectedTarget ?? 'brak dalszych etapów').'.',
                ]);
            }
            if ($study->protocol_version !== $locked->from_version) {
                throw ValidationException::withMessages([
                    'protocol_version' => 'Wersja produkcyjna zmieniła się od utworzenia poprawki. Wymagana jest nowa analiza wpływu.',
                ]);
            }
            if (in_array($targetStatus, ['uat', 'production'], true) && $locked->created_by === $actor->id) {
                throw ValidationException::withMessages([
                    'approver' => 'Autor poprawki nie może zatwierdzić UAT ani wdrożenia produkcyjnego.',
                ]);
            }
            if ($targetStatus === 'production' && ! Hash::check((string) $password, $actor->password)) {
                throw ValidationException::withMessages([
                    'password' => 'Wdrożenie produkcyjne wymaga poprawnego ponownego uwierzytelnienia.',
                ]);
            }

            $targetBuild = $locked->targetStudyBuildRelease;
            if ($targetStatus === 'production'
                && ($this->studyBuilds->required() || $locked->base_study_build_release_id !== null)) {
                if (! $targetBuild
                    || $targetBuild->study_id !== $study->id
                    || $targetBuild->protocol_amendment_id !== $locked->id
                    || $targetBuild->status !== 'approved'
                    || $targetBuild->protocol_version !== $locked->to_version
                    || $study->active_study_build_release_id !== $locked->base_study_build_release_id) {
                    throw ValidationException::withMessages([
                        'study_build' => 'Wdrożenie poprawki wymaga zatwierdzonego builda docelowego oraz niezmienionego builda bazowego.',
                    ]);
                }
                $this->studyBuilds->assertManifestIntegrity($targetBuild);
            }

            $changes = ['status' => $targetStatus];
            if ($targetStatus === 'test') {
                $changes += ['test_approved_by' => $actor->id, 'tested_at' => now()];
            } elseif ($targetStatus === 'uat') {
                $changes += ['uat_approved_by' => $actor->id, 'uat_approved_at' => now()];
            } else {
                if ($locked->requires_reconsent && (! $locked->consentDocument || $locked->consentDocument->status !== 'approved')) {
                    throw ValidationException::withMessages([
                        'consent_document_id' => 'Wdrożenie blokuje brak aktywnego zatwierdzonego dokumentu re-consent.',
                    ]);
                }
                $changes += ['production_approved_by' => $actor->id, 'production_at' => now()];
            }
            $locked->update($changes);

            $createdTasks = 0;
            if ($targetStatus === 'production') {
                $snapshot = $locked->proposed_snapshot;
                $study->update([
                    'protocol_version' => $locked->to_version,
                    'title' => $snapshot['title'],
                    'phase' => $snapshot['phase'] ?? null,
                    'therapeutic_area' => $snapshot['therapeutic_area'] ?? null,
                    'settings' => $snapshot['settings'] ?? [],
                ]);
                if ($targetBuild) {
                    $this->buildReleases->activate(
                        $targetBuild,
                        $actor,
                        'Protocol amendment '.$locked->uuid.' promoted to production',
                        $request,
                        $locked,
                    );
                }
                if ($locked->requires_reconsent) {
                    $createdTasks = $this->createReconsentWorklist($locked);
                }
            }

            $this->audit->record($study->tenant, $study, $actor, 'protocol_amendment.transitioned', $locked, [
                'from_status' => $fromStatus,
                'to_status' => $targetStatus,
                'protocol_version' => $targetStatus === 'production' ? $locked->to_version : $locked->from_version,
                'reconsent_tasks_created' => $createdTasks,
                'target_study_build_uuid' => $targetBuild?->uuid,
            ], $reason, $request);

            return $locked->fresh();
        }, 3);
    }

    private function currentSnapshot(Study $study): array
    {
        $latest = $study->protocolAmendments()
            ->where('status', 'production')
            ->orderByDesc('to_version')
            ->first();
        if ($latest) {
            return $latest->proposed_snapshot;
        }

        return [
            'protocol_number' => $study->protocol_number,
            'protocol_version' => $study->protocol_version,
            'title' => $study->title,
            'phase' => $study->phase,
            'therapeutic_area' => $study->therapeutic_area,
            'settings' => $study->settings ?? [],
        ];
    }

    private function diff(array $before, array $after): array
    {
        $beforeFlat = $this->flatten($before);
        $afterFlat = $this->flatten($after);
        $paths = array_values(array_unique([...array_keys($beforeFlat), ...array_keys($afterFlat)]));
        sort($paths);

        $changes = [];
        foreach ($paths as $path) {
            $oldExists = array_key_exists($path, $beforeFlat);
            $newExists = array_key_exists($path, $afterFlat);
            $old = $oldExists ? $beforeFlat[$path] : null;
            $new = $newExists ? $afterFlat[$path] : null;
            if ($oldExists === $newExists && $old === $new) {
                continue;
            }
            $changes[] = [
                'path' => $path,
                'operation' => ! $oldExists ? 'add' : (! $newExists ? 'remove' : 'replace'),
                'before' => $old,
                'after' => $new,
            ];
        }

        return $changes;
    }

    private function flatten(array $data, string $prefix = ''): array
    {
        $flat = [];
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value) && $value !== []) {
                $flat += $this->flatten($value, $path);
            } else {
                $flat[$path] = $value;
            }
        }

        return $flat;
    }

    private function createReconsentWorklist(ProtocolAmendment $amendment): int
    {
        $subjects = Subject::query()
            ->where('study_id', $amendment->study_id)
            ->whereIn('status', ['enrolled', 'active', 'randomized'])
            ->lockForUpdate()
            ->get();
        $dueAt = now()->addDays($amendment->reconsent_due_days);

        foreach ($subjects as $subject) {
            $assignee = StudyMembership::query()
                ->where('study_id', $amendment->study_id)
                ->where('study_site_id', $subject->study_site_id)
                ->where('role', 'study_coordinator')
                ->where('is_active', true)
                ->get()
                ->first(fn (StudyMembership $membership): bool => $membership->hasCurrentTraining() && $membership->hasCurrentAccessReview())
                ?->user_id;
            $amendment->reconsentTasks()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $amendment->study_id,
                'subject_id' => $subject->id,
                'consent_document_id' => $amendment->consent_document_id,
                'status' => 'pending',
                'due_at' => $dueAt,
                'assigned_to' => $assignee,
            ]);
        }

        return $subjects->count();
    }
}
