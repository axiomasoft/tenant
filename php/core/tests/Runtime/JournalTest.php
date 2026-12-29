<?php

declare(strict_types=1);
use TenantTests\Scenarios;

require_once __DIR__.'/../Support/Scenarios.php';

it('gives every frame fresh participant state and restores product selections', function (): void {
    foreach ([false, true] as $decorated) {
        $result = Scenarios::run('snapshots', $decorated);
        expect($result['assertions'])->toBeGreaterThan(0);
    }
});

it('compensates partial activation from the reverse journal', function (): void {
    foreach ([false, true] as $decorated) {
        $result = Scenarios::run('journal', $decorated);
        expect($result['assertions'])->toBeGreaterThan(0);
    }
});
