<?php

namespace App\Services\Operations;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class InfrastructureProviderGate
{
    /** @return array<string, array{passed: bool, message: string}> */
    public function configurationChecks(): array
    {
        $checks = [];
        foreach ($this->providers() as $name => $provider) {
            $label = (string) ($provider['label'] ?? $name);
            foreach (['provider_id', 'contract_id', 'service_id', 'evidence_id'] as $field) {
                $checks["{$name}_{$field}"] = [
                    'passed' => $this->evidenceValue($provider[$field] ?? null),
                    'message' => "{$label}: {$field} must identify qualified external evidence.",
                ];
            }
            $checks["{$name}_evidence_fresh"] = [
                'passed' => $this->validEvidenceTimestamp($provider['evidence_at'] ?? null),
                'message' => "{$label}: evidence timestamp must be current and within the configured maximum age.",
            ];
            $checks["{$name}_health_url"] = [
                'passed' => $this->validHealthUrl($provider['health_url'] ?? null),
                'message' => "{$label}: a credential-free HTTPS health URL is required.",
            ];
        }

        $checks += $this->attributeChecks();

        return $checks;
    }

    /** @return array<string, array{status: string, message: string, meta: array<string, mixed>}> */
    public function healthChecks(): array
    {
        $checks = [];
        foreach ($this->providers() as $name => $provider) {
            $url = (string) ($provider['health_url'] ?? '');
            if (! $this->validHealthUrl($url)) {
                $checks["provider_{$name}"] = $this->failed('Provider health URL is invalid or missing.');

                continue;
            }

            $checks["provider_{$name}"] = $this->probe($name, $url);
        }

        return $checks;
    }

    /** @return array<string, array<string, mixed>> */
    private function providers(): array
    {
        $providers = config('operations.infrastructure.providers', []);
        $offsite = config('operations.backup.offsite', []);
        $providers['offsite_backup'] = [
            'label' => 'Immutable off-site backup',
            'provider_id' => $offsite['provider_id'] ?? null,
            'contract_id' => $offsite['contract_id'] ?? null,
            'service_id' => $offsite['repository_id'] ?? null,
            'evidence_id' => $offsite['replication_target_id'] ?? null,
            'evidence_at' => $offsite['evidence_at'] ?? null,
            'health_url' => $offsite['health_url'] ?? null,
            'attributes' => $offsite,
        ];

        return is_array($providers) ? $providers : [];
    }

    /** @return array<string, array{passed: bool, message: string}> */
    private function attributeChecks(): array
    {
        $providers = $this->providers();
        $ha = $providers['ha']['attributes'] ?? [];
        $kms = $providers['kms']['attributes'] ?? [];
        $waf = $providers['waf']['attributes'] ?? [];
        $siem = $providers['siem']['attributes'] ?? [];
        $smtp = $providers['smtp']['attributes'] ?? [];
        $onCall = $providers['on_call']['attributes'] ?? [];
        $offsite = $providers['offsite_backup']['attributes'] ?? [];

        return [
            'ha_redis_cluster' => ['passed' => $this->evidenceValue($ha['redis_cluster_id'] ?? null), 'message' => 'HA Redis cluster id is required.'],
            'ha_storage_service' => ['passed' => $this->evidenceValue($ha['storage_service_id'] ?? null), 'message' => 'HA storage service id is required.'],
            'ha_availability_zones' => ['passed' => (int) ($ha['availability_zones'] ?? 0) >= 2, 'message' => 'HA must declare at least two availability zones/failure domains.'],
            'kms_key_version' => ['passed' => $this->evidenceValue($kms['key_version_id'] ?? null), 'message' => 'KMS key version id is required.'],
            'waf_tls_certificate' => ['passed' => $this->evidenceValue($waf['tls_certificate_id'] ?? null), 'message' => 'TLS certificate id is required.'],
            'waf_dns_failover' => ['passed' => $this->evidenceValue($waf['dns_failover_id'] ?? null), 'message' => 'DNS/edge failover id is required.'],
            'siem_alert_rule' => ['passed' => $this->evidenceValue($siem['alert_rule_id'] ?? null), 'message' => 'SIEM alert rule id is required.'],
            'siem_retention' => ['passed' => (int) ($siem['retention_days'] ?? 0) > 0, 'message' => 'SIEM retention must be explicitly greater than zero days.'],
            'smtp_dkim' => ['passed' => $this->evidenceValue($smtp['dkim_evidence_id'] ?? null), 'message' => 'SMTP DKIM evidence id is required.'],
            'smtp_dmarc' => ['passed' => $this->evidenceValue($smtp['dmarc_policy_id'] ?? null), 'message' => 'SMTP DMARC policy id is required.'],
            'on_call_escalation' => ['passed' => $this->evidenceValue($onCall['escalation_policy_id'] ?? null), 'message' => 'On-call escalation policy id is required.'],
            'on_call_schedule' => ['passed' => $this->evidenceValue($onCall['schedule_id'] ?? null), 'message' => 'On-call schedule id is required.'],
            'offsite_region' => ['passed' => $this->evidenceValue($offsite['region'] ?? null), 'message' => 'Off-site backup region is required.'],
            'offsite_replication' => ['passed' => $this->evidenceValue($offsite['replication_target_id'] ?? null), 'message' => 'Off-site replication target id is required.'],
            'offsite_object_lock' => ['passed' => strtoupper((string) ($offsite['object_lock_mode'] ?? '')) === 'COMPLIANCE', 'message' => 'Off-site object lock must use COMPLIANCE mode.'],
            'offsite_retention' => ['passed' => (int) ($offsite['retention_days'] ?? 0) > 0, 'message' => 'Off-site immutable retention must be explicitly greater than zero days.'],
        ];
    }

