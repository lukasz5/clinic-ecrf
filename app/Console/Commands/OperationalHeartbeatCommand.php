<?php

namespace App\Console\Commands;

use App\Services\Operations\OperationalHeartbeat;
use Illuminate\Console\Command;
use InvalidArgumentException;

class OperationalHeartbeatCommand extends Command
{
    protected $signature = 'clinic:heartbeat {component : worker or scheduler} {--check} {--max-age=}';

    protected $description = 'Record or check a worker/scheduler heartbeat in the shared cache.';

    public function handle(OperationalHeartbeat $heartbeat): int
    {
        $component = (string) $this->argument('component');

        try {
            if ($this->option('check')) {
                $maxAge = $this->option('max-age');
                $state = $heartbeat->inspect($component, $maxAge === null ? null : max(1, (int) $maxAge));
                if (! $this->getOutput()->isQuiet()) {
                    $this->line(json_encode($state, JSON_UNESCAPED_SLASHES));
                }

                return $state['healthy'] ? self::SUCCESS : self::FAILURE;
            }

            $heartbeat->beat($component);
            if (! $this->getOutput()->isQuiet()) {
                $this->info("Recorded {$component} heartbeat.");
            }

            return self::SUCCESS;
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }
    }
}
