<?php

declare(strict_types=1);

use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Enums\IsolationMode;
use Tenant\Internal\Validation\Validate;

it('compares published values with opaque identifiers and unordered extension maps', function (): void {
    $make = static fn (
        string $id = '007',
        string $route = '1',
        array $refs = ['a' => '0', 'b' => '2'],
        string $resource = 'db',
        int $profileVersion = 1,
        string $incarnation = 'v1',
        IsolationMode $mode = IsolationMode::Tenant,
    ): ContextState => ContextState::active(new IsolationContext(
        $mode, new IsolationIdentity('org', $id), new ProfileRef('shared', $profileVersion),
        new BindingExpectation($resource, $incarnation, $route), [new ExtensionRef('acme:selection', 1, true, $refs)],
    ));

    expect($make()->equals($make(refs: ['b' => '2', 'a' => '0'])))->toBeTrue()
        ->and($make()->equals($make('7')))->toBeFalse()
        ->and($make()->equals($make(route: '01')))->toBeFalse()
        ->and($make()->equals($make(resource: 'db2')))->toBeFalse()
        ->and($make()->equals($make(profileVersion: 2)))->toBeFalse()
        ->and($make()->equals($make(incarnation: 'v2')))->toBeFalse()
        ->and($make()->equals($make(mode: IsolationMode::Single)))->toBeFalse()
        ->and($make()->equals($make(refs: ['a' => '00', 'b' => '2'])))->toBeFalse()
        ->and($make()->equals(ContextState::central()))->toBeFalse()
        ->and(ContextState::central()->equals(ContextState::central()))->toBeTrue()
        ->and(ContextState::missing()->equals(ContextState::central()))->toBeFalse();
});

it('compares extension sets independently of list order', function (): void {
    $first = new ExtensionRef('acme:alpha', 1, true, ['a' => '1', 'b' => '2']);
    $second = new ExtensionRef('acme:beta', 2, false, ['k' => 'v']);
    $firstCopy = new ExtensionRef('acme:alpha', 1, true, ['b' => '2', 'a' => '1']);
    $secondDifferent = new ExtensionRef('acme:beta', 2, true, ['k' => 'v']);

    $state = static fn (array $extensions): ContextState => ContextState::active(new IsolationContext(
        IsolationMode::Tenant,
        new IsolationIdentity('org', 'A'),
        new ProfileRef('shared', 1),
        new BindingExpectation('db', 'v1', 'r1'),
        $extensions,
    ));

    expect($state([$first, $second])->equals($state([$second, $firstCopy])))->toBeTrue()
        ->and($state([$first, $second])->equals($state([$firstCopy, $second])))->toBeTrue()
        ->and($state([$first, $second])->equals($state([$secondDifferent, $firstCopy])))->toBeFalse()
        ->and($state([$first])->equals($state([$first, $second])))->toBeFalse()
        ->and(Validate::sameExtensions([$first, $first], [$first, $second]))->toBeFalse()
        ->and(Validate::sameExtensions([$first, $second], [$first, $first]))->toBeFalse();
});
