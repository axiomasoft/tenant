<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Runtime;

use Closure;
use Illuminate\Cache\CacheManager;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container as ContainerContract;
use Illuminate\Database\DatabaseManager;
use Illuminate\Session\SessionManager;
use InvalidArgumentException;
use LogicException;
use Override;
use Packman\Attributes\Internal;
use Tenant\Composition\CompositionBuilder;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Contracts\Runtime\DiagnosticSink;
use Tenant\Contracts\Runtime\Facility;
use Tenant\Contracts\Runtime\ObservationSink;
use Tenant\Contracts\Runtime\ParticipantFactory;
use Tenant\Contracts\Verification\BindingVerifier;
use Tenant\Contracts\Verification\FacetAccessFactory;
use Tenant\Contracts\Verification\ManagementBindingVerifier;
use Tenant\Contracts\Verification\RuntimeBindingVerifier;
use Tenant\Contracts\Verification\RuntimeConnectionVerifier;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Data\Composition\ParticipantDeclaration;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Enums\IsolationMode;
use Tenant\Enums\ParticipantStage;
use Tenant\Exceptions\Context\ScopeRequired;
use Tenant\Exceptions\TenantFailure;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Contracts\Facilities\ResourceScope;
use Tenant\Laravel\Data\ResourceDescriptor;
use Tenant\Laravel\Enums\RuntimeProfile;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Tenant\Laravel\Internal\Facilities\CacheFacility;
use Tenant\Laravel\Internal\Facilities\DatabaseFacility;
use Tenant\Laravel\Internal\Facilities\FacilitiesValidator;
use Tenant\Laravel\Internal\Facilities\ResourceScopeAccess;
use Tenant\Laravel\Internal\Facilities\ScopeGenerationFacility;
use Tenant\Laravel\Internal\Facilities\SessionFacility;
use Tenant\Laravel\Internal\Facilities\SessionGeneration;
use Tenant\Runtime\SafeTenantRuntime;

