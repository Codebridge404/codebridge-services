<?php

namespace Tests\Feature;

use App\Http\Controllers\System\VpsController;
use Tests\TestCase;

class VpsTest extends TestCase
{
    public function test_missing_temperature_is_not_zero(): void
    {
        config(['vps.node_name' => null]);
        $rows = [
            ['metric' => ['field' => 'name', 'nodename' => 'stage'], 'value' => [time(), '1']],
            ['metric' => ['field' => 'fresh'], 'value' => [time(), (string) time()]],
            ['metric' => ['field' => 'cpu'], 'value' => [time(), '0']],
        ];
        $data = (new VpsController)->normalize($rows, ['name', 'fresh', 'temp', 'cpu']);
        $this->assertSame('stage', $data['name']);
        $this->assertSame(0.0, $data['cpu']);
        $this->assertNull($data['temp']);
        $this->assertFalse($data['demo']);
    }

    public function test_k3s_node_name_config_overrides_pod_nodename(): void
    {
        config(['vps.node_name' => 'vps-staging-01']);
        $rows = [
            ['metric' => ['field' => 'name', 'nodename' => 'cb-monitor-pod-xyz'], 'value' => [time(), '1']],
            ['metric' => ['field' => 'fresh'], 'value' => [time(), (string) time()]],
        ];
        $data = (new VpsController)->normalize($rows, ['name', 'fresh']);
        $this->assertSame('vps-staging-01', $data['name']);
    }

    public function test_stale_host_is_rejected(): void
    {
        $this->expectException(\RuntimeException::class);
        (new VpsController)->normalize([
            ['metric' => ['field' => 'name', 'nodename' => 'stage'], 'value' => [time(), '1']],
            ['metric' => ['field' => 'fresh'], 'value' => [time(), time() - 1000]],
        ], ['name', 'fresh']);
    }
}
