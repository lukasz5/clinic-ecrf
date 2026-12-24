<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Audit\AuditChainVerifier;
use Illuminate\Console\Command;

class VerifyAuditChain extends Command
{
    protected $signature = 'clinic:audit-verify {tenant : Tenant UUID or slug} {--json}';

    protected $description = 'Verify every cryptographic link in a tenant audit trail.';

    public function handle(AuditChainVerifier $verifier): int
    {
        $tenant = Tenant::query()
            ->where('uuid', $this->argument('tenant'))
            ->orWhere('slug', $this->argument('tenant'))
            ->first();
        if (! $tenant) {
            $this->error('Tenant not found.');

            return self::FAILURE;
        }

        $result = $verifier->verify($tenant);
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $this->components->twoColumnDetail('Audit events checked', (string) $result['checked']);
            $this->components->twoColumnDetail('Chain valid', $result['valid'] ? '<fg=green>yes</>' : '<fg=red>no</>');
            if (! $result['valid']) {
                $this->error('Failed at '.$result['failed_event_uuid'].' ('.$result['reason'].').');
            }
        }

        return $result['valid'] ? self::SUCCESS : self::FAILURE;
    }
}
