<?php

declare(strict_types=1);

use Packman\Context\Data\ScopeRef;
use Packman\Context\Exceptions\ScopeUnavailableException;
use Tenant\Composition\CompiledComposition;
use Tenant\Composition\CompositionBuilder;
use Tenant\Contracts\Context\FacetAccess;
use Tenant\Contracts\Runtime\ObservationSink;
use Tenant\Contracts\Runtime\RuntimeGeneration;
use Tenant\Contracts\Verification\BindingVerifier;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Runtime\FrameToken;
use Tenant\Data\Runtime\RuntimeObservation;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Enums\ContextKind;
use Tenant\Enums\IsolationMode;
use Tenant\Enums\ObservationKind;
use Tenant\Exceptions\Context\ContextTransitionInProgress;
use Tenant\Exceptions\Runtime\ConcurrentEntry;
use Tenant\Exceptions\Runtime\FrameLeak;
use Tenant\Exceptions\Runtime\OpenResource;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Tenant\Exceptions\TenantFailure;
use Tenant\Internal\Runtime\ObservationDispatcher;
use Tenant\Runtime\GenerationGuard;
use Tenant\Runtime\RuntimeScopeResolver;
use Tenant\Runtime\SafeTenantRuntime;
use TenantTests\RuntimeRig;

require_once __DIR__.'/../Support/RuntimeRig.php';

it('prevents cloned GenerationGuard release closures from double-releasing or underflowing leases', function (): void {
    $rig = new RuntimeRig;
    $token = $rig->enter('A');
    $guard = $rig->runtime->guard();
    $first = $guard->acquire();
    $second = $guard->acquire();

    $firstClone = clone $first;
    $first();
    $firstClone();
    $firstClone();

    expect(fn () => $rig->tenant->restore($token))->toThrow(OpenResource::class)
        ->and(fn (): FrameToken => $rig->enter('B'))->toThrow(OpenResource::class);

    $secondClone = clone $second;
    $secondClone();
    $second();
    $rig->tenant->restore($token);

    expect($rig->runtime->current()->kind)->toBe(ContextKind::Missing);

    // Cloned release inside run() must not mask a second leaked lease and bypass FrameLeak.
    $leaked = new RuntimeRig;
    expect(fn (): mixed => $leaked->tenant->run(RuntimeRig::selection('A'), RuntimeRig::purpose(), function () use ($leaked): string {
        $g = $leaked->runtime->guard();
        $r1 = $g->acquire();
        $g->acquire();
        $r1();
        (clone $r1)();

        return 'unreachable';
    }))->toThrow(FrameLeak::class);

    // Direct lease callback rejects non-unit deltas and underflow.
    $bounded = new RuntimeRig;
    $t = $bounded->enter('A');
    $g = $bounded->runtime->guard();
    $leaseProp = new ReflectionProperty(GenerationGuard::class, 'lease');
    /** @var Closure(int): void $lease */
    $lease = $leaseProp->getValue($g);
    expect(fn () => $lease(2))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $lease(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $lease(-1))->toThrow(LogicException::class);
    $bounded->tenant->restore($t);
});

it('rejects case and whitespace variants of reserved global and system scope IDs', function (string $id): void {
    $rig = new RuntimeRig;
    $local = new RuntimeScopeResolver($rig->runtime, 'acct');
    $state = ContextState::active(new IsolationContext(
        IsolationMode::Tenant,
        new IsolationIdentity('acct', $id),
        new ProfileRef('php-scoped', 1),
        new BindingExpectation('res-1', 'i1', 'r1'),
    ));

    expect(fn (): ScopeRef => $local->project($state))->toThrow(ScopeUnavailableException::class);
})->with(['GLOBAL', 'System', ' global ', '   ', 'SYSTEM', '  system  ']);

