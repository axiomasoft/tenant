<?php

declare(strict_types=1);
use TenantTests\Scenarios;

require_once __DIR__.'/../Support/Scenarios.php';

it('composes namespaced plugin capabilities with one owner', function (): void {
    foreach ([false, true] as $decorated) {
        $result = Scenarios::run('plugin', $decorated);
        expect($result['assertions'])->toBeGreaterThan(0);
    }
});

it('orders facilities deterministically, resources before products', function (): void {
    foreach ([false, true] as $decorated) {
        $result = Scenarios::run('order', $decorated);
        expect($result['assertions'])->toBeGreaterThan(0);
    }
});

it('rejects conflicting, missing or unsupported compositions', function (): void {
    foreach ([false, true] as $decorated) {
        $result = Scenarios::run('negative', $decorated);
        expect($result['assertions'])->toBeGreaterThan(0);
    }
});
