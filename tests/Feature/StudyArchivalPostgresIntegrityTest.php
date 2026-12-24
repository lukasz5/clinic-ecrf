<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Services\Clinical\StudyArchiveService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class StudyArchivalPostgresIntegrityTest extends StudyArchivalWorkflowTest
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL study archival integrity tests require the PostgreSQL CI service.');
        }
    }

    public function test_postgresql_archival_integrity_triggers_are_installed(): void
    {
        $triggers = DB::table('pg_trigger')
            ->where('tgisinternal', false)
            ->pluck('tgname')
            ->all();

        $this->assertContains('study_archive_requests_integrity', $triggers);
        $this->assertContains('studies_archive_transition_guard', $triggers);
    }

    public function test_postgresql_rejects_direct_archive_request_scope_mutation(): void
    {
        $domain = $this->verifiedArchiveDomain();
        $archiveRequest = app(StudyArchiveService::class)->prepare(
            $domain['study'],
            $domain['checkpoint'],
            $domain['maker'],
            $this->password,
            'Przygotowanie żądania do testu integralności PostgreSQL.',
            $this->request($domain['maker']),
        );

        $this->expectException(QueryException::class);
        DB::table('study_archive_requests')->where('id', $archiveRequest->id)->update([
            'lock_generation' => $archiveRequest->lock_generation + 1,
        ]);
    }

    public function test_postgresql_rejects_closed_to_archived_with_pending_request(): void
    {
        $domain = $this->verifiedArchiveDomain();
        $archiveRequest = app(StudyArchiveService::class)->prepare(
            $domain['study'],
            $domain['checkpoint'],
            $domain['maker'],
            $this->password,
            'Przygotowanie pending request do testu bezpośredniego bypassu.',
            $this->request($domain['maker']),
        );

        $this->expectException(QueryException::class);
        DB::table('studies')->where('id', $domain['study']->id)->update([
            'status' => StudyStatus::Archived->value,
            'archived_at' => now(),
            'archived_by' => $domain['checker']->id,
            'study_archive_request_id' => $archiveRequest->id,
        ]);
    }
}
