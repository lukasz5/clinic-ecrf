<?php

namespace App\Services\Operations;

use App\Models\E2bOutbox;
use App\Models\PersonalDataIncident;
use App\Models\PrivacyHostOutbox;
use App\Models\PrivacyRequest;
use App\Models\PvReconciliationItem;
use App\Models\RegulatoryNotification;
use App\Models\SusarSnapshot;
use Carbon\CarbonImmutable;

class ClinicalOperationalBacklog
{
    /**
     * Return only aggregate operational counters. No subject, case, request,
     * incident or tenant identifiers may cross this health-check boundary.
     *
     * @return array{privacy_dead_letters:int,overdue_privacy_requests:int,processor_notices_overdue:int,controller_72h_clocks_overdue:int,critical_total:int}
     */
    public function privacy(?CarbonImmutable $at = null): array
    {
        $now = $at ?? CarbonImmutable::now('UTC');
        $counts = [
            'privacy_dead_letters' => PrivacyHostOutbox::query()
                ->where('status', 'dead_letter')
                ->count(),
            'overdue_privacy_requests' => PrivacyRequest::query()
                ->whereNotIn('status', ['completed', 'rejected'])
                ->where('due_at', '<', $now)
                ->count(),
            'processor_notices_overdue' => PersonalDataIncident::query()
                ->whereNull('processor_notified_at')
                ->where('processor_notify_due_at', '<', $now)
                ->count(),
            'controller_72h_clocks_overdue' => PersonalDataIncident::query()
                ->where('authority_notification_required', true)
                ->whereNull('authority_notified_at')
                ->where('controller_72h_due_at', '<', $now)
                ->count(),
        ];

        return $counts + ['critical_total' => array_sum($counts)];
    }

    /**
     * @return array{e2b_dead_letters:int,susar_initial_ack_overdue:int,pv_discrepancies_overdue:int,ctis_notifications_overdue:int,critical_total:int}
     */
    public function regulated(?CarbonImmutable $at = null): array
    {
        $now = $at ?? CarbonImmutable::now('UTC');
        $counts = [
            'e2b_dead_letters' => E2bOutbox::query()
                ->where('status', 'dead_letter')
                ->count(),
            'susar_initial_ack_overdue' => SusarSnapshot::query()
                ->where('decision', 'susar')
                ->whereNotNull('initial_due_at')
                ->where('initial_due_at', '<', $now)
                ->whereDoesntHave('transmissions', fn ($query) => $query
                    ->where('status', 'ack')
                    ->where('ack_code', 'ACK')
                    ->whereNotNull('acknowledged_at'))
                ->count(),
            'pv_discrepancies_overdue' => PvReconciliationItem::query()
                ->where('status', 'open')
                ->whereNotNull('due_at')
                ->where('due_at', '<', $now)
                ->count(),
            'ctis_notifications_overdue' => RegulatoryNotification::query()
                ->where('status', '!=', 'accepted')
                ->where('deadline_at', '<', $now)
                ->count(),
        ];

        return $counts + ['critical_total' => array_sum($counts)];
    }
}
