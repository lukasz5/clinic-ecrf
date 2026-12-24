<?php

namespace App\Console\Commands;

use App\Services\Operations\AuditChainOperationalHealth;
use Illuminate\Console\Command;

final class AuditChainSweep extends Command
{
    protected $signature = 'clinic:audit-chain-sweep {--force : Ignore a still-current verification checkpoint}';

    protected $description = 'Verify tenant audit chains and publish a bounded readiness checkpoint.';

    public function handle(AuditChainOperationalHealth $health): int
    {
        $result = $health->refresh((bool) $this->option('force'));
        if (! $this->getOutput()->isQuiet()) {
            $this->line(json_encode([
                'checked_at' => $result['checked_at'],
                'valid' => $result['valid'],
                'events_at_cutoff' => $result['events_at_cutoff'],
                'tenants_checked' => $result['tenants_checked'],
                'invalid_tenants' => $result['invalid_tenants'],
                'reused' => $result['reused'],
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }

        return $result['valid'] ? self::SUCCESS : self::FAILURE;
    }
}
