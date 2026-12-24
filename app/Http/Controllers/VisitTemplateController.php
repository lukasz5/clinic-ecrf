<?php

namespace App\Http\Controllers;

use App\Models\CrfForm;
use App\Models\Study;
use App\Models\VisitTemplate;
use App\Services\Audit\AuditTrailService;
use App\Services\Clinical\ClinicalAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VisitTemplateController extends Controller
{
    public function store(Request $request, Study $study, ClinicalAccessService $access, AuditTrailService $audit): RedirectResponse
    {
        $access->assertStudy($request->user(), $study, 'form.manage');
        abort_unless(in_array($study->status->value, ['draft', 'startup'], true), 422, 'Harmonogram wizyt można zmieniać przed uruchomieniem badania.');
        $request->merge(['code' => strtoupper((string) $request->input('code'))]);
        $data = $request->validate([
            'code' => ['required', 'alpha_dash:ascii', 'max:50', Rule::unique('visit_templates')->where('study_id', $study->id)],
            'name' => ['required', 'string', 'max:255'],
            'sequence' => ['required', 'integer', 'min:1', Rule::unique('visit_templates')->where('study_id', $study->id)],
            'day_offset' => ['nullable', 'integer', 'between:-3650,36500'],
            'window_before_days' => ['required', 'integer', 'between:0,3650'],
            'window_after_days' => ['required', 'integer', 'between:0,3650'],
            'required' => ['nullable', 'boolean'],
            'repeating' => ['nullable', 'boolean'],
            'form_ids' => ['required', 'array', 'min:1'],
            'form_ids.*' => ['integer', 'distinct'],
        ]);
        $forms = CrfForm::query()->where('study_id', $study->id)->where('status', 'published')->whereIn('id', $data['form_ids'])->get();
        if ($forms->count() !== count($data['form_ids'])) {
            throw ValidationException::withMessages(['form_ids' => 'Harmonogram może używać tylko opublikowanych formularzy tego badania.']);
        }

        DB::transaction(function () use ($request, $study, $audit, $data, $forms): void {
            $template = VisitTemplate::query()->create([
                ...collect($data)->except('form_ids')->all(),
                'uuid' => (string) Str::uuid(),
                'study_id' => $study->id,
                'code' => $data['code'],
                'required' => $request->boolean('required', true),
                'repeating' => $request->boolean('repeating'),
                'created_by' => $request->user()->id,
            ]);
            $template->forms()->sync($forms->values()->mapWithKeys(fn (CrfForm $form, int $index): array => [
                $form->id => ['required' => true, 'display_order' => $index + 1],
            ])->all());
            $study->loadMissing('tenant');
            $audit->record($study->tenant, $study, $request->user(), 'visit_template.created', $template, [
                'code' => $template->code,
                'sequence' => $template->sequence,
                'day_offset' => $template->day_offset,
                'form_versions' => $forms->map(fn (CrfForm $form): string => "{$form->code}:{$form->version}")->all(),
            ], 'Protocol visit template configured', $request);
        }, 3);

        return back()->with('status', 'Element harmonogramu wizyt został dodany.');
    }
}
