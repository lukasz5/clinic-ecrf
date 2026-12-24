<?php

namespace App\Http\Controllers;

use App\Enums\StudyRole;
use App\Models\AccessReviewCampaign;
use App\Models\ProtocolDeviation;
use App\Models\ReconsentTask;
use App\Models\SoftFreeze;
use App\Models\Study;
use App\Services\Clinical\ClinicalAccessService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProfileAController extends Controller
{
    public function __invoke(Request $request, Study $study, ClinicalAccessService $access): View
    {
        $access->assertStudy($request->user(), $study, 'study.read');
        $siteIds = $access->visibleSiteIds($request->user(), $study);
        $canManage = $access->allowsStudy($request->user(), $study, 'study.manage');

        $amendments = $study->protocolAmendments()
            ->with(['creator', 'consentDocument'])
            ->withCount(['reconsentTasks as pending_reconsent_count' => fn ($query) => $query->whereIn('status', ['pending', 'overdue', 'declined'])])
            ->orderByDesc('sequence')
            ->get();
        $reconsentTasks = ReconsentTask::query()
            ->whereHas('amendment', fn ($query) => $query->where('study_id', $study->id))
            ->with(['subject.site', 'consentDocument', 'assignee', 'amendment'])
            ->when($siteIds !== null, fn ($query) => $query->whereHas('subject', fn ($subjects) => $subjects->whereIn('study_site_id', $siteIds)))
            ->orderByRaw("CASE status WHEN 'overdue' THEN 0 WHEN 'declined' THEN 1 WHEN 'pending' THEN 2 ELSE 3 END")
            ->orderBy('due_at')
            ->limit(250)
            ->get();
        $deviations = ProtocolDeviation::query()
            ->where('study_id', $study->id)
            ->with(['site', 'subject', 'assignee'])
            ->when($siteIds !== null, fn ($query) => $query->whereIn('study_site_id', $siteIds))
            ->orderByRaw("CASE priority WHEN 'critical' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END")
            ->orderBy('due_at')
            ->limit(250)
            ->get();
        $freezes = SoftFreeze::query()
            ->where('study_id', $study->id)
            ->when($siteIds !== null, fn ($query) => $query->where(function ($scope) use ($siteIds): void {
                $scope->where('scope_type', 'study')
                    ->orWhereHas('subject', fn ($subjects) => $subjects->whereIn('study_site_id', $siteIds))
                    ->orWhereHas('formInstance.visit.subject', fn ($subjects) => $subjects->whereIn('study_site_id', $siteIds));
            }))
            ->with(['subject.site', 'formInstance.visit.subject', 'formInstance.form', 'creator', 'releaser'])
            ->latest('frozen_at')
            ->limit(100)
            ->get();
        $campaigns = AccessReviewCampaign::query()
            ->where('study_id', $study->id)
            ->when(! $canManage, fn ($query) => $query->whereRaw('1 = 0'))
            ->with(['items.membership.user', 'items.membership.site'])
            ->latest('opened_at')
            ->limit(20)
            ->get();

        $study->load([
            'subjects' => fn ($query) => $query
                ->when($siteIds !== null, fn ($subjects) => $subjects->whereIn('study_site_id', $siteIds))
                ->with(['site', 'visits.formInstances.form'])->orderBy('subject_key'),
            'sites' => fn ($query) => $query
                ->when($siteIds !== null, fn ($sites) => $sites->whereIn('id', $siteIds))
                ->orderBy('code'),
            'consentDocuments' => fn ($query) => $query
                ->where('requires_reconsent', true)->latest('effective_from'),
            'memberships' => fn ($query) => $query
                ->when($siteIds !== null, fn ($memberships) => $memberships->whereIn('study_site_id', $siteIds))
                ->with(['user', 'site'])->orderBy('role'),
        ]);

        return view('profile-a.index', [
            'study' => $study,
            'amendments' => $amendments,
            'reconsentTasks' => $reconsentTasks,
            'deviations' => $deviations,
            'freezes' => $freezes,
            'campaigns' => $campaigns,
            'studyRoles' => StudyRole::cases(),
            'canManage' => $canManage,
            'canFreeze' => $access->allowsStudy($request->user(), $study, 'data.lock'),
        ]);
    }
}
