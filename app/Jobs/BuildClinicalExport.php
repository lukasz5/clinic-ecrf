<?php

namespace App\Jobs;

use App\Models\ClinicalExport;
use App\Services\DataManagement\ClinicalExportService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class BuildClinicalExport implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(public readonly int $clinicalExportId) {}

    public function uniqueId(): string
    {
        return (string) $this->clinicalExportId;
    }

    public function handle(ClinicalExportService $service): void
    {
        $export = ClinicalExport::query()->findOrFail($this->clinicalExportId);
        if ($export->status === 'completed') {
            return;
        }

        // Let the queue retry transient build failures. Final failure evidence is
        // recorded only by failed(), after Laravel has exhausted all attempts.
        $service->build($export);
    }

    public function failed(Throwable $exception): void
    {
        $export = ClinicalExport::query()->find($this->clinicalExportId);
        if (! $export || $export->status === 'completed') {
            return;
        }

        $export->update([
            'status' => 'failed',
            'failure_message' => mb_substr($exception->getMessage(), 0, 4000),
        ]);

        app(ClinicalExportService::class)->recordPrivacyExportFailure($export->fresh(), $exception);
    }
}
