<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Queue\QueueManager;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\Local\LocalFilesystemAdapter as FlysystemLocal;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Composition\CompositionBuilder;
use Tenant\Contracts\Context\ContextCodec;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Data\Composition\ParticipantDeclaration;
use Tenant\Data\Context\ContextReference;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Enums\IsolationMode;
use Tenant\Enums\ParticipantStage;
use Tenant\Exceptions\Runtime\StaleHandle;
use Tenant\Laravel\Codec\JsonContextCodec;
use Tenant\Laravel\Data\ScopeDescriptor;
use Tenant\Laravel\Http\ContextRequestBoundary;
use Tenant\Laravel\Internal\Boundary\ProcessBoundary;
use Tenant\Laravel\Internal\Cache\GuardedCache;
use Tenant\Laravel\Internal\Codec\StrictJson;
use Tenant\Laravel\Internal\Database\GuardedConnection;
use Tenant\Laravel\Internal\Facilities\ScopeGenerationFacility;
use Tenant\Laravel\Internal\Queue\ControlQueueManager;
use Tenant\Laravel\Internal\Queue\LaravelContextDispatcher;
use Tenant\Laravel\Internal\Queue\QueueContextBoundary;
use Tenant\Laravel\Internal\Runtime\ActiveScopeResolver;
use Tenant\Laravel\Internal\Runtime\ClosureParticipantFactory;
use Tenant\Laravel\Internal\Storage\GuardedFilesystem;
use Tenant\Laravel\Queue\QueueRegistry;
use Tenant\Laravel\Queue\ScalarJob;
use Tenant\Runtime\GenerationGuard;
use Tenant\Runtime\SafeTenantRuntime;
use TenantTests\RuntimeRig;

require_once dirname(__DIR__, 3).'/core/tests/Support/RuntimeRig.php';

it('caches active ResourceScope per generation so ContextResolver::resolve() runs once instead of 3x per frame', function (): void {
    $app = new Container;
    $root = sys_get_temp_dir().'/tenant-perf-scope-'.bin2hex(random_bytes(6));
    $scope = new ScopeDescriptor('t:a:', $root.'/durable', $root.'/ephemeral', $root.'/session');

    $resolveCalls = 0;
    $resolver = new class($scope, $resolveCalls) implements ContextResolver
    {
        public function __construct(private readonly ScopeDescriptor $scope, private int &$calls) {}

        public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
        {
            $this->calls++;
            $identity = $selection->identity ?? new IsolationIdentity('acct', 'a');

            return new ResolvedIsolation(
                ContextState::active(new IsolationContext(
                    IsolationMode::Tenant,
                    $identity,
                    $selection->expectedProfile,
                    new BindingExpectation('res:a', 'inc-1', 'rev-1'),
                )),
                new FacetBindings(['tenant:resource' => $this->scope]),
            );
        }
    };

    $builder = new CompositionBuilder([
        'laravel-scoped' => [
            'version' => 1,
            'modes' => [IsolationMode::Tenant->value, IsolationMode::Central->value],
            'requiredCapabilities' => ['tenant:scope-generation'],
        ],
    ]);
    $builder->register(new ParticipantDeclaration(
        'tenant:scope',
        1,
        ParticipantStage::Resource,
        [new CapabilityId('tenant:scope-generation')],
        [],
        ['tenant:scope/default'],
        [],
        [],
        null,
        new ClosureParticipantFactory(static fn (): ScopeGenerationFacility => new ScopeGenerationFacility($app)),
    ));

    $runtime = new SafeTenantRuntime($resolver, $builder->compile());
    $app->instance(ContextResolver::class, $resolver);
    $app->instance(SafeTenantRuntime::class, $runtime);

    $selection = Selection::tenant(new IsolationIdentity('acct', 'a'), new ProfileRef('laravel-scoped', 1));
    $runtime->run($selection, new Purpose('test:perf'), function () use ($app, $scope, &$resolveCalls): void {
        // Simulate DB driver descriptor lookup + storage resolution + repeat lookup inside the same frame.
        expect(ActiveScopeResolver::resolve($app))->toBe($scope)
            ->and(ActiveScopeResolver::resolve($app))->toBe($scope)
            ->and(ActiveScopeResolver::resolve($app))->toBe($scope)
            ->and($resolveCalls)->toBe(1);
    });
});

