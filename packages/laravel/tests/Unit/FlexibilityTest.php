<?php

declare(strict_types=1);

use Illuminate\Cache\CacheManager;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\Console\RestartCommand;
use Illuminate\Queue\NullQueue;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Queue\SyncQueue;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Enums\CheckStatus;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Composition\CompositionBuilder;
use Tenant\Contracts\Context\ContextCodec;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Contracts\Verification\BindingVerifier;
use Tenant\Contracts\Verification\RuntimeConnectionVerifier;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Data\Composition\ParticipantDeclaration;
use Tenant\Data\Context\ContextReference;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\FrozenDispatch;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Codec\JsonContextCodec;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Contracts\Facilities\ResourceScope;
use Tenant\Laravel\Contracts\Storage\ResourceFilesystem;
use Tenant\Laravel\Contracts\Storage\ResourceStorage;
use Tenant\Laravel\Data\ResourceDescriptor;
use Tenant\Laravel\Data\ScopeDescriptor;
use Tenant\Laravel\Diagnostics\TenantDoctorCheck;
use Tenant\Laravel\Http\ContextRequestBoundary;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Tenant\Laravel\Internal\Console\ConsoleCommandProbe;
use Tenant\Laravel\Internal\Database\GuardedPostgresDriver;
use Tenant\Laravel\Internal\Facilities\CacheFacility;
use Tenant\Laravel\Internal\Facilities\FacilitiesValidator;
use Tenant\Laravel\Internal\Queue\ControlQueueManager;
use Tenant\Laravel\Internal\Queue\FrozenIntent;
use Tenant\Laravel\Internal\Queue\LaravelContextDispatcher;
use Tenant\Laravel\Internal\Queue\ScalarPayload;
use Tenant\Laravel\Internal\Runtime\ClosureParticipantFactory;
use Tenant\Laravel\Laravel\StorageDriverRegistry;
use Tenant\Laravel\Queue\ContextDispatcher;
use Tenant\Laravel\Queue\QueueRegistry;
use Tenant\Laravel\Queue\ScalarJob;
use Tenant\Laravel\Registrars\TenantFacilitiesRegistrar;
use Tenant\Laravel\Registrars\TenantQueueRegistrar;
use Tenant\Laravel\Registrars\TenantRuntimeRegistrar;
use Tenant\Runtime\GenerationGuard;
use Tenant\Runtime\SafeTenantRuntime;
use TenantTests\RuntimeRig;

require_once dirname(__DIR__, 3).'/core/tests/Support/RuntimeRig.php';

function fakeResourceStorage(): ResourceStorage
{
    return new class implements ResourceStorage
    {
        public function disk(): ResourceFilesystem
        {
            throw new BadMethodCallException('Not used in this test');
        }

        public function ephemeralDisk(): ResourceFilesystem
        {
            throw new BadMethodCallException('Not used in this test');
        }

        public function usageBytes(): int
        {
            return 42;
        }

        public function exportArchive(): never
        {
            throw new TenantFailure('unsupported_capability');
        }
    };
}

