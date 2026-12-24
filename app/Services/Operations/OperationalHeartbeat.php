<?php

namespace App\Services\Operations;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

class OperationalHeartbeat
{
    private const COMPONENTS = ['worker', 'scheduler'];

    public function beat(string $component): void
    {
        $this->assertComponent($component);

        Cache::put(
            $this->key($component),
            now()->getTimestamp(),
            now()->addSeconds((int) config('operations.heartbeat.ttl_seconds', 300)),
        );
    }

    /** @return array{healthy: bool, age_seconds: int|null, recorded_at: string|null} */
    public function inspect(string $component, ?int $maxAgeSeconds = null): array
    {
        $this->assertComponent($component);
        $recordedAt = Cache::get($this->key($component));
        if (! is_int($recordedAt) && ! ctype_digit((string) $recordedAt)) {
            return ['healthy' => false, 'age_seconds' => null, 'recorded_at' => null];
        }

        $timestamp = (int) $recordedAt;
        $age = max(0, now()->getTimestamp() - $timestamp);
        $maxAgeSeconds ??= (int) config("operations.heartbeat.{$component}_max_age_seconds", 120);

        return [
            'healthy' => $age <= $maxAgeSeconds,
            'age_seconds' => $age,
            'recorded_at' => now()->setTimestamp($timestamp)->utc()->toIso8601String(),
        ];
    }

    private function key(string $component): string
    {
        return (string) config('operations.heartbeat.prefix', 'clinic:operations:heartbeat:').$component;
    }

    private function assertComponent(string $component): void
    {
        if (! in_array($component, self::COMPONENTS, true)) {
            throw new InvalidArgumentException('Unsupported operational heartbeat component.');
        }
    }
}
