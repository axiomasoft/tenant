<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\Lock;
use Illuminate\Cache\RedisStore;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Cookie\CookieJar;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Redis\RedisManager;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\SessionManager;
use Illuminate\Session\Store as SessionStore;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Contracts\Context\FacetAccess;
use Tenant\Contracts\Runtime\FrameState;
use Tenant\Contracts\Runtime\RestoreContext;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Exceptions\Runtime\StaleHandle;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Codec\JsonContextCodec;
use Tenant\Laravel\Data\ResourceDescriptor;
use Tenant\Laravel\Data\ScopeDescriptor;
use Tenant\Laravel\Http\ContextRequestBoundary;
use Tenant\Laravel\Http\ScopeSessionToResource;
use Tenant\Laravel\Internal\Boundary\ProcessBoundary;
use Tenant\Laravel\Internal\Cache\GuardedCache;
use Tenant\Laravel\Internal\Cache\GuardedCacheDriver;
use Tenant\Laravel\Internal\Cache\GuardedLock;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Tenant\Laravel\Internal\Database\DatabaseRoutePolicy;
use Tenant\Laravel\Internal\Database\GuardedConnection;
use Tenant\Laravel\Internal\Facilities\SessionFacility;
use Tenant\Laravel\Internal\Facilities\SessionGeneration;
use Tenant\Laravel\Internal\Queue\QueueContextBoundary;
use Tenant\Laravel\Internal\Queue\QueueEventRegistrar;
use Tenant\Laravel\Internal\Queue\ScalarPayload;
use Tenant\Laravel\Internal\Storage\GuardedFilesystem;
use Tenant\Laravel\Internal\Storage\StoragePaths;
use Tenant\Laravel\Queue\QueueRegistry;
use Tenant\Runtime\GenerationGuard;
use Tenant\Runtime\SafeTenantRuntime;
use TenantTests\RuntimeRig;

it('enforces private-only visibility unconditionally on local GuardedFilesystem', function (): void {
    $base = sys_get_temp_dir().'/tenant-sec-fs-'.bin2hex(random_bytes(6));
    $root = $base.'/root';
    mkdir($root, 0700, true);
    file_put_contents($base.'/upload.txt', 'hello');
    try {
        $adapter = new LocalFilesystemAdapter($root, lazyRootCreation: true);
        $fs = new GuardedFilesystem(
            new FilesystemAdapter(new Flysystem($adapter), $adapter, ['root' => $root]),
            new GenerationGuard(static function (): void {}, static function (int $delta): void {}),
            $root,
            localPaths: true,
        );

        expect($fs->put('ok.txt', 'data', 'private'))->toBeTrue()
            ->and($fs->put('ok2.txt', 'data', ['visibility' => 'private', 'directory_visibility' => 'private', 'ACL' => 'private']))->toBeTrue()
            ->and($fs->setVisibility('ok.txt', 'private'))->toBeTrue();

        foreach (['public', ['visibility' => 'public'], ['directory_visibility' => 'public'], ['ACL' => 'public-read'], ['acl' => 'public-read']] as $bad) {
            expect(fn (): bool => $fs->put('bad.txt', 'data', $bad))->toThrow(RuntimeException::class, 'private visibility only')
                ->and(fn (): string|false => $fs->putFileAs('dir', $base.'/upload.txt', 'bad.txt', $bad))->toThrow(RuntimeException::class, 'private visibility only');
        }
        expect(fn (): bool => $fs->setVisibility('ok.txt', 'public'))->toThrow(RuntimeException::class, 'private visibility only');

        $stream = fopen('php://temp', 'rb+');
        assert(is_resource($stream));
        fwrite($stream, 'abc');
        rewind($stream);
        try {
            expect(fn (): bool => $fs->writeStream('bad.txt', $stream, ['visibility' => 'public']))->toThrow(RuntimeException::class, 'private visibility only')
                ->and(fn (): bool => $fs->writeStream('bad.txt', $stream, ['ACL' => 'public-read']))->toThrow(RuntimeException::class, 'private visibility only');
        } finally {
            fclose($stream);
        }
    } finally {
        secFsRemove($base);
    }
});