it('supports custom ResourceStorage drivers via StorageDriverRegistry across validator, doctor, and container resolution', function (): void {
    $registry = new StorageDriverRegistry;
    expect($registry->has('local'))->toBeTrue()
        ->and($registry->drivers())->toBe(['local']);

    expect(fn (): StorageDriverRegistry => $registry->register('', static fn (): ResourceStorage => fakeResourceStorage()))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn (): StorageDriverRegistry => $registry->register(' s3 ', static fn (): ResourceStorage => fakeResourceStorage()))
        ->toThrow(InvalidArgumentException::class);

    $resolvedMeta = [];
    $customStorage = fakeResourceStorage();
    $registry->register('s3-guarded', static function (ApplicationContract $app, ResourceScope $scope, GenerationGuard $guard) use ($customStorage, &$resolvedMeta): ResourceStorage {
        $guard->check();
        $resolvedMeta = ['prefix' => $scope->prefix, 'durable' => $scope->durableRoot];

        return $customStorage;
    });

    expect($registry->has('s3-guarded'))->toBeTrue()
        ->and($registry->drivers())->toBe(['local', 's3-guarded']);

    $config = new Repository([
        'tenant' => [
            'central_connection' => 'central',
            'cache_stores' => ['tenant'],
            'central_cache_stores' => ['central'],
            'facilities' => ['database' => true, 'cache' => true, 'session' => true, 'storage' => true],
            'storage_driver' => 's3-guarded',
        ],
        'database' => ['connections' => ['central' => ['driver' => 'sqlite']]],
        'cache' => [
            'default' => 'tenant',
            'stores' => [
                'tenant' => ['driver' => 'array'],
                'central' => ['driver' => 'array'],
            ],
        ],
        'queue' => ['connections' => ['database' => ['after_commit' => false]]],
    ]);

    // Without registry, custom driver is rejected.
    expect(fn () => new FacilitiesValidator($config)->assertValid())
        ->toThrow(TenantFailure::class, 'facility_configuration');

    // With registered driver, both FacilitiesValidator and TenantDoctorCheck pass.
    new FacilitiesValidator($config, supportedStorageDrivers: $registry->drivers())->assertValid();
    $findings = new TenantDoctorCheck($config, queueManaged: false, storageDrivers: $registry)->run(new DoctorContext);
    expect($findings)->toHaveCount(1)
        ->and($findings[0]->status)->toBe(CheckStatus::Ok)
        ->and($findings[0]->code)->toBe('tenant.doctor.healthy');

    // Container resolves tenant.storage and ResourceStorage::class through StorageDriverRegistry.
    $app = new Application(dirname(__DIR__, 4));
    $app->instance('env', 'testing');
    $app->instance('config', $config);
    $app->instance(StorageDriverRegistry::class, $registry);

    $scope = new ScopeDescriptor('tenant:a:', '/tmp/t/a/d', '/tmp/t/a/e', '/tmp/t/a/s');
    $context = new IsolationContext(
        IsolationMode::Tenant,
        new IsolationIdentity('org', 'a'),
        new ProfileRef('laravel-scoped', 1),
        new BindingExpectation('org:a', 'i1', 'r1'),
    );
    $resolver = new class($context, $scope) implements ContextResolver
    {
        public function __construct(private IsolationContext $context, private ScopeDescriptor $scope) {}

        public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
        {
            return new ResolvedIsolation(ContextState::active($this->context), new FacetBindings(['tenant:resource' => $this->scope]));
        }
    };
    $builder = new CompositionBuilder([
        'laravel-scoped' => ['version' => 1, 'modes' => ['tenant', 'central']],
    ]);
    $runtime = new SafeTenantRuntime($resolver, $builder->compile());

    $app->instance(ContextResolver::class, $resolver);
    $app->instance(SafeTenantRuntime::class, $runtime);
    $app->instance(TenantOptions::class, TenantOptions::fromArray($config->get('tenant')));
    (new TenantFacilitiesRegistrar)->register($app);

    $runtime->run(Selection::tenant($context->identity, $context->profile), new Purpose('test:storage'), function () use ($app, $customStorage, &$resolvedMeta): void {
        expect($app->make('tenant.storage'))->toBe($customStorage)
            ->and($app->make(ResourceStorage::class))->toBe($customStorage)
            ->and($resolvedMeta)->toBe(['prefix' => 'tenant:a:', 'durable' => '/tmp/t/a/d']);
    });

    // Unregistered driver or factory returning non-ResourceStorage fails closed.
    $badRegistry = (new StorageDriverRegistry)->register('broken', static fn (): object => new stdClass);
    $runtime->run(Selection::tenant($context->identity, $context->profile), new Purpose('test:storage'), function () use ($app, $scope, $runtime, $badRegistry): void {
        expect(fn (): ResourceStorage => $badRegistry->resolve('missing', $app, $scope, $runtime->guard()))
            ->toThrow(TenantFailure::class, 'facility_configuration')
            ->and(fn (): ResourceStorage => $badRegistry->resolve('broken', $app, $scope, $runtime->guard()))
            ->toThrow(TenantFailure::class, 'replacement_incompatible');
    });
});

