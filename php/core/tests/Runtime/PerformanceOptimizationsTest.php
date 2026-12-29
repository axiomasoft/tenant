<?php

declare(strict_types=1);

use Tenant\Composition\CompiledComposition;
use Tenant\Composition\CompositionBuilder;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\ProfileRef;
use Tenant\Enums\ObservationKind;
use Tenant\Enums\ParticipantStage;
use Tenant\Exceptions\Runtime\StaleHandle;
use Tenant\Exceptions\TenantFailure;
use Tenant\Internal\Runtime\Frame;
use Tenant\Internal\Runtime\ObservationDispatcher;
use Tenant\Internal\Validation\Validate;
use TenantTests\RuntimeRig;

require_once __DIR__.'/../Support/RuntimeRig.php';

it('caches GenerationGuard per active generation and invalidates prior handles on transition', function (): void {
    $rig = new RuntimeRig;
    $outer = $rig->enter('A');

    $first = $rig->runtime->guard();
    $second = $rig->runtime->guard();
    expect($second)->toBe($first);

    $inner = $rig->enter('B');
    $innerGuard = $rig->runtime->guard();
    expect($innerGuard)->not->toBe($first)
        ->and($rig->runtime->guard())->toBe($innerGuard)
        ->and(fn () => $first->check())->toThrow(StaleHandle::class);

    $rig->tenant->restore($inner);
    $restoredGuard = $rig->runtime->guard();
    expect($restoredGuard)->not->toBe($first)
        ->and($restoredGuard)->not->toBe($innerGuard)
        ->and($rig->runtime->guard())->toBe($restoredGuard)
        ->and(fn () => $innerGuard->check())->toThrow(StaleHandle::class);

    $rig->tenant->restore($outer);
});

it('generates Frame correlation lazily and skips correlation work when no observers are registered', function (): void {
    $rig = new RuntimeRig;
    $selection = RuntimeRig::selection('A');
    $purpose = RuntimeRig::purpose();
    $resolved = $rig->resolver->resolve($selection, $purpose);
    $frame = new Frame($selection, $purpose, $resolved, ContextState::missing());

    $prop = new ReflectionProperty(Frame::class, 'correlation');
    expect($prop->getValue($frame))->toBeNull();

    $dispatcher = new ObservationDispatcher([], null);
    $dispatcher->emit(ObservationKind::Entered, $frame, $resolved->context);
    expect($prop->getValue($frame))->toBeNull();

    $correlation = $frame->correlation();
    expect($correlation)->toMatch('/^[0-9a-f]{32}$/')
        ->and($frame->correlation())->toBe($correlation)
        ->and($prop->getValue($frame))->toBe($correlation);
});

it('compares extensions and unordered ref maps accurately without sorting', function (): void {
    $a = new ExtensionRef('acme:city', 1, true, ['alpha' => '1', 'beta' => '2']);
    $bSameOrder = new ExtensionRef('acme:city', 1, true, ['alpha' => '1', 'beta' => '2']);
    $bReordered = new ExtensionRef('acme:city', 1, true, ['beta' => '2', 'alpha' => '1']);
    $bDifferentValue = new ExtensionRef('acme:city', 1, true, ['beta' => '3', 'alpha' => '1']);
    $bExtraKey = new ExtensionRef('acme:city', 1, true, ['alpha' => '1', 'beta' => '2', 'gamma' => '3']);
    $other = new ExtensionRef('acme:region', 1, false, ['region' => 'west']);

    expect(Validate::sameExtensions([$a], [$a]))->toBeTrue()
        ->and(Validate::sameExtensions([$a], [$bSameOrder]))->toBeTrue()
        ->and(Validate::sameExtensions([$a], [$bReordered]))->toBeTrue()
        ->and(Validate::sameExtensions([$a, $other], [$other, $bReordered]))->toBeTrue()
        ->and(Validate::sameExtensions([$a], [$bDifferentValue]))->toBeFalse()
        ->and(Validate::sameExtensions([$a], [$bExtraKey]))->toBeFalse()
        ->and(array_keys($bReordered->refs))->toBe(['beta', 'alpha']);
});

it('memoizes immutable singletons for ContextState and ProfileRef', function (): void {
    expect(ContextState::missing())->toBe(ContextState::missing())
        ->and(ContextState::central())->toBe(ContextState::central())
        ->and(ProfileRef::single())->toBe(ProfileRef::single());
});

it('sorts multi-stage graphs deterministically in O((V + E) log V) and rejects resource cycles before products', function (): void {
    $rig = new RuntimeRig;
    $builder = new CompositionBuilder(RuntimeRig::profiles());

    // Register 30 resource and 30 product participants in reverse order with intra-stage and cross-stage edges.
    for ($i = 30; $i >= 1; $i--) {
        $suffix = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        $after = $i > 1 ? ['acme:r'.str_pad((string) ($i - 1), 2, '0', STR_PAD_LEFT)] : [];
        $builder->register($rig->declaration('r'.$suffix, ParticipantStage::Resource, after: $after));
        $builder->register($rig->declaration('p'.$suffix, ParticipantStage::Product));
    }

    $compiled = $builder->compile();
    $expectedResources = array_map(
        static fn (int $i): string => 'acme:r'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
        range(1, 30),
    );
    $expectedProducts = array_map(
        static fn (int $i): string => 'acme:p'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
        range(1, 30),
    );

    expect($compiled->orderedIds)->toBe([...$expectedResources, ...$expectedProducts]);

    // A Resource cycle must still throw dependency_cycle even when independent Product participants are ready.
    $cyclic = new CompositionBuilder(RuntimeRig::profiles());
    $cyclic->register($rig->declaration('ra', ParticipantStage::Resource, after: ['acme:rb']));
    $cyclic->register($rig->declaration('rb', ParticipantStage::Resource, after: ['acme:ra']));
    $cyclic->register($rig->declaration('pa', ParticipantStage::Product));

    expect(fn (): CompiledComposition => $cyclic->compile())->toThrow(TenantFailure::class, 'dependency_cycle');

    // Product -> Resource edge must still throw invalid_stage_order.
    $invalidStage = new CompositionBuilder(RuntimeRig::profiles());
    $invalidStage->register($rig->declaration('ra', ParticipantStage::Resource));
    $invalidStage->register($rig->declaration('pa', ParticipantStage::Product, before: ['acme:ra']));

    expect(fn (): CompiledComposition => $invalidStage->compile())->toThrow(TenantFailure::class, 'invalid_stage_order');
});
