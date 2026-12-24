<?php

namespace Tests\Feature;

use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\Study;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\AuditEventChainHash;
use App\Services\Audit\AuditTrailService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuditChainInsertGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_service_appends_database_verified_storage_chain(): void
    {
        [$tenant, $actor, $study] = $this->domain('verified');
        $request = Request::create('/audit', 'POST', server: [
            'REMOTE_ADDR' => '192.0.2.30',
            'HTTP_USER_AGENT' => 'Clinic Agent / "zażółć", v2',
        ]);
        $service = app(AuditTrailService::class);

        $first = $service->record(
            $tenant,
            $study,
            $actor,
            'audit.storage_verified',
            'subject:001',
            ['note' => 'Zażółć gęślą jaźń', 'nested' => ['b' => 2, 'a' => 1]],
            'Powód z "cudzysłowem", przecinkiem',
            $request,
        )->fresh();
        $second = $service->record(
            $tenant,
            $study,
            null,
            'audit.storage_verified_second',
            'subject:001',
        )->fresh();

        $ciphertext = $first->getRawOriginal('payload');
        $this->assertSame(AuditEventChainHash::VERSION, $first->hash_version);
        $this->assertSame(
            AuditEventChainHash::payloadCipherHash($ciphertext),
            $first->payload_cipher_sha256,
        );
        $this->assertSame($first->event_hash, $second->previous_hash);
        $this->assertSame(2, app(AuditChainVerifier::class)->verify($tenant)['checked']);
        $this->assertTrue(app(AuditChainVerifier::class)->verify($tenant)['valid']);
        $this->assertDatabaseGuardExists();
    }

    public function test_raw_insert_cannot_opt_into_legacy_unverified_hashing(): void
    {
        [$tenant] = $this->domain('legacy');

        $this->expectException(QueryException::class);
        DB::table('audit_events')->insert([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'event_type' => 'raw.legacy',
            'entity_type' => 'external',
            'entity_id' => 'legacy',
            'occurred_at' => now('UTC')->format('Y-m-d H:i:s'),
            'event_hash' => str_repeat('a', 64),
        ]);
    }

    public function test_raw_insert_with_forged_event_hash_is_rejected(): void
    {
        [$tenant, $actor, $study] = $this->domain('forged');
        $row = $this->validRawRow($tenant, $study, $actor, 'raw.forged');
        $row['event_hash'] = str_repeat('f', 64);

        $this->expectException(QueryException::class);
        DB::table('audit_events')->insert($row);
    }

    public function test_raw_insert_with_valid_hash_but_stale_chain_tail_is_rejected(): void
    {
        [$tenant, $actor, $study] = $this->domain('stale');
        app(AuditTrailService::class)->record($tenant, $study, $actor, 'audit.head', 'head');
        $row = $this->validRawRow($tenant, $study, $actor, 'raw.stale');
        $row['previous_hash'] = null;
        $row['event_hash'] = AuditEventChainHash::hash($row);

        $this->expectException(QueryException::class);
        DB::table('audit_events')->insert($row);
    }

    public function test_raw_insert_with_cross_tenant_actor_is_rejected_even_when_hash_is_valid(): void
    {
        [$tenant, , $study] = $this->domain('scope-a');
        [, $foreignActor] = $this->domain('scope-b');
        $row = $this->validRawRow($tenant, $study, $foreignActor, 'raw.cross_tenant_actor');

        $this->expectException(QueryException::class);
        DB::table('audit_events')->insert($row);
    }

    public function test_raw_insert_with_cross_tenant_study_is_rejected_even_when_hash_is_valid(): void
    {
        [$tenant, $actor] = $this->domain('study-a');
        [, , $foreignStudy] = $this->domain('study-b');
        $row = $this->validRawRow($tenant, $foreignStudy, $actor, 'raw.cross_tenant_study');

        $this->expectException(QueryException::class);
        DB::table('audit_events')->insert($row);
    }

    public function test_raw_insert_is_accepted_only_when_scope_tail_and_storage_hash_are_valid(): void
    {
        [$tenant, $actor, $study] = $this->domain('raw-valid');
        $row = $this->validRawRow($tenant, $study, $actor, 'raw.valid');

        DB::table('audit_events')->insert($row);

        $event = AuditEvent::query()->sole();
        $this->assertSame($row['event_hash'], $event->event_hash);
        $this->assertSame(['raw' => 'valid'], $event->payload);
        $this->assertTrue(app(AuditChainVerifier::class)->verify($tenant)['valid']);
    }

    public function test_verifier_fail_closes_when_storage_valid_ciphertext_cannot_be_decrypted(): void
    {
        [$tenant, $actor, $study] = $this->domain('raw-invalid-cipher');
        $row = $this->validRawRow($tenant, $study, $actor, 'raw.invalid_cipher');
        $row['payload'] = 'not-a-laravel-encrypted-payload';
        $row['payload_cipher_sha256'] = AuditEventChainHash::payloadCipherHash($row['payload']);
        $row['event_hash'] = AuditEventChainHash::hash($row);

        DB::table('audit_events')->insert($row);

        $result = app(AuditChainVerifier::class)->verify($tenant);
        $this->assertFalse($result['valid']);
        $this->assertSame('event_hash_mismatch', $result['reason']);
    }

    /** @return array{Tenant, User, Study} */
    private function domain(string $suffix): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => "Audit {$suffix}",
            'slug' => "audit-{$suffix}-".Str::lower(Str::random(5)),
            'status' => 'active',
        ]);
        $actor = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => "Audit {$suffix}",
            'email' => "audit-{$suffix}-".Str::lower(Str::random(5)).'@example.test',
            'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => TenantRole::TenantAdmin,
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'code' => 'AUD-'.Str::upper(Str::random(5)),
            'protocol_number' => 'AUD-PROT-'.Str::upper(Str::random(6)),
            'title' => "Audit {$suffix}",
            'phase' => 'III',
            'sponsor_name' => 'Audit Sponsor',
            'status' => 'draft',
            'created_by' => $actor->id,
        ]);

        return [$tenant, $actor, $study];
    }

    /** @return array<string, mixed> */
    private function validRawRow(
        Tenant $tenant,
        Study $study,
        User $actor,
        string $eventType,
    ): array {
        $payloadModel = new AuditEvent(['payload' => ['raw' => 'valid']]);
        $ciphertext = $payloadModel->getAttributes()['payload'];
        $row = [
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'study_id' => $study->id,
            'actor_id' => $actor->id,
            'event_type' => $eventType,
            'entity_type' => 'external',
            'entity_id' => 'raw:001',
            'reason' => 'controlled raw append',
            'payload' => $ciphertext,
            'ip_address' => '198.51.100.8',
            'user_agent' => 'Raw audit test / v2',
            'occurred_at' => now('UTC')->format('Y-m-d H:i:s'),
            'previous_hash' => AuditEvent::query()
                ->where('tenant_id', $tenant->id)
                ->latest('id')
                ->value('event_hash'),
            'hash_version' => AuditEventChainHash::VERSION,
            'payload_cipher_sha256' => AuditEventChainHash::payloadCipherHash($ciphertext),
        ];
        $row['event_hash'] = AuditEventChainHash::hash($row);

        return $row;
    }

    private function assertDatabaseGuardExists(): void
    {
        $exists = DB::getDriverName() === 'pgsql'
            ? DB::table('pg_trigger')->where('tgname', 'audit_events_chain_insert_guard')->exists()
            : DB::table('sqlite_master')
                ->where('type', 'trigger')
                ->where('name', 'audit_events_chain_insert_guard')
                ->exists();

        $this->assertTrue($exists);
    }
}