it('supports queue signing key rotation with SensitiveParameter redaction and constant-time verification', function (): void {
    $oldKey = str_repeat('old-signing-key-', 2);
    $newKey = str_repeat('new-signing-key-', 2);
    $otherKey = str_repeat('other-bad-key---', 2);

    $oldRegistry = new QueueRegistry([], [], [], [], $oldKey, new ProfileRef('laravel-scoped', 1));
    $rotatedRegistry = new QueueRegistry([], [], [], [], $newKey, new ProfileRef('laravel-scoped', 1), [], [$oldKey]);

    $bytes = 'canonical-payload-bytes';
    $oldSig = $oldRegistry->sign($bytes);
    $newSig = $rotatedRegistry->sign($bytes);
    $badSig = hash_hmac('sha256', $bytes, $otherKey);

    expect($newSig)->not->toBe($oldSig)
        ->and($rotatedRegistry->verifySignature($bytes, $newSig))->toBeTrue()
        ->and($rotatedRegistry->verifySignature($bytes, $oldSig))->toBeTrue()
        ->and($rotatedRegistry->verifySignature($bytes, $badSig))->toBeFalse()
        ->and(print_r($rotatedRegistry, true))->not->toContain($newKey)
        ->and(print_r($rotatedRegistry, true))->not->toContain($oldKey)
        ->and(fn (): string => serialize($rotatedRegistry))->toThrow(LogicException::class);

    // ScalarPayload::parse() accepts payloads signed with the rotated-out key.
    $codec = new JsonContextCodec;
    $ref = ContextReference::central(new ProfileRef('laravel-scoped', 1));
    $intent = new FrozenDispatch($ref, new Purpose('acme:job'));
    $job = new ScalarJob('acme:producer', 'acme:handler', ['id' => 7]);
    $payloadSignedWithOldKey = FrozenIntent::payload($intent, $job, $codec, $oldRegistry);

    $parsed = ScalarPayload::parse($payloadSignedWithOldKey, $rotatedRegistry);
    expect($parsed->producer)->toBe('acme:producer')
        ->and($parsed->handler)->toBe('acme:handler')
        ->and($parsed->data)->toBe(['id' => 7]);

    // Invalid verification keys are rejected and redacted from stack traces.
    $previous = ini_set('zend.exception_ignore_args', '0');
    try {
        try {
            new QueueRegistry([], [], [], [], $newKey, new ProfileRef('laravel-scoped', 1), [], ['too-short']);
            test()->fail('Expected short verification key rejection');
        } catch (InvalidArgumentException $error) {
            expect(print_r($error->getTrace()[0], true))->not->toContain('too-short')
                ->and($error->getTraceAsString())->not->toContain('too-short');
        }
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }
});

