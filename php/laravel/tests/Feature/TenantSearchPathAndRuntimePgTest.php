<?php

declare(strict_types=1);

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Packman\PackmanServiceProvider;
use Packman\Testkit\PackageTestCase;
use Packman\Testkit\Support\Database\SuiteDatabaseConnection;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Contracts\Verification\BindingVerifier;
use Tenant\Contracts\Verification\RuntimeBindingVerifier;
use Tenant\Contracts\Verification\RuntimeConnectionVerifier;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Enums\ContextKind;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\TenantFailure;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Data\ResourceDescriptor;
use Tenant\Laravel\TenantServiceProvider;
use Tenant\Postgres\Data\Binding\SignedRouteDescriptor;
use Tenant\Postgres\Internal\Database\PostgresRoute;
use Tenant\Postgres\PostgresFactory;
use Tenant\Postgres\TenantPostgresServiceProvider;

abstract class TenantSearchPathPgTestCase extends PackageTestCase
{
    public ?Closure $resolveHandler = null;

    public ?RuntimeBindingVerifier $runtimeVerifier = null;

    /** @return list<class-string> */
    #[Override]
    protected function getPackageProviders($app): array
    {
        return [
            PackmanServiceProvider::class,
            TenantServiceProvider::class,
            TenantPostgresServiceProvider::class,
        ];
    }

    /** @param Application $app */
    #[Override]
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $identity = SuiteDatabaseConnection::pgsqlIdentity();
        $password = SuiteDatabaseConnection::pgsqlPassword();
        $centralConfig = [
            'driver' => 'pgsql',
            'host' => $identity->host,
            'port' => $identity->port,
            'database' => $identity->database,
            'username' => $identity->username,
            'password' => $password,
            'charset' => 'utf8',
            'prefix' => '',
            'schema' => $identity->schema,
        ];

        $config = $app->make(ConfigRepository::class);
        $config->set('database.connections.central', $centralConfig);
        $config->set('database.connections.pgsql', $centralConfig);
        $config->set('cache.default', 'tenant');
        $config->set('cache.stores.tenant', ['driver' => 'array']);
        $config->set('cache.stores.central', ['driver' => 'array']);
        $config->set('session.driver');
        $config->set('queue.connections.database.after_commit', false);
        $config->set('tenant', [
            'runtime_profile' => 'laravel-pg-database',
            'central_connection' => 'central',
            'cache_stores' => ['tenant'],
            'central_cache_stores' => ['central'],
            'facilities' => [
                'database' => true,
                'cache' => false,
                'session' => false,
                'storage' => false,
            ],
            'storage_driver' => 'local',
            'database_search_path' => ['org', 'crm', 'ext'],
            'shared' => [
                'cache' => ['owner' => 'host:cache', 'purpose' => 'host:test'],
                'session' => ['owner' => 'host:session', 'purpose' => 'host:test'],
                'storage' => ['owner' => 'host:storage', 'purpose' => 'host:test'],
            ],
        ]);

        $testCase = $this;
        $app->singleton(ContextResolver::class, static fn (): ContextResolver => new class($testCase) implements ContextResolver
        {
            public function __construct(private readonly TenantSearchPathPgTestCase $testCase) {}

            public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
            {
                if ($this->testCase->resolveHandler !== null) {
                    return ($this->testCase->resolveHandler)($selection, $purpose);
                }

                return new ResolvedIsolation(ContextState::central(), new FacetBindings([]));
            }
        });

        $app->singleton(RuntimeBindingVerifier::class, static fn (): RuntimeConnectionVerifier => new class($testCase) implements RuntimeConnectionVerifier
        {
            public function __construct(private readonly TenantSearchPathPgTestCase $testCase) {}

            public function verify(BindingVerificationInput $input): VerifiedBinding
            {
                if ($this->testCase->runtimeVerifier !== null) {
                    return $this->testCase->runtimeVerifier->verify($input);
                }

                return new VerifiedBinding(new BindingExpectation('res:unused', 'inc:unused', 'rev:unused'), 'tenant-postgres', 'gen:unused');
            }

            public function verifyConnection(BindingVerificationInput $input, object $connection): VerifiedBinding
            {
                if ($this->testCase->runtimeVerifier instanceof RuntimeConnectionVerifier) {
                    return $this->testCase->runtimeVerifier->verifyConnection($input, $connection);
                }

                if ($this->testCase->runtimeVerifier !== null) {
                    return $this->testCase->runtimeVerifier->verify($input);
                }

                return new VerifiedBinding(new BindingExpectation('res:unused', 'inc:unused', 'rev:unused'), 'tenant-postgres', 'gen:unused');
            }
        });

