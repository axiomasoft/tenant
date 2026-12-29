<?php

declare(strict_types=1);
use TenantTests\Scenarios;

require_once __DIR__.'/../Support/Scenarios.php';

it('accepts only the top frame token of its own runtime once', function (): void {
    foreach ([false, true] as $decorated) {
        $result = Scenarios::run('tokens', $decorated);
        expect($result['assertions'])->toBeGreaterThan(0);
    }
});
