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

    public function test_network_rates_and_speed_formatting_in_kb_and_mb(): void
    {
        config(['vps.node_name' => 'vmi3536867']);
        $now = time();
        $rows = [
            ['metric' => ['field' => 'name', 'nodename' => 'pod'], 'value' => [$now, '1']],
            ['metric' => ['field' => 'fresh'], 'value' => [$now, (string) $now]],
            ['metric' => ['field' => 'net_fresh'], 'value' => [$now, (string) $now]],
            ['metric' => ['field' => 'rx'], 'value' => [$now, '2097152']],
            ['metric' => ['field' => 'tx'], 'value' => [$now, '51200']],
        ];

        $data = (new VpsController)->normalize($rows, ['name', 'fresh', 'net_fresh', 'rx', 'tx', 'temp']);

        $this->assertSame(2097152.0, $data['rx']);
        $this->assertSame(51200.0, $data['tx']);
        $this->assertSame('2.00 MB/s', $data['rx_display']);
        $this->assertSame('50.00 KB/s', $data['tx_display']);
        $this->assertNull($data['temp']);
        $this->assertArrayNotHasKey('net_fresh', $data);
    }

    public function test_stale_network_textfile_metrics_return_null(): void
    {
        config(['vps.node_name' => 'vmi3536867']);
        $now = time();
        $rows = [
            ['metric' => ['field' => 'name', 'nodename' => 'pod'], 'value' => [$now, '1']],
            ['metric' => ['field' => 'fresh'], 'value' => [$now, (string) $now]],
            ['metric' => ['field' => 'net_fresh'], 'value' => [$now, (string) ($now - 180)]],
            ['metric' => ['field' => 'rx'], 'value' => [$now, '102400']],
            ['metric' => ['field' => 'tx'], 'value' => [$now, '20480']],
        ];

        $data = (new VpsController)->normalize($rows, ['name', 'fresh', 'net_fresh', 'rx', 'tx', 'temp']);

        $this->assertNull($data['rx']);
        $this->assertNull($data['tx']);
        $this->assertNull($data['rx_display']);
        $this->assertNull($data['tx_display']);
        $this->assertNull($data['temp']);
    }

    public function test_missing_network_metrics_return_null(): void
    {
        config(['vps.node_name' => 'vmi3536867']);
        $now = time();
        $rows = [
            ['metric' => ['field' => 'name', 'nodename' => 'pod'], 'value' => [$now, '1']],
            ['metric' => ['field' => 'fresh'], 'value' => [$now, (string) $now]],
        ];

        $data = (new VpsController)->normalize($rows, ['name', 'fresh', 'net_fresh', 'rx', 'tx', 'temp']);

        $this->assertNull($data['rx']);
        $this->assertNull($data['tx']);
        $this->assertNull($data['rx_display']);
        $this->assertNull($data['tx_display']);
        $this->assertNull($data['temp']);
    }
}
