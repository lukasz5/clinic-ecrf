<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\TenantRole;
use App\Models\ArchiveCheckpoint;
use App\Models\ClinicalExport;
use App\Models\Study;
use App\Models\StudyArchiveRequest;
use App\Models\StudyMembership;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\StudyArchiveService;
use App\Services\Clinical\StudyBuildReleaseService;
use App\Services\Clinical\StudyCloseoutService;
use App\Services\Clinical\StudyLifecycleService;
use App\Services\DataManagement\ClinicalExportService;
use App\Services\DataManagement\RecordRetentionService;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class StudyArchivalWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected string $password = 'Archive!Password2026';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'pgsql') {
            $transactionStartedAt = DB::selectOne('SELECT CURRENT_TIMESTAMP AS started_at')->started_at;

            // RefreshDatabase wraps the test in a transaction. PostgreSQL CURRENT_TIMESTAMP
            // remains fixed at that transaction's start, so keep fixture timestamps just behind it.
            $this->travelTo(Carbon::parse($transactionStartedAt)->subSecond());
        }
    }

    public function test_closed_study_is_archived_only_after_independent_reauthenticated_approval(): void
    {
        $domain = $this->verifiedArchiveDomain();

        $this->actingAs($domain['maker'])->get(route('studies.retention', $domain['study']))
            ->assertOk()->assertSee('Następny krok: przygotuj wniosek o archiwizację');

        $this->actingAs($domain['maker'])->post(route('studies.archive-requests.store', $domain['study']), [
            'archive_checkpoint_id' => $domain['checkpoint']->id,
            'password' => $this->password,
            'reason' => 'Kontrolowane przekazanie zamkniętego badania do archiwum długoterminowego.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $archiveRequest = StudyArchiveRequest::query()->firstOrFail();
        $this->assertSame('pending', $archiveRequest->status);
        $this->assertSame($domain['study']->lock_generation, $archiveRequest->lock_generation);
        $this->assertSame($domain['checkpoint']->id, $archiveRequest->archive_checkpoint_id);
        $this->assertSame(
            hash('sha256', CanonicalJson::encode($archiveRequest->evidence_manifest)),
            $archiveRequest->request_sha256,
        );
        $this->assertSame(StudyStatus::Closed, $domain['study']->fresh()->status);
        $this->actingAs($domain['checker'])->get(route('studies.retention', $domain['study']))
            ->assertOk()->assertSee($archiveRequest->uuid);

        $this->actingAs($domain['maker'])->post(route('study-archive-requests.approve', $archiveRequest), [
            'password' => $this->password,
            'attestation' => 'Potwierdzam kompletność i integralność technicznych dowodów archiwizacji.',
        ])->assertRedirect()->assertSessionHasErrors('checker');
        $this->assertSame('pending', $archiveRequest->fresh()->status);

        $this->actingAs($domain['checker'])->post(route('study-archive-requests.approve', $archiveRequest), [
            'password' => 'wrong-password',
            'attestation' => 'Potwierdzam kompletność i integralność technicznych dowodów archiwizacji.',
        ])->assertRedirect()->assertSessionHasErrors('password');

        $this->actingAs($domain['checker'])->post(route('study-archive-requests.approve', $archiveRequest), [
            'password' => $this->password,
            'attestation' => 'Niezależnie zweryfikowałem closeout, eksport i podpisany receipt WORM.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $study = $domain['study']->fresh();
        $archiveRequest->refresh();
        $this->assertSame(StudyStatus::Archived, $study->status);
        $this->assertSame('approved', $archiveRequest->status);
        $this->assertSame($domain['checker']->id, $study->archived_by);
        $this->assertSame($archiveRequest->id, $study->study_archive_request_id);
        $this->assertNotNull($study->archived_at);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $archiveRequest->approval_sha256);
        $this->assertDatabaseHas('audit_events', ['study_id' => $study->id, 'event_type' => 'study.archive_requested']);
        $this->assertDatabaseHas('audit_events', ['study_id' => $study->id, 'event_type' => 'study.archive_approved']);
        $this->assertDatabaseHas('audit_events', ['study_id' => $study->id, 'event_type' => 'study.archived']);
    }

    public function test_pending_or_unbound_worm_evidence_cannot_prepare_archival(): void
    {
        $domain = $this->closedDomain();
        [$export, $checkpoint] = $this->stageArchive($domain, false);

        $this->actingAs($domain['maker'])->post(route('studies.archive-requests.store', $domain['study']), [
            'archive_checkpoint_id' => $checkpoint->id,
            'password' => $this->password,
            'reason' => 'Próba archiwizacji bez kompletnego provider receipt musi zostać odrzucona.',
        ])->assertRedirect()->assertSessionHasErrors('archive_checkpoint');

        $this->assertSame('completed', $export->fresh()->status);
        $this->assertSame('pending_worm_evidence', $checkpoint->fresh()->status);
        $this->assertDatabaseCount('study_archive_requests', 0);
        $this->assertSame(StudyStatus::Closed, $domain['study']->fresh()->status);
    }

    public function test_database_rejects_direct_closed_to_archived_transition_without_approved_request(): void
    {
        $domain = $this->closedDomain();

        $this->expectException(QueryException::class);
        DB::table('studies')->where('id', $domain['study']->id)->update([
            'status' => StudyStatus::Archived->value,
            'archived_at' => now(),
            'archived_by' => $domain['checker']->id,
        ]);
    }

    public function test_database_rejects_direct_self_approval_of_archive_request(): void
    {
        $domain = $this->verifiedArchiveDomain();
        $archiveRequest = app(StudyArchiveService::class)->prepare(
            $domain['study'],
            $domain['checkpoint'],
            $domain['maker'],
            $this->password,
            'Przygotowanie żądania do negatywnego testu maker-checker w bazie danych.',
            $this->request($domain['maker']),
        );

        $this->expectException(QueryException::class);
        DB::table('study_archive_requests')->where('id', $archiveRequest->id)->update([
            'status' => 'approved',
            'approved_by' => $domain['maker']->id,
            'authentication_method' => 'password_reauthentication',
            'authenticated_at' => now(),
            'attestation' => 'Fałszywe zatwierdzenie przez tego samego użytkownika.',
            'approval_sha256' => str_repeat('a', 64),
            'approved_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_database_rejects_same_tenant_nonmember_as_archive_maker(): void
    {
        $domain = $this->verifiedArchiveDomain();
        $nonmember = $this->user($domain['tenant'], 'archive-nonmember-maker');

        $this->expectException(QueryException::class);
        DB::table('study_archive_requests')->insert(
            $this->rawPendingArchiveRequest($domain, $nonmember),
        );
    }

    public function test_database_rejects_same_tenant_nonmember_as_archive_checker(): void
    {
        $domain = $this->verifiedArchiveDomain();
        $archiveRequest = app(StudyArchiveService::class)->prepare(
            $domain['study'],
            $domain['checkpoint'],
            $domain['maker'],
            $this->password,
            'Przygotowanie żądania do negatywnego testu delegacji checker w bazie danych.',
            $this->request($domain['maker']),
        );
        $nonmember = $this->user($domain['tenant'], 'archive-nonmember-checker');

        $this->expectException(QueryException::class);
        DB::table('study_archive_requests')->where('id', $archiveRequest->id)->update(
            $this->rawApproval($nonmember),
        );
    }

    public function test_database_revalidates_linked_export_before_archive_approval(): void
    {
        $domain = $this->verifiedArchiveDomain();
        $archiveRequest = app(StudyArchiveService::class)->prepare(
            $domain['study'],
            $domain['checkpoint'],
            $domain['maker'],
            $this->password,
            'Przygotowanie żądania do negatywnego testu rewalidacji mutable evidence.',
            $this->request($domain['maker']),
        );
        DB::table('clinical_exports')->where('id', $archiveRequest->clinical_export_id)->update([
            'status' => 'failed',
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('study_archive_requests')->where('id', $archiveRequest->id)->update(
            $this->rawApproval($domain['checker']),
        );
    }

    public function test_a_rejected_request_makes_room_for_a_new_one_and_stays_as_evidence(): void
    {
        $domain = $this->verifiedArchiveDomain();
        $archives = app(StudyArchiveService::class);
        $first = $this->pendingRequest($domain, 'Wniosek z błędnym uzasadnieniem.');
        $before = $first->fresh()->getAttributes();

        $this->actingAs($domain['maker'])->post(route('study-archive-requests.reject', $first), [
            'password' => $this->password, 'reason' => 'Autor chce odrzucić własny wniosek.',
        ])->assertSessionHasErrors('checker');
        $this->actingAs($domain['checker'])->post(route('study-archive-requests.reject', $first), [
            'password' => 'wrong-password', 'reason' => 'Uzasadnienie jest nieprawdziwe.',
        ])->assertSessionHasErrors('password');
        $this->assertSame('pending', $first->fresh()->status);

        $this->actingAs($domain['checker'])->post(route('study-archive-requests.reject', $first), [
            'password' => $this->password, 'reason' => 'Uzasadnienie jest nieprawdziwe.',
        ])->assertSessionHasNoErrors();
        $first->refresh();
        $this->assertSame(['rejected', $domain['checker']->id, 'Uzasadnienie jest nieprawdziwe.', null], [
            $first->status, $first->rejected_by, $first->rejection_reason, $first->approved_by,
        ]);
        $decision = array_flip(['status', 'rejected_by', 'rejected_at', 'rejection_reason', 'authentication_method', 'authenticated_at', 'updated_at']);
        $this->assertSame(array_diff_key($before, $decision), array_diff_key($first->getAttributes(), $decision));
        $this->assertSame(StudyStatus::Closed, $domain['study']->fresh()->status);
        $this->assertDatabaseHas('audit_events', ['study_id' => $domain['study']->id, 'event_type' => 'study.archive_rejected', 'entity_id' => (string) $first->id]);

        foreach (['approve' => 'attestation', 'reject' => 'reason'] as $decision => $field) {
            $this->actingAs($domain['checker'])->post(route('study-archive-requests.'.$decision, $first), [
                'password' => $this->password, $field => 'Druga decyzja w sprawie tego samego wniosku.',
            ])->assertSessionHasErrors(['archive' => 'Ten wniosek jest już odrzucony. Przygotuj nowy.']);
        }

        $second = $this->pendingRequest($domain, 'Wniosek z poprawnym uzasadnieniem.');
        $study = $archives->approve($second, $domain['checker'], $this->password, 'Sprawdzono eksport i potwierdzenie archiwum.', $this->request($domain['checker']));
        $this->assertSame(StudyStatus::Archived, $study->status);
        $this->assertSame($second->id, $study->study_archive_request_id);
        $this->assertSame('rejected', $first->fresh()->status);
        $this->assertDatabaseRefuses(fn () => $this->rejectDirectly($second, $domain['checker']));
    }

    public function test_a_request_whose_export_is_no_longer_valid_can_still_be_rejected(): void
    {
        $domain = $this->verifiedArchiveDomain();
        $archiveRequest = $this->pendingRequest($domain);
        DB::table('clinical_exports')->where('id', $archiveRequest->clinical_export_id)->update(['status' => 'failed', 'updated_at' => now()]);

        app(StudyArchiveService::class)->reject($archiveRequest, $domain['checker'], $this->password, 'Eksport jest uszkodzony.', $this->request($domain['checker']));
        $this->assertSame('rejected', $archiveRequest->fresh()->status);
    }

    public function test_approval_says_when_the_author_of_the_request_lost_the_role(): void
    {
        $domain = $this->verifiedArchiveDomain();
        $author = $this->user($domain['tenant'], 'archive-author');
        $membership = StudyMembership::query()->where('user_id', $domain['maker']->id)->firstOrFail()->replicate(['uuid']);
        $membership->fill(['user_id' => $author->id])->save();
        $archiveRequest = $this->pendingRequest(['maker' => $author] + $domain);
        $membership->update(['is_active' => false]);

        $this->actingAs($domain['checker'])->post(route('study-archive-requests.approve', $archiveRequest), [
            'password' => $this->password, 'attestation' => 'Sprawdzono eksport i potwierdzenie archiwum.',
        ])->assertRedirect()->assertSessionHasErrors(['archive' => 'Osoba, która przygotowała wniosek, nie ma już wymaganej roli, szkolenia albo aktywnego konta. Odrzuć ten wniosek i przygotuj nowy.']);
        $this->actingAs($domain['checker'])->post(route('study-archive-requests.reject', $archiveRequest), [
            'password' => $this->password, 'reason' => 'Autor wniosku nie pracuje już przy badaniu.',
        ])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $archiveRequest->fresh()->status);
    }

    public function test_database_guards_the_rejection_of_an_archive_request(): void
    {
        $domain = $this->verifiedArchiveDomain();
        $archiveRequest = $this->pendingRequest($domain);
        $checker = $domain['checker'];
        $nonmember = $this->user($domain['tenant'], 'archive-nonmember-rejecter');

        foreach ([
            fn () => $this->rejectDirectly($archiveRequest, $domain['maker']),
            fn () => $this->rejectDirectly($archiveRequest, $nonmember),
            fn () => $this->rejectDirectly($archiveRequest, $checker, ['rejection_reason' => ' ']),
            fn () => $this->rejectDirectly($archiveRequest, $checker, ['authentication_method' => null]),
            fn () => $this->rejectDirectly($archiveRequest, $checker, ['rejected_at' => null]),
            fn () => $this->rejectDirectly($archiveRequest, $checker, ['reason' => 'Zmienione uzasadnienie wniosku']),
            fn () => $this->rejectDirectly($archiveRequest, $checker, ['request_sha256' => str_repeat('a', 64)]),
            fn () => $this->rejectDirectly($archiveRequest, $checker, ['approved_by' => $checker->id]),
            fn () => DB::table('study_archive_requests')->where('id', $archiveRequest->id)->update(['rejection_reason' => 'Powód bez decyzji']),
            fn () => DB::table('study_archive_requests')->where('id', $archiveRequest->id)
                ->update(['rejected_by' => $checker->id, 'rejected_at' => now()] + $this->rawApproval($checker)),
            fn () => DB::table('study_archive_requests')->insert($this->rawPendingArchiveRequest($domain, $domain['maker'])),
        ] as $attempt) {
            $this->assertDatabaseRefuses($attempt);
        }
        $this->assertSame('pending', $archiveRequest->fresh()->status);

        $this->assertSame(1, $this->rejectDirectly($archiveRequest, $checker));
        foreach ([
            fn () => $this->rejectDirectly($archiveRequest, $checker),
            fn () => DB::table('study_archive_requests')->where('id', $archiveRequest->id)->update(['status' => 'pending']),
            fn () => DB::table('study_archive_requests')->where('id', $archiveRequest->id)->update($this->rawApproval($checker)),
            fn () => DB::table('study_archive_requests')->where('id', $archiveRequest->id)->delete(),
        ] as $attempt) {
            $this->assertDatabaseRefuses($attempt);
        }
    }

    public function test_the_rejection_migration_keeps_requests_and_refuses_to_lose_a_rejected_one(): void
    {
        $domain = $this->verifiedArchiveDomain();
        $archiveRequest = $this->pendingRequest($domain);
        $before = $archiveRequest->fresh()->getAttributes();
        $guards = $this->archiveGuards();
        $migration = require database_path('migrations/2026_12_29_000020_allow_rejected_archive_requests.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('study_archive_requests', 'rejected_by'));
        $this->assertNotSame($guards, $this->archiveGuards());
        $this->assertDatabaseRefuses(fn () => DB::table('study_archive_requests')->where('id', $archiveRequest->id)->update(['status' => 'rejected']));
        $this->assertDatabaseRefuses(fn () => DB::table('study_archive_requests')->where('id', $archiveRequest->id)->update($this->rawApproval($domain['maker'])));

        $migration->up();
        $this->assertSame($guards, $this->archiveGuards());
        $this->assertEquals($before, $archiveRequest->fresh()->getAttributes());
        $this->assertSame(1, $this->rejectDirectly($archiveRequest, $domain['checker']));

        try {
            $migration->down();
            $this->fail('A rejected request is evidence and cannot be dropped.');
        } catch (RuntimeException) {
            $this->assertSame('rejected', $archiveRequest->fresh()->status);
        }
    }

    /** @return array<string, string> */
    private function archiveGuards(): array
    {
        $guards = DB::getDriverName() === 'pgsql'
            ? DB::select("SELECT tgname AS name, pg_get_triggerdef(oid) AS definition FROM pg_trigger WHERE NOT tgisinternal AND tgrelid = 'study_archive_requests'::regclass")
            : DB::select("SELECT name, sql AS definition FROM sqlite_master WHERE type = 'trigger' AND tbl_name = 'study_archive_requests'");

        return collect($guards)->pluck('definition', 'name')->sortKeys()->all();
    }

    protected function pendingRequest(array $domain, string $reason = 'Wniosek przygotowany do testu odrzucenia.'): StudyArchiveRequest
    {
        return app(StudyArchiveService::class)->prepare(
            $domain['study'], $domain['checkpoint'], $domain['maker'], $this->password, $reason, $this->request($domain['maker']),
        );
    }

    /** @param array<string, mixed> $changes */
    protected function rejectDirectly(StudyArchiveRequest $archiveRequest, User $by, array $changes = []): int
    {
        return DB::table('study_archive_requests')->where('id', $archiveRequest->id)->update($changes + [
            'status' => 'rejected',
            'rejected_by' => $by->id,
            'rejected_at' => now(),
            'rejection_reason' => 'Odrzucenie zapisane wprost w bazie',
            'authentication_method' => 'password_reauthentication',
            'authenticated_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** The savepoint keeps the PostgreSQL transaction of the test usable after a refusal. */
    protected function assertDatabaseRefuses(Closure $attempt): void
    {
        try {
            DB::transaction($attempt);
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The database accepted a change it has to refuse.');
    }

    /** @return array<string, mixed> */
    protected function verifiedArchiveDomain(): array
    {
        $domain = $this->closedDomain();
        [, $checkpoint] = $this->stageArchive($domain, true);
        $domain['checkpoint'] = $checkpoint;

        return $domain;
    }

    /** @return array<string, mixed> */
    protected function closedDomain(): array
    {
        Storage::fake('local');
        config()->set('clinic.release.require_active_study_build', true);
        config()->set('clinic.archive.disk', 'local');
        $keypair = sodium_crypto_sign_keypair();
        config()->set('clinic.archive.provider_id', 'configured-worm-adapter');
        config()->set('clinic.archive.receipt_public_key', base64_encode(
            sodium_crypto_sign_publickey($keypair),
        ));

        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Archival workflow tenant',
            'slug' => 'archive-'.Str::lower(Str::random(8)),
            'status' => 'active',
        ]);
        $maker = $this->user($tenant, 'archive-maker');
        $checker = $this->user($tenant, 'archive-checker');
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'code' => 'ARCH-'.Str::upper(Str::random(5)),
            'protocol_number' => 'ARCH-P-'.Str::upper(Str::random(6)),
            'title' => 'Controlled archival transition study',
            'sponsor_name' => 'Sponsor',
            'status' => StudyStatus::Active,
            'protocol_version' => 1,
            'released_at' => now()->subMonth(),
            'released_by' => $checker->id,
            'created_by' => $maker->id,
        ]);
        $this->membership($study, $maker, 'data_manager');
        $this->membership($study, $checker, 'sponsor_admin');
        $request = $this->request($maker);
        $retention = app(RecordRetentionService::class);
        $policy = $retention->createPolicy($study, [
            'record_class' => 'clinical_data_archive',
            'retention_years' => 25,
            'disposition_action' => 'review_then_destroy',
            'worm_required' => true,
        ], $maker, $request);
        $retention->approvePolicy($policy, $checker, $this->password, $this->request($checker));

        $builds = app(StudyBuildReleaseService::class);
        $build = $builds->generate($study, $maker, $this->request($maker));
        $builds->approve($build, $checker, $this->password, $this->request($checker));
        $study->refresh();

        $closeout = app(StudyCloseoutService::class);
        $snapshot = $closeout->prepare(
            $study,
            $maker,
            $this->password,
            'Przygotowanie kompletnego closeout evidence przed database lock i zamknięciem.',
            $this->request($maker),
        );
        $closeout->approve(
            $snapshot,
            $checker,
            $this->password,
            'Niezależnie potwierdzam kompletność closeout snapshot i reconstruction package.',
            $this->request($checker),
        );
        $study->refresh()->update([
            'status' => StudyStatus::DatabaseLocked,
            'lock_generation' => 1,
            'database_locked_at' => now(),
            'database_locked_by' => $checker->id,
        ]);
        $study = app(StudyLifecycleService::class)->close(
            $study->fresh(),
            $checker,
            $this->password,
            'Formalne zamknięcie badania po zatwierdzonym closeout i database lock.',
            $this->request($checker),
        );

        return [
            'tenant' => $tenant,
            'maker' => $maker,
            'checker' => $checker,
            'study' => $study,
            'policy' => $policy->fresh(),
            'receipt_secret_key' => sodium_crypto_sign_secretkey($keypair),
        ];
    }

    /** @param array<string, mixed> $domain
     * @return array{ClinicalExport, ArchiveCheckpoint}
     */
    protected function stageArchive(array $domain, bool $verify): array
    {
        $exports = app(ClinicalExportService::class);
        $export = $exports->requestStudy($domain['study'], $domain['maker'], $this->request($domain['maker']))->fresh();
        if ($export->status !== 'completed') {
            $export = $exports->build($export);
        }
        $this->assertSame('clinic-study-archive-binding.v1', data_get($export->manifest, 'archive_lifecycle.contract'));
        $this->assertSame($domain['study']->lock_generation, data_get($export->manifest, 'archive_lifecycle.lock_generation'));

        $retention = app(RecordRetentionService::class);
        $checkpoint = $retention->stageArchive($export, $domain['maker'], $this->request($domain['maker']));
        if (! $verify) {
            return [$export, $checkpoint];
        }

        $retentionUntil = now()->addYears(26)->startOfSecond();
        $payload = [
            'archive_checkpoint_uuid' => $checkpoint->uuid,
            'artifact_sha256' => $checkpoint->artifact_sha256,
            'manifest_sha256' => $checkpoint->manifest_sha256,
            'object_key_sha256' => hash('sha256', $checkpoint->object_key),
            'provider_id' => 'configured-worm-adapter',
            'provider_receipt_id' => 'receipt-'.Str::lower(Str::random(12)),
            'object_version_id' => 'object-version-'.Str::lower(Str::random(12)),
            'object_lock_mode' => 'COMPLIANCE',
            'retention_until' => $retentionUntil->copy()->utc()->toIso8601String(),
        ];
        $checkpoint = $retention->recordWormEvidence($checkpoint, [
            'worm_provider' => $payload['provider_id'],
            'provider_receipt_id' => $payload['provider_receipt_id'],
            'object_version_id' => $payload['object_version_id'],
            'provider_signature' => base64_encode(sodium_crypto_sign_detached(
                CanonicalJson::encode($payload),
                $domain['receipt_secret_key'],
            )),
            'object_lock_mode' => 'COMPLIANCE',
            'retention_until' => $retentionUntil,
            'password' => $this->password,
        ], $domain['checker'], $this->request($domain['checker']));

        return [$export, $checkpoint];
    }

    protected function user(Tenant $tenant, string $name): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => $name,
            'email' => $name.'-'.Str::lower(Str::random(6)).'@example.test',
            'password' => $this->password,
            'tenant_role' => TenantRole::Member,
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
    }

    protected function membership(Study $study, User $user, string $role): StudyMembership
    {
        return StudyMembership::query()->create([
            'study_id' => $study->id,
            'user_id' => $user->id,
            'role' => $role,
            'is_active' => true,
            'training_confirmed_at' => now()->subDay(),
            'training_expires_at' => now()->addYear(),
            'last_access_reviewed_at' => now()->subDay(),
            'access_review_due_at' => now()->addYear(),
        ]);
    }

    /** @param array<string, mixed> $domain
     * @return array<string, mixed>
     */
    protected function rawPendingArchiveRequest(array $domain, User $maker): array
    {
        $study = $domain['study'];
        $checkpoint = $domain['checkpoint'];
        $export = ClinicalExport::query()->findOrFail($checkpoint->clinical_export_id);
        $snapshot = DB::table('study_closeout_snapshots')
            ->where('study_id', $study->id)
            ->where('lock_generation', $study->lock_generation)
            ->firstOrFail();
        $approval = DB::table('study_closeout_approvals')
            ->where('study_closeout_snapshot_id', $snapshot->id)
            ->firstOrFail();
        $requestedAt = now();

        return [
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $study->tenant_id,
            'study_id' => $study->id,
            'study_closeout_snapshot_id' => $snapshot->id,
            'record_retention_policy_id' => $domain['policy']->id,
            'clinical_export_id' => $export->id,
            'archive_checkpoint_id' => $checkpoint->id,
            'lock_generation' => $study->lock_generation,
            'status' => 'pending',
            'closeout_manifest_sha256' => $snapshot->manifest_sha256,
            'closeout_approval_sha256' => $approval->approval_sha256,
            'export_artifact_sha256' => $export->artifact_sha256,
            'export_manifest_sha256' => $checkpoint->manifest_sha256,
            'provider_signature_sha256' => $checkpoint->provider_signature_sha256,
            'evidence_manifest' => json_encode(['contract' => 'raw-db-integrity-test'], JSON_THROW_ON_ERROR),
            'request_sha256' => str_repeat('a', 64),
            'reason' => 'Bezpośrednia próba wstawienia żądania przez użytkownika bez delegacji.',
            'requested_by' => $maker->id,
            'requested_at' => $requestedAt,
            'created_at' => $requestedAt,
            'updated_at' => $requestedAt,
        ];
    }

    /** @return array<string, mixed> */
    protected function rawApproval(User $checker): array
    {
        $decisionAt = now();

        return [
            'status' => 'approved',
            'approved_by' => $checker->id,
            'authentication_method' => 'password_reauthentication',
            'authenticated_at' => $decisionAt,
            'attestation' => 'Bezpośrednia próba zatwierdzenia w negatywnym teście integralności bazy.',
            'approval_sha256' => str_repeat('b', 64),
            'approved_at' => $decisionAt,
            'updated_at' => $decisionAt,
        ];
    }

    protected function request(User $user): Request
    {
        $request = Request::create('/test', 'POST');
        $request->setUserResolver(fn (): User => $user);

        return $request;
    }
}
