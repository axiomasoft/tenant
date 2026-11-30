<?php

declare(strict_types=1);

namespace Tenant\Laravel\Registrars;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Database\DatabaseManager;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Redis\RedisManager;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Session\Store as SessionStore;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;
use PDO;
use Tenant\Contracts\Verification\RuntimeBindingVerifier;
use Tenant\Contracts\Verification\RuntimeConnectionVerifier;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Data\ResourceDescriptor;
use Tenant\Laravel\Http\ScopeSessionToResource;
use Tenant\Laravel\Internal\Cache\GuardedCache;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Tenant\Laravel\Internal\Database\GuardedConnection;
use Tenant\Laravel\Internal\Facilities\GuardedSessionHandler;
use Tenant\Laravel\Internal\Facilities\SessionGeneration;
use Tenant\Laravel\Internal\Runtime\LaravelRuntimeFactory;
use Tenant\Laravel\Internal\Storage\LocalStorage;
use Tenant\Laravel\Laravel\ConsoleCommandProbe;
use Tenant\Runtime\SafeTenantRuntime;
use Throwable;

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

        if ($options->runtimeProfile === 'laravel-pg-database') {
            FrameworkConfig::service($app, 'db', DatabaseManager::class)->extend('tenant-guarded-pgsql', static function (array $config, string $name) use ($app, $owner, $options): Connection {
                $guard = $owner->guard();
                $config = FrameworkConfig::asMap($config);
                $config['driver'] = 'pgsql';
                $config['name'] = $name;

                $database = $config['database'] ?? null;
                $prefix = $config['prefix'] ?? '';
                if (! is_string($database) || ! is_string($prefix)) {
                    throw new TenantFailure('facility_configuration');
                }

                $pdoOptions = self::validatedNonPersistentOptions($config['options'] ?? null);
                $effectiveConfig = $config;
                $effectiveConfig['options'] = $pdoOptions;

                return new GuardedConnection(static function () use ($app, $effectiveConfig, $options, $owner): PDO {
                    foreach (['connect_via_database', 'connect_via_port', 'search_path', 'schema', 'server_options'] as $forbidden) {
                        if (array_key_exists($forbidden, $effectiveConfig)) {
                            throw new TenantFailure('facility_configuration');
                        }
                    }
                    $descriptor = LaravelRuntimeFactory::descriptor($app);
                    if (! $descriptor instanceof ResourceDescriptor) {
                        throw new TenantFailure('unsupported_capability');
                    }
                    self::validatedNonPersistentOptions($descriptor->route['options'] ?? null);
                    self::validatedNonPersistentOptions($descriptor->options['options'] ?? null);

                    foreach (['host', 'database', 'username', 'password'] as $key) {
                        if (! isset($effectiveConfig[$key], $descriptor->route[$key]) || $effectiveConfig[$key] !== $descriptor->route[$key]) {
                            throw new TenantFailure('facility_configuration');
                        }
                    }
                    foreach (['port', 'sslmode', 'sslcert', 'sslkey', 'sslrootcert'] as $key) {
                        if (($effectiveConfig[$key] ?? null) !== ($descriptor->route[$key] ?? null)) {
                            throw new TenantFailure('facility_configuration');
                        }
                    }
                    $expected = $owner->current()->context->binding ?? throw new TenantFailure('missing');
                    $verifier = LaravelRuntimeFactory::runtimeVerifier($app);
                    $input = new BindingVerificationInput($expected, $descriptor);

                    if ($verifier instanceof RuntimeConnectionVerifier) {
                        $pdo = (new PostgresConnector)->connect([
                            ...$effectiveConfig,
                            'search_path' => $options->effectiveDatabaseSearchPath(),
                        ]);
                        try {
                            if ($pdo->getAttribute(PDO::ATTR_PERSISTENT) !== false) {
                                throw new TenantFailure('facility_configuration');
                            }
                            $verifier->verifyConnection($input, $pdo);
                        } catch (Throwable $failure) {
                            $pdo = null;
                            throw $failure;
                        }

                        return $pdo;
                    }

                    if ($verifier instanceof RuntimeBindingVerifier) {
                        throw new TenantFailure('unsupported_capability');
                    }

                    $verifier->verify($input);

                    return (new PostgresConnector)->connect([
                        ...$effectiveConfig,
                        'search_path' => $options->effectiveDatabaseSearchPath(),
                    ]);
                }, $database, $prefix, $effectiveConfig, $guard);
            });
        }

        FrameworkConfig::service($app, 'cache', CacheManager::class)->extend('tenant-guarded', function (Container $container, array $config) use ($owner): CacheRepository {
            $guard = $owner->guard();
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
        });

        $config = new FrameworkConfig(static fn (): ConfigRepository => FrameworkConfig::service($app, 'config', ConfigRepository::class));

        if ($options->facilities->database) {
            $config->set('database.connections.tenant', ['driver' => 'tenant-guarded-pgsql']);
            $databases = FrameworkConfig::service($app, 'db', DatabaseManager::class);
            $databases->purge('tenant');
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
                $sessions->extend($driver, function () use ($app, $driver, $generation): GuardedSessionHandler {
                    $fresh = new SessionManager($app)->driver($driver);

                    if (! $fresh instanceof SessionStore) {
                        throw new TenantFailure('facility_configuration');
                    }

                    return new GuardedSessionHandler($fresh->getHandler(), $generation->checker());
                });
            }

            $sessions->driver();

            foreach (FrameworkConfig::stores($sessions) as $store) {
                if (! $store->getHandler() instanceof GuardedSessionHandler) {
                    $store->setHandler(new GuardedSessionHandler($store->getHandler(), $generation->checker()));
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

    /** @return array<int|string, mixed> */
    private static function validatedNonPersistentOptions(mixed $rawOptions): array
    {
        if ($rawOptions === null) {
            return [PDO::ATTR_PERSISTENT => false];
        }

        if (! is_array($rawOptions)
            || (array_key_exists(PDO::ATTR_PERSISTENT, $rawOptions) && $rawOptions[PDO::ATTR_PERSISTENT] !== false)) {
            throw new TenantFailure('facility_configuration');
        }

        $rawOptions[PDO::ATTR_PERSISTENT] = false;

        return $rawOptions;
    }
}