it('scans strict JSON with fast paths while enforcing duplicate-key, unicode-escape, depth, UTF-8, and size limits', function (): void {
    $codec = new JsonContextCodec;
    $reference = new ContextReference([
        'schema' => 'tenant.context/1',
        'mode' => 'tenant',
        'namespace' => 'acct',
        'isolationId' => 'tenant-1',
        'profileId' => 'laravel-scoped',
        'profileVersion' => 1,
        'resourceRef' => 'res:1',
        'incarnation' => 'inc-1',
        'routeRevision' => 'rev-1',
        'extensions' => [[
            'type' => 'acme:city',
            'version' => 1,
            'required' => true,
            'refs' => ['city' => 'north "quoted" \\ slash'],
        ]],
    ]);

    $wire = $codec->encode($reference);
    $decoded = $codec->decode($wire);
    expect($decoded->envelope)->toEqual($reference->envelope)
        ->and($codec->encode($decoded))->toBe($wire);

    // Reusable StrictJson::object() resets offset cleanly.
    $strict = new StrictJson($wire);
    expect($strict->object()->isolationId)->toBe('tenant-1')
        ->and($strict->object()->isolationId)->toBe('tenant-1');

    // Duplicate key detection (including unicode-escaped key equivalence).
    expect(static fn (): stdClass => new StrictJson('{"a":1,"a":2}')->object())
        ->toThrow(InvalidArgumentException::class, 'Duplicate JSON key')
        ->and(static fn (): stdClass => new StrictJson('{"\\u0061":1,"a":2}')->object())
        ->toThrow(InvalidArgumentException::class, 'Duplicate JSON key')
        // Depth > 4 containers rejected with Context depth exceeded.
        ->and(static fn (): stdClass => new StrictJson('{"a":{"b":{"c":{"d":{"e":1}}}}}')->object())
        ->toThrow(InvalidArgumentException::class, 'Context depth exceeded')
        // Invalid UTF-8 rejected.
        ->and(static fn (): stdClass => new StrictJson("{\"a\":\"\xff\"}")->object())
        ->toThrow(InvalidArgumentException::class, 'Invalid context JSON')
        // Oversized payload rejected.
        ->and(static fn (): stdClass => new StrictJson('{"a":"'.str_repeat('x', 16400).'"}')->object())
        ->toThrow(InvalidArgumentException::class, 'Invalid context JSON');
});

