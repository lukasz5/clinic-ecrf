<?php

namespace Tests\Feature;

use App\Services\Operations\ClinicalOperationalBacklog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class OperationalSweepExitCodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_privacy_sweep_fails_for_critical_backlog_and_output_is_aggregate_only(): void
    {
        config(['clinic.privacy.host.endpoint' => null]);
        $this->mock(ClinicalOperationalBacklog::class, function ($mock): void {
            $mock->shouldReceive('privacy')->once()->andReturn([
                'privacy_dead_letters' => 1,
                'overdue_privacy_requests' => 1,
                'processor_notices_overdue' => 0,
                'controller_72h_clocks_overdue' => 1,
                'critical_total' => 3,
            ]);
        });

        $this->assertSame(1, Artisan::call('clinic:privacy-operations-sweep'));
        $output = Artisan::output();
        $this->assertStringContainsString('"critical_total":3', $output);
        $this->assertStringNotContainsString('SUBJECT-PHI-001', $output);
        $this->assertStringNotContainsString('person@example.test', $output);
    }

    public function test_regulated_sweep_fails_for_critical_backlog_and_both_sweeps_succeed_when_clean(): void
    {
        config(['clinic.privacy.host.endpoint' => null]);
        $backlog = $this->mock(ClinicalOperationalBacklog::class);
        $backlog->shouldReceive('regulated')->once()->andReturn([
            'e2b_dead_letters' => 1,
            'susar_initial_ack_overdue' => 1,
            'pv_discrepancies_overdue' => 1,
            'ctis_notifications_overdue' => 0,
            'critical_total' => 3,
        ]);
        $backlog->shouldReceive('privacy')->once()->andReturn([
            'privacy_dead_letters' => 0,
            'overdue_privacy_requests' => 0,
            'processor_notices_overdue' => 0,
            'controller_72h_clocks_overdue' => 0,
            'critical_total' => 0,
        ]);
        $backlog->shouldReceive('regulated')->once()->andReturn([
            'e2b_dead_letters' => 0,
            'susar_initial_ack_overdue' => 0,
            'pv_discrepancies_overdue' => 0,
            'ctis_notifications_overdue' => 0,
            'critical_total' => 0,
        ]);

        $this->assertSame(1, Artisan::call('clinic:regulated-operations-sweep'));
        $failedOutput = Artisan::output();
        $this->assertStringContainsString('"critical_total":3', $failedOutput);
        $this->assertStringNotContainsString('SUBJECT-PHI-001', $failedOutput);

        $this->assertSame(0, Artisan::call('clinic:privacy-operations-sweep'));
        $this->assertSame(0, Artisan::call('clinic:regulated-operations-sweep'));
    }
}