        $app->singleton(BindingVerifier::class, static fn (): BindingVerifier => $app->make(RuntimeBindingVerifier::class));
    }
}

uses(TenantSearchPathPgTestCase::class)->group('pg');

/**
 * @return array{
 *     admin: Connection,
 *     database: string,
 *     role: string,
 *     password: string,
 *     keyId: string,
 *     publicKey: string,
 *     secretKey: string,
 *     host: string,
 *     port: int,
 *     cleanup: Closure(): void
 * }
 */
function createSearchPathTenantDb(): array
{
    $admin = DB::connection('pgsql');
    $suffix = bin2hex(random_bytes(6));
    $database = 'tenant_sp_'.$suffix.'_test';
    $role = 'tenant_sp_role_'.$suffix.'_test';
    $password = 'sp-runtime-secret-pass';
    $identity = SuiteDatabaseConnection::pgsqlIdentity();

    $admin->statement('CREATE ROLE "'.$role.'" LOGIN PASSWORD \''.$password.'\'');
    $admin->statement('CREATE DATABASE "'.$database.'"');

    $tenantPdo = new PDO(
        sprintf('pgsql:host=%s;port=%d;dbname=%s', $identity->host, $identity->port, $database),
        $identity->username,
        SuiteDatabaseConnection::pgsqlPassword(),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false],
    );
    $tenantPdo->exec('REVOKE ALL ON DATABASE "'.$database.'" FROM PUBLIC');
    $tenantPdo->exec('REVOKE CREATE ON SCHEMA public FROM PUBLIC');
    $tenantPdo->exec('CREATE SCHEMA org');
    $tenantPdo->exec('CREATE SCHEMA crm');
    $tenantPdo->exec('CREATE SCHEMA ext');
    $tenantPdo->exec('CREATE TABLE org.leads (id integer PRIMARY KEY, label text NOT NULL)');
    $tenantPdo->exec('CREATE TABLE crm.deals (id integer PRIMARY KEY, title text NOT NULL)');
    $tenantPdo->exec('CREATE TABLE public.tenant_binding (singleton boolean PRIMARY KEY CHECK(singleton), protocol text NOT NULL, owner_id text NOT NULL, resource_ref text NOT NULL, incarnation text NOT NULL, recovery_generation text NOT NULL)');
    $tenantPdo->exec("INSERT INTO public.tenant_binding (singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation) VALUES (true, 'tenant.binding/1', 'tenant-postgres', 'res:sp-1', 'inc:sp-1', 'gen-sp-1')");
    $tenantPdo->exec('REVOKE ALL ON public.tenant_binding FROM PUBLIC');
    $tenantPdo->exec('GRANT CONNECT ON DATABASE "'.$database.'" TO "'.$role.'"');
    $tenantPdo->exec('GRANT USAGE ON SCHEMA public, org, crm, ext TO "'.$role.'"');
    $tenantPdo->exec('GRANT SELECT ON public.tenant_binding TO "'.$role.'"');
    $tenantPdo->exec('GRANT SELECT, INSERT ON org.leads, crm.deals TO "'.$role.'"');
    $tenantPdo = null;

    $pair = sodium_crypto_sign_keypair();
    $encode = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

    return [
        'admin' => $admin,
        'database' => $database,
        'role' => $role,
        'password' => $password,
        'keyId' => 'key-sp-1',
        'publicKey' => $encode(sodium_crypto_sign_publickey($pair)),
        'secretKey' => $encode(sodium_crypto_sign_secretkey($pair)),
        'host' => $identity->host,
        'port' => $identity->port,
        'cleanup' => static function () use ($admin, $database, $role): void {
            DB::purge('tenant');
            $admin->statement('DROP DATABASE IF EXISTS "'.$database.'" WITH (FORCE)');
            $admin->statement('DROP ROLE IF EXISTS "'.$role.'"');
        },
    ];
}

