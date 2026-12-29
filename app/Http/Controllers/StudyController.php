<?php

namespace App\Http\Controllers;

use App\Enums\SiteStatus;
use App\Enums\StudyRole;
use App\Enums\StudyStatus;
use App\Models\Study;
use App\Models\StudySite;
use App\Services\Audit\AuditTrailService;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\StudySetupGuide;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class StudyController extends Controller
{
    public function index(Request $request, ClinicalAccessService $access): View
    {
        $user = $request->user();
        $ids = $access->visibleStudyIds($user);
        $studies = Study::query()
            ->where('tenant_id', $user->tenant_id)
            ->when($ids !== null, fn ($query) => $query->whereIn('id', $ids))
            ->withCount([
                'sites' => fn ($query) => $access->constrainSiteQuery($query, $user),
                'subjects' => fn ($query) => $access->constrainSubjectQuery($query, $user),
                'forms',
            ])
            ->orderBy('code')
            ->get();

        return view('studies.index', compact('studies'));
    }

    public function store(Request $request, AuditTrailService $audit): RedirectResponse
    {
        abort_unless($request->user()->canAdministerTenant(), 403);
        $request->merge(['code' => strtoupper((string) $request->input('code'))]);
        $data = $request->validate([
            'code' => ['required', 'alpha_dash:ascii', 'max:30', Rule::unique('studies')->where('tenant_id', $request->user()->tenant_id)],
            'protocol_number' => ['required', 'string', 'max:100', Rule::unique('studies')->where('tenant_id', $request->user()->tenant_id)],
            'title' => ['required', 'string', 'max:500'],
            'short_title' => ['nullable', 'string', 'max:150'],
            'phase' => ['nullable', 'string', 'max:50'],
            'therapeutic_area' => ['nullable', 'string', 'max:150'],
            'sponsor_name' => ['required', 'string', 'max:255'],
            'ctis_number' => ['nullable', 'string', 'max:100'],
            'planned_start_date' => ['nullable', 'date'],
            'planned_end_date' => ['nullable', 'date', 'after_or_equal:planned_start_date'],
        ]);

        $study = DB::transaction(function () use ($request, $audit, $data): Study {
            $study = Study::query()->create([
                ...$data,
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $request->user()->tenant_id,
                'status' => StudyStatus::Draft,
                'created_by' => $request->user()->id,
            ]);
            $study->memberships()->create([
                'user_id' => $request->user()->id,
                'role' => StudyRole::SponsorAdmin,
                'is_active' => true,
                'last_access_reviewed_at' => now(),
                'access_review_due_at' => now()->addYear(),
            ]);
            $study->load('tenant');
            $audit->record($study->tenant, $study, $request->user(), 'study.created', $study, [
                'code' => $study->code,
                'protocol_number' => $study->protocol_number,
                'protocol_version' => $study->protocol_version,
            ], 'Initial study setup', $request);

            return $study;
        }, 3);

        return redirect()->route('studies.show', $study)->with('status', 'Badanie zostało utworzone.');
    }

    public function show(Request $request, Study $study, ClinicalAccessService $access, StudySetupGuide $setup): View
    {
        $access->assertStudy($request->user(), $study);
        $siteIds = $access->visibleSiteIds($request->user(), $study);
        $canManageStudy = $access->allowsStudy($request->user(), $study, 'study.manage');
        $canManageForms = $access->allowsStudy($request->user(), $study, 'form.manage');
        $study->load([
            'sites' => fn ($query) => $query->when($siteIds !== null, fn ($query) => $query->whereIn('id', $siteIds))->orderBy('code'),
            'subjects' => fn ($query) => $query->when($siteIds !== null, fn ($query) => $query->whereIn('study_site_id', $siteIds))->with('site')->latest()->limit(100),
            'forms' => fn ($query) => $query->orderBy('code')->orderByDesc('version'),
            'consentDocuments' => fn ($query) => $query->orderBy('consent_type')->orderByDesc('effective_from'),
            'visitTemplates.forms' => fn ($query) => $query->orderBy('visit_template_forms.display_order'),
            'unlockRequests' => fn ($query) => $query->with(['requester', 'decider'])->latest('requested_at'),
        ])->loadCount([
            'subjects' => fn ($query) => $query->when($siteIds !== null, fn ($query) => $query->whereIn('study_site_id', $siteIds)),
            'sites' => fn ($query) => $query->when($siteIds !== null, fn ($query) => $query->whereIn('id', $siteIds)),
        ]);

        if ($canManageStudy) {
            $study->load([
                'memberships' => fn ($query) => $query->with(['user', 'site'])->orderBy('study_site_id')->orderBy('role'),
                'tenant.users' => fn ($query) => $query->where('status', 'active')->orderBy('name'),
            ]);
        }

        $canManageSubjects = $access->allowsStudy($request->user(), $study, 'subject.manage');

        return view('studies.show', [
            'study' => $study,
            'canManageStudy' => $canManageStudy,
            'canManageForms' => $canManageForms,
            'canInviteUsers' => $request->user()->canAdministerTenant(),
            'studyRoles' => StudyRole::cases(),
            'canLockStudy' => $access->allowsStudy($request->user(), $study, 'data.lock'),
            'canReadData' => $access->allowsStudy($request->user(), $study, 'data.read'),
            'canReadAudit' => $access->allowsStudy($request->user(), $study, 'audit.read'),
            'canManageSubjects' => $canManageSubjects,
            'consentLanguages' => $study->sites->flatMap(fn (StudySite $site) => $study->consentLanguages($site))->unique()->values(),
            'registrationSites' => $study->released_at !== null && $canManageSubjects
                && in_array($study->status, [StudyStatus::Recruiting, StudyStatus::Active], true)
                ? $access->sitesAllowing($request->user(), $study, 'subject.manage', $study->sites->filter(
                    fn (StudySite $site): bool => $site->status === SiteStatus::Active && $site->activated_at !== null,
                ))
                : collect(),
            'setup' => $canManageStudy ? $setup->steps($study) : [],
        ]);
    }
}
