<?php

declare(strict_types=1);
use TenantTests\Scenarios;

require_once __DIR__.'/../Support/Scenarios.php';

it('enters only selections the resolver trusts and admits', function (): void {
    foreach ([false, true] as $decorated) {
        $result = Scenarios::run('authority', $decorated);
        expect($result['assertions'])->toBeGreaterThan(0);
    }
});

it('re-resolves admission per purpose on enter and restore', function (): void {
    foreach ([false, true] as $decorated) {
        $result = Scenarios::run('revocation', $decorated);
        expect($result['assertions'])->toBeGreaterThan(0);
    }
});

it('keeps missing, central, single and tenant modes distinct', function (): void {
    foreach ([false, true] as $decorated) {
        $result = Scenarios::run('modes', $decorated);
        expect($result['assertions'])->toBeGreaterThan(0);
    }
});

it('keeps the previous context when a selection is lost during activation', function (): void {
    foreach ([false, true] as $decorated) {
        $result = Scenarios::run('selectionLost', $decorated);
        expect($result['assertions'])->toBeGreaterThan(0);
    }
});