it('applies database_search_path with pg_temp last, resets search_path on disconnect, enforces non-persistent PDO, and runs zero central queries', function (): void {
    $env = createSearchPathTenantDb();
    try {
        expect($this->app->make(TenantOptions::class)->effectiveDatabaseSearchPath())
            ->toBe(['org', 'crm', 'ext', 'pg_temp']);

        $signedRoute = SignedRouteDescriptor::sign(
            resourceRef: 'res:sp-1',
            incarnation: 'inc:sp-1',
            routeRevision: 'rev:sp-1',
            recoveryGeneration: 'gen-sp-1',
            clusterId: 'cluster:sp-1',
            host: $env['host'],
            port: $env['port'],
            database: $env['database'],
            keyId: $env['keyId'],
            secretKeyBase64Url: $env['secretKey'],
        );

        $route = [
            'driver' => 'pgsql',
            'host' => $env['host'],
            'port' => $env['port'],
            'database' => $env['database'],
            'username' => $env['role'],
            'password' => $env['password'],
            'charset' => 'utf8',
            'prefix' => '',
        ];

        $this->runtimeVerifier = PostgresFactory::runtimeVerifier(
            [$env['keyId'] => $env['publicKey']],
            expectedRecoveryGeneration: 'gen-sp-1',
        );

        $this->resolveHandler = static function (Selection $selection, Purpose $purpose) use ($route, $signedRoute): ResolvedIsolation {
            $binding = new BindingExpectation('res:sp-1', 'inc:sp-1', 'rev:sp-1');
            $identity = $selection->identity ?? new IsolationIdentity('tenant', 'sp-1');

            return new ResolvedIsolation(
                ContextState::active(new IsolationContext(
                    IsolationMode::Tenant,
                    $identity,
                    new ProfileRef('laravel-pg-database', 1),
                    $binding,
                    $selection->extensions,
                )),
                new FacetBindings([
                    'tenant:database' => $descriptor = new ResourceDescriptor(
                        route: $route,
                        prefix: 'sp-1:',
                        durableRoot: '/tmp/sp-1/durable',
                        ephemeralRoot: '/tmp/sp-1/ephemeral',
                        sessionRoot: '/tmp/sp-1/session',
                        options: ['signed_route' => $signedRoute],
                    ),
                    'tenant:binding-verification' => $descriptor,
                ]),
            );
        };

        $central = DB::connection('central');
        $central->enableQueryLog();
        $central->flushQueryLog();

        /** @var TenantRuntime $runtime */
        $runtime = $this->app->make(TenantRuntime::class);
        $selection = Selection::tenant(
            new IsolationIdentity('tenant', 'sp-1'),
            new ProfileRef('laravel-pg-database', 1),
            binding: new BindingExpectation('res:sp-1', 'inc:sp-1', 'rev:sp-1'),
        );

        /** @var PDO|null $capturedPdo */
        $capturedPdo = null;

        $runtime->run($selection, new Purpose('test:search-path'), function () use (&$capturedPdo, $central): void {
            $tenant = DB::connection('tenant');
            $searchPathRow = $tenant->selectOne('SHOW search_path');
            expect($searchPathRow->search_path ?? null)->toBe('org, crm, ext, pg_temp');

            $tenant->insert("INSERT INTO leads (id, label) VALUES (1, 'alpha')");
            $tenant->insert("INSERT INTO deals (id, title) VALUES (1, 'beta')");

            expect($tenant->selectOne('SELECT label FROM leads WHERE id = 1')->label ?? null)->toBe('alpha')
                ->and($tenant->selectOne('SELECT title FROM deals WHERE id = 1')->title ?? null)->toBe('beta')
                ->and($tenant->selectOne('SELECT resource_ref FROM public.tenant_binding')->resource_ref ?? null)->toBe('res:sp-1');

            $advisoryLocks = $tenant->selectOne("SELECT count(*) AS cnt FROM pg_locks WHERE pid = pg_backend_pid() AND locktype = 'advisory'");
            expect((int) ($advisoryLocks->cnt ?? -1))->toBe(0);

            $pdo = $tenant->getPdo();
            expect($pdo->getAttribute(PDO::ATTR_PERSISTENT))->toBeFalse();
            $capturedPdo = $pdo;

            expect($central->getQueryLog())->toBe([]);
        });

        expect($central->getQueryLog())->toBe([])
            ->and($runtime->current()->kind)->toBe(ContextKind::Missing);

        expect($capturedPdo)->toBeInstanceOf(PDO::class);
        $afterExitSearchPath = $capturedPdo?->query('SHOW search_path')->fetchColumn();
        expect($afterExitSearchPath)->toBe('"$user", public');
        $capturedPdo = null;
    } finally {
        ($env['cleanup'])();
    }
});

