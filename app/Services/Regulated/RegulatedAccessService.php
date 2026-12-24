<?php

namespace App\Services\Regulated;

use App\Models\RegulatedAccessGrant;
use App\Models\RegulatedStudyProfile;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\User;
use App\Services\Clinical\ClinicalAccessService;
use App\Support\RegulatedTrustPolicy;
use Illuminate\Validation\ValidationException;

class RegulatedAccessService
{
    public const PV_CASE = 'pv.case';

    public const PV_TRANSMIT = 'pv.transmit';

    public const RTSM_BLINDED = 'rtms.blinded';

    public const RTSM_UNBLINDED = 'rtms.unblinded';

    public const IMP_SUPPLY = 'imp.supply';

    public const MDR_VIGILANCE = 'mdr.vigilance';

    public const IVDR_LABORATORY = 'ivdr.laboratory';

    public const SCOPES = [
        self::PV_CASE,
        self::PV_TRANSMIT,
        self::RTSM_BLINDED,
        self::RTSM_UNBLINDED,
        self::IMP_SUPPLY,
        self::MDR_VIGILANCE,
        self::IVDR_LABORATORY,
    ];

    private const GLOBAL_ONLY_SCOPES = [self::PV_TRANSMIT, self::RTSM_UNBLINDED];

    private const SCOPE_FEATURE = [
        self::PV_CASE => 'ctr_pv',
        self::PV_TRANSMIT => 'e2b_r3',
        self::RTSM_BLINDED => 'rtms',
        self::RTSM_UNBLINDED => 'rtms',
        self::IMP_SUPPLY => 'imp_accountability',
        self::MDR_VIGILANCE => 'mdr',
        self::IVDR_LABORATORY => 'ivdr',
    ];

    private const SCOPE_ROLES = [
        self::PV_CASE => ['safety_officer', 'investigator', 'study_coordinator'],
        self::PV_TRANSMIT => ['safety_officer'],
        self::RTSM_BLINDED => ['investigator', 'study_coordinator'],
        self::RTSM_UNBLINDED => ['safety_officer', 'sponsor_admin'],
        self::IMP_SUPPLY => ['safety_officer', 'sponsor_admin', 'study_coordinator', 'investigator'],
        self::MDR_VIGILANCE => ['safety_officer', 'investigator'],
        self::IVDR_LABORATORY => ['safety_officer', 'investigator', 'study_coordinator', 'data_manager'],
    ];

    public function __construct(private readonly ClinicalAccessService $clinicalAccess) {}

    public function assertFeature(Study $study, string $feature): RegulatedStudyProfile
    {
        $profile = RegulatedStudyProfile::query()
            ->where('study_id', $study->id)
            ->where('status', 'active')
            ->latest('version')
            ->first();
        try {
            $featuresValid = $profile !== null
                && RegulatedTrustPolicy::normalizeFeatures($profile->profile_code, $profile->features) === $profile->features;
        } catch (\InvalidArgumentException) {
            $featuresValid = false;
        }
        $enabled = $featuresValid
            && $profile?->status === 'active'
            && $profile->activated_at !== null
            && $profile->activated_by !== null
            && $profile->configured_by !== null
            && $profile->activated_by !== $profile->configured_by
            && (($profile->features[$feature] ?? false) === true);

        if (! $enabled) {
            throw ValidationException::withMessages([
                'regulated_profile' => "Funkcja {$feature} nie jest aktywna w zatwierdzonym profilu tego badania.",
            ]);
        }

        return $profile;
    }

    public function assertScope(User $user, Study $study, string $feature, string $scope, ?StudySite $site = null): RegulatedAccessGrant
    {
        $this->assertFeature($study, $feature);
        $this->clinicalAccess->assertStudy($user, $study, 'study.read', $site);

        $allowedRoles = self::SCOPE_ROLES[$scope] ?? null;
        abort_unless($allowedRoles !== null, 403, 'Nieznany zakres funkcji regulowanej.');

        $delegations = StudyMembership::query()
            ->where('study_id', $study->id)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->when(
                $site,
                fn ($query) => $query->where(fn ($scope) => $scope
                    ->whereNull('study_site_id')->orWhere('study_site_id', $site->id)),
                fn ($query) => $query->whereNull('study_site_id'),
            )
            ->get();
        if (! $delegations->contains(fn (StudyMembership $membership): bool => in_array(
            $membership->role->value,
            $allowedRoles,
            true,
        ) && $membership->hasCurrentTraining() && $membership->hasCurrentAccessReview())) {
            abort(403, 'Funkcja regulowana wymaga dozwolonej bieżącej roli, aktywnej delegacji, ważnego szkolenia i aktualnego access review.');
        }

        $grant = RegulatedAccessGrant::query()
            ->where('study_id', $study->id)
            ->where('user_id', $user->id)
            ->where('scope', $scope)
            ->where('status', 'active')
            ->where('is_active', true)
            ->whereNotNull('training_confirmed_at')
            ->whereNotNull('training_confirmed_by')
            ->whereNotNull('approved_by')
            ->whereNotNull('approved_at')
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->when($site, function ($query) use ($site): void {
                $query->where(function ($scope) use ($site): void {
                    $scope->whereNull('study_site_id')->orWhere('study_site_id', $site->id);
                });
            }, function ($query): void {
                $query->whereNull('study_site_id');
            })
            ->first();

        abort_unless($grant, 403, 'Brak aktywnego, przeszkolonego grantu do tej funkcji regulowanej.');

        return $grant;
    }

    public function assertGrantAssignment(Study $study, User $user, string $scope, ?StudySite $site): StudyMembership
    {
        if (! isset(self::SCOPE_FEATURE[$scope])) {
            throw ValidationException::withMessages(['scope' => 'Nieznany zakres funkcji regulowanej.']);
        }
        $this->assertFeature($study, self::SCOPE_FEATURE[$scope]);
        if (in_array($scope, self::GLOBAL_ONLY_SCOPES, true) && $site !== null) {
            throw ValidationException::withMessages(['study_site_id' => 'Ten zakres jest procesem centralnym i wymaga delegacji globalnej.']);
        }

        $memberships = StudyMembership::query()
            ->where('study_id', $study->id)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->when(
                $site,
                fn ($query) => $query->where(fn ($siteScope) => $siteScope
                    ->whereNull('study_site_id')->orWhere('study_site_id', $site->id)),
                fn ($query) => $query->whereNull('study_site_id'),
            )
            ->get();

        $membership = $memberships->first(fn (StudyMembership $candidate): bool => in_array(
            $candidate->role->value,
            self::SCOPE_ROLES[$scope],
            true,
        ) && $candidate->hasCurrentTraining() && $candidate->hasCurrentAccessReview());

        if (! $membership) {
            throw ValidationException::withMessages([
                'user_id' => 'Zakres, rola, ośrodek, szkolenie albo okresowy access review użytkownika nie są spójne.',
            ]);
        }

        return $membership;
    }

    public function allowsScope(User $user, Study $study, string $feature, string $scope, ?StudySite $site = null): bool
    {
        try {
            $this->assertScope($user, $study, $feature, $scope, $site);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function assertProfileManager(User $user, Study $study): void
    {
        $this->clinicalAccess->assertStudy($user, $study, 'study.manage');
    }
}
