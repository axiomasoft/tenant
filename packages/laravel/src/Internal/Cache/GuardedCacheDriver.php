<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Cache;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Container\Container;
use Illuminate\Redis\RedisManager;
use Packman\Attributes\Internal;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Tenant\Runtime\SafeTenantRuntime;

/** @internal Builds guarded cache repositories bound to the active runtime generation. */
#[Internal]
final readonly class GuardedCacheDriver
{
    public function __construct(private SafeTenantRuntime $owner) {}

    /** @param array<mixed> $config */
    public function make(Container $container, array $config): CacheRepository
    {
        $guard = $this->owner->guard();
        $prefix = $config['prefix'] ?? '';
        $connection = $config['connection'] ?? '';
        $lockConnection = $config['lock_connection'] ?? $connection;

        if (! is_string($prefix) || ! is_string($connection) || ! is_string($lockConnection)) {
            throw new TenantFailure('facility_configuration');
        }

        $raw = match ($config['tenant_driver'] ?? null) {
            'array' => new ArrayStore,
            'redis' => new RedisStore(FrameworkConfig::service($container, 'redis', RedisManager::class), $prefix, $connection),
            default => throw new TenantFailure('facility_configuration'),
        };

        if ($raw instanceof RedisStore) {
            $raw->setLockConnection($lockConnection);
        }

        return new CacheRepository(new GuardedCache($raw, $guard));
    }
}