    /** @return array{status: string, message: string, meta: array<string, mixed>} */
    private function probe(string $name, string $url): array
    {
        $cacheSeconds = max(0, (int) config('operations.infrastructure.health_cache_seconds', 30));
        $callback = function () use ($name, $url): array {
            try {
                $response = Http::acceptJson()
                    ->withOptions(['allow_redirects' => false])
                    ->connectTimeout(max(1, (int) config('operations.infrastructure.health_timeout_seconds', 3)))
                    ->timeout(max(1, (int) config('operations.infrastructure.health_timeout_seconds', 3)))
                    ->get($url);

                return $response->successful()
                    ? $this->ok('External provider health endpoint returned success.', ['provider' => $name, 'host' => parse_url($url, PHP_URL_HOST)])
                    : $this->failed('External provider health endpoint returned a non-success status.', ['provider' => $name, 'host' => parse_url($url, PHP_URL_HOST), 'http_status' => $response->status()]);
            } catch (ConnectionException $exception) {
                return $this->failed('External provider health endpoint could not be reached.', ['provider' => $name, 'host' => parse_url($url, PHP_URL_HOST)]);
            } catch (Throwable $exception) {
                report($exception);

                return $this->failed('External provider health probe raised an exception.', ['provider' => $name, 'exception' => $exception::class]);
            }
        };

        if ($cacheSeconds === 0) {
            return $callback();
        }

        return Cache::remember('clinic:operations:provider-health:'.hash('sha256', $url), $cacheSeconds, $callback);
    }

    private function evidenceValue(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $normalized = strtolower(trim($value));

        return $normalized !== ''
            && ! in_array($normalized, ['null', 'none', 'unknown', 'pending', 'todo', 'tbd'], true)
            && ! str_contains($normalized, 'change-me')
            && ! str_contains($normalized, 'changeme')
            && ! str_contains($normalized, 'example');
    }

    private function validHealthUrl(mixed $value): bool
    {
        if (! is_string($value) || ! $this->evidenceValue($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($value);

        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'https'
            && filled($parts['host'] ?? null)
            && ! array_key_exists('user', $parts)
            && ! array_key_exists('pass', $parts)
            && ! array_key_exists('query', $parts)
            && ! array_key_exists('fragment', $parts);
    }

    private function validEvidenceTimestamp(mixed $value): bool
    {
        if (! is_string($value) || trim($value) === '') {
            return false;
        }

        $maximumAge = (int) config('operations.infrastructure.evidence_max_age_days', 0);
        if ($maximumAge <= 0) {
            return false;
        }

        try {
            $timestamp = CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return false;
        }

        return ! $timestamp->isAfter(now()->utc()->addMinutes(5))
            && $timestamp->greaterThanOrEqualTo(now()->utc()->subDays($maximumAge));
    }

    /** @param array<string, mixed> $meta
     * @return array{status: string, message: string, meta: array<string, mixed>}
     */
    private function ok(string $message, array $meta = []): array
    {
        return ['status' => 'ok', 'message' => $message, 'meta' => $meta];
    }

    /** @param array<string, mixed> $meta
     * @return array{status: string, message: string, meta: array<string, mixed>}
     */
    private function failed(string $message, array $meta = []): array
    {
        return ['status' => 'failed', 'message' => $message, 'meta' => $meta];
    }
}
