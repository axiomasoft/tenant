<?php

declare(strict_types=1);

use Packman\Context\Data\ScopeRef;
use Packman\Context\Exceptions\ScopeUnavailableException;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Runtime\RuntimeScopeResolver;
use TenantTests\RuntimeRig;

require_once __DIR__.'/../Support/RuntimeRig.php';

it('reads each published frame without selecting or retaining a tenant', function (): void {
    $rig = new RuntimeRig;
    $scopes = new RuntimeScopeResolver($rig->runtime);
    $local = new RuntimeScopeResolver($rig->runtime, 'acct');
    expect(fn (): ScopeRef => $scopes->current())->toThrow(ScopeUnavailableException::class);

    $rig->tenant->run(RuntimeRig::selection('A'), RuntimeRig::purpose(), function () use ($rig, $scopes, $local): void {
        $before = $rig->resolver->lookups;
        expect($scopes->current()->id())->toBe('acct:A')
            ->and($local->current()->id())->toBe('A')
            ->and($rig->resolver->lookups)->toBe($before);
        $rig->tenant->run(RuntimeRig::selection('B'), RuntimeRig::purpose(), function () use ($scopes): void {
            expect($scopes->current()->id())->toBe('acct:B');
        });
        expect($scopes->current()->id())->toBe('acct:A');
        expect(fn (): mixed => $rig->tenant->run(RuntimeRig::selection('B'), RuntimeRig::purpose(), static function () use ($scopes): never {
            expect($scopes->current()->id())->toBe('acct:B');
            throw new RuntimeException('nested boom');
        }))->toThrow(RuntimeException::class, 'nested boom');
        expect($scopes->current()->id())->toBe('acct:A');
    });

    expect(fn (): ScopeRef => $local->current())->toThrow(ScopeUnavailableException::class);

    $rig->tenant->run(Selection::central(new ProfileRef('php-scoped', 1)), RuntimeRig::purpose(), function () use ($local): void {
        expect($local->current()->id())->toBe('global');
    });
});

it('keeps namespace and central keys distinct when projecting local IDs', function (string $namespace, string $id): void {
    $rig = new RuntimeRig;
    $rig->resolver->catalog[$id] = $rig->resolver->catalog['A'];
    $local = new RuntimeScopeResolver($rig->runtime, 'acct');
    $selection = Selection::tenant(new IsolationIdentity($namespace, $id), new ProfileRef('php-scoped', 1));
    $rig->tenant->run($selection, RuntimeRig::purpose(), function () use ($local, $rig, $namespace, $id): void {
        expect(fn (): ScopeRef => $local->current())->toThrow(ScopeUnavailableException::class)
            ->and(new RuntimeScopeResolver($rig->runtime)->current()->id())->toBe($namespace.':'.$id);
    });
})->with([['other', 'A'], ['acct', 'global'], ['acct', 'system']]);

it('keeps the active identity for a single installation', function (): void {
    $rig = new RuntimeRig;
    $selection = Selection::single(new IsolationIdentity('acct', 'A'));
    $rig->tenant->run($selection, RuntimeRig::purpose(), function () use ($rig): void {
        expect(new RuntimeScopeResolver($rig->runtime)->current()->id())->toBe('acct:A');
    });
});

it('supports configurable system central scope and rejects non-canonical central scopes', function (): void {
    $rig = new RuntimeRig;
    $system = new RuntimeScopeResolver($rig->runtime, centralScope: 'system');

    $rig->tenant->run(Selection::central(new ProfileRef('php-scoped', 1)), RuntimeRig::purpose(), function () use ($system): void {
        expect($system->current()->id())->toBe('system');
    });

    foreach (['', 'admin', 'GLOBAL', 'System', ' global ', 'system '] as $invalid) {
        expect(fn (): RuntimeScopeResolver => new RuntimeScopeResolver($rig->runtime, centralScope: $invalid))
            ->toThrow(InvalidArgumentException::class);
    }
});