it('dispatches delayed ScalarJobs via queue connection later() and round-trips ContextReference with JsonContextCodec', function (): void {
    $rig = new RuntimeRig;
    $codec = new JsonContextCodec;
    $profile = new ProfileRef('php-scoped', 1);
    $context = new IsolationContext(
        IsolationMode::Tenant,
        new IsolationIdentity('acct', 'A'),
        $profile,
        new BindingExpectation('A', 'i1', 'r1'),
        [new ExtensionRef('acme:selection', 1, true, ['selection' => 'W1'])],
    );
    $reference = ContextReference::fromContext($context);
    $decoded = $codec->decode($codec->encode($reference));
    expect($decoded->toSelection())->toEqual($reference->toSelection());

    $registry = new QueueRegistry(
        ['acct'],
        ['php-scoped' => ['version' => 1, 'modes' => ['tenant', 'central']]],
        ['acme:selection' => ['version' => 1, 'refs' => ['selection']]],
        [
            'acme:notify' => [
                'producer' => 'acme:producer',
                'purposes' => ['acme:job'],
                'extensions' => ['acme:selection/1'],
                'admit' => static function (): void {},
                'handle' => static function (): void {},
            ],
        ],
        str_repeat('q', 32),
        $profile,
    );

    $recorded = [];
    $recordingQueue = new class($recorded) extends SyncQueue
    {
        /** @param list<array{method: string, delay: mixed, job: mixed, queue: mixed}> $recorded */
        public function __construct(public array &$recorded) {}

        public function push($job, $data = '', $queue = null)
        {
            $this->recorded[] = ['method' => 'push', 'delay' => null, 'job' => $job, 'queue' => $queue];

            return null;
        }

        public function later($delay, $job, $data = '', $queue = null)
        {
            $this->recorded[] = ['method' => 'later', 'delay' => $delay, 'job' => $job, 'queue' => $queue];

            return null;
        }
    };

    $app = new Application(dirname(__DIR__, 4));
    $app->instance('config', new Repository([
        'queue' => [
            'default' => 'database',
            'connections' => [
                'database' => ['driver' => 'recording'],
            ],
        ],
    ]));
    $queues = new QueueManager($app);
    $queues->addConnector('recording', static fn (): ConnectorInterface => new class($recordingQueue) implements ConnectorInterface
    {
        public function __construct(private Queue $queue) {}

        public function connect(array $config)
        {
            return $this->queue;
        }
    });

    $dispatcher = new LaravelContextDispatcher($rig->runtime, $codec, $registry, $queues);
    $intent = $dispatcher->freezeTenant($reference, new Purpose('acme:job'));
    $centralIntent = $dispatcher->freezeCentral(new Purpose('acme:job'));
    expect($centralIntent->reference->mode)->toBe(IsolationMode::Central);

    $dispatcher->enqueue($intent, new ScalarJob('acme:producer', 'acme:notify', ['n' => 1], 'database', 'emails'));
    $dispatcher->enqueue($intent, new ScalarJob('acme:producer', 'acme:notify', ['n' => 2], 'database', 'emails', delay: 45));

    expect($recorded)->toHaveCount(2)
        ->and($recorded[0]['method'])->toBe('push')
        ->and($recorded[0]['queue'])->toBe('emails')
        ->and($recorded[1]['method'])->toBe('later')
        ->and($recorded[1]['delay'])->toBe(45)
        ->and($recorded[1]['queue'])->toBe('emails');
});

it('supports explicit queue_control_store with multiple central_cache_stores and preserves custom queue connectors', function (): void {
    // Rejects queue_control_store not in central_cache_stores or empty.
    expect(fn (): TenantOptions => TenantOptions::fromArray([
        'central_cache_stores' => ['central', 'control'],
        'queue_control_store' => 'missing',
    ]))->toThrow(InvalidConfiguration::class, 'central_cache_stores')
        ->and(fn (): TenantOptions => TenantOptions::fromArray([
            'central_cache_stores' => ['central'],
            'queue_control_store' => '',
        ]))->toThrow(InvalidConfiguration::class, 'queue_control_store');

    $options = TenantOptions::fromArray([
        'central_cache_stores' => ['central', 'control'],
        'queue_control_store' => 'control',
    ]);
    expect($options->queueControlStore)->toBe('control');

    $app = new Application(dirname(__DIR__, 4));
    $app->instance('env', 'testing');
    $app->instance('config', new Repository([
        'app' => ['name' => 'Test', 'env' => 'testing'],
        'database' => ['connections' => ['central' => ['driver' => 'sqlite']]],
        'cache' => [
            'default' => 'tenant',
            'stores' => [
                'tenant' => ['driver' => 'array'],
                'central' => ['driver' => 'array'],
                'control' => ['driver' => 'array'],
            ],
        ],
        'queue' => [
            'default' => 'custom',
            'failed' => ['database' => 'central'],
            'connections' => [
                'database' => ['driver' => 'database', 'connection' => 'central', 'after_commit' => false],
                'sync' => ['driver' => 'sync', 'after_commit' => false],
                'custom' => ['driver' => 'my-custom-driver'],
            ],
        ],
        'tenant' => [
            'central_cache_stores' => ['central', 'control'],
            'queue_control_store' => 'control',
        ],
    ]));
    $app->singleton(ExceptionHandler::class, static fn (Application $app): Handler => new Handler($app));
    $app->register(CacheServiceProvider::class);
    $app->register(QueueServiceProvider::class);

    // Register a custom connector on the original QueueManager before TenantQueueRegistrar replaces it.
    $app->extend('queue', static function (mixed $manager): mixed {
        if ($manager instanceof QueueManager) {
            $manager->addConnector('my-custom-driver', static fn (): ConnectorInterface => new class implements ConnectorInterface
            {
                public function connect(array $config)
                {
                    return new NullQueue;
                }
            });
        }

        return $manager;
    });

    $app->singleton(RestartCommand::class, static fn (Application $app): RestartCommand => new RestartCommand($app->make('cache.store')));
    $app->instance(TenantOptions::class, $options);
    $app->instance(QueueRegistry::class, new QueueRegistry([], [], [], [], str_repeat('k', 32), new ProfileRef('php-scoped', 1)));
    (new TenantQueueRegistrar)->register($app);
    $app->boot();

    $queue = $app->make('queue');
    expect($queue)->toBeInstanceOf(ControlQueueManager::class)
        ->and($queue->connection('custom'))->toBeInstanceOf(NullQueue::class);

    // Control cache uses the explicit 'control' store even with 2 central_cache_stores.
    $controlStore = new ReflectionProperty($queue, 'control')->getValue($queue);
    expect($controlStore)->toBe($app->make('cache')->store('control'));

    // Doctor check reports healthy with multiple central_cache_stores when queue_control_store is set.
    $findings = new TenantDoctorCheck($app->make('config'), $options, queueManaged: true)->run(new DoctorContext);
    expect($findings)->toHaveCount(1)
        ->and($findings[0]->code)->toBe('tenant.doctor.healthy');
});

