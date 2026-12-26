<?php

declare(strict_types=1);

namespace Tenant\Laravel\Registrars;

use Illuminate\Cache\CacheManager;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Enums\RuntimeProfile;
use Tenant\Laravel\Http\ScopeSessionToResource;
use Tenant\Laravel\Internal\Cache\GuardedCacheDriver;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Tenant\Laravel\Internal\Console\ConsoleCommandProbe;
use Tenant\Laravel\Internal\Database\DatabaseRoutePolicy;
use Tenant\Laravel\Internal\Database\GuardedPostgresDriver;
use Tenant\Laravel\Internal\Facilities\GuardedSessionHandler;
use Tenant\Laravel\Internal\Facilities\NativeSessionHandlerFactory;
use Tenant\Laravel\Internal\Facilities\SessionGeneration;
use Tenant\Laravel\Internal\Runtime\LaravelRuntimeFactory;
use Tenant\Laravel\Internal\Storage\LocalStorage;
use Tenant\Runtime\SafeTenantRuntime;

/**
 * Registers guarded database, cache, session, local storage, and HTTP session-binding middleware.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class TenantFacilitiesRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->scoped('tenant.storage', static fn (Container $app): LocalStorage => new LocalStorage(
            FrameworkConfig::service($app, 'filesystem', FilesystemManager::class),
            FrameworkConfig::service($app, SafeTenantRuntime::class, SafeTenantRuntime::class)->guard(),
            LaravelRuntimeFactory::descriptor($app),
        ));
    }

    #[Override]
    public function boot(Application $app): void
    {
        if (ConsoleCommandProbe::isDiagnosticCommand($app)) {
            return;
        }

        $owner = FrameworkConfig::service($app, SafeTenantRuntime::class, SafeTenantRuntime::class);
        $options = FrameworkConfig::service($app, TenantOptions::class, TenantOptions::class);

        if ($options->runtimeProfile === RuntimeProfile::PgDatabase) {
            $postgresDriver = new GuardedPostgresDriver($app, $owner, $options);
            FrameworkConfig::service($app, 'db', DatabaseManager::class)->extend(
                'tenant-guarded-pgsql',
                static fn (array $config, string $name): Connection => $postgresDriver->make($config, $name),
            );
        }

        $cacheDriver = new GuardedCacheDriver($owner);
        FrameworkConfig::service($app, 'cache', CacheManager::class)->extend(
            'tenant-guarded',
            fn (Container $container, array $config): CacheRepository => $cacheDriver->make($container, $config),
        );

        $config = new FrameworkConfig(static fn (): ConfigRepository => FrameworkConfig::service($app, 'config', ConfigRepository::class));

        if ($options->facilities->database) {
            $config->set('database.connections.tenant', ['driver' => 'tenant-guarded-pgsql']);
            $databases = FrameworkConfig::service($app, 'db', DatabaseManager::class);
            DatabaseRoutePolicy::purgeTenantConnections($databases);
            $databases->setDefaultConnection('tenant');
        }

        if ($options->facilities->cache) {
            $cache = FrameworkConfig::service($app, 'cache', CacheManager::class);

            foreach ($options->cacheStores as $name) {
                $store = $config->map('cache.stores.'.$name);
                $store['tenant_driver'] = $store['driver'];
                $store['tenant_base_prefix'] = $store['prefix'] ?? '';
                $store['driver'] = 'tenant-guarded';
                $config->set('cache.stores.'.$name, $store);
                $cache->forgetDriver($name);
            }
        }

        // Materialize configured live store without IO so every transition swaps its handler.
        if ($options->facilities->session && $config->get('session.driver') !== null) {
            $sessions = FrameworkConfig::service($app, 'session', SessionManager::class);
            $generation = FrameworkConfig::service($app, SessionGeneration::class, SessionGeneration::class);

            foreach (['file', 'redis'] as $driver) {
                $sessions->extend(
                    $driver,
                    fn (): GuardedSessionHandler => $generation->guard(NativeSessionHandlerFactory::create($app, $driver)),
                );
            }

            $sessions->driver();

            foreach (FrameworkConfig::stores($sessions) as $store) {
                if (! $store->getHandler() instanceof GuardedSessionHandler) {
                    $store->setHandler($generation->guard($store->getHandler()));
                }
            }
        }

        $app->afterResolving(HttpKernelContract::class, static function (mixed $kernel): void {
            if ($kernel instanceof HttpKernel) {
                $kernel->addToMiddlewarePriorityAfter(StartSession::class, ScopeSessionToResource::class);
                $kernel->addToMiddlewarePriorityBefore(
                    [ShareErrorsFromSession::class, AuthenticatesRequests::class],
                    ScopeSessionToResource::class,
                );
            }
        });
    }
}
