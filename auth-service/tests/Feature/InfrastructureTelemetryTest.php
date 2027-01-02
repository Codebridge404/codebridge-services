<?php

namespace Tests\Feature;

use App\Models\Auth\User;
use App\Services\InfrastructureTelemetryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InfrastructureTelemetryTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsSuperAdmin(): User
    {
        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
        ]);
        Sanctum::actingAs($superAdmin, ['*']);

        return $superAdmin;
    }

    public function test_non_super_admin_cannot_access_infrastructure_endpoints(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/v1/super-admin/infrastructure/telemetry')->assertStatus(403);
        $this->getJson('/api/v1/super-admin/infrastructure/storage')->assertStatus(403);
        $this->postJson('/api/v1/super-admin/infrastructure/storage/test')->assertStatus(403);
    }

    public function test_telemetry_returns_real_host_cpu_memory_and_database_metrics(): void
    {
        Storage::fake('s3');
        $this->actingAsSuperAdmin();

        $res = $this->getJson('/api/v1/super-admin/infrastructure/telemetry');

        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'version',
                    'hostMetrics' => [
                        'cpu_percent',
                        'container_cpu_percent',
                        'cpu_cores',
                        'load_average',
                        'php_memory_mb',
                        'php_peak_memory_mb',
                        'disk_total_gb',
                        'disk_used_gb',
                        'disk_free_gb',
                    ],
                    'services',
                    'authDb' => ['name', 'connected', 'version', 'latency', 'sizeMb', 'threadsConnected', 'tables'],
                    'operationsDb',
                    'entityCounts' => ['tenants', 'users', 'outlets', 'roles'],
                    'queueMetrics',
                    'timestamp',
                ],
            ]);

        $data = $res->json('data');
        $this->assertGreaterThanOrEqual(1, $data['hostMetrics']['cpu_cores']);
        $this->assertGreaterThanOrEqual(0, $data['hostMetrics']['cpu_percent']);
        $this->assertLessThanOrEqual(100, $data['hostMetrics']['cpu_percent']);
        $this->assertSame(1, $data['entityCounts']['users']);

        // Confirm no hardcoded fake uptime "99.99%" or "99.98%" remains on any service node
        foreach ($data['services'] as $svc) {
            $this->assertNotSame('99.99%', $svc['uptime']);
            $this->assertNotSame('99.98%', $svc['uptime']);
        }
    }

    public function test_storage_config_reports_real_configured_bucket_and_actual_file_counts(): void
    {
        Storage::fake('s3');
        config([
            'filesystems.disks.s3.endpoint' => 'http://minio:9000',
            'filesystems.disks.s3.bucket' => 'codebridge-auth-live',
            'filesystems.disks.s3.region' => 'ap-southeast-1',
            'filesystems.disks.s3.key' => 'AKIA_SUPER_SECRET_KEY_VALUE',
        ]);

        Storage::disk('s3')->put('avatars/u1.webp', str_repeat('a', 1024));
        Storage::disk('s3')->put('logos/t1.webp', str_repeat('b', 2048));

        $this->actingAsSuperAdmin();

        $res = $this->getJson('/api/v1/super-admin/infrastructure/storage');

        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.provider', 'minio')
            ->assertJsonPath('data.endpoint', 'http://minio:9000')
            ->assertJsonPath('data.default_bucket', 'codebridge-auth-live')
            ->assertJsonPath('data.region', 'ap-southeast-1')
            ->assertJsonPath('data.files_count', 2)
            ->assertJsonPath('data.used_bytes', 3072)
            ->assertJsonPath('data.access_key_masked', 'AKIA********');

        // Ensure raw key is never leaked
        $this->assertStringNotContainsString('SUPER_SECRET', $res->getContent());
    }

    public function test_storage_connection_test_performs_real_write_read_delete_and_cleans_up(): void
    {
        Storage::fake('s3');
        config([
            'filesystems.disks.s3.endpoint' => 'http://minio:9000',
            'filesystems.disks.s3.bucket' => 'codebridge-auth',
        ]);

        $this->actingAsSuperAdmin();

        $res = $this->postJson('/api/v1/super-admin/infrastructure/storage/test');

        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'healthy')
            ->assertJsonPath('data.read_write_test', 'PASSED')
            ->assertJsonPath('data.bucket_accessible', true)
            ->assertJsonPath('data.bucket', 'codebridge-auth');

        // Verify temporary probe file was deleted cleanly
        $this->assertEmpty(Storage::disk('s3')->allFiles());
    }

    public function test_storage_connection_test_blocks_ssrf_custom_endpoints(): void
    {
        Storage::fake('s3');
        config([
            'filesystems.disks.s3.endpoint' => 'http://minio:9000',
            'filesystems.disks.s3.bucket' => 'codebridge-auth',
        ]);

        $this->actingAsSuperAdmin();

        $res = $this->postJson('/api/v1/super-admin/infrastructure/storage/test', [
            'endpoint' => 'http://169.254.169.254:80',
        ]);

        $res->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.read_write_test', 'FAILED')
            ->assertJsonPath('data.bucket_accessible', false);
    }

    public function test_storage_connection_test_fails_when_real_endpoint_is_unconfigured_or_offline(): void
    {
        config([
            'filesystems.disks.s3.endpoint' => 'http://127.0.0.1:59999',
            'filesystems.disks.s3.bucket' => 'codebridge-auth',
        ]);

        $this->actingAsSuperAdmin();

        $res = $this->postJson('/api/v1/super-admin/infrastructure/storage/test');

        $res->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.status', 'offline')
            ->assertJsonPath('data.read_write_test', 'FAILED')
            ->assertJsonPath('data.bucket_accessible', false);
    }

    public function test_telemetry_separates_auth_and_operations_fpm_workers_and_db_connections_with_availability_flags(): void
    {
        Storage::fake('s3');
        $this->actingAsSuperAdmin();

        $fakeTelemetry = new class extends InfrastructureTelemetryService
        {
            public ?int $simulatedAuthWorkers = 3;

            public ?int $simulatedOpsWorkers = 4;

            public bool $authDbMeasured = true;

            public int $authDbConnections = 2;

            public bool $opsDbMeasured = true;

            public int $opsDbConnections = 1;

            protected function readLocalFpmWorkerCount(): ?int
            {
                return $this->simulatedAuthWorkers;
            }

            public function collectDatabaseMetrics(?string $connectionName = null): array
            {
                return [
                    'name' => 'codebridge_auth',
                    'connected' => true,
                    'status' => 'healthy',
                    'version' => 'MySQL 8.0',
                    'latency' => 1.2,
                    'sizeMb' => 12.5,
                    'threadsConnected' => $this->authDbMeasured ? $this->authDbConnections : 0,
                    'threadsRunning' => 1,
                    'connectionsAvailable' => $this->authDbMeasured,
                    'uptimeSeconds' => 3600,
                    'uptime' => '1h 0m 0s',
                    'cpu' => 'N/A',
                    'memory' => '12.5 MB (10 tables)',
                    'tables' => [],
                ];
            }

            public function probeOperationsRuntime(): array
            {
                return [
                    'available' => true,
                    'latency' => 14.5,
                    'status' => 'healthy',
                    'runtime' => [
                        'laravel_version' => '11.0.0',
                        'php_version' => '8.3.0',
                        'cpu_percent' => 1.2,
                        'container_memory_mb' => 64.0,
                        'memory_limit_mb' => 512.0,
                        'uptime_seconds' => 3600,
                        'fpm_workers' => $this->simulatedOpsWorkers,
                    ],
                    'database' => [
                        'name' => 'codebridge_operations',
                        'connected' => true,
                        'version' => 'MySQL 8.0',
                        'latency' => 2.1,
                        'sizeMb' => 18.0,
                        'threadsConnected' => $this->opsDbMeasured ? $this->opsDbConnections : 0,
                        'threadsRunning' => 1,
                        'connectionsAvailable' => $this->opsDbMeasured,
                        'uptimeSeconds' => 3600,
                        'tables' => [],
                    ],
                    'entityCounts' => [],
                    'queueMetrics' => ['pending_jobs' => 0, 'failed_jobs' => 0],
                ];
            }

            public function collectDockerContainerStats(array $containerNames): array
            {
                return [];
            }

            public function probeGatewayNginxStatus(): array
            {
                return [
                    'available' => true,
                    'latency' => 1.0,
                    'active_connections' => 7,
                    'accepts' => 10,
                    'handled' => 10,
                    'requests' => 50,
                    'reading' => 0,
                    'writing' => 1,
                    'waiting' => 6,
                ];
            }

            public function probeAuthRedis(): array
            {
                return [
                    'status' => 'healthy',
                    'latency' => 0.8,
                    'uptime' => '1h',
                    'memory' => '2 MB',
                    'memory_short' => '2 MB',
                    'cpu' => '0.1%',
                    'connections' => 5,
                    'version' => 'Redis 7.2',
                ];
            }

            public function probeRemoteRedis(string $host, int $port = 6379, float $timeout = 0.6, ?string $password = null): array
            {
                return [
                    'status' => 'healthy',
                    'latency' => 0.9,
                    'uptime' => '1h',
                    'memory' => '3 MB',
                    'memory_short' => '3 MB',
                    'cpu' => '0.2%',
                    'connections' => 4,
                    'version' => 'Redis 7.2',
                ];
            }
        };

        $this->app->instance(InfrastructureTelemetryService::class, $fakeTelemetry);

        // Case A & F: Distinct Auth (3) and Operations (4) worker pools + separate DB connections
        $res = $this->getJson('/api/v1/super-admin/infrastructure/telemetry')->assertOk();
        $services = collect($res->json('data.services'))->keyBy('id');

        $this->assertSame(3, $services['auth-service']['fpmWorkers']);
        $this->assertSame(2, $services['auth-service']['connections']);
        $this->assertTrue($services['auth-service']['connectionsAvailable']);

        $this->assertSame(4, $services['operations-service']['fpmWorkers']);
        $this->assertSame(1, $services['operations-service']['connections']);
        $this->assertTrue($services['operations-service']['connectionsAvailable']);

        // DB CPU never leaks thread counts
        $this->assertSame('N/A', $services['auth-mysql-db']['cpu']);
        $this->assertSame('N/A', $services['operations-mysql-db']['cpu']);
        $this->assertFalse($services['minio-storage']['connectionsAvailable']);

        // Case C & D: Operations FPM null NEVER falls back to Auth pool; failed MySQL status sets connectionsAvailable=false
        $fakeTelemetry->simulatedOpsWorkers = null;
        $fakeTelemetry->opsDbMeasured = false;
        $fakeTelemetry->authDbConnections = 0; // Case E: measured zero stays 0 with connectionsAvailable=true

        $res2 = $this->getJson('/api/v1/super-admin/infrastructure/telemetry')->assertOk();
        $services2 = collect($res2->json('data.services'))->keyBy('id');

        $this->assertSame(3, $services2['auth-service']['fpmWorkers']);
        $this->assertSame(0, $services2['auth-service']['connections']);
        $this->assertTrue($services2['auth-service']['connectionsAvailable']);

        $this->assertNull($services2['operations-service']['fpmWorkers']);
        $this->assertSame(0, $services2['operations-service']['connections']);
        $this->assertFalse($services2['operations-service']['connectionsAvailable']);
        $this->assertFalse($res2->json('data.operationsDb.connectionsAvailable'));
        $this->assertTrue($res2->json('data.authDb.connectionsAvailable'));
    }
}
