<?php

namespace App\Services\Operations;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class OperationalReadiness
{
    public function __construct(
        private readonly Migrator $migrator,
        private readonly OperationalHeartbeat $heartbeat,
        private readonly InfrastructureProviderGate $providers,
        private readonly DisasterRecoveryEvidence $disasterRecovery,
        private readonly ClinicalOperationalBacklog $backlog,
        private readonly AuditChainOperationalHealth $auditChain,
    ) {}

    /** @return array{ready: bool, checked_at: string, release: string, checks: array<string, array<string, mixed>>} */
    public function check(
        bool $includeHeartbeats = true,
        bool $startupOnly = false,
    ): array {
        $checks = [];
        $checks['database'] = $this->probe(function (): array {
            DB::select('select 1');

            return $this->ok('Database connection accepted a query.');
        });
        $checks['migrations'] = $this->probe(function (): array {
            if (! $this->migrator->repositoryExists()) {
                return $this->failed('Migration repository is missing.');
            }

            $available = array_keys($this->migrator->getMigrationFiles(database_path('migrations')));
            $pending = array_values(array_diff($available, $this->migrator->getRepository()->getRan()));

            return $pending === []
                ? $this->ok('Database schema is current.', ['pending' => 0])
                : $this->failed('Database has pending migrations.', ['pending' => count($pending)]);
        });
        $checks['cache'] = $this->probe(function (): array {
            $key = 'clinic:readiness:'.Str::uuid();
            Cache::put($key, 'ok', 15);
            $value = Cache::pull($key);

            return $value === 'ok'
                ? $this->ok('Cache write/read/delete probe succeeded.')
                : $this->failed('Cache probe returned an unexpected value.');
        });
        $checks['storage'] = $this->probe(function (): array {
            $path = (string) config('operations.readiness.storage_path');
            $minimum = (int) config('operations.readiness.minimum_free_bytes', 104857600);
            $free = is_dir($path) ? disk_free_space($path) : false;

            if (! is_dir($path) || ! is_writable($path)) {
                return $this->failed('Private storage is missing or not writable.');
            }
            if ($free === false || $free < $minimum) {
                return $this->failed('Private storage free-space threshold was not met.', ['free_bytes' => $free]);
            }

            return $this->ok('Private storage is writable.', ['free_bytes' => $free]);
        });
        $checks['queue'] = $this->probe(fn (): array => $startupOnly
            ? $this->checkQueueBootstrap()
            : $this->checkQueue());

        if (! $startupOnly) {
            $checks['failed_jobs'] = $this->probe(fn (): array => $this->checkFailedJobs());
            $checks['privacy_operations'] = $this->probe(function (): array {
                $backlog = $this->backlog->privacy();

                return $backlog['critical_total'] > 0
                    ? $this->failed('Privacy operations have critical unresolved work.', $backlog)
                    : $this->ok('Privacy operations have no critical backlog.', $backlog);
            });
            $checks['regulated_operations'] = $this->probe(function (): array {
                $backlog = $this->backlog->regulated();

                return $backlog['critical_total'] > 0
                    ? $this->failed('Regulated operations have critical unresolved work.', $backlog)
                    : $this->ok('Regulated operations have no critical backlog.', $backlog);
            });
            $checks['audit_chain'] = $this->probe(function (): array {
                $status = $this->auditChain->status();

                return $status['healthy']
                    ? $this->ok($status['message'], $status['meta'])
                    : $this->failed($status['message'], $status['meta']);
            });
        }

        if ($includeHeartbeats && ! $startupOnly) {
            foreach (['worker', 'scheduler'] as $component) {
                if (! (bool) config("operations.heartbeat.require_{$component}", false)) {
                    $checks["{$component}_heartbeat"] = $this->ok('Heartbeat is not required in this environment.', ['required' => false]);

                    continue;
                }

                $checks["{$component}_heartbeat"] = $this->probe(function () use ($component): array {
                    $state = $this->heartbeat->inspect($component);

                    return $state['healthy']
                        ? $this->ok(ucfirst($component).' heartbeat is current.', $state)
                        : $this->failed(ucfirst($component).' heartbeat is missing or stale.', $state);
                });
            }
        }

        if (! $startupOnly && (bool) config('operations.infrastructure.require_runtime_health', false)) {
            foreach ($this->providers->healthChecks() as $name => $providerCheck) {
                $checks[$name] = $providerCheck;
            }

            $checks['disaster_recovery'] = $this->probe(function (): array {
                $status = $this->disasterRecovery->status();

                return $status['healthy']
                    ? $this->ok($status['message'], $status['meta'])
                    : $this->failed($status['message'], $status['meta']);
            });
        }

        return [
            'ready' => collect($checks)->doesntContain(fn (array $check): bool => $check['status'] === 'failed'),
            'checked_at' => now()->utc()->toIso8601String(),
            'release' => (string) config('operations.release', 'development'),
            'checks' => $checks,
        ];
    }

