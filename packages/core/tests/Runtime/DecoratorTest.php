<?php

declare(strict_types=1);
use TenantTests\Scenarios;

require_once __DIR__.'/../Support/Scenarios.php';

it('allows one runtime owner per slot and freezes composition after compile', function (): void {
    foreach ([false, true] as $decorated) {
        $result = Scenarios::run('owner', $decorated);
        expect($result['assertions'])->toBeGreaterThan(0);
    }
});
