<?php

namespace App\Console\Commands;

use App\Services\Operations\OperationalReadiness;
use Illuminate\Console\Command;

class CheckOperationalReadiness extends Command
{
    protected $signature = 'clinic:readiness
        {--json}
        {--startup-only : Container bootstrap probe; excludes operational, audit and external-provider gates}
        {--skip-heartbeats}';

    protected $description = 'Check runtime dependencies, DR evidence, external providers and operational heartbeats.';

    public function handle(OperationalReadiness $readiness): int
    {
        $result = $readiness->check(
            ! $this->option('skip-heartbeats'),
            (bool) $this->option('startup-only'),
        );
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } elseif (! $this->getOutput()->isQuiet()) {
            foreach ($result['checks'] as $name => $check) {
                $this->components->twoColumnDetail($name, $check['status']);
            }
        }

        return $result['ready'] ? self::SUCCESS : self::FAILURE;
    }
}
