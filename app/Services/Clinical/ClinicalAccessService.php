<?php

namespace App\Services\Clinical;

use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ClinicalAccessService
{
    /**
     * Tenant administration is deliberately limited to configuration and
     * read-only oversight. Clinical actions still require an explicit study
     * delegation so that a tenant role cannot silently become an investigator.
     */
    private const TENANT_ADMIN_ABILITIES = [
        'study.read', 'study.manage', 'subject.read', 'form.read', 'form.manage',
        'data.read', 'audit.read', 'export.manage',
    ];

    private const GLOBAL_STUDY_ABILITIES = [
        'study.manage', 'form.manage', 'data.lock', 'audit.read', 'audit.payload.read', 'export.manage',
    ];

    private const TRAINING_REQUIRED_ABILITIES = [
        'subject.manage', 'subject.enroll', 'consent.manage', 'data.capture', 'data.sign',
        'data.lock', 'query.manage', 'query.respond', 'monitoring.verify', 'safety.manage',
        'coding.manage',
    ];

    public function visibleStudyIds(User $user): ?array
    {
        if ($user->canAdministerTenant()) {
            return null;
        }

        return StudyMembership::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->get()
            ->filter(fn (StudyMembership $membership): bool => $membership->hasCurrentAccessReview())
            ->pluck('study_id')
            ->unique()
            ->values()
            ->all();
    }

    public function visibleSiteIds(User $user, Study $study): ?array
    {
        if ($user->canAdministerTenant()) {
            return null;
        }

        $memberships = StudyMembership::query()
            ->where('study_id', $study->id)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->get()
            ->filter(fn (StudyMembership $membership): bool => $membership->hasCurrentAccessReview());

        if ($memberships->contains(fn (StudyMembership $membership): bool => $membership->study_site_id === null)) {
            return null;
        }

        return $memberships->pluck('study_site_id')->filter()->unique()->values()->all();
    }

    public function assertStudy(User $user, Study $study, string $ability = 'study.read', ?StudySite $site = null): ?StudyMembership
    {
        abort_unless($user->tenant_id !== null && $study->tenant_id === $user->tenant_id, 404);

        if ($user->canAdministerTenant() && in_array($ability, self::TENANT_ADMIN_ABILITIES, true)) {
            return null;
        }

        $membership = $this->matchingMembership($user, $study, $ability, $site);

        abort_unless($membership, 403, 'Brak uprawnienia w tym badaniu lub ośrodku.');

        return $membership;
    }

    public function allowsStudy(User $user, Study $study, string $ability = 'study.read', ?StudySite $site = null): bool
    {
        if ($user->tenant_id === null || $study->tenant_id !== $user->tenant_id) {
            return false;
        }
        if ($user->canAdministerTenant() && in_array($ability, self::TENANT_ADMIN_ABILITIES, true)) {
            return true;
        }

        return $this->matchingMembership($user, $study, $ability, $site) !== null;
    }

    /**
     * The subset of the given sites in which the user holds a site-level
     * ability. Memberships are read once, whatever the number of sites.
     *
     * @param  Collection<int, StudySite>  $sites
     * @return Collection<int, StudySite>
     */
    public function sitesAllowing(User $user, Study $study, string $ability, Collection $sites): Collection
    {
        if ($user->tenant_id === null || $study->tenant_id !== $user->tenant_id) {
            return $sites->take(0);
        }
        $scopes = $this->grantingMemberships($user, $study, $ability)->pluck('study_site_id');

        return $sites->filter(fn (StudySite $site): bool => $scopes->contains(null) || $scopes->contains($site->id))->values();
    }

    private function matchingMembership(User $user, Study $study, string $ability, ?StudySite $site): ?StudyMembership
    {
        return $this->grantingMemberships($user, $study, $ability)->first(function (StudyMembership $candidate) use ($ability, $site): bool {
            if ($site === null
                && in_array($ability, self::GLOBAL_STUDY_ABILITIES, true)
                && $candidate->study_site_id !== null) {
                return false;
            }

            return $site === null
                || $candidate->study_site_id === null
                || $candidate->study_site_id === $site->id;
        });
    }

    /** @return Collection<int, StudyMembership> */
    private function grantingMemberships(User $user, Study $study, string $ability): Collection
    {
        return StudyMembership::query()
            ->where('study_id', $study->id)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->get()
            ->filter(fn (StudyMembership $candidate): bool => $candidate->role->allows($ability)
                && (! in_array($ability, self::TRAINING_REQUIRED_ABILITIES, true) || $candidate->hasCurrentTraining())
                && $candidate->hasCurrentAccessReview());
    }

    public function assertSubject(User $user, Subject $subject, string $ability = 'subject.read'): ?StudyMembership
    {
        $subject->loadMissing(['study', 'site']);

        return $this->assertStudy($user, $subject->study, $ability, $subject->site);
    }

    /**
     * Apply the same site boundary to aggregate/list queries that cannot use
     * assertSubject() row by row.
     */
    public function constrainSubjectQuery(Builder $query, User $user): Builder
    {
        if ($user->canAdministerTenant()) {
            return $query;
        }

        return $query->whereExists(function ($membership) use ($user): void {
            $membership->selectRaw('1')
                ->from('study_memberships')
                ->whereColumn('study_memberships.study_id', 'subjects.study_id')
                ->where('study_memberships.user_id', $user->id)
                ->where('study_memberships.is_active', true)
                ->where(function ($review): void {
                    $review->whereNull('study_memberships.access_review_due_at')
                        ->orWhere('study_memberships.access_review_due_at', '>', now());
                })
                ->whereNotExists(function ($overdue): void {
                    $overdue->selectRaw('1')
                        ->from('access_review_items')
                        ->join('access_review_campaigns', 'access_review_campaigns.id', '=', 'access_review_items.access_review_campaign_id')
                        ->whereColumn('access_review_items.study_membership_id', 'study_memberships.id')
                        ->where('access_review_items.decision', 'pending')
                        ->where('access_review_campaigns.status', 'open')
                        ->where('access_review_campaigns.due_at', '<', now());
                })
                ->where(function ($scope): void {
                    $scope->whereNull('study_memberships.study_site_id')
                        ->orWhereColumn('study_memberships.study_site_id', 'subjects.study_site_id');
                });
        });
    }

    public function constrainSiteQuery(Builder $query, User $user): Builder
    {
        if ($user->canAdministerTenant()) {
            return $query;
        }

        return $query->whereExists(function ($membership) use ($user): void {
            $membership->selectRaw('1')
                ->from('study_memberships')
                ->whereColumn('study_memberships.study_id', 'study_sites.study_id')
                ->where('study_memberships.user_id', $user->id)
                ->where('study_memberships.is_active', true)
                ->where(function ($review): void {
                    $review->whereNull('study_memberships.access_review_due_at')
                        ->orWhere('study_memberships.access_review_due_at', '>', now());
                })
                ->whereNotExists(function ($overdue): void {
                    $overdue->selectRaw('1')
                        ->from('access_review_items')
                        ->join('access_review_campaigns', 'access_review_campaigns.id', '=', 'access_review_items.access_review_campaign_id')
                        ->whereColumn('access_review_items.study_membership_id', 'study_memberships.id')
                        ->where('access_review_items.decision', 'pending')
                        ->where('access_review_campaigns.status', 'open')
                        ->where('access_review_campaigns.due_at', '<', now());
                })
                ->where(function ($scope): void {
                    $scope->whereNull('study_memberships.study_site_id')
                        ->orWhereColumn('study_memberships.study_site_id', 'study_sites.id');
                });
        });
    }
}
