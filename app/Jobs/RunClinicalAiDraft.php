<?php

namespace App\Jobs;

use App\Models\AiReviewCase;
use App\Services\Ai\ClinicalAiAssistanceService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RunClinicalAiDraft implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $caseId)
    {
        $this->onQueue('ai');
    }

    public function handle(ClinicalAiAssistanceService $service): void
    {
        $service->generate(AiReviewCase::query()->findOrFail($this->caseId));
    }
}
