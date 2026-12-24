<?php

namespace App\Console\Commands;

use App\Models\ArchiveCheckpoint;
use App\Models\ClinicalExport;
use App\Models\InboundClinicalMessage;
use App\Models\LegalHold;
use Illuminate\Console\Command;

class RetentionReviewCommand extends Command
{
    protected $signature = 'clinic:retention-review {--study=} {--json}';

    protected $description = 'Build a non-destructive worklist of retention, WORM and legal-hold actions.';

    public function handle(): int
    {
        $studyId = $this->option('study');
        $messages = InboundClinicalMessage::query()
            ->when($studyId, fn ($query) => $query->whereHas('integration', fn ($integration) => $integration->where('study_id', $studyId)))
            ->where('legal_hold', false)
            ->whereDoesntHave('integration.study.legalHolds', fn ($holds) => $holds
                ->where('status', 'active')->where('scope_type', 'study'))
            ->whereDoesntHave('reconciliations.subject.legalHolds', fn ($holds) => $holds
                ->where('status', 'active'))
            ->whereNull('payload_purged_at')->whereNotNull('purge_after')->where('purge_after', '<=', now())->count();
        $expiredExports = ClinicalExport::query()
            ->when($studyId, fn ($query) => $query->where('study_id', $studyId))
            ->where('status', 'completed')->whereNotNull('expires_at')->where('expires_at', '<=', now())
            ->doesntHave('archiveCheckpoint')->count();
        $pendingWorm = ArchiveCheckpoint::query()
            ->when($studyId, fn ($query) => $query->where('study_id', $studyId))
            ->where('status', 'pending_worm_evidence')->count();
        $retentionDue = ArchiveCheckpoint::query()
            ->when($studyId, fn ($query) => $query->where('study_id', $studyId))
            ->where('legal_hold', false)
            ->whereDoesntHave('study.legalHolds', fn ($holds) => $holds->where('status', 'active'))
            ->whereNotNull('retention_until')->where('retention_until', '<=', now())->count();
        $activeHolds = LegalHold::query()
            ->when($studyId, fn ($query) => $query->where('study_id', $studyId))
            ->where('status', 'active')->count();

        $result = [
            'checked_at' => now('UTC')->toIso8601String(),
            'study_filter' => $studyId,
            'due_inbound_payload_purge' => $messages,
            'expired_unarchived_exports' => $expiredExports,
            'archive_checkpoints_awaiting_worm_evidence' => $pendingWorm,
            'archive_checkpoints_due_for_disposition_review' => $retentionDue,
            'active_legal_holds' => $activeHolds,
            'destructive_actions_performed' => false,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->table(['Worklist', 'Count'], collect($result)->except(['checked_at', 'study_filter', 'destructive_actions_performed'])->map(fn ($count, $name) => [$name, $count])->values()->all());
            $this->info('No records were destroyed. Disposition always requires a separate controlled decision.');
        }

        return self::SUCCESS;
    }
}
