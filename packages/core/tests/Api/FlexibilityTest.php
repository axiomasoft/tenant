<?php

declare(strict_types=1);

use Opis\JsonSchema\Validator;
use Tenant\Composition\CompositionBuilder;
use Tenant\Contracts\Context\ExtensionDecoder;
use Tenant\Contracts\Context\FacetAccess;
use Tenant\Contracts\Runtime\Facility;
use Tenant\Contracts\Runtime\FrameState;
use Tenant\Contracts\Runtime\ParticipantFactory;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\RestoreContext;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Data\Composition\ParticipantDeclaration;
use Tenant\Data\Context\ContextReference;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Enums\IsolationMode;
use Tenant\Enums\ParticipantStage;
use Tenant\Exceptions\TenantFailure;
use Tenant\Runtime\SafeTenantRuntime;
use TenantTests\RuntimeRig;

require_once __DIR__.'/../Support/RuntimeRig.php';

function noopParticipantFactory(): ParticipantFactory
{
    return new class implements ParticipantFactory
    {
        public function create(): Facility
        {
            return new class implements Facility
            {
                public function prepare(PhaseContext $context, FrameState $state): void {}

                public function activate(PhaseContext $context, FrameState $state): void {}

                public function restore(RestoreContext $context, FrameState $state): void {}

                public function verify(RestoreContext $context, FrameState $state): void {}
            };
        }
    };
}

it('supports fluent service, extension, and profile registration on CompositionBuilder identically to constructor definitions', function (): void {
    $rig = new RuntimeRig;
    $validated = [];
    $decoder = new class($validated) implements ExtensionDecoder
    {
        /** @param list<string> $validated */
        public function __construct(public array &$validated) {}

        public function validate(ExtensionRef $reference, PhaseContext $context, Purpose $purpose): void
        {
            $this->validated[] = $reference->type.':'.$reference->refs['selection'];
        }
    };

    $cap = new CapabilityId('acme:feature');
    $modeRef = IsolationMode::Tenant;
    $modes = [&$modeRef, 'central'];
    $serviceCaps = ['acme:service-cap'];

    $fluent = new CompositionBuilder;
    expect($fluent->registerProfile('php-scoped', 1, $modes, [$cap, 'acme:service-cap']))
        ->toBe($fluent)
        ->and($fluent->registerProfile('single', 1, [IsolationMode::Single]))
        ->toBe($fluent)
        ->and($fluent->registerService('acme:resolver', 'tenant:resolver/default', $rig->resolver, $serviceCaps))
        ->toBe($fluent)
        ->and($fluent->registerExtension('acme:selection-decoder', 'acme:selection', 1, $decoder))
        ->toBe($fluent);

    $fluent->register(ParticipantDeclaration::resource('acme:provider', noopParticipantFactory(), provides: [$cap]));

    // Mutate caller inputs after registration to verify snapshotting.
    $modeRef = IsolationMode::Single;
    $modes[1] = 'bogus';
    $serviceCaps[0] = 'acme:mutated';

    $compiledFluent = $fluent->compile();

    $constructor = new CompositionBuilder(
        [
            'php-scoped' => [
                'version' => 1,
                'modes' => ['tenant', 'central'],
                'requiredCapabilities' => ['acme:feature', 'acme:service-cap'],
            ],
            'single' => [
                'version' => 1,
                'modes' => ['single'],
            ],
        ],
        [
            [
                'id' => 'acme:resolver',
                'slot' => 'tenant:resolver/default',
                'spiVersion' => 1,
                'service' => $rig->resolver,
                'capabilities' => ['acme:service-cap'],
            ],
            [
                'id' => 'acme:selection-decoder',
                'slot' => 'tenant:extension/acme:selection/1',
                'spiVersion' => 1,
                'service' => $decoder,
                'capabilities' => [],
            ],
        ],
    );
    $constructor->register(ParticipantDeclaration::resource('acme:provider', noopParticipantFactory(), provides: [$cap]));
    $compiledConstructor = $constructor->compile();

    expect($compiledFluent->orderedIds)->toBe($compiledConstructor->orderedIds)
        ->and($compiledFluent->profiles)->toBe($compiledConstructor->profiles)
        ->and($compiledFluent->services)->toBe($compiledConstructor->services);

    // Execute the compiled fluent runtime with the registered extension decoder.
    $runtime = new SafeTenantRuntime($rig->resolver, $compiledFluent);
    $selection = Selection::tenant(
        new IsolationIdentity('acct', 'A'),
        new ProfileRef('php-scoped', 1),
        [new ExtensionRef('acme:selection', 1, true, ['selection' => 'W9'])],
    );
    $runtime->run($selection, RuntimeRig::purpose(), static fn (): null => null);
    expect($validated)->toBe(['acme:selection:W9']);

    // Frozen builder rejects further fluent registrations.
    expect(fn (): CompositionBuilder => $fluent->registerService('acme:late', 'tenant:codec/default', new stdClass))
        ->toThrow(TenantFailure::class, 'composition_frozen')
        ->and(fn (): CompositionBuilder => $fluent->registerExtension('acme:late-ext', 'acme:other', 1, $decoder))
        ->toThrow(TenantFailure::class, 'composition_frozen')
        ->and(fn (): CompositionBuilder => $fluent->registerProfile('late', 1, ['tenant']))
        ->toThrow(TenantFailure::class, 'composition_frozen');
});