it('rejects persistent PDO options in runtime routes and facility configuration', function (): void {
    $env = createSearchPathTenantDb();
    try {
        $signedRoute = SignedRouteDescriptor::sign(
            resourceRef: 'res:sp-1',
            incarnation: 'inc:sp-1',
            routeRevision: 'rev:sp-1',
            recoveryGeneration: 'gen-sp-1',
            clusterId: 'cluster:sp-1',
            host: $env['host'],
            port: $env['port'],
            database: $env['database'],
            keyId: $env['keyId'],
            secretKeyBase64Url: $env['secretKey'],
        );

        $persistentRoute = [
            'driver' => 'pgsql',
            'host' => $env['host'],
            'port' => $env['port'],
            'database' => $env['database'],
            'username' => $env['role'],
            'password' => $env['password'],
            'options' => [PDO::ATTR_PERSISTENT => true],
        ];

        $this->runtimeVerifier = PostgresFactory::runtimeVerifier(
            [$env['keyId'] => $env['publicKey']],
            expectedRecoveryGeneration: 'gen-sp-1',
        );

        $this->resolveHandler = static fn (Selection $selection, Purpose $purpose): ResolvedIsolation => new ResolvedIsolation(
            ContextState::active(new IsolationContext(
                IsolationMode::Tenant,
                $selection->identity ?? new IsolationIdentity('tenant', 'sp-1'),
                new ProfileRef('laravel-pg-database', 1),
                new BindingExpectation('res:sp-1', 'inc:sp-1', 'rev:sp-1'),
                $selection->extensions,
            )),
            new FacetBindings([
                'tenant:database' => $descriptor = new ResourceDescriptor(
                    route: $persistentRoute,
                    prefix: 'sp-1:',
                    durableRoot: '/tmp/sp-1/durable',
                    ephemeralRoot: '/tmp/sp-1/ephemeral',
                    sessionRoot: '/tmp/sp-1/session',
                    options: ['signed_route' => $signedRoute],
                ),
                'tenant:binding-verification' => $descriptor,
            ]),
        );

        /** @var TenantRuntime $runtime */
        $runtime = $this->app->make(TenantRuntime::class);
        $selection = Selection::tenant(
            new IsolationIdentity('tenant', 'sp-1'),
            new ProfileRef('laravel-pg-database', 1),
            binding: new BindingExpectation('res:sp-1', 'inc:sp-1', 'rev:sp-1'),
        );

        try {
            $runtime->run($selection, new Purpose('test:persistent-pdo'), static fn (): null => null);
            $this->fail('Expected persistent PDO route to fail.');
        } catch (TenantFailure $failure) {
            expect($failure->getPrevious()?->getMessage())->toBe('facility_configuration');
        }

        // Now verify TenantFacilitiesRegistrar directly rejects persistent PDO in connection config inside an active scope.
        $nonPersistentRoute = [
            'driver' => 'pgsql',
            'host' => $env['host'],
            'port' => $env['port'],
            'database' => $env['database'],
            'username' => $env['role'],
            'password' => $env['password'],
        ];
        $this->resolveHandler = static fn (Selection $selection, Purpose $purpose): ResolvedIsolation => new ResolvedIsolation(
            ContextState::active(new IsolationContext(
                IsolationMode::Tenant,
                $selection->identity ?? new IsolationIdentity('tenant', 'sp-1'),
                new ProfileRef('laravel-pg-database', 1),
                new BindingExpectation('res:sp-1', 'inc:sp-1', 'rev:sp-1'),
                $selection->extensions,
            )),
            new FacetBindings([
                'tenant:database' => $descriptor = new ResourceDescriptor(
                    route: $nonPersistentRoute,
                    prefix: 'sp-1:',
                    durableRoot: '/tmp/sp-1/durable',
                    ephemeralRoot: '/tmp/sp-1/ephemeral',
                    sessionRoot: '/tmp/sp-1/session',
                    options: ['signed_route' => $signedRoute],
                ),
                'tenant:binding-verification' => $descriptor,
            ]),
        );

        $this->app->make(ConfigRepository::class)->set('database.connections.tenant-bad', [
            'driver' => 'tenant-guarded-pgsql',
            'host' => $env['host'],
            'port' => $env['port'],
            'database' => $env['database'],
            'username' => $env['role'],
            'password' => $env['password'],
            'options' => [PDO::ATTR_PERSISTENT => true],
        ]);
        $runtime->run($selection, new Purpose('test:persistent-conn'), function (): void {
            expect(fn () => $this->app->make(DatabaseManager::class)->connection('tenant-bad'))
                ->toThrow(TenantFailure::class, 'facility_configuration');
        });
    } finally {
        ($env['cleanup'])();
    }
});