it('sanitizes failure reasons and guarantees rollback safety when observations encounter malformed failures', function (): void {
    $recorded = [];
    $sink = new class($recorded) implements ObservationSink
    {
        /** @param list<RuntimeObservation> $recorded */
        public function __construct(private array &$recorded) {}

        public function observe(RuntimeObservation $observation): void
        {
            $this->recorded[] = $observation;
        }
    };

    $rig = new RuntimeRig;
    $runtime = new SafeTenantRuntime($rig->resolver, $rig->compiled, [$sink]);
    $outer = $runtime->enter(RuntimeRig::selection('A'), RuntimeRig::purpose());

    $secretFailure = new class('SECRET_DB_PASSWORD') extends TenantFailure
    {
        public function causes(): array
        {
            return ['not-a-throwable', new class('ANOTHER_SECRET') extends TenantFailure {}];
        }
    };
    $rig->failures['activate:h2:B'] = $secretFailure;

    expect(fn (): FrameToken => $runtime->enter(RuntimeRig::selection('B'), RuntimeRig::purpose()))
        ->toThrow(TenantFailure::class);

    expect($runtime->current()->context?->identity->id)->toBe('A')
        ->and(array_values($rig->cells))->toBe(['A', 'A', 'A', 'A']);

    $failedObs = array_values(array_filter(
        $recorded,
        static fn (RuntimeObservation $o): bool => $o->kind === ObservationKind::ActivationFailed,
    ));
    expect($failedObs)->toHaveCount(1)
        ->and($failedObs[0]->reason)->toBe('switch_failed')
        ->and($failedObs[0]->causes)->toBe(['switch_failed', 'switch_failed']);

    $runtime->restore($outer);
});

it('keeps entered frame published when Entered observer throws and validates TenantFailure causes', function (): void {
    $cause = new RuntimeException('first');
    $causes = [&$cause];
    $failure = new TenantFailure('denied', $causes);
    $cause = new RuntimeException('mutated');

    expect($failure->causes()[0]->getMessage())->toBe('first');
    expect(fn (): TenantFailure => new TenantFailure('denied', ['not-throwable']))->toThrow(InvalidArgumentException::class);

    $rig = new RuntimeRig;
    $throwingSink = new class implements ObservationSink
    {
        public function observe(RuntimeObservation $observation): void
        {
            throw new RuntimeException('sink failed on '.$observation->kind->value);
        }
    };
    $runtime = new SafeTenantRuntime($rig->resolver, $rig->compiled, [$throwingSink]);
    $token = $runtime->enter(RuntimeRig::selection('A'), RuntimeRig::purpose());

    expect($runtime->current()->context?->identity->id)->toBe('A')
        ->and(array_values($rig->cells))->toBe(['A', 'A', 'A', 'A']);

    $runtime->restore($token);
    expect($runtime->current()->kind)->toBe(ContextKind::Missing);
});

it('snapshots and validates observers against invalid entries and reference mutation', function (): void {
    $rig = new RuntimeRig;
    expect(fn (): SafeTenantRuntime => new SafeTenantRuntime($rig->resolver, $rig->compiled, ['not-a-sink']))
        ->toThrow(InvalidArgumentException::class);
    expect(fn (): ObservationDispatcher => new ObservationDispatcher([new stdClass], null))
        ->toThrow(InvalidArgumentException::class);

    $calls = [];
    $sink1 = new class($calls) implements ObservationSink
    {
        /** @param list<string> $calls */
        public function __construct(private array &$calls) {}

        public function observe(RuntimeObservation $observation): void
        {
            $this->calls[] = 'sink1:'.$observation->kind->value;
        }
    };
    $sink2 = new class($calls) implements ObservationSink
    {
        /** @param list<string> $calls */
        public function __construct(private array &$calls) {}

        public function observe(RuntimeObservation $observation): void
        {
            $this->calls[] = 'sink2:'.$observation->kind->value;
        }
    };

    $observer = $sink1;
    $observers = [&$observer];
    $runtime = new SafeTenantRuntime($rig->resolver, $rig->compiled, $observers);
    $observer = $sink2;

    $token = $runtime->enter(RuntimeRig::selection('A'), RuntimeRig::purpose());
    $runtime->restore($token);

    expect($calls)->toBe(['sink1:entered', 'sink1:restored']);
});