it('allows custom composition profiles providing tenant:resource to reuse CacheFacility', function (): void {
    $app = new Application(dirname(__DIR__, 4));
    $config = new Repository([
        'cache' => [
            'default' => 'tenant',
            'stores' => [
                'tenant' => ['driver' => 'array', 'prefix' => 'base'],
            ],
        ],
    ]);
    $app->instance('config', $config);
    $app->register(CacheServiceProvider::class);
    $cache = $app->make(CacheManager::class);

    $scope = new ScopeDescriptor('custom:a:', '/tmp/c/a/d', '/tmp/c/a/e', '/tmp/c/a/s');
    $customProfile = new ProfileRef('acme-custom', 1);
    $context = new IsolationContext(
        IsolationMode::Tenant,
        new IsolationIdentity('org', 'a'),
        $customProfile,
        new BindingExpectation('org:a', 'i1', 'r1'),
    );

    $resolver = new class($context, $scope) implements ContextResolver
    {
        public function __construct(private IsolationContext $context, private ScopeDescriptor $scope) {}

        public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
        {
            return new ResolvedIsolation(ContextState::active($this->context), new FacetBindings(['tenant:resource' => $this->scope]));
        }
    };

    $builder = new CompositionBuilder;
    $builder->registerProfile('acme-custom', 1, ['tenant', 'central']);
    $builder->register(ParticipantDeclaration::resource(
        'tenant:cache',
        new ClosureParticipantFactory(static fn (): CacheFacility => new CacheFacility(
            $cache,
            new FrameworkConfig(static fn (): Repository => $config),
            ['tenant'],
        )),
        provides: [new CapabilityId('tenant:cache')],
    ));

    $runtime = new SafeTenantRuntime($resolver, $builder->compile());
    $runtime->run(Selection::tenant($context->identity, $customProfile), new Purpose('test:custom-profile'), function () use ($config): void {
        expect($config->get('cache.stores.tenant.prefix'))->toBe('custom:a:');
    });
    expect($config->get('cache.stores.tenant.prefix'))->toBe('base');
});