it('encodes once across freezeTenant and enqueue and decodes/admits once across QueueContextBoundary processing and handle', function (): void {
    $rig = new RuntimeRig(ids: []);
    $innerCodec = new JsonContextCodec;
    $encodes = 0;
    $decodes = 0;
    $countingCodec = new class($innerCodec, $encodes, $decodes) implements ContextCodec
    {
        public function __construct(
            private readonly ContextCodec $inner,
            private int &$encodes,
            private int &$decodes,
        ) {}

        public function encode(ContextReference $reference): string
        {
            $this->encodes++;

            return $this->inner->encode($reference);
        }

        public function decode(string $json): ContextReference
        {
            $this->decodes++;

            return $this->inner->decode($json);
        }
    };

    $admits = 0;
    $handled = 0;
    $registry = new QueueRegistry(
        namespaces: ['acct'],
        profiles: [
            'php-scoped' => ['version' => 1, 'modes' => ['tenant', 'central']],
        ],
        extensions: [
            'acme:city' => ['version' => 1, 'refs' => ['zeta', 'alpha']],
        ],
        handlers: [
            'acme:work' => [
                'producer' => 'acme:web',
                'purposes' => ['acme:job'],
                'extensions' => ['acme:city/1'],
                'admit' => static function () use (&$admits): void {
                    $admits++;
                },
                'handle' => static function () use (&$handled): void {
                    $handled++;
                },
            ],
        ],
        key: str_repeat('k', 32),
        centralProfile: new ProfileRef('php-scoped', 1),
    );

    // Pre-sorted extension refs in QueueRegistry match regardless of input order.
    expect($registry->extensions['acme:city']['refs'])->toBe(['alpha', 'zeta']);

    $reference = new ContextReference([
        'schema' => 'tenant.context/1',
        'mode' => 'tenant',
        'namespace' => 'acct',
        'isolationId' => 'A',
        'profileId' => 'php-scoped',
        'profileVersion' => 1,
        'resourceRef' => 'A',
        'incarnation' => 'i1',
        'routeRevision' => 'r1',
        'extensions' => [[
            'type' => 'acme:city',
            'version' => 1,
            'required' => false,
            'refs' => ['zeta' => '1', 'alpha' => '2'],
        ]],
    ]);

    $pushed = new stdClass;
    $pushed->payload = null;
    $queueApp = new Application;
    $queueManager = new QueueManager($queueApp);
    $queueManager->addConnector('sync', static fn (): object => new class($pushed)
    {
        public function __construct(private readonly stdClass $pushed) {}

        /** @param array<string, mixed> $config */
        public function connect(array $config): object
        {
            return new class($this->pushed)
            {
                public function __construct(private readonly stdClass $pushed) {}

                public function setConnectionName(string $name): static
                {
                    return $this;
                }

                public function setContainer(Container $container): void {}

                /** @param array<string, mixed> $data */
                public function push(string $job, array $data = [], ?string $queue = null): void
                {
                    $this->pushed->payload = ['job' => $job, 'data' => $data];
                }
            };
        }
    });
    $queueApp->instance('config', new ConfigRepository([
        'queue' => ['connections' => ['sync' => ['driver' => 'sync']]],
    ]));

    $dispatcher = new LaravelContextDispatcher($rig->runtime, $countingCodec, $registry, $queueManager);
    $intent = $dispatcher->freezeTenant($reference, new Purpose('acme:job'));
    $dispatcher->enqueue($intent, new ScalarJob('acme:web', 'acme:work', ['id' => 1], 'sync', 'default'));

    expect($encodes)->toBe(1)
        ->and($admits)->toBe(1)
        ->and($pushed->payload)->toBeArray();

    $admits = 0;
    $boundary = new QueueContextBoundary($rig->runtime, $countingCodec, $registry, new ProcessBoundary($rig->runtime));
    $job = $this->createMock(Job::class);
    $job->method('payload')->willReturn($pushed->payload);
    $job->method('getConnectionName')->willReturn('sync');
    $job->method('attempts')->willReturn(1);
    $job->method('isDeletedOrReleased')->willReturn(true);

    $boundary->processing($job);
    $boundary->handle($job);
    $boundary->finished($job, true);

    expect($decodes)->toBe(1)
        ->and($admits)->toBe(1)
        ->and($handled)->toBe(1);
});

