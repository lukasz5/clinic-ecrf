<?php

namespace App\Services\Clinical;

use App\Enums\SubjectProcessingPurpose;
use App\Models\DeviceIncident;
use App\Models\MedicalCodingAssignment;
use App\Models\ProtocolDeviation;
use App\Models\SafetyEvent;
use App\Models\Study;
use App\Models\Subject;
use App\Models\TerminologyRelease;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Privacy\PrivacyProcessingGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MedicalCodingService
{
    private const SOURCES = [
        'safety_event' => ['class' => SafetyEvent::class, 'fields' => ['term']],
        'device_incident' => ['class' => DeviceIncident::class, 'fields' => ['description']],
        'protocol_deviation' => ['class' => ProtocolDeviation::class, 'fields' => ['description']],
    ];

    public function __construct(
        private readonly AuditTrailService $audit,
        private readonly PrivacyProcessingGuard $privacy,
    ) {}

    public function importRelease(Study $study, User $actor, array $data, ?Request $request = null): TerminologyRelease
    {
        $release = TerminologyRelease::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'standard' => $data['standard'],
            'version' => $data['version'],
            'language' => $data['language'] ?? 'en',
            'publisher' => $data['publisher'],
            'source_uri' => $data['source_uri'] ?? null,
            'content_sha256' => strtolower($data['content_sha256']),
            'license_evidence_reference' => $data['license_evidence_reference'],
            'status' => 'draft',
            'imported_by' => $actor->id,
        ]);
        $study->loadMissing('tenant');
        $this->audit->record($study->tenant, $study, $actor, 'coding.terminology_imported', $release, [
            'standard' => $release->standard,
            'version' => $release->version,
            'language' => $release->language,
            'content_sha256' => $release->content_sha256,
            'license_evidence_sha256' => hash('sha256', $data['license_evidence_reference']),
        ], 'Terminology metadata only; licensed dictionary content is external', $request);

        return $release;
    }

    public function approveRelease(TerminologyRelease $release, User $actor, string $password, ?Request $request = null): TerminologyRelease
    {
        $this->assertSignature($actor, $password);
        if ($release->imported_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Wersję terminologii musi zatwierdzić inna osoba niż importująca.']);
        }

        return DB::transaction(function () use ($release, $actor, $request): TerminologyRelease {
            $locked = TerminologyRelease::query()->lockForUpdate()->findOrFail($release->id);
            if ($locked->status !== 'draft' || $locked->imported_by === $actor->id) {
                throw ValidationException::withMessages(['approval' => 'Wersja terminologii nie oczekuje na niezależne zatwierdzenie.']);
            }
            $locked->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()]);
            $locked->loadMissing('study.tenant');
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'coding.terminology_approved', $locked, [
                'standard' => $locked->standard,
                'version' => $locked->version,
                'content_sha256' => $locked->content_sha256,
            ], 'Independent terminology metadata approval', $request);

            return $locked->fresh();
        }, 3);
    }

    public function propose(Study $study, TerminologyRelease $release, User $actor, array $data, ?Request $request = null): MedicalCodingAssignment
    {
        if ($release->study_id !== $study->id || $release->status !== 'approved' || $release->retired_at !== null) {
            throw ValidationException::withMessages(['terminology_release_id' => 'Coding wymaga zatwierdzonej, aktywnej wersji terminologii tego badania.']);
        }
        $source = $this->source($study, $data['source_type'], (int) $data['source_id'], $data['source_field']);
        $this->assertSourceProcessingAllowed($study, $source, $data['source_type']);
        $sourceTerm = $this->sourceTerm($source, $data['source_field']);

        return DB::transaction(function () use ($study, $release, $actor, $data, $sourceTerm, $request): MedicalCodingAssignment {
            $versions = MedicalCodingAssignment::query()
                ->where('study_id', $study->id)
                ->where('source_type', $data['source_type'])
                ->where('source_id', $data['source_id'])
                ->where('source_field', $data['source_field'])
                ->lockForUpdate()
                ->get();
            if ($versions->contains('status', 'proposed')) {
                throw ValidationException::withMessages(['coding' => 'Ta wartość ma już propozycję oczekującą na review.']);
            }
            $assignment = MedicalCodingAssignment::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $study->id,
                'source_type' => $data['source_type'],
                'source_id' => $data['source_id'],
                'source_field' => $data['source_field'],
                'version' => ((int) $versions->max('version')) + 1,
                'source_term' => $sourceTerm,
                'source_term_sha256' => hash('sha256', $sourceTerm),
                'terminology_release_id' => $release->id,
                'code' => $data['code'],
                'preferred_term' => $data['preferred_term'],
                'code_metadata' => $data['code_metadata'] ?? [],
                'rationale' => $data['rationale'] ?? null,
                'status' => 'proposed',
                'coded_by' => $actor->id,
            ]);
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'coding.proposed', $assignment, [
                'source_type' => $assignment->source_type,
                'source_id' => $assignment->source_id,
                'source_field' => $assignment->source_field,
                'source_term_sha256' => $assignment->source_term_sha256,
                'standard' => $release->standard,
                'terminology_version' => $release->version,
                'code' => $assignment->code,
                'version' => $assignment->version,
            ], 'Human coding proposal requires independent review', $request);

            return $assignment;
        }, 3);
    }

    public function review(MedicalCodingAssignment $assignment, User $actor, string $decision, string $password, ?Request $request = null): MedicalCodingAssignment
    {
        $assignment->loadMissing('study');
        $source = $this->source(
            $assignment->study,
            $assignment->source_type,
            (int) $assignment->source_id,
            $assignment->source_field,
        );
        $this->assertSourceProcessingAllowed($assignment->study, $source, $assignment->source_type);
        $this->assertSignature($actor, $password);
        if ($assignment->coded_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Coding musi zweryfikować inna osoba niż kodująca.']);
        }

        return DB::transaction(function () use ($assignment, $actor, $decision, $request): MedicalCodingAssignment {
            $versions = MedicalCodingAssignment::query()
                ->where('study_id', $assignment->study_id)
                ->where('source_type', $assignment->source_type)
                ->where('source_id', $assignment->source_id)
                ->where('source_field', $assignment->source_field)
                ->lockForUpdate()
                ->get();
            /** @var MedicalCodingAssignment|null $locked */
            $locked = $versions->firstWhere('id', $assignment->id);
            if (! $locked || $locked->status !== 'proposed' || $locked->coded_by === $actor->id) {
                throw ValidationException::withMessages(['approval' => 'Propozycja nie oczekuje na niezależny review.']);
            }
            $locked->terminologyRelease()->where('status', 'approved')->firstOrFail();
            if ($decision === 'approved') {
                $previous = $versions->firstWhere('status', 'approved');
                if ($previous) {
                    $previous->update(['status' => 'superseded', 'superseded_at' => now()]);
                }
            }
            $locked->update([
                'status' => $decision,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
            ]);
            $locked->loadMissing('study.tenant', 'terminologyRelease');
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'coding.reviewed', $locked, [
                'source_type' => $locked->source_type,
                'source_id' => $locked->source_id,
                'source_field' => $locked->source_field,
                'source_term_sha256' => $locked->source_term_sha256,
                'standard' => $locked->terminologyRelease->standard,
                'terminology_version' => $locked->terminologyRelease->version,
                'code' => $locked->code,
                'coding_version' => $locked->version,
                'decision' => $decision,
            ], 'Independent medical coding review', $request);

            return $locked->fresh();
        }, 3);
    }

    private function source(Study $study, string $type, int $id, string $field): Model
    {
        $definition = self::SOURCES[$type] ?? null;
        if (! $definition) {
            throw ValidationException::withMessages(['source_type' => 'Nieobsługiwany typ źródła coding.']);
        }
        $class = $definition['class'];
        if (! in_array($field, $definition['fields'], true)) {
            throw ValidationException::withMessages(['source_field' => 'Pole nie jest dozwolonym źródłem coding.']);
        }

        return $type === 'safety_event'
            ? $class::query()->whereHas('subject', fn ($query) => $query->where('study_id', $study->id))->findOrFail($id)
            : $class::query()->where('study_id', $study->id)->findOrFail($id);
    }

    private function sourceTerm(Model $source, string $field): string
    {
        $term = trim((string) $source->{$field});
        if ($term === '') {
            throw ValidationException::withMessages(['source_field' => 'Źródłowa wartość do coding jest pusta.']);
        }

        return $term;
    }

    private function assertSourceProcessingAllowed(Study $study, Model $source, string $sourceType): void
    {
        $subjectId = $source instanceof SafetyEvent
            ? $source->subject_id
            : ($source->getAttribute('subject_id') ?: null);
        if ($subjectId === null) {
            return;
        }

        $subject = Subject::query()
            ->where('study_id', $study->id)
            ->findOrFail($subjectId);

        // Coding directly required for pharmacovigilance or device vigilance
        // remains available under the safety/legal-obligation purpose. Other
        // clinical coding is ordinary research processing and is restricted.
        $purpose = in_array($sourceType, ['safety_event', 'device_incident'], true)
            ? SubjectProcessingPurpose::SafetyLegalObligation
            : SubjectProcessingPurpose::MedicalCoding;
        $this->privacy->assertSubjectProcessingAllowed($subject, $purpose);
    }

    private function assertSignature(User $actor, string $password): void
    {
        if (! Hash::check($password, $actor->password)) {
            throw ValidationException::withMessages(['password' => 'Nieprawidłowe hasło podpisu elektronicznego.']);
        }
    }
}
