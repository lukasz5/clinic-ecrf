<?php

namespace App\Console\Commands;

use App\Services\Operations\ClinicalOperationalBacklog;
use App\Services\Privacy\PrivacyHostOutboxService;
use Illuminate\Console\Command;

class PrivacyOperationsSweep extends Command
{
    protected $signature = 'clinic:privacy-operations-sweep {--limit=50 : Maximum outbox deliveries to attempt}';

    protected $description = 'Dispatch signed privacy host receipts and report overdue rights/incident clocks';

    public function handle(PrivacyHostOutboxService $outbox, ClinicalOperationalBacklog $backlog): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $delivery = $outbox->dispatchBatch($limit);
        $critical = $backlog->privacy();
        $status = ['delivery' => $delivery] + $critical;
        $this->line(json_encode($status, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $critical['critical_total'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
