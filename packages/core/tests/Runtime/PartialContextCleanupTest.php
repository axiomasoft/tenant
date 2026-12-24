<?php

declare(strict_types=1);

use Tenant\Composition\CompositionBuilder;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Contracts\Context\FacetAccess;
use Tenant\Contracts\Verification\BindingVerifier;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Data\Context\Selection;
use Tenant\Data\Runtime\FrameToken;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Exceptions\Context\ContextRestoreFailed;
use Tenant\Exceptions\Context\ContextSwitchFailed;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Runtime\SafeTenantRuntime;
use Tenant\Tenant;
use TenantTests\Check;
use TenantTests\RuntimeDecorator;
use TenantTests\RuntimeRig;

require_once __DIR__.'/../Support/RuntimeRig.php';

it('cleans up participants 2 to 1 without starting participant 3 when prepare fails, then retries B in the same process', function (bool $decorated): void {
    $rig = new RuntimeRig($decorated, ['p1', 'p2', 'p3']);
    $outer = $rig->enter('A');
    $rig->trace = [];

    $prepareFailure = new RuntimeException('p2 prepare failed');
    $rig->failures['prepare:p2:B'] = $prepareFailure;

    $caught = Check::reason(fn (): FrameToken => $rig->enter('B'), 'switch_failed');
    expect($caught)->toBeInstanceOf(ContextSwitchFailed::class)
        ->and($caught->causes())->toBe([$prepareFailure]);

    $participantTrace = array_values(array_filter(
        $rig->trace,
        static fn (mixed $entry): bool => is_string($entry) && str_ends_with($entry, ':B'),
    ));

    expect($participantTrace)->toBe([
        'resolve:B',
        'prepare:p1:B',
        'activate:p1:B',
        'prepare:p2:B',
        'restore:p2:B',
        'verify:p2:B',
        'restore:p1:B',
        'verify:p1:B',
    ]);
    expect(array_values(array_filter($rig->trace, static fn (mixed $entry): bool => is_string($entry) && str_contains($entry, ':p3:'))))->toBe([])
        ->and($rig->cells)->toBe(['p1' => 'A', 'p2' => 'A', 'p3' => 'A'])
        ->and($rig->tenant->current()->context?->identity->id)->toBe('A');

    // After a normal (recoverable) prepare failure, B succeeds in the same runtime/process.
    unset($rig->failures['prepare:p2:B']);
    $result = $rig->tenant->run(RuntimeRig::selection('B'), RuntimeRig::purpose(), function (ContextState $state) use ($rig): string {
        expect($state->context?->identity->id)->toBe('B')
            ->and($rig->cells)->toBe(['p1' => 'B', 'p2' => 'B', 'p3' => 'B']);

        return 'B-ok';
    });

    expect($result)->toBe('B-ok')
        ->and($rig->tenant->current()->context?->identity->id)->toBe('A')
        ->and($rig->cells)->toBe(['p1' => 'A', 'p2' => 'A', 'p3' => 'A']);

    $rig->tenant->restore($outer);
})->with([false, true]);

it('resumes outer A after interrupted nested B only when A binding matches, and poisons on single-field drift', function (bool $decorated, string $drift, string $expectedReason): void {
    // Control path: interrupted nested B with unchanged A binding resumes A and allows retry in the same process.
    $control = new RuntimeRig($decorated, ['p1', 'p2', 'p3']);
    $controlOuter = $control->enter('A');
    $callbackError = new LogicException('nested B aborted');

    expect(fn (): mixed => $control->tenant->run(
        RuntimeRig::selection('B'),
        RuntimeRig::purpose(),
        static fn (): never => throw $callbackError,
    ))->toThrow(LogicException::class, 'nested B aborted');

    expect($control->tenant->current()->context?->identity->id)->toBe('A')
        ->and($control->cells)->toBe(['p1' => 'A', 'p2' => 'A', 'p3' => 'A']);
    $retryControl = $control->tenant->run(RuntimeRig::selection('B'), RuntimeRig::purpose(), static fn (ContextState $s): ?string => $s->context?->identity->id);
    expect($retryControl)->toBe('B');
    $control->tenant->restore($controlOuter);

    // Drift path: mutate a single field of A's binding while nested B is active, then abort B.
    $rig = new RuntimeRig($decorated, ['p1', 'p2', 'p3']);
    $rig->enter('A');
    $rig->trace = [];

    $aborted = new LogicException('nested B interrupted');
    $failure = Check::reason(fn (): mixed => $rig->tenant->run(
        RuntimeRig::selection('B'),
        RuntimeRig::purpose(),
        function () use ($rig, $drift, $aborted): never {
            if ($drift === 'incarnation') {
                $rig->resolver->catalog['A'] = ['i2', 'r1'];
            } elseif ($drift === 'route') {
                $rig->resolver->catalog['A'] = ['i1', 'r2'];
            } elseif ($drift === 'denied') {
                $rig->resolver->denied['A'] = true;
            }
            throw $aborted;
        },
    ), 'restore_failed');

    expect($failure)->toBeInstanceOf(ContextRestoreFailed::class)
        ->and($failure->causes()[0])->toBe($aborted)
        ->and($failure->causes()[1]->reason())->toBe($expectedReason);

    $cleanupTrace = array_values(array_filter(
        $rig->trace,
        static fn (mixed $entry): bool => is_string($entry) && (str_starts_with($entry, 'restore:') || str_starts_with($entry, 'verify:')),
    ));
    expect($cleanupTrace)->toBe([
        'restore:p3:B',
        'verify:p3:B',
        'restore:p2:B',
        'verify:p2:B',
        'restore:p1:B',
        'verify:p1:B',
    ]);

    // Poisoned process refuses any further work including retry of B.
    expect(fn (): ContextState => $rig->tenant->current())->toThrow(RuntimePoisoned::class)
        ->and(fn (): FrameToken => $rig->enter('B'))->toThrow(RuntimePoisoned::class);

    // Retry succeeds only in a new clean runtime/process.
    $fresh = new RuntimeRig($decorated, ['p1', 'p2', 'p3']);
    $freshResult = $fresh->tenant->run(RuntimeRig::selection('B'), RuntimeRig::purpose(), static fn (ContextState $s): ?string => $s->context?->identity->id);
    expect($freshResult)->toBe('B');
})->with([false, true])->with([
    'incarnation drift' => ['incarnation', 'stale_incarnation'],
    'route revision drift' => ['route', 'stale_route'],
    'access revoked' => ['denied', 'denied'],
]);