it('verifies pooled port 6432 and secondary cluster host routes via FacetAccessFactory without central DB queries and fails closed on stale or missing signed routes', function (): void {
    $env = createSearchPathTenantDb();
    try {
        /** @var array<string, mixed>|null $capturedRoute */
        $capturedRoute = null;

        $verifier = PostgresFactory::runtimeVerifier(
            [$env['keyId'] => $env['publicKey']],
            connector: static function (array $route) use ($env, &$capturedRoute): PDO {
                $capturedRoute = $route;
                expect(PostgresRoute::hasPersistentPdo($route))->toBeFalse();

                return new PDO(
                    sprintf('pgsql:host=%s;port=%d;dbname=%s', $env['host'], $env['port'], $env['database']),
                    (string) ($route['username'] ?? ''),
                    (string) ($route['password'] ?? ''),
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false],
                );
            },
            expectedRecoveryGeneration: 'gen-sp-1',
        );
        $this->runtimeVerifier = $verifier;

        $pooledClusterHost = 'pg-cluster-2.internal';
        $pooledPort = 6432;
        $signedRoute = SignedRouteDescriptor::sign(
            resourceRef: 'res:sp-1',
            incarnation: 'inc:sp-1',
            routeRevision: 'rev:sp-1',
            recoveryGeneration: 'gen-sp-1',
            clusterId: 'cluster-eu-2',
            host: $pooledClusterHost,
            port: $pooledPort,
            database: $env['database'],
            keyId: $env['keyId'],
            secretKeyBase64Url: $env['secretKey'],
        );

        $facetState = new stdClass;
        $facetState->expectation = new BindingExpectation('res:sp-1', 'inc:sp-1', 'rev:sp-1');
        $facetState->signedRoute = $signedRoute;
        $facetState->host = $pooledClusterHost;
        $facetState->port = $pooledPort;

        $this->resolveHandler = static function (Selection $selection, Purpose $purpose) use ($env, $facetState): ResolvedIsolation {
            $options = $facetState->signedRoute !== null ? ['signed_route' => $facetState->signedRoute] : [];

            return new ResolvedIsolation(
                ContextState::active(new IsolationContext(
                    IsolationMode::Tenant,
                    $selection->identity ?? new IsolationIdentity('tenant', 'sp-1'),
                    new ProfileRef('laravel-pg-database', 1),
                    $facetState->expectation,
                    $selection->extensions,
                )),
                new FacetBindings([
                    'tenant:database' => $descriptor = new ResourceDescriptor(
                        route: [
                            'driver' => 'pgsql',
                            'host' => $facetState->host,
                            'port' => $facetState->port,
                            'database' => $env['database'],
                            'username' => $env['role'],
                            'password' => $env['password'],
                        ],
                        prefix: 'sp-1:',
                        durableRoot: '/tmp/sp-1/durable',
                        ephemeralRoot: '/tmp/sp-1/ephemeral',
                        sessionRoot: '/tmp/sp-1/session',
                        options: $options,
                    ),
                    'tenant:binding-verification' => $descriptor,
                ]),
            );
        };

        $central = DB::connection('central');
        $central->enableQueryLog();
        $central->flushQueryLog();

        /** @var TenantRuntime $runtime */
        $runtime = $this->app->make(TenantRuntime::class);
        $selection = static fn (BindingExpectation $expectation): Selection => Selection::tenant(
            new IsolationIdentity('tenant', 'sp-1'),
            new ProfileRef('laravel-pg-database', 1),
            binding: $expectation,
        );

        $verified = $runtime->run(
            $selection($facetState->expectation),
            new Purpose('test:pooled-cluster'),
            static fn (): bool => true,
        );
        expect($verified)->toBeTrue()
            ->and($capturedRoute)->toBeArray()
            ->and($capturedRoute['host'] ?? null)->toBe($pooledClusterHost)
            ->and($capturedRoute['port'] ?? null)->toBe($pooledPort)
            ->and($capturedRoute['options'][PDO::ATTR_PERSISTENT] ?? null)->toBeFalse()
            ->and($central->getQueryLog())->toBe([]);

        // Stale incarnation fails closed with BindingMismatch.
        $facetState->expectation = new BindingExpectation('res:sp-1', 'inc:stale', 'rev:sp-1');
        try {
            $runtime->run($selection($facetState->expectation), new Purpose('test:stale-inc'), static fn (): null => null);
            $this->fail('Expected BindingMismatch on stale incarnation.');
        } catch (BindingMismatch $e) {
            expect($e->getPrevious()?->getMessage())->toContain('Stale incarnation');
        }

        // Stale route_revision fails closed with BindingMismatch.
        $facetState->expectation = new BindingExpectation('res:sp-1', 'inc:sp-1', 'rev:stale');
        try {
            $runtime->run($selection($facetState->expectation), new Purpose('test:stale-rev'), static fn (): null => null);
            $this->fail('Expected BindingMismatch on stale route_revision.');
        } catch (BindingMismatch $e) {
            expect($e->getPrevious()?->getMessage())->toContain('Stale route revision');
        }

        // Mismatched recovery_generation in signed route fails closed.
        $facetState->expectation = new BindingExpectation('res:sp-1', 'inc:sp-1', 'rev:sp-1');
        $facetState->signedRoute = SignedRouteDescriptor::sign(
            resourceRef: 'res:sp-1',
            incarnation: 'inc:sp-1',
            routeRevision: 'rev:sp-1',
            recoveryGeneration: 'gen-stale',
            clusterId: 'cluster-eu-2',
            host: $pooledClusterHost,
            port: $pooledPort,
            database: $env['database'],
            keyId: $env['keyId'],
            secretKeyBase64Url: $env['secretKey'],
        );
        expect(fn () => $runtime->run($selection($facetState->expectation), new Purpose('test:stale-gen'), static fn (): null => null))
            ->toThrow(BindingMismatch::class);

        // Missing signed_route fails closed.
        $facetState->signedRoute = null;
        expect(fn () => $runtime->run($selection($facetState->expectation), new Purpose('test:missing-signed-route'), static fn (): null => null))
            ->toThrow(BindingMismatch::class);

        expect($central->getQueryLog())->toBe([]);
    } finally {
        ($env['cleanup'])();
    }
});

