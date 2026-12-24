<?php

namespace Tests\Feature;

use App\Models\CrfForm;
use App\Models\CrfFormInstance;
use App\Models\DataQuery;
use App\Models\QueryEvent;
use App\Models\Study;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\SubjectVisit;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class DataQueryPostgresIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL-specific query lifecycle integrity evidence.');
        }
    }

    public function test_query_lifecycle_database_triggers_are_installed(): void
    {
        $names = collect(DB::select(<<<'SQL'
            SELECT tgname
            FROM pg_trigger
            WHERE NOT tgisinternal
              AND tgname IN ('data_queries_enforce_lifecycle', 'query_events_append_only')
            SQL))->pluck('tgname')->all();

        $this->assertEqualsCanonicalizing([
            'data_queries_enforce_lifecycle',
            'query_events_append_only',
        ], $names);
    }

    public function test_database_rejects_query_mutation_without_next_lifecycle_version(): void
    {
        [$query] = $this->queryDomain();

        $this->expectException(QueryException::class);
        DB::table('data_queries')->where('id', $query->id)->update([
            'priority' => 'high',
            'updated_at' => now(),
        ]);
    }

    public function test_database_rejects_raw_query_event_mutation(): void
    {
        [$query, $actor] = $this->queryDomain();
        $event = QueryEvent::query()->create([
            'uuid' => (string) Str::uuid(),
            'data_query_id' => $query->id,
            'event_type' => 'opened',
            'status_before' => null,
            'status_after' => 'open',
            'lifecycle_version' => 1,
            'actor_id' => $actor->id,
            'reason' => 'Initial data clarification request.',
            'details' => ['field_path' => $query->field_path],
            'occurred_at' => now(),
            'event_hash' => hash('sha256', Str::random(64)),
        ]);

        $this->expectException(QueryException::class);
        DB::table('query_events')->where('id', $event->id)->update([
            'event_type' => 'tampered',
        ]);
    }

    /** @return array{DataQuery, User} */
    private function queryDomain(): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Query PostgreSQL Integrity',
            'slug' => 'query-pg-'.Str::lower(Str::random(8)),
            'status' => 'active',
        ]);
        $actor = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Query integrity actor',
            'email' => Str::lower(Str::random(8)).'@query-pg.test',
            'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => 'member',
            'status' => 'active',
        ]);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'code' => 'QPG-'.Str::upper(Str::random(5)),
            'protocol_number' => 'QPG-PROT-'.Str::upper(Str::random(6)),
            'title' => 'Query PostgreSQL integrity study',
            'sponsor_name' => 'Query Integrity Sponsor',
            'status' => 'active',
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'code' => 'A01',
            'name' => 'A01',
            'country_code' => 'PL',
            'status' => 'active',
            'timezone' => 'Europe/Warsaw',
        ]);
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'subject_key' => 'QPG-001',
            'status' => 'active',
            'screened_at' => now(),
        ]);
        $visit = SubjectVisit::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'subject_id' => $subject->id,
            'code' => 'BASE',
            'name' => 'Baseline',
            'sequence' => 1,
            'status' => 'started',
        ]);
        $form = CrfForm::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'code' => 'QPG',
            'name' => 'Query integrity form',
            'version' => 1,
            'status' => 'published',
            'schema_definition' => [
                'version' => 'clinic-crf.v1',
                'fields' => [['path' => 'result.value', 'label' => 'Result', 'type' => 'number']],
            ],
            'schema_sha256' => hash('sha256', 'query-integrity-form'),
            'published_at' => now(),
        ]);
        $instance = CrfFormInstance::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'subject_visit_id' => $visit->id,
            'crf_form_id' => $form->id,
            'status' => 'in_progress',
            'source' => 'manual',
            'revision' => 0,
        ]);
        $query = DataQuery::query()->create([
            'uuid' => (string) Str::uuid(),
            'crf_form_instance_id' => $instance->id,
            'field_path' => 'result.value',
            'status' => 'open',
            'question' => 'Please confirm the source result value.',
            'priority' => 'normal',
            'opened_by' => $actor->id,
            'opened_at' => now(),
            'lifecycle_version' => 1,
        ]);

        return [$query, $actor];
    }
}