it('checks GuardedFilesystem guard once per call and deduplicates batch delete prefix walks without missing symlinks', function (): void {
    $root = sys_get_temp_dir().'/tenant-perf-fs-'.bin2hex(random_bytes(6));
    mkdir($root.'/nested/sub', 0700, true);
    file_put_contents($root.'/nested/sub/a.txt', 'a');
    file_put_contents($root.'/nested/sub/b.txt', 'b');

    try {
        $checks = 0;
        $guard = new GenerationGuard(static function () use (&$checks): void {
            $checks++;
        }, static function (int $delta): void {});
        $adapter = new LocalFilesystemAdapter(new Flysystem(new FlysystemLocal($root)), new FlysystemLocal($root), ['root' => $root]);
        $fs = new GuardedFilesystem($adapter, $guard, $root);

        $checks = 0;
        expect($fs->exists('nested/sub/a.txt'))->toBeTrue()
            ->and($checks)->toBe(1);

        $checks = 0;
        expect($fs->get('nested/sub/a.txt'))->toBe('a')
            ->and($checks)->toBe(1);

        $checks = 0;
        expect($fs->put('nested/sub/c.txt', 'c'))->toBeTrue()
            ->and($checks)->toBe(1);

        $checks = 0;
        expect($fs->copy('nested/sub/c.txt', 'nested/sub/d.txt'))->toBeTrue()
            ->and($checks)->toBe(1);

        $checks = 0;
        expect($fs->delete(['nested/sub/a.txt', 'nested/sub/b.txt', 'nested/sub/c.txt', 'nested/sub/d.txt']))->toBeTrue()
            ->and($checks)->toBe(1);

        // Symlink inside batch delete is still caught even when parent directories are deduplicated.
        $outside = sys_get_temp_dir().'/tenant-perf-outside-'.bin2hex(random_bytes(4));
        file_put_contents($outside, 'secret');
        symlink($outside, $root.'/nested/sub/evil.txt');
        try {
            expect(fn (): bool => $fs->delete(['nested/sub/missing.txt', 'nested/sub/evil.txt']))
                ->toThrow(RuntimeException::class, 'symbolic links');
        } finally {
            @unlink($root.'/nested/sub/evil.txt');
            @unlink($outside);
        }
    } finally {
        @rmdir($root.'/nested/sub');
        @rmdir($root.'/nested');
        @rmdir($root);
    }
});

it('checks GuardedConnection guard once per query while preserving standalone PDO accessor checks', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $checks = 0;
    $active = true;
    $guard = new GenerationGuard(static function () use (&$checks, &$active): void {
        $checks++;
        if (! $active) {
            throw new StaleHandle;
        }
    }, static function (int $delta): void {});

    $connection = new GuardedConnection($pdo, ':memory:', '', [], $guard);

    $checks = 0;
    expect($connection->select('select 1 as n'))->toHaveCount(1)
        ->and($checks)->toBe(1);

    // Standalone PDO accessors still check the guard unconditionally.
    foreach (['getPdo', 'getReadPdo', 'getDirectPdo', 'getRawPdo', 'getRawReadPdo', 'getRawDirectPdo'] as $method) {
        $checks = 0;
        $connection->{$method}();
        expect($checks)->toBeGreaterThanOrEqual(1);
    }

    $active = false;
    expect(fn () => $connection->getPdo())->toThrow(StaleHandle::class)
        ->and(fn () => $connection->getReadPdo())->toThrow(StaleHandle::class)
        ->and(fn () => $connection->getDirectPdo())->toThrow(StaleHandle::class)
        ->and(fn () => $connection->getRawPdo())->toThrow(StaleHandle::class)
        ->and(fn () => $connection->getRawReadPdo())->toThrow(StaleHandle::class)
        ->and(fn () => $connection->getRawDirectPdo())->toThrow(StaleHandle::class);
});

