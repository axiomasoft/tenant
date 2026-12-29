<?php

declare(strict_types=1);
use TenantTests\Scenarios;

require_once __DIR__.'/../Support/Scenarios.php';

it('poisons the runtime when restoration fails', function (): void {
    foreach ([false, true] as $decorated) {
        $result = Scenarios::run('poison', $decorated);
        expect($result['assertions'])->toBeGreaterThan(0);
    }
});
