<?php

namespace App\Services\Privacy;

use RuntimeException;

final class PrivacyHostEndpointPolicy
{
    /** @return array{endpoint:string,host:string,port:int,path:string} */
    public function assertConfigured(): array
    {
        $endpoint = trim((string) config('clinic.privacy.host.endpoint'));
        $approvedHost = strtolower(trim((string) config('clinic.privacy.host.approved_host')));
        $approvedPort = (int) config('clinic.privacy.host.approved_port', 443);
        $approvedPath = trim((string) config('clinic.privacy.host.approved_path', '/events'));
        $parts = parse_url($endpoint);
        if (! is_array($parts)) {
            throw new RuntimeException('Privacy host endpoint is not a valid absolute URL.');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = (int) ($parts['port'] ?? 443);
        $path = (string) ($parts['path'] ?? '/');
        if ($scheme !== 'https'
            || $approvedHost === ''
            || ! preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $approvedHost)
            || ! hash_equals($approvedHost, $host)
            || $approvedPort < 1 || $approvedPort > 65535 || $port !== $approvedPort
            || $approvedPath === '' || $approvedPath[0] !== '/' || ! hash_equals($approvedPath, $path)
            || preg_match('/[\x00-\x1f\x7f]/', $path)
            || str_contains(rawurldecode($path), '..')
            || array_key_exists('user', $parts) || array_key_exists('pass', $parts)
            || array_key_exists('query', $parts) || array_key_exists('fragment', $parts)) {
            throw new RuntimeException('Privacy host endpoint violates the exact HTTPS host, port and path policy.');
        }

        return [
            'endpoint' => $endpoint,
            'host' => $host,
            'port' => $port,
            'path' => $path,
        ];
    }
}
