<?php

namespace App\Console\Commands;

use App\Models\LegacyStudyBuildBindingPlan;
use App\Models\Study;
use App\Models\User;
use App\Services\Clinical\LegacyStudyBuildBindingService;
use Illuminate\Console\Command;

class VerifyLegacyStudyBuildBindings extends Command
{
    protected $signature = 'clinic:study-build-bindings
        {--study= : Study UUID or code for a scoped dry-run}
        {--approve= : Plan UUID or SHA-256 to approve}
        {--approved-by= : Approver user UUID or email}
        {--apply= : Approved plan UUID or SHA-256 to apply}';

    protected $description = 'Fail-closed verifier and approved backfill plan for legacy study-build bindings';

    public function handle(LegacyStudyBuildBindingService $bindings): int
    {
        if ($this->option('approve') && $this->option('apply')) {
            $this->error('Choose either --approve or --apply.');

            return self::INVALID;
        }
        if ($this->option('approve')) {
            $approverReference = (string) $this->option('approved-by');
            if ($approverReference === '') {
                $this->error('--approved-by is required for explicit approval.');

                return self::INVALID;
            }
            $plan = $this->plan((string) $this->option('approve'));
            $approver = User::query()
                ->where('uuid', $approverReference)
                ->orWhere('email', $approverReference)
                ->firstOrFail();
            $approved = $bindings->approve($plan, $approver);
            $this->line($this->json($approved));

            return self::SUCCESS;
        }
        if ($this->option('apply')) {
            $applied = $bindings->apply($this->plan((string) $this->option('apply')));
            $this->line($this->json($applied));

            return self::SUCCESS;
        }

        $study = null;
        if ($this->option('study')) {
            $reference = (string) $this->option('study');
            $study = Study::query()->where('uuid', $reference)->orWhere('code', $reference)->firstOrFail();
        }
        $plan = $bindings->generate($study);
        $this->line($this->json($plan));
        if ($plan->issue_count > 0) {
            $this->error('Dry-run is fail-closed: unresolved or ambiguous bindings remain.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function plan(string $reference): LegacyStudyBuildBindingPlan
    {
        return LegacyStudyBuildBindingPlan::query()
            ->where('uuid', $reference)
            ->orWhere('plan_sha256', $reference)
            ->firstOrFail();
    }

    private function json(LegacyStudyBuildBindingPlan $plan): string
    {
        return json_encode([
            'uuid' => $plan->uuid,
            'status' => $plan->status,
            'plan_sha256' => $plan->plan_sha256,
            'binding_count' => $plan->binding_count,
            'issue_count' => $plan->issue_count,
            'result_sha256' => $plan->result_sha256,
            'plan' => $plan->plan,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
