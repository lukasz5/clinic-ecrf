<?php

namespace App\Http\Controllers;

use App\Models\DataQuery;
use App\Models\SafetyEvent;
use App\Models\Study;
use App\Models\Subject;
use App\Services\Clinical\ClinicalAccessService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request, ClinicalAccessService $access): View
    {
        $user = $request->user();
        $studyIds = $access->visibleStudyIds($user);
        $studies = Study::query()
            ->where('tenant_id', $user->tenant_id)
            ->when($studyIds !== null, fn ($query) => $query->whereIn('id', $studyIds))
            ->withCount([
                'sites' => fn ($query) => $access->constrainSiteQuery($query, $user),
                'subjects' => fn ($query) => $access->constrainSubjectQuery($query, $user),
            ])
            ->latest()
            ->get();
        $studyIds = $studies->pluck('id');
        $subjectQuery = Subject::query()->whereIn('study_id', $studyIds);
        $access->constrainSubjectQuery($subjectQuery, $user);

        return view('dashboard', [
            'studies' => $studies,
            'metrics' => [
                'studies' => $studies->count(),
                'subjects' => $subjectQuery->count(),
                'open_queries' => DataQuery::query()->whereIn('status', ['open', 'answered'])
                    ->whereHas('instance.visit.subject', function ($query) use ($access, $studyIds, $user): void {
                        $query->whereIn('study_id', $studyIds);
                        $access->constrainSubjectQuery($query, $user);
                    })->count(),
                'open_safety' => SafetyEvent::query()->where('status', 'open')
                    ->whereHas('subject', function ($query) use ($access, $studyIds, $user): void {
                        $query->whereIn('study_id', $studyIds);
                        $access->constrainSubjectQuery($query, $user);
                    })->count(),
            ],
        ]);
    }
}