it('verifies the exact admitted application PDO in TenantFacilitiesRegistrar and rejects mismatched markers or privileged pooled roles', function (): void {
    $env = createSearchPathTenantDb();
    try {
        $signedRoute = SignedRouteDescriptor::sign(
            resourceRef: 'res:sp-1',
            incarnation: 'inc:sp-1',
            routeRevision: 'rev:sp-1',
            recoveryGeneration: 'gen-sp-1',
            clusterId: 'cluster:sp-1',
            host: $env['host'],
            port: $env['port'],
            database: $env['database'],
            keyId: $env['keyId'],
            secretKeyBase64Url: $env['secretKey'],
        );

        $route = [
            'driver' => 'pgsql',
            'host' => $env['host'],
            'port' => $env['port'],
            'database' => $env['database'],
            'username' => $env['role'],
            'password' => $env['password'],
            'charset' => 'utf8',
            'prefix' => '',
        ];

        $verifierCalls = 0;
        $connectionVerifyCalls = 0;
        $innerVerifier = PostgresFactory::runtimeVerifier(
            [$env['keyId'] => $env['publicKey']],
            expectedRecoveryGeneration: 'gen-sp-1',
        );

        $this->runtimeVerifier = new class($innerVerifier, $verifierCalls, $connectionVerifyCalls) implements RuntimeConnectionVerifier
        {
            public function __construct(
                private readonly RuntimeConnectionVerifier $inner,
                private int &$verifyCalls,
                private int &$connVerifyCalls,
            ) {}

            public function verify(BindingVerificationInput $input): VerifiedBinding
            {
                $this->verifyCalls++;

                return $this->inner->verify($input);
            }

            public function verifyConnection(BindingVerificationInput $input, object $connection): VerifiedBinding
            {
                $this->connVerifyCalls++;

                return $this->inner->verifyConnection($input, $connection);
            }
        };

        $this->resolveHandler = static fn (Selection $selection, Purpose $purpose): ResolvedIsolation => new ResolvedIsolation(
            ContextState::active(new IsolationContext(
                IsolationMode::Tenant,
                $selection->identity ?? new IsolationIdentity('tenant', 'sp-1'),
                new ProfileRef('laravel-pg-database', 1),
                new BindingExpectation('res:sp-1', 'inc:sp-1', 'rev:sp-1'),
                $selection->extensions,
            )),
            new FacetBindings([
                'tenant:database' => $descriptor = new ResourceDescriptor(
                    route: $route,
                    prefix: 'sp-1:',
                    durableRoot: '/tmp/sp-1/durable',
                    ephemeralRoot: '/tmp/sp-1/ephemeral',
                    sessionRoot: '/tmp/sp-1/session',
                    options: ['signed_route' => $signedRoute],
                ),
                'tenant:binding-verification' => $descriptor,
            ]),
        );

        /** @var TenantRuntime $runtime */
        $runtime = $this->app->make(TenantRuntime::class);
        $selection = Selection::tenant(
            new IsolationIdentity('tenant', 'sp-1'),
            new ProfileRef('laravel-pg-database', 1),
            binding: new BindingExpectation('res:sp-1', 'inc:sp-1', 'rev:sp-1'),
        );

        $runtime->run($selection, new Purpose('test:admitted-pdo'), function () use ($env, &$verifierCalls, &$connectionVerifyCalls): void {
            // Grant UPDATE on public.tenant_binding AFTER enter() to simulate a pooled backend swap or role escalation on the admitted PDO.
            $tenantPdo = new PDO(
                sprintf('pgsql:host=%s;port=%d;dbname=%s', $env['host'], $env['port'], $env['database']),
                SuiteDatabaseConnection::pgsqlIdentity()->username,
                SuiteDatabaseConnection::pgsqlPassword(),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false],
            );
            $tenantPdo->exec('GRANT UPDATE ON public.tenant_binding TO "'.$env['role'].'"');
            $tenantPdo = null;

            expect($verifierCalls)->toBe(1)
                ->and($connectionVerifyCalls)->toBe(0);

            try {
                DB::connection('tenant')->selectOne('SELECT 1');
                $this->fail('Expected QueryException wrapping BindingMismatch on escalated admitted PDO.');
            } catch (QueryException $e) {
                expect($e->getPrevious())->toBeInstanceOf(BindingMismatch::class)
                    ->and($connectionVerifyCalls)->toBe(1)
                    ->and($verifierCalls)->toBe(1);
            }

            expect(static fn (): PDO => DB::connection('tenant')->getPdo())
                ->toThrow(BindingMismatch::class);
            expect($connectionVerifyCalls)->toBe(2)
                ->and($verifierCalls)->toBe(1);
        });
    } finally {
        ($env['cleanup'])();
    }
});