it('poisons the runtime when participant verify fails during partial prepare rollback and allows retry only in a new process', function (bool $decorated): void {
    $rig = new RuntimeRig($decorated, ['p1', 'p2', 'p3']);
    $rig->enter('A');
    $rig->trace = [];

    $prepareError = new RuntimeException('p2 prepare failed');
    $verifyError = new RuntimeException('p2 verify broken');
    $rig->failures['prepare:p2:B'] = $prepareError;
    $rig->failures['verify:p2:B'] = $verifyError;

    $failure = Check::reason(fn (): FrameToken => $rig->enter('B'), 'restore_failed');

    expect($failure)->toBeInstanceOf(ContextRestoreFailed::class)
        ->and($failure->causes())->toBe([$prepareError, $verifyError])
        ->and(array_values(array_filter($rig->trace, static fn (mixed $entry): bool => is_string($entry) && str_contains($entry, ':p3:'))))->toBe([])
        ->and(array_values(array_filter($rig->trace, static fn (mixed $entry): bool => is_string($entry) && (str_starts_with($entry, 'restore:') || str_starts_with($entry, 'verify:')))))->toBe([
            'restore:p2:B',
            'verify:p2:B',
            'restore:p1:B',
            'verify:p1:B',
        ]);

    // Broken verify poisons the current runtime; retry in the same process is refused.
    expect(fn (): ContextState => $rig->tenant->current())->toThrow(RuntimePoisoned::class)
        ->and(fn (): FrameToken => $rig->enter('B'))->toThrow(RuntimePoisoned::class);

    // Retry succeeds in a new clean runtime/process.
    $fresh = new RuntimeRig($decorated, ['p1', 'p2', 'p3']);
    $freshResult = $fresh->tenant->run(RuntimeRig::selection('B'), RuntimeRig::purpose(), static fn (ContextState $s): ?string => $s->context?->identity->id);
    expect($freshResult)->toBe('B');
})->with([false, true]);

it('poisons the runtime when binding verifier fails while restoring outer A after nested B, and allows retry only in a new process', function (bool $decorated): void {
    $rig = new RuntimeRig($decorated, ['p1', 'p2', 'p3']);
    $access = new class implements FacetAccess {};
    $resolver = new class($rig->resolver, $access) implements ContextResolver
    {
        public function __construct(private ContextResolver $delegate, private FacetAccess $access) {}

        public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
        {
            $resolved = $this->delegate->resolve($selection, $purpose);

            return new ResolvedIsolation($resolved->context, new FacetBindings(['acme:binding' => $this->access]));
        }
    };
    $verifier = new class implements BindingVerifier
    {
        public bool $failOnA = false;

        public function verify(BindingVerificationInput $input): VerifiedBinding
        {
            if ($this->failOnA && $input->expected->resourceRef === 'A') {
                throw new BindingMismatch;
            }

            return new VerifiedBinding($input->expected, 'acme:owner', 'g1');
        }
    };

    $profiles = RuntimeRig::profiles();
    $profiles['php-scoped']['bindingCapability'] = 'acme:binding';
    $builder = new CompositionBuilder($profiles, [[
        'id' => 'acme:verifier',
        'slot' => 'tenant:binding/default',
        'spiVersion' => 1,
        'service' => $verifier,
        'capabilities' => [],
    ]]);
    foreach (['p1', 'p2', 'p3'] as $id) {
        $builder->register($rig->declaration($id));
    }
    $compiled = $builder->compile();
    $runtime = new SafeTenantRuntime($resolver, $compiled);
    $tenant = new Tenant($decorated ? new RuntimeDecorator($runtime) : $runtime);

    $tenant->enter(RuntimeRig::selection('A'), RuntimeRig::purpose());
    $failure = Check::reason(fn (): mixed => $tenant->run(
        RuntimeRig::selection('B'),
        RuntimeRig::purpose(),
        function () use ($verifier): never {
            $verifier->failOnA = true;
            throw new LogicException('abort B');
        },
    ), 'restore_failed');

    expect($failure)->toBeInstanceOf(ContextRestoreFailed::class)
        ->and($failure->causes()[1])->toBeInstanceOf(BindingMismatch::class)
        ->and(fn (): ContextState => $tenant->current())->toThrow(RuntimePoisoned::class)
        ->and(fn (): FrameToken => $tenant->enter(RuntimeRig::selection('B'), RuntimeRig::purpose()))->toThrow(RuntimePoisoned::class);

    // Retry succeeds only in a new clean runtime/process.
    $freshRuntime = new SafeTenantRuntime($resolver, $compiled);
    $freshTenant = new Tenant($decorated ? new RuntimeDecorator($freshRuntime) : $freshRuntime);
    $freshResult = $freshTenant->run(RuntimeRig::selection('B'), RuntimeRig::purpose(), static fn (ContextState $s): ?string => $s->context?->identity->id);
    expect($freshResult)->toBe('B');
})->with([false, true]);
