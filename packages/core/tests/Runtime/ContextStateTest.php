<?php

declare(strict_types=1);

use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Enums\IsolationMode;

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
