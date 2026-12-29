<?php

declare(strict_types=1);
use TenantTests\Scenarios;

require_once __DIR__.'/../Support/Scenarios.php';

it('switches frames and restores the previous context', function (): void {
    foreach ([false, true] as $decorated) {
        $result = Scenarios::run('transition', $decorated);
        expect($result['assertions'])->toBeGreaterThan(0);
    }
});

it('restores nested frames in reverse order', function (): void {
    foreach ([false, true] as $decorated) {
        $result = Scenarios::run('nested', $decorated);
        expect($result['assertions'])->toBeGreaterThan(0);
    }
});