it('respects host pre-bindings for ContextCodec and ContextDispatcher via singletonIf and container-bound PostgresConnector', function (): void {
    $customCodec = new class implements ContextCodec
    {
        public function encode(ContextReference $reference): string
        {
            return '{}';
        }

        public function decode(string $json): ContextReference
        {
            return ContextReference::central(new ProfileRef('central', 1));
        }
    };
    $customDispatcher = new class implements ContextDispatcher
    {
        public function freezeTenant(ContextReference $reference, Purpose $purpose): FrozenDispatch
        {
            return new FrozenDispatch($reference, $purpose);
        }

        public function freezeCentral(Purpose $purpose): FrozenDispatch
        {
            return new FrozenDispatch(ContextReference::central(new ProfileRef('central', 1)), $purpose);
        }

        public function enqueue(FrozenDispatch $intent, object $job): void {}
    };

    $app = new Application(dirname(__DIR__, 4));
    $app->instance('env', 'testing');
    $app->instance('config', new Repository(['tenant' => []]));
    $app->instance(ContextCodec::class, $customCodec);
    $app->instance(ContextDispatcher::class, $customDispatcher);

    (new TenantRuntimeRegistrar)->register($app);
    (new TenantQueueRegistrar)->register($app);

    expect($app->make(ContextCodec::class))->toBe($customCodec)
        ->and($app->make(ContextDispatcher::class))->toBe($customDispatcher);

    // GuardedPostgresDriver resolves container-bound PostgresConnector while still enforcing route & verifier checks.
    $connectorCalls = [];
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $fakeConnector = new class($pdo, $connectorCalls) extends PostgresConnector
    {
        /** @param list<array<string, mixed>> $calls */
        public function __construct(private PDO $pdo, public array &$calls) {}

        public function connect(array $config)
        {
            $this->calls[] = $config;

            return $this->pdo;
        }
    };

    $descriptor = new ResourceDescriptor(
        ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 5432, 'database' => 'tenant_a', 'username' => 'u', 'password' => 'p'],
        'tenant:a:',
        '/tmp/pg/a/d',
        '/tmp/pg/a/e',
        '/tmp/pg/a/s',
    );
    $context = new IsolationContext(
        IsolationMode::Tenant,
        new IsolationIdentity('org', 'a'),
        new ProfileRef('laravel-pg-database', 1),
        new BindingExpectation('org:a', 'i1', 'r1'),
    );
    $resolver = new class($context, $descriptor) implements ContextResolver
    {
        public function __construct(private IsolationContext $context, private ResourceDescriptor $descriptor) {}

        public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
        {
            return new ResolvedIsolation(
                ContextState::active($this->context),
                new FacetBindings(['tenant:database' => $this->descriptor, 'tenant:binding-verification' => $this->descriptor]),
            );
        }
    };
    $verified = false;
    $verifier = new class($verified) implements BindingVerifier, RuntimeConnectionVerifier
    {
        public function __construct(public bool &$verified) {}

        public function verify(BindingVerificationInput $input): VerifiedBinding
        {
            return new VerifiedBinding($input->expected, 'owner', 'gen');
        }

        public function verifyConnection(BindingVerificationInput $input, object $connection): VerifiedBinding
        {
            $this->verified = true;

            return new VerifiedBinding($input->expected, 'owner', 'gen');
        }
    };

    $builder = new CompositionBuilder;
    $builder->registerProfile('laravel-pg-database', 1, ['tenant', 'central'], ['tenant:binding-verification'], 'tenant:binding-verification');
    $builder->registerService('host:verifier', 'tenant:binding/default', $verifier, ['tenant:binding-verification']);
    $runtime = new SafeTenantRuntime($resolver, $builder->compile());

    $pgApp = new Application(dirname(__DIR__, 4));
    $pgApp->instance(SafeTenantRuntime::class, $runtime);
    $pgApp->instance(ContextResolver::class, $resolver);
    $pgApp->instance(BindingVerifier::class, $verifier);
    $pgApp->instance(RuntimeConnectionVerifier::class, $verifier);
    $pgApp->instance(PostgresConnector::class, $fakeConnector);

    $driver = new GuardedPostgresDriver($pgApp, $runtime, TenantOptions::fromArray([]));

    $runtime->run(Selection::tenant($context->identity, $context->profile), new Purpose('test:pg'), function () use ($driver, $descriptor, &$connectorCalls, &$verified): void {
        $connection = $driver->make($descriptor->route, 'tenant');
        $connection->getPdo();
        expect($verified)->toBeTrue()
            ->and($connectorCalls)->toHaveCount(1)
            ->and($connectorCalls[0]['database'])->toBe('tenant_a')
            ->and($connectorCalls[0]['search_path'])->toBe(['public', 'pg_temp']);
    });
});