it('blocks deleting or targeting tenant root and enforces StoragePaths normalization limits', function (): void {
    $base = sys_get_temp_dir().'/tenant-sec-root-'.bin2hex(random_bytes(6));
    $root = $base.'/root';
    mkdir($root.'/sub', 0700, true);
    file_put_contents($base.'/upload.txt', 'hello');
    file_put_contents($root.'/keep.txt', 'precious');
    try {
        $adapter = new LocalFilesystemAdapter($root, lazyRootCreation: true);
        $fs = new GuardedFilesystem(
            new FilesystemAdapter(new Flysystem($adapter), $adapter, ['root' => $root]),
            new GenerationGuard(static function (): void {}, static function (int $delta): void {}),
            $root,
        );

        foreach (['', '.'] as $target) {
            expect(fn (): bool => $fs->deleteDirectory($target))->toThrow(RuntimeException::class)
                ->and(fn (): bool => $fs->makeDirectory($target))->toThrow(RuntimeException::class)
                ->and(fn (): bool => $fs->put($target, 'x'))->toThrow(RuntimeException::class)
                ->and(fn (): ?string => $fs->get($target))->toThrow(RuntimeException::class)
                ->and(fn (): bool => $fs->delete($target))->toThrow(RuntimeException::class)
                ->and(fn (): bool => $fs->copy($target, 'a.txt'))->toThrow(RuntimeException::class)
                ->and(fn (): bool => $fs->move('keep.txt', $target))->toThrow(RuntimeException::class)
                ->and(fn (): bool => $fs->setVisibility($target, 'private'))->toThrow(RuntimeException::class)
                ->and(fn (): string => $fs->getVisibility($target))->toThrow(RuntimeException::class)
                ->and(fn (): int => $fs->size($target))->toThrow(RuntimeException::class)
                ->and(fn (): int => $fs->lastModified($target))->toThrow(RuntimeException::class)
                ->and(fn (): bool => $fs->prepend($target, 'x'))->toThrow(RuntimeException::class)
                ->and(fn (): bool => $fs->append($target, 'x'))->toThrow(RuntimeException::class);
        }

        // Tenant root and files remain intact; listing and root-dir uploads still work.
        expect(is_dir($root))->toBeTrue()
            ->and($fs->get('keep.txt'))->toBe('precious')
            ->and($fs->files(''))->toContain('keep.txt')
            ->and($fs->directories(''))->toContain('sub')
            ->and($fs->putFileAs('', $base.'/upload.txt', 'uploaded.txt'))->toBe('uploaded.txt');

        // Path length cap, excessive multi-encoding, control chars, and dot segments rejected.
        expect(fn (): string => StoragePaths::normalize(str_repeat('a', 4097)))->toThrow(RuntimeException::class)
            ->and(fn (): string => StoragePaths::normalize('%'.str_repeat('25', 8).'20'))->toThrow(RuntimeException::class)
            ->and(fn (): string => StoragePaths::normalize("a\nb"))->toThrow(RuntimeException::class)
            ->and(fn (): string => StoragePaths::normalize('a%0ab'))->toThrow(RuntimeException::class)
            ->and(fn (): string => StoragePaths::normalize('a/./b'))->toThrow(RuntimeException::class)
            ->and(fn (): string => StoragePaths::normalize('%2e'))->toThrow(RuntimeException::class);

        // Stream wrappers, control chars, and symlinks rejected for string source files.
        symlink($base.'/upload.txt', $base.'/linked-upload.txt');
        expect(fn (): string|false => $fs->putFileAs('sub', 'php://filter/resource='.$base.'/upload.txt', 'a.txt'))->toThrow(RuntimeException::class)
            ->and(fn (): string|false => $fs->putFileAs('sub', $base."/upload\n.txt", 'a.txt'))->toThrow(RuntimeException::class)
            ->and(fn (): string|false => $fs->putFileAs('sub', $base.'/linked-upload.txt', 'a.txt'))->toThrow(RuntimeException::class)
            ->and(fn (): string|false => $fs->putFile('sub', 'php://temp'))->toThrow(RuntimeException::class);

        // Stale generation guard fires BEFORE payload validation in put, putFileAs, writeStream.
        $staleFs = new GuardedFilesystem(
            new FilesystemAdapter(new Flysystem($adapter), $adapter, ['root' => $root]),
            new GenerationGuard(static fn (): never => throw new StaleHandle, static function (int $delta): void {}),
            $root,
        );
        expect(fn (): bool => $staleFs->put('a.txt', new stdClass))->toThrow(StaleHandle::class)
            ->and(fn (): string|false => $staleFs->putFileAs('dir', new stdClass, 'a.txt'))->toThrow(StaleHandle::class)
            ->and(fn (): bool => $staleFs->writeStream('a.txt', 'not-a-resource'))->toThrow(StaleHandle::class);
    } finally {
        secFsRemove($base);
    }
});