it('exposes monotonic RuntimeGeneration on SafeTenantRuntime', function (): void {
    $rig = new RuntimeRig;
    expect($rig->runtime)->toBeInstanceOf(RuntimeGeneration::class)
        ->and($rig->runtime->generation())->toBe(0);

    $t1 = $rig->enter('A');
    $gen1 = $rig->runtime->generation();
    expect($gen1)->toBeGreaterThan(0);

    $t2 = $rig->enter('A');
    $gen2 = $rig->runtime->generation();
    expect($gen2)->toBeGreaterThan($gen1);

    $rig->tenant->restore($t2);
    $gen3 = $rig->runtime->generation();
    expect($gen3)->toBeGreaterThan($gen2);

    $rig->hook = function () use ($rig): void {
        expect(fn (): int => $rig->runtime->generation())->toThrow(ContextTransitionInProgress::class);
    };
    $t3 = $rig->enter('B');
    $rig->hook = null;
    $rig->tenant->restore($t3);
    $rig->tenant->restore($t1);

    $fiber = new Fiber(function () use ($rig): void {
        expect(fn (): int => $rig->runtime->generation())->toThrow(ConcurrentEntry::class);
    });
    $fiber->start();

    $poisonRig = new RuntimeRig;
    $pt = $poisonRig->enter('A');
    $poisonRig->failures['restore:db:A'] = new RuntimeException('boom');
    expect(fn () => $poisonRig->tenant->restore($pt))->toThrow(TenantFailure::class);
    expect(fn (): int => $poisonRig->runtime->generation())->toThrow(RuntimePoisoned::class);
});

it('validates FacetBindings entries and fails closed before resolver IO on verifier mismatch', function (): void {
    $facet = new class implements FacetAccess {};
    expect(fn (): FacetBindings => new FacetBindings([0 => $facet]))->toThrow(InvalidArgumentException::class)
        ->and(fn (): FacetBindings => new FacetBindings(['acme:binding' => new stdClass]))->toThrow(InvalidArgumentException::class);

    $rig = new RuntimeRig;
    $verifier = new class implements BindingVerifier
    {
        public function verify(BindingVerificationInput $input): VerifiedBinding
        {
            return new VerifiedBinding($input->expected, 'acme:owner', 'g1');
        }
    };
    $builder = new CompositionBuilder(RuntimeRig::profiles(), [[
        'id' => 'acme:verifier',
        'slot' => 'tenant:binding/default',
        'spiVersion' => 1,
        'service' => $verifier,
        'capabilities' => [],
    ]]);
    $runtime = new SafeTenantRuntime($rig->resolver, $builder->compile());

    expect(fn (): FrameToken => $runtime->enter(RuntimeRig::selection('A'), RuntimeRig::purpose()))
        ->toThrow(TenantFailure::class, 'unsupported_capability');
    expect($rig->resolver->lookups)->toBe([]);

    // Central selection does not require bindingCapability and still works.
    $central = $runtime->enter(Selection::central(new ProfileRef('php-scoped', 1)), RuntimeRig::purpose());
    expect($runtime->current()->kind)->toBe(ContextKind::Central);
    $runtime->restore($central);
});

it('refuses serializing or unserializing CompiledComposition', function (): void {
    $rig = new RuntimeRig;
    expect(fn (): string => serialize($rig->compiled))->toThrow(LogicException::class)
        ->and(fn (): mixed => unserialize(sprintf('O:%d:"%s":0:{}', strlen(CompiledComposition::class), CompiledComposition::class)))
        ->toThrow(LogicException::class);
});