it('supports custom Purpose and validated flush callbacks on ContextRequestBoundary and injectable argv on ConsoleCommandProbe', function (): void {
    $rig = new RuntimeRig;
    $seenPurposes = [];
    $resolver = new class($rig->resolver, $seenPurposes) implements ContextResolver
    {
        /** @param list<string> $seenPurposes */
        public function __construct(private ContextResolver $inner, public array &$seenPurposes) {}

        public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
        {
            $this->seenPurposes[] = $purpose->id;

            return $this->inner->resolve($selection, $purpose);
        }
    };
    $runtime = new SafeTenantRuntime($resolver, new CompositionBuilder(RuntimeRig::profiles())->compile());

    $app = new Application(dirname(__DIR__, 4));
    $flushLog = [];
    $boundary = new ContextRequestBoundary(
        $runtime,
        $app,
        static fn (): Selection => RuntimeRig::selection('A'),
        new Purpose('acme:api'),
        [
            static function () use (&$flushLog): void {
                $flushLog[] = 'first';
            },
            static function () use (&$flushLog): void {
                $flushLog[] = 'second';
            },
        ],
    );

    $kernel = new class implements Kernel
    {
        public function bootstrap(): void {}

        public function handle($request): Response
        {
            return new Response('ok');
        }

        public function terminate($request, $response): void {}

        public function getApplication(): void
        {
            throw new BadMethodCallException;
        }
    };

    $response = $boundary->handle(Request::create('/'), $kernel);
    expect($response->getContent())->toBe('ok')
        ->and($seenPurposes)->toBe(['acme:api'])
        ->and($flushLog)->not->toBeEmpty()
        ->and(array_values(array_unique($flushLog)))->toBe(['first', 'second']);

    // Every flush callback still runs even when an earlier callback throws.
    $secondRan = false;
    $failingBoundary = new ContextRequestBoundary(
        $runtime,
        $app,
        static fn (): Selection => RuntimeRig::selection('A'),
        flushCallbacks: [
            static fn (): never => throw new RuntimeException('first flush boom'),
            static function () use (&$secondRan): void {
                $secondRan = true;
            },
        ],
    );
    expect(fn (): Response => $failingBoundary->handle(Request::create('/'), $kernel))
        ->toThrow(RuntimeException::class, 'first flush boom')
        ->and($secondRan)->toBeTrue();

    // Rejects invalid flushCallbacks declarations.
    expect(fn (): ContextRequestBoundary => new ContextRequestBoundary($runtime, $app, static fn (): Selection => RuntimeRig::selection('A'), flushCallbacks: ['not-a-closure']))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn (): ContextRequestBoundary => new ContextRequestBoundary($runtime, $app, static fn (): Selection => RuntimeRig::selection('A'), flushCallbacks: ['named' => static function (): void {}]))
        ->toThrow(InvalidArgumentException::class);

    // ConsoleCommandProbe supports injectable argv and extraDiagnosticCommands.
    expect(ConsoleCommandProbe::isDiagnosticCommand($app, ['artisan', 'packman:doctor', '--json']))->toBeTrue()
        ->and(ConsoleCommandProbe::isDiagnosticCommand($app, ['artisan', '--env', 'local', 'packman:config:validate']))->toBeTrue()
        ->and(ConsoleCommandProbe::isDiagnosticCommand($app, ['artisan', 'queue:work']))->toBeFalse()
        ->and(ConsoleCommandProbe::isDiagnosticCommand($app, ['artisan', 'app:diagnose']))->toBeFalse()
        ->and(ConsoleCommandProbe::isDiagnosticCommand($app, ['artisan', 'app:diagnose'], ['app:diagnose']))->toBeTrue();
});
