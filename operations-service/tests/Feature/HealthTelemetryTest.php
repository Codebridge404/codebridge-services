<?php

namespace Tests\Feature;

use App\Http\Controllers\HealthController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class HealthTelemetryTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_health_endpoint_contains_no_runtime_or_fpm_worker_details(): void
    {
        $response = $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('status', 'healthy')
            ->assertJsonPath('service', 'operations-service');

        $payload = $response->json();
        $this->assertArrayNotHasKey('runtime', $payload);
        $this->assertArrayNotHasKey('database', $payload);
        $this->assertStringNotContainsString('fpm_workers', (string) $response->getContent());
        $this->assertStringNotContainsString('total-processes', (string) $response->getContent());
    }

    public function test_internal_health_endpoint_reports_fpm_workers_and_unmeasured_sqlite_connections_without_inventing_one(): void
    {
        $response = $this->withHeaders(['X-Internal-Telemetry' => '1'])
            ->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('status', 'healthy')
            ->assertJsonPath('database.connected', true)
            ->assertJsonPath('database.connectionsAvailable', false)
            ->assertJsonPath('database.threadsConnected', 0);

        $runtime = $response->json('runtime');
        $this->assertIsArray($runtime);
        $this->assertArrayHasKey('fpm_workers', $runtime);
        // Under PHPUnit CLI, fpm_get_status() is unavailable -> null (never fabricated)
        $this->assertNull($runtime['fpm_workers']);
        $this->assertArrayNotHasKey('processes', $runtime);
    }

    public function test_internal_health_reports_simulated_aggregate_fpm_worker_count_only(): void
    {
        $controller = new class extends HealthController
        {
            public ?int $simulatedWorkers = 4;

            protected function readFpmWorkerCount(): ?int
            {
                return $this->simulatedWorkers;
            }
        };

        $req = Request::create('/api/v1/health', 'GET', [], [], [], [
            'HTTP_X_INTERNAL_TELEMETRY' => '1',
        ]);

        $res4 = $controller->health($req)->getData(true);
        $this->assertSame(4, $res4['runtime']['fpm_workers']);
        $this->assertFalse($res4['database']['connectionsAvailable']);
        $this->assertSame(0, $res4['database']['threadsConnected']);

        $controller->simulatedWorkers = 0;
        $res0 = $controller->health($req)->getData(true);
        $this->assertSame(0, $res0['runtime']['fpm_workers']);

        $controller->simulatedWorkers = null;
        $resNull = $controller->health($req)->getData(true);
        $this->assertNull($resNull['runtime']['fpm_workers']);
    }
}
