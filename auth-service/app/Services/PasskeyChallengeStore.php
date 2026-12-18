<?php

namespace App\Services;

use App\Services\Concerns\HandlesAtomicCache;
use Illuminate\Cache\Repository;
use Illuminate\Container\Attributes\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class PasskeyChallengeStore
{
    use HandlesAtomicCache;

    public const REGISTRATION = 'auth:passkey_reg_challenge:';

    public const AUTHENTICATION = 'auth:passkey_auth_challenge:';

    private const TTL_SECONDS = 300;

    public function __construct(#[Cache('redis')] private readonly Repository $cache) {}

    public function issue(string $prefix, array $state): string
    {
        $id = Str::random(40);
        try {
            $stored = $this->cache->add($prefix.$id, $state, self::TTL_SECONDS);
        } catch (\Throwable) {
            $stored = false;
        }

        if (! $stored) {
            throw new ServiceUnavailableHttpException(null, 'Passkey verification is temporarily unavailable.');
        }

        return $id;
    }

    public function consume(string $prefix, string $id): ?array
    {
        if (! preg_match('/^[a-zA-Z0-9]{40}$/D', $id)) {
            return null;
        }

        $state = $this->atomicCachePull($prefix.$id, $this->cache);

        return is_array($state) ? $state : null;
    }
}
