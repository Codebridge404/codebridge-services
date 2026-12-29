<?php

namespace App\Http\Controllers\System;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class VpsController
{
    public function __invoke(Request $request)
    {
        abort_unless(in_array((string) $request->user()?->getAuthIdentifier(), config('vps.ids', []), true), 403);
        $headers = ['Cache-Control' => 'private, no-store'];
        if (config('vps.demo') && app()->environment('local')) {
            return response()->json(['demo' => true, 'at' => now()->toIso8601String(), 'name' => 'cb-staging-01',
                'os' => 'Ubuntu 24.04', 'cores' => 2, 'cpu' => random_int(17, 45), 'ram' => 43, 'disk' => 26,
                'memory' => 8589934592, 'storage' => 107374182400, 'uptime' => 1280000,
                'rx' => 420000, 'tx' => 98000,
                'rx_display' => $this->formatSpeed(420000), 'tx_display' => $this->formatSpeed(98000),
                'temp' => null], 200, $headers);
        }
        $url = rtrim((string) config('vps.url'), '/');
        $node = (string) config('vps.instance');
        try {
            if (! preg_match('~^https?://~', $url) || ! preg_match('/^[a-zA-Z0-9_.:\\[\\]-]+$/D', $node)) {
                throw new \RuntimeException('Missing monitor configuration');
            }
            $snapshot = Cache::remember('vps:'.sha1($url.'|'.$node), 12, fn () => $this->collect($url, $node));

            return response()->json($snapshot, 200, $headers);
        } catch (\Throwable $error) {
            report($error);

            return response()->json(['message' => 'Host metrics unavailable'], 503, $headers);
        }
    }

    private function collect(string $url, string $node): array
    {
        $s = 'job="node",instance="'.$node.'"';
        $disk = $s.',mountpoint="/",fstype!~"tmpfs|overlay|squashfs"';
        $net = $s.',device=~"eth.*|en.*|ens.*|bond0"';
        $queries = [
            'name' => "node_uname_info{{$s}}",
            'os' => "node_os_info{{$s}}",
            'cores' => "count(node_cpu_seconds_total{{$s},mode=\"idle\"})",
            'cpu' => "clamp(100*(1-avg(rate(node_cpu_seconds_total{{$s},mode=\"idle\"}[2m]))),0,100)",
            'memory' => "node_memory_MemTotal_bytes{{$s}}",
            'ram' => "100*(1-node_memory_MemAvailable_bytes{{$s}}/node_memory_MemTotal_bytes{{$s}})",
            'storage' => "node_filesystem_size_bytes{{$disk}}",
            'disk' => "100*(1-node_filesystem_avail_bytes{{$disk}}/node_filesystem_size_bytes{{$disk}})",
            'uptime' => "time()-node_boot_time_seconds{{$s}}",
            'rx' => "sum(rate(cb_host_network_receive_bytes_total{{$net}}[2m])) or sum(rate(node_network_receive_bytes_total{{$net}}[2m]))",
            'tx' => "sum(rate(cb_host_network_transmit_bytes_total{{$net}}[2m])) or sum(rate(node_network_transmit_bytes_total{{$net}}[2m]))",
            'net_fresh' => "max(cb_host_network_sample_timestamp_seconds{{$net}})",
            'temp' => "max(node_thermal_zone_temp{{$s},type=~\"x86_pkg_temp|cpu-thermal|cpu_thermal\"})",
            'fresh' => "timestamp(up{{$s}} == 1)",
        ];
        $parts = [];
        foreach ($queries as $key => $expr) {
            $parts[] = 'label_replace(('.$expr.'),"field","'.$key.'","instance",".*")';
        }
        $rows = Http::acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(6)
            ->asForm()->post($url.'/api/v1/query', ['query' => implode(' or ', $parts)])
            ->throw()->json('data.result');

        return $this->normalize($rows, array_keys($queries));
    }

    public function normalize(array $rows, array $keys): array
    {
        $values = array_fill_keys($keys, null);
        foreach ($rows as $row) {
            $labels = $row['metric'];
            $key = $labels['field'];
            $value = $row['value'][1];
            if (! array_key_exists($key, $values) || ! is_numeric($value)) {
                continue;
            }
            $values[$key] = match ($key) {
                'name' => config('vps.node_name') ?: ($labels['nodename'] ?? null),
                'os' => $labels['pretty_name'] ?? $labels['name'] ?? null,
                default => round((float) $value, 2),
            };
        }
        if (abs(time() - ($values['fresh'] ?? 0)) > 90 || empty($values['name'])) {
            throw new \RuntimeException('Missing or stale node sample');
        }
        if (array_key_exists('net_fresh', $values)) {
            $netFresh = $values['net_fresh'];
            if ($netFresh !== null && abs(time() - (float) $netFresh) > 90) {
                if (array_key_exists('rx', $values)) {
                    $values['rx'] = null;
                }
                if (array_key_exists('tx', $values)) {
                    $values['tx'] = null;
                }
            }
            unset($values['net_fresh']);
        }
        if (array_key_exists('rx', $values)) {
            $values['rx'] = $values['rx'] !== null ? max(0.0, (float) $values['rx']) : null;
            $values['rx_display'] = $this->formatSpeed($values['rx']);
        }
        if (array_key_exists('tx', $values)) {
            $values['tx'] = $values['tx'] !== null ? max(0.0, (float) $values['tx']) : null;
            $values['tx_display'] = $this->formatSpeed($values['tx']);
        }
        $values['at'] = gmdate('c', (int) $values['fresh']);
        unset($values['fresh']);

        return ['demo' => false] + $values;
    }

    public function formatSpeed(?float $bytesPerSec): ?string
    {
        if ($bytesPerSec === null || ! is_finite($bytesPerSec) || $bytesPerSec < 0) {
            return null;
        }
        if ($bytesPerSec >= 1048576) {
            return number_format($bytesPerSec / 1048576, 2, '.', '').' MB/s';
        }

        return number_format($bytesPerSec / 1024, 2, '.', '').' KB/s';
    }
}