it('rejects duplicate profile ids in CompositionBuilder::registerProfile()', function (): void {
    $builder = new CompositionBuilder(['php-scoped' => ['version' => 1, 'modes' => ['tenant']]]);

    expect(fn (): CompositionBuilder => $builder->registerProfile('php-scoped', 1, ['central']))
        ->toThrow(TenantFailure::class, 'duplicate_implementation');
});

it('builds validated ContextReference instances from central profiles and active contexts and converts to Selection', function (): void {
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/resources/schemas/context-reference.schema.json'), false, 512, JSON_THROW_ON_ERROR);
    $validator = new Validator;
    $assertSchemaValid = static function (ContextReference $reference) use ($validator, $schema): void {
        $doc = json_decode(json_encode($reference->envelope, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        expect($validator->validate($doc, $schema)->isValid())->toBeTrue();
    };

    $centralProfile = new ProfileRef('central', 2);
    $central = ContextReference::central($centralProfile);
    $assertSchemaValid($central);
    expect($central->mode)->toBe(IsolationMode::Central)
        ->and($central->profile)->toEqual($centralProfile)
        ->and($central->identity)->toBeNull()
        ->and($central->binding)->toBeNull()
        ->and($central->extensions)->toBe([])
        ->and($central->envelope)->toBe([
            'schema' => 'tenant.context/1',
            'mode' => 'central',
            'profileId' => 'central',
            'profileVersion' => 2,
            'extensions' => [],
        ])
        ->and($central->toSelection())->toEqual(Selection::central($centralProfile));

    $identity = new IsolationIdentity('org', 'acme');
    $tenantProfile = new ProfileRef('laravel-scoped', 1);
    $binding = new BindingExpectation('org:acme', 'inc-7', 'rev-3');
    $ext = new ExtensionRef('acme:region', 1, true, ['region' => 'sg']);
    $tenantContext = new IsolationContext(IsolationMode::Tenant, $identity, $tenantProfile, $binding, [$ext]);

    $tenantRef = ContextReference::fromContext($tenantContext);
    $assertSchemaValid($tenantRef);
    expect($tenantRef->mode)->toBe(IsolationMode::Tenant)
        ->and($tenantRef->identity)->toEqual($identity)
        ->and($tenantRef->profile)->toEqual($tenantProfile)
        ->and($tenantRef->binding)->toEqual($binding)
        ->and($tenantRef->extensions)->toEqual([$ext])
        ->and($tenantRef->toSelection())->toEqual(Selection::tenant($identity, $tenantProfile, [$ext], $binding));

    $singleContext = new IsolationContext(IsolationMode::Single, $identity, ProfileRef::single(), $binding, [$ext]);
    $singleRef = ContextReference::fromContext($singleContext);
    $assertSchemaValid($singleRef);
    expect($singleRef->mode)->toBe(IsolationMode::Single)
        ->and($singleRef->toSelection())->toEqual(Selection::single($identity, [$ext], $binding));

    $invalidSingle = new IsolationContext(IsolationMode::Single, $identity, $tenantProfile, $binding);
    expect(fn (): ContextReference => ContextReference::fromContext($invalidSingle))
        ->toThrow(InvalidArgumentException::class, 'Invalid single profile');
});

it('supports non-throwing has() and get() lookups on FacetBindings', function (): void {
    $facet = new class implements FacetAccess {};
    $present = new CapabilityId('acme:present');
    $missing = new CapabilityId('acme:missing');
    $bindings = new FacetBindings([$present->id => $facet]);

    expect($bindings->has($present))->toBeTrue()
        ->and($bindings->has($missing))->toBeFalse()
        ->and($bindings->get($present))->toBe($facet)
        ->and($bindings->get($missing))->toBeNull()
        ->and($bindings->require($present))->toBe($facet);
});

it('creates resource and product ParticipantDeclarations via named factories', function (): void {
    $factory = noopParticipantFactory();
    $cap = new CapabilityId('acme:db');

    $resource = ParticipantDeclaration::resource(
        'acme:db',
        $factory,
        provides: [$cap],
        exclusiveSlots: ['acme:db-slot'],
    );
    $product = ParticipantDeclaration::product(
        'acme:app',
        $factory,
        requires: [$cap],
        before: [],
        after: ['acme:db'],
    );

    expect($resource->stage)->toBe(ParticipantStage::Resource)
        ->and($resource->spiVersion)->toBe(1)
        ->and($resource->provides)->toEqual([$cap])
        ->and($resource->requires)->toBe([])
        ->and($resource->exclusiveSlots)->toBe(['acme:db-slot'])
        ->and($resource->replaces)->toBeNull()
        ->and($product->stage)->toBe(ParticipantStage::Product)
        ->and($product->spiVersion)->toBe(1)
        ->and($product->requires)->toEqual([$cap])
        ->and($product->after)->toBe(['acme:db']);

    $builder = new CompositionBuilder;
    $builder->register($product);
    $builder->register($resource);
    expect($builder->compile()->orderedIds)->toBe(['acme:db', 'acme:app']);
});
