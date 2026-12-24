<?php

namespace App\Services\Ai;

use App\Models\AiReviewCase;
use App\Models\AiUseCaseRelease;
use App\Services\Audit\CanonicalJson;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ClinicalAiBrokerClient
{
    /** @return array{findings:array,confidence:?float,abstained:bool,provider_request_sha256:?string,input_tokens:?int,output_tokens:?int,latency_ms:int} */
    public function generate(AiReviewCase $case, AiUseCaseRelease $release): array
    {
        $baseUrl = rtrim((string) config('clinic.ai.broker_url'), '/');
        $secret = (string) config('clinic.ai.broker_shared_secret');
        $parts = parse_url($baseUrl);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $approvedHosts = config('clinic.ai.approved_broker_hosts', []);
        if ($release->provider !== (string) config('clinic.ai.broker_provider')) {
            throw new RuntimeException('AI release provider does not match the approved broker provider.');
        }
        if ($baseUrl === '' || $secret === '' || ! is_array($parts)
            || ! in_array($host, $approvedHosts, true)
            || array_key_exists('user', $parts) || array_key_exists('pass', $parts)
            || array_key_exists('query', $parts) || array_key_exists('fragment', $parts)
            || str_contains(rawurldecode((string) ($parts['path'] ?? '')), '..')) {
            throw new RuntimeException('AI broker configuration is incomplete or its host is not approved.');
        }
        if (config('app.env') === 'production'
            && (strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
                || (int) ($parts['port'] ?? 443) !== 443)) {
            throw new RuntimeException('AI broker must use HTTPS in production.');
        }
        if (! in_array((string) config('clinic.ai.retention_mode'), ['zero_retention', 'no_store'], true)) {
            throw new RuntimeException('AI broker retention mode must be zero_retention or no_store.');
        }
        if ((string) config('clinic.ai.data_region') === '') {
            throw new RuntimeException('AI broker data region must be approved explicitly.');
        }

        $requestPayload = [
            'contract' => 'clinic-ai-broker.v1',
            'case_uuid' => $case->uuid,
            'use_case' => $case->use_case,
            'release' => [
                'uuid' => $release->uuid,
                'version' => $release->version,
                'model' => $release->model,
                'model_version' => $release->model_version,
                'prompt_template_sha256' => $release->prompt_template_sha256,
                'validation_dataset_sha256' => $release->validation_dataset_sha256,
            ],
            'input' => [
                'classification' => $case->input_classification,
                'sha256' => $case->input_sha256,
                'manifest' => $case->input_manifest,
                'dlp_summary' => $case->dlp_summary,
            ],
            'guardrails' => [
                'raw_participant_data' => false,
                'human_review_required' => true,
                'autonomous_mutations' => false,
                'external_submission' => false,
                'retention_mode' => config('clinic.ai.retention_mode'),
                'data_region' => config('clinic.ai.data_region'),
            ],
        ];
        $body = CanonicalJson::encode($requestPayload);
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $signature = base64_encode(hash_hmac('sha256', $timestamp."\n".$nonce."\n".$body, $secret, true));
        $started = hrtime(true);
        $response = Http::timeout((int) config('clinic.ai.timeout_seconds', 30))
            ->withoutRedirecting()
            ->acceptJson()
            ->withHeaders([
                'X-Clinic-AI-Timestamp' => $timestamp,
                'X-Clinic-AI-Nonce' => $nonce,
                'X-Clinic-AI-Signature' => $signature,
            ])
            ->withBody($body, 'application/json')
            ->post($baseUrl.'/v1/clinical-ai/drafts');
        $latencyMs = (int) round((hrtime(true) - $started) / 1_000_000);
        if (! $response->successful()) {
            throw new RuntimeException('AI broker returned HTTP '.$response->status().'.');
        }
        $rawResponse = $response->body();
        $responseSignature = (string) $response->header('X-Clinic-AI-Signature');
        $expectedResponseSignature = base64_encode(hash_hmac('sha256', $rawResponse, $secret, true));
        if ($responseSignature === '' || ! hash_equals($expectedResponseSignature, $responseSignature)) {
            throw new RuntimeException('AI broker response signature is missing or invalid.');
        }
        $payload = $response->json();
        if (! is_array($payload)
            || ($payload['contract'] ?? null) !== 'clinic-ai-broker.v1'
            || ($payload['case_uuid'] ?? null) !== $case->uuid
            || ! is_array($payload['findings'] ?? null)) {
            throw new RuntimeException('AI broker response does not match the approved contract.');
        }
        $outputBytes = strlen(CanonicalJson::encode($payload['findings']));
        if ($outputBytes > (int) config('clinic.ai.max_output_bytes', 262144)) {
            throw new RuntimeException('AI broker output exceeds the approved size limit.');
        }
        $confidence = isset($payload['confidence']) ? (float) $payload['confidence'] : null;
        if ($confidence !== null && ($confidence < 0 || $confidence > 1)) {
            throw new RuntimeException('AI broker confidence must be between 0 and 1.');
        }

        return [
            'findings' => $payload['findings'],
            'confidence' => $confidence,
            'abstained' => (bool) ($payload['abstained'] ?? false),
            'provider_request_sha256' => isset($payload['provider_request_id'])
                ? hash('sha256', (string) $payload['provider_request_id'])
                : null,
            'input_tokens' => isset($payload['usage']['input_tokens']) ? (int) $payload['usage']['input_tokens'] : null,
            'output_tokens' => isset($payload['usage']['output_tokens']) ? (int) $payload['usage']['output_tokens'] : null,
            'latency_ms' => $latencyMs,
        ];
    }
}
