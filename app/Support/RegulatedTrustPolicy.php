<?php

namespace App\Support;

use App\Models\StudyMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class RegulatedTrustPolicy
{
    public const FEATURES = ['ctr_pv', 'e2b_r3', 'rtms', 'imp_accountability', 'mdr', 'ivdr'];

    private const REQUIRED_FEATURES = [
        'A' => [],
        'B' => ['ctr_pv'],
        'C' => ['mdr'],
        'D' => ['ivdr'],
        'MIXED' => [],
    ];

    private const ALLOWED_FEATURES = [
        'A' => [],
        'B' => ['ctr_pv', 'e2b_r3', 'rtms', 'imp_accountability'],
        'C' => ['mdr'],
        'D' => ['ivdr'],
        'MIXED' => self::FEATURES,
    ];

    /**
     * @return array<string, bool>
     */
    public static function normalizeFeatures(string $profileCode, array $features): array
    {
        if (! array_key_exists($profileCode, self::ALLOWED_FEATURES)) {
            throw new \InvalidArgumentException('Unsupported regulated profile code.');
        }

        $unknown = array_diff(array_keys($features), self::FEATURES);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unsupported regulated profile feature.');
        }

        $normalized = [];
        foreach (self::FEATURES as $feature) {
            $normalized[$feature] = (bool) ($features[$feature] ?? false);
        }
        foreach (self::REQUIRED_FEATURES[$profileCode] as $feature) {
            if (! $normalized[$feature]) {
                throw new \InvalidArgumentException("Profile {$profileCode} requires feature {$feature}.");
            }
        }
        foreach ($normalized as $feature => $enabled) {
            if ($enabled && ! in_array($feature, self::ALLOWED_FEATURES[$profileCode], true)) {
                throw new \InvalidArgumentException("Feature {$feature} is incompatible with profile {$profileCode}.");
            }
        }
        if ($normalized['e2b_r3'] && ! $normalized['ctr_pv']) {
            throw new \InvalidArgumentException('E2B(R3) requires CTR/PV.');
        }
        if (($normalized['rtms'] || $normalized['imp_accountability']) && ! $normalized['ctr_pv']) {
            throw new \InvalidArgumentException('RTSM and IMP accountability require CTR/PV.');
        }

        return $normalized;
    }

    public static function actorCanManageStudy(int $actorId, int $studyId): bool
    {
        $actor = User::query()
            ->whereKey($actorId)
            ->where('status', 'active')
            ->whereExists(fn ($study) => $study->selectRaw('1')
                ->from('studies')
                ->whereColumn('studies.tenant_id', 'users.tenant_id')
                ->where('studies.id', $studyId))
            ->first();
        if (! $actor) {
            return false;
        }

        return StudyMembership::query()
            ->where('study_id', $studyId)
            ->where('user_id', $actorId)
            ->whereNull('study_site_id')
            ->where('is_active', true)
            ->whereIn('role', ['sponsor_admin', 'data_manager'])
            ->whereNotNull('training_confirmed_at')
            ->where(fn ($training) => $training
                ->whereNull('training_expires_at')
                ->orWhere('training_expires_at', '>', now()))
            ->where(fn ($review) => $review
                ->whereNull('access_review_due_at')
                ->orWhere('access_review_due_at', '>', now()))
            ->whereNotExists(fn ($overdue) => $overdue->selectRaw('1')
                ->from('access_review_items')
                ->join('access_review_campaigns', 'access_review_campaigns.id', '=', 'access_review_items.access_review_campaign_id')
                ->whereColumn('access_review_items.study_membership_id', 'study_memberships.id')
                ->where('access_review_items.decision', 'pending')
                ->where('access_review_campaigns.status', 'open')
                ->where('access_review_campaigns.due_at', '<', DB::raw('CURRENT_TIMESTAMP')))
            ->exists();
    }
}
