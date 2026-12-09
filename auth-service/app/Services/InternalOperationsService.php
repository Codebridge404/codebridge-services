<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Shared internal HTTP client for authenticated service-to-service calls to operations-service.
 */
class InternalOperationsService
{
    public function isConfigured(): bool
    {
        return $this->baseUrl() !== '' && $this->token() !== '';
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public function get(string $path, array $query = []): ?Response
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            return Http::timeout($this->timeoutSeconds())
                ->withHeaders(['X-Internal-Service-Token' => $this->token()])
                ->get($this->baseUrl().'/'.ltrim($path, '/'), $query);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function post(string $path, array $payload = []): ?Response
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            return Http::timeout($this->timeoutSeconds())
                ->withHeaders(['X-Internal-Service-Token' => $this->token()])
                ->post($this->baseUrl().'/'.ltrim($path, '/'), $payload);
        } catch (\Throwable) {
            return null;
        }
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.internal.operations_url', ''), '/');
    }

    private function token(): string
    {
        return (string) config('services.internal.token', '');
    }

    private function timeoutSeconds(): float
    {
        return max(0.2, ((int) config('services.internal.timeout_ms', 1500)) / 1000);
    }
}
