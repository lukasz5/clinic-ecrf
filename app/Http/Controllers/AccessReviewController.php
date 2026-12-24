<?php

namespace App\Http\Controllers;

use App\Enums\StudyRole;
use App\Models\AccessReviewItem;
use App\Models\Study;
use App\Services\Clinical\AccessReviewService;
use App\Services\Clinical\ClinicalAccessService;
use App\Support\ClinicTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AccessReviewController extends Controller
{
    public function store(Request $request, Study $study, ClinicalAccessService $access, AccessReviewService $service): RedirectResponse
    {
        $access->assertStudy($request->user(), $study, 'study.manage');
        $zone = ClinicTime::zoneFor($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'due_at' => ['required', 'date', ClinicTime::inFuture($zone)],
            'next_review_due_at' => ['required', 'date', 'after:due_at'],
        ]);
        $service->open($study, ClinicTime::normalize($data, ['due_at', 'next_review_due_at'], $zone), $request->user(), $request);

        return back()->with('status', 'Kampania recertyfikacji została otwarta.');
    }

    public function decide(Request $request, AccessReviewItem $item, ClinicalAccessService $access, AccessReviewService $service): RedirectResponse
    {
        $item->loadMissing('campaign.study');
        $access->assertStudy($request->user(), $item->campaign->study, 'study.manage');
        $data = $request->validate([
            'decision' => ['required', 'in:retain,modify,revoke'],
            'approved_role' => ['required_if:decision,modify', 'nullable', Rule::enum(StudyRole::class)],
            'approved_study_site_id' => ['nullable', 'integer'],
            'notes' => ['required', 'string', 'min:10', 'max:3000'],
        ]);
        $service->decide($item, $data, $request->user(), $request);

        return back()->with('status', 'Decyzja recertyfikacyjna została zapisana.');
    }
}
