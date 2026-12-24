<?php

namespace App\Services\Clinical;

use App\Enums\StudyRole;
use App\Models\AccessReviewCampaign;
use App\Models\AccessReviewItem;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AccessReviewService
{
    public function __construct(
        private readonly AuditTrailService $audit,
        private readonly ClinicalAccessService $access,
    ) {}

    public function open(Study $study, array $data, User $actor, Request $request): AccessReviewCampaign
    {
        return DB::transaction(function () use ($study, $data, $actor, $request): AccessReviewCampaign {
            $study = Study::query()->whereKey($study->id)->lockForUpdate()->firstOrFail();
            $this->access->assertStudy($actor, $study, 'study.manage');
            $study->loadMissing('tenant');
            if ($study->accessReviewCampaigns()->where('status', 'open')->exists()) {
                throw ValidationException::withMessages(['campaign' => 'Badanie ma już otwartą kampanię recertyfikacji.']);
            }
            $memberships = $study->memberships()->where('is_active', true)->lockForUpdate()->get();
            if ($memberships->isEmpty()) {
                throw ValidationException::withMessages(['memberships' => 'Brak aktywnych delegacji do recertyfikacji.']);
            }

            $campaign = $study->accessReviewCampaigns()->create([
                'uuid' => (string) Str::uuid(),
                'name' => $data['name'],
                'period_start' => $data['period_start'],
                'period_end' => $data['period_end'],
                'due_at' => $data['due_at'],
                'next_review_due_at' => $data['next_review_due_at'],
                'status' => 'open',
                'created_by' => $actor->id,
                'opened_at' => now(),
            ]);
            foreach ($memberships as $membership) {
                $campaign->items()->create([
                    'study_id' => $study->id,
                    'study_membership_id' => $membership->id,
                    'snapshot_role' => $membership->role->value,
                    'snapshot_study_site_id' => $membership->study_site_id,
                    'snapshot_active' => $membership->is_active,
                    'snapshot_training_expires_at' => $membership->training_expires_at,
                    'decision' => 'pending',
                ]);
            }
            $this->audit->record($study->tenant, $study, $actor, 'access_review.opened', $campaign, [
                'name' => $campaign->name,
                'memberships' => $memberships->count(),
                'due_at' => $campaign->due_at->toIso8601String(),
                'next_review_due_at' => $campaign->next_review_due_at->toIso8601String(),
            ], 'Periodic study access recertification opened', $request);

            return $campaign->fresh('items');
        }, 3);
    }

    public function decide(AccessReviewItem $item, array $data, User $actor, Request $request): AccessReviewItem
    {
        $seed = AccessReviewItem::query()->with('campaign:id,study_id')->findOrFail($item->id);

        return DB::transaction(function () use ($seed, $data, $actor, $request): AccessReviewItem {
            // All membership decisions in a study serialize on its parent row.
            // This prevents two concurrent revocations from both observing a
            // different "last" Sponsor Admin and also serializes completion.
            $study = Study::query()->whereKey($seed->campaign->study_id)->lockForUpdate()->firstOrFail();
            $this->access->assertStudy($actor, $study, 'study.manage');
            $campaign = AccessReviewCampaign::query()->whereKey($seed->access_review_campaign_id)->lockForUpdate()->firstOrFail();
            $campaign->setRelation('study', $study->loadMissing('tenant'));
            $item = AccessReviewItem::query()->whereKey($seed->id)->lockForUpdate()->firstOrFail();
            $item->setRelation('campaign', $campaign);
            $item->loadMissing('membership.user');
            if ($campaign->status !== 'open' || $item->decision !== 'pending') {
                throw ValidationException::withMessages(['decision' => 'Ta pozycja recertyfikacji nie oczekuje na decyzję.']);
            }
            if ($item->membership->user_id === $actor->id) {
                throw ValidationException::withMessages(['reviewer' => 'Nie można samodzielnie recertyfikować własnego dostępu.']);
            }

            $membership = StudyMembership::query()->whereKey($item->study_membership_id)->lockForUpdate()->firstOrFail();
            $decision = $data['decision'];
            $approvedRole = $membership->role->value;
            $approvedSiteId = $membership->study_site_id;
            $isActive = true;

            if ($decision === 'retain'
                && ($membership->role->value !== $item->snapshot_role
                    || $membership->study_site_id !== $item->snapshot_study_site_id
                    || $membership->is_active !== $item->snapshot_active
                    || $membership->training_expires_at?->toIso8601String() !== $item->snapshot_training_expires_at?->toIso8601String())) {
                throw ValidationException::withMessages([
                    'decision' => 'Delegacja zmieniła się po snapshotcie. Wybierz modify/revoke albo otwórz nową kampanię.',
                ]);
            }

            if ($decision === 'modify') {
                $role = StudyRole::tryFrom((string) ($data['approved_role'] ?? ''));
                if (! $role) {
                    throw ValidationException::withMessages(['approved_role' => 'Wskaż prawidłową rolę po modyfikacji.']);
                }
                $approvedRole = $role->value;
                $approvedSiteId = isset($data['approved_study_site_id']) ? (int) $data['approved_study_site_id'] : null;
                if ($approvedSiteId !== null && ! StudySite::query()->where('study_id', $item->campaign->study_id)->whereKey($approvedSiteId)->exists()) {
                    throw ValidationException::withMessages(['approved_study_site_id' => 'Zakres ośrodka nie należy do badania.']);
                }
                $duplicate = StudyMembership::query()
                    ->where('study_id', $membership->study_id)
                    ->where('user_id', $membership->user_id)
                    ->whereKeyNot($membership->id)
                    ->when($approvedSiteId === null, fn ($query) => $query->whereNull('study_site_id'), fn ($query) => $query->where('study_site_id', $approvedSiteId))
                    ->exists();
                if ($duplicate) {
                    throw ValidationException::withMessages(['approved_study_site_id' => 'Użytkownik ma już delegację w tym zakresie.']);
                }
            } elseif ($decision === 'revoke') {
                $isActive = false;
            }

            $this->guardLastSponsorAdministrator($membership, $approvedRole, $approvedSiteId, $isActive);
            $membership->update([
                'role' => $approvedRole,
                'study_site_id' => $approvedSiteId,
                'is_active' => $isActive,
                'last_access_reviewed_at' => now(),
                'access_review_due_at' => $isActive ? $item->campaign->next_review_due_at : now(),
            ]);
            $item->update([
                'decision' => $decision,
                'approved_role' => $approvedRole,
                'approved_study_site_id' => $approvedSiteId,
                'notes' => $data['notes'],
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
            ]);

            if (! $campaign->items()->where('decision', 'pending')->exists()) {
                $campaign->update([
                    'status' => 'completed',
                    'completed_by' => $actor->id,
                    'completed_at' => now(),
                ]);
            }
            $this->audit->record($study->tenant, $study, $actor, 'access_review.decided', $item, [
                'membership_id' => $membership->id,
                'user_uuid' => $membership->user->uuid,
                'decision' => $decision,
                'approved_role' => $approvedRole,
                'approved_study_site_id' => $approvedSiteId,
                'next_review_due_at' => $membership->access_review_due_at?->toIso8601String(),
            ], $data['notes'], $request);

            return $item->fresh();
        }, 3);
    }

    private function guardLastSponsorAdministrator(StudyMembership $membership, string $role, ?int $siteId, bool $isActive): void
    {
        $wasGlobalSponsor = $membership->is_active
            && $membership->study_site_id === null
            && $membership->role === StudyRole::SponsorAdmin;
        $remainsGlobalSponsor = $isActive && $siteId === null && $role === StudyRole::SponsorAdmin->value;
        if (! $wasGlobalSponsor || $remainsGlobalSponsor) {
            return;
        }
        if (! StudyMembership::query()
            ->where('study_id', $membership->study_id)
            ->whereKeyNot($membership->id)
            ->whereNull('study_site_id')
            ->where('role', StudyRole::SponsorAdmin->value)
            ->where('is_active', true)
            ->exists()) {
            throw ValidationException::withMessages(['decision' => 'Nie można odebrać ostatniej globalnej delegacji Sponsor Admin.']);
        }
    }
}
