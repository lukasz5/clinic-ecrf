<?php

namespace App\Http\Controllers;

use App\Models\CrfFormInstance;
use App\Models\CrfRepeatingGroupRow;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\OperationalGate;
use App\Services\Crf\CrfInputNormalizer;
use App\Services\Crf\CrfRepeatingGroupService;
use App\Services\Crf\CrfSchemaValidator;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CrfRepeatingGroupController extends Controller
{
    public function __construct(
        private readonly CrfSchemaValidator $schemas,
        private readonly CrfInputNormalizer $normalizer,
    ) {}

    public function store(
        Request $request,
        CrfFormInstance $instance,
        string $groupPath,
        ClinicalAccessService $access,
        OperationalGate $gate,
        CrfRepeatingGroupService $service,
    ): JsonResponse|RedirectResponse {
        $instance->loadMissing('visit.subject.site', 'form');
        $access->assertSubject($request->user(), $instance->visit->subject, 'data.capture');
        $gate->assertCaptureAllowed($instance->visit->subject);
        $row = $this->returningToGroup($instance, $groupPath, function () use ($request, $instance, $groupPath, $service): CrfRepeatingGroupRow {
            $data = $request->validate([
                'data' => ['required_without:fields', 'array'],
                ...CrfInputNormalizer::FIELD_RULES,
                'expected_instance_revision' => ['required', 'integer', 'min:0'],
                'reason' => ['nullable', 'string', 'max:2000'],
            ]);

            return $service->create(
                $instance,
                $groupPath,
                $this->rowData($instance, $groupPath, $data),
                $data['expected_instance_revision'],
                $data['reason'] ?? null,
                $request->user(),
                $request,
            );
        });

        // The next entry is usually another row, so the empty form stays open.
        return $request->expectsJson()
            ? response()->json($row, 201)
            : $this->backToGroup($instance, $groupPath, 'Wiersz został dodany do tabeli.')->with('crf_row_added', true);
    }

    public function update(
        Request $request,
        CrfRepeatingGroupRow $row,
        ClinicalAccessService $access,
        OperationalGate $gate,
        CrfRepeatingGroupService $service,
    ): JsonResponse|RedirectResponse {
        $row->loadMissing('formInstance.visit.subject.site', 'formInstance.form');
        $access->assertSubject($request->user(), $row->formInstance->visit->subject, 'data.capture');
        $gate->assertCaptureAllowed($row->formInstance->visit->subject);
        $updated = $this->returningToGroup($row->formInstance, $row->group_path, function () use ($request, $row, $service): CrfRepeatingGroupRow {
            $data = $request->validate([
                'data' => ['required_without:fields', 'array'],
                ...CrfInputNormalizer::FIELD_RULES,
                'expected_row_revision' => ['required', 'integer', 'min:1'],
                'expected_instance_revision' => ['required', 'integer', 'min:0'],
                'reason' => ['required', 'string', 'min:3', 'max:2000'],
            ]);

            return $service->update(
                $row,
                $this->rowData($row->formInstance, $row->group_path, $data, $row->data),
                $data['expected_row_revision'],
                $data['expected_instance_revision'],
                $data['reason'],
                $request->user(),
                $request,
            );
        });

        return $request->expectsJson()
            ? response()->json($updated)
            : $this->backToGroup($row->formInstance, $row->group_path, 'Wiersz został poprawiony.');
    }

    public function tombstone(
        Request $request,
        CrfRepeatingGroupRow $row,
        ClinicalAccessService $access,
        OperationalGate $gate,
        CrfRepeatingGroupService $service,
    ): JsonResponse|RedirectResponse {
        $row->loadMissing('formInstance.visit.subject');
        $access->assertSubject($request->user(), $row->formInstance->visit->subject, 'data.capture');
        $gate->assertCaptureAllowed($row->formInstance->visit->subject);
        $updated = $this->returningToGroup($row->formInstance, $row->group_path, function () use ($request, $row, $service): CrfRepeatingGroupRow {
            $data = $request->validate([
                'expected_row_revision' => ['required', 'integer', 'min:1'],
                'expected_instance_revision' => ['required', 'integer', 'min:0'],
                'reason' => ['required', 'string', 'min:3', 'max:2000'],
            ]);

            return $service->tombstone(
                $row,
                $data['expected_row_revision'],
                $data['expected_instance_revision'],
                $data['reason'],
                $request->user(),
                $request,
            );
        });

        return $request->expectsJson()
            ? response()->json($updated)
            : $this->backToGroup($row->formInstance, $row->group_path, 'Wiersz został usunięty. Jego treść i powód usunięcia pozostają w historii.');
    }

    /** Screens send typed controls, integrations send the finished `data` object. */
    private function rowData(CrfFormInstance $instance, string $groupPath, array $validated, array $stored = []): array
    {
        if (! array_key_exists('fields', $validated)) {
            return $validated['data'];
        }
        $group = $this->schemas->groupDefinition($instance->form->schema_definition, $groupPath);
        if ($group === null) {
            throw ValidationException::withMessages(['group_path' => 'Tabela nie należy do opublikowanej wersji formularza.']);
        }
        $data = $this->normalizer->normalize(
            ['version' => 'clinic-crf.v2', 'fields' => $group['fields']],
            $validated['fields'],
            $instance->visit->subject->site->timezone,
            $stored,
        );
        if ($data === []) {
            throw ValidationException::withMessages(['fields' => 'Wypełnij co najmniej jedno pole wiersza.']);
        }

        return $data;
    }

    /** The participant page is long, so the browser returns to the table that was edited. */
    private function backToGroup(CrfFormInstance $instance, string $groupPath, string $message): RedirectResponse
    {
        $anchor = $this->anchor($instance, $groupPath);

        return redirect()->to($this->groupUrl($instance, $groupPath))->with(['status' => $message, 'crf_group' => $anchor]);
    }

    /** A refusal also leads back to the table, where the reason is shown. */
    private function returningToGroup(CrfFormInstance $instance, string $groupPath, Closure $change): CrfRepeatingGroupRow
    {
        try {
            return $change();
        } catch (ValidationException $exception) {
            throw $exception->redirectTo($this->groupUrl($instance, $groupPath));
        }
    }

    /** Browsers send no referrer here, so the previous page could be another participant opened in a second tab. */
    private function groupUrl(CrfFormInstance $instance, string $groupPath): string
    {
        return route('subjects.show', $instance->visit->subject).'#'.$this->anchor($instance, $groupPath);
    }

    private function anchor(CrfFormInstance $instance, string $groupPath): string
    {
        return "tabela-{$instance->id}-{$groupPath}";
    }
}