/** @internal Single owner assembly; facilities are eagerly validated and acyclic. */
#[Internal]
final class LaravelRuntimeFactory
{
    public static function build(Container $app): SafeTenantRuntime
    {
        $configRepo = FrameworkConfig::service($app, 'config', Repository::class);
        $options = FrameworkConfig::service($app, TenantOptions::class, TenantOptions::class);
        new FacilitiesValidator($configRepo, $options)->assertValid();

        $config = new FrameworkConfig(static fn (): Repository => FrameworkConfig::service($app, 'config', Repository::class));
        $physical = $options->runtimeProfile === RuntimeProfile::PgDatabase;
        $services = self::services($app);
        if ($physical) {
            $verifier = self::runtimeVerifier($app);
            $profiles = [RuntimeProfile::PgDatabase->value => ['version' => 1, 'modes' => [IsolationMode::Tenant->value, IsolationMode::Central->value], 'requiredCapabilities' => ['tenant:database', 'tenant:binding-verification', 'tenant:scope-generation'], 'bindingCapability' => 'tenant:binding-verification']];
            array_unshift($services, ['id' => 'host:verifier', 'slot' => 'tenant:binding/default', 'spiVersion' => 1, 'service' => $verifier, 'capabilities' => ['tenant:binding-verification']]);
        } else {
            $profiles = [
                RuntimeProfile::Scoped->value => ['version' => 1, 'modes' => [IsolationMode::Tenant->value, IsolationMode::Central->value], 'requiredCapabilities' => ['tenant:scope-generation']],
                ProfileRef::single()->id => ['version' => ProfileRef::single()->version, 'modes' => [IsolationMode::Single->value], 'requiredCapabilities' => ['tenant:scope-generation']],
            ];
        }
        $builder = new CompositionBuilder($profiles, $services);
        $facilities = [
            'database' => [fn (): DatabaseFacility => new DatabaseFacility(FrameworkConfig::service($app, 'db', DatabaseManager::class), $config, $options->centralConnection), ['tenant:database']],
            'cache' => [fn (): CacheFacility => new CacheFacility(FrameworkConfig::service($app, 'cache', CacheManager::class), $config, $options->cacheStores), ['tenant:cache']],
            'session' => [fn (): SessionFacility => new SessionFacility(FrameworkConfig::service($app, 'session', SessionManager::class), FrameworkConfig::service($app, 'cache', CacheManager::class), $app, $config, FrameworkConfig::service($app, SessionGeneration::class, SessionGeneration::class)), ['tenant:session']],
            'scope' => [fn (): ScopeGenerationFacility => new ScopeGenerationFacility($app), ['tenant:scope-generation']],
        ];
        foreach ($facilities as $name => [$create, $capabilities]) {
            if (! $options->facilities->enabled($name)) {
                continue;
            }
            $factory = new class($create) implements ParticipantFactory
            {
                /** @param Closure(): mixed $create */
                public function __construct(private Closure $create) {}

                public function create(): Facility
                {
                    $facility = ($this->create)();
                    if (! $facility instanceof Facility) {
                        throw new LogicException;
                    }

                    return $facility;
                }
            };
            $builder->register(new ParticipantDeclaration('tenant:'.$name, 1, ParticipantStage::Resource, array_map(fn (string $id): CapabilityId => new CapabilityId($id), $capabilities), [], ['tenant:'.$name.'/default'], [], ! $physical || $name === 'database' ? [] : ['tenant:database'], null, $factory));
        }
        if ($app->bound('tenant.compose')) {
            $compose = $app->make('tenant.compose');
            if (! $compose instanceof Closure) {
                throw new InvalidArgumentException('Invalid composition hook');
            }
            $compose($builder, $app);
        }
        $composition = $builder->compile();
        $app->instance('tenant.composition', $composition);
        $observers = $app->bound('tenant.observers') ? $app->make('tenant.observers') : [];
        if (! is_array($observers) || ! array_is_list($observers)) {
            throw new InvalidArgumentException('Invalid observers');
        }
        foreach ($observers as $observer) {
            if (! $observer instanceof ObservationSink) {
                throw new InvalidArgumentException('Invalid observer');
            }
        }
        $diagnostics = $app->bound('tenant.diagnostics') ? FrameworkConfig::service($app, 'tenant.diagnostics', DiagnosticSink::class) : null;

        return new SafeTenantRuntime(FrameworkConfig::service($app, ContextResolver::class, ContextResolver::class), $composition, $observers, $diagnostics);
    }

    public static function runtimeVerifier(ContainerContract $app): BindingVerifier
    {
        $contract = match (true) {
            $app->bound(RuntimeConnectionVerifier::class) => RuntimeConnectionVerifier::class,
            $app->bound(RuntimeBindingVerifier::class) => RuntimeBindingVerifier::class,
            default => BindingVerifier::class,
        };
        $verifier = FrameworkConfig::service($app, $contract, $contract);

        if ($verifier instanceof ManagementBindingVerifier) {
            throw new TenantFailure('unsupported_capability');
        }

        if (! $verifier instanceof RuntimeBindingVerifier) {
            return $verifier;
        }

        if (! $app->bound(FacetAccessFactory::class)) {
            if ($verifier instanceof RuntimeConnectionVerifier) {
                return $verifier;
            }
            throw new TenantFailure('unsupported_capability');
        }

        $accessFactory = FrameworkConfig::service($app, FacetAccessFactory::class, FacetAccessFactory::class);

        if ($verifier instanceof RuntimeConnectionVerifier) {
            return new class($verifier, $accessFactory) implements RuntimeConnectionVerifier
            {
                public function __construct(
                    private readonly RuntimeConnectionVerifier $inner,
                    private readonly FacetAccessFactory $accessFactory,
                ) {}

                #[Override]
                public function verify(BindingVerificationInput $input): VerifiedBinding
                {
                    return $this->inner->verify(LaravelRuntimeFactory::adaptVerificationInput($input, $this->accessFactory));
                }

                #[Override]
                public function verifyConnection(BindingVerificationInput $input, object $connection): VerifiedBinding
                {
                    return $this->inner->verifyConnection(
                        LaravelRuntimeFactory::adaptVerificationInput($input, $this->accessFactory),
                        $connection,
                    );
                }
            };
        }

        return new class($verifier, $accessFactory) implements RuntimeBindingVerifier
        {
            public function __construct(
                private readonly RuntimeBindingVerifier $inner,
                private readonly FacetAccessFactory $accessFactory,
            ) {}

            #[Override]
            public function verify(BindingVerificationInput $input): VerifiedBinding
            {
                return $this->inner->verify(LaravelRuntimeFactory::adaptVerificationInput($input, $this->accessFactory));
            }
        };
    }