it('purges tenant and tenant::* connections from DatabaseManager', function (): void {
    $app = new Container;
    $app->instance('config', new Repository([
        'database' => [
            'default' => 'tenant',
            'connections' => [
                'tenant' => ['driver' => 'sqlite', 'database' => ':memory:'],
                'central' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ],
        ],
    ]));
    $db = new DatabaseManager($app, new ConnectionFactory($app));
    $db->connection('tenant');
    $db->connection('tenant::read');
    $db->connection('tenant::write');
    $db->connection('tenant::direct');
    $db->connection('central');

    expect(array_keys($db->getConnections()))->toContain('tenant', 'tenant::read', 'tenant::write', 'tenant::direct', 'central');

    DatabaseRoutePolicy::purgeTenantConnections($db);

    expect(array_keys($db->getConnections()))->toBe(['central']);
});

it('closes GuardedConnection escape hatches and releases transaction lease before afterRollBack callbacks', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $stale = false;
    $leases = 0;
    $guard = new GenerationGuard(
        static function () use (&$stale): void {
            if ($stale) {
                throw new StaleHandle;
            }
        },
        static function (int $delta) use (&$leases): void {
            $leases += $delta;
        },
    );
    $connection = new GuardedConnection($pdo, ':memory:', '', ['name' => 'tenant'], $guard);
    $txManager = new DatabaseTransactionsManager;
    $connection->setTransactionManager($txManager);

    expect(fn (): GuardedConnection => clone $connection)->toThrow(LogicException::class)
        ->and(fn (): string => serialize($connection))->toThrow(LogicException::class)
        ->and(fn (): mixed => unserialize(sprintf('O:%d:"%s":0:{}', strlen(GuardedConnection::class), GuardedConnection::class)))->toThrow(LogicException::class);

    // Reject unverified PDO injection and reconnector replacement.
    expect(fn () => $connection->setPdo(new PDO('sqlite::memory:')))->toThrow(LogicException::class)
        ->and(fn () => $connection->setReadPdo(new PDO('sqlite::memory:')))->toThrow(LogicException::class)
        ->and(fn () => $connection->setDirectPdo(new PDO('sqlite::memory:')))->toThrow(LogicException::class);

    $connection->setReconnector(static fn (): null => null);
    expect(fn () => $connection->setReconnector(static fn (): null => null))->toThrow(LogicException::class);

    // Reject clearing PDO while a transaction is active, and verify afterRollBack sees $leases === 0.
    $leasesInsideAfterRollback = null;
    $connection->beginTransaction();
    expect($leases)->toBe(1)
        ->and(fn () => $connection->setPdo(null))->toThrow(LogicException::class);
    $txManager->addCallbackForRollback(static function () use (&$leases, &$leasesInsideAfterRollback): void {
        $leasesInsideAfterRollback = $leases;
    });
    $connection->rollBack();
    expect($leases)->toBe(0)
        ->and($leasesInsideAfterRollback)->toBe(0);

    // Stale handle checks on raw/direct PDO getters and reconnectors.
    $stale = true;
    expect(fn () => $connection->getDirectPdo())->toThrow(StaleHandle::class)
        ->and(fn () => $connection->getRawPdo())->toThrow(StaleHandle::class)
        ->and(fn () => $connection->getRawReadPdo())->toThrow(StaleHandle::class)
        ->and(fn () => $connection->getRawDirectPdo())->toThrow(StaleHandle::class)
        ->and(fn () => $connection->reconnect())->toThrow(StaleHandle::class)
        ->and(fn () => $connection->reconnectIfMissingConnection())->toThrow(StaleHandle::class);

    // Disconnect still works after handle becomes stale.
    $connection->disconnect();
});

