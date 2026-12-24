<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DeviceRegulatoryPostgresIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_postgres_registers_device_regulatory_lifecycle_and_append_only_triggers(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL trigger catalog assertion.');
        }

        $names = DB::table('pg_trigger')
            ->where('tgisinternal', false)
            ->pluck('tgname')
            ->all();

        foreach ([
            'regulated_plan_versions_lifecycle',
            'regulated_plan_endpoints_append_only',
            'regulated_plan_jurisdictions_append_only',
            'regulated_artifacts_append_only',
            'regulated_submissions_lifecycle',
            'regulated_submission_artifacts_append_only',
            'regulated_submission_receipts_append_only',
        ] as $trigger) {
            $this->assertContains($trigger, $names);
        }
    }
}