    public static function connectionVerifier(ContainerContract $app): RuntimeConnectionVerifier
    {
        $verifier = self::runtimeVerifier($app);
        if (! $verifier instanceof RuntimeConnectionVerifier) {
            throw new TenantFailure('unsupported_capability');
        }

        return $verifier;
    }

    public static function adaptVerificationInput(BindingVerificationInput $input, FacetAccessFactory $accessFactory): BindingVerificationInput
    {
        if (! $input->access instanceof ResourceDescriptor) {
            return $input;
        }

        try {
            $access = $accessFactory->fromRoute($input->access->route, $input->access->options);
        } catch (InvalidArgumentException $exception) {
            throw new TenantFailure('facility_configuration', [$exception]);
        }

        return new BindingVerificationInput($input->expected, $access);
    }

    public static function descriptor(ContainerContract $app): ResourceScope
    {
        $state = FrameworkConfig::service($app, SafeTenantRuntime::class, SafeTenantRuntime::class)->current();
        $context = $state->context ?? throw new ScopeRequired;
        $selection = $context->mode === IsolationMode::Single
            ? Selection::single($context->identity, $context->extensions, $context->binding)
            : Selection::tenant($context->identity, $context->profile, $context->extensions, $context->binding);

        $resolved = FrameworkConfig::service($app, ContextResolver::class, ContextResolver::class)->resolve($selection, new Purpose('tenant:facilities'));
        if (self::contextKey($resolved->context) !== self::contextKey($state)) {
            throw new BindingMismatch;
        }

        return ResourceScopeAccess::fromResolved($resolved);
    }

    private static function contextKey(ContextState $state): string
    {
        $context = $state->context;
        $extensions = [];
        foreach ($context->extensions ?? [] as $extension) {
            $refs = $extension->refs;
            ksort($refs, SORT_STRING);
            $extensions[] = [$extension->type, $extension->version, $extension->required, $refs];
        }

        return serialize([$state->kind, $context?->mode, $context?->identity, $context?->profile, $context?->binding, $extensions]);
    }

    /** @return list<array{id: string, slot: string, spiVersion: int, service: object, capabilities: list<string>}> */
    private static function services(Container $app): array
    {
        if (! $app->bound('tenant.services')) {
            return [];
        }
        $services = $app->make('tenant.services');
        if (! is_array($services) || ! array_is_list($services)) {
            throw new InvalidArgumentException('Invalid services');
        }
        $result = [];
        foreach ($services as $service) {
            if (! is_array($service) || ! is_string($service['id'] ?? null) || ! is_string($service['slot'] ?? null) || ! is_int($service['spiVersion'] ?? null) || ! is_object($service['service'] ?? null) || ! is_array($service['capabilities'] ?? null) || ! array_is_list($service['capabilities'])) {
                throw new InvalidArgumentException('Invalid service');
            }
            foreach ($service['capabilities'] as $capability) {
                if (! is_string($capability)) {
                    throw new InvalidArgumentException('Invalid capability');
                }
            }
            $result[] = ['id' => $service['id'], 'slot' => $service['slot'], 'spiVersion' => $service['spiVersion'], 'service' => $service['service'], 'capabilities' => $service['capabilities']];
        }

        return $result;
    }
}