it('rejects libpq DSN injection, startup SQL injection, forbidden keys, and ERRMODE overrides in DatabaseRoutePolicy', function (array $route, array $options): void {
    $base = ['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'tenant_a', 'username' => 'u', 'password' => 'p'];
    expect(fn (): ResourceDescriptor => new ResourceDescriptor(array_merge($base, $route), 'tenant:a:', '/a', '/b', '/c', $options))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'host semicolon' => [['host' => '127.0.0.1;dbname=central'], []],
    'host space' => [['host' => '127.0.0.1 port=5432'], []],
    'host quote' => [['host' => "127.0.0.1'"], []],
    'host control char' => [['host' => "127.0.0.1\n"], []],
    'database injection' => [['database' => "tenant_a';options='-c search_path=evil"], []],
    'invalid sslmode' => [['sslmode' => 'require;host=evil'], []],
    'sslcert semicolon' => [['sslcert' => '/a/cert.pem;sslmode=disable'], []],
    'charset injection' => [['charset' => "utf8';DROP"], []],
    'keepalives string injection' => [['keepalives_idle' => '10;host=evil'], []],
    'isolation_level SQLi' => [[], ['isolation_level' => 'read committed; RESET ALL']],
    'synchronous_commit SQLi' => [[], ['synchronous_commit' => "on'; SELECT 1--"]],
    'timezone SQLi' => [[], ['timezone' => "UTC'; SELECT 1--"]],
    'application_name backslash' => [[], ['application_name' => "app\\'"]],
    'route url' => [['url' => 'pgsql://evil'], []],
    'route direct' => [['direct' => ['host' => 'evil']], []],
    'route unix_socket' => [['unix_socket' => '/tmp/pg'], []],
    'route sticky' => [['sticky' => true], []],
    'route dsn' => [['dsn' => 'pgsql:host=evil'], []],
    'options direct' => [[], ['direct' => ['host' => 'evil']]],
    'options unix_socket' => [[], ['unix_socket' => '/tmp/pg']],
    'options sticky' => [[], ['sticky' => true]],
    'options dsn' => [[], ['dsn' => 'pgsql:host=evil']],
    'route errmode override' => [['options' => [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]], []],
    'options errmode override' => [[], ['options' => [PDO::ATTR_ERRMODE => PDO::ERRMODE_WARNING]]],
]);

it('preserves cache.serializable_classes in GuardedCacheDriver and tightens ResourceScopeValidation', function (): void {
    $rig = new RuntimeRig(ids: []);
    $token = $rig->enter('A');
    try {
        $app = new Container;
        $config = new Repository([
            'cache' => [
                'default' => 'array',
                'serializable_classes' => false,
                'stores' => [
                    'array' => ['driver' => 'array'],
                ],
            ],
        ]);
        $app->instance('config', $config);
        $cacheManager = new CacheManager($app);
        $app->instance('cache', $cacheManager);
        $app->instance('redis', new RedisManager($app, 'predis', ['default' => ['host' => '127.0.0.1', 'port' => 6379]]));

        $driver = new GuardedCacheDriver($rig->runtime);
        $repo = $driver->make($app, ['tenant_driver' => 'array', 'serialize' => true, 'store' => 'tenant-array']);
        $store = $repo->getStore();
        assert($store instanceof GuardedCache);

        $innerArray = new ReflectionProperty(GuardedCache::class, 'store')->getValue($store);
        assert($innerArray instanceof ArrayStore);
        expect(new ReflectionProperty(ArrayStore::class, 'serializesValues')->getValue($innerArray))->toBeTrue()
            ->and(new ReflectionProperty(ArrayStore::class, 'serializableClasses')->getValue($innerArray))->toBeFalse();

        // With serializable_classes=false, unserializing an object yields __PHP_Incomplete_Class.
        $repo->put('obj', new stdClass, 60);
        expect($repo->get('obj'))->toBeInstanceOf(__PHP_Incomplete_Class::class);

        // RedisStore also receives serializable_classes.
        $redisRepo = $driver->make($app, ['tenant_driver' => 'redis', 'prefix' => 'tenant:a:', 'connection' => 'default', 'store' => 'tenant-redis']);
        $innerRedis = new ReflectionProperty(GuardedCache::class, 'store')->getValue($redisRepo->getStore());
        assert($innerRedis instanceof RedisStore);
        expect(new ReflectionProperty(RedisStore::class, 'serializableClasses')->getValue($innerRedis))->toBeFalse();
    } finally {
        $rig->tenant->restore($token);
    }

    foreach (['denied:', 'denied:foo:', 'DENIED:', ':a:', ':', "a\n:"] as $badPrefix) {
        expect(fn (): ScopeDescriptor => new ScopeDescriptor($badPrefix, '/a', '/b', '/c'))
            ->toThrow(InvalidArgumentException::class, 'facility_configuration');
    }
    expect(fn (): ScopeDescriptor => new ScopeDescriptor('a:', "/a\nb", '/b', '/c'))
        ->toThrow(InvalidArgumentException::class, 'facility_configuration');
});

it('binds ScopeSessionToResource to tenant identity/mode/profile and avoids destroying another tenant session', function (): void {
    $rig = new RuntimeRig(ids: []);
    // Two tenants sharing namespace, resourceRef, and incarnation (e.g. laravel-scoped).
    $sharedBinding = new BindingExpectation('shared-cluster', 'inc-1', 'rev-1');
    $customRig = new RuntimeRig(ids: []);
    $resolver = new class($sharedBinding) implements ContextResolver
    {
        public function __construct(private BindingExpectation $binding) {}

        public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
        {
            assert($selection->identity !== null);

            return new ResolvedIsolation(
                ContextState::active(new IsolationContext(
                    $selection->mode,
                    $selection->identity,
                    $selection->expectedProfile,
                    $this->binding,
                    $selection->extensions,
                )),
                new FacetBindings([]),
            );
        }
    };
    $runtime = new SafeTenantRuntime($resolver, $customRig->compiled);
    $middleware = new ScopeSessionToResource($runtime);

    $handler = new ArraySessionHandler(120);
    $tenantASession = new SessionStore('test', $handler);
    $tenantASession->start();
    $tenantAId = $tenantASession->getId();

    $runtime->run(RuntimeRig::selection('tenant-a'), RuntimeRig::purpose(), function () use ($middleware, $tenantASession): void {
        $request = Request::create('/');
        $request->setLaravelSession($tenantASession);
        $response = $middleware->handle($request, static fn (): Response => new Response('ok'));
        expect($response->getStatusCode())->toBe(200);
        $tenantASession->put('secret', 'tenant-a-data');
        $tenantASession->save();
    });

    $boundAId = $tenantASession->getId();
    expect($boundAId)->not->toBe($tenantAId)
        ->and($handler->read($boundAId))->not->toBe('');

    // Tenant B replays Tenant A's session ID: must be denied 403 AND must NOT destroy Tenant A's persisted record!
    $attackerSession = new SessionStore('test', $handler, $boundAId);
    $attackerSession->start();
    $runtime->run(RuntimeRig::selection('tenant-b'), RuntimeRig::purpose(), function () use ($middleware, $attackerSession): void {
        $request = Request::create('/');
        $request->setLaravelSession($attackerSession);
        expect(fn (): Response => $middleware->handle($request, static fn (): Response => new Response('nope')))
            ->toThrow(HttpException::class);
    });

    expect($attackerSession->all())->toBe(['_token' => $attackerSession->token()])
        ->and($attackerSession->getId())->not->toBe($boundAId)
        ->and($handler->read($boundAId))->not->toBe('');
});

it('verifies session cache store restoration in SessionFacility::verify()', function (): void {
    $repository = new Repository([
        'session' => ['driver' => 'redis', 'store' => 'sessions', 'lifetime' => 120, 'cookie' => 't'],
        'cache' => ['default' => 'sessions', 'stores' => ['sessions' => ['driver' => 'redis', 'prefix' => 'orig:']]],
    ]);
    $app = new Container;
    $app->instance('config', $repository);
    $facility = new SessionFacility(
        new SessionManager($app),
        new CacheManager($app),
        $app,
        new FrameworkConfig(static fn (): Repository => $repository),
        new SessionGeneration(static fn (): never => throw new LogicException('unused')),
    );
    $state = new class implements FrameState
    {
        /** @var array<string, mixed> */
        public array $data = [];

        public function put(string $key, mixed $value): void
        {
            $this->data[$key] = $value;
        }

        public function get(string $key): mixed
        {
            return $this->data[$key] ?? null;
        }
    };
    $state->put('captured', true);
    $state->put('config', $repository->get('session'));
    $state->put('cache', ['driver' => 'redis', 'prefix' => 'orig:']);

    $restoreCtx = new class implements RestoreContext
    {
        public function previous(): ContextState
        {
            return ContextState::missing();
        }

        public function previousResolved(): bool
        {
            return true;
        }

        public function require(CapabilityId $id): FacetAccess
        {
            throw new OutOfBoundsException;
        }
    };

    $facility->verify($restoreCtx, $state);
    $repository->set('cache.stores.sessions.prefix', 'leaked:session:');
    expect(fn () => $facility->verify($restoreCtx, $state))
        ->toThrow(RuntimeException::class, 'session cache restore mismatch');
});

it('validates ScalarPayload before encoding, guards QueueRegistry::handle(), and deletes untrusted jobs when JobFailed throws', function (): void {
    $registry = new QueueRegistry(
        ['acct'],
        ['php-scoped' => ['version' => 1, 'modes' => ['tenant']]],
        [],
        [],
        str_repeat('k', 32),
        new ProfileRef('php-scoped', 1),
    );

    // Invalid UTF-8 and oversized key in data must throw TenantFailure('denied'), never JsonException.
    $badUtf8 = [
        'wire' => '{}',
        'purpose' => 'acme:job',
        'producer' => 'acme:prod',
        'handler' => 'acme:h',
        'data' => ['k' => "\xB1\x31"],
        'signature' => str_repeat('a', 64),
    ];
    expect(fn (): ScalarPayload => ScalarPayload::parse($badUtf8, $registry))->toThrow(TenantFailure::class, 'denied');

    $oversizedKey = $badUtf8;
    $oversizedKey['data'] = [str_repeat('k', 257) => 'v'];
    expect(fn (): ScalarPayload => ScalarPayload::parse($oversizedKey, $registry))->toThrow(TenantFailure::class, 'denied');

    $mockJob = Mockery::mock(Job::class);
    expect(fn () => $registry->handle('unregistered', [], $mockJob))->toThrow(TenantFailure::class, 'denied');

    // QueueEventRegistrar must still delete untrusted job even if a JobFailed listener throws.
    $rig = new RuntimeRig(ids: []);
    $boundary = new QueueContextBoundary($rig->runtime, new JsonContextCodec, $registry, new ProcessBoundary($rig->runtime));
    $events = new Dispatcher;
    $events->listen(JobFailed::class, static function (): never {
        throw new RuntimeException('listener exploded');
    });
    new QueueEventRegistrar($boundary)->boot($events);

    $deleted = false;
    $markedFailed = false;
    $job = Mockery::mock(Job::class);
    $job->shouldReceive('payload')->andReturn(['job' => 'App\\Untrusted@handle', 'data' => []]);
    $job->shouldReceive('markAsFailed')->once()->andReturnUsing(function () use (&$markedFailed): void {
        $markedFailed = true;
    });
    $job->shouldReceive('delete')->once()->andReturnUsing(function () use (&$deleted): void {
        $deleted = true;
    });

    expect(fn () => $events->dispatch(new JobProcessing('sync', $job)))
        ->toThrow(RuntimeException::class, 'listener exploded');
    expect($markedFailed)->toBeTrue()->and($deleted)->toBeTrue();
});

it('guards GuardedLock::betweenBlockedAttemptsSleepFor() and forwards to inner lock', function (): void {
    $stale = false;
    $guard = new GenerationGuard(
        static function () use (&$stale): void {
            if ($stale) {
                throw new StaleHandle;
            }
        },
        static function (int $delta): void {},
    );
    $inner = new ArrayLock(new ArrayStore, 'k', 10);
    $lock = new GuardedLock($inner, $guard);

    expect($lock->betweenBlockedAttemptsSleepFor(42))->toBe($lock)
        ->and(new ReflectionProperty(Lock::class, 'sleepMilliseconds')->getValue($inner))->toBe(42);

    $stale = true;
    expect(fn (): GuardedLock => $lock->betweenBlockedAttemptsSleepFor(10))->toThrow(StaleHandle::class);
});

it('flushes queued cookies and forgets scoped instances in ContextRequestBoundary and stops on same-tenant/transient frame mutation', function (): void {
    $rig = new RuntimeRig(ids: []);
    $app = new Container;
    $cookieJar = new CookieJar;
    $app->instance('cookie', $cookieJar);
    $app->make('cookie');
    $cookieJar->queue('tenant_cookie', 'leaked-value');
    $scopedCalls = 0;
    $app->scoped('tenant.scoped.probe', static function () use (&$scopedCalls): stdClass {
        $scopedCalls++;

        return new stdClass;
    });
    $firstScoped = $app->make('tenant.scoped.probe');

    $kernel = $this->createMock(Kernel::class);
    $kernel->expects($this->once())->method('handle')->willReturnCallback(function () use ($cookieJar): Response {
        expect($cookieJar->getQueuedCookies())->toBe([]);
        $cookieJar->queue('after_handle', 'drop-me');

        return new Response('ok');
    });
    $kernel->expects($this->once())->method('terminate');

    $boundary = new ContextRequestBoundary($rig->runtime, $app, static fn (): Selection => RuntimeRig::selection('A'));
    $boundary->handle(Request::create('/'), $kernel);

    expect($cookieJar->getQueuedCookies())->toBe([])
        ->and($app->make('tenant.scoped.probe'))->not->toBe($firstScoped)
        ->and($scopedCalls)->toBe(2);

    // Same-tenant leak and transient switch inside host selector both trigger ProcessBoundary::stop() (exit 70).
    foreach (['same-tenant-leak', 'transient-switch'] as $attack) {
        $script = <<<'PHP'
require $argv[1];
$rig = new TenantTests\RuntimeRig(ids: []);
$kernel = new class implements Illuminate\Contracts\Http\Kernel {
    public function bootstrap() {}
    public function handle($request) { throw new RuntimeException('kernel must not run'); }
    public function terminate($request, $response) {}
    public function getApplication() { return null; }
};
$outer = $rig->enter('A');
$boundary = new Tenant\Laravel\Http\ContextRequestBoundary(
    $rig->runtime,
    new Illuminate\Container\Container,
    function () use ($rig, $argv) {
        if ($argv[2] === 'same-tenant-leak') {
            $rig->enter('A');
        } else {
            $t = $rig->enter('B');
            $rig->tenant->restore($t);
        }
        return TenantTests\RuntimeRig::selection('B');
    },
);
try {
    $boundary->handle(Illuminate\Http\Request::create('/'), $kernel);
} catch (Throwable) {}
echo 'unsafe process continued';
PHP;
        $process = new Process([PHP_BINARY, '-r', $script, dirname(__DIR__, 4).'/vendor/autoload.php', $attack]);
        $process->run();

        expect($process->getExitCode())->toBe(70)
            ->and($process->getOutput())->toBe('');
    }
});

function secFsRemove(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);

        return;
    }
    if (! is_dir($path)) {
        return;
    }
    $entries = scandir($path);
    if ($entries !== false) {
        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                secFsRemove($path.DIRECTORY_SEPARATOR.$entry);
            }
        }
    }
    rmdir($path);
}