it('batches ControlQueueManager::getPausedQueues() lookups into O(1) cache round-trips', function (): void {
    $inner = new ArrayStore;
    $getCalls = 0;
    $manyCalls = 0;
    $countingStore = new class($inner, $getCalls, $manyCalls) implements Store
    {
        public function __construct(
            private readonly ArrayStore $inner,
            private int &$getCalls,
            private int &$manyCalls,
        ) {}

        public function get($key): mixed
        {
            $this->getCalls++;

            return $this->inner->get($key);
        }

        /** @param array<mixed> $keys */
        public function many(array $keys): array
        {
            $this->manyCalls++;

            return $this->inner->many($keys);
        }

        public function put($key, $value, $seconds): bool
        {
            return $this->inner->put($key, $value, $seconds);
        }

        /** @param array<mixed> $values */
        public function putMany(array $values, $seconds): bool
        {
            return $this->inner->putMany($values, $seconds);
        }

        public function increment($key, $value = 1): int|bool
        {
            return $this->inner->increment($key, $value);
        }

        public function decrement($key, $value = 1): int|bool
        {
            return $this->inner->decrement($key, $value);
        }

        public function forever($key, $value): bool
        {
            return $this->inner->forever($key, $value);
        }

        public function touch($key, $seconds): bool
        {
            return $this->inner->touch($key, $seconds);
        }

        public function forget($key): bool
        {
            return $this->inner->forget($key);
        }

        public function flush(): bool
        {
            return $this->inner->flush();
        }

        public function getPrefix(): string
        {
            return $this->inner->getPrefix();
        }
    };

    $app = new Application;
    $control = new CacheRepository($countingStore);
    $manager = new ControlQueueManager($app, $control);

    $control->forever('illuminate:queue:paused:database:q2', true);
    $control->forever('illuminate:queue:paused:database:q7', true);

    $queues = ['q1', 'q2', 'q3', 'q4', 'q5', 'q6', 'q7', 'q8', 'q9', 'q10'];
    $getCalls = 0;
    $manyCalls = 0;

    expect($manager->getPausedQueues('database', $queues))->toBe(['q2', 'q7'])
        ->and($getCalls)->toBe(1)
        ->and($manyCalls)->toBe(1);

    // Globally paused short-circuits after 1 get() with 0 many() calls.
    $control->forever('illuminate:queues:paused', true);
    $getCalls = 0;
    $manyCalls = 0;

    expect($manager->getPausedQueues('database', $queues))->toBe($queues)
        ->and($getCalls)->toBe(1)
        ->and($manyCalls)->toBe(0);
});

it('forwards GuardedCache::forgetManyKeys() with a single guard check and works with Repository::deleteMultiple()', function (): void {
    $inner = new ArrayStore;
    $checks = 0;
    $guard = new GenerationGuard(static function () use (&$checks): void {
        $checks++;
    }, static function (int $delta): void {});
    $guarded = new GuardedCache($inner, $guard);
    $repo = new CacheRepository($guarded);

    $repo->putMany(['a' => 1, 'b' => 2, 'c' => 3], 60);
    $checks = 0;

    expect($repo->deleteMultiple(['a', 'b', 'c']))->toBeTrue()
        ->and($checks)->toBe(1)
        ->and($inner->get('a'))->toBeNull()
        ->and($inner->get('b'))->toBeNull()
        ->and($inner->get('c'))->toBeNull();
});

it('does not eagerly resolve session, auth, or cookie managers on stateless ContextRequestBoundary requests', function (): void {
    $rig = new RuntimeRig(ids: []);
    $container = new Container;
    $resolved = [];

    $container->singleton('session', static function () use (&$resolved): never {
        $resolved[] = 'session';
        throw new RuntimeException('session should not be resolved');
    });
    $container->singleton('auth', static function () use (&$resolved): never {
        $resolved[] = 'auth';
        throw new RuntimeException('auth should not be resolved');
    });
    $container->singleton('cookie', static function () use (&$resolved): never {
        $resolved[] = 'cookie';
        throw new RuntimeException('cookie should not be resolved');
    });

    $kernel = $this->createMock(Kernel::class);
    $kernel->expects($this->once())->method('handle')->willReturn(new Response('ok'));
    $kernel->expects($this->once())->method('terminate');

    $boundary = new ContextRequestBoundary($rig->runtime, $container, static fn (): Selection => RuntimeRig::selection('A'));
    $response = $boundary->handle(Request::create('/health'), $kernel);

    expect($response->getContent())->toBe('ok')
        ->and($resolved)->toBe([]);
});
