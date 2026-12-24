<?php

namespace App\Console\Commands;

use App\Services\Operations\AuditChainOperationalHealth;
use App\Services\Operations\ProductionPreflight;
use Illuminate\Console\Command;
use Throwable;

class ProductionPreflightCommand extends Command
{
    protected $signature = 'clinic:production-preflight {--json} {--skip-readiness}';

    protected $description = 'Fail closed when production security or operational prerequisites are missing.';

    public function handle(ProductionPreflight $preflight, AuditChainOperationalHealth $auditChain): int
    {
        if ($this->option('skip-readiness') && app()->environment('production')) {
            $this->error('Production release gates cannot skip runtime readiness.');

            return self::FAILURE;
        }

        try {
            $auditCheckpoint = $auditChain->refresh(force: true);
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Audit-chain checkpoint could not be produced. Deployment must not continue.');

            return self::FAILURE;
        }
        if (! $auditCheckpoint['valid']) {
            $this->error('Audit-chain verification failed. Deployment must not continue.');

            return self::FAILURE;
        }

        $result = $preflight->check(! $this->option('skip-readiness'));
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } elseif (! $this->getOutput()->isQuiet()) {
            foreach ($result['checks'] as $name => $check) {
                $this->components->twoColumnDetail($name, $check['status']);
            }
        }

        if (! $result['passed'] && ! $this->getOutput()->isQuiet()) {
            $this->error('Production preflight failed. Deployment must not continue.');
        }

        return $result['passed'] ? self::SUCCESS : self::FAILURE;
    }
}
