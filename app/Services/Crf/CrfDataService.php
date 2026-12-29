<?php

namespace App\Services\Crf;

use App\Enums\FormStatus;
use App\Enums\SubjectStatus;
use App\Models\CrfFormInstance;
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
use Illuminate\Validation\ValidationException;

class CrfDataService
{
    public function __construct(
        private readonly AuditTrailService $audit,
        private readonly DataReviewService $reviews,
        private readonly SoftFreezeService $softFreezes,
        private readonly ActiveStudyBuildGate $studyBuilds,
        private readonly ActiveConsentGate $consents,
        private readonly VisitExpectationService $expectations,
        private readonly CrfRuleExecutionService $ruleExecutions,
        private readonly CrfRecordSnapshotService $snapshots,
    ) {}

    public function save(CrfFormInstance $instance, array $data, int $expectedRevision, ?string $reason, User $actor, Request $request): CrfFormInstance
    {
        $instance->loadMissing('visit');

        return DB::transaction(function () use ($instance, $data, $expectedRevision, $reason, $actor, $request): CrfFormInstance {
            $subject = Subject::query()->whereKey($instance->visit->subject_id)->lockForUpdate()->firstOrFail();
            $locked = CrfFormInstance::query()->whereKey($instance->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('form', 'visit.subject.study.tenant');
            $this->softFreezes->assertInstanceWritable($locked);
            $build = $this->studyBuilds->assertInstance($locked);

            $subject->loadMissing('study', 'site');
            if ($build !== null) {
                $this->consents->assertActive(
                    $subject,
                    'main_icf',
                    $subject->consentLanguage(),
                );
            }

            if ($build !== null) {
                $this->expectations->assertCompletable($locked);
            }

            if ($locked->visit->subject_id !== $subject->id
                || (! $subject->allowsClinicalDataCollection() && ! $subject->allowsCorrectionOf($locked))) {
                throw ValidationException::withMessages([
                    'consent' => 'Zapis nowych danych wymaga aktywnej zgody głównej i aktywnego statusu uczestnika.',
                ]);
            }
            if ($locked->revision !== $expectedRevision) {
                throw ValidationException::withMessages(['expected_revision' => 'Dane zostały zmienione w innej sesji. Odśwież formularz.']);
            }
            if (in_array($locked->status, [FormStatus::Signed, FormStatus::Locked], true)) {
                throw ValidationException::withMessages(['status' => 'Podpisany lub zablokowany formularz nie może być edytowany.']);
            }

            $before = $locked->data ?? [];
            if ($locked->revision > 0 && trim((string) $reason) === '') {
                throw ValidationException::withMessages(['reason' => 'Powód zmiany jest wymagany przy korekcie istniejących danych.']);
            }

            $evaluation = $this->ruleExecutions->evaluate($locked, $data);
            $data = $evaluation['data'];
            $errors = $evaluation['errors'];
            $canonical = CanonicalJson::encode($this->snapshots->snapshot($locked, $data));
            if (strlen($canonical) > (int) config('clinic.crf.max_payload_bytes')) {
                throw ValidationException::withMessages(['data' => 'Dane formularza przekraczają dopuszczalny rozmiar.']);
            }
            $hash = hash('sha256', $canonical);
            $locked->update([
                'status' => FormStatus::InProgress,
                'revision' => $locked->revision + 1,
                'data' => $data,
                'data_sha256' => $hash,
                'validation_errors' => $errors,
                'last_changed_by' => $actor->id,
                'started_at' => $locked->started_at ?? now(),
            ]);
            $this->ruleExecutions->persist(
                $locked,
                $locked->revision,
                'save',
                $actor,
                $evaluation['executions'],
            );
            $this->reviews->invalidateAfterDataChange($locked, $expectedRevision, $actor, $request);

            $this->audit->record(
                $locked->visit->subject->study->tenant,
                $locked->visit->subject->study,
                $actor,
                $expectedRevision === 0 ? 'crf.data_created' : 'crf.data_changed',
                $locked,
                [
                    'revision_before' => $expectedRevision,
                    'revision_after' => $locked->revision,
                    'old_value' => $before,
                    'new_value' => $data,
                    'validation_errors' => $errors,
                    'source' => $locked->source,
                    'request_id' => $request->headers->get('X-Request-Id'),
                ],
                $reason,
                $request,
            );

            return $locked->fresh(['form', 'queries']);
        }, 3);
    }

    /**
     * A form is completed when every edit check passes. The one exception is a
     * participant who withdrew consent: missing answers can no longer be
     * collected, so a stated reason closes the form with its open checks kept.
     */
    public function complete(CrfFormInstance $instance, User $actor, Request $request, ?string $incompleteReason = null): CrfFormInstance
    {
        $result = DB::transaction(function () use ($instance, $actor, $request, $incompleteReason): array {
            $locked = CrfFormInstance::query()->whereKey($instance->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('form', 'visit.subject.study.tenant');
            $this->softFreezes->assertInstanceWritable($locked);
            $build = $this->studyBuilds->assertInstance($locked);
            $subject = $locked->visit->subject;
            if ($build !== null) {
                $this->consents->assertCoversExistingRecord($subject);
                $this->expectations->assertCompletable($locked);
            }
            $withdrawn = $subject->status === SubjectStatus::Withdrawn;
            if ($withdrawn && $locked->revision === 0) {
                throw ValidationException::withMessages([
                    'status' => 'Uczestnik wycofał zgodę, a formularz jest pusty. Oznacz go jako niedotyczący i podaj powód.',
                ]);
            }
            $evaluation = $this->ruleExecutions->evaluate($locked, $locked->data ?? []);
            $errors = $evaluation['errors'];
            if (CanonicalJson::encode($evaluation['data']) !== CanonicalJson::encode($locked->data ?? [])) {
                $errors['data'][] = 'Przed ukończeniem zapisz ponownie formularz, aby utrwalić aktualne kalkulacje pochodne.';
            }

            $gapReason = $withdrawn ? trim((string) $incompleteReason) : '';
            if ($errors !== [] && $gapReason === '') {
                $locked->update(['validation_errors' => $errors]);
                $this->ruleExecutions->persist($locked, $locked->revision, 'complete', $actor, $evaluation['executions']);

                return ['instance' => $locked->fresh(), 'errors' => $errors];
            }
            if ($locked->queries()->whereIn('status', ['open', 'answered'])->exists()) {
                throw ValidationException::withMessages(['queries' => 'Zapytania do danych bez rozstrzygnięcia blokują ukończenie formularza.']);
            }
            if (in_array($locked->status, [FormStatus::Signed, FormStatus::Locked], true)) {
                throw ValidationException::withMessages(['status' => 'Formularz jest już podpisany lub zablokowany.']);
            }

            $canonical = CanonicalJson::encode($this->snapshots->snapshot($locked));
            $locked->update([
                'status' => FormStatus::Completed,
                'data' => $locked->data ?? [],
                'data_sha256' => hash('sha256', $canonical),
                'completed_at' => now(),
                'validation_errors' => $errors,
            ]);
            $this->ruleExecutions->persist($locked, $locked->revision, 'complete', $actor, $evaluation['executions']);
            if ($build !== null) {
                $this->expectations->fulfill($locked, $actor, $request);
            }
            $this->audit->record(
                $locked->visit->subject->study->tenant,
                $locked->visit->subject->study,
                $actor,
                'crf.completed',
                $locked,
                [
                    'revision' => $locked->revision,
                    'data_sha256' => $locked->data_sha256,
                    ...($errors === [] ? [] : ['open_checks_after_withdrawal' => array_keys($errors)]),
                ],
                $errors === [] ? 'All edit checks passed' : $gapReason,
                $request,
            );

            return ['instance' => $locked->fresh(), 'errors' => []];
        }, 3);

        if ($result['errors'] !== []) {
            throw ValidationException::withMessages(['data' => 'Formularz zawiera błędy walidacji.']);
        }

        return $result['instance'];
    }

    public function lock(CrfFormInstance $instance, User $actor, string $reason, Request $request): CrfFormInstance
    {
        return DB::transaction(function () use ($instance, $actor, $reason, $request): CrfFormInstance {
            $locked = CrfFormInstance::query()->whereKey($instance->id)->lockForUpdate()->firstOrFail();
            $this->softFreezes->assertInstanceWritable($locked);
            $this->studyBuilds->assertInstance($locked);
            if ($locked->status !== FormStatus::Signed) {
                throw ValidationException::withMessages(['status' => 'Tylko podpisany formularz może zostać zablokowany.']);
            }
            if ($locked->queries()->whereIn('status', ['open', 'answered'])->exists()) {
                throw ValidationException::withMessages(['queries' => 'Zapytania do danych bez rozstrzygnięcia blokują zamknięcie formularza.']);
            }
            if (config('clinic.release.require_data_management_signature_before_lock')
                && ! $locked->signatures()
                    ->where('generation', $locked->signature_generation)
                    ->where('meaning', 'data_management_approval')
                    ->exists()) {
                throw ValidationException::withMessages(['signature' => 'Przed blokadą wymagane jest zatwierdzenie menedżera danych.']);
            }
            $locked->loadMissing('visit.subject.study.tenant');
            $locked->update(['status' => FormStatus::Locked, 'locked_at' => now()]);
            $this->audit->record(
                $locked->visit->subject->study->tenant,
                $locked->visit->subject->study,
                $actor,
                'crf.locked',
                $locked,
                ['revision' => $locked->revision, 'data_sha256' => $locked->data_sha256],
                $reason,
                $request,
            );

            return $locked->fresh();
        }, 3);
    }
}
