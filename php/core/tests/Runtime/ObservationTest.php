<?php

declare(strict_types=1);
use TenantTests\Scenarios;

require_once __DIR__.'/../Support/Scenarios.php';

it('emits observations without letting observers veto', function (): void {
    foreach ([false, true] as $decorated) {
        $result = Scenarios::run('events', $decorated);
        expect($result['assertions'])->toBeGreaterThan(0);
    }
});
