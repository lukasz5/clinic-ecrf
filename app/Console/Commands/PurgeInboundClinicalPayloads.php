<?php

namespace App\Console\Commands;

use App\Models\InboundClinicalMessage;
use App\Services\Audit\AuditTrailService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PurgeInboundClinicalPayloads extends Command
{
    protected $signature = 'clinic:purge-inbound-payloads {--limit=500} {--dry-run}';

    protected $description = 'Purge expired encrypted integration payloads while retaining evidence metadata and audit events.';

    public function handle(AuditTrailService $audit): int
    {
        $limit = max(1, min(5000, (int) $this->option('limit')));
        $query = InboundClinicalMessage::query()
            ->whereNotNull('payload')
            ->where('legal_hold', false)
            ->whereDoesntHave('integration.study.legalHolds', fn ($holds) => $holds
                ->where('status', 'active')->where('scope_type', 'study'))
            ->whereDoesntHave('reconciliations.subject.legalHolds', fn ($holds) => $holds
                ->where('status', 'active'))
            ->whereNotNull('purge_after')
            ->where('purge_after', '<=', now())
            ->orderBy('id')
            ->limit($limit);

        if ($this->option('dry-run')) {
            $this->info('Eligible payloads: '.$query->count());

            return self::SUCCESS;
        }

        $purged = 0;
        DB::transaction(function () use ($query, $audit, &$purged): void {
            foreach ($query->lockForUpdate()->get() as $message) {
                $message->loadMissing('integration.tenant', 'integration.study');
                $message->update([
                    'payload' => null,
                    'payload_purged_at' => now(),
                    'status' => 'payload_purged',
                ]);
                $audit->record(
                    $message->integration->tenant,
                    $message->integration->study,
                    null,
                    'integration.payload_purged',
                    $message,
                    [
                        'message_uuid' => $message->uuid,
                        'payload_sha256' => $message->payload_sha256,
                        'legal_hold' => false,
                    ],
                    'Configured staging retention elapsed',
                );
                $purged++;
            }
        }, 3);

        $this->info("Purged payloads: {$purged}");

        return self::SUCCESS;
    }
}
