<?php

namespace App\Http\Controllers;

use App\Models\RegulatedAccessGrant;
use App\Models\RegulatedStudyProfile;
use App\Models\Study;
use App\Models\StudySite;
use App\Models\User;
use App\Services\Regulated\RegulatedAccessService;
use App\Services\Regulated\RegulatedProfileService;
use App\Support\ClinicTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RegulatedProfileController extends Controller
{
    public function configure(Request $request, Study $study, RegulatedAccessService $access, RegulatedProfileService $service): JsonResponse|RedirectResponse
    {
        $access->assertProfileManager($request->user(), $study);
        $data = $request->validate([
            'profile_code' => ['required', Rule::in(['A', 'B', 'C', 'D', 'MIXED'])],
            'features' => ['required', 'array'],
            'features.ctr_pv' => ['sometimes', 'boolean'],
            'features.e2b_r3' => ['sometimes', 'boolean'],
            'features.rtms' => ['sometimes', 'boolean'],
            'features.imp_accountability' => ['sometimes', 'boolean'],
            'features.mdr' => ['sometimes', 'boolean'],
            'features.ivdr' => ['sometimes', 'boolean'],
        ]);
        $profile = $service->configure($study, $request->user(), $data['profile_code'], $data['features']);

        return $request->expectsJson() ? response()->json($profile, 201) : back()->with('status', 'Profil regulowany został zapisany jako wersja robocza.');
    }

    public function activate(Request $request, RegulatedStudyProfile $profile, RegulatedAccessService $access, RegulatedProfileService $service): JsonResponse|RedirectResponse
    {
        $profile->loadMissing('study');
        $access->assertProfileManager($request->user(), $profile->study);
        $profile = $service->activate($profile, $request->user());

        return $request->expectsJson() ? response()->json($profile) : back()->with('status', 'Profil regulowany aktywowany niezależnie.');
    }

    public function requestGrant(Request $request, Study $study, RegulatedAccessService $access, RegulatedProfileService $service): JsonResponse|RedirectResponse
    {
        $access->assertProfileManager($request->user(), $study);
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'study_site_id' => ['nullable', 'integer', 'exists:study_sites,id'],
            'scope' => ['required', Rule::in(RegulatedAccessService::SCOPES)],
            'training_evidence_reference' => ['required', 'string', 'min:8', 'max:1000'],
            'expires_at' => ['nullable', 'date', ClinicTime::inFuture(ClinicTime::zoneFor($request))],
        ]);
        $data = ClinicTime::normalize($data, ['expires_at'], ClinicTime::zoneFor($request));
        $user = User::query()->where('tenant_id', $study->tenant_id)->findOrFail($data['user_id']);
        if (isset($data['study_site_id'])) {
            StudySite::query()->where('study_id', $study->id)->findOrFail($data['study_site_id']);
        }
        $grant = $service->requestGrant($study, $user, $request->user(), $data);

        return $request->expectsJson() ? response()->json($grant, 201) : back()->with('status', 'Wniosek o uprawnienie czeka na niezależną akceptację.');
    }

    public function approveGrant(Request $request, RegulatedAccessGrant $grant, RegulatedAccessService $access, RegulatedProfileService $service): JsonResponse|RedirectResponse
    {
        $grant->loadMissing('study');
        $access->assertProfileManager($request->user(), $grant->study);
        $data = $request->validate(['password' => ['required', 'string', 'max:1000']]);
        $approved = $service->approveGrant($grant, $request->user(), $data['password']);

        return $request->expectsJson() ? response()->json($approved) : back()->with('status', 'Uprawnienie zostało aktywowane po niezależnej weryfikacji szkolenia.');
    }

    public function revokeGrant(Request $request, RegulatedAccessGrant $grant, RegulatedAccessService $access, RegulatedProfileService $service): JsonResponse|RedirectResponse
    {
        $grant->loadMissing('study');
        $access->assertProfileManager($request->user(), $grant->study);
        $data = $request->validate([
            'password' => ['required', 'string', 'max:1000'],
            'reason' => ['required', 'string', 'min:8', 'max:2000'],
            'evidence_reference' => ['required', 'string', 'min:8', 'max:1000'],
        ]);
        $revoked = $service->revokeGrant(
            $grant,
            $request->user(),
            $data['password'],
            $data['reason'],
            $data['evidence_reference'],
        );

        return $request->expectsJson() ? response()->json($revoked) : back()->with('status', 'Uprawnienie zostało nieodwracalnie cofnięte.');
    }

    public function renewGrant(Request $request, RegulatedAccessGrant $grant, RegulatedAccessService $access, RegulatedProfileService $service): JsonResponse|RedirectResponse
    {
        $grant->loadMissing('study');
        $access->assertProfileManager($request->user(), $grant->study);
        $data = $request->validate([
            'password' => ['required', 'string', 'max:1000'],
            'reason' => ['required', 'string', 'min:8', 'max:2000'],
            'training_evidence_reference' => ['required', 'string', 'min:8', 'max:1000'],
            'expires_at' => ['nullable', 'date', ClinicTime::inFuture(ClinicTime::zoneFor($request))],
        ]);
        $data = ClinicTime::normalize($data, ['expires_at'], ClinicTime::zoneFor($request));
        $renewal = $service->renewGrant($grant, $request->user(), $data['password'], $data);

        return $request->expectsJson() ? response()->json($renewal, 201) : back()->with('status', 'Odnowienie czeka na niezależną akceptację.');
    }
}