    /** @return array<string, mixed> */
    private function checkQueue(): array
    {
        $connectionName = (string) config('queue.default');
        $connection = config("queue.connections.{$connectionName}", []);
        if (($connection['driver'] ?? null) !== 'database') {
            return $this->warning('Queue depth probe is only implemented for the database driver.', ['connection' => $connectionName]);
        }

        $database = $connection['connection'] ?: config('database.default');
        $table = (string) ($connection['table'] ?? 'jobs');
        if (! Schema::connection($database)->hasTable($table)) {
            return $this->failed('Queue table is missing.');
        }

        $query = DB::connection($database)->table($table);
        $depth = $query->count();
        $oldest = $query->where('available_at', '<=', now()->getTimestamp())->min('created_at');
        $age = $oldest === null ? 0 : max(0, now()->getTimestamp() - (int) $oldest);
        $maximumAge = (int) config('operations.readiness.maximum_ready_queue_age_seconds', 900);

        return $age > $maximumAge
            ? $this->failed('Ready queue age exceeded the operational threshold.', ['depth' => $depth, 'oldest_ready_age_seconds' => $age])
            : $this->ok('Queue table is reachable.', ['depth' => $depth, 'oldest_ready_age_seconds' => $age]);
    }

    /** @return array<string, mixed> */
    private function checkQueueBootstrap(): array
    {
        $connectionName = (string) config('queue.default');
        $connection = config("queue.connections.{$connectionName}", []);
        if (($connection['driver'] ?? null) !== 'database') {
            return $this->warning('Startup queue-table probe is only required for the database driver.', [
                'connection' => $connectionName,
            ]);
        }

        $database = $connection['connection'] ?: config('database.default');
        $table = (string) ($connection['table'] ?? 'jobs');
        if (! Schema::connection($database)->hasTable($table)) {
            return $this->failed('Queue table is missing.');
        }
        DB::connection($database)->table($table)->limit(1)->exists();

        return $this->ok('Queue table is reachable.');
    }

    /** @return array<string, mixed> */
    private function checkFailedJobs(): array
    {
        $database = (string) config('queue.failed.database', config('database.default'));
        $table = (string) config('queue.failed.table', 'failed_jobs');
        if (! Schema::connection($database)->hasTable($table)) {
            return $this->failed('Failed-jobs table is missing.');
        }

        $count = DB::connection($database)->table($table)->count();
        $maximum = (int) config('operations.readiness.maximum_failed_jobs', 25);
        if ($count > $maximum) {
            return $this->failed('Failed-jobs threshold was exceeded.', ['count' => $count]);
        }

        return $count > 0
            ? $this->warning('Failed jobs require operator review.', ['count' => $count])
            : $this->ok('No failed jobs are recorded.', ['count' => 0]);
    }

    /** @return array<string, mixed> */
    private function probe(callable $probe): array
    {
        try {
            return $probe();
        } catch (Throwable $exception) {
            report($exception);

            return $this->failed('Operational probe raised an exception.', ['exception' => $exception::class]);
        }
    }

    /** @return array<string, mixed> */
    private function ok(string $message, array $meta = []): array
    {
        return ['status' => 'ok', 'message' => $message, 'meta' => $meta];
    }

    /** @return array<string, mixed> */
    private function warning(string $message, array $meta = []): array
    {
        return ['status' => 'warning', 'message' => $message, 'meta' => $meta];
    }

    /** @return array<string, mixed> */
    private function failed(string $message, array $meta = []): array
    {
        return ['status' => 'failed', 'message' => $message, 'meta' => $meta];
    }
}
