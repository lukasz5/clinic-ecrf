<?php

namespace App\Console\Commands;

use App\Services\Audit\CanonicalJson;
use App\Services\Operations\DisasterRecoveryEvidence;
use Illuminate\Console\Command;
use Throwable;

class DisasterRecoveryDrillCommand extends Command
{
    protected $signature = 'clinic:dr-drill
        {action=status : status, prepare or record}
        {--backup-id=}
        {--recovery-point= : ISO-8601 timestamp represented by the recovered data}
        {--started-at= : ISO-8601 drill start timestamp}
        {--completed-at= : ISO-8601 drill completion timestamp}
        {--environment-id= : Isolated recovery environment identifier}
        {--restore-evidence-id= : External restore/smoke evidence identifier}
        {--audit-evidence-id= : Audit-chain verification evidence identifier}
        {--operator-id= : Accountable operator identifier}
        {--attestation-id= : Independent DR attestation identifier}
        {--attestor-id= : Independent attestor identifier, different from operator}
        {--attested-at= : ISO-8601 independent attestation timestamp}
        {--attestation-signature= : Base64 Ed25519 signature over the prepared canonical payload}
        {--confirm= : Must equal RECORD-DR-DRILL}
        {--json}';

    protected $description = 'Report DR readiness or append independently verifiable restore-drill evidence.';

    public function handle(DisasterRecoveryEvidence $evidence): int
    {
        try {
            $action = strtolower((string) $this->argument('action'));
            if ($action === 'status') {
                return $this->status($evidence);
            }
            if ($action === 'prepare') {
                return $this->prepare($evidence);
            }
            if ($action !== 'record') {
                $this->error('Action must be status, prepare or record.');

                return self::INVALID;
            }
            if (! hash_equals('RECORD-DR-DRILL', (string) $this->option('confirm'))) {
                $this->error('Recording requires --confirm=RECORD-DR-DRILL.');

                return self::FAILURE;
            }

            $record = $evidence->record($this->drInput() + [
                'attestation_signature' => (string) $this->option('attestation-signature'),
            ]);

            if ($this->option('json')) {
                $this->line(json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            } else {
                $this->info('DR drill evidence was appended to the integrity chain.');
                $this->line('drill_id='.$record['drill_id']);
                $this->line('rpo_minutes='.$record['measured']['rpo_minutes']);
                $this->line('rto_minutes='.$record['measured']['rto_minutes']);
                $this->line('objectives_met='.($record['result']['objectives_met'] ? 'yes' : 'no'));
            }

            return $record['result']['objectives_met'] ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    private function prepare(DisasterRecoveryEvidence $evidence): int
    {
        $payload = $evidence->prepare($this->drInput());
        $canonical = CanonicalJson::encode($payload);
        if ($this->option('json')) {
            // No trailing newline: stdout is the exact byte sequence covered by
            // the detached Ed25519 signature.
            $this->output->write($canonical, false);
        } else {
            $this->info('Canonical DR attestation payload prepared. No evidence was recorded.');
            $this->line('payload_sha256='.hash('sha256', $canonical));
            $this->line('payload_base64='.base64_encode($canonical));
        }

        return self::SUCCESS;
    }

    private function status(DisasterRecoveryEvidence $evidence): int
    {
        $status = $evidence->status();
        if ($this->option('json')) {
            $this->line(json_encode($status, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $this->components->twoColumnDetail('DR evidence chain', $status['healthy'] ? 'ok' : 'failed');
            $this->line($status['message']);
            foreach ($status['meta'] as $name => $value) {
                $this->line($name.'='.(is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_SLASHES)));
            }
        }

        return $status['healthy'] ? self::SUCCESS : self::FAILURE;
    }

    /** @return array<string, string> */
    private function drInput(): array
    {
        return [
            'backup_id' => (string) $this->option('backup-id'),
            'recovery_point' => (string) $this->option('recovery-point'),
            'started_at' => (string) $this->option('started-at'),
            'completed_at' => (string) $this->option('completed-at'),
            'environment_id' => (string) $this->option('environment-id'),
            'restore_evidence_id' => (string) $this->option('restore-evidence-id'),
            'audit_evidence_id' => (string) $this->option('audit-evidence-id'),
            'operator_id' => (string) $this->option('operator-id'),
            'attestation_id' => (string) $this->option('attestation-id'),
            'attestor_id' => (string) $this->option('attestor-id'),
            'attested_at' => (string) $this->option('attested-at'),
        ];
    }
}
