<?php

namespace App\Http\Controllers;

use App\Models\Study;
use App\Services\Audit\AuditTrailService;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\StudyConfigurationGate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StudySiteController extends Controller
{
    public function store(Request $request, Study $study, ClinicalAccessService $access, AuditTrailService $audit, StudyConfigurationGate $configuration): RedirectResponse
    {
        $access->assertStudy($request->user(), $study, 'study.manage');
        $request->merge(['code' => strtoupper((string) $request->input('code'))]);
        $data = $request->validate([
            'code' => ['required', 'alpha_dash:ascii', 'max:30', Rule::unique('study_sites')->where('study_id', $study->id)],
            'name' => ['required', 'string', 'max:255'],
            'country_code' => ['required', 'string', 'size:2'],
            'timezone' => ['required', 'timezone:all'],
        ]);
        DB::transaction(function () use ($study, $data, $audit, $request, $configuration): void {
            $configuration->assertOpen($study);
            $site = $study->sites()->create([...$data, 'uuid' => (string) Str::uuid(), 'country_code' => strtoupper($data['country_code'])]);
            $study->loadMissing('tenant');
            $audit->record($study->tenant, $study, $request->user(), 'site.created', $site, [
                'code' => $site->code, 'country_code' => $site->country_code,
            ], 'Site activation preparation', $request);
        }, 3);

        return back()->with('status', 'Ośrodek został dodany.');
    }
}
