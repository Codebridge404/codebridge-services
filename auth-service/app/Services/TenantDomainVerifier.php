<?php

namespace App\Services;

use Symfony\Component\Process\Process;

class TenantDomainVerifier
{
    public function matches(string $domain, string $token): bool
    {
        if ($token === '' || ! filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return false;
        }

        // The native resolver has no per-call timeout. Bound the entire lookup
        // in a CLI child and pass the host as an argument, never as shell code.
        $lookup = <<<'PHP'
        $host = $argv[1].'.';
        $ips = [];
        foreach ([DNS_A, DNS_AAAA] as $type) {
            $records = dns_get_record($host, $type);
            if ($records === false) exit(1);
            foreach ($records as $row) {
                if (isset($row['ip']) || isset($row['ipv6'])) $ips[] = $row['ip'] ?? $row['ipv6'];
            }
        }
        $txt = [];
        foreach ([$host, '_codebridges.'.$host] as $name) {
            foreach (dns_get_record($name, DNS_TXT) ?: [] as $row) {
                $txt[] = $row['txt'] ?? implode('', $row['entries'] ?? []);
            }
        }
        echo json_encode([$ips, $txt], JSON_THROW_ON_ERROR);
        PHP;
        try {
            $process = new Process([PHP_BINDIR.'/php', '-r', $lookup, '--', $domain]);
            $process->setTimeout(4)->mustRun();
            [$ips, $records] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

            return $this->validAnswers($ips, $records, $token);
        } catch (\Throwable) {
            return false;
        }
    }

    public function validAnswers(array $ips, array $records, string $token): bool
    {
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                return false;
            }
        }

        return $ips !== [] && $token !== '' && in_array($token, $records, true);
    }
}
