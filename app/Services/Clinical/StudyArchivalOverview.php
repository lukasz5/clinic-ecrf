<?php

namespace App\Services\Clinical;

use App\Enums\StudyStatus;
use App\Models\ArchiveCheckpoint;
use App\Models\ClinicalExport;
use App\Models\RecordRetentionPolicy;
use App\Models\Study;
use App\Models\StudyArchiveRequest;
use App\Models\StudyCloseoutSnapshot;
use App\Services\DataManagement\RecordRetentionService;
use Illuminate\Support\Collection;

/**
 * What the archiving screen shows and which step comes next. It only describes
 * the study; every step keeps its own server-side gate.
 */
class StudyArchivalOverview
{
    public function __construct(
        private readonly StudyCloseoutService $closeout,
        private readonly RecordRetentionService $retention,
    ) {}

    /** @return array<string, mixed> */
    public function build(Study $study): array
    {
        $archived = $study->status === StudyStatus::Archived;
        $closed = $archived || $study->status === StudyStatus::Closed;
        $summary = $closed ? $this->closeout->latestSnapshot($study, $study->lock_generation)?->load('approval') : null;
        $policy = RecordRetentionPolicy::query()->where('study_id', $study->id)
            ->where('record_class', 'clinical_data_archive')->first();
        [$rejected, $current] = StudyArchiveRequest::query()->where('study_id', $study->id)
            ->with('requester', 'approver', 'rejecter', 'archiveCheckpoint')->latest('id')->get()
            ->partition(fn (StudyArchiveRequest $request): bool => $request->status === 'rejected');
        $request = $current->first();

        $exports = $closed
            ? ClinicalExport::query()->where('study_id', $study->id)->where('export_type', 'study_export')
                ->whereNull('subject_id')
                ->where(fn ($query) => $query->where('requested_at', '>=', $study->closed_at)->orWhere('completed_at', '>=', $study->closed_at))
                ->with('archiveCheckpoint')->latest('id')->get()
            : collect();
        $fitting = $exports->filter(fn (ClinicalExport $export): bool => $summary !== null && $this->fits($export, $study, $summary))->values();
        $usable = $request === null && $rejected->isNotEmpty()
            ? $this->afterRejection($fitting, $exports, $rejected->first())
            : $fitting;
        $checkpoint = $request->archiveCheckpoint ?? $this->bestCheckpoint($usable);
        $delegations = $this->closeout->closeoutDelegations($study);

        return [
            'archived' => $archived,
            'closed' => $closed,
            'closedWithoutSummary' => $closed && $summary?->approval === null,
            'archiveConfigured' => $this->retention->archiveConfigured(),
            'archivePolicy' => $policy,
            'archiveRequest' => $request,
            'rejectedRequests' => $rejected->values(),
            'readyExport' => $checkpoint === null ? $usable->first() : null,
            'latestExport' => $exports->first(),
            'fittingExportIds' => $fitting->pluck('id')->all(),
            'studyCheckpoint' => $checkpoint,
            'delegations' => $delegations,
            'steps' => $this->steps($archived, $closed, $policy, $usable->isNotEmpty(), $checkpoint, $request),
        ];
    }

    /** The same conditions the archive request checks, so nobody confirms a copy that cannot be used. */
    private function fits(ClinicalExport $export, Study $study, StudyCloseoutSnapshot $summary): bool
    {
        return $export->status === 'completed'
            && $export->completed_at !== null && $export->completed_at->gte($study->closed_at)
            && data_get($export->manifest, 'archive_lifecycle.lock_generation') === $study->lock_generation
            && data_get($export->manifest, 'archive_lifecycle.closeout_manifest_sha256') === $summary->manifest_sha256
            && data_get($export->manifest, 'archive_lifecycle.closeout_approval_sha256') === $summary->approval?->approval_sha256;
    }

    /**
     * An export ordered after the rejection replaces the earlier one, unless it
     * failed. Without a new export the confirmed copy is used again.
     *
     * @param  Collection<int, ClinicalExport>  $fitting
     * @param  Collection<int, ClinicalExport>  $exports
     * @return Collection<int, ClinicalExport>
     */
    private function afterRejection(Collection $fitting, Collection $exports, StudyArchiveRequest $rejected): Collection
    {
        $newer = $exports->filter(fn (ClinicalExport $export): bool => $export->status !== 'failed'
            && $export->requested_at?->gt($rejected->rejected_at) === true);

        return $newer->isEmpty() ? $fitting : $fitting->whereIn('id', $newer->pluck('id'))->values();
    }

    /** @param Collection<int, ClinicalExport> $exports */
    private function bestCheckpoint(Collection $exports): ?ArchiveCheckpoint
    {
        $checkpoints = $exports->pluck('archiveCheckpoint')->filter();

        return $checkpoints->firstWhere('status', 'worm_evidence_recorded') ?? $checkpoints->first();
    }

    /** @return list<array{key: string, title: string, hint: string, done: bool}> */
    private function steps(
        bool $archived,
        bool $closed,
        ?RecordRetentionPolicy $policy,
        bool $exported,
        ?ArchiveCheckpoint $checkpoint,
        ?StudyArchiveRequest $request,
    ): array {
        return [
            ['key' => 'close', 'title' => 'Zamknij badanie', 'hint' => 'Najpierw zablokuj bazę i zamknij badanie. Okres przechowywania możesz ustalić wcześniej.', 'done' => $closed],
            ['key' => 'policy', 'title' => 'Ustal okres przechowywania', 'hint' => $policy ? 'Okres jest zapisany. Zatwierdza go inna osoba niż ta, która go zapisała.' : 'Zapisz okres dla rodzaju „Dane kliniczne i archiwum”. Potem zatwierdza go druga osoba.', 'done' => $archived || $policy?->status === 'approved'],
            ['key' => 'export', 'title' => 'Utwórz eksport', 'hint' => 'Potrzebny jest eksport całego badania utworzony po zamknięciu.', 'done' => $archived || $exported],
            ['key' => 'copy', 'title' => 'Zapisz eksport w archiwum', 'hint' => 'Program skopiuje plik do archiwum i porówna sumy kontrolne.', 'done' => $archived || $checkpoint !== null],
            ['key' => 'confirm', 'title' => 'Potwierdź, że kopii nie można zmienić', 'hint' => 'Robi to inna osoba niż ta, która zapisała kopię w archiwum.', 'done' => $archived || $checkpoint?->status === 'worm_evidence_recorded'],
            ['key' => 'request', 'title' => 'Przygotuj wniosek o archiwizację', 'hint' => 'Wniosek łączy podsumowanie zamknięcia, eksport i potwierdzoną kopię.', 'done' => $archived || $request !== null],
            ['key' => 'approve', 'title' => 'Zatwierdź archiwizację', 'hint' => 'Wniosek zatwierdza albo odrzuca inna osoba niż ta, która go przygotowała.', 'done' => $archived],
        ];
    }
}
