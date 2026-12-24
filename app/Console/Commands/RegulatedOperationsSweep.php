<?php

namespace App\Console\Commands;

use App\Models\RegulatoryClockEvent;
use App\Models\RegulatoryNotification;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Operations\ClinicalOperationalBacklog;
use App\Services\Regulated\E2bOutboxService;
use App\Services\Regulated\RegulatedProfileService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RegulatedOperationsSweep extends Command
{
    protected $signature = 'clinic:regulated-operations-sweep';

    protected $description = 'Escalate overdue CTIS companions, sweep E2B leases, and report regulated overdue work.';

    public function handle(
        E2bOutboxService $outbox,
        AuditTrailService $audit,
        RegulatedProfileService $profiles,
        ClinicalOperationalBacklog $backlog,
    ): int {
        $deadLettered = $outbox->sweepExpiredLeases();
        $accessExpired = $profiles->expireDueGrants();
        $ctisEscalated = $this->escalateOverdueCtis($audit);
        $now = CarbonImmutable::now('UTC');
        $critical = $backlog->regulated($now);

        $summary = [
            'checked_at' => $now->toIso8601String(),
            'ctis_critical_escalations_created' => $ctisEscalated,
            'e2b_dead_lettered' => $deadLettered,
            'regulated_access_grants_expired' => $accessExpired,
        ] + $critical;
        if (! $this->getOutput()->isQuiet()) {
            $this->line(json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }

        return $critical['critical_total'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function escalateOverdueCtis(AuditTrailService $audit): int
    {
        return DB::transaction(function () use ($audit): int {
            $now = CarbonImmutable::now('UTC');
            $query = RegulatoryNotification::query()
                ->where('deadline_at', '<=', $now)
                ->where('status', '!=', 'accepted')
                ->whereDoesntHave('clockEvents', fn ($events) => $events
                    ->where('event_type', 'escalated')
                    ->where('escalation_level', 'critical'))
                ->orderBy('deadline_at')
                ->orderBy('id');
            if (DB::getDriverName() === 'pgsql') {
                $query->lock('for update skip locked');
            } else {
                $query->lockForUpdate();
            }

            $count = 0;
            foreach ($query->get() as $notification) {
                $notification->loadMissing('study.tenant');
                $sequence = ((int) $notification->clockEvents()->max('sequence')) + 1;
                $payload = [
                    'contract' => 'clinic-ctis-overdue-escalation.v1',
                    'notification_uuid' => $notification->uuid,
                    'sequence' => $sequence,
                    'event_type' => 'escalated',
                    'escalation_level' => 'critical',
                    'deadline_at' => $notification->deadline_at->toIso8601String(),
                    'occurred_at' => $now->toIso8601String(),
                    'actor_id' => null,
                ];
                $event = RegulatoryClockEvent::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'notification_id' => $notification->id,
                    'sequence' => $sequence,
                    'event_type' => 'escalated',
                    'escalation_level' => 'critical',
                    'notes' => 'Automatic critical escalation after the immutable CTIS companion deadline.',
                    'actor_id' => null,
                    'occurred_at' => $now,
                    'payload_sha256' => hash('sha256', CanonicalJson::encode($payload)),
                ]);
                $audit->record($notification->study->tenant, $notification->study, null, 'ctr.notification_overdue_escalated', $event, [
                    'reference_number' => $notification->reference_number,
                    'deadline_at' => $notification->deadline_at->toIso8601String(),
                    'escalation_level' => 'critical',
                    'clock_event_sha256' => $event->payload_sha256,
                    'automatic_submission' => false,
                ], 'Scheduled overdue escalation only; no CTIS API submission');
                $count++;
            }

            return $count;
        }, 3);
    }
}
